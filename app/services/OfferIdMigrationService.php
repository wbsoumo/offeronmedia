<?php
/**
 * One-time safe migration service to shift existing offer IDs to 10001+
 * and ensure offers.AUTO_INCREMENT remains >= 10001.
 */

if (!defined('APP_INIT')) {
    die('Direct access not allowed');
}

/**
 * Quote a SQL identifier safely after validating alphanumeric/underscore characters.
 */
function offer_migration_quote_ident($name)
{
    $clean = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name);
    return '`' . $clean . '`';
}

/**
 * Detect whether PDO connection is using SQLite or MySQL.
 */
function offer_migration_driver(PDO $pdo)
{
    try {
        return strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
    } catch (Throwable $e) {
        return 'mysql';
    }
}

/**
 * Ensure the schema_migrations tracking table exists.
 */
function ensure_schema_migrations_table(PDO $pdo)
{
    $driver = offer_migration_driver($pdo);
    if ($driver === 'sqlite') {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS schema_migrations (
                migration_key TEXT PRIMARY KEY,
                details TEXT DEFAULT NULL,
                applied_at TEXT DEFAULT CURRENT_TIMESTAMP
            )
        ");
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `migration_key` VARCHAR(100) PRIMARY KEY,
            `details` TEXT DEFAULT NULL,
            `applied_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/**
 * Check whether the `offers` table exists in the connected database.
 */
function offer_migration_table_exists(PDO $pdo, $tableName)
{
    $driver = offer_migration_driver($pdo);
    if ($driver === 'sqlite') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$tableName]);
        return (int)$stmt->fetchColumn() > 0;
    }

    // Native MySQL prepared statements (EMULATE_PREPARES = false) reject SHOW TABLES LIKE ?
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
 * Find all existing tables that have an `offer_id` column (excluding `offers`).
 */
function offer_migration_child_tables(PDO $pdo)
{
    $knownFallback = [
        'clicks',
        'conversions',
        'affiliate_offer_approval',
        'affiliate_postbacks',
        'affiliate_offer_postbacks',
        'postback_logs',
        'affiliate_postback_logs',
        'offer_events',
        'affiliate_event_payouts',
    ];

    $driver = offer_migration_driver($pdo);
    $found = [];

    if ($driver === 'sqlite') {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $tbl) {
            if ($tbl === 'offers' || strpos($tbl, 'sqlite_') === 0) {
                continue;
            }
            $cols = $pdo->query("PRAGMA table_info(" . offer_migration_quote_ident($tbl) . ")")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($cols as $col) {
                if (($col['name'] ?? '') === 'offer_id') {
                    $found[] = $tbl;
                    break;
                }
            }
        }
        return $found;
    }

    try {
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
        $found = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Throwable $e) {
        $found = [];
    }

    if (empty($found)) {
        foreach ($knownFallback as $tbl) {
            if (offer_migration_table_exists($pdo, $tbl)) {
                try {
                    $qTbl = offer_migration_quote_ident($tbl);
                    if ($pdo->query("SHOW COLUMNS FROM {$qTbl} LIKE 'offer_id'")->fetch()) {
                        $found[] = $tbl;
                    }
                } catch (Throwable $e) {}
            }
        }
    }

    return array_values(array_unique($found));
}

/**
 * Ensure `offers.AUTO_INCREMENT` is at least max(10001, max(offer_id) + 1) on MySQL.
 */
function ensure_offers_auto_increment_above_10000(PDO $pdo)
{
    if (offer_migration_driver($pdo) !== 'mysql') {
        return null;
    }

    $maxId = (int)$pdo->query("SELECT COALESCE(MAX(offer_id), 0) FROM `offers`")->fetchColumn();
    $targetAutoInc = max(10001, $maxId + 1);

    try {
        $statusRow = $pdo->query("SHOW TABLE STATUS LIKE 'offers'")->fetch(PDO::FETCH_ASSOC);
        $currentAutoInc = isset($statusRow['Auto_increment']) ? (int)$statusRow['Auto_increment'] : 0;
        if ($currentAutoInc < $targetAutoInc) {
            $pdo->exec("ALTER TABLE `offers` AUTO_INCREMENT = {$targetAutoInc}");
            return $targetAutoInc;
        }
        return $currentAutoInc;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * One-time atomic shift of all offer IDs <= 10000 to > 10000 across `offers`,
 * all child tables containing `offer_id`, and `admin_logs`, then bump AUTO_INCREMENT >= 10001.
 *
 * Returns an associative status array describing what ran.
 */
function ensure_offer_ids_above_10000(PDO $pdo)
{
    $migrationKey = 'shift_offer_ids_after_10000';
    $driver = offer_migration_driver($pdo);

    if (!offer_migration_table_exists($pdo, 'offers')) {
        return ['status' => 'skipped_no_offers_table'];
    }

    ensure_schema_migrations_table($pdo);

    $chkStmt = $pdo->prepare("SELECT `details` FROM `schema_migrations` WHERE `migration_key` = ? LIMIT 1");
    $chkStmt->execute([$migrationKey]);
    $already = $chkStmt->fetchColumn();
    if ($already !== false) {
        $autoInc = ensure_offers_auto_increment_above_10000($pdo);
        return ['status' => 'already_applied', 'auto_increment' => $autoInc];
    }

    // Acquire MySQL advisory lock to prevent concurrent double-runs across requests
    $gotLock = true;
    if ($driver === 'mysql') {
        try {
            $lockStmt = $pdo->query("SELECT GET_LOCK('offeronmedia_shift_offer_ids_10000', 10)");
            $gotLock = ((int)$lockStmt->fetchColumn() === 1);
        } catch (Throwable $e) {
            $gotLock = true;
        }
    }

    if (!$gotLock) {
        return ['status' => 'skipped_lock_busy'];
    }

    try {
        // Re-check after acquiring lock
        $chkStmt->execute([$migrationKey]);
        if ($chkStmt->fetchColumn() !== false) {
            $autoInc = ensure_offers_auto_increment_above_10000($pdo);
            return ['status' => 'already_applied', 'auto_increment' => $autoInc];
        }

        $lowCount = (int)$pdo->query("SELECT COUNT(*) FROM `offers` WHERE `offer_id` > 0 AND `offer_id` <= 10000")->fetchColumn();
        $maxHigh  = (int)$pdo->query("SELECT COALESCE(MAX(`offer_id`), 0) FROM `offers` WHERE `offer_id` > 10000")->fetchColumn();
        $offset   = ($maxHigh > 10000) ? $maxHigh : 10000;

        $updatedOffers = 0;
        $updatedTables = [];

        if ($lowCount > 0) {
            if ($driver === 'mysql') {
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
            }
            $pdo->beginTransaction();

            try {
                $orderSuffix = ($driver === 'mysql') ? " ORDER BY `offer_id` DESC" : "";
                $updOffers = $pdo->prepare("UPDATE `offers` SET `offer_id` = `offer_id` + ? WHERE `offer_id` > 0 AND `offer_id` <= 10000{$orderSuffix}");
                $updOffers->execute([$offset]);
                $updatedOffers = $updOffers->rowCount();

                $childTables = offer_migration_child_tables($pdo);
                foreach ($childTables as $tbl) {
                    $qTbl = offer_migration_quote_ident($tbl);
                    $updChild = $pdo->prepare("UPDATE {$qTbl} SET `offer_id` = `offer_id` + ? WHERE `offer_id` > 0 AND `offer_id` <= 10000");
                    $updChild->execute([$offset]);
                    $updatedTables[$tbl] = $updChild->rowCount();
                }

                if (offer_migration_table_exists($pdo, 'admin_logs')) {
                    $updLogs = $pdo->prepare("
                        UPDATE `admin_logs`
                        SET `target_id` = `target_id` + ?
                        WHERE LOWER(COALESCE(`target_type`, '')) IN ('offer', 'offers')
                          AND `target_id` > 0
                          AND `target_id` <= 10000
                    ");
                    $updLogs->execute([$offset]);
                    $updatedTables['admin_logs'] = $updLogs->rowCount();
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

        // Bump AUTO_INCREMENT outside the transaction (ALTER TABLE commits implicitly in MySQL)
        $autoInc = ensure_offers_auto_increment_above_10000($pdo);

        $details = json_encode([
            'offset'         => $offset,
            'offers_shifted' => $updatedOffers,
            'tables_updated' => $updatedTables,
            'auto_increment' => $autoInc,
        ]);

        $insMig = $pdo->prepare("INSERT INTO `schema_migrations` (`migration_key`, `details`, `applied_at`) VALUES (?, ?, NOW())");
        $insMig->execute([$migrationKey, $details]);

        if ($updatedOffers > 0 && offer_migration_table_exists($pdo, 'admin_logs')) {
            try {
                $logStmt = $pdo->prepare("
                    INSERT INTO `admin_logs` (`admin_id`, `admin_name`, `action`, `target_type`, `target_id`, `target_name`, `details`, `ip_address`, `created_at`)
                    VALUES (0, 'System Migration', 'offer_ids_shifted_10000', 'offers', NULL, 'Offer ID Offset Migration', ?, '127.0.0.1', NOW())
                ");
                $logStmt->execute(["Shifted {$updatedOffers} offer(s) by +{$offset}; next AUTO_INCREMENT={$autoInc}"]);
            } catch (Throwable $logEx) {}
        }

        return [
            'status'         => 'applied',
            'offset'         => $offset,
            'offers_shifted' => $updatedOffers,
            'tables_updated' => $updatedTables,
            'auto_increment' => $autoInc,
        ];
    } finally {
        if ($driver === 'mysql') {
            try {
                $pdo->query("SELECT RELEASE_LOCK('offeronmedia_shift_offer_ids_10000')");
            } catch (Throwable $e) {}
        }
    }
}
