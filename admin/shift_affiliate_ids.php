<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

define('APP_INIT', true);
require_once __DIR__ . '/../app/core/auth.php';
require_once __DIR__ . '/../app/config/database.php';

require_role('admin');

function aff_shift_quote_ident($name)
{
    $clean = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name);
    return '`' . $clean . '`';
}

function aff_shift_driver(PDO $pdo)
{
    try {
        return strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    } catch (Throwable $e) {
        return 'mysql';
    }
}

function aff_shift_table_exists(PDO $pdo, $tableName)
{
    if (aff_shift_driver($pdo) === 'sqlite') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$tableName]);
        return (int)$stmt->fetchColumn() > 0;
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND TABLE_TYPE = 'BASE TABLE'
    ");
    $stmt->execute([$tableName]);
    return (int)$stmt->fetchColumn() > 0;
}

/**
 * Find all base tables (excluding `users`) having `affiliate_id` or `publisher_id`.
 * Returns [['table' => string, 'column' => string], ...]
 */
function aff_shift_reference_columns(PDO $pdo)
{
    $driver = aff_shift_driver($pdo);
    $refs = [];

    if ($driver === 'sqlite') {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) {
            if ($tbl === 'users' || strpos($tbl, 'sqlite_') === 0) {
                continue;
            }
            $cols = $pdo->query("PRAGMA table_info(" . aff_shift_quote_ident($tbl) . ")")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $col) {
                $cName = $col['name'] ?? '';
                if (in_array($cName, ['affiliate_id', 'publisher_id'], true)) {
                    $refs[] = ['table' => $tbl, 'column' => $cName];
                }
            }
        }
        return $refs;
    }

    $stmt = $pdo->query("
        SELECT DISTINCT c.TABLE_NAME AS tbl, c.COLUMN_NAME AS col
        FROM INFORMATION_SCHEMA.COLUMNS c
        INNER JOIN INFORMATION_SCHEMA.TABLES t
            ON t.TABLE_SCHEMA = c.TABLE_SCHEMA
           AND t.TABLE_NAME = c.TABLE_NAME
        WHERE c.TABLE_SCHEMA = DATABASE()
          AND c.TABLE_NAME != 'users'
          AND c.COLUMN_NAME IN ('affiliate_id', 'publisher_id')
          AND t.TABLE_TYPE = 'BASE TABLE'
        ORDER BY c.TABLE_NAME ASC, c.COLUMN_NAME ASC
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $refs[] = ['table' => $row['tbl'], 'column' => $row['col']];
    }
    return $refs;
}

/**
 * Apply batched CASE mapping update on `table.column` for keys in `$idMap`.
 * Only rows matching keys in `$idMap` are modified.
 */
function aff_shift_apply_case_update(PDO $pdo, $table, $column, array $idMap, $extraWhereSql = '')
{
    if (empty($idMap)) {
        return 0;
    }

    $qTbl = aff_shift_quote_ident($table);
    $qCol = aff_shift_quote_ident($column);
    $totalUpdated = 0;

    // Chunk to stay well within MySQL max_allowed_packet and placeholder limits
    $chunks = array_chunk($idMap, 200, true);
    foreach ($chunks as $chunk) {
        $caseParts = [];
        $caseParams = [];
        $inPlaceholders = [];
        $inParams = [];

        foreach ($chunk as $oldId => $newId) {
            $caseParts[] = "WHEN ? THEN ?";
            $caseParams[] = (int)$oldId;
            $caseParams[] = (int)$newId;
            $inPlaceholders[] = "?";
            $inParams[] = (int)$oldId;
        }

        $sql = "UPDATE {$qTbl} SET {$qCol} = CASE {$qCol} "
             . implode(' ', $caseParts)
             . " ELSE {$qCol} END WHERE {$qCol} IN (" . implode(',', $inPlaceholders) . ")"
             . ($extraWhereSql !== '' ? " AND ({$extraWhereSql})" : '');

        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge($caseParams, $inParams));
        $totalUpdated += $stmt->rowCount();
    }

    return $totalUpdated;
}

