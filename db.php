<?php
/**
 * RE_LOCATE / REAV Attendance Manager — Standalone Database Connection & Schema
 * Connects directly to the dedicated `attendance_app` database (configurable via DB_NAME in .env),
 * completely decoupled from `ability_db` / `ability_app_main`.
 */

declare(strict_types=1);

date_default_timezone_set('Africa/Kigali');

if (!function_exists('getSessionCsrfToken')) {
    function getSessionCsrfToken(): string
    {
        if (!empty($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])) {
            return $_SESSION['csrf_token'];
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return (string) $_SESSION['csrf_token'];
    }
}

if (!function_exists('resolveProfileImageUrl')) {
    function resolveProfileImageUrl(?string $profileImage): ?string
    {
        $rel = trim((string) $profileImage);
        if ($rel === '') {
            return null;
        }
        if (strpos($rel, 'http://') === 0 || strpos($rel, 'https://') === 0 || strpos($rel, 'assets/') === 0) {
            return $rel;
        }
        $cleanRel = ltrim(str_replace('\\', '/', $rel), '/');
        $localPath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
        if (file_exists($localPath)) {
            return $cleanRel;
        }
        return null;
    }
}

if (!function_exists('computeInitials')) {
    function computeInitials(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        if (count($parts) >= 2) {
            return strtoupper(substr($parts[0], 0, 1) . substr($parts[count($parts) - 1], 0, 1));
        }
        return strtoupper(substr(trim($fullName), 0, 2) ?: 'CR');
    }
}

if (!function_exists('loadAppEnv')) {
    function loadAppEnv(): array
    {
        static $loaded = null;
        if (is_array($loaded)) {
            return $loaded;
        }
        $loaded = [];
        $envPath = __DIR__ . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($envPath) || !is_readable($envPath)) {
            return $loaded;
        }
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return $loaded;
        }
        foreach ($lines as $rawLine) {
            $line = trim((string) $rawLine);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $eqPos = strpos($line, '=');
            if ($eqPos === false) {
                continue;
            }
            $k = trim(substr($line, 0, $eqPos));
            $v = trim(substr($line, $eqPos + 1));
            if ($k === '') {
                continue;
            }
            if (strlen($v) >= 2 && (($v[0] === '"' && substr($v, -1) === '"') || ($v[0] === "'" && substr($v, -1) === "'"))) {
                $v = substr($v, 1, -1);
            }
            $loaded[$k] = $v;
        }
        return $loaded;
    }
}

