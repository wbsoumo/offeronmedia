<?php
/**
 * Database connection (PHP 7.1 compatible)
 */

if (!defined('APP_INIT')) {
    die('Direct access not allowed');
}

$DB_HOST = getenv('DB_HOST') ?: 'localhost';
$DB_NAME = getenv('DB_NAME') ?: 'connectpaw_offeronmedia';
$DB_USER = getenv('DB_USER') ?: 'connectpaw_pawan';
$DB_PASS = getenv('DB_PASS') !== false ? getenv('DB_PASS') : ']OiEKD9*FSQJPaaa';

try {
    $pdo = new PDO(
        "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    // Fallback to alternate production database credentials
    try {
        $pdo = new PDO(
            "mysql:host=localhost;dbname=zktddbzk_offeronmedia;charset=utf8mb4",
            'zktddbzk_azhar',
            'Soumojit1234@',
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
    } catch (PDOException $e2) {
        error_log('DB Connection failed: ' . $e->getMessage());
        die('Database connection error');
    }
}

/**
 * Auto-ensure all required database tables and columns exist (Self-healing schema)
 */
function auto_ensure_all_schema_tables($pdo)
{
    static $executed = false;
    if ($executed || !$pdo) {
        return;
    }
    $executed = true;

    try {
        // 1. Core and Enhancement Tables
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `roles` (
                `role_id` INT PRIMARY KEY,
                `role_name` VARCHAR(50) NOT NULL UNIQUE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `admin_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `admin_id` INT NOT NULL,
                `admin_name` VARCHAR(150) DEFAULT NULL,
                `action` VARCHAR(100) NOT NULL,
                `target_type` VARCHAR(50) DEFAULT NULL,
                `target_id` INT DEFAULT NULL,
                `target_name` VARCHAR(150) DEFAULT NULL,
                `details` TEXT DEFAULT NULL,
                `ip_address` VARCHAR(45) DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_admin` (`admin_id`),
                INDEX `idx_action` (`action`),
                INDEX `idx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `manager_permissions` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `manager_id` INT NOT NULL UNIQUE,
                `can_view_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_create_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_edit_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_approve_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_block_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_export_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_view_campaigns` TINYINT(1) NOT NULL DEFAULT 1,
                `can_assign_offers` TINYINT(1) NOT NULL DEFAULT 1,
                `can_edit_campaign_payouts` TINYINT(1) NOT NULL DEFAULT 1,
                `can_manage_campaign_access` TINYINT(1) NOT NULL DEFAULT 1,
                `can_view_affiliate_reports` TINYINT(1) NOT NULL DEFAULT 1,
                `can_view_advertiser_reports` TINYINT(1) NOT NULL DEFAULT 0,
                `can_view_campaign_reports` TINYINT(1) NOT NULL DEFAULT 1,
                `can_view_click_reports` TINYINT(1) NOT NULL DEFAULT 1,
                `can_view_all_reports` TINYINT(1) NOT NULL DEFAULT 0,
                `can_export_reports` TINYINT(1) NOT NULL DEFAULT 1,
                `can_manage_affiliates` TINYINT(1) NOT NULL DEFAULT 1,
                `can_link_tester` TINYINT(1) NOT NULL DEFAULT 1,
                `can_manage_postbacks` TINYINT(1) NOT NULL DEFAULT 1,
                `can_view_financials` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_manager_id` (`manager_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `account_managers` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT DEFAULT NULL,
                `name` VARCHAR(150) NOT NULL,
                `email` VARCHAR(150) NOT NULL,
                `skype` VARCHAR(100) DEFAULT NULL,
                `telegram` VARCHAR(100) DEFAULT NULL,
                `status` ENUM('active','inactive') DEFAULT 'active',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `affiliate_offer_approval` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `affiliate_id` INT NOT NULL,
                `offer_id` INT NOT NULL,
                `status` VARCHAR(50) NOT NULL DEFAULT 'pending',
                `custom_payout` DECIMAL(10,2) DEFAULT NULL,
                `notes` TEXT DEFAULT NULL,
                `suspended_by_user_block` TINYINT(1) NOT NULL DEFAULT 0,
                `approved_at` DATETIME DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_aff` (`affiliate_id`),
                INDEX `idx_offer` (`offer_id`),
                INDEX `idx_status` (`status`),
                UNIQUE KEY `uniq_aff_offer` (`affiliate_id`, `offer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `affiliate_postbacks` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `affiliate_id` INT NOT NULL,
                `offer_id` INT DEFAULT NULL,
                `postback_url` TEXT NOT NULL,
                `postback_type` VARCHAR(50) DEFAULT 'global',
                `postback_name` VARCHAR(100) DEFAULT NULL,
                `status` VARCHAR(20) DEFAULT 'active',
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_aff` (`affiliate_id`),
                INDEX `idx_offer` (`offer_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `postback_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `affiliate_id` INT DEFAULT NULL,
                `offer_id` INT DEFAULT NULL,
                `click_id` VARCHAR(100) DEFAULT NULL,
                `status` VARCHAR(50) DEFAULT 'success',
                `raw_request` TEXT DEFAULT NULL,
                `url` TEXT DEFAULT NULL,
                `response_code` INT DEFAULT NULL,
                `response_body` TEXT DEFAULT NULL,
                `ip_address` VARCHAR(45) DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_aff` (`affiliate_id`),
                INDEX `idx_offer` (`offer_id`),
                INDEX `idx_click` (`click_id`),
                INDEX `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `affiliate_postback_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `affiliate_id` INT NOT NULL,
                `offer_id` INT DEFAULT NULL,
                `conversion_id` INT DEFAULT NULL,
                `postback_url` TEXT NOT NULL,
                `http_code` INT DEFAULT NULL,
                `response` TEXT DEFAULT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_aff` (`affiliate_id`),
                INDEX `idx_offer` (`offer_id`),
                INDEX `idx_conv` (`conversion_id`),
                INDEX `idx_http_code` (`http_code`),
                INDEX `idx_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `error_logs` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `error_code` INT DEFAULT NULL,
                `requested_url` TEXT DEFAULT NULL,
                `referrer_url` TEXT DEFAULT NULL,
                `ip_address` VARCHAR(45) DEFAULT NULL,
                `user_agent` TEXT DEFAULT NULL,
                `user_id` INT DEFAULT NULL,
                `user_role` VARCHAR(50) DEFAULT NULL,
                `request_method` VARCHAR(10) DEFAULT NULL,
                `query_string` TEXT DEFAULT NULL,
                `channel` VARCHAR(50) DEFAULT 'system',
                `message` TEXT DEFAULT NULL,
                `context` TEXT DEFAULT NULL,
                `logged_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // 2. Insert Default Roles if empty
        $pdo->exec("
            INSERT IGNORE INTO `roles` (`role_id`, `role_name`) VALUES 
            (1, 'admin'), (2, 'manager'), (3, 'affiliate'), (4, 'advertiser');
        ");

        // 3. Ensure Columns in `users`
        $uCols = $pdo->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('skype', $uCols, true)) {
            try { $pdo->exec("ALTER TABLE `users` ADD COLUMN `skype` VARCHAR(100) DEFAULT NULL AFTER `telegram_id`"); } catch (Exception $e) {}
        }
        if (!in_array('telegram_id', $uCols, true)) {
            try { $pdo->exec("ALTER TABLE `users` ADD COLUMN `telegram_id` VARCHAR(100) DEFAULT NULL AFTER `company`"); } catch (Exception $e) {}
        }
        if (!in_array('mobile', $uCols, true)) {
            try { $pdo->exec("ALTER TABLE `users` ADD COLUMN `mobile` VARCHAR(50) DEFAULT NULL AFTER `password_hash`"); } catch (Exception $e) {}
        }
        if (!in_array('company', $uCols, true)) {
            try { $pdo->exec("ALTER TABLE `users` ADD COLUMN `company` VARCHAR(150) DEFAULT NULL AFTER `mobile`"); } catch (Exception $e) {}
        }
        if (!in_array('account_manager_id', $uCols, true)) {
            try { $pdo->exec("ALTER TABLE `users` ADD COLUMN `account_manager_id` INT DEFAULT NULL AFTER `balance`"); } catch (Exception $e) {}
        }

        // 4. Ensure Columns in `offers`
        $offColRows = $pdo->query("SHOW COLUMNS FROM `offers`")->fetchAll(PDO::FETCH_ASSOC);
        $offColMap = [];
        foreach ($offColRows as $colRow) {
            $offColMap[$colRow['Field']] = strtolower((string)($colRow['Type'] ?? ''));
        }
        $neededOfferCols = [
            'objective'           => "VARCHAR(100) DEFAULT 'conversions'",
            'kpi'                 => "TEXT DEFAULT NULL",
            'allowed_traffic'     => "TEXT DEFAULT NULL",
            'preview_url'         => "TEXT DEFAULT NULL",
            'campaign_url'        => "TEXT DEFAULT NULL",
            'conversion_tracking' => "VARCHAR(50) DEFAULT 'postback'",
            'terms_required'      => "TINYINT(1) NOT NULL DEFAULT 0",
            'payout_type'         => "VARCHAR(50) NOT NULL DEFAULT 'cpa'",
            'currency'            => "VARCHAR(10) NOT NULL DEFAULT 'USD'",
            'geo'                 => "VARCHAR(255) DEFAULT 'ALL'",
            'country'             => "VARCHAR(255) DEFAULT 'US'",
            'device_type'         => "VARCHAR(100) DEFAULT 'all'",
            'browser_targeting'   => "TEXT DEFAULT NULL",
            'daily_cap'           => "INT NOT NULL DEFAULT 0",
            'total_cap'           => "INT NOT NULL DEFAULT 0",
            'cap_type'            => "VARCHAR(20) NOT NULL DEFAULT 'conversions'",
            'start_date'          => "DATETIME DEFAULT NULL",
            'end_date'            => "DATETIME DEFAULT NULL",
            'visibility'          => "VARCHAR(50) NOT NULL DEFAULT 'public'",
            'allowed_countries'   => "TEXT DEFAULT NULL",
            'blocked_countries'   => "TEXT DEFAULT NULL",
            'postback_token'      => "VARCHAR(100) DEFAULT NULL",
            'internal_note'       => "TEXT DEFAULT NULL",
            'is_event_based'      => "TINYINT(1) NOT NULL DEFAULT 0",
            'updated_at'          => "DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
        ];
        foreach ($neededOfferCols as $colName => $colDef) {
            if (!isset($offColMap[$colName])) {
                try { $pdo->exec("ALTER TABLE `offers` ADD COLUMN `{$colName}` {$colDef}"); } catch (Exception $e) {}
            }
        }
        if (isset($offColMap['visibility']) && strpos($offColMap['visibility'], 'varchar') !== 0) {
            try { $pdo->exec("ALTER TABLE `offers` MODIFY COLUMN `visibility` VARCHAR(50) NOT NULL DEFAULT 'public'"); } catch (Exception $e) {}
        }
        if (isset($offColMap['status']) && strpos($offColMap['status'], 'varchar') !== 0) {
            try { $pdo->exec("ALTER TABLE `offers` MODIFY COLUMN `status` VARCHAR(50) NOT NULL DEFAULT 'active'"); } catch (Exception $e) {}
        }
        foreach (['objective', 'payout_type', 'conversion_tracking', 'device_type'] as $enumCol) {
            if (isset($offColMap[$enumCol]) && strpos($offColMap[$enumCol], 'enum') === 0) {
                try { $pdo->exec("ALTER TABLE `offers` MODIFY COLUMN `{$enumCol}` {$neededOfferCols[$enumCol]}"); } catch (Exception $e) {}
            }
        }
        try {
            $pdo->exec("UPDATE `offers` SET `status` = 'archived' WHERE `status` = '' OR `status` IS NULL OR `status` = '0' OR LOWER(TRIM(`status`)) LIKE 'archiv%'");
        } catch (Exception $e) {}
        try {
            // Restore any offers that were restored from archive to paused back to active
            $pdo->exec("
                UPDATE offers 
                SET status = 'active' 
                WHERE status = 'paused' 
                  AND (
                      offer_id = 3 
                      OR offer_id IN (
                          SELECT target_id FROM (
                              SELECT target_id FROM admin_logs 
                              WHERE action IN ('offer_restore', 'offers_bulk_restore')
                              ORDER BY id DESC LIMIT 50
                          ) tmp
                      )
                  )
            ");
        } catch (Exception $e) {}

        // 5. Ensure Columns in `affiliate_offer_approval`
        $aoaCols = $pdo->query("SHOW COLUMNS FROM `affiliate_offer_approval`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('suspended_by_user_block', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `suspended_by_user_block` TINYINT(1) NOT NULL DEFAULT 0 AFTER `notes`"); } catch (Exception $e) {}
        }
        if (!in_array('custom_payout', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `custom_payout` DECIMAL(10,2) DEFAULT NULL"); } catch (Exception $e) {}
        }
        if (!in_array('daily_cap', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `daily_cap` INT DEFAULT NULL AFTER `custom_payout`"); } catch (Exception $e) {}
        }
        if (!in_array('cap_type', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `cap_type` VARCHAR(20) NOT NULL DEFAULT 'conversions' AFTER `daily_cap`"); } catch (Exception $e) {}
        }
        if (!in_array('notes', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `notes` TEXT DEFAULT NULL"); } catch (Exception $e) {}
        }
        if (!in_array('approved_at', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `approved_at` DATETIME DEFAULT NULL"); } catch (Exception $e) {}
        }
        if (!in_array('payout_type', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `payout_type` VARCHAR(50) DEFAULT 'default' AFTER `status`"); } catch (Exception $e) {}
        }
        if (!in_array('created_by', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `created_by` VARCHAR(100) DEFAULT NULL AFTER `notes`"); } catch (Exception $e) {}
        }
        if (!in_array('approved_by', $aoaCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_offer_approval` ADD COLUMN `approved_by` INT DEFAULT NULL AFTER `approved_at`"); } catch (Exception $e) {}
        }

        // 6. Ensure Columns in `postback_logs`
        $pblCols = $pdo->query("SHOW COLUMNS FROM `postback_logs`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('id', $pblCols, true)) {
            $hasPk = false;
            try {
                $pk = $pdo->query("SHOW KEYS FROM `postback_logs` WHERE Key_name = 'PRIMARY'")->fetch();
                if (!empty($pk)) {
                    $hasPk = true;
                }
            } catch (Exception $e) {}

            try {
                if (!$hasPk) {
                    $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `id` INT AUTO_INCREMENT PRIMARY KEY FIRST");
                } else {
                    $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `id` INT NOT NULL AUTO_INCREMENT UNIQUE FIRST");
                }
            } catch (Exception $e) {
                try {
                    $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `id` INT DEFAULT NULL FIRST");
                } catch (Exception $e2) {}
            }
        }
        if (!in_array('raw_request', $pblCols, true)) {
            try { $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `raw_request` TEXT DEFAULT NULL AFTER `status`"); } catch (Exception $e) {}
        }
        if (!in_array('ip_address', $pblCols, true)) {
            try { $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `ip_address` VARCHAR(45) DEFAULT NULL"); } catch (Exception $e) {}
        }
        if (!in_array('created_at', $pblCols, true)) {
            try { $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP"); } catch (Exception $e) {}
        }
        if (!in_array('event_name', $pblCols, true)) {
            try { $pdo->exec("ALTER TABLE `postback_logs` ADD COLUMN `event_name` VARCHAR(100) DEFAULT NULL AFTER `status`"); } catch (Exception $e) {}
        }

        // 6b. Ensure Columns in `affiliate_postback_logs`
        try {
            $aplCols = $pdo->query("SHOW COLUMNS FROM `affiliate_postback_logs`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('event_name', $aplCols, true)) {
                $pdo->exec("ALTER TABLE `affiliate_postback_logs` ADD COLUMN `event_name` VARCHAR(100) DEFAULT NULL AFTER `conversion_id`");
            }
        } catch (Exception $e) {}

        // 6. Ensure Columns in `affiliate_postbacks`
        $apCols = $pdo->query("SHOW COLUMNS FROM `affiliate_postbacks`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('offer_id', $apCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_postbacks` ADD COLUMN `offer_id` INT DEFAULT NULL AFTER `affiliate_id`"); } catch (Exception $e) {}
        }
        if (!in_array('event_name', $apCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_postbacks` ADD COLUMN `event_name` VARCHAR(100) NOT NULL DEFAULT '' AFTER `offer_id`"); } catch (Exception $e) {}
        }
        if (!in_array('fire_status', $apCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_postbacks` ADD COLUMN `fire_status` VARCHAR(20) DEFAULT 'approved' AFTER `postback_url`"); } catch (Exception $e) {}
        }
        if (!in_array('postback_name', $apCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_postbacks` ADD COLUMN `postback_name` VARCHAR(100) DEFAULT NULL AFTER `postback_type`"); } catch (Exception $e) {}
        }
        if (!in_array('updated_at', $apCols, true)) {
            try { $pdo->exec("ALTER TABLE `affiliate_postbacks` ADD COLUMN `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`"); } catch (Exception $e) {}
        }

        // 7. Ensure `affiliate_offer_postbacks` Table (supports event_name)
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `affiliate_offer_postbacks` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `affiliate_id` INT NOT NULL,
                    `offer_id` INT NOT NULL,
                    `event_name` VARCHAR(100) NOT NULL DEFAULT '',
                    `postback_url` TEXT NOT NULL,
                    `fire_status` VARCHAR(20) DEFAULT 'approved',
                    `status` VARCHAR(20) DEFAULT 'active',
                    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    INDEX `idx_aff_offer` (`affiliate_id`, `offer_id`),
                    UNIQUE KEY `uniq_aff_offer_evt_pb` (`affiliate_id`, `offer_id`, `event_name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
            $aopCols = $pdo->query("SHOW COLUMNS FROM `affiliate_offer_postbacks`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('event_name', $aopCols, true)) {
                $pdo->exec("ALTER TABLE `affiliate_offer_postbacks` ADD COLUMN `event_name` VARCHAR(100) NOT NULL DEFAULT '' AFTER `offer_id`");
                try { $pdo->exec("ALTER TABLE `affiliate_offer_postbacks` DROP INDEX `uniq_aff_offer_pb`"); } catch (Exception $idxEx) {}
                try { $pdo->exec("ALTER TABLE `affiliate_offer_postbacks` ADD UNIQUE KEY `uniq_aff_offer_evt_pb` (`affiliate_id`, `offer_id`, `event_name`)"); } catch (Exception $idxEx2) {}
            }
        } catch (Exception $e) {}

        // 8. Ensure Event-Based Tables (`offer_events`, `affiliate_event_payouts`) and `conversions` event columns
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `offer_events` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `offer_id` INT NOT NULL,
                    `event_name` VARCHAR(100) NOT NULL,
                    `event_label` VARCHAR(150) NOT NULL,
                    `revenue` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                    `payout` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
                    `status` VARCHAR(20) NOT NULL DEFAULT 'active',
                    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY `uniq_offer_event` (`offer_id`, `event_name`),
                    INDEX `idx_offer` (`offer_id`),
                    INDEX `idx_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Exception $e) {}

        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `affiliate_event_payouts` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `affiliate_id` INT NOT NULL,
                    `offer_id` INT NOT NULL,
                    `event_id` INT NOT NULL,
                    `event_name` VARCHAR(100) NOT NULL,
                    `custom_payout` DECIMAL(10,2) NOT NULL,
                    `updated_by` VARCHAR(100) DEFAULT NULL,
                    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY `uniq_aff_offer_event` (`affiliate_id`, `offer_id`, `event_id`),
                    INDEX `idx_aff_offer` (`affiliate_id`, `offer_id`),
                    INDEX `idx_event` (`event_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Exception $e) {}

        try {
            $convCols = $pdo->query("SHOW COLUMNS FROM `conversions`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('event_id', $convCols, true)) {
                $pdo->exec("ALTER TABLE `conversions` ADD COLUMN `event_id` INT DEFAULT NULL AFTER `advertiser_id`");
            }
            if (!in_array('event_name', $convCols, true)) {
                $pdo->exec("ALTER TABLE `conversions` ADD COLUMN `event_name` VARCHAR(100) NOT NULL DEFAULT 'default' AFTER `event_id`");
                try { $pdo->exec("ALTER TABLE `conversions` ADD INDEX `idx_click_event` (`click_id`, `event_name`)"); } catch (Exception $idxEx) {}
            }
            // If legacy DB has a single-column UNIQUE index on click_id, replace with (click_id, event_name)
            $allConvIdx = $pdo->query("SHOW INDEX FROM `conversions`")->fetchAll(PDO::FETCH_ASSOC);
            $colsByKey = [];
            $uniqueKeys = [];
            foreach ($allConvIdx as $ci) {
                $kn = $ci['Key_name'] ?? '';
                $colsByKey[$kn][] = $ci['Column_name'] ?? '';
                if ((int)($ci['Non_unique'] ?? 1) === 0 && $kn !== 'PRIMARY') {
                    $uniqueKeys[$kn] = true;
                }
            }
            foreach (array_keys($uniqueKeys) as $keyName) {
                if (count($colsByKey[$keyName] ?? []) === 1 && ($colsByKey[$keyName][0] ?? '') === 'click_id') {
                    try {
                        $pdo->exec("ALTER TABLE `conversions` DROP INDEX `{$keyName}`");
                        $pdo->exec("ALTER TABLE `conversions` ADD UNIQUE KEY `uniq_click_event` (`click_id`, `event_name`)");
                    } catch (Exception $idxEx) {}
                }
            }
        } catch (Exception $e) {}

        // 6. Ensure Columns in `account_managers`
        $amCols = $pdo->query("SHOW COLUMNS FROM `account_managers`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('user_id', $amCols, true)) {
            try { $pdo->exec("ALTER TABLE `account_managers` ADD COLUMN `user_id` INT DEFAULT NULL AFTER `id`"); } catch (Exception $e) {}
        }

        // Restore offers AUTO_INCREMENT back to MAX(offer_id) + 1 if it was bumped >= 10000 while all offers remain < 10000
        try {
            $maxOfferId = (int)$pdo->query("SELECT COALESCE(MAX(`offer_id`), 0) FROM `offers`")->fetchColumn();
            $stRow = $pdo->query("SHOW TABLE STATUS LIKE 'offers'")->fetch(PDO::FETCH_ASSOC);
            $curAutoInc = isset($stRow['Auto_increment']) ? (int)$stRow['Auto_increment'] : 0;
            if ($maxOfferId < 10000 && $curAutoInc >= 10000) {
                $targetAuto = max(1, $maxOfferId + 1);
                $pdo->exec("ALTER TABLE `offers` AUTO_INCREMENT = {$targetAuto}");
            }
        } catch (Exception $e) {}

    } catch (Exception $e) {
        // Silently continue if restricted
    }
}

// Automatically ensure schema on connection
if (isset($pdo) && $pdo instanceof PDO) {
    auto_ensure_all_schema_tables($pdo);
}