/**
 * Shift all affiliate user IDs (role_id = 3, user_id <= 10000) to 10001+
 * without modifying Admins (1), Managers (2), or Advertisers (4).
 */
function shift_affiliate_ids_above_10000(PDO $pdo)
{
    $driver = aff_shift_driver($pdo);

    $gotLock = true;
    if ($driver === 'mysql') {
        try {
            $lockStmt = $pdo->query("SELECT GET_LOCK('offeronmedia_shift_affiliate_ids_10000', 10)");
            $gotLock = ((int)$lockStmt->fetchColumn() === 1);
        } catch (Throwable $e) {
            $gotLock = true;
        }
    }

    if (!$gotLock) {
        return ['status' => 'skipped_lock_busy', 'affiliates_shifted' => 0, 'id_map' => [], 'tables_updated' => []];
    }

    try {
        $lowAffIds = $pdo->query("SELECT `user_id` FROM `users` WHERE `role_id` = 3 AND `user_id` > 0 AND `user_id` <= 10000 ORDER BY `user_id` ASC")->fetchAll(PDO::FETCH_COLUMN);
        $lowAffIds = array_map('intval', $lowAffIds ?: []);

        $allExistingIds = $pdo->query("SELECT `user_id` FROM `users` ORDER BY `user_id` ASC")->fetchAll(PDO::FETCH_COLUMN);
        $existingSet = array_flip(array_map('intval', $allExistingIds ?: []));
        $maxExisting = !empty($allExistingIds) ? max(array_map('intval', $allExistingIds)) : 10000;

        $idMap = [];
        $fallbackCursor = max(10000, $maxExisting);
        foreach ($lowAffIds as $oldId) {
            $candidate = $oldId + 10000;
            if (!isset($existingSet[$candidate])) {
                $newId = $candidate;
            } else {
                do {
                    $fallbackCursor++;
                } while (isset($existingSet[$fallbackCursor]));
                $newId = $fallbackCursor;
            }
            $idMap[$oldId] = $newId;
            $existingSet[$newId] = true;
        }

        $shiftedUsers = 0;
        $tablesUpdated = [];

        if (!empty($idMap)) {
            if ($driver === 'mysql') {
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
            }
            $pdo->beginTransaction();

            try {
                // 1. Shift affiliate primary keys in `users` (strictly role_id = 3)
                $shiftedUsers = aff_shift_apply_case_update($pdo, 'users', 'user_id', $idMap, '`role_id` = 3');

                // 2. Shift all affiliate_id / publisher_id referencing base tables
                foreach (aff_shift_reference_columns($pdo) as $ref) {
                    $key = $ref['table'] . '.' . $ref['column'];
                    $tablesUpdated[$key] = aff_shift_apply_case_update($pdo, $ref['table'], $ref['column'], $idMap);
                }

                // 3. Shift shared user_id tables strictly for shifted affiliate IDs
                foreach (['password_resets', 'error_logs'] as $sharedTbl) {
                    if (aff_shift_table_exists($pdo, $sharedTbl)) {
                        $tablesUpdated[$sharedTbl . '.user_id'] = aff_shift_apply_case_update($pdo, $sharedTbl, 'user_id', $idMap);
                    }
                }

                // 4. Shift audit log target_id strictly for affiliate/publisher/user records
                if (aff_shift_table_exists($pdo, 'admin_logs')) {
                    $tablesUpdated['admin_logs.target_id'] = aff_shift_apply_case_update(
                        $pdo,
                        'admin_logs',
                        'target_id',
                        $idMap,
                        "LOWER(COALESCE(`target_type`, '')) IN ('affiliate', 'affiliates', 'publisher', 'publishers', 'user', 'users')"
                    );
                }

                $pdo->commit();
            } catch (Throwable $txEx) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($driver === 'mysql') {
                    try { $pdo->exec("SET FOREIGN_KEY_CHECKS = 1"); } catch (Throwable $e2) {}
                }
                throw $txEx;
            }

            if ($driver === 'mysql') {
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
            }
        }

        // 5. Ensure users.AUTO_INCREMENT >= max(10001, max(user_id) + 1)
        $maxUserAfter = (int)$pdo->query("SELECT COALESCE(MAX(`user_id`), 0) FROM `users`")->fetchColumn();
        $targetAutoInc = max(10001, $maxUserAfter + 1);
        if ($driver === 'mysql') {
            $statusRow = $pdo->query("SHOW TABLE STATUS LIKE 'users'")->fetch(PDO::FETCH_ASSOC);
            $curAuto = isset($statusRow['Auto_increment']) ? (int)$statusRow['Auto_increment'] : 0;
            if ($curAuto < $targetAutoInc) {
                $pdo->exec("ALTER TABLE `users` AUTO_INCREMENT = {$targetAutoInc}");
            }
        }

        if ($shiftedUsers > 0 && aff_shift_table_exists($pdo, 'admin_logs')) {
            try {
                $pdo->prepare("
                    INSERT INTO `admin_logs` (`admin_id`, `admin_name`, `action`, `target_type`, `target_id`, `target_name`, `details`, `ip_address`, `created_at`)
                    VALUES (?, ?, 'affiliate_ids_shifted_10000', 'affiliates', NULL, 'Affiliate ID +10000 Migration', ?, ?, NOW())
                ")->execute([
                    (int)($_SESSION['user_id'] ?? 0),
                    (string)($_SESSION['user_name'] ?? 'Admin'),
                    "Shifted {$shiftedUsers} affiliate(s) to 10001+; next users AUTO_INCREMENT={$targetAutoInc}",
                    (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
                ]);
            } catch (Throwable $e) {}
        }

        return [
            'status'             => empty($idMap) ? 'already_shifted' : 'shifted',
            'affiliates_shifted' => $shiftedUsers,
            'id_map'             => $idMap,
            'tables_updated'     => $tablesUpdated,
            'auto_increment'     => $targetAutoInc,
        ];
    } finally {
        if ($driver === 'mysql') {
            try {
                $pdo->query("SELECT RELEASE_LOCK('offeronmedia_shift_affiliate_ids_10000')");
            } catch (Throwable $e) {}
        }
    }
}