if (!function_exists('appEnv')) {
    function appEnv(string $key, string $default = ''): string
    {
        $sysVal = getenv($key);
        if ($sysVal !== false && $sysVal !== '') {
            return (string) $sysVal;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        $dotEnv = loadAppEnv();
        if (array_key_exists($key, $dotEnv)) {
            return (string) $dotEnv[$key];
        }
        return $default;
    }
}

function getDbConnection(string &$activeDatabaseName = ''): PDO
{
    $host = trim(appEnv('DB_HOST', '127.0.0.1')) ?: '127.0.0.1';
    $port = (int) appEnv('DB_PORT', '3306');
    if ($port <= 0) {
        $port = 3306;
    }
    $user = appEnv('DB_USER', 'root');
    $pass = appEnv('DB_PASS', '');
    $targetDb = trim(appEnv('DB_NAME', 'attendance_app')) ?: 'attendance_app';

    $pdo = new PDO(
        "mysql:host={$host};port={$port};charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    try {
        $pdo->exec("SET time_zone = '+02:00'");
    } catch (Throwable $e) {}

    $safeDb = str_replace('`', '``', $targetDb);
    try {
        $pdo->exec("USE `{$safeDb}`");
    } catch (Throwable $e) {
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$safeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$safeDb}`");
    }

    $activeDatabaseName = $targetDb;
    ensureAbilitySchemaAndSeed($pdo, false);
    ensureAnalyticsAndScalingSchema($pdo);
    return $pdo;
}

function getFourTierMatrixSpec(): array
{
    return [
        'L1_VENUE_BASIC' => [
            'key' => 'L1_VENUE_BASIC',
            'code' => 'L1',
            'title' => 'Level 1 — Event Venue Crew',
            'short' => 'Event Venue Crew',
            'color' => '#16a34a',
            'badge_bg' => 'rgba(22, 163, 74, 0.14)',
            'default_roles' => ['user', 'driver', 'security'],
            'stock_access' => 'none',
            'venue_access' => 'assigned_or_all',
            'venue_Rule' => 'YES',
            'stock_rule' => 'NO',
        ],
        'L2_TECH_STAGE' => [
            'key' => 'L2_TECH_STAGE',
            'code' => 'L2',
            'title' => 'Level 2 — Technical & Stage',
            'short' => 'Technical & Stage',
            'color' => '#2563eb',
            'badge_bg' => 'rgba(37, 99, 235, 0.14)',
            'default_roles' => ['technician'],
            'stock_access' => 'assigned_or_all',
            'venue_access' => 'assigned_or_all',
            'venue_Rule' => 'YES',
            'stock_rule' => 'YES',
        ],
        'L3_STOCK_WAREHOUSE' => [
            'key' => 'L3_STOCK_WAREHOUSE',
            'code' => 'L3',
            'title' => 'Level 3 — Gate Controller & Operations',
            'short' => 'Gate Controller',
            'color' => '#d97706',
            'badge_bg' => 'rgba(217, 119, 6, 0.16)',
            'default_roles' => ['stock_controller'],
            'stock_access' => 'all',
            'venue_access' => 'all',
            'venue_Rule' => 'YES',
            'stock_rule' => 'FULL',
        ],
        'L3_STOCK_CTRL' => [
            'key' => 'L3_STOCK_CTRL',
            'code' => 'L3',
            'title' => 'Level 3 — Gate Controller & Operations',
            'short' => 'Gate Controller',
            'color' => '#d97706',
            'badge_bg' => 'rgba(217, 119, 6, 0.16)',
            'default_roles' => ['stock_controller'],
            'stock_access' => 'all',
            'venue_access' => 'all',
            'venue_Rule' => 'YES',
            'stock_rule' => 'FULL',
        ],
        'L4_ALL_ACCESS' => [
            'key' => 'L4_ALL_ACCESS',
            'code' => 'L4',
            'title' => 'Level 4 — Executive & All-Access',
            'short' => 'Executive & All-Access',
            'color' => '#dc2626',
            'badge_bg' => 'rgba(220, 38, 38, 0.15)',
            'default_roles' => ['admin', 'manager', 'stock_manager', 'tech_lead'],
            'stock_access' => 'all',
            'venue_access' => 'all',
            'venue_Rule' => 'ALL',
            'stock_rule' => 'ALL',
        ],
        'L4_EXEC_ALL' => [
            'key' => 'L4_EXEC_ALL',
            'code' => 'L4',
            'title' => 'Level 4 — Executive & All-Access',
            'short' => 'Executive & All-Access',
            'color' => '#dc2626',
            'badge_bg' => 'rgba(220, 38, 38, 0.15)',
            'default_roles' => ['admin', 'manager', 'stock_manager', 'tech_lead'],
            'stock_access' => 'all',
            'venue_access' => 'all',
            'venue_Rule' => 'ALL',
            'stock_rule' => 'ALL',
        ],
    ];
}

function ensureAbilitySchemaAndSeed(PDO $pdo, bool $forceReset = false): void
{
    static $schemaVerifiedDbs = [];
    $schemaVersion = '20261201_v31';
    $currentDb = 'default';
    try {
        $currentDb = (string) ($pdo->query("SELECT DATABASE()")->fetchColumn() ?: 'default');
    } catch (Throwable $e) {}

    if (!$forceReset && !empty($schemaVerifiedDbs[$currentDb])) {
        return;
    }
    if (!$forceReset) {
        try {
            $verSt = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'ability_schema_version' LIMIT 1");
            $verSt->execute();
            if ((string) ($verSt->fetchColumn() ?: '') === $schemaVersion) {
                $schemaVerifiedDbs[$currentDb] = true;
                return;
            }
        } catch (Throwable $e) {}
    }

    // 1. Ensure `users` table exists (if running in standalone `attendance_app` DB)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `users` (
            `id` INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(50) NOT NULL UNIQUE,
            `email` VARCHAR(100) NOT NULL UNIQUE,
            `password_hash` VARCHAR(255) DEFAULT NULL,
            `full_name` VARCHAR(100) DEFAULT NULL,
            `password` VARCHAR(255) NOT NULL DEFAULT '',
            `department` VARCHAR(50) DEFAULT NULL,
            `phone` VARCHAR(20) DEFAULT NULL,
            `bio` TEXT DEFAULT NULL,
            `profile_image` VARCHAR(500) DEFAULT NULL,
            `signature_image` VARCHAR(500) DEFAULT NULL,
            `hire_date` DATE DEFAULT NULL,
            `address` TEXT DEFAULT NULL,
            `role` VARCHAR(50) DEFAULT 'user',
            `is_active` TINYINT(1) DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            `last_login` DATETIME DEFAULT NULL,
            `last_login_ip` VARCHAR(45) DEFAULT NULL,
            `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
            `assigned_checkpoint_type` VARCHAR(30) DEFAULT NULL,
            `assigned_checkpoint_id` VARCHAR(64) DEFAULT NULL,
            `assignment_expires_at` DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ");

    // Ensure `password_hash` column exists if table already existed without it
    try {
        $hasPasswordCol = false;
        $colStmt = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'password_hash'");
        if ($colStmt && $colStmt->fetch()) {
            $hasPasswordCol = true;
        }
        if (!$hasPasswordCol) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `password_hash` VARCHAR(255) DEFAULT NULL AFTER `email`");
        }
    } catch (Throwable $e) {
    }

    // Backfill `password_hash` from legacy `password` column ONLY when `password_hash` is missing
    try {
        $pdo->exec("UPDATE `users` SET `password_hash` = `password` WHERE (`password_hash` IS NULL OR `password_hash` = '') AND `password` IS NOT NULL AND `password` != ''");
    } catch (Throwable $e) {
    }

    // 2. Ensure `user_badges` table exists
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_badges` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL UNIQUE,
            `badge_code` VARCHAR(32) NOT NULL UNIQUE,
            `rfid_uid` VARCHAR(64) DEFAULT NULL,
            `clearance_level` VARCHAR(50) NOT NULL DEFAULT 'L1_VENUE_BASIC',
            `stock_access_mode` VARCHAR(32) NOT NULL DEFAULT 'none',
            `allowed_stock_ids` TEXT DEFAULT NULL,
            `venue_access_mode` VARCHAR(32) NOT NULL DEFAULT 'assigned_only',
            `allowed_event_ids` TEXT DEFAULT NULL,
            `badge_status` VARCHAR(32) NOT NULL DEFAULT 'active',
            `emergency_contact` VARCHAR(100) DEFAULT '+250 788 000 112',
            `blood_group` VARCHAR(10) DEFAULT 'O+',
            `issued_at` DATE NOT NULL,
            `expires_at` DATE NOT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 3. Ensure `stock_locations` table exists
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `stock_locations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(120) NOT NULL,
            `code` VARCHAR(32) DEFAULT 'NDR-STK',
            `location_code` VARCHAR(32) DEFAULT 'NDR',
            `location` VARCHAR(160) DEFAULT 'Kigali, Rwanda',
            `open_time` VARCHAR(16) DEFAULT '08:00:00',
            `close_time` VARCHAR(16) DEFAULT '18:00:00',
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `terminal_pin` VARCHAR(20) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 4. Ensure `events` table exists
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `events` (
            `id` VARCHAR(64) PRIMARY KEY,
            `title` VARCHAR(160) NOT NULL,
            `location` VARCHAR(160) DEFAULT 'Kigali Convention Centre',
            `date` DATE DEFAULT NULL,
            `start_date` DATE DEFAULT NULL,
            `end_date` DATE DEFAULT NULL,
            `duration_days` INT DEFAULT 1,
            `duration_label` VARCHAR(64) DEFAULT NULL,
            `call_time` VARCHAR(32) DEFAULT '08:00',
            `project_manager` VARCHAR(120) DEFAULT 'Operations PM',
            `tech_lead` VARCHAR(120) DEFAULT 'Tech Lead',
            `assigned_technician` TEXT DEFAULT NULL,
            `terminal_pin` VARCHAR(20) DEFAULT '1234',
            `image` VARCHAR(500) DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    foreach ([
        "ALTER TABLE `events` ADD COLUMN `start_date` DATE DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `end_date` DATE DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `duration_days` INT DEFAULT 1",
        "ALTER TABLE `events` ADD COLUMN `duration_label` VARCHAR(64) DEFAULT NULL",
    ] as $alterSql) {
        try {
            $pdo->exec($alterSql);
        } catch (Throwable $e) {
            // Column already exists
        }
    }
    try {
        $pdo->exec("
            UPDATE `events`
            SET `start_date` = COALESCE(`start_date`, `date`),
                `end_date` = COALESCE(`end_date`, `start_date`, `date`),
                `duration_days` = CASE
                    WHEN `duration_days` IS NOT NULL AND `duration_days` > 0 THEN `duration_days`
                    WHEN COALESCE(`start_date`, `date`) IS NOT NULL AND COALESCE(`end_date`, `start_date`, `date`) IS NOT NULL
                        THEN GREATEST(1, DATEDIFF(COALESCE(`end_date`, `start_date`, `date`), COALESCE(`start_date`, `date`)) + 1)
                    ELSE 1
                END
            WHERE `date` IS NOT NULL AND (`start_date` IS NULL OR `end_date` IS NULL OR `duration_days` IS NULL OR `duration_days` < 1)
        ");
        $pdo->exec("
            UPDATE `events`
            SET `duration_label` = CASE
                WHEN COALESCE(`duration_days`, 1) = 1 THEN '1 day'
                ELSE CONCAT(COALESCE(`duration_days`, 1), ' days')
            END
            WHERE (`duration_label` IS NULL OR `duration_label` = '')
        ");
    } catch (Throwable $e) {}
    try {
        $emailColStmt = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'email'");
        $emailCol = $emailColStmt ? $emailColStmt->fetch(PDO::FETCH_ASSOC) : null;
        if ($emailCol && strtoupper((string) ($emailCol['Null'] ?? 'NO')) === 'NO') {
            $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `email` VARCHAR(160) NULL DEFAULT NULL");
            $pdo->exec("UPDATE `users` SET `email` = NULL WHERE `email` = ''");
        }
    } catch (Throwable $e) {}

    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `assigned_technician` TEXT DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `terminal_pin` VARCHAR(20) DEFAULT '1234'");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `image` VARCHAR(500) DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `event_coordinator` VARCHAR(120) DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `assigned_roster_json` LONGTEXT DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `geofence_radius_m` INT NOT NULL DEFAULT 200");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `checkin_policy` VARCHAR(24) NOT NULL DEFAULT 'hybrid'");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `require_visual_match` TINYINT(1) NOT NULL DEFAULT 1");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `requirements_json` LONGTEXT DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `dispatch_status` VARCHAR(64) NOT NULL DEFAULT 'draft'");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` MODIFY COLUMN `dispatch_status` VARCHAR(64) NOT NULL DEFAULT 'draft'");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `requirements_sent_by` INT DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `requirements_sent_at` DATETIME DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `tech_lead_approved` TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `tech_lead_approved_by` INT DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `tech_lead_approved_at` DATETIME DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `tech_lead_approval_note` VARCHAR(255) DEFAULT NULL");
    } catch (Throwable $e) {}
    foreach ([
        "ALTER TABLE `events` ADD COLUMN `security_manager` VARCHAR(120) DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `security_manager_approved` TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE `events` ADD COLUMN `security_manager_approved_by` INT DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `security_manager_approved_at` DATETIME DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `security_manager_approval_note` VARCHAR(255) DEFAULT NULL",
    ] as $evSmAlter) {
        try {
            $pdo->exec($evSmAlter);
        } catch (Throwable $e) {}
    }
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `created_by_id` INT DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `events` ADD COLUMN `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP");
    } catch (Throwable $e) {}
    foreach ([
        "ALTER TABLE `events` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1",
        "ALTER TABLE `events` ADD COLUMN `disabled_reason` TEXT DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `disabled_by_id` INT DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `disabled_by_name` VARCHAR(120) DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `disabled_by_role` VARCHAR(64) DEFAULT NULL",
        "ALTER TABLE `events` ADD COLUMN `disabled_at` DATETIME DEFAULT NULL",
    ] as $evDisableAlter) {
        try {
            $pdo->exec($evDisableAlter);
        } catch (Throwable $e) {}
    }
    try {
        $pdo->exec("UPDATE `events` SET `terminal_pin` = '1234' WHERE `terminal_pin` IS NULL OR `terminal_pin` = ''");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("
            UPDATE `events`
            SET `dispatch_status` = 'awaiting_approval_from_tech_lead'
            WHERE COALESCE(`tech_lead_approved`, 0) = 0
              AND `tech_lead` IS NOT NULL
              AND TRIM(`tech_lead`) != ''
              AND LOWER(TRIM(`tech_lead`)) != 'tech lead'
              AND (`dispatch_status` IS NULL OR `dispatch_status` IN ('', 'draft', 'request_sent_to_tech_lead', 'requirements_sent', 'staffing_in_progress', 'ready'))
        ");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `stock_locations` ADD COLUMN `geofence_radius_m` INT NOT NULL DEFAULT 200");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `stock_locations` ADD COLUMN `checkin_policy` VARCHAR(24) NOT NULL DEFAULT 'hybrid'");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `stock_locations` ADD COLUMN `require_visual_match` TINYINT(1) NOT NULL DEFAULT 1");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `must_change_password` TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `assigned_checkpoint_type` VARCHAR(30) DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `assigned_checkpoint_id` VARCHAR(64) DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE `users` ADD COLUMN `assignment_expires_at` DATETIME DEFAULT NULL");
    } catch (Throwable $e) {}

    // 4b. Ensure `controller_shift_requests` table exists for on-demand relief & shift swap approvals
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `controller_shift_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `checkpoint_type` VARCHAR(30) NOT NULL DEFAULT 'stock_warehouse',
            `checkpoint_id` VARCHAR(64) NOT NULL,
            `checkpoint_name` VARCHAR(160) NOT NULL,
            `requested_by_id` INT NOT NULL,
            `outgoing_controller_id` INT DEFAULT NULL,
            `replacement_controller_id` INT NOT NULL,
            `reason_type` VARCHAR(40) NOT NULL DEFAULT 'shift_swap',
            `relief_mode` VARCHAR(32) NOT NULL DEFAULT 'standard',
            `notes` TEXT DEFAULT NULL,
            `shift_start` DATETIME DEFAULT NULL,
            `shift_end` DATETIME DEFAULT NULL,
            `status` VARCHAR(24) NOT NULL DEFAULT 'pending',
            `reviewed_by_id` INT DEFAULT NULL,
            `reviewed_at` DATETIME DEFAULT NULL,
            `review_notes` TEXT DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
    try {
        $pdo->exec("ALTER TABLE `controller_shift_requests` ADD COLUMN `relief_mode` VARCHAR(32) NOT NULL DEFAULT 'standard'");
    } catch (Throwable $e) {}

    // 4c. Geo-Fenced QR Temporary Relief Tokens & TOTP Authenticator Secrets
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `relief_qr_tokens` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `shift_request_id` INT NOT NULL,
            `token_hash` CHAR(64) NOT NULL UNIQUE,
            `checkpoint_type` VARCHAR(30) NOT NULL DEFAULT 'stock_warehouse',
            `checkpoint_id` VARCHAR(64) NOT NULL,
            `checkpoint_name` VARCHAR(160) NOT NULL,
            `assigned_user_id` INT NOT NULL,
            `require_totp` TINYINT(1) NOT NULL DEFAULT 1,
            `require_geofence` TINYINT(1) NOT NULL DEFAULT 1,
            `geofence_radius_m` INT NOT NULL DEFAULT 200,
            `expires_at` DATETIME NOT NULL,
            `redeemed_at` DATETIME DEFAULT NULL,
            `redeemed_by_id` INT DEFAULT NULL,
            `verified_lat` DECIMAL(10,6) DEFAULT NULL,
            `verified_lng` DECIMAL(10,6) DEFAULT NULL,
            `distance_m` INT DEFAULT NULL,
            `override_used` TINYINT(1) NOT NULL DEFAULT 0,
            `created_by_id` INT NOT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_totp_secrets` (
            `user_id` INT PRIMARY KEY,
            `secret_base32` VARCHAR(64) NOT NULL,
            `is_enabled` TINYINT(1) NOT NULL DEFAULT 0,
            `verified_at` DATETIME DEFAULT NULL,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 4d. Anti-Shadowing QR Access: Trusted Device Bindings, Rotating Venue Challenges & Single-Use Nonces
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_trusted_devices` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `device_token_hash` CHAR(64) NOT NULL UNIQUE,
            `device_label` VARCHAR(120) DEFAULT 'Mobile Device',
            `user_agent` VARCHAR(255) DEFAULT NULL,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `bound_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `last_seen_at` DATETIME DEFAULT NULL,
            `revoked_by_id` INT DEFAULT NULL,
            `revoked_at` DATETIME DEFAULT NULL,
            INDEX `idx_utd_user` (`user_id`, `is_active`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `venue_qr_challenges` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `token_hash` CHAR(64) NOT NULL UNIQUE,
            `checkpoint_type` VARCHAR(30) NOT NULL DEFAULT 'event_venue',
            `checkpoint_id` VARCHAR(64) NOT NULL,
            `checkpoint_name` VARCHAR(160) NOT NULL,
            `issued_by_id` INT DEFAULT 0,
            `expires_at` DATETIME NOT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_vqc_exp` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `qr_scan_nonces` (
            `nonce_hash` CHAR(64) PRIMARY KEY,
            `user_id` INT NOT NULL,
            `token_kind` VARCHAR(24) NOT NULL DEFAULT 'pass',
            `checkpoint_type` VARCHAR(30) DEFAULT NULL,
            `checkpoint_id` VARCHAR(64) DEFAULT NULL,
            `consumed_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `expires_at` DATETIME NOT NULL,
            INDEX `idx_qsn_exp` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 4e. Random Roll-Call Sessions & Entries
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `roll_call_sessions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `checkpoint_type` VARCHAR(30) NOT NULL DEFAULT 'all',
            `checkpoint_id` VARCHAR(64) DEFAULT 'all',
            `checkpoint_name` VARCHAR(160) NOT NULL DEFAULT 'All Checkpoints',
            `triggered_by_id` INT NOT NULL,
            `selection_mode` VARCHAR(24) NOT NULL DEFAULT 'random_count',
            `sample_value` INT NOT NULL DEFAULT 5,
            `require_geo_or_qr` TINYINT(1) NOT NULL DEFAULT 1,
            `auto_checkout_on_miss` TINYINT(1) NOT NULL DEFAULT 1,
            `deadline_at` DATETIME NOT NULL,
            `status` VARCHAR(24) NOT NULL DEFAULT 'active',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `closed_at` DATETIME DEFAULT NULL,
            INDEX `idx_rcs_status` (`status`, `deadline_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `roll_call_entries` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `session_id` INT NOT NULL,
            `user_id` INT NOT NULL,
            `checkpoint_type` VARCHAR(30) NOT NULL,
            `checkpoint_id` VARCHAR(64) NOT NULL,
            `checkpoint_name` VARCHAR(160) NOT NULL,
            `status` VARCHAR(24) NOT NULL DEFAULT 'pending',
            `verification_method` VARCHAR(32) DEFAULT NULL,
            `verified_by_id` INT DEFAULT NULL,
            `verified_lat` DECIMAL(10,6) DEFAULT NULL,
            `verified_lng` DECIMAL(10,6) DEFAULT NULL,
            `distance_m` INT DEFAULT NULL,
            `auto_checkout_log_id` INT DEFAULT NULL,
            `verified_at` DATETIME DEFAULT NULL,
            `notes` VARCHAR(255) DEFAULT NULL,
            UNIQUE KEY `uniq_rc_session_user` (`session_id`, `user_id`),
            INDEX `idx_rce_user` (`user_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 4f. Event Dispatch Handshake: Crew Confirmation, Support Staff Requests & Action Audit Logs
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `event_crew_assignments` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `event_id` VARCHAR(64) NOT NULL,
            `user_id` INT NOT NULL,
            `branch_dept` VARCHAR(48) NOT NULL DEFAULT 'Sound',
            `role_slot` VARCHAR(80) DEFAULT NULL,
            `assigned_by_id` INT DEFAULT 1,
            `confirmation_status` VARCHAR(24) NOT NULL DEFAULT 'pending',
            `decline_reason` VARCHAR(255) DEFAULT NULL,
            `assigned_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `responded_at` DATETIME DEFAULT NULL,
            UNIQUE KEY `uniq_eca_event_user` (`event_id`, `user_id`),
            INDEX `idx_eca_user` (`user_id`, `confirmation_status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `event_support_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `event_id` VARCHAR(64) NOT NULL,
            `requested_by_id` INT NOT NULL,
            `requested_roles_json` TEXT NOT NULL,
            `notes` TEXT DEFAULT NULL,
            `status` VARCHAR(24) NOT NULL DEFAULT 'pending',
            `fulfilled_by_id` INT DEFAULT NULL,
            `assigned_user_ids_json` TEXT DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `fulfilled_at` DATETIME DEFAULT NULL,
            INDEX `idx_esr_event` (`event_id`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `event_dispatch_logs` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `event_id` VARCHAR(64) NOT NULL,
            `actor_id` INT NOT NULL,
            `actor_role` VARCHAR(50) NOT NULL,
            `action_type` VARCHAR(50) NOT NULL,
            `summary` VARCHAR(255) NOT NULL,
            `payload_json` TEXT DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_edl_event` (`event_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `event_dept_confirmations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `event_id` VARCHAR(64) NOT NULL,
            `user_id` INT NOT NULL,
            `department` VARCHAR(64) NOT NULL DEFAULT 'General',
            `confirmation_status` VARCHAR(32) NOT NULL DEFAULT 'confirmed',
            `comment` TEXT NOT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_edc_event` (`event_id`, `id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    ensureDepartmentsTable($pdo);

    // 5. Ensure `attendance_logs` table exists
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `attendance_logs` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `badge_code` VARCHAR(32) NOT NULL,
            `checkpoint_type` ENUM('stock_warehouse','event_venue','main_office') NOT NULL DEFAULT 'event_venue',
            `checkpoint_id` INT NOT NULL DEFAULT 1,
            `checkpoint_name` VARCHAR(150) NOT NULL,
            `scan_action` ENUM('check_in','check_out','access_verify') NOT NULL DEFAULT 'check_in',
            `access_status` ENUM('granted','denied') NOT NULL DEFAULT 'granted',
            `denial_reason` VARCHAR(255) DEFAULT NULL,
            `punctuality_status` VARCHAR(50) NOT NULL DEFAULT 'on_time',
            `scanned_by` INT DEFAULT 1,
            `override_by` INT DEFAULT NULL,
            `override_reason` VARCHAR(255) DEFAULT NULL,
            `checkin_method` VARCHAR(32) NOT NULL DEFAULT 'badge_scan',
            `verified_lat` DECIMAL(10,6) DEFAULT NULL,
            `verified_lng` DECIMAL(10,6) DEFAULT NULL,
            `distance_m` INT DEFAULT NULL,
            `device_id` INT DEFAULT NULL,
            `notes` VARCHAR(255) DEFAULT NULL,
            `scanned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `attendance_logs`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('override_by', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `override_by` INT NULL AFTER `scanned_by`");
        }
        if (!in_array('override_reason', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `override_reason` VARCHAR(255) NULL AFTER `override_by`");
        }
        if (!in_array('checkin_method', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `checkin_method` VARCHAR(32) NOT NULL DEFAULT 'badge_scan' AFTER `override_reason`");
        }
        if (!in_array('verified_lat', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `verified_lat` DECIMAL(10,6) NULL AFTER `checkin_method`");
        }
        if (!in_array('verified_lng', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `verified_lng` DECIMAL(10,6) NULL AFTER `verified_lat`");
        }
        if (!in_array('distance_m', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `distance_m` INT NULL AFTER `verified_lng`");
        }
        if (!in_array('device_id', $cols, true)) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD COLUMN `device_id` INT NULL AFTER `distance_m`");
        }
        $pdo->exec("ALTER TABLE `attendance_logs` MODIFY COLUMN `punctuality_status` VARCHAR(50) NOT NULL DEFAULT 'on_time'");
    } catch (Throwable $e) {}

    // 6. Ensure `access_clearance_levels` table exists
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `access_clearance_levels` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `level_key` VARCHAR(64) NOT NULL UNIQUE,
            `code` VARCHAR(16) NOT NULL,
            `title` VARCHAR(255) NOT NULL,
            `short_name` VARCHAR(100) DEFAULT NULL,
            `color` VARCHAR(32) DEFAULT '#4f46e5',
            `bg` VARCHAR(64) DEFAULT '#f8fafc',
            `border` VARCHAR(64) DEFAULT '#e2e8f0',
            `badge_bg` VARCHAR(255) DEFAULT 'rgba(79, 70, 229, 0.15)',
            `icon` VARCHAR(64) DEFAULT 'fa-shield-halved',
            `description` TEXT DEFAULT NULL,
            `default_stock_access` VARCHAR(32) DEFAULT 'all',
            `default_venue_access` VARCHAR(32) DEFAULT 'all',
            `venue_rule` VARCHAR(50) DEFAULT 'YES',
            `stock_rule` VARCHAR(50) DEFAULT 'NO',
            `sort_order` INT DEFAULT 0,
            `is_system` TINYINT(1) DEFAULT 0,
            `is_active` TINYINT(1) DEFAULT 1,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    try { $pdo->exec("ALTER TABLE `access_clearance_levels` ADD COLUMN `venue_rule` VARCHAR(50) DEFAULT 'YES'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE `access_clearance_levels` ADD COLUMN `stock_rule` VARCHAR(50) DEFAULT 'NO'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE `access_clearance_levels` ADD COLUMN `is_system` TINYINT(1) DEFAULT 0"); } catch (Throwable $e) {}

    // 8b. Ensure `user_notification_reads` table exists for persistent topbar alert read state
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `user_notification_reads` (
            `user_id` INT NOT NULL,
            `notif_id` VARCHAR(160) NOT NULL,
            `read_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`user_id`, `notif_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 8c. Ensure `security_rate_limits` table exists for login & terminal PIN brute-force protection
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `security_rate_limits` (
            `rate_key` VARCHAR(160) PRIMARY KEY,
            `attempts` INT NOT NULL DEFAULT 0,
            `first_attempt_at` DATETIME NOT NULL,
            `blocked_until` DATETIME DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 8d. Add composite/lookup indexes for scale on attendance_logs & user_badges
    $ensureIndex = static function (string $table, string $indexName, string $colsSql) use ($pdo): void {
        try {
            $chk = $pdo->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = ?");
            $chk->execute([$indexName]);
            if (!$chk->fetch()) {
                $pdo->exec("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$colsSql})");
            }
        } catch (Throwable $e) {}
    };
    $ensureIndex('attendance_logs', 'idx_att_scanned_cp', '`scanned_at`, `checkpoint_type`, `checkpoint_id`');
    $ensureIndex('attendance_logs', 'idx_att_user_scanned', '`user_id`, `scanned_at`');
    $ensureIndex('user_badges', 'idx_badge_code', '`badge_code`');

    // Seed default access_clearance_levels if empty
    $clrCount = (int) $pdo->query("SELECT COUNT(*) FROM `access_clearance_levels`")->fetchColumn();
    if ($clrCount === 0) {
        $pdo->exec("
            INSERT INTO `access_clearance_levels`
              (`level_key`, `code`, `title`, `short_name`, `color`, `bg`, `border`, `badge_bg`, `icon`, `description`, `default_stock_access`, `default_venue_access`, `venue_rule`, `stock_rule`, `sort_order`, `is_system`, `is_active`)
            VALUES
              ('L1_VENUE_BASIC', 'L1', 'Level 1 — Event Venue Crew', 'Event Venue Crew', '#16a34a', '#f8fafc', '#e2e8f0', 'rgba(22, 163, 74, 0.14)', 'fa-location-dot', 'Standard crew access restricted strictly to assigned Event Venues during scheduled calltimes.', 'none', 'assigned_or_all', 'YES', 'NO', 1, 1, 1),
              ('L2_TECH_STAGE', 'L2', 'Level 2 — Technical & Stage', 'Technical & Stage', '#2563eb', '#f8fafc', '#e2e8f0', 'rgba(37, 99, 235, 0.14)', 'fa-sliders', 'Access to Technical Stage areas, FOH/Backstage at assigned Event Venues, and designated Facility Gates.', 'assigned_or_all', 'assigned_or_all', 'YES', 'YES', 2, 1, 1),
              ('L3_STOCK_WAREHOUSE', 'L3', 'Level 3 — Gate Controller & Operations', 'Gate Controller', '#d97706', '#f8fafc', '#e2e8f0', 'rgba(217, 119, 6, 0.16)', 'fa-warehouse', 'Full access to authorized Facility Checkpoints, Gate Terminals, and Assigned Event Venues.', 'all', 'all', 'YES', 'FULL', 3, 1, 1),
              ('L4_ALL_ACCESS', 'L4', 'Level 4 — Executive & All-Access', 'Executive & All-Access', '#dc2626', '#fef2f2', '#fecaca', 'rgba(220, 38, 38, 0.15)', 'fa-shield-halved', 'Unrestricted 24/7 entry to all Facilities, Production Sites, Backstage Technical Zones, and Event Venues.', 'all', 'all', 'ALL', 'ALL', 4, 1, 1)
        ");
    }

    // Ensure `image` column exists on stock_locations if missing
    try {
        $pdo->exec("ALTER TABLE `stock_locations` ADD COLUMN `image` VARCHAR(500) DEFAULT NULL");
    } catch (Throwable $e) {}

    // Ensure `terminal_pin` and map coordinate columns exist on stock_locations & events
    foreach (['stock_locations', 'events'] as $geoTable) {
        try { $pdo->exec("ALTER TABLE `{$geoTable}` ADD COLUMN `lat` DECIMAL(10,6) DEFAULT NULL"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE `{$geoTable}` ADD COLUMN `lng` DECIMAL(10,6) DEFAULT NULL"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE `{$geoTable}` ADD COLUMN `map_x` DECIMAL(5,2) DEFAULT NULL"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE `{$geoTable}` ADD COLUMN `map_y` DECIMAL(5,2) DEFAULT NULL"); } catch (Throwable $e) {}
    }
    try {
        $pdo->exec("ALTER TABLE `stock_locations` ADD COLUMN `terminal_pin` VARCHAR(20) DEFAULT NULL");
    } catch (Throwable $e) {}
    try {
        $pdo->exec("UPDATE `stock_locations` SET `lat` = -1.9465, `lng` = 30.1585, `map_x` = 84.0, `map_y` = 20.0 WHERE `lat` IS NULL AND (`name` LIKE '%Ndera%' OR `code` = 'NDR-STK')");
        $pdo->exec("UPDATE `stock_locations` SET `lat` = -1.9516, `lng` = 30.1153, `map_x` = 74.0, `map_y` = 67.0 WHERE `lat` IS NULL AND (`name` LIKE '%BK Arena%' OR `code` = 'BKA-STK')");
        $pdo->exec("UPDATE `stock_locations` SET `lat` = -1.9547, `lng` = 30.0928, `map_x` = 42.5, `map_y` = 20.0 WHERE `lat` IS NULL AND (`name` LIKE '%KCC%' OR `name` LIKE '%Convention%' OR `code` = 'KCC-STK')");
        $pdo->exec("UPDATE `events` SET `lat` = -1.9546, `lng` = 30.0927, `map_x` = 48.0, `map_y` = 40.0 WHERE `lat` IS NULL AND (`title` LIKE '%KCC%' OR `location` LIKE '%Convention%')");
        $pdo->exec("UPDATE `events` SET `lat` = -1.9515, `lng` = 30.1151, `map_x` = 70.0, `map_y` = 44.0 WHERE `lat` IS NULL AND (`title` LIKE '%BK Arena%' OR `location` LIKE '%BK Arena%')");
        $pdo->exec("UPDATE `events` SET `lat` = -1.9332, `lng` = 30.2055, `map_x` = 87.0, `map_y` = 48.0 WHERE `lat` IS NULL AND (`title` LIKE '%Intare%' OR `location` LIKE '%Intare%')");
        $pdo->exec("UPDATE `events` SET `lat` = -1.9489, `lng` = 30.0628, `map_x` = 16.0, `map_y` = 66.0 WHERE `lat` IS NULL AND (`title` LIKE '%Marriott%' OR `location` LIKE '%Marriott%')");
    } catch (Throwable $e) {}

    // Seed stock_locations if empty
    $stockCount = (int) $pdo->query("SELECT COUNT(*) FROM `stock_locations`")->fetchColumn();
    if ($stockCount === 0 || $forceReset) {
        $pdo->exec("
            INSERT IGNORE INTO `stock_locations` (`id`, `name`, `code`, `location_code`, `location`, `open_time`, `close_time`, `is_active`, `terminal_pin`) VALUES
            (1, 'Ndera Warehouse', 'NDR-STK', 'NDR', 'Ndera Central Logistics Hub', '08:00:00', '18:00:00', 1, '247365'),
            (2, 'BK Arena Stock', 'BKA-STK', 'BKA', 'BK Arena Technical Vault', '08:00:00', '18:00:00', 1, '67890'),
            (3, 'KCC Stock', 'KCC-STK', 'KCC', 'Kigali Convention Centre Stock', '08:00:00', '18:00:00', 1, '12345')
        ");
    }

    // Backfill dedicated warehouse PINs when terminal_pin is unset
    try {
        $pdo->exec("UPDATE `stock_locations` SET `terminal_pin` = '247365' WHERE (`terminal_pin` IS NULL OR `terminal_pin` = '') AND (`code` = 'NDR-STK' OR `location_code` = 'NDR' OR `name` LIKE '%Ndera%')");
        $pdo->exec("UPDATE `stock_locations` SET `terminal_pin` = '67890' WHERE (`terminal_pin` IS NULL OR `terminal_pin` = '') AND (`code` = 'BKA-STK' OR `location_code` = 'BKA' OR `name` LIKE '%BK Arena%')");
        $pdo->exec("UPDATE `stock_locations` SET `terminal_pin` = '12345' WHERE (`terminal_pin` IS NULL OR `terminal_pin` = '') AND (`code` = 'KCC-STK' OR `location_code` = 'KCC' OR `name` LIKE '%KCC%' OR `name` LIKE '%Kigali Convention%')");
        $pdo->exec("UPDATE `stock_locations` SET `terminal_pin` = '1234' WHERE `terminal_pin` IS NULL OR `terminal_pin` = ''");
    } catch (Throwable $e) {}

    // Ensure app_settings exists so one-time event seed flags persist across full deletions
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `app_settings` (
                `setting_key` VARCHAR(64) PRIMARY KEY,
                `setting_value` TEXT DEFAULT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
    } catch (Throwable $e) {}

    $eventsSeededFlag = false;
    try {
        $sfStmt = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'events_seeded_v1' LIMIT 1");
        $sfStmt->execute();
        $eventsSeededFlag = ((string) $sfStmt->fetchColumn() === '1');
    } catch (Throwable $e) {}

    // Seed sample events ONLY once (or on explicit factory reset), never respawning after user deletes all events
    $eventCount = (int) $pdo->query("SELECT COUNT(*) FROM `events`")->fetchColumn();
    if ($eventCount > 0 && !$eventsSeededFlag && !$forceReset) {
        try {
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('events_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
            $eventsSeededFlag = true;
        } catch (Throwable $e) {}
    }
    if (($eventCount === 0 && !$eventsSeededFlag) || $forceReset) {
        $today = date('Y-m-d');
        $stmtEv = $pdo->prepare("
            INSERT IGNORE INTO `events` (`id`, `title`, `location`, `date`, `call_time`, `project_manager`, `tech_lead`, `assigned_technician`) VALUES
            ('1001', 'World Bank Summit — KCC', 'Kigali Convention Centre', ?, '08:00', 'Uwineza Gisele', 'Musirikare Leonce', '[6, 8, 9, 11]'),
            ('1002', 'Move Afrika Tour — BK Arena', 'BK Arena Main Stage', ?, '08:30', 'Diane Iradukunda', 'Hirwa Jean de Dieu', '[6, 12, 15]'),
            ('1003', 'African Leadership Forum', 'Intare Conference Arena', ?, '09:00', 'Uwineza Gisele', 'Musirikare Leonce', '[9, 11]'),
            ('1004', 'Gala Dinner — Marriott Hotel', 'Kigali Marriott Hotel', ?, '10:00', 'Diane Iradukunda', 'Hirwa Jean de Dieu', '[8, 19]')
        ");
        $stmtEv->execute([$today, $today, $today, $today]);
        try {
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('events_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        } catch (Throwable $e) {}
    }

    // Seed `users` ONLY when completely empty (never inject/overwrite existing `ability_db.users`)
    seedUsersTableIfEmpty($pdo);

    // Ensure every user has a `user_badges` row with `REW-BADGE-XXXX` format if missing
    $users = $pdo->query("SELECT `id`, `username`, `full_name`, `role`, `is_active` FROM `users` ORDER BY `id` ASC")->fetchAll();
    $stockIds = $pdo->query("SELECT `id` FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC")->fetchAll(PDO::FETCH_COLUMN);
    $stockIdsInt = array_map('intval', $stockIds ?: [1, 2, 3]);

    $badgeCheckStmt = $pdo->prepare("SELECT `id` FROM `user_badges` WHERE `user_id` = ?");
    $badgeInsStmt = $pdo->prepare("
        INSERT IGNORE INTO `user_badges`
          (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `allowed_stock_ids`, `venue_access_mode`, `allowed_event_ids`, `badge_status`, `issued_at`, `expires_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    foreach ($users as $u) {
        $uid = (int) $u['id'];
        $badgeCheckStmt->execute([$uid]);
        if ($badgeCheckStmt->fetchColumn()) {
            continue;
        }
        $role = strtolower(trim((string) ($u['role'] ?? 'user')));
        $badgeCode = 'REW-BADGE-' . str_pad((string) $uid, 4, '0', STR_PAD_LEFT);
        $rfid = 'RFID-88' . str_pad((string) $uid, 2, '0', STR_PAD_LEFT);

        if (in_array($role, ['admin', 'administrator', 'manager', 'project_manager', 'event_coordinator', 'stock_manager', 'tech_lead', 'technical_lead', 'security_manager'], true)) {
            $lvl = 'L4_ALL_ACCESS';
            $sMode = 'all';
            $vMode = 'all';
        } elseif ($role === 'stock_controller') {
            $lvl = 'L3_STOCK_WAREHOUSE';
            $sMode = 'all';
            $vMode = 'all';
        } elseif ($role === 'technician') {
            $lvl = 'L2_TECH_STAGE';
            $sMode = 'all';
            $vMode = 'all';
        } else {
            $lvl = 'L1_VENUE_BASIC';
            $sMode = 'none';
            $vMode = 'all';
        }

        $status = ((int) ($u['is_active'] ?? 1) === 1) ? 'active' : 'suspended';
        $badgeInsStmt->execute([
            $uid,
            $badgeCode,
            $rfid,
            $lvl,
            $sMode,
            json_encode($stockIdsInt),
            $vMode,
            json_encode([1001, 1002, 1003, 1004]),
            $status,
            date('Y-01-01'),
            date('Y-12-31', strtotime('+1 year')),
        ]);
    }

    if ($forceReset) {
        try {
            $pdo->exec("TRUNCATE TABLE `attendance_logs`");
        } catch (Throwable $e) {
            $pdo->exec("DELETE FROM `attendance_logs`");
        }
    }
    // Attendance logs are never auto-seeded on connection so resets persist permanently.
    try {
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('ability_schema_version', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")->execute([$schemaVersion]);
        $schemaVerifiedDbs[$currentDb] = true;
    } catch (Throwable $e) {}
}

function seedSampleAttendanceLogs(PDO $pdo, array $users = []): void
{
    if (empty($users)) {
        $users = $pdo->query("SELECT `id`, `username`, `full_name`, `role`, `is_active` FROM `users` ORDER BY `id` ASC")->fetchAll();
    }
    if (empty($users)) {
        return;
    }

    $stocks = $pdo->query("SELECT `id`, `name` FROM `stock_locations` ORDER BY `id` ASC")->fetchAll();
    $firstStockId = (int) ($stocks[0]['id'] ?? 1);
    $firstStockName = (string) ($stocks[0]['name'] ?? 'Ndera Warehouse');

    $evts = $pdo->query("SELECT `id`, `title`, `location` FROM `events` ORDER BY `id` ASC LIMIT 4")->fetchAll();
    $firstVenueId = isset($evts[0]['id']) && is_numeric($evts[0]['id']) ? (int) $evts[0]['id'] : 1001;
    $firstVenueName = !empty($evts[0]['title']) ? $evts[0]['title'] : 'Kigali Convention Centre';

    $todayStr = date('Y-m-d');
    $logIns = $pdo->prepare("
        INSERT INTO `attendance_logs`
          (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `notes`, `scanned_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
    ");

    $seedScans = [
        [0, 'event_venue', $firstVenueId, $firstVenueName, 'check_in', 'granted', null, 'early', 'Executive inspection arrival', $todayStr . ' 07:45:12'],
        [1, 'stock_warehouse', $firstStockId, $firstStockName, 'check_in', 'granted', null, 'on_time', 'Stock controller shift open', $todayStr . ' 07:52:08'],
        [5, 'stock_warehouse', $firstStockId, $firstStockName, 'check_in', 'granted', null, 'on_time', 'Morning shift check-in & batch load at Ndera Warehouse', $todayStr . ' 08:14:22'],
        [2, 'event_venue', $firstVenueId, $firstVenueName, 'check_in', 'granted', null, 'on_time', 'Audio FOH setup call-time', $todayStr . ' 08:02:40'],
        [4, 'event_venue', $firstVenueId, $firstVenueName, 'check_in', 'granted', null, 'late', 'Video LED wall crew check-in', $todayStr . ' 08:27:19'],
        [5, 'stock_warehouse', $firstStockId, $firstStockName, 'check_out', 'granted', null, 'on_time', 'Transit departure → Transferred to ' . $firstVenueName, $todayStr . ' 11:30:15'],
        [3, 'stock_warehouse', $firstStockId, $firstStockName, 'access_verify', 'denied', 'Level 1 (Venue Crew) is not authorized for Stock Warehouses', 'n/a', 'Attempted entry at Ndera Warehouse gate', $todayStr . ' 08:41:05'],
        [2, 'event_venue', $firstVenueId, $firstVenueName, 'check_out', 'granted', null, 'on_time', 'Soundcheck wrap check-out', $todayStr . ' 12:18:44'],
        [5, 'event_venue', $firstVenueId, $firstVenueName, 'check_in', 'granted', null, 'on_time', 'Arrived on site from ' . $firstStockName, $todayStr . ' 12:45:00'],
    ];

    foreach ($seedScans as $s) {
        $uRow = $users[$s[0]] ?? $users[0];
        $uId = (int) $uRow['id'];
        $bStmt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ?");
        $bStmt->execute([$uId]);
        $bCode = (string) ($bStmt->fetchColumn() ?: ('REW-BADGE-' . str_pad((string) $uId, 4, '0', STR_PAD_LEFT)));

        $logIns->execute([
            $uId,
            $bCode,
            $s[1],
            $s[2],
            $s[3],
            $s[4],
            $s[5],
            $s[6],
            $s[7],
            $s[8],
            $s[9],
        ]);
    }
}

function seedUsersTableIfEmpty(PDO $pdo): void
{
    try {
        $existingCount = (int) $pdo->query("SELECT COUNT(*) FROM `users`")->fetchColumn();
        if ($existingCount > 0) {
            return;
        }
    } catch (Throwable $e) {
        return;
    }

    $seedRows = [
        [1, 'sys_admin', 'admin@ability.com', '$2y$10$r00fY4ABmJUGORsi6Mwf8OzMbvRBfLpJC0V3N1BGrfvfWHcv88XVq', 'System Administrator', '$2y$10$sB9Nb6XRK/r7y4GAh35IOeyQ0zUu84/zeFbydtrjZ3QKhFtIweT/6', 'Production', '+250 788 100 001', null, null, null, 'admin', 1, '2026-01-01 16:53:20', '2026-11-11 21:30:36', null, null, 0, null, null, null],
        [2, 'kayonga', 'kayonga70@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'kayonga', '$2y$10$sB9Nb6XRK/r7y4GAh35IOeyQ0zUu84/zeFbydtrjZ3QKhFtIweT/6', 'Video', 'kayonga', '', 'uploads/profiles/profile_2_1789409080.png', 'uploads/signatures/signature_2_1789408133.png', 'admin', 1, '2026-01-01 16:59:20', '2026-11-16 13:32:09', '2026-11-14 08:45:18', '127.0.0.1', 0, null, null, null],
        [3, 'prince_lorenzo', 'princen@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Niyonase Prince', '$2y$10$DgrY/mVGXeIbIcieqyzYsec.023.cCZWqN9N/XaJ.IUk2X4Z1CL.a', 'Warehouse', '+250 788 100 003', '', 'uploads/profiles/profile_3_1789409415.png', 'uploads/signatures/signature_3_1789409611.png', 'stock_controller', 1, '2026-01-03 13:46:54', '2026-11-16 13:18:00', null, null, 0, null, null, '2026-11-17 10:42:00'],
        [6, 'patricn', 'patrickn26@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Patrick NYIRIMBIBI', '$2y$10$B4X5Y.QnlDxAW85iU9fwE.N8AX3fTYjQ.0nSTvKLn8tqinpq69/fm', 'Video', '+250 788 100 006', null, 'uploads/profiles/profile_6_1793873223_6ddd8c4c.jpeg', 'uploads/signatures/signature_6_1793790752_d50986b4.png', 'technician', 1, '2026-01-14 08:55:42', '2026-11-16 13:32:06', '2026-11-03 18:59:36', '::1', 0, null, null, null],
        [7, 'kayongar', 'kayonga80@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', '', '$2y$10$6SYlge82L3jA6kbjV/s44usjesF9P4KUSbdYG48d3h/.1tZsAITLm', 'video', '', null, null, null, 'user', 1, '2026-10-25 13:16:27', '2026-11-14 23:33:57', '2026-10-25 15:20:07', '127.0.0.1', 0, null, null, null],
        [8, 'bembelezav', 'bembelezav@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Bembeleza Valentin', '$2y$10$DuEXnW11SWexuVP85FHHGOvuK0/Z3qZKBnqxkVUVRdJlzm4i7l7Sa', 'Warehouse', '+250 787 162 517', null, 'uploads/profiles/profile_8_1793868947_5f097523.jpg', null, 'driver', 1, '2026-11-03 16:18:43', '2026-11-16 13:18:00', '2026-11-04 15:02:12', '127.0.0.1', 0, null, null, null],
        [9, 'erich', 'havugimanaeric53@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Eric Havugimana', '$2y$10$CCP4kxlsVzDOMp37PctPC.s7SVSdAVK7Xo9YawunVxw.LU2/tmp52', 'rigging', '+250784837781', null, 'uploads/profiles/profile_9_1793869160_b78508e4.jpeg', 'uploads/signatures/signature_1793796778_48bc893b.png', 'technician', 1, '2026-11-04 12:52:58', '2026-11-16 13:24:38', null, null, 0, null, null, null],
        [10, 'apomus', 'mushimiyimanaappolinaire@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Appolinaire Mushimiyimana', '$2y$10$xXXwXc9J67KRvdVJid5yDuUebpUjnoFC95i6bYVFxdQ3uHvcx1.rO', 'scurt', '+250784980475', null, 'uploads/profiles/profile_10_1793883172_ff7c8b3f.png', 'uploads/signatures/signature_1793802364_e163c412.png', 'decorator', 1, '2026-11-04 14:26:04', '2026-11-15 21:12:19', null, null, 0, null, null, null],
        [11, 'gakizas', 'gakizasolo@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Solomon Gakiza', '$2y$10$p1Qz6jDTVoOzLYaXrYHdquul7cBZPRaKhebv2qYtx8jaA.QT6M7SS', 'lighting', '+250790903406', null, 'uploads/profiles/profile_11_1793871684_1a79610f.jpeg', null, 'technician', 1, '2026-11-05 09:18:39', '2026-11-15 21:12:19', null, null, 0, null, null, null],
        [12, 'jadeni', 'imanishimwejadon3@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Imanishimwe Jean de Dieu', '$2y$10$kR3ibYNpNfBGObZVFWBdYOhfNS6xWhMPIP6OVCdE5hCcS5OETwvtW', 'electrical', '+250788657257', null, 'uploads/profiles/profile_1793870542_bef11986.png', null, 'technician', 1, '2026-11-05 09:22:22', '2026-11-15 21:12:19', null, null, 0, null, null, null],
        [14, 'uwinezag', 'uwinezag@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Uwineza Gisele', '$2y$10$JColF77u.h0wWXRbHFSYtOvk3JjOy.wcIraLFv89XzGB34VK7gUaC', 'Operations', '+250 788 624 126', null, null, null, 'project_manager', 1, '2026-11-05 09:50:49', '2026-11-09 15:22:16', null, null, 0, null, null, null],
        [15, 'lucasi', 'lucasi@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Lucas Ishimwe', '$2y$10$I5DUp.G.1ceJBk7ZYk9k2eW3Ug5dy5zoALi2CHfK1vkmKJ8hX0L42', 'video', '+250 786 014 722', null, 'uploads/profiles/profile_1793872457_043b4c5c.jpeg', null, 'technician', 1, '2026-11-05 09:54:17', '2026-11-15 21:12:19', null, null, 0, null, null, null],
        [17, 'loencem', 'leomusirikare@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Musirikare Leonce', '$2y$10$ZjE3Xt/CJY0Mt0XX5rYbQOCmri3wkQpTNx3G8UbOALPkK0MgSl7Dy', 'Video', '+250 725 403 445', null, 'uploads/profiles/profile_1793875485_2b7cf840.jpg', null, 'tech_lead', 1, '2026-11-05 10:44:45', '2026-11-15 19:11:37', null, null, 0, null, null, null],
        [18, 'enockniyokwizera', 'enockniyokwizera68@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Enock Niyokwizera', '$2y$10$4yIWjtE/zZXzWdEIPiwvieNrpQitV7heje4egRslwsqdIAwJaREMW', 'Warehouse', '+250 791 747 844', null, 'uploads/profiles/profile_18_1793875874_20fa6a0c.jpeg', null, 'support_staff', 1, '2026-11-05 10:48:35', '2026-11-09 15:17:52', null, null, 0, null, null, null],
        [19, 'mugaboh', 'hubertmugabo@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Mugabo Hubert', '$2y$10$kB4VN2/G4TzlT093GXySwOCULZL6LHbdRAt3rhe1C6wUkbQ28.0Bm', 'int', '+250788746250', null, 'uploads/profiles/profile_19_1793999575_eced9ff2.jpeg', null, 'technician', 1, '2026-11-06 14:16:26', '2026-11-09 09:03:02', null, null, 0, null, null, null],
        [20, 'schadracki', 'schadrracknikiyiza@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Schadrack Niyikiza', '$2y$10$ehNyG40Lvtr4CYvTJho1TeVI08gnxxNdJUIiyosS6ffeKwdfjx85K', 'Warehouse', '+250 738 888 806', null, 'uploads/profiles/profile_1794058783_baab1041.jpeg', null, 'stock_manager', 1, '2026-11-07 13:39:43', '2026-11-14 10:02:06', '2026-11-07 15:50:30', '127.0.0.1', 0, null, null, null],
        [21, 'rwagacyara', 'rwagacyaryan@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Rwagacya Ryan', '$2y$10$UhNiGt6GoCf1GnNOK9/RhOg0w8rNioS4yHiorXR1DpP4fjMdlppHy', 'video', '+250 786 897 752', null, null, null, 'technician', 1, '2026-11-07 13:54:27', '2026-11-16 13:18:00', '2026-11-08 21:33:38', '127.0.0.1', 0, null, null, null],
        [22, 'jeandd', 'hirwaj10@gmail.com', '$2y$10$HRUrHfEl/mwI1CAJO/BSrebSl7g4FJlmPJ6elyKxSQ3Nn1yauy/zi', 'Hirwa Jean de Dieu', '', 'Video', '+250 781 260 613', null, 'uploads/profiles/profile_1794214613_ef6fe670.jpeg', null, 'tech_lead', 1, '2026-11-09 08:56:53', '2026-11-09 09:03:02', null, null, 0, null, null, null],
        [24, 'rrwibutso', 'rwibutsorobert134@gmail.com', '$2y$10$BedCCH3AQWM14yc3tKV24eyOQYSjI41tiYR1sdXYbWdm6q1NyIWf.', 'Robert Rwibutso', '', 'Warehouse', '+250783031227', null, 'uploads/profiles/profile_1794221574_71e68c25.jpeg', null, 'technician', 1, '2026-11-09 10:48:39', '2026-11-09 10:52:54', null, null, 0, null, null, null],
        [25, 'ayishakiyef', 'faustinayi@gmail.com', '$2y$10$rsR2LTmBJ9lwmPpEW9fnoehueD1i1M1YJtzmm5LeMsK2F6cTxnq2W', 'Faustin Ayishakiye', '', 'Warehouse', '+250785638202', null, 'uploads/profiles/profile_1794232103_345eb416.jpeg', null, 'support_staff', 1, '2026-11-09 13:48:23', '2026-11-09 13:48:23', null, null, 0, null, null, null],
        [26, 'ahirwa', '', '$2y$10$l9mz/VksOnCCkdW6Ybgplel7aqu1RARDM7uvb56yaQJuOtH7xWU5K', 'Hirwa Aubin', '', 'Audio', '', null, null, null, 'technician', 1, '2026-11-09 21:13:19', '2026-11-15 18:03:43', null, null, 0, null, null, null],
        [27, 'jmugisha', 'mugishajames100@gmail.com', '$2y$10$qvXaryC25aIQj95tKIVqGuifZxpu4q2QdRtoGuDwOZlfmpqDtyx7u', 'James Mugisha', '', 'Video', '+250788982366', null, 'uploads/profiles/profile_1794297499_f7467c6f.jpeg', null, 'technician', 1, '2026-11-10 07:58:19', '2026-11-10 07:58:20', null, null, 0, null, null, null],
        [34, 'dianei', 'diane.iradukunda@rwandaevents.com', '$2y$10$Bm9.ywfYV8H1YYRdw1ovcuogRIxfkhpWPs/YYQatIvQ2Dt4tQ0bXi', 'Diane Iradukunda', '', 'Executive', '+250 786 234 061', null, null, null, 'project_manager', 1, '2026-11-10 17:56:21', '2026-11-10 17:56:21', null, null, 0, null, null, null],
        [38, 'eric', 'eric@ability.rw', '$2y$10$HPpYyR.bUhXhpqx1hSe4GuPVPqAf3mNF0m99j4Ky3ypdn3vmh2QWi', 'Eric Havugimana', '', 'Rigging', '+250 788 100 006', null, null, null, 'technician', 1, '2026-11-11 10:11:26', '2026-11-11 10:11:26', null, null, 0, null, null, null],
        [53, '_verify_admin_6897', '_verify_admin_6897@local.test', '$2y$10$4amAG30uKeVuoUSC.i9seuEsHT/yxEz5EXBa1bDUR10J6FIw7Dsuu', 'Verify Bot', '', 'IT', '0780000000', null, null, null, 'admin', 1, '2026-11-15 21:40:41', '2026-11-15 21:40:41', null, null, 0, null, null, null],
    ];

    try {
        $stmt = $pdo->prepare("
            INSERT IGNORE INTO `users`
              (`id`, `username`, `email`, `password_hash`, `full_name`, `password`, `department`, `phone`, `bio`, `profile_image`, `signature_image`, `role`, `is_active`, `created_at`, `updated_at`, `last_login`, `last_login_ip`, `must_change_password`, `assigned_checkpoint_type`, `assigned_checkpoint_id`, `assignment_expires_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach ($seedRows as $row) {
            $stmt->execute($row);
        }
    } catch (Throwable $e) {}
}

function resolveWarehouseTerminalPin(array $row): string
{
    return trim((string) ($row['terminal_pin'] ?? ''));
}

function resolveStandaloneFacilityGate(PDO $pdo, string $siteKey = '', int $whId = 0): ?array
{
    $norm = strtolower(trim($siteKey));
    if ($whId > 0) {
        $st = $pdo->prepare("SELECT * FROM `stock_locations` WHERE `id` = ? AND `is_active` = 1 LIMIT 1");
        $st->execute([$whId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    if ($norm === 'ndera' || $norm === 'ndera-warehouse' || $norm === 'ndr') {
        $st = $pdo->query("SELECT * FROM `stock_locations` WHERE `is_active` = 1 AND (UPPER(`code`) = 'NDR-STK' OR UPPER(`location_code`) = 'NDR' OR LOWER(`name`) LIKE '%ndera%') ORDER BY `id` ASC LIMIT 1");
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } elseif ($norm === 'bk-arena' || $norm === 'bk_arena' || $norm === 'bkarena' || $norm === 'bka') {
        $st = $pdo->query("SELECT * FROM `stock_locations` WHERE `is_active` = 1 AND (UPPER(`code`) = 'BKA-STK' OR UPPER(`location_code`) = 'BKA' OR LOWER(`name`) LIKE '%bk arena%') ORDER BY `id` ASC LIMIT 1");
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } elseif ($norm === 'kcc' || $norm === 'kigali-convention-centre' || $norm === 'kcc-gate') {
        $st = $pdo->query("SELECT * FROM `stock_locations` WHERE `is_active` = 1 AND (UPPER(`code`) = 'KCC-STK' OR UPPER(`location_code`) = 'KCC' OR LOWER(`name`) LIKE '%kcc%' OR LOWER(`name`) LIKE '%convention%') ORDER BY `id` ASC LIMIT 1");
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    }

    if ($norm !== '') {
        try {
            $pst = $pdo->prepare("SELECT `wh_id` FROM `standalone_portals` WHERE LOWER(`portal_key`) = ? AND `wh_id` IS NOT NULL LIMIT 1");
            $pst->execute([$norm]);
            $mappedWhId = (int) ($pst->fetchColumn() ?: 0);
            if ($mappedWhId > 0) {
                $wst = $pdo->prepare("SELECT * FROM `stock_locations` WHERE `id` = ? AND `is_active` = 1 LIMIT 1");
                $wst->execute([$mappedWhId]);
                $wrow = $wst->fetch(PDO::FETCH_ASSOC);
                if ($wrow) return $wrow;
            }
        } catch (Throwable $e) {}
    }

    return null;
}

function isStandaloneGateAuthorized(PDO $pdo, array $whRow): bool
{
    $wid = (int) ($whRow['id'] ?? 0);
    if ($wid <= 0) {
        return false;
    }
    $expectedPin = resolveWarehouseTerminalPin($whRow);
    if ($expectedPin === '') {
        return false;
    }
    $map = $_SESSION['standalone_gate_auth'] ?? [];
    if (!is_array($map) || empty($map[$wid])) {
        return false;
    }
    return hash_equals(sha1($expectedPin), (string) $map[$wid]);
}

function resolveEventTerminalPin(array $evRow): string
{
    return trim((string) ($evRow['terminal_pin'] ?? ''));
}

function resolveStandaloneEventGate(PDO $pdo, string $eventId = ''): ?array
{
    $eid = trim($eventId);
    if ($eid === '') {
        return null;
    }
    try {
        $st = $pdo->prepare("SELECT * FROM `events` WHERE (`id` = ? OR CAST(CRC32(`id`) AS CHAR) = ?) AND (`is_active` IS NULL OR `is_active` = 1) LIMIT 1");
        $st->execute([$eid, $eid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function isStandaloneEventGateAuthorized(PDO $pdo, array $evRow): bool
{
    $eid = trim((string) ($evRow['id'] ?? ''));
    if ($eid === '') {
        return false;
    }
    $expectedPin = resolveEventTerminalPin($evRow);
    if ($expectedPin === '') {
        return false;
    }
    $map = $_SESSION['standalone_event_gate_auth'] ?? [];
    if (!is_array($map) || empty($map[$eid])) {
        return false;
    }
    return hash_equals(sha1($expectedPin), (string) $map[$eid]);
}

function detectServerLanIpv4List(): array
{
    $out = [];
    $candidates = @gethostbynamel((string) @gethostname()) ?: [];
    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($ip, '127.') !== 0 && strpos($ip, '169.254.') !== 0) {
            if (!in_array($ip, $out, true)) {
                $out[] = $ip;
            }
        }
    }
    $serverAddr = trim((string) ($_SERVER['SERVER_ADDR'] ?? ''));
    if (filter_var($serverAddr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && strpos($serverAddr, '127.') !== 0 && strpos($serverAddr, '169.254.') !== 0) {
        if (!in_array($serverAddr, $out, true)) {
            $out[] = $serverAddr;
        }
    }
    return $out;
}

function detectServerLanIpv4(): string
{
    $list = detectServerLanIpv4List();
    return $list[0] ?? '127.0.0.1';
}

function detectAppBasePath(): string
{
    if (PHP_SAPI === 'cli') {
        return '/attendance_app';
    }
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(dirname($scriptName), '/');
    if ($dir === '' || $dir === '.' || $dir === '\\' || strpos($dir, ':') !== false) {
        return '';
    }
    return $dir[0] === '/' ? $dir : ('/' . $dir);
}

function getDefaultNetworkLinksConfig(): array
{
    $reqScheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    $reqHostRaw = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $reqHostOnly = strtolower((string) preg_replace('/:\d+$/', '', $reqHostRaw));
    $isLocalReq = ($reqHostOnly === '' || in_array($reqHostOnly, ['localhost', '127.0.0.1', '::1'], true) || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $reqHostOnly));
    $detectedLan = detectServerLanIpv4();
    $basePath = detectAppBasePath();

    return [
        'active_mode' => $isLocalReq ? 'lan' : 'hosted',
        'lan_scheme' => 'https',
        'lan_host' => $detectedLan,
        'lan_base_path' => $basePath !== '' ? $basePath : '/attendance_app',
        'hosted_base_url' => (!$isLocalReq && $reqHostRaw !== '') ? ($reqScheme . '://' . $reqHostRaw . $basePath) : '',
        'detected_lan_ip' => $detectedLan,
    ];
}

function getNetworkLinksConfig(PDO $pdo): array
{
    $defaults = getDefaultNetworkLinksConfig();
    $activeLanIps = detectServerLanIpv4List();
    $detectedLan = $defaults['detected_lan_ip'];
    try {
        $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'network_links_config' LIMIT 1");
        $st->execute();
        $raw = $st->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                $mode = in_array($dec['active_mode'] ?? '', ['lan', 'hosted'], true) ? (string) $dec['active_mode'] : $defaults['active_mode'];
                $lanScheme = in_array($dec['lan_scheme'] ?? '', ['http', 'https'], true) ? (string) $dec['lan_scheme'] : $defaults['lan_scheme'];
                $lanHost = trim((string) ($dec['lan_host'] ?? ''));
                if ($lanHost === '' || preg_match('/[\s\/\\\\<>]/', $lanHost)) {
                    $lanHost = $defaults['lan_host'];
                }
                $lanPath = trim((string) ($dec['lan_base_path'] ?? $defaults['lan_base_path']));
                if ($lanPath !== '' && $lanPath[0] !== '/') {
                    $lanPath = '/' . $lanPath;
                }
                $lanPath = rtrim($lanPath, '/');
                $hostedUrl = rtrim(trim((string) ($dec['hosted_base_url'] ?? $defaults['hosted_base_url'])), '/');
                if ($hostedUrl !== '' && !preg_match('#^https?://[^\s<>"\']+$#i', $hostedUrl)) {
                    $hostedUrl = '';
                }

                // Auto-sync stale private RFC1918 LAN IP when the host switches Wi-Fi/hotspot DHCP lease
                $autoSynced = false;
                if (
                    $detectedLan !== '127.0.0.1'
                    && preg_match('/^(\d{1,3}(?:\.\d{1,3}){3})(:\d+)?$/', $lanHost, $hm)
                ) {
                    $savedIp = $hm[1];
                    $savedPort = $hm[2] ?? '';
                    $isPrivateSavedIp = (bool) preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $savedIp);
                    if ($isPrivateSavedIp && !in_array($savedIp, $activeLanIps, true)) {
                        $lanHost = $detectedLan . $savedPort;
                        $autoSynced = true;
                        try {
                            $updatedPayload = [
                                'active_mode' => $mode,
                                'lan_scheme' => $lanScheme,
                                'lan_host' => $lanHost,
                                'lan_base_path' => $lanPath,
                                'hosted_base_url' => $hostedUrl,
                            ];
                            $upd = $pdo->prepare("
                                UPDATE `app_settings`
                                SET `setting_value` = :val
                                WHERE `setting_key` = 'network_links_config'
                            ");
                            $upd->execute([':val' => json_encode($updatedPayload, JSON_UNESCAPED_SLASHES)]);
                        } catch (Throwable $e) {
                        }
                    }
                }

                return [
                    'active_mode' => $mode,
                    'lan_scheme' => $lanScheme,
                    'lan_host' => $lanHost,
                    'lan_base_path' => $lanPath,
                    'hosted_base_url' => $hostedUrl,
                    'detected_lan_ip' => $detectedLan,
                    'lan_base_url' => $lanScheme . '://' . $lanHost . $lanPath,
                    'lan_ip_auto_synced' => $autoSynced,
                ];
            }
        }
    } catch (Throwable $e) {
    }
    $defaults['lan_base_url'] = $defaults['lan_scheme'] . '://' . $defaults['lan_host'] . $defaults['lan_base_path'];
    return $defaults;
}

function saveNetworkLinksConfig(PDO $pdo, array $in): array
{
    $cur = getNetworkLinksConfig($pdo);
    $mode = in_array($in['active_mode'] ?? '', ['lan', 'hosted'], true) ? (string) $in['active_mode'] : $cur['active_mode'];
    $lanScheme = in_array($in['lan_scheme'] ?? '', ['http', 'https'], true) ? (string) $in['lan_scheme'] : $cur['lan_scheme'];
    $lanHost = array_key_exists('lan_host', $in) ? trim((string) $in['lan_host']) : $cur['lan_host'];
    $lanHost = preg_replace('#^https?://#i', '', $lanHost);
    $lanHost = trim((string) preg_replace('/\/.*$/', '', $lanHost));
    if ($lanHost === '' || preg_match('/[\s<>"]/', $lanHost)) {
        $lanHost = detectServerLanIpv4();
    }
    $lanPath = array_key_exists('lan_base_path', $in) ? trim((string) $in['lan_base_path']) : $cur['lan_base_path'];
    if ($lanPath !== '' && $lanPath[0] !== '/') {
        $lanPath = '/' . $lanPath;
    }
    $lanPath = rtrim($lanPath, '/');
    $hostedUrl = array_key_exists('hosted_base_url', $in) ? rtrim(trim((string) $in['hosted_base_url']), '/') : $cur['hosted_base_url'];
    if ($hostedUrl !== '' && !preg_match('#^https?://#i', $hostedUrl)) {
        $hostedUrl = 'https://' . ltrim($hostedUrl, '/');
    }
    if ($hostedUrl !== '' && !preg_match('#^https?://[^\s<>"\']+$#i', $hostedUrl)) {
        $hostedUrl = $cur['hosted_base_url'];
    }

    $next = [
        'active_mode' => $mode,
        'lan_scheme' => $lanScheme,
        'lan_host' => $lanHost,
        'lan_base_path' => $lanPath,
        'hosted_base_url' => $hostedUrl,
    ];
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `app_settings` (
                `setting_key` VARCHAR(100) PRIMARY KEY,
                `setting_value` TEXT NOT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
        $pdo->prepare("
            INSERT INTO `app_settings` (`setting_key`, `setting_value`)
            VALUES ('network_links_config', ?)
            ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
        ")->execute([json_encode($next)]);
    } catch (Throwable $e) {
    }
    return getNetworkLinksConfig($pdo);
}

function resolveActivePortalBaseUrl(PDO $pdo, ?array $cfg = null): string
{
    $c = $cfg ?? getNetworkLinksConfig($pdo);
    if (($c['active_mode'] ?? 'lan') === 'hosted' && !empty($c['hosted_base_url'])) {
        return rtrim((string) $c['hosted_base_url'], '/');
    }
    $lanUrl = (string) ($c['lan_base_url'] ?? (($c['lan_scheme'] ?? 'https') . '://' . ($c['lan_host'] ?? detectServerLanIpv4()) . ($c['lan_base_path'] ?? '')));
    return rtrim($lanUrl, '/');
}

function resolvePortalBackgroundUrl(?string $rawPath): ?string
{
    $rel = ltrim(str_replace('\\', '/', trim((string) $rawPath)), '/');
    if ($rel === '' || strpos($rel, '..') !== false) {
        return null;
    }
    $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    return is_file($abs) ? $rel : null;
}

function ensureStandalonePortalsTable(PDO $pdo): void
{
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `standalone_portals` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `portal_key` VARCHAR(64) NOT NULL UNIQUE,
                `portal_type` VARCHAR(32) NOT NULL DEFAULT 'facility_gate',
                `title` VARCHAR(140) NOT NULL,
                `subtitle` VARCHAR(255) DEFAULT NULL,
                `entry_url` VARCHAR(255) NOT NULL,
                `wh_id` INT DEFAULT NULL,
                `background_image` VARCHAR(255) DEFAULT NULL,
                `overlay_opacity` DECIMAL(3,2) NOT NULL DEFAULT 0.78,
                `best_for` TEXT DEFAULT NULL,
                `permissions_summary` TEXT DEFAULT NULL,
                `allow_scan` TINYINT(1) NOT NULL DEFAULT 1,
                `mask_phones` TINYINT(1) NOT NULL DEFAULT 0,
                `expires_at` DATETIME DEFAULT NULL,
                `max_sessions` INT DEFAULT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `is_system` TINYINT(1) NOT NULL DEFAULT 1,
                `sort_order` INT NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        foreach ([
            "ALTER TABLE `standalone_portals` ADD COLUMN `best_for` TEXT DEFAULT NULL",
            "ALTER TABLE `standalone_portals` ADD COLUMN `permissions_summary` TEXT DEFAULT NULL",
            "ALTER TABLE `standalone_portals` ADD COLUMN `allow_scan` TINYINT(1) NOT NULL DEFAULT 1",
            "ALTER TABLE `standalone_portals` ADD COLUMN `mask_phones` TINYINT(1) NOT NULL DEFAULT 0",
            "ALTER TABLE `standalone_portals` ADD COLUMN `expires_at` DATETIME DEFAULT NULL",
            "ALTER TABLE `standalone_portals` ADD COLUMN `max_sessions` INT DEFAULT NULL",
        ] as $alterSql) {
            try {
                $pdo->exec($alterSql);
            } catch (Throwable $e) {}
        }

        $nderaRow = resolveStandaloneFacilityGate($pdo, 'ndera');
        $bkRow = resolveStandaloneFacilityGate($pdo, 'bk-arena');
        $kccRow = resolveStandaloneFacilityGate($pdo, 'kcc');

        $ins = $pdo->prepare("
            INSERT IGNORE INTO `standalone_portals`
            (`portal_key`, `portal_type`, `title`, `subtitle`, `entry_url`, `wh_id`, `background_image`, `overlay_opacity`, `best_for`, `permissions_summary`, `allow_scan`, `mask_phones`, `expires_at`, `max_sessions`, `is_active`, `is_system`, `sort_order`)
            VALUES (?, ?, ?, ?, ?, ?, NULL, 0.78, ?, ?, ?, ?, NULL, NULL, 1, 1, ?)
        ");
        $defaults = [
            [
                'ndera', 'facility_gate', 'Ndera Warehouse Gate',
                'Rwanda Events Gate Terminal · # Ndera Warehouse Gate', 'ndera-gate.php',
                $nderaRow ? (int) $nderaRow['id'] : null,
                'Dedicated loading-bay kiosk laptops/tablets manned by Ndera Gate Controllers.',
                'Can scan check-in/out & verify L2–L4 badges at Ndera only. Requires Ndera PIN; blocks L1 crew and user/role edits.',
                1, 0, 1
            ],
            [
                'bk-arena', 'facility_gate', 'BK Arena Gate',
                'Rwanda Events Gate Terminal · # BK Arena Gate', 'bk-arena-gate.php',
                $bkRow ? (int) $bkRow['id'] : null,
                'Arena backstage & technical vault gate desks during live load-in and show days.',
                'Can scan & transfer crew at BK Arena Gate only. Requires BK Arena PIN; isolated from admin dashboard.',
                1, 0, 2
            ],
            [
                'kcc', 'facility_gate', 'KCC Gate',
                'Rwanda Events Gate Terminal · # KCC Gate', 'kcc-gate.php',
                $kccRow ? (int) $kccRow['id'] : null,
                'Kigali Convention Centre production gate check-in & contractor verification desks.',
                'Can scan & verify L2–L4 badges at KCC Stock Gate only. Requires KCC PIN; cannot alter call-times or accounts.',
                1, 0, 3
            ],
            [
                'onsite', 'onsite_portal', 'Live On-Site Crew Portal',
                'Read-Only Live On-Site Directory · Stock Managers, Gate Controllers & Technicians', 'onsite.php',
                null,
                'Roaming supervisors, coordinators, and technicians checking who is currently on site and calling department peers.',
                'Strictly read-only live roster protected by shared crew password. Cannot scan badges, view admin logs, or edit staff.',
                0, 0, 4
            ],
        ];
        foreach ($defaults as $row) {
            $ins->execute($row);
        }
        $pdo->exec("UPDATE `standalone_portals` SET `allow_scan` = 0 WHERE `portal_type` = 'onsite_portal' AND `allow_scan` = 1");
        foreach ($defaults as $row) {
            $pdo->prepare("
                UPDATE `standalone_portals`
                SET `best_for` = COALESCE(NULLIF(`best_for`, ''), ?),
                    `permissions_summary` = COALESCE(NULLIF(`permissions_summary`, ''), ?)
                WHERE `portal_key` = ?
            ")->execute([$row[6], $row[7], $row[0]]);
        }
    } catch (Throwable $e) {}
}

function getStandalonePortalsList(PDO $pdo, bool $includePin = false): array
{
    ensureStandalonePortalsTable($pdo);
    $rows = [];
    try {
        $sql = "
            SELECT p.*, s.`name` AS `wh_name`, s.`code` AS `wh_code`, s.`location` AS `wh_location`,
                   s.`open_time` AS `wh_open_time`, s.`close_time` AS `wh_close_time`, s.`terminal_pin` AS `wh_terminal_pin`
            FROM `standalone_portals` p
            LEFT JOIN `stock_locations` s ON s.`id` = p.`wh_id`
            ORDER BY p.`sort_order` ASC, p.`id` ASC
        ";
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bgUrl = resolvePortalBackgroundUrl($r['background_image'] ?? null);
            $expiresAt = !empty($r['expires_at']) ? (string) $r['expires_at'] : null;
            $isExpired = ($expiresAt !== null && strtotime($expiresAt) !== false && strtotime($expiresAt) < time());
            $item = [
                'id' => (int) $r['id'],
                'portal_key' => (string) $r['portal_key'],
                'portal_type' => (string) ($r['portal_type'] ?? 'facility_gate'),
                'title' => (string) ($r['title'] ?? ''),
                'subtitle' => (string) ($r['subtitle'] ?? ''),
                'entry_url' => (string) ($r['entry_url'] ?? ''),
                'wh_id' => $r['wh_id'] !== null ? (int) $r['wh_id'] : null,
                'wh_name' => (string) ($r['wh_name'] ?? ''),
                'wh_code' => (string) ($r['wh_code'] ?? ''),
                'wh_location' => (string) ($r['wh_location'] ?? ''),
                'wh_open_time' => $r['wh_open_time'] ? substr((string) $r['wh_open_time'], 0, 5) : '08:00',
                'wh_close_time' => $r['wh_close_time'] ? substr((string) $r['wh_close_time'], 0, 5) : '18:00',
                'has_pin' => trim((string) ($r['wh_terminal_pin'] ?? '')) !== '',
                'background_image' => $bgUrl,
                'overlay_opacity' => (float) ($r['overlay_opacity'] ?? 0.78),
                'best_for' => (string) ($r['best_for'] ?? ''),
                'permissions_summary' => (string) ($r['permissions_summary'] ?? ''),
                'allow_scan' => (int) ($r['allow_scan'] ?? (($r['portal_type'] ?? '') === 'onsite_portal' ? 0 : 1)),
                'mask_phones' => (int) ($r['mask_phones'] ?? 0),
                'expires_at' => $expiresAt,
                'is_expired' => $isExpired,
                'max_sessions' => $r['max_sessions'] !== null ? (int) $r['max_sessions'] : null,
                'is_active' => (int) ($r['is_active'] ?? 1),
                'is_system' => (int) ($r['is_system'] ?? 0),
                'sort_order' => (int) ($r['sort_order'] ?? 1),
            ];
            if ($includePin && $item['wh_id'] !== null) {
                $item['terminal_pin'] = (string) ($r['wh_terminal_pin'] ?? '');
            }
            $rows[] = $item;
        }
    } catch (Throwable $e) {}
    return $rows;
}

function resolveStandalonePortalConfig(PDO $pdo, string $portalKey = '', int $whId = 0): ?array
{
    ensureStandalonePortalsTable($pdo);
    $key = strtolower(trim($portalKey));
    try {
        if ($key !== '') {
            $st = $pdo->prepare("SELECT * FROM `standalone_portals` WHERE LOWER(`portal_key`) = ? LIMIT 1");
            $st->execute([$key]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['background_image_url'] = resolvePortalBackgroundUrl($row['background_image'] ?? null);
                return $row;
            }
        }
        if ($whId > 0) {
            $st = $pdo->prepare("SELECT * FROM `standalone_portals` WHERE `wh_id` = ? ORDER BY `is_system` DESC, `id` ASC LIMIT 1");
            $st->execute([$whId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['background_image_url'] = resolvePortalBackgroundUrl($row['background_image'] ?? null);
                return $row;
            }
        }
    } catch (Throwable $e) {}
    return null;
}

if (!function_exists('defaultBadgePrefixForDepartment')) {
    function defaultBadgePrefixForDepartment(string $name, string $code = ''): string
    {
        $n = strtolower(trim($name));
        $c = strtoupper(trim($code));

        // Technical / AV craft departments -> REAV (e.g. REAV-01)
        $avNames = ['audio', 'sound', 'lighting', 'light', 'video', 'electrical', 'rigging', 'interpretation', 'stage', 'technical', 'av'];
        $avCodes = ['AUD', 'SND', 'LGT', 'VID', 'ELC', 'RIG', 'INT', 'SIS', 'STG', 'AV'];
        if (in_array($n, $avNames, true) || in_array($c, $avCodes, true)) {
            return 'REAV';
        }

        // Management / Administration / Executive -> REMGT (e.g. REMGT-01)
        $mgtNames = ['management', 'administration', 'admin', 'executive', 'finance', 'hr'];
        $mgtCodes = ['MGNT', 'MGT', 'ADM', 'EXC', 'FIN', 'HR'];
        if (in_array($n, $mgtNames, true) || in_array($c, $mgtCodes, true)) {
            return 'REMGT';
        }

        // Production / Event Coordination / Operations / Design / Decor / Furniture -> REPDCT (e.g. REPDCT-01)
        $prodNames = ['production', 'event coordination', 'events', 'operations', 'designing', 'design', 'decoration', 'decor', 'furniture'];
        $prodCodes = ['PRD', 'PDCT', 'EVENT', 'OPS', 'DES', 'DECOR', 'FUR'];
        if (in_array($n, $prodNames, true) || in_array($c, $prodCodes, true)) {
            return 'REPDCT';
        }

        // Warehouse / Stock -> REWH
        if (in_array($n, ['warehouse', 'stock', 'store', 'inventory'], true) || in_array($c, ['WRH', 'WHS', 'STK'], true)) {
            return 'REWH';
        }

        // Logistics / Transport -> RELOG
        if (in_array($n, ['logistics', 'transport', 'fleet', 'drivers'], true) || in_array($c, ['LOG', 'TRSP', 'TRP'], true)) {
            return 'RELOG';
        }

        // Security -> RESEC
        if (in_array($n, ['security', 'venue security', 'scurt'], true) || in_array($c, ['SEC'], true)) {
            return 'RESEC';
        }

        // Support Staff / Stagehands -> RESUP
        if (in_array($n, ['support staff', 'support', 'stagehands', 'crew'], true) || in_array($c, ['SUP'], true)) {
            return 'RESUP';
        }

        // IT / Systems -> REIT
        if ($n === 'it' || $c === 'IT') {
            return 'REIT';
        }

        $base = preg_replace('/[^A-Z0-9]/', '', strtoupper($c !== '' ? $c : $n));
        $base = substr((string) $base, 0, 4);
        return $base !== '' ? ('RE' . $base) : 'RE';
    }
}

function ensureDepartmentsTable(PDO $pdo): void
{
    static $verified = [];
    $key = spl_object_id($pdo);
    if (!empty($verified[$key])) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `departments` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `code` VARCHAR(32) NOT NULL UNIQUE,
                `badge_prefix` VARCHAR(20) DEFAULT NULL,
                `name` VARCHAR(100) NOT NULL,
                `description` TEXT DEFAULT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        // Ensure `badge_prefix`, `dept_cluster`, and `approver_role` columns exist on pre-existing databases
        try {
            $deptCols = $pdo->query("SHOW COLUMNS FROM `departments`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('badge_prefix', $deptCols, true)) {
                $pdo->exec("ALTER TABLE `departments` ADD COLUMN `badge_prefix` VARCHAR(20) DEFAULT NULL AFTER `code`");
            }
            if (!in_array('dept_cluster', $deptCols, true)) {
                $pdo->exec("ALTER TABLE `departments` ADD COLUMN `dept_cluster` VARCHAR(32) NOT NULL DEFAULT 'field_ops' AFTER `description`");
            }
            if (!in_array('approver_role', $deptCols, true)) {
                $pdo->exec("ALTER TABLE `departments` ADD COLUMN `approver_role` VARCHAR(64) NOT NULL DEFAULT 'tech_lead' AFTER `dept_cluster`");
            }
        } catch (Throwable $e) {}

        // Seed default departments ONLY ONCE on a brand-new empty table so deleted departments stay deleted
        $seededFlag = '';
        try {
            $sChk = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'departments_seeded_v1' LIMIT 1");
            $sChk->execute();
            $seededFlag = (string) ($sChk->fetchColumn() ?: '');
        } catch (Throwable $e) {}

        if ($seededFlag !== '1') {
            $existingCount = (int) $pdo->query("SELECT COUNT(*) FROM `departments`")->fetchColumn();
            if ($existingCount === 0) {
                $seedDepts = [
                    ['AUD',  'REAV',   'Audio',                  'FOH audio arrays, mixers, wireless RF, monitors & sound engineering.',               'technical_branch',  'tech_lead'],
                    ['VID',  'REAV',   'Video',                  'LED video walls, cameras, projectors, switchers & SDI/fiber routing.',               'technical_branch',  'tech_lead'],
                    ['LGT',  'REAV',   'Lighting',               'DMX universes, moving fixtures, dimmers & stage lighting design.',                   'technical_branch',  'tech_lead'],
                    ['ELC',  'REAV',   'Electrical',             'Three-phase power distribution, generators, UPS & stage electrical safety.',         'technical_branch',  'tech_lead'],
                    ['RIG',  'REAV',   'Rigging',                'Trusses, motors, load calculations, rigging bridles & overhead safety.',             'technical_branch',  'tech_lead'],
                    ['SIS',  'REAV',   'Interpretation',         'Simultaneous interpretation booths, Bosch/IR headsets & language channels.',         'technical_branch',  'tech_lead'],
                    ['WRH',  'REWH',   'Warehouse',              'Facility gates (Ndera, KCC, BK Arena), stock custody & gate controller operations.', 'field_ops',         'stock_manager'],
                    ['TRSP', 'RELOG',  'Transport',              'Fleet drivers, equipment loading & cross-site crew transport logistics.',            'field_ops',         'stock_manager'],
                    ['SEC',  'RESEC',  'Security',               'Perimeter control, badge verification & event venue access enforcement.',            'field_ops',         'security_manager'],
                    ['SUP',  'RESUP',  'Support Staff',          'Stagehands, loaders, runners & general event support operations crew.',              'field_ops',         'security_manager'],
                    ['DEC',  'REPDCT', 'Decoration & Furniture', 'Event decoration, venue drapes, staging furniture & scenic fixtures.',               'field_ops',         'security_manager'],
                    ['OPS',  'REPDCT', 'Operations',             'Project Managers, Event Coordinators & cross-branch event orchestration.',           'command_corporate', 'cto'],
                    ['MGT',  'REMGT',  'Executive & HR',         'Executive leadership (CTO), Human Resources & company-wide governance.',             'command_corporate', 'cto'],
                    ['IT',   'REIT',   'IT',                     'Systems administration, network infrastructure, devices & software operations.',     'command_corporate', 'admin'],
                ];
                $ins = $pdo->prepare("INSERT IGNORE INTO `departments` (`code`, `badge_prefix`, `name`, `description`, `dept_cluster`, `approver_role`, `is_active`) VALUES (?, ?, ?, ?, ?, ?, 1)");
                foreach ($seedDepts as $d) {
                    $ins->execute($d);
                }
            }
            try {
                $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('departments_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
            } catch (Throwable $e) {}
        }

        // Backfill default badge_prefix ONLY for departments that do not have one yet
        try {
            $missing = $pdo->query("SELECT `id`, `code`, `name` FROM `departments` WHERE `badge_prefix` IS NULL OR `badge_prefix` = ''")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($missing)) {
                $upd = $pdo->prepare("UPDATE `departments` SET `badge_prefix` = ? WHERE `id` = ?");
                foreach ($missing as $m) {
                    $pref = defaultBadgePrefixForDepartment((string) ($m['name'] ?? ''), (string) ($m['code'] ?? ''));
                    $upd->execute([$pref, (int) $m['id']]);
                }
            }
        } catch (Throwable $e) {}
        $verified[$key] = true;
    } catch (Throwable $e) {}
}

function expireStaleShiftAssignments(PDO $pdo): void
{
    try {
        $pdo->exec("
            UPDATE `users`
            SET `assigned_checkpoint_type` = NULL,
                `assigned_checkpoint_id` = NULL,
                `assignment_expires_at` = NULL
            WHERE `assignment_expires_at` IS NOT NULL
              AND `assignment_expires_at` <= NOW()
        ");
    } catch (Throwable $e) {}
}

function getDefaultBrandingConfig(): array
{
    return [
        'brand_name' => 'aBility',
        'logo_path' => '',
        'favicon_path' => '',
        'logo_size_px' => 34,
        'primary_color' => '#4f46e5',
        'accent_color' => '#10b981',
        'neutral_color' => '#64748b',
        'light_primary' => '#4f46e5',
        'light_accent' => '#10b981',
        'dark_primary' => '#8b5cf6',
        'dark_accent' => '#38bdf8',
        'font_family' => 'Marvel',
        'font_scale' => 1.0,
        'text_align' => 'left',
        'default_theme' => 'system',
    ];
}

function getDefaultBrandingLogoPath(): string
{
    return is_file(__DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'rwanda-events-logo.png')
        ? 'assets/rwanda-events-logo.png'
        : 'assets/brand-mark.svg';
}

function getDefaultBrandingFaviconPath(): string
{
    return is_file(__DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'icons' . DIRECTORY_SEPARATOR . 'favicon-64.png')
        ? 'assets/icons/favicon-64.png'
        : 'assets/icons/icon-192.png';
}

function resolveBrandingLogoUrl(?string $rawPath): string
{
    $rel = ltrim(str_replace('\\', '/', trim((string) $rawPath)), '/');
    if ($rel === '' || strpos($rel, '..') !== false) {
        return getDefaultBrandingLogoPath();
    }
    $allowedExact = ['assets/rwanda-events-logo.png', 'assets/brand-mark.svg', 'reLogo.png', 'reTransparentLogo.png'];
    $allowedPrefix = (strpos($rel, 'uploads/branding/') === 0 || strpos($rel, 'assets/') === 0);
    if (!$allowedPrefix && !in_array($rel, $allowedExact, true)) {
        return getDefaultBrandingLogoPath();
    }
    $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    return is_file($abs) ? $rel : getDefaultBrandingLogoPath();
}

function resolveBrandingFaviconUrl(?string $rawFavPath, ?string $rawLogoPath = ''): string
{
    $fav = ltrim(str_replace('\\', '/', trim((string) $rawFavPath)), '/');
    if ($fav !== '' && strpos($fav, '..') === false) {
        $allowedPrefix = (strpos($fav, 'uploads/branding/') === 0 || strpos($fav, 'assets/') === 0);
        if ($allowedPrefix && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $fav))) {
            return $fav;
        }
    }
    $logo = trim((string) $rawLogoPath);
    if ($logo !== '') {
        return resolveBrandingLogoUrl($logo);
    }
    return getDefaultBrandingFaviconPath();
}

function normalizeBrandingFontUrl(string $rawUrl): string
{
    $url = trim($rawUrl);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://fonts\.google\.com/specimen/([^/?\#]+)#i', $url, $m)) {
        $family = trim(urldecode((string) $m[1]));
        if ($family !== '') {
            $encodedFamily = str_replace('%20', '+', rawurlencode(str_replace('+', ' ', $family)));
            return 'https://fonts.googleapis.com/css2?family=' . $encodedFamily . ':wght@400;500;600;700;800&display=swap';
        }
    }
    return $url;
}

/**
 * Single source of truth for built-in typography presets and their webfont CSS URLs.
 */
function getBuiltInBrandingFontPresetSpecs(): array
{
    return [
        'Marvel' => [
            'css_stack' => '"Marvel", "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=Marvel:ital,wght@0,400;0,700;1,400;1,700&display=swap',
        ],
        'Inter' => [
            'css_stack' => '"Inter", "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap',
        ],
        'Plus Jakarta Sans' => [
            'css_stack' => '"Plus Jakarta Sans", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap',
        ],
        'Geist' => [
            'css_stack' => '"Geist", "Inter", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600;700;800&display=swap',
        ],
        'Manrope' => [
            'css_stack' => '"Manrope", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap',
        ],
        'DM Sans' => [
            'css_stack' => '"DM Sans", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap',
        ],
        'IBM Plex Sans' => [
            'css_stack' => '"IBM Plex Sans", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap',
        ],
        'JetBrains Mono' => [
            'css_stack' => '"JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, monospace',
            'font_url' => 'https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700&display=swap',
        ],
        'Roboto' => [
            'css_stack' => '"Roboto", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif',
            'font_url' => 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700;900&display=swap',
        ],
        'System UI' => [
            'css_stack' => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif',
            'font_url' => null,
        ],
    ];
}

function getBuiltInBrandingFontPresets(): array
{
    $stacks = [];
    foreach (getBuiltInBrandingFontPresetSpecs() as $name => $spec) {
        $stacks[$name] = $spec['css_stack'];
    }
    return $stacks;
}

function ensureBrandingFontsTable(PDO $pdo): void
{
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `branding_fonts` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `font_name` VARCHAR(80) NOT NULL UNIQUE,
                `css_stack` VARCHAR(255) NOT NULL,
                `font_url` VARCHAR(512) DEFAULT NULL,
                `file_path` VARCHAR(255) DEFAULT NULL,
                `font_format` VARCHAR(32) DEFAULT NULL,
                `is_system` TINYINT(1) NOT NULL DEFAULT 0,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
        $chk = $pdo->prepare("SELECT `id`, `font_url` FROM `branding_fonts` WHERE `font_name` = ? LIMIT 1");
        $ins = $pdo->prepare("INSERT INTO `branding_fonts` (`font_name`, `css_stack`, `font_url`, `is_system`, `is_active`) VALUES (?, ?, ?, 1, 1)");
        $updUrl = $pdo->prepare("UPDATE `branding_fonts` SET `css_stack` = ?, `font_url` = ? WHERE `id` = ? AND `is_system` = 1");
        foreach (getBuiltInBrandingFontPresetSpecs() as $fName => $spec) {
            $stack = $spec['css_stack'];
            $fUrl = $spec['font_url'];
            $chk->execute([$fName]);
            $existingRow = $chk->fetch(PDO::FETCH_ASSOC);
            if (!$existingRow) {
                $ins->execute([$fName, $stack, $fUrl]);
            } elseif ((string) ($existingRow['font_url'] ?? '') === '' && $fUrl !== null) {
                $updUrl->execute([$stack, $fUrl, (int) $existingRow['id']]);
            }
        }
    } catch (Throwable $e) {}
}

function getBrandingFontsList(PDO $pdo, bool $onlyActive = false): array
{
    ensureBrandingFontsTable($pdo);
    $presetSpecs = getBuiltInBrandingFontPresetSpecs();
    $rows = [];
    try {
        $sql = "SELECT * FROM `branding_fonts`" . ($onlyActive ? " WHERE `is_active` = 1" : "") . " ORDER BY `is_system` DESC, `font_name` ASC, `id` ASC";
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fName = (string) ($r['font_name'] ?? '');
            $fp = ltrim(str_replace('\\', '/', trim((string) ($r['file_path'] ?? ''))), '/');
            $fpValid = ($fp !== '' && strpos($fp, '..') === false && strpos($fp, 'uploads/branding/fonts/') === 0 && is_file(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $fp)));
            $rawUrl = trim((string) ($r['font_url'] ?? ''));
            if ($rawUrl === '' && (int) ($r['is_system'] ?? 0) === 1 && isset($presetSpecs[$fName]['font_url'])) {
                $rawUrl = (string) $presetSpecs[$fName]['font_url'];
            }
            $rows[] = [
                'id' => (int) ($r['id'] ?? 0),
                'font_name' => $fName,
                'css_stack' => (string) ($r['css_stack'] ?? ($presetSpecs[$fName]['css_stack'] ?? '')),
                'font_url' => normalizeBrandingFontUrl($rawUrl),
                'file_path' => $fpValid ? $fp : '',
                'font_format' => (string) ($r['font_format'] ?? ''),
                'is_system' => (int) ($r['is_system'] ?? 0),
                'is_active' => (int) ($r['is_active'] ?? 1),
            ];
        }
    } catch (Throwable $e) {}
    if (empty($rows)) {
        $idx = 1;
        foreach ($presetSpecs as $fName => $spec) {
            $rows[] = [
                'id' => $idx++,
                'font_name' => $fName,
                'css_stack' => $spec['css_stack'],
                'font_url' => (string) ($spec['font_url'] ?? ''),
                'file_path' => '',
                'font_format' => '',
                'is_system' => 1,
                'is_active' => 1,
            ];
        }
    }
    return $rows;
}

function getAllowedBrandingFonts(?PDO $pdo = null): array
{
    $map = getBuiltInBrandingFontPresets();
    if ($pdo !== null) {
        foreach (getBrandingFontsList($pdo, true) as $f) {
            if ($f['font_name'] !== '' && $f['css_stack'] !== '') {
                $map[$f['font_name']] = $f['css_stack'];
            }
        }
    }
    return $map;
}

function resolveAllowedBrandingFontKey(array $fonts, ?string $requested): ?string
{
    $req = trim((string) $requested);
    if ($req === '') {
        return null;
    }
    if (isset($fonts[$req])) {
        return $req;
    }
    foreach ($fonts as $name => $_stack) {
        if (strcasecmp((string) $name, $req) === 0) {
            return (string) $name;
        }
    }
    return null;
}

function getBrandingConfig(PDO $pdo): array
{
    $defaults = getDefaultBrandingConfig();
    try {
        $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'branding_config' LIMIT 1");
        $st->execute();
        $raw = $st->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                $fonts = getAllowedBrandingFonts($pdo);
                $safeHex = static fn($v, $fb) => (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($v))) ? strtolower(trim($v)) : $fb;
                $matchedFont = resolveAllowedBrandingFontKey($fonts, isset($dec['font_family']) ? (string) $dec['font_family'] : null);
                $font = $matchedFont ?? $defaults['font_family'];
                $scale = max(0.88, min(1.2, round((float) ($dec['font_scale'] ?? 1.0), 2)));
                $align = in_array($dec['text_align'] ?? '', ['left', 'center', 'justify'], true) ? (string) $dec['text_align'] : 'left';
                $defTheme = in_array($dec['default_theme'] ?? '', ['light', 'dark', 'system'], true) ? (string) $dec['default_theme'] : 'system';
                $brandName = trim((string) ($dec['brand_name'] ?? $defaults['brand_name']));
                $primary = $safeHex($dec['primary_color'] ?? ($dec['light_primary'] ?? ''), $defaults['primary_color']);
                $accent = $safeHex($dec['accent_color'] ?? ($dec['light_accent'] ?? ''), $defaults['accent_color']);
                $neutral = $safeHex($dec['neutral_color'] ?? '', $defaults['neutral_color']);
                $logoPathRaw = trim((string) ($dec['logo_path'] ?? ''));
                $favPathRaw = trim((string) ($dec['favicon_path'] ?? ''));
                $logoSizePx = max(24, min(48, (int) ($dec['logo_size_px'] ?? 34)));
                $logoResolved = $logoPathRaw !== '' ? resolveBrandingLogoUrl($logoPathRaw) : getDefaultBrandingLogoPath();
                $favResolved = resolveBrandingFaviconUrl($favPathRaw, $logoPathRaw);
                return [
                    'brand_name' => $brandName !== '' ? substr($brandName, 0, 48) : $defaults['brand_name'],
                    'logo_path' => $logoPathRaw,
                    'logo_url' => $logoResolved,
                    'favicon_path' => $favPathRaw,
                    'favicon_url' => $favResolved,
                    'logo_size_px' => $logoSizePx,
                    'primary_color' => $primary,
                    'accent_color' => $accent,
                    'neutral_color' => $neutral,
                    'light_primary' => $safeHex($dec['light_primary'] ?? '', $primary),
                    'light_accent' => $safeHex($dec['light_accent'] ?? '', $accent),
                    'dark_primary' => $safeHex($dec['dark_primary'] ?? '', $defaults['dark_primary']),
                    'dark_accent' => $safeHex($dec['dark_accent'] ?? '', $defaults['dark_accent']),
                    'font_family' => $font,
                    'font_scale' => $scale,
                    'text_align' => $align,
                    'default_theme' => $defTheme,
                ];
            }
        }
    } catch (Throwable $e) {}
    $defaults['logo_url'] = getDefaultBrandingLogoPath();
    $defaults['favicon_url'] = getDefaultBrandingFaviconPath();
    return $defaults;
}

