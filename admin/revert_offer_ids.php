<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

define('APP_INIT', true);
require_once __DIR__ . '/../app/core/auth.php';
require_once __DIR__ . '/../app/config/database.php';

require_role('admin');

function revert_quote_ident($name)
{
    $clean = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name);
    return '`' . $clean . '`';
}

function revert_driver(PDO $pdo)
{
    try {
        return strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    } catch (Throwable $e) {
        return 'mysql';
    }
}

function revert_table_exists(PDO $pdo, $tableName)
{
    if (revert_driver($pdo) === 'sqlite') {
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

function revert_child_tables_with_offer_id(PDO $pdo)
{
    $driver = revert_driver($pdo);
    $found = [];

    if ($driver === 'sqlite') {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) {
            if ($tbl === 'offers' || strpos($tbl, 'sqlite_') === 0) {
                continue;
            }
            $cols = $pdo->query("PRAGMA table_info(" . revert_quote_ident($tbl) . ")")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'offer_id') {
                    $found[] = $tbl;
                    break;
                }
            }
        }
        return $found;
    }

    $stmt = $pdo->query("
        SELECT DISTINCT c.TABLE_NAME
        FROM INFORMATION_SCHEMA.COLUMNS c
        INNER JOIN INFORMATION_SCHEMA.TABLES t
            ON t.TABLE_SCHEMA = c.TABLE_SCHEMA
           AND t.TABLE_NAME = c.TABLE_NAME
        WHERE c.TABLE_SCHEMA = DATABASE()
          AND c.COLUMN_NAME = 'offer_id'
          AND c.TABLE_NAME != 'offers'
          AND t.TABLE_TYPE = 'BASE TABLE'
    ");
    return $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

function revert_offer_ids_from_10000(PDO $pdo)
{
    $driver = revert_driver($pdo);

    $highIds = $pdo->query("SELECT `offer_id` FROM `offers` WHERE `offer_id` > 10000 ORDER BY `offer_id` ASC")->fetchAll(PDO::FETCH_COLUMN);
    $highIds = array_map('intval', $highIds ?: []);

    $lowMax = (int)$pdo->query("SELECT COALESCE(MAX(`offer_id`), 0) FROM `offers` WHERE `offer_id` > 0 AND `offer_id` <= 10000")->fetchColumn();
    $existingLow = $pdo->query("SELECT `offer_id` FROM `offers` WHERE `offer_id` > 0 AND `offer_id` <= 10000")->fetchAll(PDO::FETCH_COLUMN);
    $existingLowSet = array_flip(array_map('intval', $existingLow ?: []));

    $canDirectSubtract = true;
    foreach ($highIds as $hid) {
        $candidate = $hid - 10000;
        if ($candidate <= 0 || isset($existingLowSet[$candidate])) {
            $canDirectSubtract = false;
            break;
        }
    }

    $idMap = [];
    if ($canDirectSubtract) {
        foreach ($highIds as $hid) {
            $idMap[$hid] = $hid - 10000;
        }
    } else {
        $nextId = $lowMax;
        foreach ($highIds as $hid) {
            $nextId++;
            $idMap[$hid] = $nextId;
        }
    }

    $updatedOffers = 0;
    $updatedTables = [];

    if (!empty($idMap)) {
        if ($driver === 'mysql') {
            $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        }
        $pdo->beginTransaction();

        try {
            $childTables = revert_child_tables_with_offer_id($pdo);

            if ($canDirectSubtract) {
                $orderSuffix = ($driver === 'mysql') ? " ORDER BY `offer_id` ASC" : "";
                $updOffers = $pdo->prepare("UPDATE `offers` SET `offer_id` = `offer_id` - 10000 WHERE `offer_id` > 10000{$orderSuffix}");
                $updOffers->execute();
                $updatedOffers = $updOffers->rowCount();

                foreach ($childTables as $tbl) {
                    $qTbl = revert_quote_ident($tbl);
                    $updChild = $pdo->prepare("UPDATE {$qTbl} SET `offer_id` = `offer_id` - 10000 WHERE `offer_id` > 10000");
                    $updChild->execute();
                    $updatedTables[$tbl] = $updChild->rowCount();
                }

                if (revert_table_exists($pdo, 'admin_logs')) {
                    $updLogs = $pdo->prepare("
                        UPDATE `admin_logs`
                        SET `target_id` = `target_id` - 10000
                        WHERE LOWER(COALESCE(`target_type`, '')) IN ('offer', 'offers')
                          AND `target_id` > 10000
                    ");
                    $updLogs->execute();
                    $updatedTables['admin_logs'] = $updLogs->rowCount();
                }
            } else {
                $updOffers = $pdo->prepare("UPDATE `offers` SET `offer_id` = ? WHERE `offer_id` = ?");
                foreach ($idMap as $oldId => $newId) {
                    $updOffers->execute([$newId, $oldId]);
                    $updatedOffers += $updOffers->rowCount();
                }

                foreach ($childTables as $tbl) {
                    $qTbl = revert_quote_ident($tbl);
                    $updChild = $pdo->prepare("UPDATE {$qTbl} SET `offer_id` = ? WHERE `offer_id` = ?");
                    $cnt = 0;
                    foreach ($idMap as $oldId => $newId) {
                        $updChild->execute([$newId, $oldId]);
                        $cnt += $updChild->rowCount();
                    }
                    $updatedTables[$tbl] = $cnt;
                }

                if (revert_table_exists($pdo, 'admin_logs')) {
                    $updLogs = $pdo->prepare("
                        UPDATE `admin_logs`
                        SET `target_id` = ?
                        WHERE LOWER(COALESCE(`target_type`, '')) IN ('offer', 'offers')
                          AND `target_id` = ?
                    ");
                    $cnt = 0;
                    foreach ($idMap as $oldId => $newId) {
                        $updLogs->execute([$newId, $oldId]);
                        $cnt += $updLogs->rowCount();
                    }
                    $updatedTables['admin_logs'] = $cnt;
                }
            }

            if (revert_table_exists($pdo, 'schema_migrations')) {
                $pdo->prepare("DELETE FROM `schema_migrations` WHERE `migration_key` = ?")->execute(['shift_offer_ids_after_10000']);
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

    $maxIdAfter = (int)$pdo->query("SELECT COALESCE(MAX(`offer_id`), 0) FROM `offers`")->fetchColumn();
    $targetAutoInc = max(1, $maxIdAfter + 1);
    if ($driver === 'mysql') {
        $pdo->exec("ALTER TABLE `offers` AUTO_INCREMENT = {$targetAutoInc}");
    }

    if ($updatedOffers > 0 && revert_table_exists($pdo, 'admin_logs')) {
        try {
            $pdo->prepare("
                INSERT INTO `admin_logs` (`admin_id`, `admin_name`, `action`, `target_type`, `target_id`, `target_name`, `details`, `ip_address`, `created_at`)
                VALUES (?, ?, 'offer_ids_reverted_normal', 'offers', NULL, 'Offer ID Revert', ?, ?, NOW())
            ")->execute([
                (int)($_SESSION['user_id'] ?? 0),
                (string)($_SESSION['user_name'] ?? 'Admin'),
                "Reverted {$updatedOffers} offer(s) back to normal IDs; next AUTO_INCREMENT={$targetAutoInc}",
                (string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
            ]);
        } catch (Throwable $e) {}
    }

    return [
        'status'         => empty($idMap) ? 'nothing_to_revert' : 'reverted',
        'offers_updated' => $updatedOffers,
        'id_map'         => $idMap,
        'tables_updated' => $updatedTables,
        'auto_increment' => $targetAutoInc,
    ];
}

// Allow CLI test includes without rendering HTML when defined('REVERT_LIB_ONLY')
if (!defined('REVERT_LIB_ONLY')) {
    $resultMsg = null;
    $errorMsg = null;
    $lastResult = null;

    $shouldRun = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['run_revert_ids']))
        || (isset($_GET['run']) && $_GET['run'] === '1');

    if ($shouldRun) {
        try {
            $lastResult = revert_offer_ids_from_10000($pdo);
            if ($lastResult['status'] === 'reverted') {
                $resultMsg = "Done! Reverted {$lastResult['offers_updated']} offer(s) back to normal IDs and reset Next AUTO_INCREMENT to #{$lastResult['auto_increment']}.";
            } else {
                $resultMsg = "No offers > 10,000 remained to revert. Next AUTO_INCREMENT is verified as #{$lastResult['auto_increment']}.";
            }
        } catch (Throwable $e) {
            $errorMsg = get_class($e) . ': ' . $e->getMessage() . ' (Line ' . $e->getLine() . ')';
        }
    }

    $stats = $pdo->query("
        SELECT
            COUNT(*) AS total_offers,
            SUM(CASE WHEN offer_id > 10000 THEN 1 ELSE 0 END) AS high_count,
            COALESCE(MIN(offer_id), 0) AS min_id,
            COALESCE(MAX(offer_id), 0) AS max_id
        FROM `offers`
    ")->fetch(PDO::FETCH_ASSOC);

    $stRow = $pdo->query("SHOW TABLE STATUS LIKE 'offers'")->fetch(PDO::FETCH_ASSOC);
    $autoInc = $stRow['Auto_increment'] ?? 'N/A';

    $sampleOffers = $pdo->query("SELECT offer_id, offer_name, status, visibility FROM `offers` ORDER BY offer_id ASC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Revert Offer IDs Back to Normal | Admin Console</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/admin-lte@3.2/dist/css/adminlte.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body class="bg-light p-4">
<div class="container" style="max-width: 960px;">
    <div class="card shadow-sm">
        <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
            <h4 class="mb-0"><i class="fas fa-undo mr-2"></i>Revert Offer IDs Back to Normal Sequence</h4>
            <a href="offers.php" class="btn btn-sm btn-light text-dark font-weight-bold">Back to Campaigns</a>
        </div>
        <div class="card-body">
            <?php if ($resultMsg): ?>
                <div class="alert alert-success">
                    <strong><i class="fas fa-check-circle mr-1"></i><?php echo htmlspecialchars($resultMsg); ?></strong>
                    <?php if (!empty($lastResult['tables_updated'])): ?>
                        <div class="mt-2 small">
                            <strong>Tables updated:</strong>
                            <?php foreach ($lastResult['tables_updated'] as $tbl => $cnt): ?>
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

            <div class="row text-center mb-4">
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0"><?php echo (int)($stats['total_offers'] ?? 0); ?></div>
                        <small class="text-muted">Total Offers</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0 <?php echo ((int)($stats['high_count'] ?? 0) > 0) ? 'text-danger' : 'text-success'; ?>">
                            <?php echo (int)($stats['high_count'] ?? 0); ?>
                        </div>
                        <small class="text-muted">IDs &gt; 10,000</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold mb-0"><?php echo (int)($stats['min_id'] ?? 0); ?> .. <?php echo (int)($stats['max_id'] ?? 0); ?></div>
                        <small class="text-muted">Current ID Range</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 bg-white border rounded">
                        <div class="h4 font-weight-bold text-primary mb-0"><?php echo htmlspecialchars((string)$autoInc); ?></div>
                        <small class="text-muted">Next AUTO_INCREMENT</small>
                    </div>
                </div>
            </div>

            <form method="post" class="mb-4">
                <button type="submit" name="run_revert_ids" value="1" class="btn btn-danger font-weight-bold px-4">
                    <i class="fas fa-play mr-1"></i>
                    <?php echo ((int)($stats['high_count'] ?? 0) > 0) ? 'Revert Offer IDs Back (-10,000) &amp; Reset AUTO_INCREMENT' : 'Verify &amp; Reset AUTO_INCREMENT'; ?>
                </button>
            </form>

            <h5 class="font-weight-bold">Current Offers</h5>
            <table class="table table-sm table-bordered bg-white mb-0">
                <thead class="thead-light">
                    <tr>
                        <th>Current ID</th>
                        <th>Target Normal ID</th>
                        <th>Campaign Name</th>
                        <th>Status</th>
                        <th>Visibility</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sampleOffers as $row):
                        $oid = (int)$row['offer_id'];
                        $targetOid = ($oid > 10000) ? ($oid - 10000) : $oid;
                    ?>
                    <tr>
                        <td><strong>#<?php echo $oid; ?></strong></td>
                        <td>
                            <?php if ($oid > 10000): ?>
                                <span class="badge badge-info">#<?php echo $targetOid; ?></span>
                            <?php else: ?>
                                <span class="text-success font-weight-bold">#<?php echo $oid; ?> (Normal)</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['offer_name']); ?></td>
                        <td><?php echo htmlspecialchars($row['status']); ?></td>
                        <td><?php echo htmlspecialchars($row['visibility']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
<?php
}