if (!defined('AFF_SHIFT_LIB_ONLY')) {
    $successMsg = null;
    $errorMsg = null;
    $runResult = null;

    $shouldRun = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_shift_affiliates']))
        || (isset($_GET['run']) && $_GET['run'] === '1');

    if ($shouldRun) {
        try {
            $runResult = shift_affiliate_ids_above_10000($pdo);
            if ($runResult['status'] === 'shifted') {
                $successMsg = "Success! Shifted {$runResult['affiliates_shifted']} affiliate account(s) to 10001+ and updated all related tracking/payout/postback tables. Next users AUTO_INCREMENT is #{$runResult['auto_increment']}.";
            } else {
                $successMsg = "All affiliate IDs are already above 10,000 (0 accounts left <= 10,000). Next users AUTO_INCREMENT is #{$runResult['auto_increment']}.";
            }
        } catch (Throwable $e) {
            $errorMsg = get_class($e) . ': ' . $e->getMessage() . ' (Line ' . $e->getLine() . ')';
        }
    }

    $affStats = $pdo->query("
        SELECT
            COUNT(*) AS total_affiliates,
            SUM(CASE WHEN user_id <= 10000 THEN 1 ELSE 0 END) AS low_affiliates,
            COALESCE(MIN(user_id), 0) AS min_id,
            COALESCE(MAX(user_id), 0) AS max_id
        FROM `users`
        WHERE `role_id` = 3
    ")->fetch(PDO::FETCH_ASSOC);

    $otherUsersCount = (int)$pdo->query("SELECT COUNT(*) FROM `users` WHERE `role_id` != 3")->fetchColumn();
    $stRow = $pdo->query("SHOW TABLE STATUS LIKE 'users'")->fetch(PDO::FETCH_ASSOC);
    $autoInc = $stRow['Auto_increment'] ?? 'N/A';

    $affiliatesList = $pdo->query("
        SELECT user_id, name, email, status, balance
        FROM `users`
        WHERE `role_id` = 3
        ORDER BY user_id ASC
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Shift Affiliate IDs (+10,000) | Admin Console</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-light p-4">
<div class="container" style="max-width: 1000px;">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
            <h4 class="mb-0"><i class="fas fa-users-cog mr-2"></i>Shift Affiliate IDs (+10,000)</h4>
            <a href="publishers.php" class="btn btn-sm btn-light text-dark font-weight-bold">Back to Publishers</a>
        </div>
        <div class="card-body">
            <?php if ($successMsg): ?>
                <div class="alert alert-success">
                    <strong><i class="fas fa-check-circle mr-1"></i><?php echo htmlspecialchars($successMsg); ?></strong>
                    <?php if (!empty($runResult['tables_updated'])): ?>
                        <div class="mt-2 small">
                            <strong>Tables updated:</strong>
                            <?php foreach ($runResult['tables_updated'] as $tbl => $cnt): ?>
                                <span class="badge badge-light text-dark border mr-1"><?php echo htmlspecialchars($tbl); ?>: <?php echo (int)$cnt; ?> rows</span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($errorMsg): ?>
                <div class="alert alert-danger">
                    <strong><i class="fas fa-exclamation-triangle mr-1"></i>Error:</strong>
                    <pre class="mb-0 mt-1 text-white" style="white-space: pre-wrap;"><?php echo htmlspecialchars($errorMsg); ?></pre>
                </div>
            <?php endif; ?>

            <div class="alert alert-warning">
                <i class="fas fa-info-circle mr-1"></i>
                Only <strong>Affiliate / Publisher accounts</strong> (<code>role_id = 3</code>) with ID &le; 10,000 are shifted (e.g. <code>#1 &rarr; #10001</code>).
                Admins, Account Managers, and Advertisers (<strong><?php echo $otherUsersCount; ?></strong> account(s)) remain untouched.
                After running, tell affiliates to copy their updated tracking links from their dashboard.
            </div>

            <div class="row text-center mb-4">
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0"><?php echo (int)($affStats['total_affiliates'] ?? 0); ?></div>
                        <small class="text-muted">Total Affiliates</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0 <?php echo ((int)($affStats['low_affiliates'] ?? 0) > 0) ? 'text-danger' : 'text-success'; ?>">
                            <?php echo (int)($affStats['low_affiliates'] ?? 0); ?>
                        </div>
                        <small class="text-muted">Affiliate IDs &le; 10,000</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0"><?php echo (int)($affStats['min_id'] ?? 0); ?> .. <?php echo (int)($affStats['max_id'] ?? 0); ?></div>
                        <small class="text-muted">Affiliate ID Range</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold text-primary mb-0"><?php echo htmlspecialchars((string)$autoInc); ?></div>
                        <small class="text-muted">users AUTO_INCREMENT</small>
                    </div>
                </div>
            </div>

            <form method="post" class="mb-4" onsubmit="return confirm('Shift all Affiliate IDs <= 10,000 by +10,000 across all tables?');">
                <button type="submit" name="run_shift_affiliates" value="1" class="btn btn-danger font-weight-bold px-4">
                    <i class="fas fa-play mr-1"></i>
                    <?php echo ((int)($affStats['low_affiliates'] ?? 0) > 0) ? 'Shift All Affiliate IDs (+10,000) Now' : 'Verify &amp; Ensure users AUTO_INCREMENT >= 10,001'; ?>
                </button>
            </form>

            <h5 class="font-weight-bold">Affiliates (First 100)</h5>
            <div class="table-responsive">
                <table class="table table-sm table-bordered bg-white mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>Current ID</th>
                            <th>Target ID</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($affiliatesList)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-3">No affiliate accounts found.</td></tr>
                        <?php else: foreach ($affiliatesList as $aff):
                            $uid = (int)$aff['user_id'];
                        ?>
                        <tr>
                            <td><strong>#<?php echo $uid; ?></strong></td>
                            <td>
                                <?php if ($uid <= 10000): ?>
                                    <span class="badge badge-info">#<?php echo $uid + 10000; ?></span>
                                <?php else: ?>
                                    <span class="text-success font-weight-bold">#<?php echo $uid; ?> (Already &gt; 10,000)</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($aff['name'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($aff['email'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($aff['status'] ?? ''); ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
<?php
}