function saveBrandingConfig(PDO $pdo, array $in): array
{
    $cur = getBrandingConfig($pdo);
    $fonts = getAllowedBrandingFonts($pdo);
    $safeHex = static fn($v, $fb) => (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($v))) ? strtolower(trim($v)) : $fb;

    $primary = $safeHex($in['primary_color'] ?? ($in['light_primary'] ?? ''), $cur['primary_color']);
    $accent = $safeHex($in['accent_color'] ?? ($in['light_accent'] ?? ''), $cur['accent_color']);
    $neutral = $safeHex($in['neutral_color'] ?? '', $cur['neutral_color']);
    $logoPath = array_key_exists('logo_path', $in) ? trim((string) $in['logo_path']) : ($cur['logo_path'] ?? '');
    if ($logoPath !== '') {
        $logoPath = resolveBrandingLogoUrl($logoPath);
        if ($logoPath === 'assets/rwanda-events-logo.png' && !array_key_exists('logo_path', $in)) {
            $logoPath = '';
        }
    }
    $favPath = array_key_exists('favicon_path', $in) ? trim((string) $in['favicon_path']) : ($cur['favicon_path'] ?? '');
    $logoSizePx = max(24, min(48, (int) ($in['logo_size_px'] ?? $cur['logo_size_px'] ?? 34)));

    $next = [
        'brand_name' => trim((string) ($in['brand_name'] ?? $cur['brand_name'])) ?: 'aBility',
        'logo_path' => $logoPath,
        'favicon_path' => $favPath,
        'logo_size_px' => $logoSizePx,
        'primary_color' => $primary,
        'accent_color' => $accent,
        'neutral_color' => $neutral,
        'light_primary' => $safeHex($in['light_primary'] ?? '', $primary),
        'light_accent' => $safeHex($in['light_accent'] ?? '', $accent),
        'dark_primary' => $safeHex($in['dark_primary'] ?? '', $cur['dark_primary']),
        'dark_accent' => $safeHex($in['dark_accent'] ?? '', $cur['dark_accent']),
        'font_family' => resolveAllowedBrandingFontKey($fonts, isset($in['font_family']) ? (string) $in['font_family'] : null) ?? $cur['font_family'],
        'font_scale' => max(0.88, min(1.2, round((float) ($in['font_scale'] ?? $cur['font_scale']), 2))),
        'text_align' => in_array($in['text_align'] ?? '', ['left', 'center', 'justify'], true) ? (string) $in['text_align'] : $cur['text_align'],
        'default_theme' => in_array($in['default_theme'] ?? '', ['light', 'dark', 'system'], true) ? (string) $in['default_theme'] : $cur['default_theme'],
    ];
    $next['brand_name'] = substr($next['brand_name'], 0, 48);

    try {
        $pdo->prepare("
            INSERT INTO `app_settings` (`setting_key`, `setting_value`)
            VALUES ('branding_config', ?)
            ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
        ")->execute([json_encode($next)]);
    } catch (Throwable $e) {}

    $next['logo_url'] = resolveBrandingLogoUrl($next['logo_path']);
    $next['favicon_url'] = resolveBrandingFaviconUrl($next['favicon_path'], $next['logo_path']);
    return $next;
}

function getDefaultHeroBannerConfig(): array
{
    return [
        'layout' => 'classic_split',       // classic_split | compact_strip | qr_left | centered_spotlight
        'theme_preset' => 'emerald',       // emerald | royal_indigo | obsidian | plum | crimson | amber_dusk | custom
        'bg_start' => '#0d4a35',
        'bg_end' => '#082c20',
        'accent_color' => '#2a835f',
        'pattern' => 'grid',               // grid | dots | clean | diagonal
        'border_radius' => 16,             // 10 | 16 | 22
        'greeting_prefix' => 'Welcome back,',
        'custom_subtitle' => '',
        'show_chips' => true,
        'show_stats' => true,
        'show_identity' => true,
        'show_date' => true,
        'show_qr_tile' => true,
        'show_actions' => true,
        'show_glow' => true,
    ];
}

function getHeroBannerConfig(PDO $pdo): array
{
    $defaults = getDefaultHeroBannerConfig();
    try {
        $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'hero_banner_config' LIMIT 1");
        $st->execute();
        $raw = $st->fetchColumn();
        if (is_string($raw) && $raw !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                $safeHex = static fn($v, $fb) => (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($v))) ? strtolower(trim($v)) : $fb;
                $allowedLayouts = ['classic_split', 'compact_strip', 'qr_left', 'centered_spotlight'];
                $allowedThemes = ['emerald', 'royal_indigo', 'obsidian', 'plum', 'crimson', 'amber_dusk', 'custom'];
                $allowedPatterns = ['grid', 'dots', 'clean', 'diagonal'];
                $radius = (int) ($dec['border_radius'] ?? $defaults['border_radius']);
                $radius = max(8, min(28, $radius));
                return [
                    'layout' => in_array($dec['layout'] ?? '', $allowedLayouts, true) ? (string) $dec['layout'] : $defaults['layout'],
                    'theme_preset' => in_array($dec['theme_preset'] ?? '', $allowedThemes, true) ? (string) $dec['theme_preset'] : $defaults['theme_preset'],
                    'bg_start' => $safeHex($dec['bg_start'] ?? '', $defaults['bg_start']),
                    'bg_end' => $safeHex($dec['bg_end'] ?? '', $defaults['bg_end']),
                    'accent_color' => $safeHex($dec['accent_color'] ?? '', $defaults['accent_color']),
                    'pattern' => in_array($dec['pattern'] ?? '', $allowedPatterns, true) ? (string) $dec['pattern'] : $defaults['pattern'],
                    'border_radius' => $radius,
                    'greeting_prefix' => substr(trim((string) ($dec['greeting_prefix'] ?? $defaults['greeting_prefix'])), 0, 48),
                    'custom_subtitle' => substr(trim((string) ($dec['custom_subtitle'] ?? '')), 0, 200),
                    'show_chips' => array_key_exists('show_chips', $dec) ? (bool) $dec['show_chips'] : $defaults['show_chips'],
                    'show_stats' => array_key_exists('show_stats', $dec) ? (bool) $dec['show_stats'] : $defaults['show_stats'],
                    'show_identity' => array_key_exists('show_identity', $dec) ? (bool) $dec['show_identity'] : $defaults['show_identity'],
                    'show_date' => array_key_exists('show_date', $dec) ? (bool) $dec['show_date'] : $defaults['show_date'],
                    'show_qr_tile' => array_key_exists('show_qr_tile', $dec) ? (bool) $dec['show_qr_tile'] : $defaults['show_qr_tile'],
                    'show_actions' => array_key_exists('show_actions', $dec) ? (bool) $dec['show_actions'] : $defaults['show_actions'],
                    'show_glow' => array_key_exists('show_glow', $dec) ? (bool) $dec['show_glow'] : $defaults['show_glow'],
                ];
            }
        }
    } catch (Throwable $e) {}
    return $defaults;
}

function saveHeroBannerConfig(PDO $pdo, array $in): array
{
    $defaults = getDefaultHeroBannerConfig();
    if (!empty($in['reset_defaults'])) {
        $next = $defaults;
    } else {
        $cur = getHeroBannerConfig($pdo);
        $safeHex = static fn($v, $fb) => (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', trim($v))) ? strtolower(trim($v)) : $fb;
        $allowedLayouts = ['classic_split', 'compact_strip', 'qr_left', 'centered_spotlight'];
        $allowedThemes = ['emerald', 'royal_indigo', 'obsidian', 'plum', 'crimson', 'amber_dusk', 'custom'];
        $allowedPatterns = ['grid', 'dots', 'clean', 'diagonal'];
        $toBool = static function ($key, $fallback) use ($in): bool {
            if (!array_key_exists($key, $in)) return (bool) $fallback;
            $v = $in[$key];
            if (is_bool($v)) return $v;
            return in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
        };
        $radius = max(8, min(28, (int) ($in['border_radius'] ?? $cur['border_radius'])));
        $next = [
            'layout' => in_array($in['layout'] ?? '', $allowedLayouts, true) ? (string) $in['layout'] : $cur['layout'],
            'theme_preset' => in_array($in['theme_preset'] ?? '', $allowedThemes, true) ? (string) $in['theme_preset'] : $cur['theme_preset'],
            'bg_start' => $safeHex($in['bg_start'] ?? '', $cur['bg_start']),
            'bg_end' => $safeHex($in['bg_end'] ?? '', $cur['bg_end']),
            'accent_color' => $safeHex($in['accent_color'] ?? '', $cur['accent_color']),
            'pattern' => in_array($in['pattern'] ?? '', $allowedPatterns, true) ? (string) $in['pattern'] : $cur['pattern'],
            'border_radius' => $radius,
            'greeting_prefix' => array_key_exists('greeting_prefix', $in)
                ? substr(trim((string) $in['greeting_prefix']), 0, 48)
                : $cur['greeting_prefix'],
            'custom_subtitle' => array_key_exists('custom_subtitle', $in)
                ? substr(trim((string) $in['custom_subtitle']), 0, 200)
                : $cur['custom_subtitle'],
            'show_chips' => $toBool('show_chips', $cur['show_chips']),
            'show_stats' => $toBool('show_stats', $cur['show_stats']),
            'show_identity' => $toBool('show_identity', $cur['show_identity']),
            'show_date' => $toBool('show_date', $cur['show_date']),
            'show_qr_tile' => $toBool('show_qr_tile', $cur['show_qr_tile']),
            'show_actions' => $toBool('show_actions', $cur['show_actions']),
            'show_glow' => $toBool('show_glow', $cur['show_glow']),
        ];
    }

    try {
        $pdo->prepare("
            INSERT INTO `app_settings` (`setting_key`, `setting_value`)
            VALUES ('hero_banner_config', ?)
            ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
        ")->execute([json_encode($next)]);
    } catch (Throwable $e) {}

    return $next;
}

function renderBrandingHeadHtml(PDO $pdo): string
{
    $b = getBrandingConfig($pdo);
    $fontsList = getBrandingFontsList($pdo, true);
    $fonts = getAllowedBrandingFonts($pdo);
    $presetSpecs = getBuiltInBrandingFontPresetSpecs();
    $activeFontKey = resolveAllowedBrandingFontKey($fonts, (string) ($b['font_family'] ?? 'Marvel')) ?? 'Marvel';
    $fontStack = $fonts[$activeFontKey] ?? $fonts['Marvel'];
    $isMonoActive = (bool) preg_match('/\bmonospace\b|jetbrains|fira\s*code|ibm\s*plex\s*mono|source\s*code|consolas|menlo/i', $activeFontKey . ' ' . $fontStack);
    $monoStack = $isMonoActive
        ? $fontStack
        : ("'" . str_replace("'", "\\'", $activeFontKey) . "', " . $fontStack . ", ui-monospace, SFMono-Regular, 'Consolas', monospace");
    $scaleNum = number_format((float) $b['font_scale'], 2, '.', '');
    $primary = htmlspecialchars($b['primary_color'], ENT_QUOTES, 'UTF-8');
    $accent = htmlspecialchars($b['accent_color'], ENT_QUOTES, 'UTF-8');
    $neutral = htmlspecialchars($b['neutral_color'], ENT_QUOTES, 'UTF-8');
    $darkPrimary = htmlspecialchars($b['dark_primary'], ENT_QUOTES, 'UTF-8');
    $darkAccent = htmlspecialchars($b['dark_accent'], ENT_QUOTES, 'UTF-8');
    $align = htmlspecialchars($b['text_align'], ENT_QUOTES, 'UTF-8');
    $defTheme = htmlspecialchars($b['default_theme'], ENT_QUOTES, 'UTF-8');
    $brandNameJson = json_encode($b['brand_name']);
    $logoUrl = resolveBrandingLogoUrl($b['logo_path'] ?? '');
    $logoUrlJson = json_encode($logoUrl);
    $faviconUrl = resolveBrandingFaviconUrl($b['favicon_path'] ?? '', $b['logo_path'] ?? '');
    $faviconUrlJson = json_encode($faviconUrl);
    $logoSizePx = max(24, min(48, (int) ($b['logo_size_px'] ?? 34))) . 'px';

    $lines = [
        '  <link rel="manifest" href="manifest.webmanifest" />',
        '  <meta name="theme-color" content="' . $primary . '" />',
        '  <meta name="apple-mobile-web-app-capable" content="yes" />',
        '  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />',
        '  <meta name="apple-mobile-web-app-title" content="' . htmlspecialchars($b['brand_name'], ENT_QUOTES, 'UTF-8') . '" />',
        '  <link rel="icon" href="' . htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8') . '" />',
        '  <link rel="apple-touch-icon" href="' . htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8') . '" />',
    ];

    $fontFaceCss = '';
    $emittedUrls = [];
    foreach ($fontsList as $fItem) {
        $fUrl = normalizeBrandingFontUrl((string) ($fItem['font_url'] ?? ''));
        if ($fUrl === '' && isset($presetSpecs[$fItem['font_name']]['font_url'])) {
            $fUrl = (string) $presetSpecs[$fItem['font_name']]['font_url'];
        }
        if ($fUrl !== '' && !isset($emittedUrls[$fUrl]) && preg_match('#^https?://#i', $fUrl)) {
            $emittedUrls[$fUrl] = true;
            $lines[] = '  <link rel="stylesheet" href="' . htmlspecialchars($fUrl, ENT_QUOTES, 'UTF-8') . '" />';
        }
        $fp = trim((string) ($fItem['file_path'] ?? ''));
        if ($fp !== '') {
            $safeFamily = str_replace(['\'', '"', '\\'], '', trim((string) $fItem['font_name']));
            $fmt = in_array($fItem['font_format'], ['woff2', 'woff', 'truetype', 'opentype'], true) ? $fItem['font_format'] : 'woff2';
            $fontFaceCss .= "@font-face{font-family:'{$safeFamily}';src:url('" . htmlspecialchars($fp, ENT_QUOTES, 'UTF-8') . "') format('{$fmt}');font-weight:100 900;font-style:normal;font-display:swap;}\n";
        }
    }
    if (isset($presetSpecs[$activeFontKey]['font_url'])) {
        $activePresetUrl = (string) $presetSpecs[$activeFontKey]['font_url'];
        if ($activePresetUrl !== '' && !isset($emittedUrls[$activePresetUrl])) {
            $emittedUrls[$activePresetUrl] = true;
            $lines[] = '  <link rel="stylesheet" href="' . htmlspecialchars($activePresetUrl, ENT_QUOTES, 'UTF-8') . '" />';
        }
    }
    if ($fontFaceCss !== '') {
        $lines[] = '  <style id="ability-branding-fonts">' . "\n" . $fontFaceCss . '  </style>';
    }

    $lines[] = '  <style id="ability-branding-vars">';
    $lines[] = '    :root {';
    $lines[] = '      --brand-primary: ' . $primary . ';';
    $lines[] = '      --brand-accent: ' . $accent . ';';
    $lines[] = '      --brand-neutral: ' . $neutral . ';';
    $lines[] = '      --brand-purple: ' . $primary . ';';
    $lines[] = '      --brand-logo-size: ' . $logoSizePx . ';';
    $lines[] = '      --font-sans: ' . $fontStack . ';';
    $lines[] = '      --font-marvel: ' . $fontStack . ';';
    $lines[] = '      --font-mono: ' . $monoStack . ';';
    $lines[] = '      --brand-font-family: ' . $fontStack . ';';
    $lines[] = '      --brand-font-scale: ' . $scaleNum . ';';
    $lines[] = '      --app-font-scale: ' . $scaleNum . ';';
    $lines[] = '      --brand-text-align: ' . $align . ';';
    $lines[] = '      --app-text-align: ' . $align . ';';
    $lines[] = '    }';
    $lines[] = '    html, body, button, input, select, option, textarea, th, td, h1, h2, h3, h4, h5, h6 {';
    $lines[] = '      font-family: var(--brand-font-family, var(--font-sans));';
    $lines[] = '    }';
    $lines[] = '    [data-theme="dark"] {';
    $lines[] = '      --brand-primary: ' . $darkPrimary . ';';
    $lines[] = '      --brand-accent: ' . $darkAccent . ';';
    $lines[] = '      --brand-purple: ' . $darkPrimary . ';';
    $lines[] = '      --font-sans: ' . $fontStack . ';';
    $lines[] = '      --font-marvel: ' . $fontStack . ';';
    $lines[] = '      --font-mono: ' . $monoStack . ';';
    $lines[] = '      --brand-font-family: ' . $fontStack . ';';
    $lines[] = '    }';
    $lines[] = '  </style>';
    $lines[] = '  <script>';
    $lines[] = '    window.__ABILITY_BRANDING__ = ' . json_encode($b) . ';';
    $lines[] = '    window.__ABILITY_FONTS__ = ' . json_encode($fontsList) . ';';
    $lines[] = '    (function(){try{var d=' . json_encode($defTheme) . ';var s=localStorage.getItem("ability_theme");if(!s&&(d==="dark"||d==="light")){document.documentElement.setAttribute("data-theme",d);}document.documentElement.setAttribute("data-text-align",' . json_encode($align) . ');var n=' . $brandNameJson . ';var lg=' . $logoUrlJson . ';var fav=' . $faviconUrlJson . ';if(fav){document.querySelectorAll("link[rel*=\'icon\']").forEach(function(lk){lk.href=fav;});}document.addEventListener("DOMContentLoaded",function(){document.querySelectorAll(".brand-name,.js-brand-name").forEach(function(el){if(n)el.textContent=n;});if(lg){document.querySelectorAll(".brand-mark-wrap img, img.js-brand-logo-img, img[data-brand-logo=\'1\']").forEach(function(img){img.src=lg;img.setAttribute("data-brand-logo","1");if(n)img.alt=n;});}});}catch(e){}})();';
    $lines[] = '  </script>';

    return implode("\n", $lines);
}

function getDefaultLoginPageTheme(): array
{
    return [
        'id' => 0,
        'theme_name' => 'Default Split Code (Teal)',
        'bg_image_path' => 'assets/login-bg.jpg',
        'bg_position' => 'center center',
        'overlay_color' => '#0a1218',
        'overlay_opacity' => 0.18,
        'panel_bg_color' => '#edf3f1',
        'card_bg_color' => '#ffffff',
        'primary_btn_color' => '#24695c',
        'primary_btn_hover' => '#1b5247',
        'primary_btn_text' => '#ffffff',
        'link_color' => '#24695c',
        'addon_bg_color' => '#edf4f2',
        'heading_text' => 'Login',
        'subtitle_text' => 'Welcome back! Log in to your account.',
        'btn_label' => 'SIGN IN',
        'is_system' => 1,
        'is_active' => 1,
    ];
}

function sanitizeLoginThemeHex(?string $val, string $fallback): string
{
    $v = trim((string) $val);
    return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : strtolower($fallback);
}

function resolveLoginThemeBgPath(?string $raw): string
{
    $clean = ltrim(str_replace('\\', '/', trim((string) $raw)), '/');
    if ($clean === '' || strpos($clean, '..') !== false) {
        return 'assets/login-bg.jpg';
    }
    $allowedPrefixes = ['uploads/branding/login/', 'assets/', 'imgs/'];
    $okPrefix = false;
    foreach ($allowedPrefixes as $pref) {
        if (strpos($clean, $pref) === 0) {
            $okPrefix = true;
            break;
        }
    }
    if (!$okPrefix) {
        return 'assets/login-bg.jpg';
    }
    $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
    return is_file($abs) ? $clean : 'assets/login-bg.jpg';
}

function ensureLoginPageThemesTable(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `login_page_themes` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `theme_name` VARCHAR(100) NOT NULL,
                `bg_image_path` VARCHAR(255) NOT NULL DEFAULT 'assets/login-bg.jpg',
                `bg_position` VARCHAR(40) NOT NULL DEFAULT 'center center',
                `overlay_color` VARCHAR(16) NOT NULL DEFAULT '#0a1218',
                `overlay_opacity` DECIMAL(3,2) NOT NULL DEFAULT 0.18,
                `panel_bg_color` VARCHAR(16) NOT NULL DEFAULT '#edf3f1',
                `card_bg_color` VARCHAR(16) NOT NULL DEFAULT '#ffffff',
                `primary_btn_color` VARCHAR(16) NOT NULL DEFAULT '#24695c',
                `primary_btn_hover` VARCHAR(16) NOT NULL DEFAULT '#1b5247',
                `primary_btn_text` VARCHAR(16) NOT NULL DEFAULT '#ffffff',
                `link_color` VARCHAR(16) NOT NULL DEFAULT '#24695c',
                `addon_bg_color` VARCHAR(16) NOT NULL DEFAULT '#edf4f2',
                `heading_text` VARCHAR(80) NOT NULL DEFAULT 'Login',
                `subtitle_text` VARCHAR(160) NOT NULL DEFAULT 'Welcome back! Log in to your account.',
                `btn_label` VARCHAR(40) NOT NULL DEFAULT 'SIGN IN',
                `is_system` TINYINT(1) NOT NULL DEFAULT 0,
                `is_active` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `login_page_themes`")->fetchColumn();
        if ($cnt === 0) {
            $d = getDefaultLoginPageTheme();
            $pdo->prepare("
                INSERT INTO `login_page_themes`
                (`theme_name`, `bg_image_path`, `bg_position`, `overlay_color`, `overlay_opacity`,
                 `panel_bg_color`, `card_bg_color`, `primary_btn_color`, `primary_btn_hover`,
                 `primary_btn_text`, `link_color`, `addon_bg_color`,
                 `heading_text`, `subtitle_text`, `btn_label`, `is_system`, `is_active`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1)
            ")->execute([
                $d['theme_name'], $d['bg_image_path'], $d['bg_position'], $d['overlay_color'], $d['overlay_opacity'],
                $d['panel_bg_color'], $d['card_bg_color'], $d['primary_btn_color'], $d['primary_btn_hover'],
                $d['primary_btn_text'], $d['link_color'], $d['addon_bg_color'],
                $d['heading_text'], $d['subtitle_text'], $d['btn_label'],
            ]);
        } else {
            $activeCnt = (int) $pdo->query("SELECT COUNT(*) FROM `login_page_themes` WHERE `is_active` = 1")->fetchColumn();
            if ($activeCnt === 0) {
                $firstId = (int) $pdo->query("SELECT `id` FROM `login_page_themes` ORDER BY `is_system` DESC, `id` ASC LIMIT 1")->fetchColumn();
                if ($firstId > 0) {
                    $pdo->prepare("UPDATE `login_page_themes` SET `is_active` = 1 WHERE `id` = ?")->execute([$firstId]);
                }
            }
        }
    } catch (Throwable $e) {
    }
}

function normalizeLoginPageThemeRow(array $r): array
{
    $d = getDefaultLoginPageTheme();
    $allowedPositions = ['center center', 'left center', 'right center', 'center top', 'center bottom'];
    $pos = trim((string) ($r['bg_position'] ?? $d['bg_position']));
    if (!in_array($pos, $allowedPositions, true)) {
        $pos = $d['bg_position'];
    }
    $opacity = isset($r['overlay_opacity']) ? round(max(0.0, min(0.85, (float) $r['overlay_opacity'])), 2) : (float) $d['overlay_opacity'];
    return [
        'id' => (int) ($r['id'] ?? 0),
        'theme_name' => trim((string) ($r['theme_name'] ?? $d['theme_name'])) ?: $d['theme_name'],
        'bg_image_path' => resolveLoginThemeBgPath($r['bg_image_path'] ?? $d['bg_image_path']),
        'bg_position' => $pos,
        'overlay_color' => sanitizeLoginThemeHex($r['overlay_color'] ?? '', $d['overlay_color']),
        'overlay_opacity' => $opacity,
        'panel_bg_color' => sanitizeLoginThemeHex($r['panel_bg_color'] ?? '', $d['panel_bg_color']),
        'card_bg_color' => sanitizeLoginThemeHex($r['card_bg_color'] ?? '', $d['card_bg_color']),
        'primary_btn_color' => sanitizeLoginThemeHex($r['primary_btn_color'] ?? '', $d['primary_btn_color']),
        'primary_btn_hover' => sanitizeLoginThemeHex($r['primary_btn_hover'] ?? '', $d['primary_btn_hover']),
        'primary_btn_text' => sanitizeLoginThemeHex($r['primary_btn_text'] ?? '', $d['primary_btn_text']),
        'link_color' => sanitizeLoginThemeHex($r['link_color'] ?? '', $d['link_color']),
        'addon_bg_color' => sanitizeLoginThemeHex($r['addon_bg_color'] ?? '', $d['addon_bg_color']),
        'heading_text' => substr(trim((string) ($r['heading_text'] ?? $d['heading_text'])) ?: $d['heading_text'], 0, 80),
        'subtitle_text' => substr(trim((string) ($r['subtitle_text'] ?? $d['subtitle_text'])) ?: $d['subtitle_text'], 0, 160),
        'btn_label' => substr(trim((string) ($r['btn_label'] ?? $d['btn_label'])) ?: $d['btn_label'], 0, 40),
        'is_system' => (int) ($r['is_system'] ?? 0),
        'is_active' => (int) ($r['is_active'] ?? 0),
        'updated_at' => (string) ($r['updated_at'] ?? ''),
    ];
}

function getLoginPageThemesList(PDO $pdo): array
{
    ensureLoginPageThemesTable($pdo);
    $rows = [];
    try {
        $st = $pdo->query("SELECT * FROM `login_page_themes` ORDER BY `is_active` DESC, `is_system` DESC, `id` ASC");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = normalizeLoginPageThemeRow($r);
        }
    } catch (Throwable $e) {
    }
    if (empty($rows)) {
        $rows[] = getDefaultLoginPageTheme();
    }
    return $rows;
}

function getActiveLoginPageTheme(PDO $pdo): array
{
    ensureLoginPageThemesTable($pdo);
    try {
        $st = $pdo->query("SELECT * FROM `login_page_themes` WHERE `is_active` = 1 ORDER BY `id` ASC LIMIT 1");
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return normalizeLoginPageThemeRow($row);
        }
        $st2 = $pdo->query("SELECT * FROM `login_page_themes` ORDER BY `is_system` DESC, `id` ASC LIMIT 1");
        $row2 = $st2->fetch(PDO::FETCH_ASSOC);
        if ($row2) {
            return normalizeLoginPageThemeRow($row2);
        }
    } catch (Throwable $e) {
    }
    return getDefaultLoginPageTheme();
}

function hexToRgbTuple(string $hex): array
{
    $clean = ltrim(trim($hex), '#');
    if (strlen($clean) !== 6 || !ctype_xdigit($clean)) {
        return [10, 18, 24];
    }
    return [
        hexdec(substr($clean, 0, 2)),
        hexdec(substr($clean, 2, 2)),
        hexdec(substr($clean, 4, 2)),
    ];
}

function calculateHaversineMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $earthR = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2) +
        cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) * sin($dLng / 2);
    $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
    return $earthR * $c;
}

function base32Encode(string $binary): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    $len = strlen($binary);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($binary[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function base32Decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $clean = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    $bits = '';
    $len = strlen($clean);
    for ($i = 0; $i < $len; $i++) {
        $pos = strpos($alphabet, $clean[$i]);
        if ($pos === false) continue;
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function computeTotpCode(string $secretB32, ?int $timeSlice = null): string
{
    $slice = $timeSlice ?? (int) floor(time() / 30);
    $secretKey = base32Decode($secretB32);
    if ($secretKey === '') {
        return '000000';
    }
    $timeBin = pack('N*', 0) . pack('N*', $slice);
    $hash = hash_hmac('sha1', $timeBin, $secretKey, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
    $truncated = (
        ((ord($hash[$offset]) & 0x7F) << 24) |
        ((ord($hash[$offset + 1]) & 0xFF) << 16) |
        ((ord($hash[$offset + 2]) & 0xFF) << 8) |
        (ord($hash[$offset + 3]) & 0xFF)
    );
    return str_pad((string) ($truncated % 1000000), 6, '0', STR_PAD_LEFT);
}

function verifyTotpCode(string $secretB32, string $code, int $window = 1): bool
{
    $cleanCode = preg_replace('/\D/', '', trim($code));
    if (strlen($cleanCode) !== 6) {
        return false;
    }
    $curSlice = (int) floor(time() / 30);
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(computeTotpCode($secretB32, $curSlice + $i), $cleanCode)) {
            return true;
        }
    }
    return false;
}

function maskPhoneNumber(string $phone): string
{
    $trim = trim($phone);
    if ($trim === '') return '';
    if (strlen($trim) <= 6) return '***';
    return substr($trim, 0, 4) . ' *** ' . substr($trim, -3);
}

/**
 * Retrieves or generates the server-side HMAC signing secret for rotating QR tokens.
 */
function getQrHmacSecret(PDO $pdo): string
{
    static $cached = null;
    if ($cached !== null && $cached !== '') {
        return $cached;
    }
    try {
        $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'qr_hmac_secret' LIMIT 1");
        $st->execute();
        $val = trim((string) ($st->fetchColumn() ?: ''));
        if ($val !== '') {
            $cached = $val;
            return $cached;
        }
        $secret = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('qr_hmac_secret', ?) ON DUPLICATE KEY UPDATE `setting_value` = COALESCE(NULLIF(`setting_value`, ''), VALUES(`setting_value`))")
            ->execute([$secret]);
        $st->execute();
        $cached = trim((string) ($st->fetchColumn() ?: $secret));
        return $cached;
    } catch (Throwable $e) {
        return hash('sha256', __FILE__ . '::ability_qr_fallback');
    }
}

/**
 * Generates a short-lived HMAC-SHA256 signed personal pass token (`ABPASS1.<uid>.<slice>.<nonce>.<sig>`).
 */
function buildSignedDynamicPassToken(PDO $pdo, int $userId, int $ttlSlice = 30): array
{
    $ttlSlice = max(15, min(120, $ttlSlice));
    $now = time();
    $slice = (int) floor($now / $ttlSlice);
    $nonce = bin2hex(random_bytes(5)); // 10 hex chars
    $payload = "ABPASS1.{$userId}.{$slice}.{$nonce}";
    $secret = getQrHmacSecret($pdo);
    $sig = substr(hash_hmac('sha256', $payload, $secret), 0, 16);
    $expiresIn = $ttlSlice - ($now % $ttlSlice);
    return [
        'token' => "{$payload}.{$sig}",
        'slice' => $slice,
        'ttl_seconds' => $ttlSlice,
        'expires_in' => $expiresIn > 0 ? $expiresIn : $ttlSlice,
    ];
}

/**
 * Validates syntax, HMAC signature, and time window (±1 slice) of an `ABPASS1` QR pass token.
 */
function verifySignedDynamicPassToken(PDO $pdo, string $token, int $ttlSlice = 30): ?array
{
    $clean = trim($token);
    if (strpos($clean, 'ABPASS1.') !== 0) {
        return null;
    }
    $parts = explode('.', $clean);
    if (count($parts) !== 5) {
        return null;
    }
    [$prefix, $uidStr, $sliceStr, $nonce, $sig] = $parts;
    if ($prefix !== 'ABPASS1' || !ctype_digit($uidStr) || !ctype_digit($sliceStr) || !preg_match('/^[a-f0-9]{8,24}$/i', $nonce) || !preg_match('/^[a-f0-9]{16}$/i', $sig)) {
        return null;
    }
    $uid = (int) $uidStr;
    $slice = (int) $sliceStr;
    if ($uid <= 0) {
        return null;
    }
    $secret = getQrHmacSecret($pdo);
    $expected = substr(hash_hmac('sha256', "{$prefix}.{$uid}.{$slice}.{$nonce}", $secret), 0, 16);
    if (!hash_equals(strtolower($expected), strtolower($sig))) {
        return ['valid' => false, 'user_id' => $uid, 'error' => 'Forged or tampered QR pass signature.'];
    }
    $curSlice = (int) floor(time() / $ttlSlice);
    if (abs($curSlice - $slice) > 1) {
        return ['valid' => false, 'user_id' => $uid, 'error' => 'Dynamic Pass QR expired (screenshot > 60s old). Ask staff to refresh their live pass.'];
    }
    return [
        'valid' => true,
        'user_id' => $uid,
        'slice' => $slice,
        'nonce' => strtolower($nonce),
    ];
}

/**
 * Atomically consumes a single-use QR nonce to block screenshot replay inside the active TTL window.
 */
function consumeQrNonce(
    PDO $pdo,
    string $nonceRaw,
    int $userId,
    string $kind = 'pass',
    string $cpType = '',
    string $cpId = '',
    int $ttlSeconds = 120
): bool {
    try {
        $pdo->exec("DELETE FROM `qr_scan_nonces` WHERE `expires_at` < NOW()");
    } catch (Throwable $e) {}
    $hash = hash('sha256', $kind . ':' . $userId . ':' . strtolower(trim($nonceRaw)));
    $expSql = date('Y-m-d H:i:s', time() + max(30, $ttlSeconds));
    $st = $pdo->prepare("
        INSERT IGNORE INTO `qr_scan_nonces` (`nonce_hash`, `user_id`, `token_kind`, `checkpoint_type`, `checkpoint_id`, `expires_at`)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $st->execute([$hash, $userId, $kind, $cpType !== '' ? $cpType : null, $cpId !== '' ? $cpId : null, $expSql]);
    return $st->rowCount() === 1;
}

/**
 * Verifies or binds a user's physical device token to block proxy sign-ins from another user's phone.
 */
function verifyOrBindTrustedDevice(
    PDO $pdo,
    int $userId,
    string $rawDeviceToken,
    string $deviceLabel = 'Mobile / Browser',
    bool $allowAutoBindFirst = true
): array {
    $cleanTok = trim($rawDeviceToken);
    if ($cleanTok === '' || strlen($cleanTok) < 16) {
        return ['ok' => false, 'error' => 'Missing device identity token. Enable cookies/storage on your own phone and retry.'];
    }
    $tokHash = hash('sha256', $cleanTok);
    $ua = substr(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 250);

    // Prevent a single physical device from simultaneously pretending to be multiple users in the last 12 hours
    $otherSt = $pdo->prepare("SELECT `user_id` FROM `user_trusted_devices` WHERE `device_token_hash` = ? AND `is_active` = 1 AND `user_id` != ? LIMIT 1");
    $otherSt->execute([$tokHash, $userId]);
    if ($otherSt->fetchColumn()) {
        return ['ok' => false, 'error' => 'Anti-shadowing lock: this device is already bound to another staff member. An Admin or Site Manager must reset device bindings to switch owners.'];
    }

    $activeSt = $pdo->prepare("SELECT `id`, `device_token_hash`, `device_label` FROM `user_trusted_devices` WHERE `user_id` = ? AND `is_active` = 1 ORDER BY `id` DESC");
    $activeSt->execute([$userId]);
    $activeDevices = $activeSt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($activeDevices as $dev) {
        if (hash_equals((string) $dev['device_token_hash'], $tokHash)) {
            $pdo->prepare("UPDATE `user_trusted_devices` SET `last_seen_at` = NOW(), `user_agent` = ? WHERE `id` = ?")
                ->execute([$ua, (int) $dev['id']]);
            return ['ok' => true, 'device_id' => (int) $dev['id'], 'newly_bound' => false];
        }
    }

    if (!empty($activeDevices)) {
        return [
            'ok' => false,
            'device_mismatch' => true,
            'error' => 'Device mismatch: your account is bound to another phone (' . ($activeDevices[0]['device_label'] ?: 'Registered Device') . '). Rebind using your 6-digit TOTP code or ask an Admin / Site Manager to reset your device lock.',
        ];
    }

    if (!$allowAutoBindFirst) {
        return ['ok' => false, 'error' => 'This device is not bound to your account yet.'];
    }

    $ins = $pdo->prepare("INSERT INTO `user_trusted_devices` (`user_id`, `device_token_hash`, `device_label`, `user_agent`, `is_active`, `last_seen_at`) VALUES (?, ?, ?, ?, 1, NOW())");
    $ins->execute([$userId, $tokHash, substr(trim($deviceLabel) ?: 'Mobile / Browser', 0, 120), $ua]);
    return ['ok' => true, 'device_id' => (int) $pdo->lastInsertId(), 'newly_bound' => true];
}

/**
 * Records an event dispatch workflow action so the Dispatch Tree can display live actions per role.
 */
function logEventDispatchAction(
    PDO $pdo,
    string $eventId,
    int $actorId,
    string $actorRole,
    string $actionType,
    string $summary,
    array $payload = []
): void {
    try {
        $st = $pdo->prepare("
            INSERT INTO `event_dispatch_logs` (`event_id`, `actor_id`, `actor_role`, `action_type`, `summary`, `payload_json`)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $st->execute([
            $eventId,
            $actorId,
            strtolower(trim($actorRole)),
            $actionType,
            substr($summary, 0, 250),
            !empty($payload) ? json_encode($payload) : null,
        ]);
    } catch (Throwable $e) {}
}

/**
 * Recomputes `events.dispatch_status` based on technical requirements and confirmed crew assignments.
 */
function recalculateEventDispatchStatus(PDO $pdo, string $eventId): string
{
    try {
        $evSt = $pdo->prepare("SELECT `id`, `tech_lead`, `tech_lead_approved`, `security_manager`, `security_manager_approved`, `requirements_json`, `dispatch_status` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
        $evSt->execute([$eventId, $eventId]);
        $ev = $evSt->fetch(PDO::FETCH_ASSOC);
        if (!$ev) {
            return 'draft';
        }
        $realId = (string) $ev['id'];
        $reqs = json_decode((string) ($ev['requirements_json'] ?? ''), true);
        $branchesReq = is_array($reqs) ? (array) ($reqs['branches'] ?? []) : [];
        $hasReq = !empty(array_filter($branchesReq, static fn($v) => (int) $v > 0));
        $tlClean = trim((string) ($ev['tech_lead'] ?? ''));
        $hasTechLead = ($tlClean !== '' && strtolower($tlClean) !== 'tech lead');
        $isTlApproved = ((int) ($ev['tech_lead_approved'] ?? 0) === 1);

        $smClean = trim((string) ($ev['security_manager'] ?? ''));
        $hasSecMgr = ($smClean !== '' && !in_array(strtolower($smClean), ['security manager', 'unassigned'], true));
        $isSmApproved = ((int) ($ev['security_manager_approved'] ?? 0) === 1);
        $supportNeed = max(0, (int) ($branchesReq['Support Staff'] ?? 0));

        $pendingSupReqs = 0;
        try {
            $srSt = $pdo->prepare("SELECT COUNT(*) FROM `event_support_requests` WHERE `event_id` = ? AND LOWER(`status`) = 'pending'");
            $srSt->execute([$realId]);
            $pendingSupReqs = (int) $srSt->fetchColumn();
        } catch (Throwable $e) {}

        $asgSt = $pdo->prepare("SELECT `branch_dept`, `confirmation_status` FROM `event_crew_assignments` WHERE `event_id` = ?");
        $asgSt->execute([$realId]);
        $rows = $asgSt->fetchAll(PDO::FETCH_ASSOC);

        $confirmedByBranch = [];
        $hasPendingOrDeclinedTech = false;
        $hasPendingOrDeclinedSupport = false;
        $techRowCount = 0;
        $supportRowCount = 0;
        $supportConfirmedCount = 0;
        foreach ($rows as $r) {
            $st = strtolower((string) ($r['confirmation_status'] ?? 'pending'));
            $brRaw = trim((string) ($r['branch_dept'] ?? 'Sound'));
            $isSupportRow = (strcasecmp($brRaw, 'Support Staff') === 0);
            if ($isSupportRow) {
                $supportRowCount++;
                if ($st === 'confirmed') {
                    $supportConfirmedCount++;
                    $confirmedByBranch['Support Staff'] = ($confirmedByBranch['Support Staff'] ?? 0) + 1;
                } else {
                    $hasPendingOrDeclinedSupport = true;
                }
                continue;
            }
            $techRowCount++;
            $branches = array_filter(array_map('trim', explode('/', $brRaw)));
            if (empty($branches)) {
                $branches = ['Sound'];
            }
            if ($st === 'confirmed') {
                foreach ($branches as $br) {
                    $confirmedByBranch[$br] = ($confirmedByBranch[$br] ?? 0) + 1;
                }
            } else {
                $hasPendingOrDeclinedTech = true;
            }
        }

        $hasSupportScope = ($hasSecMgr || $supportNeed > 0 || $pendingSupReqs > 0 || $supportRowCount > 0);
        $supportReady = true;
        if ($hasSupportScope) {
            $smGateOk = !$hasSecMgr || $isSmApproved;
            $hasConfirmedSupportRoster = ($supportConfirmedCount > 0 && !$hasPendingOrDeclinedSupport);
            $supportCountOk = ($supportNeed > 0)
                ? ($supportConfirmedCount >= $supportNeed || ($isSmApproved && $hasConfirmedSupportRoster))
                : ($supportRowCount > 0 || $isSmApproved);
            $supportReady = $smGateOk && ($pendingSupReqs === 0) && !$hasPendingOrDeclinedSupport && $supportCountOk;
        }

        if ($hasTechLead && !$isTlApproved) {
            $next = 'awaiting_approval_from_tech_lead';
            $pdo->prepare("UPDATE `events` SET `dispatch_status` = ? WHERE `id` = ?")->execute([$next, $realId]);
            return $next;
        }

        if (empty($rows) && !$hasSupportScope) {
            if ($hasTechLead && $isTlApproved) {
                $next = 'approved_by_tech_lead';
            } elseif ($hasReq) {
                $next = 'requirements_sent';
            } else {
                $next = 'draft';
            }
            $pdo->prepare("UPDATE `events` SET `dispatch_status` = ? WHERE `id` = ?")->execute([$next, $realId]);
            return $next;
        }

        $techAllMet = !$hasPendingOrDeclinedTech;
        $hasTechBranchReq = false;
        foreach ($branchesReq as $brName => $needCnt) {
            if (strcasecmp((string) $brName, 'Support Staff') === 0) {
                continue;
            }
            if ((int) $needCnt > 0) {
                $hasTechBranchReq = true;
                if (($confirmedByBranch[$brName] ?? 0) < (int) $needCnt) {
                    $techAllMet = false;
                }
            }
        }
        if ($hasTechLead && $techRowCount === 0 && $hasTechBranchReq) {
            $techAllMet = false;
        }
        if ($hasTechLead && !$hasTechBranchReq && $techRowCount === 0) {
            $techAllMet = false;
        }

        if ($techAllMet && $supportReady) {
            $next = 'ready';
        } elseif ($techAllMet && $hasSupportScope && $hasSecMgr && !$isSmApproved) {
            $next = 'awaiting_approval_from_security_manager';
        } elseif ($hasTechLead && $isTlApproved && $techRowCount === 0 && $supportRowCount === 0) {
            $next = 'approved_by_tech_lead';
        } else {
            $next = 'staffing_in_progress';
        }

        $pdo->prepare("UPDATE `events` SET `dispatch_status` = ? WHERE `id` = ?")->execute([$next, $realId]);
        return $next;
    } catch (Throwable $e) {
        return 'draft';
    }
}

/**
 * URL-safe Base64 encode/decode helpers for signed WhatsApp 1-tap dispatch tokens.
 */
function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

/**
 * Returns or auto-generates the server-side HMAC-SHA256 secret stored in app_settings.
 */
function getDispatchConfirmSecret(PDO $pdo): string
{
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `app_settings` (
                `setting_key` VARCHAR(64) PRIMARY KEY,
                `setting_value` TEXT DEFAULT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'dispatch_confirm_hmac_secret' LIMIT 1");
        $st->execute();
        $secret = trim((string) ($st->fetchColumn() ?: ''));
        if (strlen($secret) >= 32) {
            return $secret;
        }
        $secret = bin2hex(random_bytes(32));
        $ins = $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('dispatch_confirm_hmac_secret', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");
        $ins->execute([$secret]);
        return $secret;
    } catch (Throwable $e) {
        return hash('sha256', __FILE__ . '|ability_dispatch_fallback_secret');
    }
}

/**
 * Normalizes Rwanda & international phone numbers for WhatsApp wa.me links (digits only, no leading +).
 * Examples: "0788 123 456" -> "250788123456", "+250 790 111 222" -> "250790111222".
 */
function normalizeRwandaWhatsAppPhone(string $rawPhone): string
{
    $digits = preg_replace('/\D+/', '', trim($rawPhone));
    if ($digits === '' || $digits === null) {
        return '';
    }
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 10 && str_starts_with($digits, '07')) {
        $digits = '250' . substr($digits, 1);
    } elseif (strlen($digits) === 9 && str_starts_with($digits, '7')) {
        $digits = '250' . $digits;
    }
    if (strlen($digits) < 10 || strlen($digits) > 15) {
        return '';
    }
    return $digits;
}

/**
 * Builds the public base URL of this attendance_app installation (without trailing slash).
 */
function buildAppPublicBaseUrl(): string
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || ((int) ($_SERVER['SERVER_PORT'] ?? 80) === 443);
    $scheme = $https ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '127.0.0.1'));
    $scriptDir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/attendance_app/api.php'))), '/');
    return "{$scheme}://{$host}{$scriptDir}";
}

/**
 * Generates an HMAC-SHA256 signed URL-safe token for 1-tap mobile deployment confirmation.
 */
function createDispatchConfirmToken(PDO $pdo, string $eventId, int $userId, int $expiresTs): string
{
    $payload = json_encode([
        'v' => 1,
        'e' => $eventId,
        'u' => $userId,
        'x' => $expiresTs,
    ], JSON_UNESCAPED_SLASHES);
    $payloadB64 = base64UrlEncode((string) $payload);
    $secret = getDispatchConfirmSecret($pdo);
    $sig = hash_hmac('sha256', $payloadB64, $secret, true);
    return $payloadB64 . '.' . base64UrlEncode($sig);
}

/**
 * Verifies a signed 1-tap confirmation token and checks expiry.
 */
function verifyDispatchConfirmToken(PDO $pdo, string $token): array
{
    $token = trim($token);
    if ($token === '' || !str_contains($token, '.')) {
        return ['ok' => false, 'reason' => 'invalid', 'error' => 'Invalid or malformed confirmation link.'];
    }
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return ['ok' => false, 'reason' => 'invalid', 'error' => 'Invalid confirmation link format.'];
    }
    [$payloadB64, $sigB64] = $parts;
    $secret = getDispatchConfirmSecret($pdo);
    $expectedSigB64 = base64UrlEncode(hash_hmac('sha256', $payloadB64, $secret, true));
    if (!hash_equals($expectedSigB64, $sigB64)) {
        return ['ok' => false, 'reason' => 'invalid', 'error' => 'This confirmation link failed security verification.'];
    }
    $rawJson = base64UrlDecode($payloadB64);
    $data = json_decode($rawJson, true);
    if (!is_array($data) || empty($data['e']) || empty($data['u']) || empty($data['x'])) {
        return ['ok' => false, 'reason' => 'invalid', 'error' => 'Corrupted confirmation payload.'];
    }
    $exp = (int) $data['x'];
    if ($exp < time()) {
        return ['ok' => false, 'reason' => 'expired', 'error' => 'This confirmation link has expired. Please contact your Technical Lead or Security Manager.'];
    }
    return [
        'ok' => true,
        'event_id' => (string) $data['e'],
        'user_id' => (int) $data['u'],
        'exp' => $exp,
    ];
}

// =========================================================================
// LEAVE REQUESTS SCHEMA & ALLOWANCES
// =========================================================================

function getLeaveTypeAllowances(): array
{
    return [
        'Sick Leave'     => 10,
        'Vacation'       => 18,
        'Medical Leave'  => 10,
        'Parental Leave' => 45,
        'Personal Leave' => 5,
    ];
}

function getActiveLeaveTypes(PDO $pdo, bool $includeInactive = false): array
{
    ensureLeaveRequestsSchema($pdo);
    $sql = $includeInactive
        ? "SELECT * FROM `leave_types` ORDER BY `sort_order` ASC, `id` ASC"
        : "SELECT * FROM `leave_types` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC";
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function ensureLeaveRequestsSchema(PDO $pdo): void
{
    static $verified = [];
    $key = spl_object_id($pdo);
    if (!empty($verified[$key])) {
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `leave_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `leave_type` VARCHAR(64) NOT NULL DEFAULT 'Vacation',
            `start_date` DATE NOT NULL,
            `end_date` DATE NOT NULL,
            `days_count` DECIMAL(5,1) NOT NULL DEFAULT 1.0,
            `is_half_day` TINYINT(1) NOT NULL DEFAULT 0,
            `tech_lead_user_id` INT DEFAULT NULL,
            `tech_lead_user_ids` VARCHAR(160) DEFAULT NULL,
            `handover_to_user_id` INT DEFAULT NULL,
            `handover_to_name` VARCHAR(120) DEFAULT NULL,
            `reason` TEXT DEFAULT NULL,
            `status` VARCHAR(32) NOT NULL DEFAULT 'pending_tech_lead',
            `tech_lead_approved_by` INT DEFAULT NULL,
            `tech_lead_approved_at` DATETIME DEFAULT NULL,
            `tech_lead_note` VARCHAR(255) DEFAULT NULL,
            `manager_approved_by` INT DEFAULT NULL,
            `manager_approved_at` DATETIME DEFAULT NULL,
            `cto_approved_by` INT DEFAULT NULL,
            `cto_approved_at` DATETIME DEFAULT NULL,
            `cto_note` VARCHAR(255) DEFAULT NULL,
            `hr_approved_by` INT DEFAULT NULL,
            `hr_approved_at` DATETIME DEFAULT NULL,
            `hr_note` VARCHAR(255) DEFAULT NULL,
            `rejected_stage` VARCHAR(32) DEFAULT NULL,
            `reviewed_by` INT DEFAULT NULL,
            `reviewed_at` DATETIME DEFAULT NULL,
            `review_note` VARCHAR(255) DEFAULT NULL,
            `timer_start_at` DATETIME DEFAULT NULL,
            `timer_end_at` DATETIME DEFAULT NULL,
            `timer_custom_start` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_lr_status` (`status`),
            INDEX `idx_lr_user` (`user_id`),
            INDEX `idx_lr_dates` (`start_date`, `end_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Safely migrate older leave_requests tables
    $cols = $pdo->query("SHOW COLUMNS FROM `leave_requests`")->fetchAll(PDO::FETCH_COLUMN);
    $addCols = [
        'tech_lead_user_id'     => "ADD COLUMN `tech_lead_user_id` INT DEFAULT NULL AFTER `is_half_day`",
        'tech_lead_user_ids'    => "ADD COLUMN `tech_lead_user_ids` VARCHAR(160) DEFAULT NULL AFTER `tech_lead_user_id`",
        'tech_lead_approved_by' => "ADD COLUMN `tech_lead_approved_by` INT DEFAULT NULL AFTER `status`",
        'tech_lead_approved_at' => "ADD COLUMN `tech_lead_approved_at` DATETIME DEFAULT NULL AFTER `tech_lead_approved_by`",
        'tech_lead_note'        => "ADD COLUMN `tech_lead_note` VARCHAR(255) DEFAULT NULL AFTER `tech_lead_approved_at`",
        'cto_approved_by'       => "ADD COLUMN `cto_approved_by` INT DEFAULT NULL AFTER `manager_approved_at`",
        'cto_approved_at'       => "ADD COLUMN `cto_approved_at` DATETIME DEFAULT NULL AFTER `cto_approved_by`",
        'cto_note'              => "ADD COLUMN `cto_note` VARCHAR(255) DEFAULT NULL AFTER `cto_approved_at`",
        'hr_note'               => "ADD COLUMN `hr_note` VARCHAR(255) DEFAULT NULL AFTER `hr_approved_at`",
        'rejected_stage'        => "ADD COLUMN `rejected_stage` VARCHAR(32) DEFAULT NULL AFTER `hr_note`",
        'timer_start_at'        => "ADD COLUMN `timer_start_at` DATETIME DEFAULT NULL AFTER `review_note`",
        'timer_end_at'          => "ADD COLUMN `timer_end_at` DATETIME DEFAULT NULL AFTER `timer_start_at`",
        'timer_custom_start'    => "ADD COLUMN `timer_custom_start` TINYINT(1) NOT NULL DEFAULT 0 AFTER `timer_end_at`",
    ];
    foreach ($addCols as $col => $ddl) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE `leave_requests` {$ddl}");
        }
    }
    $pdo->exec("ALTER TABLE `leave_requests` MODIFY `leave_type` VARCHAR(64) NOT NULL DEFAULT 'Vacation'");
    $pdo->exec("ALTER TABLE `leave_requests` MODIFY `status` VARCHAR(32) NOT NULL DEFAULT 'pending_tech_lead'");
    $pdo->exec("UPDATE `leave_requests` SET `status` = 'pending_tech_lead' WHERE `status` = 'pending'");
    $pdo->exec("UPDATE `leave_requests` SET `tech_lead_user_ids` = CAST(`tech_lead_user_id` AS CHAR) WHERE (`tech_lead_user_ids` IS NULL OR `tech_lead_user_ids` = '') AND `tech_lead_user_id` IS NOT NULL AND `tech_lead_user_id` > 0");
    $pdo->exec("
        UPDATE `leave_requests`
        SET `timer_start_at` = CONCAT(`start_date`, ' 00:00:00'),
            `timer_end_at` = CASE
                WHEN `is_half_day` = 1 THEN CONCAT(`start_date`, ' 12:00:00')
                ELSE CONCAT(`end_date`, ' 23:59:59')
            END
        WHERE `timer_start_at` IS NULL
    ");

    // Dynamic Leave Types & Annual Policy table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `leave_types` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(64) NOT NULL UNIQUE,
            `annual_days` DECIMAL(5,1) NOT NULL DEFAULT 10.0,
            `category` VARCHAR(24) NOT NULL DEFAULT 'paid',
            `description` VARCHAR(255) DEFAULT NULL,
            `icon_key` VARCHAR(32) NOT NULL DEFAULT 'calendar',
            `color_hex` VARCHAR(16) NOT NULL DEFAULT '#2A835F',
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            `sort_order` INT NOT NULL DEFAULT 10,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $ltCols = $pdo->query("SHOW COLUMNS FROM `leave_types`")->fetchAll(PDO::FETCH_COLUMN);
    $ltMigratedCategory = false;
    if (!in_array('category', $ltCols, true)) {
        $pdo->exec("ALTER TABLE `leave_types` ADD COLUMN `category` VARCHAR(24) NOT NULL DEFAULT 'paid' AFTER `annual_days`");
        $ltMigratedCategory = true;
    }
    if (!in_array('description', $ltCols, true)) {
        $pdo->exec("ALTER TABLE `leave_types` ADD COLUMN `description` VARCHAR(255) DEFAULT NULL AFTER `category`");
    }

    $professionalDefaults = [
        ['Annual Paid Leave',                 18.0, 'paid',      'Standard annual paid rest leave accrued per calendar year.',                   'annual',        '#2563eb', 1],
        ['Certified Sick Leave',              15.0, 'medical',   'Short-term illness or recovery leave (medical note for >2 consecutive days).', 'sick',          '#0d9488', 2],
        ['Medical & Hospitalization Leave',   10.0, 'medical',   'Extended medical treatment, surgery, or specialist hospitalization.',           'medical',       '#dc2626', 3],
        ['Maternity / Paternity Leave',       45.0, 'statutory', 'Statutory parental leave for childbirth or legal adoption.',                   'parental',      '#7c3aed', 4],
        ['Compassionate & Bereavement Leave',  5.0, 'paid',      'Urgent family bereavement or compassionate emergency absence.',                'compassionate', '#d97706', 5],
        ['Circumstantial / Official Leave',    4.0, 'paid',      'Marriage, civic obligations, court summons, or official representation.',       'official',      '#0284c7', 6],
        ['Study & Examination Leave',          5.0, 'paid',      'Approved technical certification, training, or academic examinations.',         'study',         '#4f46e5', 7],
        ['Unpaid Personal Leave',             15.0, 'unpaid',    'Approved unpaid absence when paid annual entitlement is exhausted.',            'unpaid',        '#64748b', 8],
    ];

    $ltCnt = (int) $pdo->query("SELECT COUNT(*) FROM `leave_types`")->fetchColumn();
    if ($ltCnt === 0) {
        $seedLt = $pdo->prepare("INSERT IGNORE INTO `leave_types` (`name`, `annual_days`, `category`, `description`, `icon_key`, `color_hex`, `is_active`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
        foreach ($professionalDefaults as $d) {
            $seedLt->execute($d);
        }
    } elseif ($ltMigratedCategory) {
        // One-time upgrade of legacy default seed names to professional HR terms without losing existing requests
        $legacyMap = [
            'Vacation'       => $professionalDefaults[0],
            'Sick Leave'     => $professionalDefaults[1],
            'Medical Leave'  => $professionalDefaults[2],
            'Parental Leave' => $professionalDefaults[3],
            'Personal Leave' => $professionalDefaults[4],
        ];
        foreach ($legacyMap as $oldName => $spec) {
            try {
                $chkNew = $pdo->prepare("SELECT `id` FROM `leave_types` WHERE `name` = ? LIMIT 1");
                $chkNew->execute([$spec[0]]);
                if (!$chkNew->fetchColumn()) {
                    $updLt = $pdo->prepare("UPDATE `leave_types` SET `name` = ?, `category` = ?, `description` = ?, `icon_key` = ?, `color_hex` = ?, `sort_order` = ? WHERE `name` = ?");
                    $updLt->execute([$spec[0], $spec[2], $spec[3], $spec[4], $spec[5], $spec[6], $oldName]);
                    if ($updLt->rowCount() > 0) {
                        $pdo->prepare("UPDATE `leave_requests` SET `leave_type` = ? WHERE `leave_type` = ?")->execute([$spec[0], $oldName]);
                    }
                }
            } catch (Throwable $e) {}
        }
        $seedExtra = $pdo->prepare("INSERT IGNORE INTO `leave_types` (`name`, `annual_days`, `category`, `description`, `icon_key`, `color_hex`, `is_active`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
        foreach ($professionalDefaults as $d) {
            try { $seedExtra->execute($d); } catch (Throwable $e) {}
        }
    }

    // Per-employee Leave Balance Adjustments table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `leave_balance_adjustments` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `leave_type_id` INT NOT NULL,
            `leave_year` INT NOT NULL,
            `delta_days` DECIMAL(5,1) NOT NULL DEFAULT 0.0,
            `note` VARCHAR(255) DEFAULT NULL,
            `created_by` INT DEFAULT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_lba_user_year` (`user_id`, `leave_year`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Seed Human Resources (HR) role if not present
    try {
        $pdo->prepare("
            INSERT IGNORE INTO `roles`
                (`role_key`, `role_name`, `title`, `clearance_level`, `department`, `description`, `is_system`, `is_active`)
            VALUES
                ('hr', 'Human Resources (HR)', 'Human Resources (HR)', 'L4_ALL_ACCESS', 'Human Resources', 'Final Step 4 HR approval authority for staff leave requests and leave balance/policy management.', 1, 1)
        ")->execute();
    } catch (Throwable $e) {}

    $verified[$key] = true;
}

// =========================================================================
// 365-DAY WORKFORCE ANALYTICS ROLLUPS, INDEX HYGIENE & TOKEN PRUNING
// =========================================================================

function ensureAnalyticsAndScalingSchema(PDO $pdo): void
{
    static $verified = [];
    $key = spl_object_id($pdo);
    if (!empty($verified[$key])) {
        return;
    }

    // 1. Index hygiene on attendance_logs: drop redundant idx_user_scanned if idx_att_user_scanned exists,
    //    and ensure sargable scanned_at range index idx_att_scanned_cp is present.
    try {
        $idxRows = $pdo->query("SHOW INDEX FROM `attendance_logs`")->fetchAll(PDO::FETCH_ASSOC);
        $indexNames = [];
        $hasLeadingScannedAtIdx = false;
        foreach ($idxRows as $ir) {
            $kName = (string) ($ir['Key_name'] ?? '');
            if ($kName !== '') {
                $indexNames[$kName] = true;
            }
            if ((int) ($ir['Seq_in_index'] ?? 0) === 1 && strtolower((string) ($ir['Column_name'] ?? '')) === 'scanned_at') {
                $hasLeadingScannedAtIdx = true;
            }
        }
        if (isset($indexNames['idx_user_scanned']) && isset($indexNames['idx_att_user_scanned'])) {
            $pdo->exec("ALTER TABLE `attendance_logs` DROP INDEX `idx_user_scanned`");
        }
        if (!$hasLeadingScannedAtIdx && !isset($indexNames['idx_att_scanned_cp'])) {
            $pdo->exec("ALTER TABLE `attendance_logs` ADD INDEX `idx_att_scanned_cp` (`scanned_at`, `checkpoint_type`, `checkpoint_id`)");
        }
    } catch (Throwable $e) {}

    // 2. Compact 365-day daily attendance rollup table (1 row per employee per calendar work_date)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `daily_attendance_rollups` (
            `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
            `work_date` DATE NOT NULL,
            `user_id` INT NOT NULL,
            `department` VARCHAR(80) NOT NULL DEFAULT 'General',
            `role_key` VARCHAR(64) NOT NULL DEFAULT 'crew',
            `first_checkin_at` DATETIME DEFAULT NULL,
            `last_checkout_at` DATETIME DEFAULT NULL,
            `worked_minutes` INT NOT NULL DEFAULT 0,
            `overtime_minutes` INT NOT NULL DEFAULT 0,
            `late_minutes` INT NOT NULL DEFAULT 0,
            `scan_count` INT NOT NULL DEFAULT 0,
            `checkin_count` INT NOT NULL DEFAULT 0,
            `checkout_count` INT NOT NULL DEFAULT 0,
            `denied_count` INT NOT NULL DEFAULT 0,
            `checkpoint_name` VARCHAR(150) DEFAULT NULL,
            `leave_type` VARCHAR(64) DEFAULT NULL,
            `attendance_state` VARCHAR(32) NOT NULL DEFAULT 'present_ontime',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_dar_user_date` (`user_id`, `work_date`),
            INDEX `idx_dar_date_dept` (`work_date`, `department`),
            INDEX `idx_dar_state` (`work_date`, `attendance_state`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $verified[$key] = true;
}

function pruneExpiredEphemeralTokens(PDO $pdo, bool $force = false): array
{
    $nowTs = time();
    $settingKey = 'last_ephemeral_token_prune_ts';

    if (!$force) {
        try {
            $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = ? LIMIT 1");
            $st->execute([$settingKey]);
            $lastTs = (int) ($st->fetchColumn() ?: 0);
            if ($lastTs > 0 && ($nowTs - $lastTs) < 3600) {
                return ['skipped' => true, 'last_prune_ts' => $lastTs];
            }
        } catch (Throwable $e) {
            // Continue safely if app_settings is not yet initialized
        }
    }

    $retentionHours = max(12, (int) appEnv('QR_CHALLENGE_RETENTION_HOURS', '48'));
    $cutoffSql = date('Y-m-d H:i:s', $nowTs - ($retentionHours * 3600));
    $deleted = [
        'venue_qr_challenges' => 0,
        'qr_scan_nonces' => 0,
        'relief_qr_tokens' => 0,
        'security_rate_limits' => 0,
    ];

    try {
        $st1 = $pdo->prepare("DELETE FROM `venue_qr_challenges` WHERE `expires_at` < ?");
        $st1->execute([$cutoffSql]);
        $deleted['venue_qr_challenges'] = $st1->rowCount();
    } catch (Throwable $e) {}

    try {
        $st2 = $pdo->prepare("DELETE FROM `qr_scan_nonces` WHERE `expires_at` < ?");
        $st2->execute([$cutoffSql]);
        $deleted['qr_scan_nonces'] = $st2->rowCount();
    } catch (Throwable $e) {}

    try {
        $st3 = $pdo->prepare("DELETE FROM `relief_qr_tokens` WHERE `expires_at` < ?");
        $st3->execute([$cutoffSql]);
        $deleted['relief_qr_tokens'] = $st3->rowCount();
    } catch (Throwable $e) {}

    try {
        $st4 = $pdo->prepare("
            DELETE FROM `security_rate_limits`
            WHERE (`blocked_until` IS NOT NULL AND `blocked_until` < ?)
               OR (`blocked_until` IS NULL AND `first_attempt_at` < ?)
        ");
        $st4->execute([$cutoffSql, $cutoffSql]);
        $deleted['security_rate_limits'] = $st4->rowCount();
    } catch (Throwable $e) {}

    try {
        $up = $pdo->prepare("
            INSERT INTO `app_settings` (`setting_key`, `setting_value`)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
        ");
        $up->execute([$settingKey, (string) $nowTs]);
    } catch (Throwable $e) {}

    return [
        'skipped' => false,
        'cutoff' => $cutoffSql,
        'retention_hours' => $retentionHours,
        'deleted' => $deleted,
    ];
}

function refreshDailyAttendanceRollups(PDO $pdo, string $fromDate, string $toDate): int
{
    ensureAnalyticsAndScalingSchema($pdo);
    ensureLeaveRequestsSchema($pdo);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
        return 0;
    }
    if ($fromDate > $toDate) {
        [$fromDate, $toDate] = [$toDate, $fromDate];
    }

    $overtimeThresholdMin = max(60, (int) appEnv('OVERTIME_DAILY_MINUTES', '480'));
    $todayIso = date('Y-m-d');
    $nowTs = time();

    // Load active user metadata map
    $usersMap = [];
    $uStmt = $pdo->query("SELECT `id`, `department`, `role` FROM `users`");
    foreach ($uStmt->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $uid = (int) ($u['id'] ?? 0);
        if ($uid <= 0) {
            continue;
        }
        $dept = trim((string) ($u['department'] ?? '')) ?: 'General';
        $role = strtolower(trim((string) ($u['role'] ?? 'crew'))) ?: 'crew';
        $usersMap[$uid] = ['department' => $dept, 'role' => $role];
    }

    // Fetch logs in [fromDate 00:00:00, toDate + 1 day + 18h) using sargable scanned_at range
    // Looking ahead 18h captures overnight check-outs belonging to shifts started on toDate.
    $rangeStartSql = $fromDate . ' 00:00:00';
    $rangeEndLookaheadSql = date('Y-m-d H:i:s', strtotime($toDate . ' 00:00:00 +1 day') + (18 * 3600));

    $logStmt = $pdo->prepare("
        SELECT `id`, `user_id`, `checkpoint_name`, `scan_action`, `access_status`, `punctuality_status`, `scanned_at`
        FROM `attendance_logs`
        WHERE `scanned_at` >= ? AND `scanned_at` < ?
        ORDER BY `user_id` ASC, `scanned_at` ASC, `id` ASC
    ");
    $logStmt->execute([$rangeStartSql, $rangeEndLookaheadSql]);
    $rawLogs = $logStmt->fetchAll(PDO::FETCH_ASSOC);

    $byUser = [];
    foreach ($rawLogs as $lg) {
        $uid = (int) ($lg['user_id'] ?? 0);
        if ($uid <= 0) {
            continue;
        }
        $byUser[$uid][] = $lg;
    }

    // Aggregate per (user_id, work_date) within [$fromDate, $toDate]
    $rollups = [];
    $initBucket = static function (int $uid, string $wDate) use (&$rollups, $usersMap): string {
        $bKey = $uid . '|' . $wDate;
        if (!isset($rollups[$bKey])) {
            $uMeta = $usersMap[$uid] ?? ['department' => 'General', 'role' => 'crew'];
            $rollups[$bKey] = [
                'work_date' => $wDate,
                'user_id' => $uid,
                'department' => substr($uMeta['department'], 0, 80),
                'role_key' => substr($uMeta['role'], 0, 64),
                'first_checkin_at' => null,
                'last_checkout_at' => null,
                'worked_minutes' => 0,
                'overtime_minutes' => 0,
                'late_minutes' => 0,
                'scan_count' => 0,
                'checkin_count' => 0,
                'checkout_count' => 0,
                'denied_count' => 0,
                'checkpoint_name' => null,
                'leave_type' => null,
                'is_late' => false,
                'attendance_state' => 'present_ontime',
            ];
        }
        return $bKey;
    };

    foreach ($byUser as $uid => $uLogs) {
        $openShift = null; // ['ts' => int, 'date' => string]
        foreach ($uLogs as $lg) {
            $scannedAt = (string) ($lg['scanned_at'] ?? '');
            $scanTs = strtotime($scannedAt);
            if (!$scanTs) {
                continue;
            }
            $scanDate = date('Y-m-d', $scanTs);
            $action = strtolower(trim((string) ($lg['scan_action'] ?? 'check_in')));
            $access = strtolower(trim((string) ($lg['access_status'] ?? 'granted')));
            $punct = strtolower(trim((string) ($lg['punctuality_status'] ?? 'on_time')));
            $cpName = trim((string) ($lg['checkpoint_name'] ?? ''));

            if ($access !== 'granted') {
                if ($scanDate >= $fromDate && $scanDate <= $toDate) {
                    $bKey = $initBucket($uid, $scanDate);
                    $rollups[$bKey]['scan_count']++;
                    $rollups[$bKey]['denied_count']++;
                    if ($rollups[$bKey]['checkpoint_name'] === null && $cpName !== '') {
                        $rollups[$bKey]['checkpoint_name'] = substr($cpName, 0, 150);
                    }
                }
                continue;
            }

            if ($action === 'check_in') {
                // Close any lingering earlier open shift cleanly before starting a new one
                if ($openShift !== null && $openShift['date'] >= $fromDate && $openShift['date'] <= $toDate) {
                    $prevKey = $initBucket($uid, $openShift['date']);
                    if ($openShift['date'] === $scanDate) {
                        $gapMin = max(0, min(480, (int) round(($scanTs - $openShift['ts']) / 60)));
                        $rollups[$prevKey]['worked_minutes'] += $gapMin;
                    } else {
                        $stdEndTs = strtotime($openShift['date'] . ' 17:00:00') ?: ($openShift['ts'] + 240 * 60);
                        $fallbackMin = $stdEndTs > $openShift['ts']
                            ? min($overtimeThresholdMin, (int) round(($stdEndTs - $openShift['ts']) / 60))
                            : 240;
                        $rollups[$prevKey]['worked_minutes'] += max(0, $fallbackMin);
                    }
                }

                if ($scanDate <= $toDate) {
                    $openShift = ['ts' => $scanTs, 'date' => $scanDate];
                } else {
                    $openShift = null;
                }

                if ($scanDate >= $fromDate && $scanDate <= $toDate) {
                    $bKey = $initBucket($uid, $scanDate);
                    $rollups[$bKey]['scan_count']++;
                    $rollups[$bKey]['checkin_count']++;
                    if ($rollups[$bKey]['first_checkin_at'] === null) {
                        $rollups[$bKey]['first_checkin_at'] = date('Y-m-d H:i:s', $scanTs);
                    }
                    if ($cpName !== '') {
                        $rollups[$bKey]['checkpoint_name'] = substr($cpName, 0, 150);
                    }
                    if ($punct === 'late') {
                        $rollups[$bKey]['is_late'] = true;
                        $defaultCallTs = strtotime($scanDate . ' 08:00:00') ?: $scanTs;
                        $calcLate = $scanTs > $defaultCallTs ? (int) round(($scanTs - $defaultCallTs) / 60) : 15;
                        $rollups[$bKey]['late_minutes'] = max($rollups[$bKey]['late_minutes'], max(1, min(600, $calcLate)));
                    }
                }
            } elseif ($action === 'check_out') {
                if ($openShift !== null && ($scanTs - $openShift['ts']) >= 0 && ($scanTs - $openShift['ts']) <= (20 * 3600)) {
                    $shiftDate = $openShift['date'];
                    if ($shiftDate >= $fromDate && $shiftDate <= $toDate) {
                        $bKey = $initBucket($uid, $shiftDate);
                        $rollups[$bKey]['scan_count']++;
                        $rollups[$bKey]['checkout_count']++;
                        $rollups[$bKey]['last_checkout_at'] = date('Y-m-d H:i:s', $scanTs);
                        $durMin = max(1, (int) round(($scanTs - $openShift['ts']) / 60));
                        $rollups[$bKey]['worked_minutes'] += $durMin;
                        if ($rollups[$bKey]['checkpoint_name'] === null && $cpName !== '') {
                            $rollups[$bKey]['checkpoint_name'] = substr($cpName, 0, 150);
                        }
                    }
                    $openShift = null;
                } elseif ($scanDate >= $fromDate && $scanDate <= $toDate) {
                    $bKey = $initBucket($uid, $scanDate);
                    $rollups[$bKey]['scan_count']++;
                    $rollups[$bKey]['checkout_count']++;
                    $rollups[$bKey]['last_checkout_at'] = date('Y-m-d H:i:s', $scanTs);
                }
            } else {
                // access_verify scan
                if ($scanDate >= $fromDate && $scanDate <= $toDate) {
                    $bKey = $initBucket($uid, $scanDate);
                    $rollups[$bKey]['scan_count']++;
                }
            }
        }

        // Handle still-open shift at end of user's log stream
        if ($openShift !== null && $openShift['date'] >= $fromDate && $openShift['date'] <= $toDate) {
            $bKey = $initBucket($uid, $openShift['date']);
            if ($openShift['date'] === $todayIso && $nowTs > $openShift['ts']) {
                $liveMin = min(960, (int) round(($nowTs - $openShift['ts']) / 60));
                $rollups[$bKey]['worked_minutes'] += max(0, $liveMin);
            } elseif ($openShift['date'] < $todayIso) {
                $stdEndTs = strtotime($openShift['date'] . ' 17:00:00') ?: ($openShift['ts'] + 240 * 60);
                $fallbackMin = $stdEndTs > $openShift['ts']
                    ? min($overtimeThresholdMin, (int) round(($stdEndTs - $openShift['ts']) / 60))
                    : 240;
                $rollups[$bKey]['worked_minutes'] += max(0, $fallbackMin);
            }
        }
    }

    // Overlay HR-approved leave_requests overlapping [fromDate, toDate]
    try {
        $lrStmt = $pdo->prepare("
            SELECT `user_id`, `leave_type`, `start_date`, `end_date`
            FROM `leave_requests`
            WHERE `status` = 'approved'
              AND `start_date` <= ?
              AND `end_date` >= ?
        ");
        $lrStmt->execute([$toDate, $fromDate]);
        foreach ($lrStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $uid = (int) ($lr['user_id'] ?? 0);
            if ($uid <= 0 || !isset($usersMap[$uid])) {
                continue;
            }
            $curStr = max($fromDate, (string) $lr['start_date']);
            $endStr = min($toDate, (string) $lr['end_date']);
            $lType = substr(trim((string) ($lr['leave_type'] ?? 'Vacation')) ?: 'Vacation', 0, 64);
            $curTs = strtotime($curStr . ' 00:00:00');
            $endTs = strtotime($endStr . ' 00:00:00');
            $guard = 0;
            while ($curTs !== false && $endTs !== false && $curTs <= $endTs && $guard < 400) {
                $dIso = date('Y-m-d', $curTs);
                $bKey = $initBucket($uid, $dIso);
                $rollups[$bKey]['leave_type'] = $lType;
                $curTs = strtotime('+1 day', $curTs);
                $guard++;
            }
        }
    } catch (Throwable $e) {}

    // Finalize attendance_state & overtime_minutes for each bucket
    foreach ($rollups as $bKey => &$row) {
        $row['worked_minutes'] = max(0, min(1440, (int) $row['worked_minutes']));
        if ($row['checkin_count'] > 0) {
            $row['overtime_minutes'] = max(0, $row['worked_minutes'] - $overtimeThresholdMin);
            $row['attendance_state'] = $row['is_late'] ? 'present_late' : 'present_ontime';
        } elseif ($row['leave_type'] !== null) {
            $row['worked_minutes'] = 0;
            $row['overtime_minutes'] = 0;
            $row['attendance_state'] = 'on_leave';
        } elseif ($row['denied_count'] > 0) {
            $row['worked_minutes'] = 0;
            $row['overtime_minutes'] = 0;
            $row['attendance_state'] = 'denied_only';
        } else {
            // Pure verify or orphan checkout with no check-in
            $row['overtime_minutes'] = 0;
            $row['attendance_state'] = 'present_ontime';
        }
    }
    unset($row);

    // Atomically replace [fromDate, toDate] slice in daily_attendance_rollups
    $inTx = $pdo->inTransaction();
    if (!$inTx) {
        $pdo->beginTransaction();
    }
    try {
        $delSt = $pdo->prepare("DELETE FROM `daily_attendance_rollups` WHERE `work_date` >= ? AND `work_date` <= ?");
        $delSt->execute([$fromDate, $toDate]);

        if (!empty($rollups)) {
            $insSt = $pdo->prepare("
                INSERT INTO `daily_attendance_rollups` (
                    `work_date`, `user_id`, `department`, `role_key`,
                    `first_checkin_at`, `last_checkout_at`,
                    `worked_minutes`, `overtime_minutes`, `late_minutes`,
                    `scan_count`, `checkin_count`, `checkout_count`, `denied_count`,
                    `checkpoint_name`, `leave_type`, `attendance_state`
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($rollups as $r) {
                $insSt->execute([
                    $r['work_date'],
                    $r['user_id'],
                    $r['department'],
                    $r['role_key'],
                    $r['first_checkin_at'],
                    $r['last_checkout_at'],
                    $r['worked_minutes'],
                    $r['overtime_minutes'],
                    $r['late_minutes'],
                    $r['scan_count'],
                    $r['checkin_count'],
                    $r['checkout_count'],
                    $r['denied_count'],
                    $r['checkpoint_name'],
                    $r['leave_type'],
                    $r['attendance_state'],
                ]);
            }
        }
        if (!$inTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if (!$inTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return count($rollups);
}
