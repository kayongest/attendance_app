<?php
/**
 * aBility Manager (id_badges.php#pane-kiosk) — Gate Terminal & Access Matrix API
 * Powers the 4-Tier Access Matrix (L1-L4), Dual Checkpoint Selector (Stock Warehouse vs Event Venue),
 * Paired Check-In / Check-Out State Machine, Shift Relief Coordination, and User Activity Timeline.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
$reqOrigin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
$serverHost = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
if ($reqOrigin !== '' && $serverHost !== '') {
    $originHost = (string) (parse_url($reqOrigin, PHP_URL_HOST) ?? '');
    $originPort = parse_url($reqOrigin, PHP_URL_PORT);
    $originHostPort = $originHost . ($originPort ? ':' . $originPort : '');
    if (strcasecmp($originHostPort, $serverHost) === 0 || strcasecmp($originHost, explode(':', $serverHost)[0]) === 0) {
        header('Access-Control-Allow-Origin: ' . $reqOrigin);
        header('Vary: Origin');
        header('Access-Control-Allow-Credentials: true');
    }
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/db.php';

function hexToRgbString(string $hex): string
{
    $clean = ltrim($hex, '#');
    if (strlen($clean) === 3) {
        $r = hexdec(substr($clean, 0, 1) . substr($clean, 0, 1));
        $g = hexdec(substr($clean, 1, 1) . substr($clean, 1, 1));
        $b = hexdec(substr($clean, 2, 1) . substr($clean, 2, 1));
    } elseif (strlen($clean) >= 6) {
        $r = hexdec(substr($clean, 0, 2));
        $g = hexdec(substr($clean, 2, 2));
        $b = hexdec(substr($clean, 4, 2));
    } else {
        return '37, 99, 235';
    }
    return "{$r}, {$g}, {$b}";
}

function getClearanceMatrixFromDb(PDO $pdo, array $tierCounts = []): array
{
    try {
        $stmt = $pdo->query("SELECT * FROM `access_clearance_levels` ORDER BY `sort_order` ASC, `id` ASC");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rows)) {
            $list = [];
            foreach ($rows as $r) {
                $code = strtoupper(trim((string)$r['code']));
                $color = trim((string)($r['color'] ?: '#2563eb'));
                $venueRule = strtoupper(trim((string)($r['venue_rule'] ?: 'YES')));
                $stockRule = strtoupper(trim((string)($r['stock_rule'] ?: 'NO')));
                $title = trim((string)$r['title']);
                $short = trim((string)($r['short_name'] ?: $title));
                $key = trim((string)$r['level_key']);

                $list[] = [
                    'id' => (int) $r['id'],
                    'key' => $key,
                    'level_key' => $key,
                    'code' => $code,
                    'title' => $title,
                    'short' => $short,
                    'short_name' => $short,
                    'color' => $color,
                    'bg' => $r['bg'] ?: '#f8fafc',
                    'border' => $r['border'] ?: '#e2e8f0',
                    'badge_bg' => $r['badge_bg'] ?: ('rgba(' . hexToRgbString($color) . ', 0.14)'),
                    'icon' => $r['icon'] ?: 'fa-shield-halved',
                    'description' => trim((string)($r['description'] ?? '')),
                    'venue_rule' => $venueRule,
                    'venue_Rule' => $venueRule,
                    'stock_rule' => $stockRule,
                    'is_system' => (int) ($r['is_system'] ?? 0),
                    'is_active' => (int) ($r['is_active'] ?? 1),
                    'sort_order' => (int) ($r['sort_order'] ?? 0),
                    'member_count' => $tierCounts[$code] ?? 0,
                ];
            }
            return $list;
        }
    } catch (Throwable $e) {}

    // Fallback if table query fails
    $rawMatrix = getFourTierMatrixSpec();
    $clearanceMatrix = [];
    foreach (['L1_VENUE_BASIC', 'L2_TECH_STAGE', 'L3_STOCK_WAREHOUSE', 'L4_ALL_ACCESS'] as $mKey) {
        $m = $rawMatrix[$mKey];
        $m['id'] = 0;
        $m['level_key'] = $mKey;
        $m['short_name'] = $m['short'] ?? $m['title'];
        $m['is_system'] = 1;
        $m['is_active'] = 1;
        $m['member_count'] = $tierCounts[$m['code']] ?? 0;
        $clearanceMatrix[] = $m;
    }
    return $clearanceMatrix;
}

function normalizeClearanceTier(string $rawLevel, string $role = 'user'): array
{
    static $cachedMatrix = null;
    if ($cachedMatrix === null) {
        $cachedMatrix = [];
        try {
            $dummy = '';
            $pdo = getDbConnection($dummy);
            $stmt = $pdo->query("SELECT * FROM `access_clearance_levels` ORDER BY `sort_order` ASC, `id` ASC");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $code = strtoupper(trim((string)$r['code']));
                $key = strtoupper(trim((string)$r['level_key']));
                $color = trim((string)($r['color'] ?: '#2563eb'));
                $venueRule = strtoupper(trim((string)($r['venue_rule'] ?: 'YES')));
                $stockRule = strtoupper(trim((string)($r['stock_rule'] ?: 'NO')));
                $spec = [
                    'id' => (int)$r['id'],
                    'key' => $key,
                    'level_key' => $key,
                    'code' => $code,
                    'title' => trim((string)$r['title']),
                    'short' => trim((string)($r['short_name'] ?: $r['title'])),
                    'short_name' => trim((string)($r['short_name'] ?: $r['title'])),
                    'color' => $color,
                    'bg' => $r['bg'] ?: '#f8fafc',
                    'border' => $r['border'] ?: '#e2e8f0',
                    'badge_bg' => $r['badge_bg'] ?: ('rgba(' . hexToRgbString($color) . ', 0.14)'),
                    'icon' => $r['icon'] ?: 'fa-shield-halved',
                    'description' => trim((string)($r['description'] ?? '')),
                    'venue_rule' => $venueRule,
                    'venue_Rule' => $venueRule,
                    'stock_rule' => $stockRule,
                    'stock_access' => in_array(strtolower($stockRule), ['all', 'full']) ? 'all' : (strtolower($stockRule) === 'yes' ? 'assigned_or_all' : 'none'),
                    'venue_access' => strtolower($venueRule) === 'all' ? 'all' : 'assigned_or_all',
                    'is_system' => (int)($r['is_system'] ?? 0),
                    'is_active' => (int)($r['is_active'] ?? 1),
                ];
                $cachedMatrix[$key] = $spec;
                $cachedMatrix[$code] = $spec;
            }
        } catch (Throwable $e) {}

        if (empty($cachedMatrix)) {
            $cachedMatrix = getFourTierMatrixSpec();
        }
    }

    $upper = strtoupper(trim($rawLevel));
    if (isset($cachedMatrix[$upper])) {
        return $cachedMatrix[$upper];
    }
    // Check prefix
    foreach ($cachedMatrix as $k => $spec) {
        if ($k === $upper || (strlen($k) >= 2 && strpos($upper, $k) === 0)) {
            return $spec;
        }
    }

    $r = strtolower(trim($role));
    if (in_array($r, ['admin', 'manager', 'stock_manager', 'tech_lead', 'cto', 'executive', 'director'], true)) {
        return $cachedMatrix['L4_ALL_ACCESS'] ?? $cachedMatrix['L4'] ?? reset($cachedMatrix);
    }
    if ($r === 'stock_controller') {
        return $cachedMatrix['L3_STOCK_WAREHOUSE'] ?? $cachedMatrix['L3'] ?? reset($cachedMatrix);
    }
    if ($r === 'technician') {
        return $cachedMatrix['L2_TECH_STAGE'] ?? $cachedMatrix['L2'] ?? reset($cachedMatrix);
    }
    return $cachedMatrix['L1_VENUE_BASIC'] ?? $cachedMatrix['L1'] ?? reset($cachedMatrix);
}

function sanitizeBadgePrefix(string $raw): string
{
    $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($raw)));
    return substr($clean, 0, 16);
}

function formatRewBadgeCode(int $userId, ?string $dbBadgeCode = null): string
{
    $trimmed = strtoupper(trim((string) $dbBadgeCode));
    if ($trimmed !== '' && preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,30}$/', $trimmed)) {
        return $trimmed;
    }
    return 'REW-BADGE-' . str_pad((string) $userId, 4, '0', STR_PAD_LEFT);
}

function resolveDepartmentBadgePrefix(PDO $pdo, string $department, ?array &$cache = null): string
{
    if ($cache === null) {
        $cache = [];
        ensureDepartmentsTable($pdo);
        try {
            $rows = $pdo->query("SELECT `code`, `name`, `badge_prefix` FROM `departments`")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $pref = sanitizeBadgePrefix((string) ($r['badge_prefix'] ?? ''));
                if ($pref === '') {
                    $pref = defaultBadgePrefixForDepartment((string) ($r['name'] ?? ''), (string) ($r['code'] ?? ''));
                }
                $dn = strtolower(trim((string) ($r['name'] ?? '')));
                $dc = strtolower(trim((string) ($r['code'] ?? '')));
                if ($dn !== '') $cache[$dn] = $pref;
                if ($dc !== '') $cache[$dc] = $pref;
            }
        } catch (Throwable $e) {}
    }
    $key = strtolower(trim($department));
    if ($key !== '' && isset($cache[$key])) {
        return $cache[$key];
    }
    return defaultBadgePrefixForDepartment($department, '');
}

function generateNextDepartmentBadgeCode(
    PDO $pdo,
    string $department,
    int $excludeUserId = 0,
    int $padDigits = 2,
    ?string $prefixOverride = null,
    array &$reservedCodes = []
): string {
    $prefix = $prefixOverride !== null && trim($prefixOverride) !== ''
        ? sanitizeBadgePrefix($prefixOverride)
        : resolveDepartmentBadgePrefix($pdo, $department);
    if ($prefix === '') {
        $prefix = 'REW';
    }
    $pad = max(2, min(4, $padDigits));
    $likePattern = $prefix . '-%';
    $usedNums = [];
    $usedExact = [];
    try {
        if ($excludeUserId > 0) {
            $st = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` != ? AND UPPER(`badge_code`) LIKE ?");
            $st->execute([$excludeUserId, $likePattern]);
        } else {
            $st = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE UPPER(`badge_code`) LIKE ?");
            $st->execute([$likePattern]);
        }
        while ($bc = $st->fetchColumn()) {
            $u = strtoupper(trim((string) $bc));
            $usedExact[$u] = true;
            if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/', $u, $m)) {
                $usedNums[(int) $m[1]] = true;
            }
        }
    } catch (Throwable $e) {}

    foreach ($reservedCodes as $rc => $_) {
        $u = strtoupper((string) $rc);
        $usedExact[$u] = true;
        if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/', $u, $m)) {
            $usedNums[(int) $m[1]] = true;
        }
    }

    $seq = 1;
    while (isset($usedNums[$seq])) {
        $seq++;
    }
    $candidate = $prefix . '-' . str_pad((string) $seq, $pad, '0', STR_PAD_LEFT);
    while (isset($usedExact[strtoupper($candidate)])) {
        $seq++;
        $candidate = $prefix . '-' . str_pad((string) $seq, $pad, '0', STR_PAD_LEFT);
    }
    $reservedCodes[strtoupper($candidate)] = true;
    return $candidate;
}

function formatStaffCode(int $userId): string
{
    return 'ABL-' . str_pad((string) $userId, 3, '0', STR_PAD_LEFT);
}

// resolveProfileImageUrl() and computeInitials() are provided by db.php

function evaluateCheckpointAccess(array $userBadgeRow, string $checkpointType, int $checkpointId): array
{
    $badgeStatus = strtolower(trim((string) ($userBadgeRow['badge_status'] ?? 'active')));
    $tier = normalizeClearanceTier(
        (string) ($userBadgeRow['clearance_level'] ?? ''),
        (string) ($userBadgeRow['role'] ?? 'user')
    );

    if ($badgeStatus !== 'active') {
        return [
            'allowed' => false,
            'reason' => 'ID Badge is currently ' . strtoupper($badgeStatus) . ' — Contact System Admin',
            'tier' => $tier,
        ];
    }

    if ($checkpointType === 'stock_warehouse') {
        $stockMode = strtolower(trim((string) ($userBadgeRow['stock_access_mode'] ?? '')));
        if ($tier['code'] === 'L1' || $stockMode === 'none') {
            return [
                'allowed' => false,
                'reason' => 'Level 1 (Venue Crew) is not authorized for Stock Warehouses',
                'tier' => $tier,
            ];
        }
        if ($stockMode === 'selected') {
            $allowedIds = json_decode((string) ($userBadgeRow['allowed_stock_ids'] ?? '[]'), true);
            if (is_array($allowedIds) && !empty($allowedIds) && !in_array($checkpointId, array_map('intval', $allowedIds), true)) {
                return [
                    'allowed' => false,
                    'reason' => 'Badge restricted to specific Stock Warehouses only',
                    'tier' => $tier,
                ];
            }
        }
        return [
            'allowed' => true,
            'reason' => 'Authorized for Stock Warehouse access (' . $tier['code'] . ' — ' . $tier['short'] . ')',
            'tier' => $tier,
        ];
    }

    // Event Venue access
    $venueMode = strtolower(trim((string) ($userBadgeRow['venue_access_mode'] ?? 'all')));
    if ($venueMode === 'none' && $tier['code'] !== 'L4') {
        return [
            'allowed' => false,
            'reason' => 'Badge has Venue Access disabled',
            'tier' => $tier,
        ];
    }

    return [
        'allowed' => true,
        'reason' => 'Authorized for Event Venue access (' . $tier['code'] . ' — ' . $tier['short'] . ')',
        'tier' => $tier,
    ];
}

function buildVerificationCardPayload(
    PDO $pdo,
    array $crewMember,
    string $checkpointType,
    int $checkpointId,
    string $checkpointName,
    ?array $overrideScanResult = null
): array {
    $eval = evaluateCheckpointAccess($crewMember, $checkpointType, $checkpointId);
    $allowed = $overrideScanResult['allowed'] ?? $eval['allowed'];
    $reason = $overrideScanResult['reason'] ?? $eval['reason'];
    $action = $overrideScanResult['action'] ?? ($crewMember['daily_state'] === 'checked_out' ? 'check_out' : 'check_in');
    $punctuality = $overrideScanResult['punctuality'] ?? strtolower((string) ($crewMember['punctuality_code'] ?? 'on_time'));
    $punctualityLabel = $overrideScanResult['punctuality_label'] ?? (string) ($crewMember['punctuality'] ?? 'ON TIME');

    $checkInFull = $overrideScanResult['check_in_time'] ?? ($crewMember['check_in_full'] ?? null);
    $checkOutFull = $overrideScanResult['check_out_time'] ?? ($crewMember['check_out_full'] ?? null);

    $roleUpper = strtoupper(str_replace('_', ' ', (string) ($crewMember['role'] ?? 'TECHNICIAN')));
    $deptUpper = strtoupper(trim((string) ($crewMember['department'] ?? 'OPERATIONS')));
    $rolePill = $roleUpper . ' - ' . $deptUpper;

    $callTime = $overrideScanResult['call_time'] ?? '08:00';
    $nowTs = time();
    $schedTs = strtotime(date('Y-m-d') . ' ' . $callTime . ':00') ?: strtotime(date('Y-m-d 08:00:00'));
    $diffMinutes = (int) round(($nowTs - $schedTs) / 60);

    return [
        'ok' => true,
        'allowed' => (bool) $allowed,
        'reason' => (string) $reason,
        'action' => (string) $action,
        'punctuality' => (string) $punctuality,
        'punctuality_label' => (string) $punctualityLabel,
        'call_time' => $callTime,
        'diff_minutes' => $diffMinutes,
        'checkpoint_type' => $checkpointType,
        'checkpoint_id' => $checkpointId,
        'checkpoint_name' => $checkpointName,
        'scanned_at' => $overrideScanResult['scanned_at'] ?? date('H:i:s'),
        'check_in_time' => $checkInFull,
        'check_out_time' => $checkOutFull,
        'badge' => [
            'user_id' => (int) $crewMember['id'],
            'full_name' => (string) $crewMember['full_name'],
            'username' => (string) $crewMember['username'],
            'role' => (string) $crewMember['role'],
            'role_pill' => $rolePill,
            'department' => (string) $crewMember['department'],
            'phone' => (string) $crewMember['phone'],
            'profile_image' => $crewMember['profile_image_url'],
            'initials' => (string) $crewMember['initials'],
            'badge_code' => (string) $crewMember['badge_code'],
            'raw_badge_code' => (string) $crewMember['raw_badge_code'],
            'staff_code' => (string) $crewMember['staff_code'],
            'clearance_level' => (string) $crewMember['clearance_level'],
            'clearance_code' => (string) $crewMember['clearance_code'],
            'clearance_title' => (string) $crewMember['clearance_title'],
            'clearance_short' => (string) $crewMember['clearance_short'],
            'clearance_color' => (string) $crewMember['clearance_color'],
            'badge_status' => (string) $crewMember['badge_status'],
            'daily_state' => (string) $crewMember['daily_state'],
        ],
    ];
}


function ensureRolesTable(PDO $pdo): void
{
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `roles` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `role_key` VARCHAR(64) NOT NULL UNIQUE,
                `role_name` VARCHAR(120) DEFAULT NULL,
                `title` VARCHAR(120) DEFAULT NULL,
                `clearance_level` VARCHAR(50) DEFAULT NULL,
                `department` VARCHAR(80) DEFAULT 'Production',
                `description` TEXT DEFAULT NULL,
                `is_system` TINYINT(1) NOT NULL DEFAULT 0,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
        $cols = $pdo->query("SHOW COLUMNS FROM `roles`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('title', $cols, true)) {
            $pdo->exec("ALTER TABLE `roles` ADD `title` VARCHAR(120) NULL");
            $pdo->exec("UPDATE `roles` SET `title` = `role_name` WHERE `title` IS NULL OR `title` = ''");
        }
        if (!in_array('role_name', $cols, true)) {
            $pdo->exec("ALTER TABLE `roles` ADD `role_name` VARCHAR(120) NULL");
            $pdo->exec("UPDATE `roles` SET `role_name` = `title` WHERE `role_name` IS NULL OR `role_name` = ''");
        }
        if (!in_array('clearance_level', $cols, true)) {
            $pdo->exec("ALTER TABLE `roles` ADD `clearance_level` VARCHAR(50) NULL");
        }
        if (!in_array('department', $cols, true)) {
            $pdo->exec("ALTER TABLE `roles` ADD `department` VARCHAR(80) DEFAULT 'Production'");
        }
        if (!in_array('is_system', $cols, true)) {
            $pdo->exec("ALTER TABLE `roles` ADD `is_system` TINYINT(1) DEFAULT 0");
        }
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `roles`")->fetchColumn();
        if ($cnt === 0) {
            $seedRoles = [
                ['admin', 'Administrator', 'Administrator', 'L4_ALL_ACCESS', 'Executive', 'Full operational control, security matrix management, user provision and badge issuance.', 1],
                ['cto', 'CTO (Executive View)', 'CTO (Executive View)', 'L4_ALL_ACCESS', 'Executive', 'Company-wide read-only executive oversight across live attendance reports, full 5-tier Dispatch Flow, and Wrap-Up reports.', 1],
                ['project_manager', 'Project Manager', 'Project Manager', 'L4_ALL_ACCESS', 'Executive', 'End-to-end event orchestration, client liaison, call times, and department dispatch approvals.', 1],
                ['event_coordinator', 'Event Coordinator', 'Event Coordinator', 'L4_ALL_ACCESS', 'Production', 'Coordinates event schedules, Technical Lead assignments, and cross-department crew readiness.', 1],
                ['stock_manager', 'Stock Logistics Manager', 'Stock Logistics Manager', 'L4_ALL_ACCESS', 'Warehouse', 'Oversees warehouse hubs, inventory movement, and logistics personnel onboarding.', 1],
                ['stock_controller', 'Stock Controller', 'Stock Controller', 'L3_STOCK_WAREHOUSE', 'Warehouse', 'Gate terminal scanning (#pane-kiosk), facility gate custody, and shift relief coordination.', 1],
                ['tech_lead', 'Technical Lead', 'Technical Lead', 'L4_ALL_ACCESS', 'Production', 'Supervises Video, Sound, Lighting, Electrical, Rigging, and Interpretation operations.', 1],
                ['security_manager', 'Security Manager', 'Security Manager', 'L4_ALL_ACCESS', 'Security', 'Reviews initial event support requests, approves Support Staff deployments, and confirms which Security/Support crew to deploy.', 1],
                ['technician', 'Stage & Audio Technician', 'Stage & Audio Technician', 'L2_TECH_STAGE', 'Sound', 'Configures FOH audio arrays, monitor consoles, and mic systems on stage and FOH.', 1],
                ['sound_engineer', 'Lead Sound Engineer', 'Lead Sound Engineer', 'L2_TECH_STAGE', 'Sound', 'Lead acoustic calibration and sound engineering for live events and concert tours.', 0],
                ['lighting_tech', 'Lighting Technician', 'Lighting Technician', 'L2_TECH_STAGE', 'Lighting', 'DMX universes routing, moving-head fixtures, dimmer racks and stage wash fixtures.', 0],
                ['video_director', 'Video Director', 'Video Director', 'L2_TECH_STAGE', 'Video', 'Controls LED video walls, SDI fiber transmission, switchers, and live camera chains.', 0],
                ['electrical_tech', 'Electrical Technician', 'Electrical Technician', 'L2_TECH_STAGE', 'Electrical', 'Manages 3-phase distros, generator sync, power load balancing, and stage electrical safety.', 0],
                ['interpretation_tech', 'Interpretation Technician', 'Interpretation Technician', 'L2_TECH_STAGE', 'Interpretation', 'Sets up Bosch/IR interpretation booths, delegate receivers, and multilingual audio routing.', 0],
                ['stage_manager', 'Stage Manager', 'Stage Manager', 'L2_TECH_STAGE', 'Production', 'Directs stage crew, backstage call-time coordination, and cueing.', 0],
                ['rigging_lead', 'Rigging Lead', 'Rigging Lead', 'L2_TECH_STAGE', 'Rigging', 'Motors, truss rigging, load calculations and safety cable inspections overhead.', 0],
                ['support_staff', 'Support Staff', 'Support Staff', 'L1_VENUE_BASIC', 'Support Staff', 'Site runners, hospitality loaders, cable assistants, and rapid venue turnaround support.', 0],
                ['user', 'Venue Crew', 'Venue Crew', 'L1_VENUE_BASIC', 'Production', 'General event venue operations and support staff. Stock warehouse access restricted.', 0],
                ['security', 'Security Officer', 'Security Officer', 'L1_VENUE_BASIC', 'Security', 'Front of house and gate security perimeter verification.', 0],
                ['driver', 'Logistics Driver', 'Logistics Driver', 'L1_VENUE_BASIC', 'Logistics', 'Cross-facility crew shuttle, loading bay check-in, and transit logistics.', 0],
            ];
            $ins = $pdo->prepare("INSERT INTO `roles` (`role_key`, `role_name`, `title`, `clearance_level`, `department`, `description`, `is_system`, `is_active`) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            foreach ($seedRoles as $sr) {
                $ins->execute($sr);
            }
        } else {
            // Backfill required workflow & operational hierarchy roles on already-populated DBs
            $requiredRoles = [
                ['cto', 'CTO (Executive View)', 'CTO (Executive View)', 'L4_ALL_ACCESS', 'Executive', 'Company-wide read-only executive oversight across live attendance reports, full 5-tier Dispatch Flow, and Wrap-Up reports.', 1],
                ['stock_manager', 'Stock Logistics Manager', 'Stock Logistics Manager', 'L4_ALL_ACCESS', 'Warehouse', 'Oversees warehouse hubs, inventory movement, and logistics personnel onboarding.', 1],
                ['project_manager', 'Project Manager', 'Project Manager', 'L4_ALL_ACCESS', 'Executive', 'End-to-end event orchestration, client liaison, call times, and department dispatch approvals.', 1],
                ['event_coordinator', 'Event Coordinator', 'Event Coordinator', 'L4_ALL_ACCESS', 'Production', 'Coordinates event schedules, Technical Lead assignments, and cross-department crew readiness.', 1],
                ['electrical_tech', 'Electrical Technician', 'Electrical Technician', 'L2_TECH_STAGE', 'Electrical', 'Manages 3-phase distros, generator sync, power load balancing, and stage electrical safety.', 0],
                ['interpretation_tech', 'Interpretation Technician', 'Interpretation Technician', 'L2_TECH_STAGE', 'Interpretation', 'Sets up Bosch/IR interpretation booths, delegate receivers, and multilingual audio routing.', 0],
                ['security_manager', 'Security Manager', 'Security Manager', 'L4_ALL_ACCESS', 'Security', 'Reviews initial event support requests, approves Support Staff deployments, and confirms which Security/Support crew to deploy.', 1],
                ['support_staff', 'Support Staff', 'Support Staff', 'L1_VENUE_BASIC', 'Support Staff', 'Site runners, hospitality loaders, cable assistants, and rapid venue turnaround support.', 0],
            ];
            $chkStmt = $pdo->prepare("SELECT COUNT(*) FROM `roles` WHERE `role_key` = ?");
            $insStmt = $pdo->prepare("INSERT INTO `roles` (`role_key`, `role_name`, `title`, `clearance_level`, `department`, `description`, `is_system`, `is_active`) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
            foreach ($requiredRoles as $req) {
                try {
                    $chkStmt->execute([$req[0]]);
                    if ((int) $chkStmt->fetchColumn() === 0) {
                        $insStmt->execute($req);
                    }
                } catch (Throwable $e) {}
            }
        }
    } catch (Throwable $e) {}
}

function getRolesList(PDO $pdo, array $crew = []): array
{
    ensureRolesTable($pdo);
    $roles = [];
    try {
        $rows = $pdo->query("SELECT * FROM `roles` ORDER BY `id` ASC")->fetchAll();
        foreach ($rows as $r) {
            $rKey = strtolower(trim((string)($r['role_key'] ?? '')));
            if ($rKey === '') continue;
            $rawTitle = trim((string)($r['title'] ?? $r['role_name'] ?? ''));
            if ($rawTitle === '') {
                $rawTitle = ucwords(str_replace('_', ' ', $rKey));
            }
            $rawClearance = trim((string)($r['clearance_level'] ?? ''));
            $tier = normalizeClearanceTier($rawClearance, $rKey);
            $staffCount = 0;
            foreach ($crew as $c) {
                if (strtolower((string)($c['role'] ?? '')) === $rKey) {
                    $staffCount++;
                }
            }
            $roles[] = [
                'id' => (int) ($r['id'] ?? 0),
                'role_key' => $rKey,
                'title' => $rawTitle,
                'clearance_level' => $tier['key'],
                'clearance_code' => $tier['code'],
                'clearance_title' => $tier['title'],
                'clearance_short' => $tier['short'],
                'clearance_color' => $tier['color'],
                'department' => (string) ($r['department'] ?? 'Production'),
                'description' => (string) ($r['description'] ?? ''),
                'is_system' => (int) ($r['is_system'] ?? (in_array($rKey, ['admin', 'manager', 'stock_controller', 'user'], true) ? 1 : 0)),
                'is_active' => (int) ($r['is_active'] ?? 1),
                'staff_count' => $staffCount,
            ];
        }
    } catch (Throwable $e) {}

    if (empty($roles)) {
        $defaultKeys = [
            ['id' => 1, 'role_key' => 'admin', 'title' => 'Administrator', 'clearance_level' => 'L4_ALL_ACCESS', 'department' => 'Executive', 'description' => 'Full operational control, security matrix management, user provision and badge issuance.', 'is_system' => 1, 'is_active' => 1],
            ['id' => 2, 'role_key' => 'stock_controller', 'title' => 'Stock Controller', 'clearance_level' => 'L3_STOCK_WAREHOUSE', 'department' => 'Warehouse', 'description' => 'Gate terminal scanning (#pane-kiosk), facility gate custody, and shift relief coordination.', 'is_system' => 1, 'is_active' => 1],
            ['id' => 3, 'role_key' => 'tech_lead', 'title' => 'Technical Lead', 'clearance_level' => 'L4_ALL_ACCESS', 'department' => 'Production', 'description' => 'Supervises audio, video, lighting and rigging operations across all checkpoints.', 'is_system' => 1, 'is_active' => 1],
            ['id' => 4, 'role_key' => 'technician', 'title' => 'Stage & Audio Technician', 'clearance_level' => 'L2_TECH_STAGE', 'department' => 'Audio', 'description' => 'Configures FOH audio arrays, monitor consoles, and mic systems on stage and FOH.', 'is_system' => 1, 'is_active' => 1],
            ['id' => 5, 'role_key' => 'sound_engineer', 'title' => 'Lead Sound Engineer', 'clearance_level' => 'L2_TECH_STAGE', 'department' => 'Audio', 'description' => 'Lead acoustic calibration and sound engineering for live events and concert tours.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 6, 'role_key' => 'lighting_tech', 'title' => 'Lighting Technician', 'clearance_level' => 'L2_TECH_STAGE', 'department' => 'Lighting', 'description' => 'DMX universes routing, moving-head fixtures, dimmer racks and stage wash fixtures.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 7, 'role_key' => 'video_director', 'title' => 'Video Director', 'clearance_level' => 'L2_TECH_STAGE', 'department' => 'Video', 'description' => 'Controls LED video walls, SDI fiber transmission, switchers, and live camera chains.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 8, 'role_key' => 'stage_manager', 'title' => 'Stage Manager', 'clearance_level' => 'L2_TECH_STAGE', 'department' => 'Production', 'description' => 'Directs stage crew, backstage call-time coordination, and cueing.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 9, 'role_key' => 'rigging_lead', 'title' => 'Rigging Lead', 'clearance_level' => 'L2_TECH_STAGE', 'department' => 'Rigging', 'description' => 'Motors, truss rigging, load calculations and safety cable inspections overhead.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 10, 'role_key' => 'user', 'title' => 'Venue Crew', 'clearance_level' => 'L1_VENUE_BASIC', 'department' => 'Production', 'description' => 'General event venue operations and support staff. Stock warehouse access restricted.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 11, 'role_key' => 'security', 'title' => 'Security Officer', 'clearance_level' => 'L1_VENUE_BASIC', 'department' => 'Security', 'description' => 'Front of house and gate security perimeter verification.', 'is_system' => 0, 'is_active' => 1],
            ['id' => 12, 'role_key' => 'driver', 'title' => 'Logistics Driver', 'clearance_level' => 'L1_VENUE_BASIC', 'department' => 'Logistics', 'description' => 'Cross-facility crew shuttle, loading bay check-in, and transit logistics.', 'is_system' => 0, 'is_active' => 1],
        ];
        foreach ($defaultKeys as $dk) {
            $tier = normalizeClearanceTier($dk['clearance_level'], $dk['role_key']);
            $staffCount = 0;
            foreach ($crew as $c) {
                if (strtolower((string)($c['role'] ?? '')) === $dk['role_key']) {
                    $staffCount++;
                }
            }
            $roles[] = array_merge($dk, [
                'clearance_code' => $tier['code'],
                'clearance_title' => $tier['title'],
                'clearance_short' => $tier['short'],
                'clearance_color' => $tier['color'],
                'staff_count' => $staffCount,
            ]);
        }
    }
    return $roles;
}

function getDepartmentsList(PDO $pdo, array $crew = []): array
{
    ensureDepartmentsTable($pdo);
    try {
        $stmt = $pdo->query("SELECT * FROM `departments` ORDER BY `name` ASC, `id` ASC");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($rows)) {
            $deptCounts = [];
            foreach ($crew as $c) {
                $d = strtolower(trim((string)($c['department'] ?? '')));
                if ($d !== '') {
                    $deptCounts[$d] = ($deptCounts[$d] ?? 0) + 1;
                }
            }

            $list = [];
            foreach ($rows as $r) {
                $nameLower = strtolower(trim((string)$r['name']));
                $codeLower = strtolower(trim((string)$r['code']));
                $staffCount = $deptCounts[$nameLower] ?? $deptCounts[$codeLower] ?? 0;

                $rolesCount = 0;
                try {
                    $rStmt = $pdo->prepare("SELECT COUNT(*) FROM `roles` WHERE LOWER(`department`) = ? OR LOWER(`department`) = ?");
                    $rStmt->execute([$nameLower, $codeLower]);
                    $rolesCount = (int) $rStmt->fetchColumn();
                } catch (Throwable $e) {}

                $rawPrefix = sanitizeBadgePrefix((string) ($r['badge_prefix'] ?? ''));
                $effectivePrefix = $rawPrefix !== '' ? $rawPrefix : defaultBadgePrefixForDepartment((string) $r['name'], (string) $r['code']);

                $list[] = [
                    'id' => (int) $r['id'],
                    'code' => strtoupper(trim((string)$r['code'])),
                    'badge_prefix' => $effectivePrefix,
                    'name' => trim((string)$r['name']),
                    'description' => trim((string)($r['description'] ?? '')),
                    'is_active' => (int) ($r['is_active'] ?? 1),
                    'staff_count' => $staffCount,
                    'roles_count' => $rolesCount,
                    'created_at' => $r['created_at'] ?? null,
                ];
            }
            return $list;
        }
    } catch (Throwable $e) {}
    return [];
}

function getDefaultNavigationItems(): array
{
    return [
        // ── 6 Core Unified Sidebar Hubs (Active by Default) ──
        [
            'nav_group' => 'main',
            'nav_key' => 'overview',
            'label' => 'Dashboard',
            'nav_target' => 'overview',
            'dom_id' => '',
            'node_id' => '2:3285',
            'icon' => 'assets/nav-overview-inactive.svg',
            'active_icon' => 'assets/nav-overview-active.svg',
            'icon_id' => 'nav-icon-overview',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager,cto,project_manager,event_coordinator,tech_lead,technical_lead,security_manager,stock_manager',
            'sort_order' => 1,
            'is_enabled' => 1,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'main',
            'nav_key' => 'dispatch_flow',
            'label' => 'Events & Dispatch',
            'nav_target' => 'dispatch-flow',
            'dom_id' => 'nav-dispatch-flow-btn',
            'node_id' => '',
            'icon' => 'assets/send-15.svg',
            'active_icon' => 'assets/nav-events-active.svg',
            'icon_id' => 'nav-icon-dispatch-flow',
            'badge_type' => 'events',
            'badge_id' => 'sidebar-events-count',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager,cto,project_manager,event_coordinator,tech_lead,technical_lead,security_manager,stock_manager',
            'sort_order' => 2,
            'is_enabled' => 1,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'main',
            'nav_key' => 'terminals',
            'label' => 'Gates & Terminals',
            'nav_target' => 'terminals',
            'dom_id' => 'nav-terminals-btn',
            'node_id' => '',
            'icon' => 'assets/scan-line-13.svg',
            'active_icon' => '',
            'icon_id' => 'nav-icon-terminals',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'all',
            'sort_order' => 3,
            'is_enabled' => 1,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'main',
            'nav_key' => 'users',
            'label' => 'Crew & Badges',
            'nav_target' => 'users',
            'dom_id' => 'nav-users-btn',
            'node_id' => '',
            'icon' => 'assets/nav-team-members.svg',
            'active_icon' => '',
            'icon_id' => 'nav-icon-users',
            'badge_type' => 'users',
            'badge_id' => 'sidebar-users-count',
            'badge_text' => '',
            'allowed_roles' => 'all',
            'sort_order' => 4,
            'is_enabled' => 1,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'onsite_rollcall',
            'label' => 'Roll-Call',
            'nav_target' => 'rollcall',
            'dom_id' => 'sidebar-rollcall-btn',
            'node_id' => '2:3307',
            'icon' => 'assets/nav-team-members.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'onsite',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'all',
            'sort_order' => 1,
            'is_enabled' => 1,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'system_settings',
            'label' => 'Settings',
            'nav_target' => 'settings',
            'dom_id' => 'sidebar-settings-btn',
            'node_id' => '',
            'icon' => 'assets/sliders-horizontal-13.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager',
            'sort_order' => 2,
            'is_enabled' => 1,
            'is_system' => 1,
        ],

        // ── Legacy Absorbed Routes (Disabled in sidebar; accessible via Hub tabs & quick actions) ──
        [
            'nav_group' => 'main',
            'nav_key' => 'events',
            'label' => 'Checkpoints & Venues',
            'nav_target' => 'events',
            'dom_id' => '',
            'node_id' => '2:3288',
            'icon' => 'assets/nav-events-inactive.svg',
            'active_icon' => 'assets/nav-events-active.svg',
            'icon_id' => 'nav-icon-events',
            'badge_type' => 'events',
            'badge_id' => 'sidebar-events-legacy-count',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,tech_lead,technical_lead,security_manager,stock_manager,stock_controller',
            'sort_order' => 20,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'main',
            'nav_key' => 'create_event',
            'label' => 'Create Event',
            'nav_target' => 'create-event',
            'dom_id' => 'nav-create-event-btn',
            'node_id' => '',
            'icon' => 'assets/calendar-days-15.svg',
            'active_icon' => 'assets/nav-events-active.svg',
            'icon_id' => 'nav-icon-create-event',
            'badge_type' => 'events',
            'badge_id' => 'sidebar-create-event-count',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,tech_lead,technical_lead',
            'sort_order' => 21,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'main',
            'nav_key' => 'attendees',
            'label' => 'Staff ID Badges',
            'nav_target' => 'attendees',
            'dom_id' => '',
            'node_id' => '2:3292',
            'icon' => 'assets/nav-attendees-inactive.svg',
            'active_icon' => 'assets/nav-attendees-active.svg',
            'icon_id' => 'nav-icon-attendees',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'all',
            'sort_order' => 22,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'standalone_portals',
            'label' => 'Gates & On-Site',
            'nav_target' => 'standalone-portals',
            'dom_id' => 'sidebar-onsite-share-btn',
            'node_id' => '',
            'icon' => 'assets/scan-line-13.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'standalone_portals',
            'badge_id' => 'sidebar-portals-count',
            'badge_text' => '04',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,stock_manager,tech_lead,technical_lead,security_manager,stock_controller',
            'sort_order' => 23,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'shift_relief',
            'label' => 'Shift Relief & Swaps',
            'nav_target' => 'shift-relief',
            'dom_id' => 'sidebar-shift-relief-btn',
            'node_id' => '',
            'icon' => 'assets/refresh-cw.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'shift_relief',
            'badge_id' => 'sidebar-shift-relief-badge',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,stock_manager,stock_controller',
            'sort_order' => 24,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'set_calltime',
            'label' => 'Set Call Time',
            'nav_target' => 'calltime',
            'dom_id' => 'sidebar-calltime-btn',
            'node_id' => '',
            'icon' => 'assets/metric-calendar-clock.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'calltime',
            'badge_id' => 'sidebar-active-calltime-pill',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,tech_lead,technical_lead,security_manager,stock_manager',
            'sort_order' => 25,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'station_lock',
            'label' => 'Station Lock (PIN)',
            'nav_target' => 'station-lock',
            'dom_id' => 'sidebar-station-lock-btn',
            'node_id' => '2:3310',
            'icon' => 'assets/nav-integrations.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 26,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'reset_today_scans',
            'label' => "Reset Today’s Scans",
            'nav_target' => 'reset-scans',
            'dom_id' => 'sidebar-reset-demo-btn',
            'node_id' => '2:3313',
            'icon' => 'assets/nav-settings.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 27,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_controls',
            'label' => 'Navigation & Widgets',
            'nav_target' => 'settings:controls',
            'dom_id' => 'sidebar-settings-sub-controls',
            'node_id' => '',
            'icon' => 'assets/nav-settings.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager',
            'sort_order' => 28,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_branding',
            'label' => 'Branding & Theme',
            'nav_target' => 'settings:branding',
            'dom_id' => 'sidebar-settings-sub-branding',
            'node_id' => '',
            'icon' => 'assets/sparkles.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager',
            'sort_order' => 29,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_flow',
            'label' => 'Security & Clearance',
            'nav_target' => 'settings:flow',
            'dom_id' => 'sidebar-settings-sub-flow',
            'node_id' => '',
            'icon' => 'assets/sliders-horizontal-13.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager',
            'sort_order' => 30,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_accounts',
            'label' => 'System & Offline/PWA',
            'nav_target' => 'settings:accounts',
            'dom_id' => 'sidebar-settings-sub-accounts',
            'node_id' => '',
            'icon' => 'assets/shield-lock.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator,manager',
            'sort_order' => 31,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_relief',
            'label' => 'Relief & Geo-QR',
            'nav_target' => 'settings:relief',
            'dom_id' => 'sidebar-settings-sub-relief',
            'node_id' => '',
            'icon' => 'assets/refresh-cw.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 32,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_dispatch',
            'label' => 'Dispatch Hierarchy',
            'nav_target' => 'settings:dispatch',
            'dom_id' => 'sidebar-settings-sub-dispatch',
            'node_id' => '',
            'icon' => 'assets/map-grid.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 33,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_links',
            'label' => 'Shared Links',
            'nav_target' => 'settings:links',
            'dom_id' => 'sidebar-settings-sub-links',
            'node_id' => '',
            'icon' => 'assets/key-round-13.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 34,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
        [
            'nav_group' => 'workspace',
            'nav_key' => 'settings_pwa',
            'label' => 'PWA (Android & iOS)',
            'nav_target' => 'settings:pwa',
            'dom_id' => 'sidebar-settings-sub-pwa',
            'node_id' => '',
            'icon' => 'assets/globe-12.svg',
            'active_icon' => '',
            'icon_id' => '',
            'badge_type' => 'none',
            'badge_id' => '',
            'badge_text' => '',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 35,
            'is_enabled' => 0,
            'is_system' => 1,
        ],
    ];
}

function ensureNavigationTables(PDO $pdo, bool $forceReset = false): void
{
    static $navVerifiedDbs = [];
    try {
        $currentDb = (string) ($pdo->query("SELECT DATABASE()")->fetchColumn() ?: 'default');
        if (!$forceReset && !empty($navVerifiedDbs[$currentDb])) {
            return;
        }
        if (!$forceReset) {
            try {
                $vSt = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_schema_version' LIMIT 1");
                $vSt->execute();
                if ((string) ($vSt->fetchColumn() ?: '') === '20261221_v38') {
                    $navVerifiedDbs[$currentDb] = true;
                    return;
                }
            } catch (Throwable $e) {}
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `app_settings` (
                `setting_key` VARCHAR(64) PRIMARY KEY,
                `setting_value` TEXT DEFAULT NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
        if ($forceReset) {
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('main_nav_enabled', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('workspace_nav_enabled', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        } else {
            $pdo->exec("INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('main_nav_enabled', '1')");
            $pdo->exec("INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('workspace_nav_enabled', '1')");
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `navigation_items` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `nav_group` VARCHAR(32) NOT NULL DEFAULT 'main',
                `nav_key` VARCHAR(64) NOT NULL UNIQUE,
                `label` VARCHAR(120) NOT NULL,
                `nav_target` VARCHAR(160) NOT NULL DEFAULT 'overview',
                `dom_id` VARCHAR(80) DEFAULT NULL,
                `node_id` VARCHAR(40) DEFAULT NULL,
                `icon` VARCHAR(255) DEFAULT 'assets/nav-overview-inactive.svg',
                `active_icon` VARCHAR(255) DEFAULT NULL,
                `icon_id` VARCHAR(80) DEFAULT NULL,
                `badge_type` VARCHAR(40) DEFAULT 'none',
                `badge_id` VARCHAR(80) DEFAULT NULL,
                `badge_text` VARCHAR(32) DEFAULT NULL,
                `allowed_roles` TEXT DEFAULT NULL,
                `sort_order` INT NOT NULL DEFAULT 10,
                `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `is_system` TINYINT(1) NOT NULL DEFAULT 0,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");

        $navCols = $pdo->query("SHOW COLUMNS FROM `navigation_items`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('nav_group', $navCols, true)) {
            $pdo->exec("ALTER TABLE `navigation_items` ADD `nav_group` VARCHAR(32) NOT NULL DEFAULT 'main' AFTER `id`");
        }

        if ($forceReset) {
            $pdo->exec("DELETE FROM `navigation_items`");
        }
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `navigation_items`")->fetchColumn();
        $wsCnt = (int) $pdo->query("SELECT COUNT(*) FROM `navigation_items` WHERE `nav_group` = 'workspace'")->fetchColumn();
        if ($cnt === 0 || ($wsCnt === 0 && !$forceReset)) {
            $ins = $pdo->prepare("
                INSERT IGNORE INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach (getDefaultNavigationItems() as $it) {
                $grp = (string) ($it['nav_group'] ?? 'main');
                if ($cnt > 0 && $grp !== 'workspace') {
                    continue;
                }
                $ins->execute([
                    $grp,
                    $it['nav_key'],
                    $it['label'],
                    $it['nav_target'],
                    $it['dom_id'],
                    $it['node_id'],
                    $it['icon'],
                    $it['active_icon'],
                    $it['icon_id'],
                    $it['badge_type'],
                    $it['badge_id'],
                    $it['badge_text'],
                    $it['allowed_roles'],
                    $it['sort_order'],
                    $it['is_enabled'],
                    $it['is_system'],
                ]);
            }
        }

        // Upgrade legacy modal-only workspace targets on system items to their dedicated pages
        $pageTargetUpgrades = [
            'action:shift-relief' => 'shift-relief',
            'action:calltime' => 'calltime',
            'action:rollcall' => 'rollcall',
            'action:station-lock' => 'station-lock',
            'action:reset-scans' => 'reset-scans',
        ];
        $upStmt = $pdo->prepare("UPDATE `navigation_items` SET `nav_target` = ? WHERE `is_system` = 1 AND `nav_target` = ?");
        foreach ($pageTargetUpgrades as $oldTgt => $newTgt) {
            $upStmt->execute([$newTgt, $oldTgt]);
        }

        // One-time migration: enable read-only On-Site Roll-Call access for technicians and field crew
        $migChk = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_onsite_tech_v1' LIMIT 1");
        $migChk->execute();
        if (!$migChk->fetchColumn()) {
            $pdo->prepare("UPDATE `navigation_items` SET `allowed_roles` = 'all' WHERE `nav_key` = 'onsite_rollcall' AND `is_system` = 1")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_onsite_tech_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: add Admin "Share On-Site Link" item to Checkpoint Controls sidebar
        $migShare = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_share_onsite_v1' LIMIT 1");
        $migShare->execute();
        if (!$migShare->fetchColumn()) {
            $pdo->prepare("
                INSERT IGNORE INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES ('workspace', 'share_onsite_link', 'Share On-Site Link', 'action:onsite-share', 'sidebar-onsite-share-btn', '', 'assets/key-round-13.svg', '', '', 'none', '', '', 'admin,administrator', 6, 1, 1)
            ")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_share_onsite_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: add Ndera Warehouse, BK Arena, and KCC standalone gate links to Checkpoint Controls sidebar
        $migGates = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_standalone_gates_v1' LIMIT 1");
        $migGates->execute();
        if (!$migGates->fetchColumn()) {
            $gateRoles = 'admin,administrator,manager,project_manager,stock_manager,tech_lead,technical_lead,stock_controller';
            $gateIns = $pdo->prepare("
                INSERT IGNORE INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES ('workspace', ?, ?, ?, ?, '', 'assets/scan-line-13.svg', '', '', 'none', '', '', ?, ?, 1, 1)
            ");
            foreach ([
                ['gate_ndera', 'Ndera Warehouse Gate', 'ndera-gate.php', 'sidebar-gate-ndera-btn', $gateRoles, 7],
                ['gate_bk_arena', 'BK Arena Gate', 'bk-arena-gate.php', 'sidebar-gate-bk-arena-btn', $gateRoles, 8],
                ['gate_kcc', 'KCC Gate', 'kcc-gate.php', 'sidebar-gate-kcc-btn', $gateRoles, 9],
            ] as $gateRow) {
                $gateIns->execute($gateRow);
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_standalone_gates_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: consolidate 3 standalone gates + onsite.php share link into ONE sidebar nav-item
        $migUnified = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_unified_portals_v1' LIMIT 1");
        $migUnified->execute();
        if (!$migUnified->fetchColumn()) {
            $pdo->prepare("DELETE FROM `navigation_items` WHERE `is_system` = 1 AND `nav_key` IN ('gate_ndera', 'gate_bk_arena', 'gate_kcc')")->execute();
            $unifiedRoles = 'admin,administrator,manager,project_manager,stock_manager,tech_lead,technical_lead,stock_controller';
            $upStmtUnified = $pdo->prepare("
                UPDATE `navigation_items`
                SET `nav_key` = 'standalone_portals',
                    `label` = 'Gates & On-Site',
                    `nav_target` = 'action:onsite-share',
                    `dom_id` = 'sidebar-onsite-share-btn',
                    `icon` = 'assets/scan-line-13.svg',
                    `badge_type` = 'custom',
                    `badge_text` = '04',
                    `allowed_roles` = ?
                WHERE `nav_key` = 'share_onsite_link'
            ");
            $upStmtUnified->execute([$unifiedRoles]);
            $pdo->prepare("
                INSERT IGNORE INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES ('workspace', 'standalone_portals', 'Gates & On-Site', 'action:onsite-share', 'sidebar-onsite-share-btn', '', 'assets/scan-line-13.svg', '', '', 'custom', '', '04', ?, 6, 1, 1)
            ")->execute([$unifiedRoles]);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_unified_portals_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: route Gates & On-Site sidebar nav-item to dedicated standalone-portals page
        $migPortalsPage = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_portals_page_v2' LIMIT 1");
        $migPortalsPage->execute();
        if (!$migPortalsPage->fetchColumn()) {
            $pdo->prepare("
                UPDATE `navigation_items`
                SET `nav_target` = 'standalone-portals',
                    `badge_type` = 'standalone_portals',
                    `badge_id` = 'sidebar-portals-count'
                WHERE `nav_key` IN ('standalone_portals', 'share_onsite_link')
            ")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_portals_page_v2', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: consolidate sidebar to 5 Main Nav items + 6 Checkpoint Controls
        $migConsolidated = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_consolidated_v3' LIMIT 1");
        $migConsolidated->execute();
        if (!$migConsolidated->fetchColumn()) {
            $pdo->prepare("
                DELETE FROM `navigation_items`
                WHERE `is_system` = 1
                  AND `nav_key` IN ('venue_security', 'stock-manager', 'access_matrix')
            ")->execute();

            $pdo->prepare("
                UPDATE `navigation_items`
                SET `label` = 'Checkpoints & Venues',
                    `nav_group` = 'main',
                    `sort_order` = 2,
                    `allowed_roles` = 'admin,administrator,manager,project_manager,stock_manager,stock_controller'
                WHERE `is_system` = 1 AND `nav_key` = 'events'
            ")->execute();

            $pdo->prepare("
                UPDATE `navigation_items`
                SET `label` = 'Staff ID Badges',
                    `nav_group` = 'main',
                    `sort_order` = 4
                WHERE `is_system` = 1 AND `nav_key` = 'attendees'
            ")->execute();

            $wsReorder = [
                'shift_relief' => 1,
                'set_calltime' => 2,
                'onsite_rollcall' => 3,
                'standalone_portals' => 4,
                'station_lock' => 5,
                'reset_today_scans' => 6,
            ];
            $wsStmt = $pdo->prepare("
                UPDATE `navigation_items`
                SET `nav_group` = 'workspace', `sort_order` = ?
                WHERE `is_system` = 1 AND `nav_key` = ?
            ");
            foreach ($wsReorder as $wsKey => $wsOrder) {
                $wsStmt->execute([$wsOrder, $wsKey]);
            }

            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_consolidated_v3', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: add Settings & System Flow Explorer item to Checkpoint Controls sidebar
        $migSettings = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_settings_flow_v1' LIMIT 1");
        $migSettings->execute();
        if (!$migSettings->fetchColumn()) {
            $settingsRoles = 'admin,administrator,manager,project_manager,event_coordinator,tech_lead,technical_lead,stock_manager,stock_controller';
            $pdo->prepare("
                INSERT IGNORE INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES ('workspace', 'system_settings', 'Settings & Flow', 'settings', 'sidebar-settings-btn', '', 'assets/sliders-horizontal-13.svg', '', '', 'none', '', '', ?, 7, 1, 1)
            ")->execute([$settingsRoles]);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_settings_flow_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: ensure event_coordinator & tech_lead & electrical/interpretation/support roles have synced system nav visibility
        $migDispatch = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_dispatch_roles_v1' LIMIT 1");
        $migDispatch->execute();
        if (!$migDispatch->fetchColumn()) {
            $upNavRoles = $pdo->prepare("UPDATE `navigation_items` SET `allowed_roles` = ? WHERE `is_system` = 1 AND `nav_key` = ?");
            foreach (getDefaultNavigationItems() as $defNav) {
                $upNavRoles->execute([$defNav['allowed_roles'], $defNav['nav_key']]);
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_dispatch_roles_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: add Main Navigation items for Create Event and Operational Command & Department Dispatch Flow
        $migCreateDispatch = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_dispatch_create_event_v1' LIMIT 1");
        $migCreateDispatch->execute();
        if (!$migCreateDispatch->fetchColumn()) {
            $insNavItem = $pdo->prepare("
                INSERT INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    `nav_group` = VALUES(`nav_group`),
                    `label` = VALUES(`label`),
                    `nav_target` = VALUES(`nav_target`),
                    `dom_id` = VALUES(`dom_id`),
                    `icon` = VALUES(`icon`),
                    `active_icon` = VALUES(`active_icon`),
                    `icon_id` = VALUES(`icon_id`),
                    `badge_type` = VALUES(`badge_type`),
                    `badge_id` = VALUES(`badge_id`),
                    `allowed_roles` = VALUES(`allowed_roles`),
                    `sort_order` = VALUES(`sort_order`),
                    `is_enabled` = VALUES(`is_enabled`),
                    `is_system` = VALUES(`is_system`)
            ");
            foreach (getDefaultNavigationItems() as $defNav) {
                if (in_array((string) ($defNav['nav_key'] ?? ''), ['create_event', 'dispatch_flow'], true)) {
                    $insNavItem->execute([
                        $defNav['nav_group'] ?? 'main',
                        $defNav['nav_key'],
                        $defNav['label'],
                        $defNav['nav_target'],
                        $defNav['dom_id'] ?? '',
                        $defNav['node_id'] ?? '',
                        $defNav['icon'] ?? '',
                        $defNav['active_icon'] ?? '',
                        $defNav['icon_id'] ?? '',
                        $defNav['badge_type'] ?? 'none',
                        $defNav['badge_id'] ?? '',
                        $defNav['badge_text'] ?? '',
                        $defNav['allowed_roles'] ?? 'all',
                        (int) ($defNav['sort_order'] ?? 10),
                        (int) ($defNav['is_enabled'] ?? 1),
                        (int) ($defNav['is_system'] ?? 1),
                    ]);
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_dispatch_create_event_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: add Checkpoint Controls Settings submenu items for per-section access control
        $migSettingsSub = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_settings_subitems_v1' LIMIT 1");
        $migSettingsSub->execute();
        if (!$migSettingsSub->fetchColumn()) {
            $insSubNav = $pdo->prepare("
                INSERT IGNORE INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach (getDefaultNavigationItems() as $defNav) {
                if (strpos((string) ($defNav['nav_target'] ?? ''), 'settings:') === 0) {
                    $insSubNav->execute([
                        $defNav['nav_group'] ?? 'workspace',
                        $defNav['nav_key'],
                        $defNav['label'],
                        $defNav['nav_target'],
                        $defNav['dom_id'] ?? '',
                        $defNav['node_id'] ?? '',
                        $defNav['icon'] ?? '',
                        $defNav['active_icon'] ?? '',
                        $defNav['icon_id'] ?? '',
                        $defNav['badge_type'] ?? 'none',
                        $defNav['badge_id'] ?? '',
                        $defNav['badge_text'] ?? '',
                        $defNav['allowed_roles'] ?? 'all',
                        (int) ($defNav['sort_order'] ?? 10),
                        (int) ($defNav['is_enabled'] ?? 1),
                        (int) ($defNav['is_system'] ?? 1),
                    ]);
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_settings_subitems_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: rename dispatch_flow Main Navigation item to Dispatch Flow
        $migDispatchLabel = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_dispatch_flow_label_v1' LIMIT 1");
        $migDispatchLabel->execute();
        if (!$migDispatchLabel->fetchColumn()) {
            $pdo->prepare("
                UPDATE `navigation_items`
                SET `label` = 'Dispatch Flow'
                WHERE `is_system` = 1
                  AND `nav_key` = 'dispatch_flow'
                  AND `label` IN ('Operational Command & Department Dispatch Flow', 'Operational Command &amp; Department Dispatch Flow', 'Department Dispatch Flow')
            ")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_dispatch_flow_label_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: grant security_manager access to core operational navigation items
        $migSecMgrNav = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_security_manager_v1' LIMIT 1");
        $migSecMgrNav->execute();
        if (!$migSecMgrNav->fetchColumn()) {
            $smNavKeys = ['overview', 'events', 'attendees', 'set_calltime', 'standalone_portals', 'system_settings', 'settings_flow', 'settings_relief', 'settings_pwa'];
            $smPlaceholders = implode(',', array_fill(0, count($smNavKeys), '?'));
            $smStmt = $pdo->prepare("
                UPDATE `navigation_items`
                SET `allowed_roles` = CONCAT(`allowed_roles`, ',security_manager')
                WHERE `is_system` = 1
                  AND `nav_key` IN ({$smPlaceholders})
                  AND LOWER(TRIM(`allowed_roles`)) != 'all'
                  AND FIND_IN_SET('security_manager', REPLACE(LOWER(`allowed_roles`), ' ', '')) = 0
            ");
            $smStmt->execute($smNavKeys);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_security_manager_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: restrict Settings -> Dispatch Hierarchy workbench mirror to Administrators only
        $migDispatchAdmin = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_dispatch_workbench_admin_only_v1' LIMIT 1");
        $migDispatchAdmin->execute();
        if (!$migDispatchAdmin->fetchColumn()) {
            $pdo->prepare("
                UPDATE `navigation_items`
                SET `allowed_roles` = 'admin,administrator,manager'
                WHERE `nav_key` = 'settings_dispatch' OR `nav_target` = 'settings:dispatch'
            ")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_dispatch_workbench_admin_only_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: ensure security_manager can access Dispatch Flow even when nav roles were customized
        $migSecMgrDispatch = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_security_manager_dispatch_v1' LIMIT 1");
        $migSecMgrDispatch->execute();
        if (!$migSecMgrDispatch->fetchColumn()) {
            $pdo->prepare("
                UPDATE `navigation_items`
                SET `allowed_roles` = CONCAT(`allowed_roles`, ',security_manager')
                WHERE (`nav_key` = 'dispatch_flow' OR `nav_target` = 'dispatch-flow')
                  AND LOWER(TRIM(COALESCE(`allowed_roles`, ''))) != 'all'
                  AND TRIM(COALESCE(`allowed_roles`, '')) != ''
                  AND FIND_IN_SET('security_manager', REPLACE(LOWER(`allowed_roles`), ' ', '')) = 0
            ")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_security_manager_dispatch_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: consolidate 22-item sidebar into 6 streamlined core hubs
        $migCompact6 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_compact_6item_v1' LIMIT 1");
        $migCompact6->execute();
        if (!$migCompact6->fetchColumn()) {
            $coreUpdates = [
                'overview'        => ['label' => 'Dashboard',         'nav_group' => 'main',      'sort_order' => 1, 'is_enabled' => 1, 'badge_type' => 'none',   'badge_id' => '', 'allowed_roles' => 'admin,administrator,manager,cto,project_manager,event_coordinator,tech_lead,technical_lead,security_manager,stock_manager'],
                'dispatch_flow'   => ['label' => 'Events & Dispatch', 'nav_group' => 'main',      'sort_order' => 2, 'is_enabled' => 1, 'badge_type' => 'events', 'badge_id' => 'sidebar-events-count', 'allowed_roles' => 'admin,administrator,manager,cto,project_manager,event_coordinator,tech_lead,technical_lead,security_manager,stock_manager'],
                'terminals'       => ['label' => 'Gates & Terminals', 'nav_group' => 'main',      'sort_order' => 3, 'is_enabled' => 1, 'badge_type' => 'none',   'badge_id' => '', 'allowed_roles' => 'all'],
                'users'           => ['label' => 'Crew & Badges',     'nav_group' => 'main',      'sort_order' => 4, 'is_enabled' => 1, 'badge_type' => 'users',  'badge_id' => 'sidebar-users-count', 'allowed_roles' => 'all'],
                'onsite_rollcall' => ['label' => 'Roll-Call',         'nav_group' => 'workspace', 'sort_order' => 1, 'is_enabled' => 1, 'badge_type' => 'onsite', 'badge_id' => '', 'allowed_roles' => 'all'],
                'system_settings' => ['label' => 'Settings',          'nav_group' => 'workspace', 'sort_order' => 2, 'is_enabled' => 1, 'badge_type' => 'none',   'badge_id' => '', 'allowed_roles' => 'admin,administrator,manager'],
            ];
            $updCore = $pdo->prepare("
                UPDATE `navigation_items`
                SET `label` = ?, `nav_group` = ?, `sort_order` = ?, `is_enabled` = ?, `badge_type` = ?, `badge_id` = ?, `allowed_roles` = ?
                WHERE `nav_key` = ?
            ");
            foreach ($coreUpdates as $k => $cfg) {
                $updCore->execute([$cfg['label'], $cfg['nav_group'], $cfg['sort_order'], $cfg['is_enabled'], $cfg['badge_type'], $cfg['badge_id'], $cfg['allowed_roles'], $k]);
            }
            $absorbedKeys = [
                'events', 'create_event', 'attendees', 'standalone_portals', 'shift_relief',
                'set_calltime', 'station_lock', 'reset_today_scans',
                'settings_flow', 'settings_relief', 'settings_dispatch', 'settings_links',
                'settings_branding', 'settings_accounts', 'settings_pwa', 'settings_controls',
            ];
            $inAbs = implode(',', array_fill(0, count($absorbedKeys), '?'));
            $pdo->prepare("UPDATE `navigation_items` SET `is_enabled` = 0 WHERE `nav_key` IN ({$inAbs})")->execute($absorbedKeys);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_compact_6item_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time cleanup v2: ensure absorbed 'events' and 'settings_accounts' are disabled cleanly
        $migCompact6v2 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_compact_6item_v2' LIMIT 1");
        $migCompact6v2->execute();
        if (!$migCompact6v2->fetchColumn()) {
            $pdo->prepare("UPDATE `navigation_items` SET `is_enabled` = 0 WHERE `nav_key` IN ('events', 'settings_accounts', 'create_event', 'attendees', 'standalone_portals', 'shift_relief', 'set_calltime', 'station_lock', 'reset_today_scans')")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_compact_6item_v2', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: grant CTO (Executive View) read-only access to Dashboard and Events & Dispatch
        $migCtoNav = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_cto_executive_v1' LIMIT 1");
        $migCtoNav->execute();
        if ($forceReset || !$migCtoNav->fetchColumn()) {
            $selNavRoles = $pdo->prepare("SELECT `allowed_roles` FROM `navigation_items` WHERE `nav_key` = ? LIMIT 1");
            $updNavRoles = $pdo->prepare("UPDATE `navigation_items` SET `allowed_roles` = ? WHERE `nav_key` = ?");
            foreach (['overview', 'dispatch_flow'] as $ctoNavKey) {
                $selNavRoles->execute([$ctoNavKey]);
                $curRolesStr = trim((string) ($selNavRoles->fetchColumn() ?: ''));
                if ($curRolesStr !== '' && strtolower($curRolesStr) !== 'all') {
                    $toks = array_values(array_filter(array_map('trim', explode(',', $curRolesStr))));
                    if (!in_array('cto', array_map('strtolower', $toks), true)) {
                        $toks[] = 'cto';
                        $updNavRoles->execute([implode(',', $toks), $ctoNavKey]);
                    }
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_cto_executive_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: add Leave Requests sidebar item in main group
        $migLeaveNav = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_leave_requests_v1' LIMIT 1");
        $migLeaveNav->execute();
        if ($forceReset || !$migLeaveNav->fetchColumn()) {
            $pdo->exec("
                INSERT IGNORE INTO `navigation_items`
                    (`nav_group`, `nav_key`, `label`, `nav_target`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES
                    ('main', 'leave_requests', 'Leave Requests', 'leave-requests', 'assets/calendar-days-15.svg', '', 'nav-icon-leave-requests', 'leave_requests', 'sidebar-leave-requests-count', 'all', 5, 1, 1)
            ");
            $pdo->prepare("UPDATE `navigation_items` SET `is_enabled` = 1, `nav_group` = 'main', `sort_order` = 5, `allowed_roles` = 'all', `badge_type` = 'leave_requests', `badge_id` = 'sidebar-leave-requests-count' WHERE `nav_key` = 'leave_requests' AND `is_system` = 1")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_leave_requests_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: grant Gate Controller (stock_controller) access to Dashboard so they can view Activity Timeline & Hourly Traffic/COS
        $migCtrlOverview = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_stock_ctrl_dashboard_v1' LIMIT 1");
        $migCtrlOverview->execute();
        if ($forceReset || !$migCtrlOverview->fetchColumn()) {
            $selOvNav = $pdo->prepare("SELECT `allowed_roles` FROM `navigation_items` WHERE `nav_key` = 'overview' LIMIT 1");
            $selOvNav->execute();
            $curOvRoles = trim((string) ($selOvNav->fetchColumn() ?: ''));
            if ($curOvRoles !== '' && strtolower($curOvRoles) !== 'all') {
                $toks = array_values(array_filter(array_map('trim', explode(',', $curOvRoles))));
                if (!in_array('stock_controller', array_map('strtolower', $toks), true)) {
                    $toks[] = 'stock_controller';
                    $pdo->prepare("UPDATE `navigation_items` SET `allowed_roles` = ? WHERE `nav_key` = 'overview'")->execute([implode(',', $toks)]);
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_stock_ctrl_dashboard_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: grant HR (hr) CTO-style company-wide monitoring navigation (Dashboard + Events & Dispatch)
        $migHrNav = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'nav_migrated_hr_monitor_v1' LIMIT 1");
        $migHrNav->execute();
        if ($forceReset || !$migHrNav->fetchColumn()) {
            $selHrNav = $pdo->prepare("SELECT `allowed_roles` FROM `navigation_items` WHERE `nav_key` = ? LIMIT 1");
            $updHrNav = $pdo->prepare("UPDATE `navigation_items` SET `allowed_roles` = ? WHERE `nav_key` = ?");
            foreach (['overview', 'dispatch_flow'] as $hrNavKey) {
                $selHrNav->execute([$hrNavKey]);
                $curHrRoles = trim((string) ($selHrNav->fetchColumn() ?: ''));
                if ($curHrRoles !== '' && strtolower($curHrRoles) !== 'all') {
                    $toks = array_values(array_filter(array_map('trim', explode(',', $curHrRoles))));
                    if (!in_array('hr', array_map('strtolower', $toks), true)) {
                        $toks[] = 'hr';
                        $updHrNav->execute([implode(',', $toks), $hrNavKey]);
                    }
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_migrated_hr_monitor_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('nav_schema_version', '20261221_v38') ON DUPLICATE KEY UPDATE `setting_value` = '20261221_v38'")->execute();
        $navVerifiedDbs[$currentDb] = true;
    } catch (Throwable $e) {}
}

function classifyRollCallRoleCategory(string $roleKey): string
{
    $r = strtolower(trim($roleKey));
    if (in_array($r, ['stock_manager', 'admin', 'administrator', 'manager', 'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager'], true)) {
        return 'supervisor';
    }
    if ($r === 'stock_controller') {
        return 'controller';
    }
    if (in_array($r, ['technician', 'sound_engineer', 'lighting_tech', 'video_director', 'electrical_tech', 'interpretation_tech', 'stage_manager', 'rigging_lead'], true)) {
        return 'technician';
    }
    return 'crew';
}

function getDefaultOnsiteTechnicianPassword(): string
{
    return 'TechSite@2026';
}

function ensureOnsiteShareSettings(PDO $pdo): array
{
    ensureNavigationTables($pdo);
    $keys = ['onsite_share_enabled', 'onsite_share_password_hash', 'onsite_share_session_ver', 'onsite_share_is_default'];
    $map = [];
    try {
        $inPlaceholders = implode(',', array_fill(0, count($keys), '?'));
        $st = $pdo->prepare("SELECT `setting_key`, `setting_value` FROM `app_settings` WHERE `setting_key` IN ({$inPlaceholders})");
        $st->execute($keys);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $map[$row['setting_key']] = (string) ($row['setting_value'] ?? '');
        }

        if (!isset($map['onsite_share_enabled'])) {
            $pdo->prepare("INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_enabled', '1')")->execute();
            $map['onsite_share_enabled'] = '1';
        }
        if (empty($map['onsite_share_password_hash'])) {
            $defaultHash = password_hash(getDefaultOnsiteTechnicianPassword(), PASSWORD_DEFAULT);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_password_hash', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
                ->execute([$defaultHash]);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_is_default', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")
                ->execute();
            $map['onsite_share_password_hash'] = $defaultHash;
            $map['onsite_share_is_default'] = '1';
        }
        if (empty($map['onsite_share_session_ver'])) {
            $pdo->prepare("INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_session_ver', '1')")->execute();
            $map['onsite_share_session_ver'] = '1';
        }
        if (!isset($map['onsite_share_is_default'])) {
            $map['onsite_share_is_default'] = '0';
        }
    } catch (Throwable $e) {
        $map['onsite_share_enabled'] = $map['onsite_share_enabled'] ?? '1';
        $map['onsite_share_session_ver'] = $map['onsite_share_session_ver'] ?? '1';
        $map['onsite_share_is_default'] = $map['onsite_share_is_default'] ?? '0';
    }

    return [
        'enabled' => ($map['onsite_share_enabled'] ?? '1') === '1',
        'password_hash' => (string) ($map['onsite_share_password_hash'] ?? ''),
        'session_ver' => max(1, (int) ($map['onsite_share_session_ver'] ?? 1)),
        'is_default' => ($map['onsite_share_is_default'] ?? '0') === '1',
    ];
}

function updateOnsiteSharePasswordConfig(PDO $pdo, ?bool $enabled, string $newPassword = '', bool $revokeSessions = false): array
{
    $cfg = ensureOnsiteShareSettings($pdo);
    if ($enabled !== null) {
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_enabled', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
            ->execute([$enabled ? '1' : '0']);
    }

    $passwordUpdated = false;
    if ($newPassword !== '') {
        if (strlen($newPassword) < 6) {
            return ['ok' => false, 'status' => 400, 'error' => 'Shared technician password must be at least 6 characters.'];
        }
        $hash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_password_hash', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
            ->execute([$hash]);
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_is_default', '0') ON DUPLICATE KEY UPDATE `setting_value` = '0'")
            ->execute();
        $passwordUpdated = true;
        $revokeSessions = true;
    }

    if ($revokeSessions) {
        $nextVer = $cfg['session_ver'] + 1;
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('onsite_share_session_ver', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
            ->execute([(string) $nextVer]);
    }

    $updatedCfg = ensureOnsiteShareSettings($pdo);
    return [
        'ok' => true,
        'password_updated' => $passwordUpdated,
        'revoked' => $revokeSessions,
        'config' => $updatedCfg,
    ];
}

function isOnsiteViewerSessionAuthorized(PDO $pdo): bool
{
    if (empty($_SESSION['onsite_viewer_authorized'])) {
        return false;
    }
    $cfg = ensureOnsiteShareSettings($pdo);
    if (!$cfg['enabled']) {
        return false;
    }
    $sessVer = (int) ($_SESSION['onsite_viewer_ver'] ?? 0);
    return $sessVer === $cfg['session_ver'];
}

function getNavigationConfig(PDO $pdo): array
{
    ensureNavigationTables($pdo);
    $mainNavEnabled = true;
    $workspaceNavEnabled = true;
    $items = [];
    try {
        $st = $pdo->query("SELECT `setting_key`, `setting_value` FROM `app_settings` WHERE `setting_key` IN ('main_nav_enabled', 'workspace_nav_enabled')");
        while ($sRow = $st->fetch(PDO::FETCH_ASSOC)) {
            if ($sRow['setting_key'] === 'main_nav_enabled') {
                $mainNavEnabled = ((string) $sRow['setting_value'] !== '0');
            } elseif ($sRow['setting_key'] === 'workspace_nav_enabled') {
                $workspaceNavEnabled = ((string) $sRow['setting_value'] !== '0');
            }
        }

        $rows = $pdo->query("SELECT * FROM `navigation_items` ORDER BY `nav_group` ASC, `sort_order` ASC, `id` ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $items[] = [
                'id' => (int) ($r['id'] ?? 0),
                'nav_group' => trim((string) ($r['nav_group'] ?? 'main')) === 'workspace' ? 'workspace' : 'main',
                'nav_key' => trim((string) ($r['nav_key'] ?? '')),
                'label' => trim((string) ($r['label'] ?? '')),
                'nav_target' => trim((string) ($r['nav_target'] ?? 'overview')),
                'dom_id' => trim((string) ($r['dom_id'] ?? '')),
                'node_id' => trim((string) ($r['node_id'] ?? '')),
                'icon' => trim((string) ($r['icon'] ?? 'assets/nav-overview-inactive.svg')),
                'active_icon' => trim((string) ($r['active_icon'] ?? '')),
                'icon_id' => trim((string) ($r['icon_id'] ?? '')),
                'badge_type' => trim((string) ($r['badge_type'] ?? 'none')),
                'badge_id' => trim((string) ($r['badge_id'] ?? '')),
                'badge_text' => trim((string) ($r['badge_text'] ?? '')),
                'allowed_roles' => trim((string) ($r['allowed_roles'] ?? 'all')),
                'sort_order' => (int) ($r['sort_order'] ?? 10),
                'is_enabled' => (int) ($r['is_enabled'] ?? 1),
                'is_system' => (int) ($r['is_system'] ?? 0),
            ];
        }
    } catch (Throwable $e) {}

    if (empty($items)) {
        $defaults = getDefaultNavigationItems();
        foreach ($defaults as $idx => $d) {
            $d['id'] = $idx + 1;
            $d['nav_group'] = $d['nav_group'] ?? 'main';
            $items[] = $d;
        }
    }

    return [
        'main_nav_enabled' => $mainNavEnabled,
        'workspace_nav_enabled' => $workspaceNavEnabled,
        'items' => $items,
    ];
}

function getDefaultOverviewWidgetItems(): array
{
    return [
        [
            'parent_key' => '',
            'widget_key' => 'overview_page_intro',
            'label' => 'Page Header & Title Block',
            'selector' => '#screen-overview > .overview-top-block > .page-intro',
            'dom_id' => '',
            'node_id' => '2:3349',
            'category' => 'header',
            'allowed_roles' => 'all',
            'sort_order' => 1,
            'is_enabled' => 1,
            'description' => 'Gate Operations & Access Matrix title bar and action buttons',
        ],
        [
            'parent_key' => 'overview_page_intro',
            'widget_key' => 'overview_tour_btn',
            'label' => 'Header · Interactive Guided Tour',
            'selector' => '#screen-overview #topbar-menu-tour',
            'dom_id' => 'topbar-menu-tour',
            'node_id' => '',
            'category' => 'header',
            'allowed_roles' => 'all',
            'sort_order' => 2,
            'is_enabled' => 1,
            'description' => 'Guided workflow spotlight tour button',
        ],
        [
            'parent_key' => 'overview_page_intro',
            'widget_key' => 'overview_schedule_roster_btn',
            'label' => 'Header · Schedule Event Roster Button',
            'selector' => '#screen-overview #overview-schedule-roster-btn',
            'dom_id' => 'overview-schedule-roster-btn',
            'node_id' => '',
            'category' => 'header',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,tech_lead,technical_lead',
            'sort_order' => 3,
            'is_enabled' => 1,
            'description' => 'Quick button to open Schedule Event Roster modal',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_checkpoint_bar',
            'label' => 'Checkpoint Selector Bar (Master)',
            'selector' => '#screen-overview .checkpoint-controls-bar',
            'dom_id' => '',
            'node_id' => '2:3356',
            'category' => 'checkpoint',
            'allowed_roles' => 'all',
            'sort_order' => 4,
            'is_enabled' => 1,
            'description' => 'Dual Facility Gate / Event Venue selector and station status bar',
        ],
        [
            'parent_key' => 'overview_checkpoint_bar',
            'widget_key' => 'overview_cp_type_toggle',
            'label' => 'Checkpoint · Facility Gate / Event Venue Tabs',
            'selector' => '#screen-overview .checkpoint-controls-bar .cp-type-toggle',
            'dom_id' => '',
            'node_id' => '',
            'category' => 'checkpoint',
            'allowed_roles' => 'all',
            'sort_order' => 5,
            'is_enabled' => 1,
            'description' => 'Facility Gate (L2-L4) vs Event Venue (L1-L4) toggle pills',
        ],
        [
            'parent_key' => 'overview_checkpoint_bar',
            'widget_key' => 'overview_cp_select',
            'label' => 'Checkpoint · Active Checkpoint Dropdown',
            'selector' => '#screen-overview .checkpoint-controls-bar .js-checkpoint-select',
            'dom_id' => '',
            'node_id' => '',
            'category' => 'checkpoint',
            'allowed_roles' => 'all',
            'sort_order' => 6,
            'is_enabled' => 1,
            'description' => 'Active gate or event venue dropdown selector',
        ],
        [
            'parent_key' => 'overview_checkpoint_bar',
            'widget_key' => 'overview_station_lock_pill',
            'label' => 'Checkpoint · Multi-Checkpoint / Lock Station Pill',
            'selector' => '#screen-overview .checkpoint-controls-bar .js-station-lock-btn',
            'dom_id' => '',
            'node_id' => '2:3362',
            'category' => 'checkpoint',
            'allowed_roles' => 'all',
            'sort_order' => 7,
            'is_enabled' => 1,
            'description' => 'Station PIN lock mode indicator and quick lock trigger',
        ],
        [
            'parent_key' => 'overview_checkpoint_bar',
            'widget_key' => 'overview_cp_meta',
            'label' => 'Checkpoint · Call-Time & Clearance Meta',
            'selector' => '#screen-overview .checkpoint-controls-bar .checkpoint-right-group',
            'dom_id' => '',
            'node_id' => '2:3366',
            'category' => 'checkpoint',
            'allowed_roles' => 'all',
            'sort_order' => 8,
            'is_enabled' => 1,
            'description' => 'Active checkpoint call time and authorized tiers summary',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_metrics_grid',
            'label' => 'Gate Telemetry KPI Cards Grid (Master)',
            'selector' => '#screen-overview > .overview-top-block > .metrics-grid',
            'dom_id' => '',
            'node_id' => '2:3372',
            'category' => 'kpi',
            'allowed_roles' => 'all',
            'sort_order' => 9,
            'is_enabled' => 1,
            'description' => '4-card KPI telemetry strip with sparklines',
        ],
        [
            'parent_key' => 'overview_metrics_grid',
            'widget_key' => 'overview_kpi_badges',
            'label' => 'KPI Card 1 · Active ID Badges',
            'selector' => '#screen-overview .metrics-grid .metric-card[data-node-id="2:3373"]',
            'dom_id' => 'overview-tier-breakdown',
            'node_id' => '2:3373',
            'category' => 'kpi',
            'allowed_roles' => 'all',
            'sort_order' => 10,
            'is_enabled' => 1,
            'description' => 'Total active badges & L1-L8 tier breakdown card',
        ],
        [
            'parent_key' => 'overview_metrics_grid',
            'widget_key' => 'overview_kpi_onsite',
            'label' => 'KPI Card 2 · Currently On-Site (Roll-Call)',
            'selector' => '#screen-overview .metrics-grid .metric-card[data-node-id="2:3393"]',
            'dom_id' => '',
            'node_id' => '2:3393',
            'category' => 'kpi',
            'allowed_roles' => 'all',
            'sort_order' => 11,
            'is_enabled' => 1,
            'description' => 'Live checked-in roll-call count card',
        ],
        [
            'parent_key' => 'overview_metrics_grid',
            'widget_key' => 'overview_kpi_checkins',
            'label' => 'KPI Card 3 · Venue vs. Facility Check-Ins',
            'selector' => '#screen-overview .metrics-grid .metric-card[data-node-id="2:3413"]',
            'dom_id' => '',
            'node_id' => '2:3413',
            'category' => 'kpi',
            'allowed_roles' => 'all',
            'sort_order' => 12,
            'is_enabled' => 1,
            'description' => 'Today granted check-ins split by Venue vs Stock Gate',
        ],
        [
            'parent_key' => 'overview_metrics_grid',
            'widget_key' => 'overview_kpi_exceptions',
            'label' => 'KPI Card 4 · Late & Denied Scans',
            'selector' => '#screen-overview .metrics-grid .metric-card[data-node-id="2:3433"]',
            'dom_id' => '',
            'node_id' => '2:3433',
            'category' => 'kpi',
            'allowed_roles' => 'all',
            'sort_order' => 13,
            'is_enabled' => 1,
            'description' => 'Today late arrivals and access denied exceptions card',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_dispatch_requests',
            'label' => 'Dispatch Board — Ongoing, Confirmed, Pending & Ended (Master)',
            'selector' => '#screen-overview #overview-dispatch-requests-card',
            'dom_id' => 'overview-dispatch-requests-card',
            'node_id' => '',
            'category' => 'dispatch',
            'allowed_roles' => 'admin,administrator,cto,project_manager,event_coordinator,tech_lead,technical_lead,security_manager',
            'sort_order' => 13,
            'is_enabled' => 1,
            'description' => 'Four-stage Event Dispatch Board with Admin live timer controls and role-scoped visibility',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_timeline_card',
            'label' => 'User Activity Timeline Widget (Master)',
            'selector' => '#screen-overview .timeline-card-overview',
            'dom_id' => 'timeline-feed-list',
            'node_id' => '2:3516',
            'category' => 'timeline',
            'allowed_roles' => 'all',
            'sort_order' => 14,
            'is_enabled' => 1,
            'description' => 'Live activity stream card with filters, reports, and feed',
        ],
        [
            'parent_key' => 'overview_timeline_card',
            'widget_key' => 'overview_timeline_clear_btn',
            'label' => 'Timeline · Reset Logs Button',
            'selector' => '#screen-overview #timeline-clear-btn',
            'dom_id' => 'timeline-clear-btn',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'admin,administrator',
            'sort_order' => 15,
            'is_enabled' => 1,
            'description' => 'Reset today gate activity logs button',
        ],
        [
            'parent_key' => 'overview_timeline_card',
            'widget_key' => 'overview_timeline_add_btn',
            'label' => 'Timeline · + Add Log Button',
            'selector' => '#screen-overview .timeline-card-overview .js-open-create-timeline-btn',
            'dom_id' => '',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'admin,administrator,stock_manager',
            'sort_order' => 16,
            'is_enabled' => 1,
            'description' => 'Manual gate log entry creation button',
        ],
        [
            'parent_key' => 'overview_timeline_card',
            'widget_key' => 'overview_timeline_filters',
            'label' => 'Timeline · Search & Scope Filter Bar',
            'selector' => '#screen-overview .timeline-card-overview .timeline-filter-bar',
            'dom_id' => 'timeline-search-input',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'all',
            'sort_order' => 17,
            'is_enabled' => 1,
            'description' => 'Timeline text search and venue/status scope dropdown',
        ],
        [
            'parent_key' => 'overview_timeline_card',
            'widget_key' => 'overview_shift_report_toolbar',
            'label' => 'Timeline · Shift Report Toolbar',
            'selector' => '#screen-overview #shift-report-toolbar',
            'dom_id' => 'shift-report-toolbar',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'all',
            'sort_order' => 18,
            'is_enabled' => 1,
            'description' => 'Date range selector and report export toolbar',
        ],
        [
            'parent_key' => 'overview_shift_report_toolbar',
            'widget_key' => 'overview_timeline_export_csv',
            'label' => 'Shift Report · Export CSV Button',
            'selector' => '#screen-overview #timeline-export-csv-btn',
            'dom_id' => 'timeline-export-csv-btn',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'all',
            'sort_order' => 19,
            'is_enabled' => 1,
            'description' => 'Download shift attendance CSV button',
        ],
        [
            'parent_key' => 'overview_shift_report_toolbar',
            'widget_key' => 'overview_timeline_print_pdf',
            'label' => 'Shift Report · Client PDF / Sign-Off',
            'selector' => '#screen-overview #timeline-print-btn',
            'dom_id' => 'timeline-print-btn',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'all',
            'sort_order' => 20,
            'is_enabled' => 1,
            'description' => 'Generate printable branded client shift sign-off report',
        ],
        [
            'parent_key' => 'overview_timeline_card',
            'widget_key' => 'overview_timeline_pagination',
            'label' => 'Timeline · Pagination Footer',
            'selector' => '#screen-overview .timeline-card-overview .timeline-pagination-bar',
            'dom_id' => 'timeline-prev-btn',
            'node_id' => '',
            'category' => 'timeline',
            'allowed_roles' => 'all',
            'sort_order' => 21,
            'is_enabled' => 1,
            'description' => 'Prev/Next pagination strip below the timeline feed',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_techlead_card',
            'label' => 'Tech Lead Assigned Crew Card (Master)',
            'selector' => '#screen-overview #tech-lead-roster-overview-card',
            'dom_id' => 'tech-lead-roster-overview-card',
            'node_id' => '',
            'category' => 'techlead',
            'allowed_roles' => 'tech_lead,technical_lead',
            'sort_order' => 22,
            'is_enabled' => 1,
            'description' => 'Assigned Crew & Locations telemetry card',
        ],
        [
            'parent_key' => 'overview_techlead_card',
            'widget_key' => 'overview_techlead_reset_all',
            'label' => 'Tech Lead Card · Reset All Button',
            'selector' => '#screen-overview #techlead-card-reset-all-btn',
            'dom_id' => 'techlead-card-reset-all-btn',
            'node_id' => '',
            'category' => 'techlead',
            'allowed_roles' => 'tech_lead,technical_lead',
            'sort_order' => 23,
            'is_enabled' => 1,
            'description' => 'Reset assigned crew back to standby action link',
        ],
        [
            'parent_key' => 'overview_techlead_card',
            'widget_key' => 'overview_techlead_open_roster',
            'label' => 'Tech Lead Card · Schedule Roster ↗',
            'selector' => '#screen-overview #techlead-card-open-roster-btn',
            'dom_id' => 'techlead-card-open-roster-btn',
            'node_id' => '',
            'category' => 'techlead',
            'allowed_roles' => 'tech_lead,technical_lead',
            'sort_order' => 24,
            'is_enabled' => 1,
            'description' => 'Quick Schedule Roster shortcut link inside Tech Lead card',
        ],
        [
            'parent_key' => 'overview_techlead_card',
            'widget_key' => 'overview_techlead_coordinates',
            'label' => 'Tech Lead Card · Last Located Telemetry',
            'selector' => '#screen-overview #tech-lead-roster-overview-card .metric-coordinates',
            'dom_id' => 'techlead-roster-last-location',
            'node_id' => '',
            'category' => 'techlead',
            'allowed_roles' => 'tech_lead,technical_lead',
            'sort_order' => 25,
            'is_enabled' => 1,
            'description' => 'Latest checkpoint & scan timestamp strip',
        ],
        [
            'parent_key' => 'overview_techlead_card',
            'widget_key' => 'overview_techlead_breakdown',
            'label' => 'Tech Lead Card · Location Crew Breakdown',
            'selector' => '#screen-overview #techlead-roster-breakdown',
            'dom_id' => 'techlead-roster-breakdown',
            'node_id' => '',
            'category' => 'techlead',
            'allowed_roles' => 'tech_lead,technical_lead',
            'sort_order' => 26,
            'is_enabled' => 1,
            'description' => 'Interactive location rows showing crew counts and reset buttons',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_allocation_card',
            'label' => 'Hourly Traffic & Currently On-Site Card (Master)',
            'selector' => '#screen-overview #overview-allocation-card',
            'dom_id' => 'overview-allocation-card',
            'node_id' => '2:3454',
            'category' => 'allocation',
            'allowed_roles' => 'all',
            'sort_order' => 27,
            'is_enabled' => 1,
            'description' => 'Right-hand analytics card holding Traffic Chart and Currently On-Site (COS) roster',
        ],
        [
            'parent_key' => 'overview_allocation_card',
            'widget_key' => 'overview_allocation_switcher',
            'label' => 'Traffic & COS · View Switcher Tabs',
            'selector' => '#screen-overview #overview-map-switcher',
            'dom_id' => 'overview-map-switcher',
            'node_id' => '',
            'category' => 'allocation',
            'allowed_roles' => 'all',
            'sort_order' => 28,
            'is_enabled' => 1,
            'description' => 'View toggle buttons between Traffic Chart and Currently On-Site',
        ],
        [
            'parent_key' => 'overview_allocation_card',
            'widget_key' => 'overview_traffic_chart_view',
            'label' => 'Traffic & COS · Hourly Traffic Chart View',
            'selector' => '#screen-overview #overview-traffic-chart-view',
            'dom_id' => 'overview-traffic-chart-view',
            'node_id' => '',
            'category' => 'allocation',
            'allowed_roles' => 'all',
            'sort_order' => 29,
            'is_enabled' => 1,
            'description' => 'Dual-bar hourly check-in chart for Venues vs Facility Gates',
        ],
        [
            'parent_key' => 'overview_allocation_card',
            'widget_key' => 'overview_cos_view',
            'label' => 'Traffic & COS · Currently On-Site (COS) View',
            'selector' => '#screen-overview #overview-cos-view',
            'dom_id' => 'overview-cos-view',
            'node_id' => '',
            'category' => 'allocation',
            'allowed_roles' => 'all',
            'sort_order' => 30,
            'is_enabled' => 1,
            'description' => 'Filterable grid of personnel currently checked in on-site',
        ],
        [
            'parent_key' => '',
            'widget_key' => 'overview_crew_roster',
            'label' => 'Production Crew & Staff Roster (Master)',
            'selector' => '#screen-overview > section.directory-card[data-node-id="2:3533"]',
            'dom_id' => 'overview-attendee-rows',
            'node_id' => '2:3533',
            'category' => 'roster',
            'allowed_roles' => 'admin,administrator,manager,project_manager,event_coordinator,stock_manager,stock_controller',
            'sort_order' => 31,
            'is_enabled' => 1,
            'description' => 'Full bottom crew directory & paired check-in/out table',
        ],
        [
            'parent_key' => 'overview_crew_roster',
            'widget_key' => 'overview_roster_actions',
            'label' => 'Crew Roster · Export & Open Kiosk Buttons',
            'selector' => '#screen-overview section.directory-card[data-node-id="2:3533"] .directory-actions',
            'dom_id' => '',
            'node_id' => '2:3541',
            'category' => 'roster',
            'allowed_roles' => 'all',
            'sort_order' => 32,
            'is_enabled' => 1,
            'description' => 'Export CSV, Export Audit Logs, and Open Kiosk Deck buttons',
        ],
        [
            'parent_key' => 'overview_crew_roster',
            'widget_key' => 'overview_roster_tabs',
            'label' => 'Crew Roster · Status Filter Tabs',
            'selector' => '#screen-overview #overview-attendee-tabs',
            'dom_id' => 'overview-attendee-tabs',
            'node_id' => '2:3548',
            'category' => 'roster',
            'allowed_roles' => 'all',
            'sort_order' => 33,
            'is_enabled' => 1,
            'description' => 'All Crew / Checked In / Checked Out / L2-L4 / L1 tabs',
        ],
        [
            'parent_key' => 'overview_crew_roster',
            'widget_key' => 'overview_roster_tools',
            'label' => 'Crew Roster · Search & Clearance Filters',
            'selector' => '#screen-overview section.directory-card[data-node-id="2:3533"] .table-tools',
            'dom_id' => 'overview-attendee-search',
            'node_id' => '2:3564',
            'category' => 'roster',
            'allowed_roles' => 'all',
            'sort_order' => 34,
            'is_enabled' => 1,
            'description' => 'Search box, clearance tier pill filter, and gate state filter',
        ],
        [
            'parent_key' => 'overview_crew_roster',
            'widget_key' => 'overview_roster_footer',
            'label' => 'Crew Roster · Pagination & Footer Link',
            'selector' => '#screen-overview section.directory-card[data-node-id="2:3533"] .table-footer',
            'dom_id' => 'overview-page-controls',
            'node_id' => '2:3783',
            'category' => 'roster',
            'allowed_roles' => 'all',
            'sort_order' => 35,
            'is_enabled' => 1,
            'description' => 'Roster pagination controls and Full Gate Terminal shortcut',
        ],
    ];
}

function ensureOverviewWidgetsTables(PDO $pdo, bool $forceReset = false): void
{
    static $owVerifiedDbs = [];
    try {
        $currentDb = (string) ($pdo->query("SELECT DATABASE()")->fetchColumn() ?: 'default');
        if (!$forceReset && !empty($owVerifiedDbs[$currentDb])) {
            return;
        }
        if (!$forceReset) {
            try {
                $vSt = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_schema_ver' LIMIT 1");
                $vSt->execute();
                if ((string) ($vSt->fetchColumn() ?: '') === '20261221_v34') {
                    $owVerifiedDbs[$currentDb] = true;
                    return;
                }
            } catch (Throwable $e) {}
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `overview_widget_controls` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `parent_key` VARCHAR(64) NOT NULL DEFAULT '',
                `widget_key` VARCHAR(64) NOT NULL UNIQUE,
                `label` VARCHAR(120) NOT NULL,
                `selector` VARCHAR(190) NOT NULL,
                `dom_id` VARCHAR(100) NOT NULL DEFAULT '',
                `node_id` VARCHAR(32) NOT NULL DEFAULT '',
                `category` VARCHAR(48) NOT NULL DEFAULT 'general',
                `allowed_roles` TEXT DEFAULT NULL,
                `sort_order` INT NOT NULL DEFAULT 10,
                `is_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `description` VARCHAR(255) NOT NULL DEFAULT '',
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        if ($forceReset) {
            $pdo->exec("DELETE FROM `overview_widget_controls`");
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_enabled', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        } else {
            $pdo->exec("INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_enabled', '1')");
        }

        $mig = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_seeded_v1' LIMIT 1");
        $mig->execute();
        $seededFlag = (string) ($mig->fetchColumn() ?: '');
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM `overview_widget_controls`")->fetchColumn();

        if ($forceReset || $cnt === 0 || $seededFlag !== '1') {
            $ins = $pdo->prepare("
                INSERT IGNORE INTO `overview_widget_controls`
                (`parent_key`, `widget_key`, `label`, `selector`, `dom_id`, `node_id`, `category`, `allowed_roles`, `sort_order`, `is_enabled`, `description`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach (getDefaultOverviewWidgetItems() as $it) {
                $ins->execute([
                    $it['parent_key'],
                    $it['widget_key'],
                    $it['label'],
                    $it['selector'],
                    $it['dom_id'],
                    $it['node_id'],
                    $it['category'],
                    $it['allowed_roles'],
                    (int) $it['sort_order'],
                    (int) $it['is_enabled'],
                    $it['description'],
                ]);
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }
        // One-time migration: register Dispatch Requests dashboard card for existing databases
        $migOwDispatch = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_migrated_dispatch_v1' LIMIT 1");
        $migOwDispatch->execute();
        if ($forceReset || !$migOwDispatch->fetchColumn()) {
            $insOwDispatch = $pdo->prepare("
                INSERT IGNORE INTO `overview_widget_controls`
                (`parent_key`, `widget_key`, `label`, `selector`, `dom_id`, `node_id`, `category`, `allowed_roles`, `sort_order`, `is_enabled`, `description`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach (getDefaultOverviewWidgetItems() as $it) {
                if ((string) ($it['widget_key'] ?? '') === 'overview_dispatch_requests') {
                    $insOwDispatch->execute([
                        $it['parent_key'],
                        $it['widget_key'],
                        $it['label'],
                        $it['selector'],
                        $it['dom_id'],
                        $it['node_id'],
                        $it['category'],
                        $it['allowed_roles'],
                        (int) $it['sort_order'],
                        (int) $it['is_enabled'],
                        $it['description'],
                    ]);
                    break;
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_migrated_dispatch_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: enable Completed/Pending Dispatch Board for Project Manager, Tech Lead & Security Manager
        $migOwDispatchV2 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_migrated_dispatch_board_v2' LIMIT 1");
        $migOwDispatchV2->execute();
        if ($forceReset || !$migOwDispatchV2->fetchColumn()) {
            $curRowSt = $pdo->prepare("SELECT `allowed_roles` FROM `overview_widget_controls` WHERE `widget_key` = 'overview_dispatch_requests' LIMIT 1");
            $curRowSt->execute();
            $curRolesStr = trim((string) ($curRowSt->fetchColumn() ?: ''));
            if (strtolower($curRolesStr) !== 'all') {
                $existingRoles = array_values(array_filter(array_map('trim', explode(',', $curRolesStr))));
                $mergedRoles = array_values(array_unique(array_merge(
                    $existingRoles,
                    ['project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager']
                )));
                $pdo->prepare("
                    UPDATE `overview_widget_controls`
                    SET `allowed_roles` = ?,
                        `label` = 'Dispatch Board — Completed & Pending (Master)',
                        `description` = 'Two-column Completed vs Pending dispatch board for Project Managers, Tech Leads, and Security Managers'
                    WHERE `widget_key` = 'overview_dispatch_requests'
                ")->execute([implode(',', $mergedRoles)]);
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_migrated_dispatch_board_v2', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: include admin/administrator on Event Dispatch Board so Admins can manage live event timers on Gate Dashboard
        $migOwDispatchV3 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_migrated_dispatch_board_admin_v3' LIMIT 1");
        $migOwDispatchV3->execute();
        if ($forceReset || !$migOwDispatchV3->fetchColumn()) {
            $curRowSt = $pdo->prepare("SELECT `allowed_roles` FROM `overview_widget_controls` WHERE `widget_key` = 'overview_dispatch_requests' LIMIT 1");
            $curRowSt->execute();
            $curRolesStr = trim((string) ($curRowSt->fetchColumn() ?: ''));
            if (strtolower($curRolesStr) !== 'all') {
                $existingRoles = array_values(array_filter(array_map('trim', explode(',', $curRolesStr))));
                $mergedRoles = array_values(array_unique(array_merge(
                    $existingRoles,
                    ['admin', 'administrator', 'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager']
                )));
                $pdo->prepare("
                    UPDATE `overview_widget_controls`
                    SET `allowed_roles` = ?,
                        `label` = 'Dispatch Board — Ongoing, Confirmed, Pending & Ended (Master)',
                        `description` = 'Four-stage Event Dispatch Board with Admin live timer controls and role-scoped visibility'
                    WHERE `widget_key` = 'overview_dispatch_requests'
                ")->execute([implode(',', $mergedRoles)]);
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_migrated_dispatch_board_admin_v3', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: grant CTO (Executive View) read-only access to live Overview KPIs, Dispatch Board, Activity Timeline & Traffic Charts
        $migOwCtoV1 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_migrated_cto_executive_v1' LIMIT 1");
        $migOwCtoV1->execute();
        if ($forceReset || !$migOwCtoV1->fetchColumn()) {
            $ctoWidgetKeys = [
                'overview_page_intro',
                'overview_checkpoint_bar',
                'overview_cp_type_toggle',
                'overview_cp_select',
                'overview_cp_meta',
                'overview_metrics_grid',
                'overview_kpi_badges',
                'overview_kpi_onsite',
                'overview_kpi_checkins',
                'overview_kpi_exceptions',
                'overview_dispatch_requests',
                'overview_timeline_card',
                'overview_timeline_filters',
                'overview_shift_report_toolbar',
                'overview_timeline_export_csv',
                'overview_timeline_print_pdf',
                'overview_timeline_pagination',
                'overview_allocation_card',
                'overview_allocation_switcher',
                'overview_traffic_chart_view',
                'overview_cos_view',
            ];
            $selOwRoles = $pdo->prepare("SELECT `allowed_roles` FROM `overview_widget_controls` WHERE `widget_key` = ? LIMIT 1");
            $updOwRoles = $pdo->prepare("UPDATE `overview_widget_controls` SET `allowed_roles` = ? WHERE `widget_key` = ?");
            foreach ($ctoWidgetKeys as $wk) {
                $selOwRoles->execute([$wk]);
                $curRolesStr = trim((string) ($selOwRoles->fetchColumn() ?: ''));
                if ($curRolesStr !== '' && strtolower($curRolesStr) !== 'all') {
                    $toks = array_values(array_filter(array_map('trim', explode(',', $curRolesStr))));
                    if (!in_array('cto', array_map('strtolower', $toks), true)) {
                        $toks[] = 'cto';
                        $updOwRoles->execute([implode(',', $toks), $wk]);
                    }
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_migrated_cto_executive_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: allow Gate Controller (stock_controller) to view User Activity Timeline and Hourly Traffic & Currently On-Site Crew
        $migOwCtrlV1 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_migrated_stock_ctrl_v1' LIMIT 1");
        $migOwCtrlV1->execute();
        if ($forceReset || !$migOwCtrlV1->fetchColumn()) {
            $ctrlWidgetKeys = [
                'overview_timeline_card',
                'overview_timeline_filters',
                'overview_shift_report_toolbar',
                'overview_timeline_export_csv',
                'overview_timeline_print_pdf',
                'overview_timeline_pagination',
                'overview_allocation_card',
                'overview_allocation_switcher',
                'overview_traffic_chart_view',
                'overview_cos_view',
            ];
            $selOwCtrl = $pdo->prepare("SELECT `allowed_roles` FROM `overview_widget_controls` WHERE `widget_key` = ? LIMIT 1");
            $updOwCtrl = $pdo->prepare("UPDATE `overview_widget_controls` SET `allowed_roles` = ? WHERE `widget_key` = ?");
            foreach ($ctrlWidgetKeys as $wk) {
                $selOwCtrl->execute([$wk]);
                $curRolesStr = trim((string) ($selOwCtrl->fetchColumn() ?: ''));
                if ($curRolesStr !== '' && strtolower($curRolesStr) !== 'all') {
                    $toks = array_values(array_filter(array_map('trim', explode(',', $curRolesStr))));
                    if (!in_array('stock_controller', array_map('strtolower', $toks), true)) {
                        $toks[] = 'stock_controller';
                        $updOwCtrl->execute([implode(',', $toks), $wk]);
                    }
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_migrated_stock_ctrl_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        // One-time migration: grant HR (hr) CTO-equivalent company-wide Dashboard monitoring widgets
        $migOwHrV1 = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_migrated_hr_monitor_v1' LIMIT 1");
        $migOwHrV1->execute();
        if ($forceReset || !$migOwHrV1->fetchColumn()) {
            $hrWidgetKeys = [
                'overview_page_intro',
                'overview_checkpoint_bar',
                'overview_cp_type_toggle',
                'overview_cp_select',
                'overview_cp_meta',
                'overview_metrics_grid',
                'overview_kpi_badges',
                'overview_kpi_onsite',
                'overview_kpi_checkins',
                'overview_kpi_exceptions',
                'overview_dispatch_requests',
                'overview_timeline_card',
                'overview_timeline_filters',
                'overview_shift_report_toolbar',
                'overview_timeline_export_csv',
                'overview_timeline_print_pdf',
                'overview_timeline_pagination',
                'overview_allocation_card',
                'overview_allocation_switcher',
                'overview_traffic_chart_view',
                'overview_cos_view',
            ];
            $selOwHr = $pdo->prepare("SELECT `allowed_roles` FROM `overview_widget_controls` WHERE `widget_key` = ? LIMIT 1");
            $updOwHr = $pdo->prepare("UPDATE `overview_widget_controls` SET `allowed_roles` = ? WHERE `widget_key` = ?");
            foreach ($hrWidgetKeys as $wk) {
                $selOwHr->execute([$wk]);
                $curRolesStr = trim((string) ($selOwHr->fetchColumn() ?: ''));
                if ($curRolesStr !== '' && strtolower($curRolesStr) !== 'all') {
                    $toks = array_values(array_filter(array_map('trim', explode(',', $curRolesStr))));
                    if (!in_array('hr', array_map('strtolower', $toks), true)) {
                        $toks[] = 'hr';
                        $updOwHr->execute([implode(',', $toks), $wk]);
                    }
                }
            }
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_migrated_hr_monitor_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        }

        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_schema_ver', '20261221_v34') ON DUPLICATE KEY UPDATE `setting_value` = '20261221_v34'")->execute();
        $owVerifiedDbs[$currentDb] = true;
    } catch (Throwable $e) {}
}

function getOverviewWidgetsConfig(PDO $pdo): array
{
    ensureOverviewWidgetsTables($pdo);
    $enabled = true;
    $items = [];
    try {
        $st = $pdo->prepare("SELECT `setting_value` FROM `app_settings` WHERE `setting_key` = 'overview_widgets_enabled' LIMIT 1");
        $st->execute();
        $val = $st->fetchColumn();
        if ($val !== false) {
            $enabled = ((string) $val !== '0');
        }

        $rows = $pdo->query("SELECT * FROM `overview_widget_controls` ORDER BY `sort_order` ASC, `id` ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $items[] = [
                'id' => (int) ($r['id'] ?? 0),
                'parent_key' => trim((string) ($r['parent_key'] ?? '')),
                'widget_key' => trim((string) ($r['widget_key'] ?? '')),
                'label' => trim((string) ($r['label'] ?? '')),
                'selector' => trim((string) ($r['selector'] ?? '')),
                'dom_id' => trim((string) ($r['dom_id'] ?? '')),
                'node_id' => trim((string) ($r['node_id'] ?? '')),
                'category' => trim((string) ($r['category'] ?? 'general')),
                'allowed_roles' => trim((string) ($r['allowed_roles'] ?? 'all')),
                'sort_order' => (int) ($r['sort_order'] ?? 10),
                'is_enabled' => (int) ($r['is_enabled'] ?? 1),
                'description' => trim((string) ($r['description'] ?? '')),
            ];
        }
    } catch (Throwable $e) {}

    if (empty($items)) {
        $defaults = getDefaultOverviewWidgetItems();
        foreach ($defaults as $idx => $d) {
            $d['id'] = $idx + 1;
            $items[] = $d;
        }
    }

    return [
        'enabled' => $enabled,
        'items' => $items,
    ];
}

function getCallerUser(PDO $pdo): ?array
{
    $authId = (int) ($_SESSION['auth_user_id'] ?? 0);
    if ($authId <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT u.*, b.clearance_level, b.badge_code FROM `users` u LEFT JOIN `user_badges` b ON u.id = b.user_id WHERE u.id = ?");
        $stmt->execute([$authId]);
        $u = $stmt->fetch(PDO::FETCH_ASSOC);
        return $u ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Verifies a plaintext password against either `password_hash` or legacy `password` column on `users`.
 */
function verifyUserPasswordRow(array $userRow, string $plain): bool
{
    if ($plain === '') {
        return false;
    }
    foreach (['password_hash', 'password'] as $col) {
        $hash = trim((string) ($userRow[$col] ?? ''));
        if ($hash !== '' && password_verify($plain, $hash)) {
            return true;
        }
    }
    return false;
}

/**
 * Checks whether the `users` table defines the legacy NOT NULL `password` column.
 */
function usersTableHasPasswordCol(PDO $pdo): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $st = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'password'");
        $cached = (bool) ($st && $st->fetch());
    } catch (Throwable $e) {
        $cached = false;
    }
    return $cached;
}

function formatRoleDisplay(string $role): string
{
    $r = strtolower(trim($role));
    $map = [
        'admin' => 'Administrator',
        'administrator' => 'Administrator',
        'cto' => 'CTO (Executive View)',
        'executive' => 'Executive View',
        'director' => 'Director (Executive View)',
        'manager' => 'Operations Manager',
        'stock_controller' => 'Gate Controller',
        'stock_manager' => 'Site Manager',
        'tech_lead' => 'Technical Lead',
        'security_manager' => 'Security Manager',
        'project_manager' => 'Project Manager',
        'event_coordinator' => 'Event Coordinator',
        'electrical_tech' => 'Electrical Technician',
        'interpretation_tech' => 'Interpretation Technician',
        'support_staff' => 'Support Staff',
    ];
    if (isset($map[$r])) {
        return $map[$r];
    }
    return ucwords(str_replace('_', ' ', $r));
}

function findCheckpointRecord(array $stockWarehouses, array $eventVenues, string $cpType, string $cpId): ?array
{
    $cpType = trim($cpType);
    $cpId = trim($cpId);
    if ($cpType === '' || $cpId === '') {
        return null;
    }
    $list = ($cpType === 'event_venue') ? $eventVenues : $stockWarehouses;
    foreach ($list as $cp) {
        $idMatch = ((string) ($cp['id'] ?? '') === $cpId);
        $rawMatch = isset($cp['raw_id']) && ((string) $cp['raw_id'] === $cpId);
        if ($idMatch || $rawMatch) {
            return $cp;
        }
    }
    return null;
}

function loadCheckpointsLookup(PDO $pdo): array
{
    $warehouses = [];
    try {
        foreach ($pdo->query("SELECT `id`, `name`, `code`, `location_code` FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC")->fetchAll() as $sr) {
            $warehouses[] = [
                'id' => (int) $sr['id'],
                'raw_id' => (string) $sr['id'],
                'type' => 'stock_warehouse',
                'name' => (string) ($sr['name'] ?? 'Facility Gate'),
            ];
        }
    } catch (Throwable $e) {}

    $venues = [];
    try {
        foreach ($pdo->query("SELECT `id`, `title`, `location` FROM `events` ORDER BY `date` DESC, `id` DESC LIMIT 20")->fetchAll() as $er) {
            $rawId = (string) ($er['id'] ?? '');
            $numId = is_numeric($rawId) ? (int) $rawId : crc32($rawId);
            $title = (string) ($er['title'] ?? 'Event Venue');
            $loc = (string) ($er['location'] ?? '');
            $venues[] = [
                'id' => $numId,
                'raw_id' => $rawId,
                'type' => 'event_venue',
                'name' => $title . ($loc && stripos($title, $loc) === false ? ' — ' . $loc : ''),
            ];
        }
    } catch (Throwable $e) {}

    return ['stock_warehouses' => $warehouses, 'event_venues' => $venues];
}

function assertControllerCheckpointLock(PDO $pdo, string $targetType, string $targetId): array
{
    expireStaleShiftAssignments($pdo);
    $caller = getCallerUser($pdo);
    if (!$caller) {
        return ['ok' => false, 'error' => 'Authentication required.'];
    }
    $role = strtolower(trim((string) ($caller['role'] ?? '')));
    if ($role !== 'stock_controller') {
        return ['ok' => true, 'caller' => $caller];
    }

    $assignedType = trim((string) ($caller['assigned_checkpoint_type'] ?? ''));
    $assignedId = trim((string) ($caller['assigned_checkpoint_id'] ?? ''));
    if ($assignedType === '' || $assignedId === '') {
        return [
            'ok' => false,
            'error' => 'Terminal unassigned: Your Gate Controller account has no assigned checkpoint yet. Submit a Shift / Terminal Assignment request for Administrator or Site Manager approval.',
        ];
    }

    $lookup = loadCheckpointsLookup($pdo);
    $assignedCp = findCheckpointRecord($lookup['stock_warehouses'], $lookup['event_venues'], $assignedType, $assignedId);
    $targetCp = findCheckpointRecord($lookup['stock_warehouses'], $lookup['event_venues'], $targetType, $targetId);

    $sameType = ($assignedType === $targetType);
    $sameDirect = ($assignedId === trim($targetId));
    $sameResolved = ($assignedCp && $targetCp && $assignedCp['type'] === $targetCp['type'] && (string) $assignedCp['id'] === (string) $targetCp['id']);

    if (!($sameType && ($sameDirect || $sameResolved))) {
        $assignedName = $assignedCp ? $assignedCp['name'] : ($assignedType . ' #' . $assignedId);
        return [
            'ok' => false,
            'error' => "Checkpoint locked: Your Gate Controller account is strictly assigned to {$assignedName}. Request an approved Shift Relief or Terminal Assignment from an Administrator or Site Manager to operate another gate.",
        ];
    }

    return ['ok' => true, 'caller' => $caller, 'assigned' => $assignedCp];
}

/**
 * Returns true if the caller belongs to an event leadership role whose visibility
 * is scoped strictly to events assigned to (or created by) that user.
 */
function isCallerSuperAdmin(?array $caller): bool
{
    if (!$caller) {
        return false;
    }
    $role = strtolower(trim((string) ($caller['role'] ?? '')));
    return in_array($role, ['admin', 'administrator'], true);
}

function isCallerExecutiveViewer(?array $caller): bool
{
    if (!$caller) {
        return false;
    }
    $role = strtolower(trim((string) ($caller['role'] ?? '')));
    return in_array($role, ['cto', 'executive', 'director'], true);
}

function isCallerEventScopedRole(?array $caller): bool
{
    if (!$caller || isCallerSuperAdmin($caller)) {
        return false;
    }
    $role = strtolower(trim((string) ($caller['role'] ?? '')));
    return in_array($role, [
        'tech_lead',
        'technical_lead',
        'security_manager',
        'project_manager',
        'event_coordinator',
        'technician',
        'user',
        'sound_engineer',
        'lighting_tech',
        'video_director',
        'electrical_tech',
        'interpretation_tech',
        'rigging_lead',
        'support_staff',
        'driver',
        'security',
    ], true);
}

function isPlaceholderLeadershipValue(?string $rawVal): bool
{
    $v = strtolower(trim((string) $rawVal));
    return $v === '' || in_array($v, ['tech lead', 'technical lead', 'security manager', 'operations pm', 'project manager', 'event coordinator', 'unassigned'], true);
}

/**
 * Checks whether an event row/payload is accessible to the given caller.
 * Administrators ALWAYS have unrestricted full access.
 * Tech Leads, Project Managers, Event Coordinators, Security Managers, and Technicians
 * can ONLY view/manage events they either CREATED or were ASSIGNED to.
 */
function canCallerAccessEventRecord(array $ev, ?array $caller, array $resolvedAssignedIds = []): bool
{
    if (!$caller || isCallerSuperAdmin($caller) || !isCallerEventScopedRole($caller)) {
        return true;
    }
    $callerId = (int) ($caller['id'] ?? 0);
    $callerFull = strtolower(trim((string) ($caller['full_name'] ?? '')));
    $callerUser = strtolower(trim((string) ($caller['username'] ?? '')));

    // 1. Creator ALWAYS has access to events they created (regardless of assigned leadership)
    if ($callerId > 0) {
        if ((int) ($ev['created_by_id'] ?? 0) === $callerId) {
            return true;
        }
        if ((int) ($ev['tech_lead_approved_by'] ?? 0) === $callerId
            || (int) ($ev['security_manager_approved_by'] ?? 0) === $callerId
            || (int) ($ev['requirements_sent_by'] ?? 0) === $callerId
        ) {
            return true;
        }
    }

    // 2. Assigned via crew/technician/roster arrays
    if ($callerId > 0) {
        $assignedIds = !empty($resolvedAssignedIds)
            ? array_map('intval', $resolvedAssignedIds)
            : array_map('intval', (array) ($ev['assigned_technicians'] ?? []));
        if (isset($ev['assigned_technician']) && is_string($ev['assigned_technician']) && trim($ev['assigned_technician']) !== '') {
            $dec = json_decode($ev['assigned_technician'], true);
            if (is_array($dec)) {
                $assignedIds = array_merge($assignedIds, array_map('intval', $dec));
            }
        }
        if (isset($ev['assigned_roster_json']) && is_string($ev['assigned_roster_json']) && trim($ev['assigned_roster_json']) !== '') {
            $rDec = json_decode($ev['assigned_roster_json'], true);
            if (is_array($rDec)) {
                foreach ($rDec as $branchVal) {
                    if (is_array($branchVal)) {
                        foreach ($branchVal as $entry) {
                            if (is_numeric($entry)) {
                                $assignedIds[] = (int) $entry;
                            } elseif (is_array($entry) && !empty($entry['id'])) {
                                $assignedIds[] = (int) $entry['id'];
                            }
                        }
                    }
                }
            }
        }
        if (in_array($callerId, $assignedIds, true)) {
            return true;
        }
    }

    // 3. Assigned via any leadership role slot (Tech Lead, Security Manager, PM, Event Coordinator)
    $matchesCallerIdentity = static function (?string $rawVal) use ($callerFull, $callerUser): bool {
        if (isPlaceholderLeadershipValue($rawVal)) {
            return false;
        }
        $v = strtolower(trim((string) $rawVal));
        return ($callerFull !== '' && $v === $callerFull) || ($callerUser !== '' && $v === $callerUser);
    };

    if (
        $matchesCallerIdentity((string) ($ev['tech_lead'] ?? ''))
        || $matchesCallerIdentity((string) ($ev['security_manager'] ?? ''))
        || $matchesCallerIdentity((string) ($ev['project_manager'] ?? ''))
        || $matchesCallerIdentity((string) ($ev['event_coordinator'] ?? ''))
    ) {
        return true;
    }

    return false;
}

/**
 * Loads an event row by ID or CRC32 and enforces event-level access for scoped roles.
 */
function fetchAuthorizedEventOrFail(
    PDO $pdo,
    string $eventIdOrCrc,
    ?array $caller,
    string $notFoundMsg = 'Event Venue not found.',
    string $deniedMsg = 'Permission denied: You can only view or manage events assigned to you.',
    bool $allowDisabled = false
): array {
    $chk = $pdo->prepare("SELECT * FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
    $chk->execute([$eventIdOrCrc, $eventIdOrCrc]);
    $evRow = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$evRow) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => $notFoundMsg]);
        exit;
    }
    if (!canCallerAccessEventRecord($evRow, $caller)) {
        // Also check event_crew_assignments table in case caller was assigned directly there
        $callerIdCheck = (int) ($caller['id'] ?? 0);
        $assignedInTable = false;
        if ($callerIdCheck > 0) {
            try {
                $asgChk = $pdo->prepare("SELECT 1 FROM `event_crew_assignments` WHERE `event_id` = ? AND `user_id` = ? LIMIT 1");
                $asgChk->execute([(string) $evRow['id'], $callerIdCheck]);
                $assignedInTable = (bool) $asgChk->fetchColumn();
            } catch (Throwable $e) {}
        }
        if (!$assignedInTable) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $deniedMsg]);
            exit;
        }
    }
    $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
    $isAdminCaller = in_array($callerRole, ['admin', 'manager', 'administrator'], true);
    if (!$allowDisabled && !$isAdminCaller && ((int) ($evRow['is_active'] ?? 1) === 0)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'This event is currently disabled. Only an Administrator can re-enable or delete it.']);
        exit;
    }
    return $evRow;
}

function canCallerPerformAction(string $action, ?array $caller, array $context = []): array
{
    if ($caller === null) {
        return ['ok' => false, 'error' => 'Authentication required. Please sign in to continue.'];
    }

    $role = strtolower(trim((string)($caller['role'] ?? 'user')));
    $clearance = strtoupper(trim((string)($caller['clearance_level'] ?? 'L1_VENUE_BASIC')));
    // Administrator has unrestricted full access to every action without rule blocks
    if (in_array($role, ['admin', 'administrator'], true)) {
        return ['ok' => true];
    }
    // CTO / Executive View has strictly read-only company-wide oversight (plus Leave Requests Step 3 confirmation)
    if (isCallerExecutiveViewer($caller)) {
        if (in_array($action, ['dashboard_reports', 'workforce_analytics_summary', 'event_wrapup_report', 'all_events_wrapup_report', 'list_leave_requests', 'save_leave_request', 'update_leave_request_status'], true)) {
            return ['ok' => true];
        }
        return ['ok' => false, 'error' => 'Permission denied: CTO / Executive View accounts have strictly read-only oversight access.'];
    }
    $isAdmin = in_array($role, ['admin', 'manager', 'administrator'], true);

    switch ($action) {
        case 'switch_user':
        case 'reset_logs':
        case 'reset_attendance_all_roles':
        case 'reset_events':
        case 'save_clearance_tier':
        case 'delete_clearance_tier':
        case 'save_role':
        case 'delete_role':
        case 'save_department':
        case 'delete_department':
        case 'manage_navigation':
        case 'save_branding_config':
        case 'save_hero_banner_config':
        case 'save_branding_font':
        case 'delete_branding_font':
        case 'upload_branding_logo':
        case 'reset_branding_logo':
        case 'save_login_theme':
        case 'activate_login_theme':
        case 'delete_login_theme':
        case 'reset_login_theme_defaults':
        case 'save_network_links_config':
            if (!$isAdmin) {
                return ['ok' => false, 'error' => 'Permission denied: This action requires Administrator privileges.'];
            }
            break;

        case 'save_user':
            // 1. Gate Controller cannot add/edit users
            if ($role === 'stock_controller') {
                return ['ok' => false, 'error' => 'Permission denied: Gate Controllers are assigned exclusively to gate terminal scanning and cannot create or modify personnel accounts.'];
            }
            // 2. Site Manager can onboard facility crew (L1/L2) and Gate Controllers (L3)
            if ($role === 'stock_manager') {
                $targetTier = strtoupper(trim((string)($context['clearance_level'] ?? 'L1')));
                $targetRole = strtolower(trim((string)($context['role'] ?? 'user')));
                $allowedTiers = ['L1_VENUE_BASIC', 'L2_TECH_STAGE', 'L1', 'L2'];
                if ($targetRole === 'stock_controller') {
                    $allowedTiers[] = 'L3_STOCK_WAREHOUSE';
                    $allowedTiers[] = 'L3_STOCK_CTRL';
                    $allowedTiers[] = 'L3';
                }
                $disallowedRoles = ['admin', 'administrator', 'manager', 'cto', 'executive', 'director', 'project_manager', 'event_coordinator', 'tech_lead', 'security_manager', 'stock_manager'];
                if (!in_array($targetTier, $allowedTiers, true) || in_array($targetRole, $disallowedRoles, true)) {
                    return ['ok' => false, 'error' => 'Permission denied: Site Managers can only manage facility crew (L1/L2) or Gate Controllers (L3).'];
                }
            }
            // 3. Technical Lead can onboard technical crew with L1/L2 clearance
            if ($role === 'tech_lead') {
                $targetTier = strtoupper(trim((string)($context['clearance_level'] ?? 'L2')));
                $targetRole = strtolower(trim((string)($context['role'] ?? 'technician')));
                $allowedTiers = ['L1_VENUE_BASIC', 'L2_TECH_STAGE', 'L1', 'L2'];
                $disallowedRoles = ['admin', 'administrator', 'manager', 'cto', 'executive', 'director', 'project_manager', 'event_coordinator', 'security_manager', 'stock_manager'];
                if (!in_array($targetTier, $allowedTiers, true) || in_array($targetRole, $disallowedRoles, true)) {
                    return ['ok' => false, 'error' => 'Permission denied: Technical Leads can only onboard technical crew with Level 1 or Level 2 clearance.'];
                }
            }
            // 3b. Security Manager can onboard Support & Security crew with L1/L2 clearance
            if ($role === 'security_manager') {
                $targetTier = strtoupper(trim((string)($context['clearance_level'] ?? 'L1')));
                $targetRole = strtolower(trim((string)($context['role'] ?? 'support_staff')));
                $allowedTiers = ['L1_VENUE_BASIC', 'L2_TECH_STAGE', 'L1', 'L2'];
                $disallowedRoles = ['admin', 'administrator', 'manager', 'cto', 'executive', 'director', 'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager', 'stock_manager', 'stock_controller'];
                if (!in_array($targetTier, $allowedTiers, true) || in_array($targetRole, $disallowedRoles, true)) {
                    return ['ok' => false, 'error' => 'Permission denied: Security Managers can only onboard Support & Security crew with Level 1 or Level 2 clearance.'];
                }
            }
            // 4. Standard crew cannot add users
            if (in_array($role, ['technician', 'sound_engineer', 'lighting_tech', 'video_director', 'electrical_tech', 'interpretation_tech', 'rigging_lead', 'support_staff', 'driver', 'security', 'user'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: User provisioning requires Supervisor, Tech Lead, or Administrator privileges.'];
            }
            break;

        case 'delete_user':
            if (!$isAdmin) {
                return ['ok' => false, 'error' => 'Permission denied: Deleting personnel accounts requires Administrator privileges.'];
            }
            break;

        case 'delete_event':
        case 'enable_event':
            if (!$isAdmin) {
                $msg = $action === 'delete_event'
                    ? 'Permission denied: Only Administrators can permanently delete events. Project Managers, Event Coordinators, and Technical Leads can disable an event with a reason instead.'
                    : 'Permission denied: Only Administrators can re-enable a disabled event.';
                return ['ok' => false, 'error' => $msg];
            }
            break;

        case 'disable_event':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'tech_lead', 'technical_lead', 'project_manager', 'event_coordinator'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Disabling events requires Tech Lead, Project Manager, Event Coordinator, or Administrator privileges.'];
            }
            break;

        case 'update_call_time':
        case 'save_event':
        case 'assign_event_crew':
            // Tech Lead, Project Manager, Event Coordinator, Admin, and Stock Manager (for warehouses)
            if (!in_array($role, ['admin', 'administrator', 'manager', 'tech_lead', 'technical_lead', 'project_manager', 'event_coordinator'], true)) {
                if ($role === 'stock_manager' && ($context['checkpoint_type'] ?? '') === 'stock_warehouse') {
                    break;
                }
                return ['ok' => false, 'error' => 'Permission denied: Setting Call Times and managing event venues requires Tech Lead, Project Manager, Event Coordinator, or Administrator privileges.'];
            }
            break;

        case 'send_event_requirements':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'project_manager', 'event_coordinator'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Sending Technical Requirements requires Project Manager, Event Coordinator, or Administrator privileges.'];
            }
            break;

        case 'save_event_dept_confirmation':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'tech_lead', 'technical_lead', 'security_manager'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Department confirmations require Technical Lead, Security Manager, or Administrator privileges.'];
            }
            break;

        case 'approve_event_tech_lead':
        case 'tech_lead_confirm_crew':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'tech_lead', 'technical_lead'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Technical Lead confirmation actions require Technical Lead or Administrator privileges.'];
            }
            break;

        case 'get_whatsapp_dispatch_links':
        case 'event_wrapup_report':
        case 'all_events_wrapup_report':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager', 'hr', 'hr_manager', 'human_resources'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: This event report or dispatch action requires Command, Technical Lead, Security Manager, HR, or Administrator privileges.'];
            }
            break;

        case 'dashboard_reports':
        case 'workforce_analytics_summary':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager', 'stock_manager', 'stock_controller', 'hr', 'hr_manager', 'human_resources'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Viewing Event, Gate & Workforce Analytics Reports requires Command, Tech Lead, Security Manager, HR, Stock/Gate Supervisor, or Administrator privileges.'];
            }
            break;

        case 'save_event_timer':
            if (!$isAdmin) {
                return ['ok' => false, 'error' => 'Permission denied: Managing event timers currently requires Administrator privileges.'];
            }
            break;

        case 'approve_event_security_manager':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'security_manager'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Tier 4 Support request approval requires Security Manager or Administrator privileges.'];
            }
            break;

        case 'assign_event_support_staff':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'security_manager', 'project_manager', 'event_coordinator'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Confirming Support Staff deployments requires Security Manager, Project Manager, Event Coordinator, or Administrator privileges.'];
            }
            break;

        case 'request_support_staff':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Requesting Support Staff requires Project Manager, Event Coordinator, Technical Lead, or Administrator privileges.'];
            }
            break;

        case 'fulfill_support_request':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'security_manager', 'stock_manager', 'project_manager', 'event_coordinator'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Fulfilling Support Staff requests requires Security Manager, Site Manager, Project Manager, Event Coordinator, or Administrator privileges.'];
            }
            break;

        case 'start_random_roll_call':
        case 'resolve_roll_call_entry':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'stock_manager', 'tech_lead', 'technical_lead', 'security_manager', 'project_manager', 'event_coordinator', 'stock_controller'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Managing Random Roll-Call checks requires Supervisor, Tech Lead, Security Manager, Gate Controller, or Administrator privileges.'];
            }
            break;

        case 'reset_user_trusted_device':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'stock_manager'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Resetting bound user devices requires Site Manager or Administrator privileges.'];
            }
            break;

        case 'save_attendance_log':
        case 'delete_attendance_log':
            if (!in_array($role, ['admin', 'administrator', 'manager', 'stock_manager'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Activity Timeline CRUD requires Site Manager or Administrator privileges.'];
            }
            break;

        case 'save_warehouse':
        case 'save_warehouse_pin':
        case 'delete_warehouse':
        case 'save_standalone_portal':
        case 'delete_standalone_portal':
        case 'reset_portal_background':
            if (!in_array($role, ['admin', 'manager', 'administrator', 'stock_manager'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Facility checkpoint and gate portal management requires Site Manager or Administrator privileges.'];
            }
            break;

        case 'review_controller_shift':
        case 'generate_relief_qr':
            if (!in_array($role, ['admin', 'manager', 'administrator', 'stock_manager', 'project_manager', 'event_coordinator'], true)) {
                return ['ok' => false, 'error' => 'Permission denied: Only Administrators, Site Managers, or Event Leads can authorize Shift Relief assignments and Geo-Fenced Relief QRs.'];
            }
            break;

        case 'update_clearance':
            if (!$isAdmin) {
                return ['ok' => false, 'error' => 'Permission denied: Modifying badge clearance levels requires Administrator privileges.'];
            }
            break;
    }

    return ['ok' => true];
}

/**
 * Canonical role permission & flow metadata displayed in Settings -> Dispatch Flow & Roles Explorer.
 */
function getRoleCapabilitiesSpec(): array
{
    return [
        'executive_oversight' => [
            'tier_key' => 'executive_oversight',
            'tier_title' => 'Executive Oversight · Read-Only',
            'roles' => ['cto', 'executive', 'director'],
            'role_titles' => 'CTO (Executive View)',
            'clearance' => 'L4 · All-Access (Read-Only)',
            'allowed_actions' => [
                'Monitor live Dashboard KPIs, On-Site Roll-Call & Hourly Traffic across all venues and stock gates',
                'View & export Event Attendance and Stock Gate Attendance reports (CSV & Client PDF)',
                'Inspect full 5-Tier Dispatch Flow across all company events (read-only)',
                'Review Event Wrap-Up & Crew Timesheet Packs',
            ],
            'restricted_actions' => [
                'Strictly read-only — cannot create/edit/reset events, approve dispatch tiers, modify attendance logs, or manage users/settings',
            ],
            'flow_steps' => [
                '1. Monitor live attendance & gate telemetry on Dashboard',
                '2. Filter, search & export attendance reports in Dashboard → Reports',
                '3. Inspect end-to-end 5-Tier Dispatch Flow progress across all company events',
                '4. Review finalized Wrap-Up & Timesheet Packs after each event',
            ],
        ],
        'tier1_command' => [
            'tier_key' => 'tier1_command',
            'tier_title' => 'Tier 1 · Command',
            'roles' => ['project_manager', 'event_coordinator'],
            'role_titles' => 'Project Manager / Event Coordinator',
            'clearance' => 'L4 · All-Access',
            'allowed_actions' => [
                'Create & edit event venues',
                'Send technical branch requirements to Tech Lead',
                'Request Tier 4 Support Staff',
                'Set shift call-times & venue PINs',
                'Approve controller shift relief & Geo-QR',
                'Trigger & review Random Roll-Call',
            ],
            'restricted_actions' => [
                'Cannot delete users or edit global L1–L4 matrix rules (Admin only)',
            ],
            'flow_steps' => [
                '1. Create Event Venue & leadership roster',
                '2. Send Technical Requirements (6 specialty counts + notes) to Tech Lead',
                '3. Submit Support Staff Request for runners / drivers / security',
                '4. Monitor confirmed readiness & oversee live gate roll-call',
            ],
        ],
        'tier2_tech_lead' => [
            'tier_key' => 'tier2_tech_lead',
            'tier_title' => 'Tier 2 · Technical Supervision',
            'roles' => ['tech_lead', 'technical_lead'],
            'role_titles' => 'Technical Lead',
            'clearance' => 'L4 · Technical Command',
            'allowed_actions' => [
                'Review event technical requirements from PM / Coordinator',
                'Assign Technicians across 6 specialty branches',
                'Adjust venue call-times & request Support Staff',
                'Onboard technical crew (L1 / L2 only)',
                'Operate gate terminals & run Random Roll-Call',
            ],
            'restricted_actions' => [
                'Cannot elevate staff to L3 / L4 or approve controller relief swaps',
            ],
            'flow_steps' => [
                '1. Receive event requirements brief from Tier 1 Command',
                '2. Assign technicians per branch (Video, Sound, Lighting, Electrical, Rigging, Interpretation)',
                '3. Track Technician confirmations & replace any declined slots',
                '4. Adjust call-times & verify crew on-site via Random Roll-Call',
            ],
        ],
        'tier3_technicians' => [
            'tier_key' => 'tier3_technicians',
            'tier_title' => 'Tier 3 · Technical Execution',
            'roles' => ['technician', 'sound_engineer', 'lighting_tech', 'video_director', 'electrical_tech', 'interpretation_tech', 'stage_manager', 'rigging_lead'],
            'role_titles' => 'Technicians (6 Specialty Branches)',
            'clearance' => 'L2 · Technical & Stage',
            'allowed_actions' => [
                'Confirm or decline assigned event deployments',
                'Present 30s rotating Pass QR or scan 20s Venue QR',
                'Respond to Random Roll-Call presence checks (GPS / QR)',
                'Enroll TOTP 2FA & view On-Site Roll-Call',
            ],
            'restricted_actions' => [
                'Cannot scan other staff at gates, edit rosters, or alter call-times',
            ],
            'flow_steps' => [
                '1. Receive assignment notification from Tech Lead',
                '2. Click Confirm Assignment (or Decline with reason)',
                '3. Check in at venue via Anti-Shadowing QR or Gate Terminal',
                '4. Answer Random Roll-Call check on premise & Check out at shift end',
            ],
        ],
        'tier4_support' => [
            'tier_key' => 'tier4_support',
            'tier_title' => 'Tier 4 · Security Manager & Support Staff',
            'roles' => ['security_manager', 'support_staff', 'driver', 'security', 'user'],
            'role_titles' => 'Security Manager (L4) → Support Staff (Security, Drivers, Runners, Venue Crew)',
            'clearance' => 'L4 Security Manager · L1 Support Staff',
            'allowed_actions' => [
                'Security Manager approves initial Tier 1 support request in parallel with Tech Lead',
                'Security Manager selects & directly confirms which Support Staff to deploy',
                'Support Staff receive confirmed shift + Pass QR immediately on their workspace',
                'Venue gate check-in / check-out & Random Roll-Call participation',
            ],
            'restricted_actions' => [
                'Security Manager manages Support Staff only (does not alter Tech Lead’s 6 technical branches)',
                'Support Staff (L1) are blocked from Stock Warehouses & admin endpoints',
            ],
            'flow_steps' => [
                '1. Tier 1 Command assigns Security Manager & optional Support Staff headcount on Create Event',
                '2. Security Manager approves the support request in parallel with Tech Lead (Tier 2)',
                '3. Security Manager selects & confirms Support Staff to deploy (auto-confirmed on roster)',
                '4. Deployed Support Staff check in at Event Venue gate & verify presence on Random Roll-Call',
            ],
        ],
        'site_ops' => [
            'tier_key' => 'site_ops',
            'tier_title' => 'Site Operations · Gate & Logistics Governance',
            'roles' => ['admin', 'administrator', 'manager', 'stock_manager', 'stock_controller'],
            'role_titles' => 'Admin, Site Manager & Gate Controller',
            'clearance' => 'L3–L4 · Gate & Facility Ops',
            'allowed_actions' => [
                'Fulfill Tier 4 Support Staff Requests (Admin / Site Manager)',
                'Operate #pane-kiosk & standalone gate.php (Visual Match + Name Checkin)',
                'Approve Shift Relief & Geo-Fenced Relief QR (Admin / Site Manager)',
                'Reset bound device tokens & close Random Roll-Call sessions',
            ],
            'restricted_actions' => [
                'Gate Controller (L3) is locked server-side to 1 assigned checkpoint',
            ],
            'flow_steps' => [
                '1. Unlock Gate Terminal via site PIN',
                '2. Scan 30s ABPASS1 QR (with Face-Match) or Name + Checkin',
                '3. Display 20s Rotating Venue QR for bound-phone self-check-in',
                '4. Reconcile Random Roll-Call & export attendance CSV',
            ],
        ],
    ];
}

/**
 * Ensures an authenticated session exists and optionally checks the caller's role.
 * Emits a 401 or 403 JSON response and exits immediately when unauthorized.
 */
function requireAuthorizedCaller(PDO $pdo, array $allowedRoles = [], string $deniedMessage = 'Permission denied for this operation.'): array
{
    $caller = getCallerUser($pdo);
    if ($caller === null) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Authentication required. Please sign in to continue.']);
        exit;
    }
    if (!empty($allowedRoles)) {
        if (isCallerSuperAdmin($caller)) {
            return $caller;
        }
        $callerRole = strtolower(trim((string) ($caller['role'] ?? 'user')));
        if (!in_array($callerRole, $allowedRoles, true)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $deniedMessage]);
            exit;
        }
    }
    return $caller;
}

/**
 * Verifies a submitted terminal PIN against either a password_hash() digest or a constant-time DB string.
 */
function verifyTerminalPinSecret(string $inputPin, string $storedSecret): bool
{
    $candidate = trim($inputPin);
    $expected = trim($storedSecret);
    if ($candidate === '' || $expected === '') {
        return false;
    }
    if (str_starts_with($expected, '$2y$') || str_starts_with($expected, '$2a$') || str_starts_with($expected, '$argon2')) {
        return password_verify($candidate, $expected);
    }
    return hash_equals($expected, $candidate);
}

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

function validateCsrfForAuthenticatedPost(array $jsonBody): bool
{
    $sessionToken = getSessionCsrfToken();
    if ($sessionToken === '') {
        return false;
    }
    $headerToken = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $bodyToken = trim((string) ($_POST['csrf_token'] ?? $jsonBody['csrf_token'] ?? ''));
    $candidate = $headerToken !== '' ? $headerToken : $bodyToken;
    return $candidate !== '' && hash_equals($sessionToken, $candidate);
}

function checkSecurityRateLimit(PDO $pdo, string $rateKey, int $maxAttempts = 5, int $windowSeconds = 600): array
{
    try {
        $stmt = $pdo->prepare("SELECT `attempts`, `first_attempt_at`, `blocked_until` FROM `security_rate_limits` WHERE `rate_key` = ? LIMIT 1");
        $stmt->execute([$rateKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['allowed' => true, 'retry_after' => 0];
        }
        $now = time();
        $blockedUntilTs = !empty($row['blocked_until']) ? strtotime((string) $row['blocked_until']) : false;
        if ($blockedUntilTs !== false && $blockedUntilTs > $now) {
            return ['allowed' => false, 'retry_after' => max(1, $blockedUntilTs - $now)];
        }
        $firstTs = strtotime((string) $row['first_attempt_at']) ?: $now;
        if (($now - $firstTs) > $windowSeconds) {
            $pdo->prepare("DELETE FROM `security_rate_limits` WHERE `rate_key` = ?")->execute([$rateKey]);
        }
    } catch (Throwable $e) {}
    return ['allowed' => true, 'retry_after' => 0];
}

function recordFailedRateLimit(PDO $pdo, string $rateKey, int $maxAttempts = 5, int $windowSeconds = 600, int $blockSeconds = 60): int
{
    try {
        $nowTs = time();
        $nowSql = date('Y-m-d H:i:s', $nowTs);
        $stmt = $pdo->prepare("SELECT `attempts`, `first_attempt_at` FROM `security_rate_limits` WHERE `rate_key` = ? LIMIT 1");
        $stmt->execute([$rateKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $pdo->prepare("INSERT INTO `security_rate_limits` (`rate_key`, `attempts`, `first_attempt_at`, `blocked_until`) VALUES (?, 1, ?, NULL)")
                ->execute([$rateKey, $nowSql]);
            return 1;
        }

        $firstTs = strtotime((string) $row['first_attempt_at']) ?: $nowTs;
        $attempts = (($nowTs - $firstTs) > $windowSeconds) ? 1 : ((int) $row['attempts'] + 1);
        $firstSql = ($attempts === 1) ? $nowSql : (string) $row['first_attempt_at'];
        $blockedUntilSql = ($attempts >= $maxAttempts) ? date('Y-m-d H:i:s', $nowTs + $blockSeconds) : null;

        $pdo->prepare("UPDATE `security_rate_limits` SET `attempts` = ?, `first_attempt_at` = ?, `blocked_until` = ? WHERE `rate_key` = ?")
            ->execute([$attempts, $firstSql, $blockedUntilSql, $rateKey]);
        return $attempts;
    } catch (Throwable $e) {}
    return 0;
}

function clearSecurityRateLimit(PDO $pdo, string $rateKey): void
{
    try {
        $pdo->prepare("DELETE FROM `security_rate_limits` WHERE `rate_key` = ?")->execute([$rateKey]);
    } catch (Throwable $e) {}
}

/**
 * Checks whether a user currently has an open check_in (today or within the 18h overnight shift lookback).
 */
function isUserCurrentlyCheckedInDb(PDO $pdo, int $userId): bool
{
    try {
        $cutoff = date('Y-m-d H:i:s', strtotime(date('Y-m-d') . ' 00:00:00') - 18 * 3600);
        $st = $pdo->prepare("
            SELECT `scan_action`
            FROM `attendance_logs`
            WHERE `user_id` = ? AND `scanned_at` >= ?
              AND `access_status` = 'granted'
              AND `scan_action` IN ('check_in', 'check_out')
            ORDER BY `scanned_at` DESC, `id` DESC
            LIMIT 1
        ");
        $st->execute([$userId, $cutoff]);
        $last = (string) ($st->fetchColumn() ?: '');
        return $last === 'check_in';
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Lazy deadline processor for active Random Roll-Call sessions:
 * closes expired sessions and optionally auto-checks out missing staff.
 */
function processExpiredRollCallSessions(PDO $pdo): void
{
    try {
        $expiredSt = $pdo->query("SELECT * FROM `roll_call_sessions` WHERE `status` = 'active' AND `deadline_at` < NOW()");
        $expiredSessions = $expiredSt ? $expiredSt->fetchAll(PDO::FETCH_ASSOC) : [];
        if (empty($expiredSessions)) {
            return;
        }
        foreach ($expiredSessions as $sess) {
            $sid = (int) $sess['id'];
            $autoOut = ((int) ($sess['auto_checkout_on_miss'] ?? 1) === 1);
            $deadlineSql = (string) ($sess['deadline_at'] ?: date('Y-m-d H:i:s'));

            $pendingSt = $pdo->prepare("SELECT * FROM `roll_call_entries` WHERE `session_id` = ? AND `status` = 'pending'");
            $pendingSt->execute([$sid]);
            $pendingRows = $pendingSt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($pendingRows as $ent) {
                $uid = (int) $ent['user_id'];
                $eid = (int) $ent['id'];
                if ($autoOut && isUserCurrentlyCheckedInDb($pdo, $uid)) {
                    $bSt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
                    $bSt->execute([$uid]);
                    $bCode = (string) ($bSt->fetchColumn() ?: formatRewBadgeCode($uid, null));

                    $cpType = in_array((string) $ent['checkpoint_type'], ['stock_warehouse', 'event_venue', 'main_office'], true)
                        ? (string) $ent['checkpoint_type']
                        : 'event_venue';
                    $cpId = is_numeric((string) $ent['checkpoint_id']) ? (int) $ent['checkpoint_id'] : 1;
                    $cpName = (string) ($ent['checkpoint_name'] ?: 'Site Checkpoint');
                    $outSql = $deadlineSql;
                    try {
                        $lastInSt = $pdo->prepare("SELECT MAX(`scanned_at`) FROM `attendance_logs` WHERE `user_id` = ? AND `scan_action` = 'check_in' AND `access_status` = 'granted'");
                        $lastInSt->execute([$uid]);
                        $lastInSql = (string) ($lastInSt->fetchColumn() ?: '');
                        if ($lastInSql !== '' && strtotime($deadlineSql) <= strtotime($lastInSql)) {
                            $outSql = date('Y-m-d H:i:s', max(time(), strtotime($lastInSql) + 1));
                        }
                    } catch (Throwable $e) {}

                    $insOut = $pdo->prepare("
                        INSERT INTO `attendance_logs`
                          (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                        VALUES (?, ?, ?, ?, ?, 'check_out', 'granted', NULL, 'rollcall_auto_out', ?, 'roll_call_auto_out', ?, ?)
                    ");
                    $insOut->execute([
                        $uid,
                        $bCode,
                        $cpType,
                        $cpId,
                        $cpName,
                        (int) ($sess['triggered_by_id'] ?: 1),
                        "Auto Check-Out: Missed Random Roll-Call #{$sid}",
                        $outSql,
                    ]);
                    $outLogId = (int) $pdo->lastInsertId();

                    $pdo->prepare("
                        UPDATE `roll_call_entries`
                        SET `status` = 'timed_out', `verification_method` = 'timeout_auto_out', `auto_checkout_log_id` = ?, `verified_at` = NOW(), `notes` = ?
                        WHERE `id` = ?
                    ")->execute([$outLogId, "No in-premise response before deadline ({$deadlineSql})", $eid]);
                } else {
                    $nextSt = $autoOut ? 'timed_out' : 'unaccounted';
                    $pdo->prepare("
                        UPDATE `roll_call_entries`
                        SET `status` = ?, `verification_method` = 'deadline_expired', `verified_at` = NOW(), `notes` = ?
                        WHERE `id` = ?
                    ")->execute([$nextSt, "Did not respond before {$deadlineSql}", $eid]);
                }
            }

            $nextSessStatus = $autoOut ? 'closed' : 'awaiting_review';
            $pdo->prepare("UPDATE `roll_call_sessions` SET `status` = ?, `closed_at` = CASE WHEN ? = 'closed' THEN NOW() ELSE NULL END WHERE `id` = ?")
                ->execute([$nextSessStatus, $nextSessStatus, $sid]);
        }
    } catch (Throwable $e) {}
}

function buildFullPayload(PDO $pdo, string $activeDb, string $reqCheckpointType = 'stock_warehouse', int $reqCheckpointId = 1): array
{
    expireStaleShiftAssignments($pdo);
    processExpiredRollCallSessions($pdo);
    $todayStr = date('Y-m-d');
    $sessionRole = strtolower(trim((string) ($_SESSION['auth_user_role'] ?? '')));
    if ($sessionRole === '' && !empty($_SESSION['auth_user_id'])) {
        try {
            $rSt = $pdo->prepare("SELECT `role` FROM `users` WHERE `id` = ? LIMIT 1");
            $rSt->execute([(int) $_SESSION['auth_user_id']]);
            $sessionRole = strtolower(trim((string) $rSt->fetchColumn()));
        } catch (Throwable $e) {}
    }
    $canSeeTerminalPins = in_array($sessionRole, ['admin', 'manager', 'administrator', 'stock_manager'], true);
    $canSeeEventVenuePins = $canSeeTerminalPins || in_array($sessionRole, ['tech_lead', 'technical_lead', 'project_manager', 'event_coordinator'], true);

    // 0. Preload Users Lookup for Name/ID resolution across warehouses and events
    $usersLookup = [];
    $userNameToId = [];
    $userIdToName = [];
    $userIdToRole = [];
    try {
        $uLkStmt = $pdo->query("SELECT `id`, `username`, `full_name`, `role`, `assigned_checkpoint_type`, `assigned_checkpoint_id` FROM `users`");
        while ($uLk = $uLkStmt->fetch(PDO::FETCH_ASSOC)) {
            $uIdLk = (int) $uLk['id'];
            $fnLk = strtolower(trim((string) ($uLk['full_name'] ?: $uLk['username'])));
            $unLk = strtolower(trim((string) $uLk['username']));
            if ($fnLk !== '') $userNameToId[$fnLk] = $uIdLk;
            if ($unLk !== '') $userNameToId[$unLk] = $uIdLk;
            $userIdToName[$uIdLk] = trim((string) ($uLk['full_name'] ?: $uLk['username'] ?: ''));
            $userIdToRole[$uIdLk] = strtolower(trim((string) ($uLk['role'] ?? '')));
            $usersLookup[] = $uLk;
        }
    } catch (Throwable $e) {}

    // 1. Load Stock Warehouses
    $stockRows = $pdo->query("SELECT * FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC")->fetchAll();
    $stockWarehouses = [];
    foreach ($stockRows as $sr) {
        $sid = (int) $sr['id'];
        $ctrl = trim((string)($sr['controller_name'] ?? ''));
        if ($ctrl === '') {
            $ctrl = ($sid === 1) ? 'Schadrack Niyikiza' : (($sid === 2) ? 'Niyonase Prince' : 'Irene Mudacumura');
        }

        $whAssignedIds = [];
        foreach ($usersLookup as $uLk) {
            if (($uLk['assigned_checkpoint_type'] ?? '') === 'stock_warehouse' && (int) ($uLk['assigned_checkpoint_id'] ?? 0) === $sid) {
                $whAssignedIds[] = (int) $uLk['id'];
            }
        }
        $whAssignedIds = array_values(array_unique($whAssignedIds));

        $whRow = [
            'id' => $sid,
            'raw_id' => (string) $sid,
            'type' => 'stock_warehouse',
            'name' => (string) ($sr['name'] ?? 'Stock Warehouse'),
            'code' => (string) ($sr['code'] ?? $sr['location_code'] ?? 'STK-0' . $sid),
            'location' => (string) ($sr['location'] ?? 'Kigali Logistics Hub'),
            'open_time' => substr((string) ($sr['open_time'] ?? '08:00:00'), 0, 5),
            'close_time' => substr((string) ($sr['close_time'] ?? '18:00:00'), 0, 5),
            'call_time' => substr((string) ($sr['open_time'] ?? '08:00:00'), 0, 5),
            'controller_name' => $ctrl,
            'lead_name' => $ctrl,
            'lead_label' => 'Gate Controller: ' . $ctrl,
            'min_clearance' => 'L2 / L3 / L4 Required (L1 Blocked)',
            'assigned_technicians' => $whAssignedIds,
            'assigned_count' => count($whAssignedIds),
            'geofence_radius_m' => (int) ($sr['geofence_radius_m'] ?? 200),
            'checkin_policy' => (string) ($sr['checkin_policy'] ?? 'hybrid'),
            'require_visual_match' => (int) ($sr['require_visual_match'] ?? 1),
            'lat' => isset($sr['lat']) && $sr['lat'] !== null ? (float) $sr['lat'] : null,
            'lng' => isset($sr['lng']) && $sr['lng'] !== null ? (float) $sr['lng'] : null,
            'map_x' => isset($sr['map_x']) && $sr['map_x'] !== null ? (float) $sr['map_x'] : null,
            'map_y' => isset($sr['map_y']) && $sr['map_y'] !== null ? (float) $sr['map_y'] : null,
        ];
        if ($canSeeTerminalPins) {
            $whRow['terminal_pin'] = resolveWarehouseTerminalPin($sr);
        }
        $stockWarehouses[] = $whRow;
    }

    // 2. Load Event Venues
    $eventRows = $pdo->query("SELECT * FROM `events` ORDER BY CASE WHEN `id` REGEXP '^[0-9]+$' THEN CAST(`id` AS UNSIGNED) ELSE 0 END DESC, COALESCE(`start_date`, `date`) DESC, `id` DESC LIMIT 50")->fetchAll();
    $eventVenues = [];
    $eventTerminalPinsByRawId = [];
    $fallbackIdx = 1001;
    foreach ($eventRows as $er) {
        $rawId = (string) ($er['id'] ?? $fallbackIdx);
        $numId = is_numeric($rawId) ? (int) $rawId : crc32($rawId);
        $title = (string) ($er['title'] ?? 'Production Event');
        $loc = (string) ($er['location'] ?? 'Kigali Convention Centre');
        $callTime = substr((string) ($er['call_time'] ?? '08:00'), 0, 5) ?: '08:00';
        $pm = trim((string) ($er['project_manager'] ?? ''));
        $ec = trim((string) ($er['event_coordinator'] ?? ''));
        $tl = trim((string) ($er['tech_lead'] ?? ''));
        $sm = trim((string) ($er['security_manager'] ?? ''));
        $leadName = $tl ?: ($pm ?: ($ec ?: 'Technical Lead'));
        $leadLabel = ($tl ? 'Tech Lead: ' . $tl : ($pm ? 'Project Manager: ' . $pm : ($ec ? 'Event Coordinator: ' . $ec : 'Tech Lead: ' . $leadName)));

        $assignedRaw = trim((string) ($er['assigned_technician'] ?? ''));
        $assignedIds = [];
        $assignedNames = [];
        $isExplicitJson = false;
        if (!empty($assignedRaw)) {
            $dec = json_decode($assignedRaw, true);
            if (is_array($dec)) {
                $assignedIds = array_values(array_unique(array_filter(array_map('intval', $dec))));
                $isExplicitJson = true;
            } else {
                $parts = explode(',', $assignedRaw);
                foreach ($parts as $p) {
                    $pTrim = trim($p);
                    if ($pTrim === '') continue;
                    $assignedNames[] = $pTrim;
                    $pLower = strtolower($pTrim);
                    if (isset($userNameToId[$pLower])) {
                        $assignedIds[] = $userNameToId[$pLower];
                    } else {
                        foreach ($userNameToId as $nameKey => $uidVal) {
                            if (stripos($nameKey, $pLower) !== false || stripos($pLower, $nameKey) !== false) {
                                $assignedIds[] = $uidVal;
                                break;
                            }
                        }
                    }
                }
            }
        }
        $assignedIds = array_values(array_unique($assignedIds));

        $rawStart = trim((string) ($er['start_date'] ?? ''));
        $rawDate = trim((string) ($er['date'] ?? $todayStr));
        $startDateVal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawStart) ? $rawStart : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : $todayStr);
        $rawEnd = trim((string) ($er['end_date'] ?? ''));
        $endDateVal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawEnd) ? $rawEnd : $startDateVal;
        if ($endDateVal < $startDateVal) {
            $endDateVal = $startDateVal;
        }
        $durDaysVal = (int) ($er['duration_days'] ?? 0);
        if ($durDaysVal < 1) {
            try {
                $d1 = new DateTimeImmutable($startDateVal);
                $d2 = new DateTimeImmutable($endDateVal);
                $durDaysVal = max(1, (int) $d1->diff($d2)->days + 1);
            } catch (Throwable $e) {
                $durDaysVal = 1;
            }
        }
        $durLabelVal = trim((string) ($er['duration_label'] ?? ''));
        if ($durLabelVal === '') {
            $durLabelVal = $durDaysVal === 1 ? '1 day' : ($durDaysVal . ' days');
        }

        $evItem = [
            'id' => $numId,
            'raw_id' => $rawId,
            'type' => 'event_venue',
            'name' => $title . ($loc && stripos($title, $loc) === false ? ' — ' . $loc : ''),
            'title' => $title,
            'location' => $loc,
            'date' => $startDateVal,
            'start_date' => $startDateVal,
            'end_date' => $endDateVal,
            'duration_days' => $durDaysVal,
            'duration_label' => $durLabelVal,
            'call_time' => $callTime,
            'project_manager' => $pm,
            'event_coordinator' => $ec,
            'tech_lead' => $tl,
            'security_manager' => $sm,
            'lead_name' => $leadName,
            'lead_label' => $leadLabel,
            'min_clearance' => 'L1 / L2 / L3 / L4 Authorized',
            'assigned_technicians' => $assignedIds,
            'assigned_technician_names' => $assignedNames,
            'assigned_roster' => json_decode((string) ($er['assigned_roster_json'] ?? ''), true) ?: null,
            'assigned_count' => count($assignedIds),
            'geofence_radius_m' => (int) ($er['geofence_radius_m'] ?? 200),
            'checkin_policy' => (string) ($er['checkin_policy'] ?? 'hybrid'),
            'require_visual_match' => (int) ($er['require_visual_match'] ?? 1),
            'requirements' => json_decode((string) ($er['requirements_json'] ?? ''), true) ?: null,
            'dispatch_status' => (string) ($er['dispatch_status'] ?? 'draft'),
            'created_at' => $er['created_at'] ?? ($er['requirements_sent_at'] ?? null),
            'requirements_sent_at' => $er['requirements_sent_at'] ?? null,
            'requirements_sent_by' => !empty($er['requirements_sent_by']) ? (int) $er['requirements_sent_by'] : null,
            'requirements_sent_by_name' => !empty($er['requirements_sent_by']) ? ($userIdToName[(int) $er['requirements_sent_by']] ?? '') : '',
            'created_by_id' => !empty($er['created_by_id']) ? (int) $er['created_by_id'] : null,
            'created_by_name' => !empty($er['created_by_id']) ? ($userIdToName[(int) $er['created_by_id']] ?? '') : '',
            'created_by_role' => !empty($er['created_by_id']) ? ($userIdToRole[(int) $er['created_by_id']] ?? '') : '',
            'tech_lead_approved' => ((int) ($er['tech_lead_approved'] ?? 0) === 1),
            'tech_lead_approved_by' => !empty($er['tech_lead_approved_by']) ? (int) $er['tech_lead_approved_by'] : null,
            'tech_lead_approved_by_name' => !empty($er['tech_lead_approved_by']) ? ($userIdToName[(int) $er['tech_lead_approved_by']] ?? '') : '',
            'tech_lead_approved_at' => $er['tech_lead_approved_at'] ?? null,
            'tech_lead_approval_note' => trim((string) ($er['tech_lead_approval_note'] ?? '')),
            'security_manager_approved' => ((int) ($er['security_manager_approved'] ?? 0) === 1),
            'security_manager_approved_by' => !empty($er['security_manager_approved_by']) ? (int) $er['security_manager_approved_by'] : null,
            'security_manager_approved_by_name' => !empty($er['security_manager_approved_by']) ? ($userIdToName[(int) $er['security_manager_approved_by']] ?? '') : '',
            'security_manager_approved_at' => $er['security_manager_approved_at'] ?? null,
            'security_manager_approval_note' => trim((string) ($er['security_manager_approval_note'] ?? '')),
            'is_active' => isset($er['is_active']) ? (int) $er['is_active'] : 1,
            'disabled_reason' => trim((string) ($er['disabled_reason'] ?? '')),
            'disabled_by_id' => !empty($er['disabled_by_id']) ? (int) $er['disabled_by_id'] : null,
            'disabled_by_name' => trim((string) ($er['disabled_by_name'] ?? '')) ?: (!empty($er['disabled_by_id']) ? ($userIdToName[(int) $er['disabled_by_id']] ?? '') : ''),
            'disabled_by_role' => trim((string) ($er['disabled_by_role'] ?? '')),
            'disabled_by_role_display' => !empty($er['disabled_by_role']) ? formatRoleDisplay((string) $er['disabled_by_role']) : '',
            'disabled_at' => $er['disabled_at'] ?? null,
            'image' => resolveProfileImageUrl(($er['image'] ?? '') !== '' ? $er['image'] : ($er['event_image'] ?? null)),
            'lat' => isset($er['lat']) && $er['lat'] !== null ? (float) $er['lat'] : null,
            'lng' => isset($er['lng']) && $er['lng'] !== null ? (float) $er['lng'] : null,
            'map_x' => isset($er['map_x']) && $er['map_x'] !== null ? (float) $er['map_x'] : null,
            'map_y' => isset($er['map_y']) && $er['map_y'] !== null ? (float) $er['map_y'] : null,
        ];
        if ($canSeeEventVenuePins) {
            $eventTerminalPinsByRawId[$rawId] = trim((string) ($er['terminal_pin'] ?? ''));
        }
        $eventVenues[] = $evItem;
        $fallbackIdx++;
    }

    // Resolve Active Checkpoint (enforcing strict single-checkpoint lock for Gate Controllers
    // and scoping visible event venues for Tech Leads, Project Managers, and Event Coordinators)
    $allEventVenues = $eventVenues;
    $callerLockRow = getCallerUser($pdo);
    $callerLockRole = strtolower(trim((string) ($callerLockRow['role'] ?? '')));
    $isScopedEventViewer = isCallerEventScopedRole($callerLockRow);
    $callerAssignedEventIdsMap = [];
    if ($isScopedEventViewer && !empty($callerLockRow['id'])) {
        try {
            $caSt = $pdo->prepare("SELECT DISTINCT `event_id` FROM `event_crew_assignments` WHERE `user_id` = ?");
            $caSt->execute([(int) $callerLockRow['id']]);
            foreach ($caSt->fetchAll(PDO::FETCH_COLUMN) as $caEid) {
                $callerAssignedEventIdsMap[(string) $caEid] = true;
            }
        } catch (Throwable $e) {}
    }
    $visibleEventVenues = $isScopedEventViewer
        ? array_values(array_filter(
            $allEventVenues,
            static function (array $ev) use ($callerLockRow, $callerAssignedEventIdsMap): bool {
                $rawKey = (string) ($ev['raw_id'] ?? $ev['id'] ?? '');
                if ($rawKey !== '' && isset($callerAssignedEventIdsMap[$rawKey])) {
                    return true;
                }
                return canCallerAccessEventRecord($ev, $callerLockRow, (array) ($ev['assigned_technicians'] ?? []));
            }
        ))
        : $allEventVenues;
    if ($canSeeEventVenuePins) {
        foreach ($visibleEventVenues as &$vevPin) {
            $vevRawId = (string) ($vevPin['raw_id'] ?? $vevPin['id'] ?? '');
            $vevPin['terminal_pin'] = $eventTerminalPinsByRawId[$vevRawId] ?? '';
        }
        unset($vevPin);
    }
    $visibleEventKeySet = [];
    foreach ($visibleEventVenues as $vev) {
        if (isset($vev['raw_id']) && (string) $vev['raw_id'] !== '') {
            $visibleEventKeySet[(string) $vev['raw_id']] = true;
        }
        if (isset($vev['id']) && (string) $vev['id'] !== '') {
            $visibleEventKeySet[(string) $vev['id']] = true;
        }
    }

    $lockedAssignedCp = null;
    if ($callerLockRole === 'stock_controller') {
        $lockedAssignedCp = findCheckpointRecord(
            $stockWarehouses,
            $allEventVenues,
            (string) ($callerLockRow['assigned_checkpoint_type'] ?? ''),
            (string) ($callerLockRow['assigned_checkpoint_id'] ?? '')
        );
    }

    $checkpointType = in_array($reqCheckpointType, ['stock_warehouse', 'event_venue'], true)
        ? $reqCheckpointType
        : 'stock_warehouse';

    $activeCheckpoint = null;
    if ($lockedAssignedCp) {
        $activeCheckpoint = $lockedAssignedCp;
    } elseif ($checkpointType === 'stock_warehouse') {
        foreach ($stockWarehouses as $sw) {
            if ($sw['id'] === $reqCheckpointId) {
                $activeCheckpoint = $sw;
                break;
            }
        }
        if (!$activeCheckpoint && !empty($stockWarehouses)) {
            $activeCheckpoint = $stockWarehouses[0];
        }
    } else {
        foreach ($visibleEventVenues as $ev) {
            if ($ev['id'] === $reqCheckpointId && (int) ($ev['is_active'] ?? 1) === 1) {
                $activeCheckpoint = $ev;
                break;
            }
        }
        if (!$activeCheckpoint) {
            foreach ($visibleEventVenues as $ev) {
                if ((int) ($ev['is_active'] ?? 1) === 1) {
                    $activeCheckpoint = $ev;
                    break;
                }
            }
        }
        if (!$activeCheckpoint && !empty($visibleEventVenues)) {
            $activeCheckpoint = $visibleEventVenues[0];
        } elseif (!$activeCheckpoint && !empty($stockWarehouses)) {
            $activeCheckpoint = $stockWarehouses[0];
        }
    }

    if (!$activeCheckpoint) {
        $activeCheckpoint = [
            'id' => 1,
            'type' => 'stock_warehouse',
            'name' => 'Ndera Warehouse',
            'location' => 'Ndera Central Logistics Hub',
            'call_time' => '08:00',
            'lead_name' => 'Schadrack Niyikiza',
            'lead_label' => 'Gate Controller: Schadrack Niyikiza',
            'min_clearance' => 'L2 / L3 / L4 Required',
        ];
    }

    $activeCpType = (string) $activeCheckpoint['type'];
    $activeCpId = (int) $activeCheckpoint['id'];
    $activeCpName = (string) $activeCheckpoint['name'];

    // Background housekeeping: prune expired (>48h) QR challenges/nonces at most once per hour
    try {
        pruneExpiredEphemeralTokens($pdo, false);
    } catch (Throwable $e) {}

    // 3. Load Today's Attendance Logs + Prior-Evening Overnight Open Check-Ins (Sargable Index Range)
    $todayMidnight = $todayStr . ' 00:00:00';
    $tomorrowMidnight = date('Y-m-d 00:00:00', strtotime($todayMidnight . ' +1 day'));
    $todayLogsStmt = $pdo->prepare("
        SELECT * FROM `attendance_logs`
        WHERE `scanned_at` >= ? AND `scanned_at` < ?
        ORDER BY `scanned_at` ASC, `id` ASC
    ");
    $todayLogsStmt->execute([$todayMidnight, $tomorrowMidnight]);
    $todayLogs = $todayLogsStmt->fetchAll();

    // Look back 18 hours before midnight so active night-shift check-ins stay checked_in past 00:00
    $overnightCutoff = date('Y-m-d H:i:s', strtotime($todayMidnight) - 18 * 3600);
    $overnightStmt = $pdo->prepare("
        SELECT * FROM `attendance_logs`
        WHERE `scanned_at` >= ? AND `scanned_at` < ?
          AND `access_status` = 'granted'
          AND `scan_action` IN ('check_in', 'check_out')
        ORDER BY `scanned_at` ASC, `id` ASC
    ");
    $overnightStmt->execute([$overnightCutoff, $todayMidnight]);
    $overnightLogs = $overnightStmt->fetchAll();

    // Compute per-user daily state and timestamps
    $userDailyMap = [];
    $checkpointStats = [];
    $hourlyBuckets = [
        '07:00' => ['hour' => '07:00', 'label' => '07:00 AM', 'venueCount' => 0, 'stockCount' => 0],
        '08:00' => ['hour' => '08:00', 'label' => '08:00 AM', 'venueCount' => 0, 'stockCount' => 0],
        '09:00' => ['hour' => '09:00', 'label' => '09:00 AM', 'venueCount' => 0, 'stockCount' => 0],
        '10:00' => ['hour' => '10:00', 'label' => '10:00 AM', 'venueCount' => 0, 'stockCount' => 0],
        '11:00' => ['hour' => '11:00', 'label' => '11:00 AM', 'venueCount' => 0, 'stockCount' => 0],
        '12:00' => ['hour' => '12:00', 'label' => '12:00 PM', 'venueCount' => 0, 'stockCount' => 0],
        '14:00' => ['hour' => '14:00', 'label' => '02:00 PM', 'venueCount' => 0, 'stockCount' => 0],
        '16:00' => ['hour' => '16:00', 'label' => '04:00 PM', 'venueCount' => 0, 'stockCount' => 0],
    ];

    $overnightOpenMap = [];
    foreach ($overnightLogs as $olog) {
        $ouid = (int) $olog['user_id'];
        $oAction = (string) ($olog['scan_action'] ?? '');
        if ($oAction === 'check_in') {
            $overnightOpenMap[$ouid] = $olog;
        } elseif ($oAction === 'check_out') {
            unset($overnightOpenMap[$ouid]);
        }
    }

    foreach ($overnightOpenMap as $ouid => $olog) {
        $oTs = strtotime((string) $olog['scanned_at']) ?: time();
        $oCpType = (string) ($olog['checkpoint_type'] ?? 'event_venue');
        $oCpId = (int) ($olog['checkpoint_id'] ?? 1);
        $oCpKey = $oCpType . ':' . $oCpId;
        $oPunct = strtolower((string) ($olog['punctuality_status'] ?? 'on_time'));

        if (!isset($checkpointStats[$oCpKey])) {
            $checkpointStats[$oCpKey] = [
                'checked_in_today' => 0,
                'checked_out_today' => 0,
                'denied_today' => 0,
                'active_users' => [],
            ];
        }
        $checkpointStats[$oCpKey]['active_users'][$ouid] = true;

        $userDailyMap[$ouid] = [
            'state' => 'checked_in',
            'overnight_shift' => true,
            'check_in_short' => 'Prev ' . date('h:i A', $oTs),
            'check_in_full' => date('M j, h:i:s A', $oTs),
            'check_out_short' => null,
            'check_out_full' => null,
            'punctuality_code' => $oPunct,
            'punctuality_label' => 'NIGHT SHIFT ACTIVE',
            'last_checkpoint_type' => $oCpType,
            'last_checkpoint_id' => $oCpId,
            'last_checkpoint_name' => (string) ($olog['checkpoint_name'] ?? ''),
            'last_scanned_at' => (string) ($olog['scanned_at'] ?? ''),
            'last_presence_verified_at' => (string) ($olog['scanned_at'] ?? ''),
            'denied_count' => 0,
            'last_denial_reason' => null,
        ];
    }

    $venueCheckinsToday = 0;
    $stockCheckinsToday = 0;
    $lateArrivalsToday = 0;
    $deniedScansToday = 0;

    foreach ($todayLogs as $log) {
        $uid = (int) $log['user_id'];
        $cpType = (string) ($log['checkpoint_type'] ?? 'event_venue');
        $cpId = (int) ($log['checkpoint_id'] ?? 1);
        $cpKey = $cpType . ':' . $cpId;
        $action = (string) ($log['scan_action'] ?? 'check_in');
        $status = (string) ($log['access_status'] ?? 'granted');
        $punct = strtolower((string) ($log['punctuality_status'] ?? 'on_time'));
        $ts = strtotime((string) $log['scanned_at']) ?: time();

        if (!isset($checkpointStats[$cpKey])) {
            $checkpointStats[$cpKey] = [
                'checked_in_today' => 0,
                'checked_out_today' => 0,
                'denied_today' => 0,
                'active_users' => [],
            ];
        }

        if ($status === 'denied') {
            $deniedScansToday++;
            $checkpointStats[$cpKey]['denied_today']++;
        } else {
            if ($action === 'check_in') {
                if ($cpType === 'stock_warehouse') {
                    $stockCheckinsToday++;
                } else {
                    $venueCheckinsToday++;
                }
                if ($punct === 'late') {
                    $lateArrivalsToday++;
                }
                $checkpointStats[$cpKey]['checked_in_today']++;
                $checkpointStats[$cpKey]['active_users'][$uid] = true;

                // Map to hourly bucket
                $h = (int) date('G', $ts);
                if ($h <= 7) {
                    $bKey = '07:00';
                } elseif ($h === 8) {
                    $bKey = '08:00';
                } elseif ($h === 9) {
                    $bKey = '09:00';
                } elseif ($h === 10) {
                    $bKey = '10:00';
                } elseif ($h === 11) {
                    $bKey = '11:00';
                } elseif ($h <= 13) {
                    $bKey = '12:00';
                } elseif ($h <= 15) {
                    $bKey = '14:00';
                } else {
                    $bKey = '16:00';
                }
                if ($cpType === 'stock_warehouse') {
                    $hourlyBuckets[$bKey]['stockCount']++;
                } else {
                    $hourlyBuckets[$bKey]['venueCount']++;
                }
            } elseif ($action === 'check_out') {
                $checkpointStats[$cpKey]['checked_out_today']++;
                unset($checkpointStats[$cpKey]['active_users'][$uid]);
            }
        }

        if (!isset($userDailyMap[$uid])) {
            $userDailyMap[$uid] = [
                'state' => 'ready',
                'overnight_shift' => false,
                'check_in_short' => null,
                'check_in_full' => null,
                'check_out_short' => null,
                'check_out_full' => null,
                'punctuality_code' => 'on_time',
                'punctuality_label' => 'READY',
                'last_checkpoint_type' => $cpType,
                'last_checkpoint_id' => $cpId,
                'last_checkpoint_name' => (string) ($log['checkpoint_name'] ?? ''),
                'last_scanned_at' => (string) ($log['scanned_at'] ?? ''),
                'last_presence_verified_at' => (string) ($log['scanned_at'] ?? ''),
                'denied_count' => 0,
                'last_denial_reason' => null,
            ];
        }

        if ($status === 'denied') {
            $userDailyMap[$uid]['denied_count']++;
            $userDailyMap[$uid]['last_denial_reason'] = (string) ($log['denial_reason'] ?? 'Access Denied');
        } elseif ($action === 'check_in') {
            $userDailyMap[$uid]['state'] = 'checked_in';
            $userDailyMap[$uid]['overnight_shift'] = false;
            $userDailyMap[$uid]['check_in_short'] = date('h:i A', $ts);
            $userDailyMap[$uid]['check_in_full'] = date('h:i:s A', $ts);
            $userDailyMap[$uid]['check_out_short'] = null;
            $userDailyMap[$uid]['check_out_full'] = null;
            $userDailyMap[$uid]['punctuality_code'] = $punct;
            $userDailyMap[$uid]['punctuality_label'] = $punct === 'late'
                ? 'LATE CALL-TIME'
                : ($punct === 'early' ? 'EARLY ARRIVAL' : 'ON TIME');
            $userDailyMap[$uid]['last_checkpoint_type'] = $cpType;
            $userDailyMap[$uid]['last_checkpoint_id'] = $cpId;
            $userDailyMap[$uid]['last_checkpoint_name'] = (string) ($log['checkpoint_name'] ?? '');
            $userDailyMap[$uid]['last_scanned_at'] = (string) ($log['scanned_at'] ?? '');
            $userDailyMap[$uid]['last_presence_verified_at'] = (string) ($log['scanned_at'] ?? '');
        } elseif ($action === 'access_verify') {
            $userDailyMap[$uid]['last_presence_verified_at'] = (string) ($log['scanned_at'] ?? '');
        } elseif ($action === 'check_out') {
            $userDailyMap[$uid]['state'] = 'checked_out';
            $userDailyMap[$uid]['check_out_short'] = date('h:i A', $ts);
            $userDailyMap[$uid]['check_out_full'] = date('h:i:s A', $ts);
            $userDailyMap[$uid]['last_checkpoint_type'] = $cpType;
            $userDailyMap[$uid]['last_checkpoint_id'] = $cpId;
            $userDailyMap[$uid]['last_checkpoint_name'] = (string) ($log['checkpoint_name'] ?? '');
            $userDailyMap[$uid]['last_scanned_at'] = (string) ($log['scanned_at'] ?? '');
        }
    }

    // 4. Load Users & Badges
    $usersSql = "
        SELECT
            u.`id`,
            u.`username`,
            u.`full_name`,
            u.`email`,
            u.`phone`,
            u.`role`,
            u.`department`,
            u.`profile_image`,
            u.`assigned_checkpoint_type`,
            u.`assigned_checkpoint_id`,
            u.`assignment_expires_at`,
            u.`must_change_password`,
            u.`is_active`,
            ub.`badge_code` AS `raw_badge_code`,
            ub.`rfid_uid`,
            ub.`clearance_level`,
            ub.`stock_access_mode`,
            ub.`allowed_stock_ids`,
            ub.`venue_access_mode`,
            ub.`allowed_event_ids`,
            ub.`badge_status`,
            ub.`emergency_contact`,
            ub.`blood_group`,
            ub.`issued_at`,
            ub.`expires_at`
        FROM `users` u
        LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
        ORDER BY u.`id` ASC
    ";
    $userRows = $pdo->query($usersSql)->fetchAll();
    $trustedDeviceCounts = [];
    try {
        foreach ($pdo->query("SELECT `user_id`, COUNT(*) AS `cnt` FROM `user_trusted_devices` WHERE `is_active` = 1 GROUP BY `user_id`")->fetchAll(PDO::FETCH_ASSOC) as $tdRow) {
            $trustedDeviceCounts[(int) $tdRow['user_id']] = (int) $tdRow['cnt'];
        }
    } catch (Throwable $e) {}

    $crew = [];
    $crewById = [];
    $rollCallList = [];
    $tierCounts = [];
    try {
        $lvlStmt = $pdo->query("SELECT `code` FROM `access_clearance_levels` WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC");
        while ($lvlRow = $lvlStmt->fetch(PDO::FETCH_ASSOC)) {
            $c = strtoupper(trim((string)$lvlRow['code']));
            if ($c !== '') {
                $tierCounts[$c] = 0;
            }
        }
    } catch (Throwable $e) {}
    if (empty($tierCounts)) {
        $tierCounts = ['L1' => 0, 'L2' => 0, 'L3' => 0, 'L4' => 0];
    }
    $activeBadgesCount = 0;

    foreach ($userRows as $ur) {
        $uid = (int) $ur['id'];
        $fullName = trim((string) ($ur['full_name'] ?: $ur['username']));
        $username = (string) ($ur['username'] ?? ('user' . $uid));
        $role = strtolower(trim((string) ($ur['role'] ?? 'technician')));
        $dept = trim((string) ($ur['department'] ?: 'Production'));
        $tier = normalizeClearanceTier((string) ($ur['clearance_level'] ?? ''), $role);
        $tierCode = $tier['code'];
        $tierCounts[$tierCode] = ($tierCounts[$tierCode] ?? 0) + 1;

        $badgeStatus = strtolower(trim((string) ($ur['badge_status'] ?? 'active')));
        if ($badgeStatus === 'active') {
            $activeBadgesCount++;
        }

        $rewBadge = formatRewBadgeCode($uid, $ur['raw_badge_code'] ?? null);
        $staffCode = formatStaffCode($uid);

        $cpEval = evaluateCheckpointAccess(array_merge($ur, ['clearance_level' => $tier['key']]), $activeCpType, $activeCpId);
        $uDaily = $userDailyMap[$uid] ?? null;
        $dailyState = $uDaily['state'] ?? 'ready';

        $assignedCpObj = findCheckpointRecord(
            $stockWarehouses,
            $allEventVenues,
            (string) ($ur['assigned_checkpoint_type'] ?? ''),
            (string) ($ur['assigned_checkpoint_id'] ?? '')
        );

        $member = [
            'id' => $uid,
            'username' => $username,
            'full_name' => $fullName,
            'email' => (string) ($ur['email'] ?? ($username . '@ability.rw')),
            'phone' => (string) ($ur['phone'] ?: '+250 788 100 ' . str_pad((string) $uid, 3, '0', STR_PAD_LEFT)),
            'role' => $role,
            'role_display' => formatRoleDisplay($role),
            'department' => $dept,
            'profile_image_url' => resolveProfileImageUrl($ur['profile_image'] ?? null),
            'assigned_checkpoint_type' => $assignedCpObj ? $assignedCpObj['type'] : ($ur['assigned_checkpoint_type'] ?: null),
            'assigned_checkpoint_id' => $assignedCpObj ? (string) $assignedCpObj['id'] : ($ur['assigned_checkpoint_id'] ?: null),
            'assigned_checkpoint_name' => $assignedCpObj ? $assignedCpObj['name'] : null,
            'assignment_expires_at' => $ur['assignment_expires_at'] ?: null,
            'must_change_password' => (int) ($ur['must_change_password'] ?? 0),
            'initials' => computeInitials($fullName),
            'badge_code' => $rewBadge,
            'raw_badge_code' => (string) ($ur['raw_badge_code'] ?: $rewBadge),
            'staff_code' => $staffCode,
            'rfid_uid' => (string) ($ur['rfid_uid'] ?: ('RFID-88' . str_pad((string) $uid, 2, '0', STR_PAD_LEFT))),
            'badge_status' => $badgeStatus,
            'clearance_level' => $tier['key'],
            'clearance_code' => $tier['code'],
            'clearance_title' => $tier['title'],
            'clearance_short' => $tier['short'],
            'clearance_color' => $tier['color'],
            'stock_access_mode' => (string) ($ur['stock_access_mode'] ?? ($tier['code'] === 'L1' ? 'none' : 'all')),
            'venue_access_mode' => (string) ($ur['venue_access_mode'] ?? 'all'),
            'stock_authorized' => $tier['code'] !== 'L1' && $badgeStatus === 'active',
            'checkpoint_authorized' => (bool) $cpEval['allowed'],
            'checkpoint_auth_reason' => (string) $cpEval['reason'],
            'daily_state' => $dailyState,
            'overnight_shift' => (bool) ($uDaily['overnight_shift'] ?? false),
            'check_in_time' => $uDaily['check_in_short'] ?? null,
            'check_in_full' => $uDaily['check_in_full'] ?? null,
            'check_out_time' => $uDaily['check_out_short'] ?? null,
            'check_out_full' => $uDaily['check_out_full'] ?? null,
            'punctuality_code' => $uDaily['punctuality_code'] ?? 'on_time',
            'punctuality' => $uDaily['punctuality_label'] ?? 'READY',
            'checkpoint_type' => $uDaily['last_checkpoint_type'] ?? null,
            'checkpoint_id' => $uDaily['last_checkpoint_id'] ?? null,
            'checkpoint_name' => $uDaily['last_checkpoint_name'] ?? null,
            'last_checkpoint_type' => $uDaily['last_checkpoint_type'] ?? null,
            'last_checkpoint_id' => $uDaily['last_checkpoint_id'] ?? null,
            'last_checkpoint_name' => $uDaily['last_checkpoint_name'] ?? null,
            'last_presence_verified_at' => $uDaily['last_presence_verified_at'] ?? null,
            'trusted_device_count' => $trustedDeviceCounts[$uid] ?? 0,
            'is_active' => (int) ($ur['is_active'] ?? 1),
            'allowed_stock_ids' => json_decode((string) ($ur['allowed_stock_ids'] ?? '[]'), true) ?: [],
            'allowed_event_ids' => json_decode((string) ($ur['allowed_event_ids'] ?? '[]'), true) ?: [],
        ];

        $crew[] = $member;
        $crewById[$uid] = $member;

        if ($dailyState === 'checked_in') {
            $rollCallList[] = [
                'user_id' => $uid,
                'full_name' => $fullName,
                'role' => $role,
                'role_category' => classifyRollCallRoleCategory($role),
                'role_display' => $member['role_display'],
                'department' => $dept,
                'phone' => $member['phone'],
                'badge_code' => $rewBadge,
                'staff_code' => $staffCode,
                'clearance_code' => $tier['code'],
                'clearance_color' => $tier['color'],
                'checkpoint_type' => $uDaily['last_checkpoint_type'] ?? 'event_venue',
                'checkpoint_id' => $uDaily['last_checkpoint_id'] ?? $activeCpId,
                'checkpoint_name' => $uDaily['last_checkpoint_name'] ?: $activeCpName,
                'check_in_time' => $uDaily['check_in_short'] ?? '08:00 AM',
                'last_presence_verified_at' => $uDaily['last_presence_verified_at'] ?? null,
                'punctuality' => $uDaily['punctuality_label'] ?? 'ON TIME',
                'initials' => $member['initials'],
                'profile_image_url' => $member['profile_image_url'],
            ];
        }
    }

    // 5. Enrich Checkpoints Directory (for Frame 2: Venues & Stock Gates)
    $allCheckpointsDirectory = [];
    foreach ($stockWarehouses as &$sw) {
        $cpKey = 'stock_warehouse:' . $sw['id'];
        $st = $checkpointStats[$cpKey] ?? ['checked_in_today' => 0, 'checked_out_today' => 0, 'denied_today' => 0, 'active_users' => []];
        $sw['checked_in_today'] = (int) $st['checked_in_today'];
        $sw['on_site_now'] = count($st['active_users']);
        $sw['denied_today'] = (int) $st['denied_today'];
        $sw['station_mode'] = 'Gate Controller Terminal';
        $allCheckpointsDirectory[] = $sw;
    }
    unset($sw);

    foreach ($visibleEventVenues as &$ev) {
        $cpKey = 'event_venue:' . $ev['id'];
        $st = $checkpointStats[$cpKey] ?? ['checked_in_today' => 0, 'checked_out_today' => 0, 'denied_today' => 0, 'active_users' => []];
        $ev['checked_in_today'] = (int) $st['checked_in_today'];
        $ev['on_site_now'] = count($st['active_users']);
        $ev['denied_today'] = (int) $st['denied_today'];
        $ev['station_mode'] = 'PIN-Locked Entrance Station';
        $allCheckpointsDirectory[] = $ev;
    }
    unset($ev);
    $eventVenues = $visibleEventVenues;

    // 6. Build User Activity Timeline (from `attendance_logs` newest first)
    $timelineRows = $pdo->query("SELECT * FROM `attendance_logs` ORDER BY `scanned_at` DESC, `id` DESC LIMIT 60")->fetchAll();
    $activityTimeline = [];
    foreach ($timelineRows as $tr) {
        $uid = (int) $tr['user_id'];
        $member = $crewById[$uid] ?? ($crew[0] ?? null);
        $cpType = (string) ($tr['checkpoint_type'] ?? 'event_venue');
        $cpName = (string) ($tr['checkpoint_name'] ?: ($cpType === 'stock_warehouse' ? 'Ndera Warehouse' : 'Kigali Convention Centre'));
        $scanAction = (string) ($tr['scan_action'] ?? 'check_in');
        $accessStatus = (string) ($tr['access_status'] ?? 'granted');
        $ts = strtotime((string) $tr['scanned_at']) ?: time();

        $notes = (string) ($tr['notes'] ?? '');
        $isTransit = (stripos($notes, 'Transit departure') !== false || stripos($notes, 'Transferred') !== false || stripos($notes, 'Arrived on site from') !== false);

        if ($accessStatus === 'denied') {
            $actionTitle = 'Access Denied at ' . ($cpType === 'stock_warehouse' ? 'Stock — ' : 'Venue — ') . $cpName;
        } elseif ($scanAction === 'check_out') {
            if (stripos($notes, 'Transit departure') !== false) {
                $actionTitle = 'Transit Departure from ' . $cpName;
            } else {
                $actionTitle = ($cpType === 'stock_warehouse' ? 'Signed out from stock — ' : 'Checked out from Venue — ') . $cpName;
            }
        } elseif ($scanAction === 'access_verify') {
            $actionTitle = 'Verified clearance at ' . $cpName;
        } else {
            if (stripos($notes, 'Arrived on site from') !== false) {
                $actionTitle = 'Arrived at Venue — ' . $cpName . ' (Transferred from Stock)';
            } else {
                $actionTitle = ($cpType === 'stock_warehouse' ? 'Checked in to Stock — ' : 'Entered Venue — ') . $cpName;
            }
        }

        $uDaily = $userDailyMap[$uid] ?? null;
        $inTime = $scanAction === 'check_in' ? date('h:i A', $ts) : ($uDaily['check_in_short'] ?? date('h:i A', $ts));
        $outTime = $scanAction === 'check_out' ? date('h:i A', $ts) : ($uDaily['check_out_short'] ?? null);

        $activityTimeline[] = [
            'id' => (int) $tr['id'],
            'user_id' => $uid,
            'full_name' => $member ? $member['full_name'] : 'Production Crew',
            'role_display' => $member ? $member['role_display'] : 'Technician',
            'department' => $member ? $member['department'] : 'Audio',
            'badge_code' => $member ? $member['badge_code'] : (string) $tr['badge_code'],
            'staff_code' => $member ? $member['staff_code'] : formatStaffCode($uid),
            'clearance_code' => $member ? $member['clearance_code'] : 'L2',
            'clearance_color' => $member ? $member['clearance_color'] : '#2563eb',
            'profile_image_url' => $member ? $member['profile_image_url'] : null,
            'initials' => $member ? $member['initials'] : 'CR',
            'checkpoint_type' => $cpType,
            'checkpoint_id' => (int) ($tr['checkpoint_id'] ?? 1),
            'checkpoint_name' => $cpName,
            'scan_action' => $scanAction,
            'access_status' => $accessStatus,
            'denial_reason' => (string) ($tr['denial_reason'] ?? ''),
            'punctuality_status' => (string) ($tr['punctuality_status'] ?? 'on_time'),
            'notes' => $notes,
            'is_transit' => $isTransit,
            'action_title' => $actionTitle,
            'scanned_at' => (string) $tr['scanned_at'],
            'formatted_time' => date('M j, Y • h:i:s A', $ts),
            'in_pill' => $inTime ? ('In: ' . $inTime) : null,
            'out_pill' => $outTime ? ('Out: ' . $outTime) : null,
        ];
    }

    // 7. Build Default Verification Deck Payload (Prefer Eric `id=6` or first crew member)
    $featuredMember = $crewById[6] ?? ($crew[0] ?? null);

    $defaultVerification = $featuredMember
        ? buildVerificationCardPayload($pdo, $featuredMember, $activeCpType, $activeCpId, $activeCpName)
        : null;

    // 9. Build Clearance Matrix Summary (Dynamic from MySQL `access_clearance_levels`)
    $clearanceMatrix = getClearanceMatrixFromDb($pdo, $tierCounts);

    $authUserId = (int) ($_SESSION['auth_user_id'] ?? 0);
    $currentUser = ($authUserId > 0 && isset($crewById[$authUserId])) ? $crewById[$authUserId] : null;

    // 9b. Load personal Check-In & Check-Out attendance logs for the logged-in user
    $myAttendanceLogs = [];
    if ($authUserId > 0) {
        try {
            $myLogStmt = $pdo->prepare("
                SELECT *
                FROM (
                    SELECT
                        al.`id`, al.`user_id`, al.`badge_code`, al.`checkpoint_type`, al.`checkpoint_id`,
                        al.`checkpoint_name`, al.`scan_action`, al.`access_status`, al.`denial_reason`,
                        al.`punctuality_status`, al.`notes`, al.`scanned_at`
                    FROM `attendance_logs` al
                    WHERE al.`user_id` = ?
                    ORDER BY al.`scanned_at` DESC, al.`id` DESC
                    LIMIT 150
                ) recent_my_logs
                ORDER BY `scanned_at` ASC, `id` ASC
            ");
            $myLogStmt->execute([$authUserId]);
            $myRawLogs = $myLogStmt->fetchAll(PDO::FETCH_ASSOC);
            $myOpenCheckins = [];
            $myMember = $crewById[$authUserId] ?? null;
            foreach ($myRawLogs as $r) {
                $actionType = strtolower((string) ($r['scan_action'] ?? 'check_in'));
                $accessSt = strtolower((string) ($r['access_status'] ?? 'granted'));
                $punctSt = strtolower((string) ($r['punctuality_status'] ?? 'on_time'));
                $cpTypeRow = (string) ($r['checkpoint_type'] ?? 'event_venue');
                $cpIdRow = (int) ($r['checkpoint_id'] ?? 1);
                $cpNameRow = (string) ($r['checkpoint_name'] ?: ($cpTypeRow === 'stock_warehouse' ? 'Ndera Warehouse' : 'Event Venue'));
                $notesRow = (string) ($r['notes'] ?? '');
                $scanTs = strtotime((string) $r['scanned_at']) ?: time();
                $scanHour = (int) date('G', $scanTs);
                $isTransitRow = (stripos($notesRow, 'Transit departure') !== false || stripos($notesRow, 'Transferred') !== false || stripos($notesRow, 'Arrived on site from') !== false);
                $durationMinutes = null;
                $durationLabel = '—';
                $pairedInTime = null;
                $isOvernightLog = ($scanHour >= 18 || $scanHour < 8);

                if ($accessSt !== 'denied' && $actionType === 'check_in') {
                    $inRec = [
                        'ts' => $scanTs,
                        'hour' => $scanHour,
                        'date' => date('Y-m-d', $scanTs),
                        'short' => date('h:i A', $scanTs),
                    ];
                    $myOpenCheckins[$cpTypeRow . ':' . $cpIdRow] = $inRec;
                    $myOpenCheckins['_last'] = $inRec;
                } elseif ($accessSt !== 'denied' && $actionType === 'check_out') {
                    $cpKeyMatch = $cpTypeRow . ':' . $cpIdRow;
                    $inInfo = $myOpenCheckins[$cpKeyMatch] ?? ($myOpenCheckins['_last'] ?? null);
                    if ($inInfo && $scanTs >= $inInfo['ts']) {
                        $mins = max(1, (int) round(($scanTs - $inInfo['ts']) / 60));
                        $durationMinutes = $mins;
                        $hrs = intdiv($mins, 60);
                        $rem = $mins % 60;
                        $durationLabel = $hrs > 0 ? "{$hrs}h {$rem}m" : "{$rem}m";
                        $pairedInTime = $inInfo['short'];
                        if ($inInfo['hour'] >= 18 || $inInfo['hour'] < 6 || $inInfo['date'] !== date('Y-m-d', $scanTs)) {
                            $isOvernightLog = true;
                        }
                        unset($myOpenCheckins[$cpKeyMatch], $myOpenCheckins['_last']);
                    }
                }

                if ($accessSt === 'denied') {
                    $actionTitleRow = 'Access Denied at ' . ($cpTypeRow === 'stock_warehouse' ? 'Facility Gate — ' : 'Venue — ') . $cpNameRow;
                } elseif ($actionType === 'check_out') {
                    $actionTitleRow = (stripos($notesRow, 'Transit departure') !== false)
                        ? ('Transit Departure from ' . $cpNameRow)
                        : (($cpTypeRow === 'stock_warehouse' ? 'Checked Out from Facility Gate — ' : 'Checked Out from Venue — ') . $cpNameRow);
                } elseif ($actionType === 'access_verify') {
                    $actionTitleRow = 'Verified Clearance at ' . $cpNameRow;
                } else {
                    $actionTitleRow = (stripos($notesRow, 'Arrived on site from') !== false)
                        ? ('Arrived at Venue — ' . $cpNameRow . ' (Transferred from Stock)')
                        : (($cpTypeRow === 'stock_warehouse' ? 'Checked In at Facility Gate — ' : 'Checked In at Venue — ') . $cpNameRow);
                }

                $myAttendanceLogs[] = [
                    'id' => (int) $r['id'],
                    'user_id' => $authUserId,
                    'full_name' => $myMember ? $myMember['full_name'] : ('Staff #' . $authUserId),
                    'role' => $myMember ? $myMember['role_display'] : 'Technician',
                    'department' => $myMember ? $myMember['department'] : 'Operations',
                    'badge_code' => $myMember ? $myMember['badge_code'] : formatRewBadgeCode($authUserId, $r['badge_code'] ?? null),
                    'checkpoint_type' => $cpTypeRow,
                    'checkpoint_id' => $cpIdRow,
                    'checkpoint_name' => $cpNameRow,
                    'scan_action' => $actionType,
                    'access_status' => $accessSt,
                    'denial_reason' => (string) ($r['denial_reason'] ?? ''),
                    'punctuality_status' => $punctSt,
                    'notes' => $notesRow,
                    'is_transit' => $isTransitRow,
                    'action_title' => $actionTitleRow,
                    'scanned_at' => (string) $r['scanned_at'],
                    'scanned_date' => date('Y-m-d', $scanTs),
                    'scanned_time' => date('h:i:s A', $scanTs),
                    'formatted_time' => date('M j, Y • h:i:s A', $scanTs),
                    'paired_in_time' => $pairedInTime,
                    'duration_minutes' => $durationMinutes,
                    'duration_label' => $durationLabel,
                    'is_night_shift' => $isOvernightLog,
                ];
            }
            $myAttendanceLogs = array_reverse($myAttendanceLogs);
        } catch (Throwable $e) {}
    }
    if ($currentUser) {
        $cRole = strtolower(trim((string)($currentUser['role'] ?? 'user')));
        $cClearance = strtoupper(trim((string)($currentUser['clearance_code'] ?? 'L1')));
        $isAdmin = in_array($cRole, ['admin', 'manager', 'administrator'], true);
        $isEventCommand = in_array($cRole, ['project_manager', 'event_coordinator'], true) || $isAdmin;
        $isTechLead = in_array($cRole, ['tech_lead', 'technical_lead'], true) || $isAdmin;
        $isSecurityMgr = ($cRole === 'security_manager') || $isAdmin;
        $isStockMgr = $cRole === 'stock_manager' || $isAdmin;
        $isStockCtrl = $cRole === 'stock_controller';

        $currentUser['permissions'] = [
            'is_admin' => $isAdmin,
            'is_event_command' => $isEventCommand,
            'is_tech_lead' => $isTechLead,
            'is_security_manager' => $isSecurityMgr,
            'is_stock_manager' => $isStockMgr,
            'is_stock_controller' => $isStockCtrl,
            'can_add_user' => $isAdmin || $isEventCommand || $isTechLead || $isSecurityMgr || $isStockMgr,
            'can_delete_user' => $isAdmin,
            'can_edit_tiers' => $isAdmin,
            'can_view_dispatch_workbench' => $isAdmin,
            'can_assign_event_crew' => $isTechLead || $isEventCommand || $isAdmin,
            'can_approve_support_dispatch' => $isSecurityMgr || $isAdmin,
            'can_assign_support_staff' => $isSecurityMgr || $isEventCommand || $isAdmin,
            'can_send_event_requirements' => $isEventCommand || $isAdmin,
            'can_request_support_staff' => $isEventCommand || $isTechLead || $isAdmin,
            'can_fulfill_support_staff' => $isSecurityMgr || $isStockMgr || $isEventCommand || $isAdmin,
            'can_set_call_time' => $isTechLead || $isEventCommand || $isAdmin || $isStockMgr,
            'can_manage_warehouses' => $isStockMgr || $isAdmin,
            'can_approve_shift_requests' => $isAdmin || $isStockMgr || $isEventCommand,
            'can_request_shift_relief' => $isAdmin || $isEventCommand || $isStockMgr || $isStockCtrl || $isTechLead,
            'can_assign_controller_checkpoint' => $isAdmin || $isStockMgr,
            'can_trigger_random_rollcall' => $isAdmin || $isEventCommand || $isTechLead || $isSecurityMgr || $isStockMgr || $isStockCtrl,
            'max_assignable_tier' => $isAdmin ? 'L4' : ($isStockMgr ? 'L3' : (($isTechLead || $isSecurityMgr) ? 'L2' : 'none')),
            'delegation_summary' => $isAdmin
                ? 'Full Administrator — All digital and physical systems unconstrained.'
                : ($isEventCommand
                    ? 'Event Command (PM / Coordinator) — Authorized to create events, send requirements to Tech Lead, assign Security Manager, and manage rosters.'
                    : ($isTechLead
                        ? 'Technical Lead — Authorized to set Call Times, assign technicians across 6 branches, and onboard technical personnel (L1/L2).'
                        : ($isSecurityMgr
                            ? 'Security Manager — Authorized to review initial Tier 4 support requests, confirm which Support Staff to deploy, and oversee on-site security roll-call.'
                            : ($isStockMgr
                                ? 'Site Manager — Authorized for facility gates, support fulfillment, controller relief approvals, and site crew onboarding.'
                                : ($isStockCtrl
                                    ? 'Gate Controller — Strictly locked to one assigned Gate Terminal; cross-gate relief requires Administrator or Site Manager approval.'
                                    : 'Standard Personnel — Confirm event assignments, present rotating pass QR / scan venue QR, and respond to roll-call checks.'))))),
        ];
    }

    // 10. Load Gate Controller Shift / Relief Requests
    $shiftRequests = [];
    $pendingShiftRequestCount = 0;
    try {
        $srRows = $pdo->query("SELECT * FROM `controller_shift_requests` ORDER BY CASE WHEN `status` = 'pending' THEN 0 ELSE 1 END, `id` DESC LIMIT 60")->fetchAll();
        foreach ($srRows as $sr) {
            $reqBy = $crewById[(int) ($sr['requested_by_id'] ?? 0)] ?? null;
            $outCtrl = $crewById[(int) ($sr['outgoing_controller_id'] ?? 0)] ?? null;
            $repCtrl = $crewById[(int) ($sr['replacement_controller_id'] ?? 0)] ?? null;
            $revBy = $crewById[(int) ($sr['reviewed_by_id'] ?? 0)] ?? null;
            $st = strtolower((string) ($sr['status'] ?? 'pending'));
            if ($st === 'pending') {
                $pendingShiftRequestCount++;
            }
            $shiftRequests[] = [
                'id' => (int) $sr['id'],
                'checkpoint_type' => (string) ($sr['checkpoint_type'] ?? 'stock_warehouse'),
                'checkpoint_id' => (string) ($sr['checkpoint_id'] ?? ''),
                'checkpoint_name' => (string) ($sr['checkpoint_name'] ?? 'Assigned Gate'),
                'requested_by_id' => (int) ($sr['requested_by_id'] ?? 0),
                'requested_by_name' => $reqBy ? $reqBy['full_name'] : 'Staff Member',
                'requested_by_role' => $reqBy ? $reqBy['role_display'] : '',
                'outgoing_controller_id' => $sr['outgoing_controller_id'] ? (int) $sr['outgoing_controller_id'] : null,
                'outgoing_controller_name' => $outCtrl ? $outCtrl['full_name'] : null,
                'replacement_controller_id' => (int) ($sr['replacement_controller_id'] ?? 0),
                'replacement_controller_name' => $repCtrl ? $repCtrl['full_name'] : 'Unassigned',
                'replacement_controller_badge' => $repCtrl ? $repCtrl['badge_code'] : '',
                'reason_type' => (string) ($sr['reason_type'] ?? 'shift_swap'),
                'relief_mode' => (string) ($sr['relief_mode'] ?? 'standard'),
                'notes' => (string) ($sr['notes'] ?? ''),
                'shift_start' => $sr['shift_start'] ?? null,
                'shift_end' => $sr['shift_end'] ?? null,
                'status' => $st,
                'reviewed_by_id' => $sr['reviewed_by_id'] ? (int) $sr['reviewed_by_id'] : null,
                'reviewed_by_name' => $revBy ? $revBy['full_name'] : null,
                'reviewed_by_role' => $revBy ? $revBy['role_display'] : null,
                'reviewed_at' => $sr['reviewed_at'] ?? null,
                'review_notes' => (string) ($sr['review_notes'] ?? ''),
                'created_at' => (string) ($sr['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {}

    $readNotifIds = [];
    if ($authUserId > 0) {
        try {
            $notifStmt = $pdo->prepare("SELECT `notif_id` FROM `user_notification_reads` WHERE `user_id` = ? ORDER BY `read_at` DESC LIMIT 500");
            $notifStmt->execute([$authUserId]);
            $readNotifIds = array_values(array_filter(array_map('strval', $notifStmt->fetchAll(PDO::FETCH_COLUMN))));
        } catch (Throwable $e) {}
    }

    $totpEnabled = false;
    if ($authUserId > 0) {
        try {
            $tSt = $pdo->prepare("SELECT `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
            $tSt->execute([$authUserId]);
            $totpEnabled = ((int) $tSt->fetchColumn() === 1);
        } catch (Throwable $e) {}
    }

    $reliefTokens = [];
    if ($canSeeTerminalPins || $sessionRole === 'stock_controller' || in_array($sessionRole, ['project_manager', 'event_coordinator'], true)) {
        try {
            $rtSql = "SELECT `id`, `shift_request_id`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `assigned_user_id`, `require_totp`, `require_geofence`, `geofence_radius_m`, `expires_at`, `redeemed_at`, `redeemed_by_id`, `distance_m`, `override_used`, `created_by_id`, `created_at` FROM `relief_qr_tokens` ORDER BY `id` DESC LIMIT 12";
            foreach ($pdo->query($rtSql)->fetchAll(PDO::FETCH_ASSOC) as $rt) {
                $tUid = (int) ($rt['assigned_user_id'] ?? 0);
                $rUid = (int) ($rt['created_by_id'] ?? 0);
                $cpRec = findCheckpointRecord($stockWarehouses, $allEventVenues, (string) $rt['checkpoint_type'], (string) $rt['checkpoint_id']);
                $reliefTokens[] = [
                    'id' => (int) $rt['id'],
                    'shift_request_id' => (int) ($rt['shift_request_id'] ?? 0),
                    'assigned_user_id' => $tUid,
                    'target_user_id' => $tUid,
                    'target_name' => isset($crewById[$tUid]) ? $crewById[$tUid]['full_name'] : ('User #' . $tUid),
                    'created_by_id' => $rUid,
                    'requested_by_name' => isset($crewById[$rUid]) ? $crewById[$rUid]['full_name'] : 'Supervisor',
                    'checkpoint_type' => (string) $rt['checkpoint_type'],
                    'checkpoint_id' => (string) $rt['checkpoint_id'],
                    'checkpoint_name' => (string) ($rt['checkpoint_name'] ?: ($cpRec ? $cpRec['name'] : ($rt['checkpoint_type'] . ' #' . $rt['checkpoint_id']))),
                    'geofence_radius_m' => (int) ($rt['geofence_radius_m'] ?? 200),
                    'require_totp' => (int) ($rt['require_totp'] ?? 1),
                    'require_geofence' => (int) ($rt['require_geofence'] ?? 1),
                    'expires_at' => (string) ($rt['expires_at'] ?? ''),
                    'is_expired' => !empty($rt['expires_at']) && strtotime((string) $rt['expires_at']) < time(),
                    'redeemed_at' => $rt['redeemed_at'] ?: null,
                    'distance_m' => $rt['distance_m'] !== null ? (int) $rt['distance_m'] : null,
                    'override_used' => (int) ($rt['override_used'] ?? 0),
                    'created_at' => (string) ($rt['created_at'] ?? ''),
                ];
            }
        } catch (Throwable $e) {}
    }

    // 11. Load Random Roll-Call Sessions & Pending Challenge for Current User
    $rollCallSessions = [];
    $myPendingRollCall = null;
    try {
        $rcSessRows = $pdo->query("SELECT * FROM `roll_call_sessions` ORDER BY CASE WHEN `status` IN ('active','awaiting_review') THEN 0 ELSE 1 END, `id` DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
        $entryStmt = $pdo->prepare("SELECT * FROM `roll_call_entries` WHERE `session_id` = ? ORDER BY `id` ASC");
        foreach ($rcSessRows as $rs) {
            $sid = (int) $rs['id'];
            $entryStmt->execute([$sid]);
            $eRows = $entryStmt->fetchAll(PDO::FETCH_ASSOC);
            $entriesOut = [];
            $counts = ['total' => 0, 'present' => 0, 'pending' => 0, 'absent' => 0, 'timed_out' => 0, 'unaccounted' => 0, 'excused' => 0];
            foreach ($eRows as $er) {
                $eUid = (int) ($er['user_id'] ?? 0);
                $eSt = strtolower((string) ($er['status'] ?? 'pending'));
                $counts['total']++;
                if (isset($counts[$eSt])) {
                    $counts[$eSt]++;
                }
                $uObj = $crewById[$eUid] ?? null;
                $eOut = [
                    'id' => (int) $er['id'],
                    'session_id' => $sid,
                    'user_id' => $eUid,
                    'full_name' => $uObj ? $uObj['full_name'] : ('User #' . $eUid),
                    'role_display' => $uObj ? $uObj['role_display'] : '',
                    'department' => $uObj ? $uObj['department'] : '',
                    'badge_code' => $uObj ? $uObj['badge_code'] : formatRewBadgeCode($eUid, null),
                    'initials' => $uObj ? $uObj['initials'] : 'CR',
                    'profile_image_url' => $uObj ? $uObj['profile_image_url'] : null,
                    'checkpoint_type' => (string) ($er['checkpoint_type'] ?? 'event_venue'),
                    'checkpoint_id' => (string) ($er['checkpoint_id'] ?? '1'),
                    'checkpoint_name' => (string) ($er['checkpoint_name'] ?? 'Site Checkpoint'),
                    'status' => $eSt,
                    'verification_method' => $er['verification_method'] ?: null,
                    'distance_m' => $er['distance_m'] !== null ? (int) $er['distance_m'] : null,
                    'verified_at' => $er['verified_at'] ?: null,
                    'notes' => (string) ($er['notes'] ?? ''),
                ];
                $entriesOut[] = $eOut;

                if ($authUserId > 0 && $eUid === $authUserId && $eSt === 'pending' && strtolower((string) $rs['status']) === 'active' && !$myPendingRollCall) {
                    $myPendingRollCall = [
                        'session_id' => $sid,
                        'entry_id' => (int) $er['id'],
                        'checkpoint_type' => (string) ($er['checkpoint_type'] ?? 'event_venue'),
                        'checkpoint_id' => (string) ($er['checkpoint_id'] ?? '1'),
                        'checkpoint_name' => (string) ($er['checkpoint_name'] ?? 'Site Checkpoint'),
                        'require_geo_or_qr' => (int) ($rs['require_geo_or_qr'] ?? 1),
                        'auto_checkout_on_miss' => (int) ($rs['auto_checkout_on_miss'] ?? 1),
                        'deadline_at' => (string) $rs['deadline_at'],
                        'seconds_left' => max(0, (strtotime((string) $rs['deadline_at']) ?: time()) - time()),
                    ];
                }
            }
            $trigUid = (int) ($rs['triggered_by_id'] ?? 0);
            $rollCallSessions[] = [
                'id' => $sid,
                'checkpoint_type' => (string) ($rs['checkpoint_type'] ?? 'all'),
                'checkpoint_id' => (string) ($rs['checkpoint_id'] ?? 'all'),
                'checkpoint_name' => (string) ($rs['checkpoint_name'] ?? 'All Checkpoints'),
                'triggered_by_id' => $trigUid,
                'triggered_by_name' => isset($crewById[$trigUid]) ? $crewById[$trigUid]['full_name'] : 'Supervisor',
                'selection_mode' => (string) ($rs['selection_mode'] ?? 'random_count'),
                'sample_value' => (int) ($rs['sample_value'] ?? 5),
                'require_geo_or_qr' => (int) ($rs['require_geo_or_qr'] ?? 1),
                'auto_checkout_on_miss' => (int) ($rs['auto_checkout_on_miss'] ?? 1),
                'deadline_at' => (string) ($rs['deadline_at'] ?? ''),
                'seconds_left' => max(0, (strtotime((string) ($rs['deadline_at'] ?? '')) ?: time()) - time()),
                'status' => strtolower((string) ($rs['status'] ?? 'active')),
                'created_at' => (string) ($rs['created_at'] ?? ''),
                'closed_at' => $rs['closed_at'] ?: null,
                'counts' => $counts,
                'entries' => $entriesOut,
            ];
        }
    } catch (Throwable $e) {}

    // 12. Load Event Crew Confirmations, Support Requests & Dispatch Action Logs
    $eventCrewAssignments = [];
    $myPendingAssignments = [];
    $evByAnyId = [];
    foreach ($allEventVenues as $evObj) {
        $evByAnyId[(string) $evObj['raw_id']] = $evObj;
        $evByAnyId[(string) $evObj['id']] = $evObj;
    }
    try {
        $ecaRows = $pdo->query("SELECT * FROM `event_crew_assignments` ORDER BY `id` DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($ecaRows as $eca) {
            $eId = (string) ($eca['event_id'] ?? '');
            $uId = (int) ($eca['user_id'] ?? 0);
            $uObj = $crewById[$uId] ?? null;
            $asgBy = (int) ($eca['assigned_by_id'] ?? 0);
            $rec = [
                'id' => (int) $eca['id'],
                'event_id' => $eId,
                'user_id' => $uId,
                'full_name' => $uObj ? $uObj['full_name'] : ('User #' . $uId),
                'role_display' => $uObj ? $uObj['role_display'] : '',
                'department' => $uObj ? $uObj['department'] : '',
                'branch_dept' => (string) ($eca['branch_dept'] ?? 'Sound'),
                'role_slot' => (string) ($eca['role_slot'] ?? ''),
                'assigned_by_id' => $asgBy,
                'assigned_by_name' => isset($crewById[$asgBy]) ? $crewById[$asgBy]['full_name'] : 'Supervisor',
                'confirmation_status' => strtolower((string) ($eca['confirmation_status'] ?? 'pending')),
                'decline_reason' => (string) ($eca['decline_reason'] ?? ''),
                'assigned_at' => (string) ($eca['assigned_at'] ?? ''),
                'responded_at' => $eca['responded_at'] ?: null,
            ];
            if (!$isScopedEventViewer || isset($visibleEventKeySet[$eId])) {
                if (!isset($eventCrewAssignments[$eId])) {
                    $eventCrewAssignments[$eId] = [];
                }
                $eventCrewAssignments[$eId][(string) $uId] = $rec;
            }

            if ($authUserId > 0 && $uId === $authUserId) {
                $evMeta = $evByAnyId[$eId] ?? null;
                $myPendingAssignments[] = array_merge($rec, [
                    'event_numeric_id' => $evMeta ? (int) ($evMeta['id'] ?? 0) : 0,
                    'event_title' => $evMeta ? $evMeta['title'] : ('Event #' . $eId),
                    'event_location' => $evMeta ? $evMeta['location'] : '',
                    'event_date' => $evMeta ? ($evMeta['start_date'] ?? $evMeta['date'] ?? '') : '',
                    'event_end_date' => $evMeta ? ($evMeta['end_date'] ?? $evMeta['date'] ?? '') : '',
                    'call_time' => $evMeta ? $evMeta['call_time'] : '08:00',
                    'tech_lead' => $evMeta ? $evMeta['tech_lead'] : '',
                    'project_manager' => $evMeta ? $evMeta['project_manager'] : '',
                    'event_timer' => ($evMeta && is_array($evMeta['assigned_roster']['event_timer'] ?? null)) ? $evMeta['assigned_roster']['event_timer'] : null,
                ]);
            }
        }
    } catch (Throwable $e) {}

    $eventSupportRequests = [];
    try {
        $esrRows = $pdo->query("SELECT * FROM `event_support_requests` ORDER BY CASE WHEN `status` = 'pending' THEN 0 ELSE 1 END, `id` DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($esrRows as $esr) {
            $eId = (string) ($esr['event_id'] ?? '');
            if ($isScopedEventViewer && !isset($visibleEventKeySet[$eId])) {
                continue;
            }
            $reqUid = (int) ($esr['requested_by_id'] ?? 0);
            $fulUid = (int) ($esr['fulfilled_by_id'] ?? 0);
            $evMeta = $evByAnyId[$eId] ?? null;
            $assignedUids = json_decode((string) ($esr['assigned_user_ids_json'] ?? '[]'), true) ?: [];
            $assignedNames = [];
            foreach ($assignedUids as $auid) {
                if (isset($crewById[(int) $auid])) {
                    $assignedNames[] = $crewById[(int) $auid]['full_name'];
                }
            }
            $eventSupportRequests[] = [
                'id' => (int) $esr['id'],
                'event_id' => $eId,
                'event_title' => $evMeta ? $evMeta['title'] : ('Event #' . $eId),
                'requested_by_id' => $reqUid,
                'requested_by_name' => isset($crewById[$reqUid]) ? $crewById[$reqUid]['full_name'] : 'Coordinator',
                'requested_roles' => json_decode((string) ($esr['requested_roles_json'] ?? '{}'), true) ?: [],
                'notes' => (string) ($esr['notes'] ?? ''),
                'status' => strtolower((string) ($esr['status'] ?? 'pending')),
                'fulfilled_by_id' => $fulUid > 0 ? $fulUid : null,
                'fulfilled_by_name' => ($fulUid > 0 && isset($crewById[$fulUid])) ? $crewById[$fulUid]['full_name'] : null,
                'assigned_user_ids' => array_map('intval', $assignedUids),
                'assigned_names' => $assignedNames,
                'created_at' => (string) ($esr['created_at'] ?? ''),
                'fulfilled_at' => $esr['fulfilled_at'] ?: null,
            ];
        }
    } catch (Throwable $e) {}

    $effectiveViewerRole = $currentUser
        ? strtolower(trim((string) ($currentUser['role'] ?? '')))
        : strtolower(trim((string) ($callerLockRole ?? '')));
    $isAdminPayloadViewer = in_array($effectiveViewerRole, ['admin', 'administrator', 'manager'], true);

    $eventDispatchLogs = [];
    if ($isAdminPayloadViewer) {
        try {
            $edlRows = $pdo->query("SELECT * FROM `event_dispatch_logs` ORDER BY `id` DESC LIMIT 80")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($edlRows as $edl) {
                $aUid = (int) ($edl['actor_id'] ?? 0);
                $eId = (string) ($edl['event_id'] ?? '');
                if ($isScopedEventViewer && !isset($visibleEventKeySet[$eId])) {
                    continue;
                }
                $evMeta = $evByAnyId[$eId] ?? null;
                $eventDispatchLogs[] = [
                    'id' => (int) $edl['id'],
                    'event_id' => $eId,
                    'event_title' => $evMeta ? $evMeta['title'] : ('Event #' . $eId),
                    'actor_id' => $aUid,
                    'actor_name' => isset($crewById[$aUid]) ? $crewById[$aUid]['full_name'] : 'System',
                    'actor_role' => (string) ($edl['actor_role'] ?? ''),
                    'actor_role_display' => formatRoleDisplay((string) ($edl['actor_role'] ?? '')),
                    'action_type' => (string) ($edl['action_type'] ?? ''),
                    'summary' => (string) ($edl['summary'] ?? ''),
                    'payload' => json_decode((string) ($edl['payload_json'] ?? 'null'), true),
                    'created_at' => (string) ($edl['created_at'] ?? ''),
                ];
            }
        } catch (Throwable $e) {}
    }

    $allRoleCaps = getRoleCapabilitiesSpec();
    $scopedRoleCaps = $allRoleCaps;
    if (!$isAdminPayloadViewer) {
        $scopedRoleCaps = [];
        foreach ($allRoleCaps as $capKey => $capSpec) {
            $capRoles = array_map('strtolower', (array) ($capSpec['roles'] ?? []));
            if ($effectiveViewerRole !== '' && in_array($effectiveViewerRole, $capRoles, true)) {
                $scopedRoleCaps[$capKey] = $capSpec;
            }
        }
    }

    $eventDeptConfirmations = [];
    try {
        $edcRows = $pdo->query("SELECT * FROM `event_dept_confirmations` ORDER BY `id` DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($edcRows as $edc) {
            $eId = (string) ($edc['event_id'] ?? '');
            if ($isScopedEventViewer && !isset($visibleEventKeySet[$eId])) {
                continue;
            }
            $uId = (int) ($edc['user_id'] ?? 0);
            $uObj = $crewById[$uId] ?? null;
            if (!isset($eventDeptConfirmations[$eId])) {
                $eventDeptConfirmations[$eId] = [];
            }
            $eventDeptConfirmations[$eId][] = [
                'id' => (int) $edc['id'],
                'event_id' => $eId,
                'user_id' => $uId,
                'full_name' => $uObj ? $uObj['full_name'] : 'Tech Lead',
                'role_display' => $uObj ? $uObj['role_display'] : 'Technical Lead',
                'user_department' => $uObj ? $uObj['department'] : '',
                'department' => (string) ($edc['department'] ?? 'General'),
                'confirmation_status' => strtolower((string) ($edc['confirmation_status'] ?? 'confirmed')),
                'comment' => (string) ($edc['comment'] ?? ''),
                'created_at' => (string) ($edc['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {}

    $pendingLeaveRequestCount = 0;
    try {
        ensureLeaveRequestsSchema($pdo);
        $lrCallerId = (int) ($currentUser['id'] ?? 0);
        $lrCallerRole = strtolower(trim((string) ($currentUser['role'] ?? '')));
        if (in_array($lrCallerRole, ['admin', 'administrator'], true)) {
            $pendingLeaveRequestCount = (int) $pdo->query("SELECT COUNT(*) FROM `leave_requests` WHERE `status` IN ('pending','pending_tech_lead','pending_cto','pending_hr')")->fetchColumn();
        } elseif (in_array($lrCallerRole, ['tech_lead', 'technical_lead'], true)) {
            $lrCntSt = $pdo->prepare("SELECT COUNT(*) FROM `leave_requests` WHERE `status` IN ('pending','pending_tech_lead') AND (`tech_lead_user_id` = ? OR FIND_IN_SET(?, COALESCE(`tech_lead_user_ids`, '')) > 0 OR `tech_lead_user_id` IS NULL)");
            $lrCntSt->execute([$lrCallerId, $lrCallerId]);
            $pendingLeaveRequestCount = (int) $lrCntSt->fetchColumn();
        } elseif (in_array($lrCallerRole, ['stock_manager', 'site_manager'], true)) {
            $lrCntSt = $pdo->prepare("
                SELECT COUNT(*)
                FROM `leave_requests` lr
                LEFT JOIN `users` u ON u.id = lr.user_id
                WHERE lr.`status` IN ('pending','pending_tech_lead')
                  AND (lr.`tech_lead_user_id` = ? OR FIND_IN_SET(?, COALESCE(lr.`tech_lead_user_ids`, '')) > 0 OR LOWER(COALESCE(u.`role`, '')) = 'stock_controller')
            ");
            $lrCntSt->execute([$lrCallerId, $lrCallerId]);
            $pendingLeaveRequestCount = (int) $lrCntSt->fetchColumn();
        } elseif (in_array($lrCallerRole, ['cto', 'executive', 'director'], true)) {
            $pendingLeaveRequestCount = (int) $pdo->query("SELECT COUNT(*) FROM `leave_requests` WHERE `status` = 'pending_cto'")->fetchColumn();
        } elseif (in_array($lrCallerRole, ['hr', 'hr_manager', 'human_resources'], true)) {
            $pendingLeaveRequestCount = (int) $pdo->query("SELECT COUNT(*) FROM `leave_requests` WHERE `status` = 'pending_hr'")->fetchColumn();
        } else {
            $lrCntSt = $pdo->prepare("SELECT COUNT(*) FROM `leave_requests` WHERE `status` IN ('pending','pending_tech_lead','pending_cto','pending_hr') AND `user_id` = ?");
            $lrCntSt->execute([$lrCallerId]);
            $pendingLeaveRequestCount = (int) $lrCntSt->fetchColumn();
        }
    } catch (Throwable $e) {
        $pendingLeaveRequestCount = 0;
    }

    return [
        'ok' => true,
        'dbSource' => $activeDb,
        'csrfToken' => getSessionCsrfToken(),
        'currentUser' => $currentUser,
        'totpEnabled' => $totpEnabled,
        'reliefTokens' => $reliefTokens,
        'roleCapabilities' => $scopedRoleCaps,
        'rollCallSessions' => $rollCallSessions,
        'myPendingRollCall' => $myPendingRollCall,
        'eventCrewAssignments' => $eventCrewAssignments,
        'eventSupportRequests' => $eventSupportRequests,
        'myPendingAssignments' => $myPendingAssignments,
        'eventDispatchLogs' => $eventDispatchLogs,
        'eventDeptConfirmations' => $eventDeptConfirmations,
        'brandingConfig' => getBrandingConfig($pdo),
        'heroBannerConfig' => getHeroBannerConfig($pdo),
        'brandingFonts' => getBrandingFontsList($pdo),
        'loginThemes' => getLoginPageThemesList($pdo),
        'activeLoginTheme' => getActiveLoginPageTheme($pdo),
        'read_notif_ids' => $readNotifIds,
        'clearanceMatrix' => $clearanceMatrix,
        'checkpoints' => [
            'stock_warehouses' => $stockWarehouses,
            'event_venues' => $eventVenues,
            'directory' => $allCheckpointsDirectory,
        ],
        'activeCheckpoint' => $activeCheckpoint,
        'kpis' => [
            'activeBadges' => $activeBadgesCount,
            'totalStaff' => count($crew),
            'tierCounts' => $tierCounts,
            'currentlyOnSite' => count($rollCallList),
            'venueCheckinsToday' => $venueCheckinsToday,
            'stockCheckinsToday' => $stockCheckinsToday,
            'totalGrantedToday' => $venueCheckinsToday + $stockCheckinsToday,
            'lateArrivalsToday' => $lateArrivalsToday,
            'deniedScansToday' => $deniedScansToday,
        ],
        'rollCallList' => $rollCallList,
        'crew' => $crew,
        'hourlyTraffic' => array_values($hourlyBuckets),
        'activityTimeline' => $activityTimeline,
        'myAttendanceLogs' => $myAttendanceLogs,
        'shiftRequests' => $shiftRequests,
        'pendingShiftRequestCount' => $pendingShiftRequestCount,
        'pendingLeaveRequestCount' => $pendingLeaveRequestCount,
        'defaultVerification' => $defaultVerification,
        'roles' => getRolesList($pdo, $crew),
        'departments' => getDepartmentsList($pdo, $crew),
        'navigationConfig' => getNavigationConfig($pdo),
        'overviewWidgetsConfig' => getOverviewWidgetsConfig($pdo),
        'standalonePortals' => getStandalonePortalsList($pdo, $canSeeTerminalPins),
    ];
}

function findCrewMemberByScanInput(array $crew, string $scanInput): ?array
{
    $needle = trim($scanInput);
    if ($needle === '') {
        return null;
    }
    $upper = strtoupper($needle);
    $lower = strtolower($needle);

    // 1. Exact badge_code, raw_badge_code, staff_code, rfid_uid, or numeric user_id
    foreach ($crew as $cm) {
        if (
            strtoupper($cm['badge_code']) === $upper ||
            strtoupper($cm['raw_badge_code']) === $upper ||
            strtoupper($cm['staff_code']) === $upper ||
            strtoupper($cm['rfid_uid']) === $upper ||
            (is_numeric($needle) && (int) $needle === (int) $cm['id'])
        ) {
            return $cm;
        }
    }

    // 2. Match trailing digits strictly on legacy REW-BADGE-XXXX / ABL-BDG-XXXX / ABL-XXX formats
    if (preg_match('/^(?:REW-BADGE|ABL-BDG|ABL)-(\d{1,5})$/', $upper, $m)) {
        $parsedId = (int) $m[1];
        foreach ($crew as $cm) {
            if ((int) $cm['id'] === $parsedId) {
                return $cm;
            }
        }
    }

    // 3. Exact or partial username / full_name match
    foreach ($crew as $cm) {
        if (strtolower($cm['username']) === $lower || strtolower($cm['full_name']) === $lower) {
            return $cm;
        }
    }
    foreach ($crew as $cm) {
        if (
            strpos(strtolower($cm['full_name']), $lower) !== false ||
            strpos(strtolower($cm['username']), $lower) !== false ||
            strpos(strtoupper($cm['badge_code']), $upper) !== false
        ) {
            return $cm;
        }
    }

    return null;
}

function resolveScanInputWithAntiShadowing(
    PDO $pdo,
    array $crew,
    array $activeCp,
    string $scanInput,
    string $scanMode,
    bool $visualConfirmed = false,
    bool $hasManualUserId = false,
    bool $hasSupervisorPin = false
): array {
    $cleanInput = trim($scanInput);
    $cpType = (string) ($activeCp['type'] ?? 'stock_warehouse');
    $cpId = (string) ($activeCp['raw_id'] ?? $activeCp['id'] ?? '1');
    $cpPolicy = strtolower((string) ($activeCp['checkin_policy'] ?? 'hybrid'));
    $reqVisual = ((int) ($activeCp['require_visual_match'] ?? 1) === 1);

    // 1. Dynamic Anti-Shadowing Pass QR (`ABPASS1.<uid>.<slice>.<nonce>.<sig>`)
    if (strpos($cleanInput, 'ABPASS1.') === 0) {
        $parsed = verifySignedDynamicPassToken($pdo, $cleanInput, 30);
        if (!$parsed || empty($parsed['valid'])) {
            return [
                'ok' => false,
                'allowed' => false,
                'error' => ($parsed['error'] ?? 'Invalid or expired Dynamic Pass QR.'),
                'reason' => 'Dynamic Pass QR rejected',
            ];
        }
        $targetUid = (int) $parsed['user_id'];
        $targetMember = null;
        foreach ($crew as $cm) {
            if ((int) $cm['id'] === $targetUid) {
                $targetMember = $cm;
                break;
            }
        }
        if (!$targetMember) {
            return [
                'ok' => false,
                'allowed' => false,
                'error' => 'Dynamic QR belongs to an unknown or inactive staff member.',
            ];
        }

        // If gate requires visual face-match confirmation before committing Check-In/Out
        if ($reqVisual && !$visualConfirmed && $scanMode !== 'verify_only') {
            $eval = evaluateCheckpointAccess($targetMember, $cpType, (int) ($activeCp['id'] ?? 1));
            $wouldAction = ($scanMode === 'check_in' || $scanMode === 'check_out')
                ? $scanMode
                : (($targetMember['daily_state'] ?? 'ready') === 'checked_in' ? 'check_out' : 'check_in');
            $preview = buildVerificationCardPayload($pdo, $targetMember, $cpType, (int) ($activeCp['id'] ?? 1), (string) ($activeCp['name'] ?? 'Gate'), [
                'allowed' => (bool) $eval['allowed'],
                'reason' => $eval['allowed']
                    ? 'Live 30s QR verified — confirm presenter face matches photo to complete ' . strtoupper(str_replace('_', ' ', $wouldAction))
                    : (string) $eval['reason'],
                'action' => $wouldAction,
            ]);
            $preview['visual_confirm_required'] = (bool) $eval['allowed'];
            $preview['pending_pass_token'] = $cleanInput;
            $preview['checkin_method'] = 'dynamic_pass_qr';
            return ['ok' => true, 'hold_preview' => $preview];
        }

        if ($scanMode !== 'verify_only') {
            $consumed = consumeQrNonce($pdo, (string) $parsed['nonce'], $targetUid, 'pass', $cpType, $cpId, 120);
            if (!$consumed) {
                return [
                    'ok' => false,
                    'allowed' => false,
                    'error' => 'Anti-shadowing lock: This 30-second Pass QR was already scanned. Ask the presenter to show their newly rotated QR.',
                    'reason' => 'Duplicate QR screenshot replay blocked',
                ];
            }
        }

        return [
            'ok' => true,
            'member' => $targetMember,
            'checkin_method' => 'dynamic_pass_qr',
        ];
    }

    // 2. Manual Name / Static Badge Lookup ("Enter Name + Click Checkin" or RFID/Barcode)
    $targetMember = findCrewMemberByScanInput($crew, $cleanInput);
    if (!$targetMember) {
        return [
            'ok' => false,
            'allowed' => false,
            'error' => "No staff badge or crew member matched '{$cleanInput}'. Try scanning a live QR, REW-BADGE-0006, or staff name.",
            'reason' => "Unrecognized Badge Code ({$cleanInput})",
        ];
    }

    $looksLikeBadge = (
        stripos($cleanInput, 'REW-BADGE-') === 0
        || stripos($cleanInput, 'RFID-') === 0
        || stripos($cleanInput, 'ABL-') === 0
        || (bool) preg_match('/^[A-Z]{2,16}-\d{1,6}(?:-\d{1,3})?$/i', $cleanInput)
    );
    $methodUsed = ($hasManualUserId || !$looksLikeBadge) ? 'manual_name' : 'badge_scan';

    if ($cpPolicy === 'qr_strict' && !$hasSupervisorPin && $scanMode !== 'verify_only') {
        return [
            'ok' => false,
            'allowed' => false,
            'error' => "Strict QR Policy active at {$activeCp['name']}: scan the live anti-shadowing QR or provide a Supervisor Override PIN for manual Name Check-In.",
            'reason' => 'Manual Name Check-In blocked under QR Strict policy',
        ];
    }

    return [
        'ok' => true,
        'member' => $targetMember,
        'checkin_method' => $methodUsed,
    ];
}

function loadFastActiveCheckpoint(PDO $pdo, string $reqCpType, int $reqCpId): array
{
    if ($reqCpType === 'event_venue') {
        $er = null;
        try {
            $st = $pdo->prepare("SELECT * FROM `events` WHERE `id` = ? OR (CASE WHEN `id` REGEXP '^[0-9]+$' THEN CAST(`id` AS UNSIGNED) ELSE 0 END) = ? LIMIT 1");
            $st->execute([(string) $reqCpId, $reqCpId]);
            $er = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$er) {
                $er = $pdo->query("SELECT * FROM `events` ORDER BY COALESCE(`start_date`, `date`) DESC, `id` DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        } catch (Throwable $e) {}
        if ($er) {
            $rawId = (string) ($er['id'] ?? $reqCpId);
            $numId = is_numeric($rawId) ? (int) $rawId : crc32($rawId);
            $title = (string) ($er['title'] ?? 'Production Event');
            $loc = (string) ($er['location'] ?? 'Kigali Convention Centre');
            $callTime = substr((string) ($er['call_time'] ?? '08:00'), 0, 5) ?: '08:00';
            $startDate = trim((string) ($er['start_date'] ?? $er['date'] ?? date('Y-m-d')));
            return [
                'id' => $numId,
                'raw_id' => $rawId,
                'type' => 'event_venue',
                'name' => $title . ($loc && stripos($title, $loc) === false ? ' — ' . $loc : ''),
                'title' => $title,
                'location' => $loc,
                'date' => $startDate,
                'start_date' => $startDate,
                'call_time' => $callTime,
                'geofence_radius_m' => (int) ($er['geofence_radius_m'] ?? 200),
                'checkin_policy' => (string) ($er['checkin_policy'] ?? 'hybrid'),
                'require_visual_match' => (int) ($er['require_visual_match'] ?? 1),
            ];
        }
    }

    $sr = null;
    try {
        $st = $pdo->prepare("SELECT * FROM `stock_locations` WHERE `id` = ? LIMIT 1");
        $st->execute([$reqCpId]);
        $sr = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$sr) {
            $sr = $pdo->query("SELECT * FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        }
    } catch (Throwable $e) {}

    $sid = (int) ($sr['id'] ?? $reqCpId ?: 1);
    return [
        'id' => $sid,
        'raw_id' => (string) $sid,
        'type' => 'stock_warehouse',
        'name' => (string) ($sr['name'] ?? 'Facility Gate'),
        'location' => (string) ($sr['location'] ?? 'Kigali Logistics Hub'),
        'call_time' => substr((string) ($sr['open_time'] ?? '08:00:00'), 0, 5) ?: '08:00',
        'geofence_radius_m' => (int) ($sr['geofence_radius_m'] ?? 200),
        'checkin_policy' => (string) ($sr['checkin_policy'] ?? 'hybrid'),
        'require_visual_match' => (int) ($sr['require_visual_match'] ?? 1),
    ];
}

function hydrateFastMemberAttendanceState(PDO $pdo, array $member): array
{
    $uid = (int) ($member['id'] ?? 0);
    $todayStr = date('Y-m-d');
    $yesterdayStr = date('Y-m-d', strtotime('-1 day'));

    $state = 'ready';
    $checkInFull = null;
    $checkOutFull = null;
    $punctCode = 'on_time';
    $punctLabel = 'READY';
    $lastCpType = null;
    $lastCpId = null;
    $lastCpName = null;

    if ($uid > 0) {
        try {
            $st = $pdo->prepare("
                SELECT `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `punctuality_status`, `scanned_at`
                FROM `attendance_logs`
                WHERE `user_id` = ? AND `scanned_at` >= ?
                ORDER BY `scanned_at` ASC, `id` ASC
            ");
            $st->execute([$uid, $yesterdayStr . ' 00:00:00']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            // Track latest prior-day active overnight shift, then replay today's logs
            $prevRows = [];
            $todayRows = [];
            foreach ($rows as $r) {
                if (substr((string) ($r['scanned_at'] ?? ''), 0, 10) === $todayStr) {
                    $todayRows[] = $r;
                } else {
                    $prevRows[] = $r;
                }
            }
            foreach ($prevRows as $r) {
                if (($r['access_status'] ?? '') !== 'granted') continue;
                $act = (string) ($r['scan_action'] ?? '');
                $ts = strtotime((string) ($r['scanned_at'] ?? '')) ?: time();
                if ($act === 'check_in') {
                    $state = 'checked_in';
                    $checkInFull = date('M j, h:i:s A', $ts);
                    $checkOutFull = null;
                    $punctCode = strtolower((string) ($r['punctuality_status'] ?? 'on_time'));
                    $punctLabel = 'NIGHT SHIFT ACTIVE';
                    $lastCpType = (string) ($r['checkpoint_type'] ?? '');
                    $lastCpId = (int) ($r['checkpoint_id'] ?? 0);
                    $lastCpName = (string) ($r['checkpoint_name'] ?? '');
                } elseif ($act === 'check_out') {
                    $state = 'ready';
                    $checkInFull = null;
                    $checkOutFull = null;
                    $punctLabel = 'READY';
                }
            }
            foreach ($todayRows as $r) {
                if (($r['access_status'] ?? '') !== 'granted') continue;
                $act = (string) ($r['scan_action'] ?? '');
                $ts = strtotime((string) ($r['scanned_at'] ?? '')) ?: time();
                $p = strtolower((string) ($r['punctuality_status'] ?? 'on_time'));
                if ($act === 'check_in') {
                    $state = 'checked_in';
                    $checkInFull = date('h:i:s A', $ts);
                    $checkOutFull = null;
                    $punctCode = $p;
                    $punctLabel = $p === 'late' ? 'LATE CALL-TIME' : ($p === 'early' ? 'EARLY ARRIVAL' : 'ON TIME');
                    $lastCpType = (string) ($r['checkpoint_type'] ?? '');
                    $lastCpId = (int) ($r['checkpoint_id'] ?? 0);
                    $lastCpName = (string) ($r['checkpoint_name'] ?? '');
                } elseif ($act === 'check_out') {
                    $state = 'checked_out';
                    $checkOutFull = date('h:i:s A', $ts);
                    $lastCpType = (string) ($r['checkpoint_type'] ?? '');
                    $lastCpId = (int) ($r['checkpoint_id'] ?? 0);
                    $lastCpName = (string) ($r['checkpoint_name'] ?? '');
                }
            }
        } catch (Throwable $e) {}
    }

    $member['profile_image_url'] = resolveProfileImageUrl($member['_raw_profile_image'] ?? null);
    unset($member['_raw_profile_image']);
    $member['daily_state'] = $state;
    $member['check_in_full'] = $checkInFull;
    $member['check_out_full'] = $checkOutFull;
    $member['punctuality_code'] = $punctCode;
    $member['punctuality'] = $punctLabel;
    $member['last_checkpoint_type'] = $lastCpType;
    $member['last_checkpoint_id'] = $lastCpId;
    $member['last_checkpoint_name'] = $lastCpName;
    return $member;
}

function loadFastCrewPoolForScan(PDO $pdo, string $lookupKey): array
{
    $sql = "
        SELECT
            u.`id`, u.`username`, u.`full_name`, u.`phone`, u.`role`, u.`department`, u.`profile_image`, u.`is_active`,
            ub.`badge_code` AS `raw_badge_code`, ub.`rfid_uid`, ub.`clearance_level`,
            ub.`stock_access_mode`, ub.`allowed_stock_ids`, ub.`venue_access_mode`, ub.`allowed_event_ids`, ub.`badge_status`
        FROM `users` u
        LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
        ORDER BY u.`id` ASC
    ";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $crew = [];
    foreach ($rows as $ur) {
        $uid = (int) $ur['id'];
        $fullName = trim((string) ($ur['full_name'] ?: $ur['username']));
        $username = (string) ($ur['username'] ?? ('user' . $uid));
        $role = strtolower(trim((string) ($ur['role'] ?? 'technician')));
        $dept = trim((string) ($ur['department'] ?: 'Production'));
        $tier = normalizeClearanceTier((string) ($ur['clearance_level'] ?? ''), $role);
        $rewBadge = formatRewBadgeCode($uid, $ur['raw_badge_code'] ?? null);
        $crew[] = [
            'id' => $uid,
            'username' => $username,
            'full_name' => $fullName,
            'phone' => (string) ($ur['phone'] ?: '+250 788 100 ' . str_pad((string) $uid, 3, '0', STR_PAD_LEFT)),
            'role' => $role,
            'role_display' => formatRoleDisplay($role),
            'department' => $dept,
            '_raw_profile_image' => $ur['profile_image'] ?? null,
            'profile_image_url' => null,
            'initials' => computeInitials($fullName),
            'badge_code' => $rewBadge,
            'raw_badge_code' => (string) ($ur['raw_badge_code'] ?: $rewBadge),
            'staff_code' => formatStaffCode($uid),
            'rfid_uid' => (string) ($ur['rfid_uid'] ?: ('RFID-88' . str_pad((string) $uid, 2, '0', STR_PAD_LEFT))),
            'badge_status' => strtolower(trim((string) ($ur['badge_status'] ?? 'active'))),
            'clearance_level' => $tier['key'],
            'clearance_code' => $tier['code'],
            'clearance_title' => $tier['title'],
            'clearance_short' => $tier['short'],
            'clearance_color' => $tier['color'],
            'stock_access_mode' => (string) ($ur['stock_access_mode'] ?? ''),
            'allowed_stock_ids' => $ur['allowed_stock_ids'] ?? null,
            'venue_access_mode' => (string) ($ur['venue_access_mode'] ?? 'all'),
            'allowed_event_ids' => $ur['allowed_event_ids'] ?? null,
            'is_active' => (int) ($ur['is_active'] ?? 1),
            'daily_state' => 'ready',
            'check_in_full' => null,
            'check_out_full' => null,
            'punctuality_code' => 'on_time',
            'punctuality' => 'READY',
            'last_checkpoint_type' => null,
            'last_checkpoint_id' => null,
            'last_checkpoint_name' => null,
        ];
    }

    // Hydrate live attendance state + profile photo ONLY for the single matched crew member
    $clean = trim($lookupKey);
    $targetIdx = null;
    if (strpos($clean, 'ABPASS1.') === 0) {
        $parts = explode('.', $clean);
        $dynUid = isset($parts[1]) ? (int) $parts[1] : 0;
        if ($dynUid > 0) {
            foreach ($crew as $i => $cm) {
                if ((int) $cm['id'] === $dynUid) {
                    $targetIdx = $i;
                    break;
                }
            }
        }
    } else {
        $matched = findCrewMemberByScanInput($crew, $clean);
        if ($matched) {
            $mUid = (int) $matched['id'];
            foreach ($crew as $i => $cm) {
                if ((int) $cm['id'] === $mUid) {
                    $targetIdx = $i;
                    break;
                }
            }
        }
    }
    if ($targetIdx !== null) {
        $crew[$targetIdx] = hydrateFastMemberAttendanceState($pdo, $crew[$targetIdx]);
    }
    return $crew;
}

function executeGateScan(
    PDO $pdo,
    string $activeDb,
    array $activeCp,
    array $targetMember,
    string $scanMode = 'auto',
    int $scannedBy = 0,
    ?int $effectiveTs = null,
    bool $isOfflineSync = false,
    array $auditMeta = []
): array {
    $effectiveTs = $effectiveTs ?? time();
    $effectiveScannedAtSql = date('Y-m-d H:i:s', $effectiveTs);
    $effectiveDateStr = date('Y-m-d', $effectiveTs);
    $checkinMethod = trim((string) ($auditMeta['checkin_method'] ?? ($isOfflineSync ? 'offline_operator_visual' : 'badge_scan')));
    $verifiedLat = isset($auditMeta['verified_lat']) && $auditMeta['verified_lat'] !== null ? (float) $auditMeta['verified_lat'] : null;
    $verifiedLng = isset($auditMeta['verified_lng']) && $auditMeta['verified_lng'] !== null ? (float) $auditMeta['verified_lng'] : null;
    $distanceM = isset($auditMeta['distance_m']) && $auditMeta['distance_m'] !== null ? (int) $auditMeta['distance_m'] : null;
    $deviceId = isset($auditMeta['device_id']) && $auditMeta['device_id'] !== null ? (int) $auditMeta['device_id'] : null;

    $cpType = (string) ($activeCp['type'] ?? 'stock_warehouse');
    $cpId = (int) ($activeCp['id'] ?? 1);
    $cpName = (string) ($activeCp['name'] ?? 'Facility Gate');
    $callTime = (string) ($activeCp['call_time'] ?? '08:00');

    $eval = evaluateCheckpointAccess($targetMember, $cpType, $cpId);
    $allowed = (bool) $eval['allowed'];
    $reason = (string) $eval['reason'];

    $isCrossFacilityTransfer = false;
    $prevFacilityName = null;

    if (!$allowed) {
        $resolvedAction = 'access_verify';
        $accessStatus = 'denied';
        $denialReason = $reason;
    } else {
        $accessStatus = 'granted';
        $denialReason = null;

        $isCurrentlyCheckedIn = ($targetMember['daily_state'] === 'checked_in');
        $prevCpType = (string) ($targetMember['last_checkpoint_type'] ?? '');
        $prevCpId = (int) ($targetMember['last_checkpoint_id'] ?? 0);
        $prevCpName = (string) ($targetMember['last_checkpoint_name'] ?? '');

        $isCrossFacilityTransfer = $isCurrentlyCheckedIn && (
            ($prevCpType !== '' && $prevCpType !== $cpType) ||
            ($prevCpId > 0 && $prevCpId !== $cpId)
        );

        if ($scanMode === 'check_out' && !$isCurrentlyCheckedIn) {
            return [
                'ok' => false,
                'allowed' => false,
                'error' => "{$targetMember['full_name']} is already checked out (not currently checked in).",
            ];
        }
        if ($scanMode === 'check_in' && $isCurrentlyCheckedIn && !$isCrossFacilityTransfer) {
            return [
                'ok' => false,
                'allowed' => false,
                'error' => "{$targetMember['full_name']} is already checked in at {$cpName}.",
            ];
        }

        if ($scanMode !== 'verify_only') {
            $recentStmt = $pdo->prepare("
                SELECT `scan_action`, `punctuality_status`, `notes`, `scanned_at`
                FROM `attendance_logs`
                WHERE `user_id` = ? AND `checkpoint_type` = ? AND `checkpoint_id` = ?
                  AND `access_status` = 'granted'
                  AND `scan_action` IN ('check_in', 'check_out')
                  AND ABS(TIMESTAMPDIFF(SECOND, `scanned_at`, ?)) <= 5
                ORDER BY `id` DESC
                LIMIT 1
            ");
            $recentStmt->execute([(int) $targetMember['id'], $cpType, $cpId, $effectiveScannedAtSql]);
            $recentScan = $recentStmt->fetch(PDO::FETCH_ASSOC);
            if ($recentScan) {
                $recentAction = (string) $recentScan['scan_action'];
                $fastMode = !empty($auditMeta['fast_mode']);
                $verification = buildVerificationCardPayload(
                    $pdo,
                    $targetMember,
                    $cpType,
                    $cpId,
                    $cpName,
                    [
                        'allowed' => true,
                        'reason' => ($recentAction === 'check_out' ? 'Already checked out' : 'Already checked in') . " at {$cpName} (recent scan preserved)",
                        'action' => $recentAction,
                        'punctuality' => (string) ($recentScan['punctuality_status'] ?? 'on_time'),
                        'punctuality_label' => $recentAction === 'check_out' ? 'SHIFT CHECK-OUT' : ($targetMember['punctuality'] ?? 'ON TIME'),
                        'call_time' => $callTime,
                        'scanned_at' => date('H:i:s', strtotime((string) $recentScan['scanned_at']) ?: $effectiveTs),
                        'check_in_time' => $targetMember['check_in_full'] ?? null,
                        'check_out_time' => $targetMember['check_out_full'] ?? null,
                    ]
                );
                $verification['duplicate_prevented'] = true;
                if ($fastMode) {
                    $verification['fast_scan'] = true;
                } else {
                    $verification['bootstrap'] = buildFullPayload($pdo, $activeDb, $cpType, $cpId);
                }
                return $verification;
            }
        }

        if ($isCrossFacilityTransfer) {
            $prevFacilityName = $prevCpName ?: ($prevCpType === 'stock_warehouse' ? 'Ndera Warehouse' : 'Kigali Convention Centre');
            $transitOutNotes = "Transit departure → Transferred to {$cpName}";

            $transitOutStmt = $pdo->prepare("
                INSERT INTO `attendance_logs`
                  (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `notes`, `scanned_at`)
                VALUES (?, ?, ?, ?, ?, 'check_out', 'granted', NULL, 'on_time', ?, ?, ?)
            ");
            $transitOutStmt->execute([
                (int) $targetMember['id'],
                (string) $targetMember['badge_code'],
                $prevCpType ?: ($cpType === 'event_venue' ? 'stock_warehouse' : 'event_venue'),
                $prevCpId ?: 1,
                $prevFacilityName,
                $scannedBy,
                $transitOutNotes,
                $effectiveScannedAtSql,
            ]);

            $resolvedAction = 'check_in';
            $reason = "Authorized for {$cpName} — Arrived on site from {$prevFacilityName}";
        } elseif ($scanMode === 'verify_only') {
            $resolvedAction = 'access_verify';
        } elseif ($scanMode === 'check_in') {
            $resolvedAction = 'check_in';
        } elseif ($scanMode === 'check_out') {
            $resolvedAction = 'check_out';
        } else {
            $resolvedAction = $isCurrentlyCheckedIn ? 'check_out' : 'check_in';
        }
    }

    $scheduledTs = strtotime($effectiveDateStr . ' ' . $callTime . ':00') ?: strtotime($effectiveDateStr . ' 08:00:00');
    if (!$allowed) {
        $punctuality = 'n/a';
        $punctualityLabel = 'ACCESS RESTRICTED';
    } elseif ($resolvedAction === 'check_out') {
        $punctuality = 'on_time';
        $punctualityLabel = 'SHIFT CHECK-OUT';
    } else {
        $diffMinutes = ($effectiveTs - $scheduledTs) / 60;
        if ($diffMinutes < -10) {
            $punctuality = 'early';
            $punctualityLabel = 'EARLY ARRIVAL';
        } elseif ($diffMinutes <= 15) {
            $punctuality = 'on_time';
            $punctualityLabel = 'ON TIME';
        } else {
            $punctuality = 'late';
            $punctualityLabel = 'LATE CALL-TIME';
        }
    }

    $noteText = $allowed
        ? ($isCrossFacilityTransfer
            ? "Arrived on site from {$prevFacilityName}"
            : ($resolvedAction === 'check_out'
                ? "Gate Check-Out recorded at {$cpName}"
                : ($resolvedAction === 'access_verify'
                    ? "Clearance verified at {$cpName}"
                    : "Gate Check-In recorded at {$cpName}")))
        : "Denied at {$cpName}: {$reason}";
    if ($isOfflineSync) {
        $noteText .= ' [Synced Offline]';
    }

    $insStmt = $pdo->prepare("
        INSERT INTO `attendance_logs`
          (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `verified_lat`, `verified_lng`, `distance_m`, `device_id`, `notes`, `scanned_at`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $insStmt->execute([
        (int) $targetMember['id'],
        (string) $targetMember['badge_code'],
        $cpType,
        $cpId,
        $cpName,
        $resolvedAction,
        $accessStatus,
        $denialReason,
        $punctuality,
        $scannedBy,
        $checkinMethod,
        $verifiedLat,
        $verifiedLng,
        $distanceM,
        $deviceId,
        $noteText,
        $effectiveScannedAtSql,
    ]);

    $fastMode = !empty($auditMeta['fast_mode']);
    if ($fastMode) {
        $updatedMember = $targetMember;
        if ($allowed) {
            if ($resolvedAction === 'check_in') {
                $updatedMember['daily_state'] = 'checked_in';
                $updatedMember['check_in_full'] = date('h:i:s A', $effectiveTs);
                $updatedMember['check_out_full'] = null;
                $updatedMember['punctuality_code'] = $punctuality;
                $updatedMember['punctuality'] = $punctualityLabel;
                $updatedMember['last_checkpoint_type'] = $cpType;
                $updatedMember['last_checkpoint_id'] = $cpId;
                $updatedMember['last_checkpoint_name'] = $cpName;
            } elseif ($resolvedAction === 'check_out') {
                $updatedMember['daily_state'] = 'checked_out';
                $updatedMember['check_out_full'] = date('h:i:s A', $effectiveTs);
                $updatedMember['last_checkpoint_type'] = $cpType;
                $updatedMember['last_checkpoint_id'] = $cpId;
                $updatedMember['last_checkpoint_name'] = $cpName;
            }
        }
        $verification = buildVerificationCardPayload(
            $pdo,
            $updatedMember,
            $cpType,
            $cpId,
            $cpName,
            [
                'allowed' => $allowed,
                'reason' => $reason,
                'action' => $resolvedAction,
                'punctuality' => $punctuality,
                'punctuality_label' => $punctualityLabel,
                'call_time' => $callTime,
                'scanned_at' => date('H:i:s', $effectiveTs),
                'is_transit_transfer' => $isCrossFacilityTransfer,
                'transit_from' => $isCrossFacilityTransfer ? $prevFacilityName : null,
                'transit_to' => $isCrossFacilityTransfer ? $cpName : null,
                'check_in_time' => $updatedMember['check_in_full'] ?? ($resolvedAction === 'check_in' ? date('h:i:s A', $effectiveTs) : null),
                'check_out_time' => $updatedMember['check_out_full'] ?? ($resolvedAction === 'check_out' ? date('h:i:s A', $effectiveTs) : null),
            ]
        );
        $verification['fast_scan'] = true;
        return $verification;
    }

    $updatedPayload = buildFullPayload($pdo, $activeDb, $cpType, $cpId);
    $updatedMember = findCrewMemberByScanInput($updatedPayload['crew'], (string) $targetMember['id']) ?? $targetMember;

    $verification = buildVerificationCardPayload(
        $pdo,
        $updatedMember,
        $cpType,
        $cpId,
        $cpName,
        [
            'allowed' => $allowed,
            'reason' => $reason,
            'action' => $resolvedAction,
            'punctuality' => $punctuality,
            'punctuality_label' => $punctualityLabel,
            'call_time' => $callTime,
            'scanned_at' => date('H:i:s', $effectiveTs),
            'is_transit_transfer' => $isCrossFacilityTransfer,
            'transit_from' => $isCrossFacilityTransfer ? $prevFacilityName : null,
            'transit_to' => $isCrossFacilityTransfer ? $cpName : null,
            'check_in_time' => $updatedMember['check_in_full'] ?? ($resolvedAction === 'check_in' ? date('h:i:s A', $effectiveTs) : null),
            'check_out_time' => $updatedMember['check_out_full'] ?? ($resolvedAction === 'check_out' ? date('h:i:s A', $effectiveTs) : null),
        ]
    );

    $verification['bootstrap'] = $updatedPayload;
    return $verification;
}

function buildStandaloneGateFeedPayload(array $fullPayload, array $whRow): array
{
    $wid = (int) ($whRow['id'] ?? 1);
    $gateMeta = null;
    foreach (($fullPayload['checkpoints']['stock_warehouses'] ?? []) as $sw) {
        if ((int) ($sw['id'] ?? 0) === $wid) {
            $gateMeta = $sw;
            break;
        }
    }
    if (!$gateMeta) {
        $gateMeta = [
            'id' => $wid,
            'type' => 'stock_warehouse',
            'name' => (string) ($whRow['name'] ?? 'Facility Gate'),
            'code' => (string) ($whRow['code'] ?? 'STK'),
            'location' => (string) ($whRow['location'] ?? 'Kigali'),
            'open_time' => substr((string) ($whRow['open_time'] ?? '08:00:00'), 0, 5),
            'close_time' => substr((string) ($whRow['close_time'] ?? '18:00:00'), 0, 5),
            'call_time' => substr((string) ($whRow['open_time'] ?? '08:00:00'), 0, 5),
            'controller_name' => (string) ($whRow['controller_name'] ?? ''),
            'geofence_radius_m' => (int) ($whRow['geofence_radius_m'] ?? 200),
            'checkin_policy' => (string) ($whRow['checkin_policy'] ?? 'hybrid'),
            'require_visual_match' => (int) ($whRow['require_visual_match'] ?? 1),
            'on_site_now' => 0,
            'checked_in_today' => 0,
            'denied_today' => 0,
        ];
    }
    unset($gateMeta['terminal_pin']);

    $crew = [];
    foreach (($fullPayload['crew'] ?? []) as $c) {
        if ((int) ($c['is_active'] ?? 1) === 0) {
            continue;
        }
        $crew[] = [
            'id' => (int) ($c['id'] ?? 0),
            'full_name' => (string) ($c['full_name'] ?? ''),
            'username' => (string) ($c['username'] ?? ''),
            'role' => (string) ($c['role'] ?? 'user'),
            'role_display' => (string) ($c['role_display'] ?? ''),
            'department' => (string) ($c['department'] ?? ''),
            'phone' => (string) ($c['phone'] ?? ''),
            'initials' => (string) ($c['initials'] ?? 'U'),
            'profile_image_url' => $c['profile_image_url'] ?? null,
            'badge_code' => (string) ($c['badge_code'] ?? ''),
            'rfid_uid' => (string) ($c['rfid_uid'] ?? ''),
            'clearance_code' => (string) ($c['clearance_code'] ?? 'L1'),
            'clearance_color' => (string) ($c['clearance_color'] ?? '#64748b'),
            'badge_status' => (string) ($c['badge_status'] ?? 'active'),
            'stock_authorized' => (bool) ($c['stock_authorized'] ?? false),
            'checkpoint_authorized' => (bool) ($c['checkpoint_authorized'] ?? false),
            'checkpoint_auth_reason' => (string) ($c['checkpoint_auth_reason'] ?? ''),
            'daily_state' => (string) ($c['daily_state'] ?? 'ready'),
            'check_in_time' => $c['check_in_time'] ?? null,
            'check_out_time' => $c['check_out_time'] ?? null,
            'last_checkpoint_type' => $c['last_checkpoint_type'] ?? null,
            'last_checkpoint_id' => $c['last_checkpoint_id'] ?? null,
            'last_checkpoint_name' => $c['last_checkpoint_name'] ?? null,
            'trusted_device_count' => (int) ($c['trusted_device_count'] ?? 0),
            'punctuality' => (string) ($c['punctuality'] ?? 'READY'),
        ];
    }

    $recentLogs = [];
    foreach (($fullPayload['activityTimeline'] ?? []) as $tl) {
        if (($tl['checkpoint_type'] ?? '') === 'stock_warehouse' && (int) ($tl['checkpoint_id'] ?? 0) === $wid) {
            $recentLogs[] = [
                'id' => (int) ($tl['id'] ?? 0),
                'full_name' => (string) ($tl['full_name'] ?? ''),
                'badge_code' => (string) ($tl['badge_code'] ?? ''),
                'clearance_code' => (string) ($tl['clearance_code'] ?? ''),
                'action_title' => (string) ($tl['action_title'] ?? ''),
                'access_status' => (string) ($tl['access_status'] ?? 'granted'),
                'formatted_time' => (string) ($tl['formatted_time'] ?? ''),
            ];
            if (count($recentLogs) >= 8) break;
        }
    }

    return [
        'ok' => true,
        'authorized' => true,
        'generated_at' => date('h:i:s A'),
        'gate' => $gateMeta,
        'crew' => $crew,
        'recentLogs' => $recentLogs,
    ];
}

function buildStandaloneEventGateFeedPayload(array $fullPayload, array $evRow): array
{
    $rawId = (string) ($evRow['id'] ?? '');
    $numId = is_numeric($rawId) ? (int) $rawId : crc32($rawId);
    $gateMeta = null;
    foreach (($fullPayload['checkpoints']['event_venues'] ?? []) as $ev) {
        if ((string) ($ev['raw_id'] ?? '') === $rawId || (int) ($ev['id'] ?? 0) === $numId) {
            $gateMeta = $ev;
            break;
        }
    }
    if (!$gateMeta) {
        $gateMeta = [
            'id' => $numId,
            'raw_id' => $rawId,
            'type' => 'event_venue',
            'name' => (string) ($evRow['title'] ?? 'Event Venue'),
            'code' => 'EVT-' . $rawId,
            'location' => (string) ($evRow['location'] ?? 'Kigali'),
            'call_time' => substr((string) ($evRow['call_time'] ?? '08:00'), 0, 5),
            'geofence_radius_m' => (int) ($evRow['geofence_radius_m'] ?? 200),
            'checkin_policy' => (string) ($evRow['checkin_policy'] ?? 'hybrid'),
            'require_visual_match' => (int) ($evRow['require_visual_match'] ?? 1),
            'on_site_now' => 0,
            'checked_in_today' => 0,
            'denied_today' => 0,
        ];
    }
    unset($gateMeta['terminal_pin']);

    $crew = [];
    foreach (($fullPayload['crew'] ?? []) as $c) {
        if ((int) ($c['is_active'] ?? 1) === 0) {
            continue;
        }
        $crew[] = [
            'id' => (int) ($c['id'] ?? 0),
            'full_name' => (string) ($c['full_name'] ?? ''),
            'username' => (string) ($c['username'] ?? ''),
            'role' => (string) ($c['role'] ?? 'user'),
            'role_display' => (string) ($c['role_display'] ?? ''),
            'department' => (string) ($c['department'] ?? ''),
            'phone' => (string) ($c['phone'] ?? ''),
            'initials' => (string) ($c['initials'] ?? 'U'),
            'profile_image_url' => $c['profile_image_url'] ?? null,
            'badge_code' => (string) ($c['badge_code'] ?? ''),
            'rfid_uid' => (string) ($c['rfid_uid'] ?? ''),
            'clearance_code' => (string) ($c['clearance_code'] ?? 'L1'),
            'clearance_color' => (string) ($c['clearance_color'] ?? '#64748b'),
            'badge_status' => (string) ($c['badge_status'] ?? 'active'),
            'stock_authorized' => (bool) ($c['stock_authorized'] ?? false),
            'checkpoint_authorized' => (bool) ($c['checkpoint_authorized'] ?? false),
            'checkpoint_auth_reason' => (string) ($c['checkpoint_auth_reason'] ?? ''),
            'daily_state' => (string) ($c['daily_state'] ?? 'ready'),
            'check_in_time' => $c['check_in_time'] ?? null,
            'check_out_time' => $c['check_out_time'] ?? null,
            'last_checkpoint_type' => $c['last_checkpoint_type'] ?? null,
            'last_checkpoint_id' => $c['last_checkpoint_id'] ?? null,
            'last_checkpoint_name' => $c['last_checkpoint_name'] ?? null,
            'trusted_device_count' => (int) ($c['trusted_device_count'] ?? 0),
            'punctuality' => (string) ($c['punctuality'] ?? 'READY'),
        ];
    }

    $recentLogs = [];
    foreach (($fullPayload['activityTimeline'] ?? []) as $tl) {
        if (($tl['checkpoint_type'] ?? '') === 'event_venue' && ((int) ($tl['checkpoint_id'] ?? 0) === $numId || (string) ($tl['checkpoint_id'] ?? '') === $rawId)) {
            $recentLogs[] = [
                'id' => (int) ($tl['id'] ?? 0),
                'full_name' => (string) ($tl['full_name'] ?? ''),
                'badge_code' => (string) ($tl['badge_code'] ?? ''),
                'clearance_code' => (string) ($tl['clearance_code'] ?? ''),
                'action_title' => (string) ($tl['action_title'] ?? ''),
                'access_status' => (string) ($tl['access_status'] ?? 'granted'),
                'formatted_time' => (string) ($tl['formatted_time'] ?? ''),
            ];
            if (count($recentLogs) >= 8) break;
        }
    }

    return [
        'ok' => true,
        'authorized' => true,
        'generated_at' => date('h:i:s A'),
        'gate' => $gateMeta,
        'crew' => $crew,
        'recentLogs' => $recentLogs,
    ];
}

try {
    $activeDb = '';
    $pdo = getDbConnection($activeDb);

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $rawBody = file_get_contents('php://input');
    $jsonBody = ($rawBody !== false && $rawBody !== '') ? json_decode($rawBody, true) : [];
    if (!is_array($jsonBody)) {
        $jsonBody = [];
    }

    $action = (string) ($_GET['action'] ?? $_POST['action'] ?? $_POST['ajax_action'] ?? $jsonBody['action'] ?? $jsonBody['ajax_action'] ?? 'bootstrap');
    $reqCpType = (string) ($_GET['checkpoint_type'] ?? $_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'stock_warehouse');
    $reqCpId = (int) ($_GET['checkpoint_id'] ?? $_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? 1);

    // P0 Security Gate: Require active authenticated session for all protected endpoints
    $publicActions = [
        'login',
        'logout',
        'auth_status',
        'get_current_user',
        'onsite_portal_login',
        'onsite_portal_logout',
        'onsite_public_feed',
        'standalone_gate_unlock',
        'standalone_gate_lock',
        'standalone_gate_feed',
        'standalone_gate_scan',
        'issue_venue_checkin_qr',
        'get_venue_checkin_info',
        'redeem_venue_checkin_qr',
        'get_relief_token_info',
        'redeem_relief_qr',
        'get_network_links_config',
    ];
    if (!in_array($action, $publicActions, true) && empty($_SESSION['auth_user_id'])) {
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'authenticated' => false,
            'error' => 'Authentication required. Please sign in.',
        ]);
        exit;
    }

    // CSRF validation on authenticated mutating POST requests
    if (
        strtoupper((string) $method) === 'POST'
        && !empty($_SESSION['auth_user_id'])
        && !in_array($action, ['login', 'logout', 'onsite_portal_login', 'onsite_portal_logout', 'standalone_gate_unlock', 'standalone_gate_lock'], true)
        && !validateCsrfForAuthenticatedPost($jsonBody)
    ) {
        http_response_code(403);
        echo json_encode([
            'ok' => false,
            'error' => 'Invalid or expired security token. Refresh the page and try again.',
        ]);
        exit;
    }

    // Release PHP exclusive session file lock immediately for all actions that do not write to $_SESSION,
    // preventing background polling from blocking user saves/toggles.
    $sessionWriteActions = [
        'login',
        'register',
        'logout',
        'switch_user',
        'onsite_portal_login',
        'onsite_portal_logout',
        'standalone_gate_unlock',
        'standalone_gate_lock',
        'redeem_relief_qr',
        'redeem_venue_checkin_qr',
    ];
    if (!in_array($action, $sessionWriteActions, true) && session_status() === PHP_SESSION_ACTIVE) {
        if (function_exists('getSessionCsrfToken') && (
            !empty($_SESSION['auth_user_id'])
            || !empty($_SESSION['standalone_gate_auth'])
            || !empty($_SESSION['standalone_event_gate_auth'])
            || in_array($action, ['bootstrap', 'auth_status', 'standalone_gate_feed', 'standalone_gate_scan', 'issue_venue_checkin_qr', 'get_venue_checkin_info', 'get_relief_token_info', 'get_network_links_config'], true)
        )) {
            getSessionCsrfToken();
        }
        @session_write_close();
    }

    // Global server-side read-only enforcement for CTO / Executive View accounts
    if (!in_array($action, ['login', 'logout', 'onsite_portal_login', 'onsite_portal_logout', 'onsite_public_feed', 'standalone_gate_unlock', 'standalone_gate_lock', 'standalone_gate_feed', 'standalone_gate_scan'], true)) {
        $execCaller = getCallerUser($pdo);
        if (isCallerExecutiveViewer($execCaller)) {
            $execAllowedActions = [
                'bootstrap',
                'sync_db',
                'auth_status',
                'get_current_user',
                'attendance_report',
                'dashboard_reports',
                'workforce_analytics_summary',
                'event_wrapup_report',
                'all_events_wrapup_report',
                'list_leave_requests',
                'save_leave_request',
                'update_leave_request_status',
                'get_roles',
                'get_departments',
                'get_navigation',
                'get_overview_widgets',
                'get_branding_config',
                'get_hero_banner_config',
                'list_branding_fonts',
                'list_login_themes',
                'get_network_links_config',
                'get_onsite_share_config',
                'get_clearance_tier',
                'get_dynamic_pass_qr',
                'mark_notifications_read',
                'change_own_password',
                'totp_status',
                'totp_setup',
                'totp_verify_enable',
                'totp_disable',
                'rebind_trusted_device_totp',
            ];
            if (!in_array($action, $execAllowedActions, true)) {
                http_response_code(403);
                echo json_encode([
                    'ok' => false,
                    'error' => 'Permission denied: CTO / Executive View accounts have strictly read-only oversight access.',
                ]);
                exit;
            }
        }
    }

    if ($action === 'bootstrap') {
        echo json_encode(buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId));
        exit;
    }

    if ($action === 'onsite_portal_login') {
        $cfg = ensureOnsiteShareSettings($pdo);
        if (!$cfg['enabled']) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'error' => 'The shared Technician On-Site link is currently disabled by an Administrator.',
            ]);
            exit;
        }
        $clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $rateKey = 'onsite_portal:' . sha1(strtolower($clientIp));
        $rateCheck = checkSecurityRateLimit($pdo, $rateKey, 5, 600);
        if (!$rateCheck['allowed']) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'error' => "Too many failed attempts. Please wait {$rateCheck['retry_after']}s and try again.",
            ]);
            exit;
        }

        $password = (string) ($_POST['password'] ?? $jsonBody['password'] ?? '');
        if ($password === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Please enter the shared technician access password.']);
            exit;
        }
        if ($cfg['password_hash'] === '' || !password_verify($password, $cfg['password_hash'])) {
            recordFailedRateLimit($pdo, $rateKey, 5, 600, 60);
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Incorrect shared technician password.']);
            exit;
        }

        clearSecurityRateLimit($pdo, $rateKey);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['onsite_viewer_authorized'] = true;
        $_SESSION['onsite_viewer_ver'] = (int) $cfg['session_ver'];
        echo json_encode(['ok' => true, 'authorized' => true]);
        exit;
    }

    if ($action === 'onsite_portal_logout') {
        unset($_SESSION['onsite_viewer_authorized'], $_SESSION['onsite_viewer_ver']);
        echo json_encode(['ok' => true, 'authorized' => false]);
        exit;
    }

    if ($action === 'onsite_public_feed') {
        $cfg = ensureOnsiteShareSettings($pdo);
        $portalCfg = resolveStandalonePortalConfig($pdo, 'onsite');
        $hasSharedViewer = isOnsiteViewerSessionAuthorized($pdo);
        $hasOperatorSession = !empty($_SESSION['auth_user_id']);
        if (!$hasSharedViewer && !$hasOperatorSession) {
            http_response_code(401);
            echo json_encode([
                'ok' => false,
                'authorized' => false,
                'enabled' => (bool) $cfg['enabled'],
                'error' => 'Technician access password required to view who is on site.',
            ]);
            exit;
        }
        $portalExpired = ($portalCfg && !empty($portalCfg['expires_at']) && strtotime((string) $portalCfg['expires_at']) < time());
        $portalDisabled = ($portalCfg && (int) ($portalCfg['is_active'] ?? 1) === 0);
        if (($hasSharedViewer && !$cfg['enabled'] && !$hasOperatorSession) || (($portalExpired || $portalDisabled) && !$hasOperatorSession)) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'authorized' => false,
                'enabled' => false,
                'expired' => $portalExpired,
                'error' => $portalExpired
                    ? ('This shared link expired on ' . $portalCfg['expires_at'] . '. Contact an Administrator to extend access.')
                    : 'Shared link has been disabled by Administrator.',
            ]);
            exit;
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $rc = $full['rollCallList'] ?? [];
        if ($portalCfg && (int) ($portalCfg['mask_phones'] ?? 0) === 1) {
            foreach ($rc as &$rcItem) {
                if (!empty($rcItem['phone'])) {
                    $rcItem['phone'] = maskPhoneNumber((string) $rcItem['phone']);
                }
            }
            unset($rcItem);
        }
        $cpSummaries = [];
        foreach (($full['checkpoints']['directory'] ?? []) as $cp) {
            $cpSummaries[] = [
                'type' => (string) ($cp['type'] ?? 'event_venue'),
                'id' => (int) ($cp['id'] ?? 0),
                'name' => (string) ($cp['name'] ?? ''),
                'location' => (string) ($cp['location'] ?? ''),
                'call_time' => (string) ($cp['call_time'] ?? '08:00'),
                'on_site_now' => (int) ($cp['on_site_now'] ?? 0),
            ];
        }

        echo json_encode([
            'ok' => true,
            'authorized' => true,
            'enabled' => (bool) $cfg['enabled'],
            'generated_at' => date('h:i:s A'),
            'rollCallList' => $rc,
            'checkpoints' => $cpSummaries,
            'portal' => $portalCfg ? [
                'best_for' => (string) ($portalCfg['best_for'] ?? ''),
                'permissions_summary' => (string) ($portalCfg['permissions_summary'] ?? ''),
                'allow_scan' => (int) ($portalCfg['allow_scan'] ?? 0),
                'mask_phones' => (int) ($portalCfg['mask_phones'] ?? 0),
                'expires_at' => $portalCfg['expires_at'] ?? null,
            ] : null,
        ]);
        exit;
    }

    if ($action === 'standalone_gate_unlock') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $siteKey = trim((string) ($_POST['site_key'] ?? $jsonBody['site_key'] ?? $_GET['site_key'] ?? ''));
        $whId = (int) ($_POST['wh_id'] ?? $jsonBody['wh_id'] ?? $_GET['wh_id'] ?? 0);
        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_GET['event_id'] ?? ''));
        $pin = trim((string) ($_POST['pin'] ?? $jsonBody['pin'] ?? ''));

        if ($eventId !== '') {
            $evRow = resolveStandaloneEventGate($pdo, $eventId);
            if (!$evRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Event venue gate terminal was not found or is inactive.']);
                exit;
            }
            $eid = (string) $evRow['id'];
            $evTitle = (string) ($evRow['title'] ?? 'Event Venue');
            $expectedPin = resolveEventTerminalPin($evRow);
            if ($expectedPin === '') {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => "No Station Lock PIN is configured for {$evTitle}."]);
                exit;
            }
            $clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
            $rateKey = 'standalone_ev_gate:' . $eid . ':' . sha1(strtolower($clientIp));
            $rateCheck = checkSecurityRateLimit($pdo, $rateKey, 5, 600);
            if (!$rateCheck['allowed']) {
                http_response_code(429);
                echo json_encode(['ok' => false, 'error' => "Too many failed PIN attempts. Wait {$rateCheck['retry_after']}s and try again."]);
                exit;
            }
            if ($pin === '') {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Enter the Event Venue PIN to unlock.']);
                exit;
            }
            if (!verifyTerminalPinSecret($pin, $expectedPin)) {
                recordFailedRateLimit($pdo, $rateKey, 5, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => "Incorrect Gate PIN for {$evTitle}."]);
                exit;
            }
            clearSecurityRateLimit($pdo, $rateKey);
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_regenerate_id(true);
            }
            if (!isset($_SESSION['standalone_event_gate_auth']) || !is_array($_SESSION['standalone_event_gate_auth'])) {
                $_SESSION['standalone_event_gate_auth'] = [];
            }
            $_SESSION['standalone_event_gate_auth'][$eid] = sha1($expectedPin);

            echo json_encode([
                'ok' => true,
                'authorized' => true,
                'csrf_token' => getSessionCsrfToken(),
                'event_id' => $eid,
                'gate_name' => $evTitle,
            ]);
            exit;
        }

        $whRow = resolveStandaloneFacilityGate($pdo, $siteKey, $whId);
        if (!$whRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Facility gate terminal was not found or is inactive.']);
            exit;
        }
        $portalCfg = resolveStandalonePortalConfig($pdo, $siteKey, (int) $whRow['id']);
        if ($portalCfg && (int) ($portalCfg['is_active'] ?? 1) === 0) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'This gate portal link is disabled by an Administrator.']);
            exit;
        }
        if ($portalCfg && !empty($portalCfg['expires_at']) && strtotime((string) $portalCfg['expires_at']) < time()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'expired' => true, 'error' => 'This gate portal link expired on ' . $portalCfg['expires_at'] . '.']);
            exit;
        }
        $wid = (int) $whRow['id'];
        $expectedPin = resolveWarehouseTerminalPin($whRow);
        if ($expectedPin === '') {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'No Station Lock PIN is configured for this gate terminal.']);
            exit;
        }

        $clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $rateKey = 'standalone_gate:' . $wid . ':' . sha1(strtolower($clientIp));
        $rateCheck = checkSecurityRateLimit($pdo, $rateKey, 5, 600);
        if (!$rateCheck['allowed']) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'error' => "Too many failed PIN attempts. Wait {$rateCheck['retry_after']}s and try again.",
            ]);
            exit;
        }

        if ($pin === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Enter the Gate Terminal PIN to unlock.']);
            exit;
        }
        if (!verifyTerminalPinSecret($pin, $expectedPin)) {
            recordFailedRateLimit($pdo, $rateKey, 5, 600, 60);
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => "Incorrect Gate PIN for {$whRow['name']}."]);
            exit;
        }

        clearSecurityRateLimit($pdo, $rateKey);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        if (!isset($_SESSION['standalone_gate_auth']) || !is_array($_SESSION['standalone_gate_auth'])) {
            $_SESSION['standalone_gate_auth'] = [];
        }
        $_SESSION['standalone_gate_auth'][$wid] = sha1($expectedPin);

        echo json_encode([
            'ok' => true,
            'authorized' => true,
            'csrf_token' => getSessionCsrfToken(),
            'gate_id' => $wid,
            'gate_name' => (string) ($whRow['name'] ?? 'Facility Gate'),
        ]);
        exit;
    }

    if ($action === 'standalone_gate_lock') {
        $siteKey = trim((string) ($_POST['site_key'] ?? $jsonBody['site_key'] ?? $_GET['site_key'] ?? ''));
        $whId = (int) ($_POST['wh_id'] ?? $jsonBody['wh_id'] ?? $_GET['wh_id'] ?? 0);
        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_GET['event_id'] ?? ''));
        if ($eventId !== '') {
            $evRow = resolveStandaloneEventGate($pdo, $eventId);
            if ($evRow && isset($_SESSION['standalone_event_gate_auth']) && is_array($_SESSION['standalone_event_gate_auth'])) {
                unset($_SESSION['standalone_event_gate_auth'][(string) $evRow['id']]);
            }
            echo json_encode(['ok' => true, 'authorized' => false]);
            exit;
        }
        $whRow = resolveStandaloneFacilityGate($pdo, $siteKey, $whId);
        if ($whRow && isset($_SESSION['standalone_gate_auth']) && is_array($_SESSION['standalone_gate_auth'])) {
            unset($_SESSION['standalone_gate_auth'][(int) $whRow['id']]);
        }
        echo json_encode(['ok' => true, 'authorized' => false]);
        exit;
    }

    if ($action === 'standalone_gate_feed') {
        $siteKey = trim((string) ($_GET['site_key'] ?? $_POST['site_key'] ?? $jsonBody['site_key'] ?? ''));
        $whId = (int) ($_GET['wh_id'] ?? $_POST['wh_id'] ?? $jsonBody['wh_id'] ?? 0);
        $eventId = trim((string) ($_GET['event_id'] ?? $_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        if ($eventId !== '') {
            $evRow = resolveStandaloneEventGate($pdo, $eventId);
            if (!$evRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Event venue location not found.']);
                exit;
            }
            if (!isStandaloneEventGateAuthorized($pdo, $evRow)) {
                http_response_code(401);
                echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Enter Gate PIN to unlock ' . ($evRow['title'] ?? 'Event Venue') . '.']);
                exit;
            }
            $rawId = (string) $evRow['id'];
            $numId = is_numeric($rawId) ? (int) $rawId : crc32($rawId);
            $full = buildFullPayload($pdo, $activeDb, 'event_venue', $numId);
            $feed = buildStandaloneEventGateFeedPayload($full, $evRow);
            $feed['csrf_token'] = getSessionCsrfToken();
            echo json_encode($feed);
            exit;
        }
        $whRow = resolveStandaloneFacilityGate($pdo, $siteKey, $whId);
        if (!$whRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Facility gate location not found.']);
            exit;
        }
        if (!isStandaloneGateAuthorized($pdo, $whRow)) {
            http_response_code(401);
            echo json_encode([
                'ok' => false,
                'authorized' => false,
                'error' => "Enter Gate PIN to unlock {$whRow['name']}.",
            ]);
            exit;
        }

        $portalCfg = resolveStandalonePortalConfig($pdo, $siteKey, (int) $whRow['id']);
        if ($portalCfg && (((int) ($portalCfg['is_active'] ?? 1) === 0) || (!empty($portalCfg['expires_at']) && strtotime((string) $portalCfg['expires_at']) < time()))) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'authorized' => false,
                'expired' => !empty($portalCfg['expires_at']) && strtotime((string) $portalCfg['expires_at']) < time(),
                'error' => 'This shared gate portal link is expired or disabled.',
            ]);
            exit;
        }

        $full = buildFullPayload($pdo, $activeDb, 'stock_warehouse', (int) $whRow['id']);
        $feed = buildStandaloneGateFeedPayload($full, $whRow);
        if ($portalCfg) {
            if ((int) ($portalCfg['mask_phones'] ?? 0) === 1 && !empty($feed['crew'])) {
                foreach ($feed['crew'] as &$fc) {
                    if (!empty($fc['phone'])) {
                        $fc['phone'] = maskPhoneNumber((string) $fc['phone']);
                    }
                }
                unset($fc);
            }
            $feed['portal'] = [
                'best_for' => (string) ($portalCfg['best_for'] ?? ''),
                'permissions_summary' => (string) ($portalCfg['permissions_summary'] ?? ''),
                'allow_scan' => (int) ($portalCfg['allow_scan'] ?? 1),
                'mask_phones' => (int) ($portalCfg['mask_phones'] ?? 0),
                'expires_at' => $portalCfg['expires_at'] ?? null,
            ];
        }
        $feed['csrf_token'] = getSessionCsrfToken();
        echo json_encode($feed);
        exit;
    }

    if ($action === 'standalone_gate_scan') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'allowed' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        if (!validateCsrfForAuthenticatedPost($jsonBody)) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'allowed' => false,
                'error' => 'Invalid or expired terminal token. Refresh the gate page and try again.',
            ]);
            exit;
        }

        $siteKey = trim((string) ($_POST['site_key'] ?? $jsonBody['site_key'] ?? $_GET['site_key'] ?? ''));
        $whId = (int) ($_POST['wh_id'] ?? $jsonBody['wh_id'] ?? $_GET['wh_id'] ?? 0);
        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_GET['event_id'] ?? ''));

        $isEventGate = ($eventId !== '');
        $evRow = null;
        $whRow = null;
        $portalCfg = null;
        if ($isEventGate) {
            $evRow = resolveStandaloneEventGate($pdo, $eventId);
            if (!$evRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'allowed' => false, 'error' => 'Event venue location not found.']);
                exit;
            }
            if (!isStandaloneEventGateAuthorized($pdo, $evRow)) {
                http_response_code(401);
                echo json_encode([
                    'ok' => false,
                    'authorized' => false,
                    'allowed' => false,
                    'error' => 'Gate session locked. Enter PIN to unlock ' . ($evRow['title'] ?? 'Event Venue') . '.',
                ]);
                exit;
            }
        } else {
            $whRow = resolveStandaloneFacilityGate($pdo, $siteKey, $whId);
            if (!$whRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'allowed' => false, 'error' => 'Facility gate location not found.']);
                exit;
            }
            $portalCfg = resolveStandalonePortalConfig($pdo, $siteKey, (int) $whRow['id']);
            if ($portalCfg && (((int) ($portalCfg['is_active'] ?? 1) === 0) || (!empty($portalCfg['expires_at']) && strtotime((string) $portalCfg['expires_at']) < time()))) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'allowed' => false, 'error' => 'This gate portal link is expired or disabled.']);
                exit;
            }
            if ($portalCfg && (int) ($portalCfg['allow_scan'] ?? 1) === 0) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'allowed' => false, 'error' => 'Scanning disabled: this portal link is Read-Only under Permissions & Limitations.']);
                exit;
            }
            if (!isStandaloneGateAuthorized($pdo, $whRow)) {
                http_response_code(401);
                echo json_encode([
                    'ok' => false,
                    'authorized' => false,
                    'allowed' => false,
                    'error' => "Gate session locked. Enter PIN to unlock {$whRow['name']}.",
                ]);
                exit;
            }
        }

        $wid = $whRow ? (int) $whRow['id'] : 0;
        $evNumId = $evRow ? (is_numeric((string) $evRow['id']) ? (int) $evRow['id'] : crc32((string) $evRow['id'])) : 0;
        $scanInput = trim((string) ($_POST['scan_input'] ?? $jsonBody['scan_input'] ?? ''));
        $reqUserId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $scanMode = strtolower(trim((string) ($_POST['scan_mode'] ?? $jsonBody['scan_mode'] ?? 'auto')));
        if (!in_array($scanMode, ['auto', 'check_in', 'check_out', 'verify_only'], true)) {
            $scanMode = 'auto';
        }
        $rawOfflineAt = trim((string) ($_POST['offline_scanned_at'] ?? $jsonBody['offline_scanned_at'] ?? ''));

        $nowServerTs = time();
        $effectiveTs = $nowServerTs;
        $isOfflineSync = false;
        if ($rawOfflineAt !== '') {
            $parsedOfflineTs = strtotime($rawOfflineAt);
            if ($parsedOfflineTs !== false && $parsedOfflineTs >= ($nowServerTs - 72 * 3600) && $parsedOfflineTs <= ($nowServerTs + 300)) {
                $effectiveTs = min($parsedOfflineTs, $nowServerTs);
                $isOfflineSync = true;
            }
        }

        $activeCp = $isEventGate
            ? loadFastActiveCheckpoint($pdo, 'event_venue', $evNumId)
            : loadFastActiveCheckpoint($pdo, 'stock_warehouse', $wid);
        $visualConfirmed = !empty($_POST['visual_confirmed']) || !empty($jsonBody['visual_confirmed']);
        $lookupKey = $reqUserId > 0 ? (string) $reqUserId : $scanInput;
        $fastCrewPool = loadFastCrewPoolForScan($pdo, $lookupKey);

        $resolved = resolveScanInputWithAntiShadowing(
            $pdo,
            $fastCrewPool,
            $activeCp,
            $lookupKey,
            $scanMode,
            $visualConfirmed,
            $reqUserId > 0,
            false
        );
        if (empty($resolved['ok'])) {
            echo json_encode($resolved);
            exit;
        }
        if (!empty($resolved['hold_preview'])) {
            $preview = $resolved['hold_preview'];
            $preview['fast_scan'] = true;
            echo json_encode($preview);
            exit;
        }
        $targetMember = $resolved['member'];

        $scannedBy = !empty($_SESSION['auth_user_id']) ? (int) $_SESSION['auth_user_id'] : 1;
        $result = executeGateScan(
            $pdo,
            $activeDb,
            $activeCp,
            $targetMember,
            $scanMode,
            $scannedBy,
            $effectiveTs,
            $isOfflineSync,
            [
                'checkin_method' => $isOfflineSync ? 'offline_operator_visual' : ($resolved['checkin_method'] ?? 'badge_scan'),
                'fast_mode' => true,
            ]
        );

        echo json_encode($result);
        exit;
    }

    if ($action === 'get_onsite_share_config') {
        $caller = requireAuthorizedCaller(
            $pdo,
            ['admin', 'administrator', 'manager', 'project_manager', 'stock_manager', 'tech_lead', 'technical_lead'],
            'Permission denied: Viewing technician on-site share settings requires Supervisor or Administrator privileges.'
        );
        $cfg = ensureOnsiteShareSettings($pdo);
        $cRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $canManage = in_array($cRole, ['admin', 'administrator', 'manager', 'stock_manager'], true);
        echo json_encode([
            'ok' => true,
            'enabled' => (bool) $cfg['enabled'],
            'session_ver' => (int) $cfg['session_ver'],
            'is_default_password' => (bool) $cfg['is_default'],
            'default_password_preview' => $cfg['is_default'] ? getDefaultOnsiteTechnicianPassword() : null,
            'can_manage' => $canManage,
            'share_path' => 'onsite.php',
        ]);
        exit;
    }

    if ($action === 'save_onsite_share_config') {
        requireAuthorizedCaller(
            $pdo,
            ['admin', 'administrator', 'manager', 'stock_manager'],
            'Permission denied: Updating the technician on-site link or password requires Site Manager or Administrator privileges.'
        );
        $enabledInput = $_POST['enabled'] ?? $jsonBody['enabled'] ?? null;
        $newPassword = trim((string) ($_POST['password'] ?? $jsonBody['password'] ?? ''));
        $revokeSessions = !empty($_POST['revoke_sessions']) || !empty($jsonBody['revoke_sessions']);
        $enabledArg = $enabledInput !== null
            ? ($enabledInput === true || $enabledInput === 1 || $enabledInput === '1' || $enabledInput === 'true')
            : null;

        $upd = updateOnsiteSharePasswordConfig($pdo, $enabledArg, $newPassword, $revokeSessions);
        if (!$upd['ok']) {
            http_response_code((int) ($upd['status'] ?? 400));
            echo json_encode(['ok' => false, 'error' => $upd['error']]);
            exit;
        }
        $updatedCfg = $upd['config'];
        $passwordUpdated = (bool) $upd['password_updated'];
        $revoked = (bool) $upd['revoked'];

        echo json_encode([
            'ok' => true,
            'message' => $passwordUpdated
                ? 'Technician portal password updated and active viewer sessions rotated.'
                : ($revoked ? 'All active technician viewer sessions revoked.' : 'Technician on-site link settings saved.'),
            'enabled' => (bool) $updatedCfg['enabled'],
            'session_ver' => (int) $updatedCfg['session_ver'],
            'is_default_password' => (bool) $updatedCfg['is_default'],
            'default_password_preview' => $updatedCfg['is_default'] ? getDefaultOnsiteTechnicianPassword() : null,
            'share_path' => 'onsite.php',
        ]);
        exit;
    }

    if ($action === 'auth_status' || $action === 'get_current_user') {
        $authId = (int) ($_SESSION['auth_user_id'] ?? 0);
        if ($authId <= 0) {
            echo json_encode([
                'ok' => true,
                'authenticated' => false,
                'user' => null,
                'dbSource' => $activeDb,
            ]);
            exit;
        }
        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $curr = null;
        if (isset($full['crew'])) {
            foreach ($full['crew'] as $c) {
                if ((int)$c['id'] === $authId) {
                    $curr = $c;
                    break;
                }
            }
        }
        echo json_encode([
            'ok' => true,
            'authenticated' => ($curr !== null),
            'user' => $curr,
            'dbSource' => $activeDb,
        ]);
        exit;
    }

    if ($action === 'login') {
        $username = trim((string) ($_POST['username'] ?? $jsonBody['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? $jsonBody['password'] ?? '');

        if ($username === '') {
            echo json_encode(['ok' => false, 'error' => 'Please enter your username, email, or badge code.']);
            exit;
        }
        if ($password === '') {
            echo json_encode(['ok' => false, 'error' => 'Please enter your password.']);
            exit;
        }

        $clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $loginRateKey = 'login:' . sha1(strtolower($clientIp) . '|' . strtolower($username));
        $rateCheck = checkSecurityRateLimit($pdo, $loginRateKey, 5, 600);
        if (!$rateCheck['allowed']) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'error' => "Too many failed login attempts. Try again in {$rateCheck['retry_after']}s.",
            ]);
            exit;
        }

        // Search user by username, email, or badge code
        $stmt = $pdo->prepare("
            SELECT u.*, b.badge_code, b.clearance_level, b.badge_status
            FROM `users` u
            LEFT JOIN `user_badges` b ON b.user_id = u.id
            WHERE LOWER(u.username) = LOWER(?)
               OR LOWER(u.email) = LOWER(?)
               OR UPPER(b.badge_code) = UPPER(?)
            LIMIT 1
        ");
        $stmt->execute([$username, $username, $username]);
        $userRow = $stmt->fetch();

        if (!$userRow) {
            recordFailedRateLimit($pdo, $loginRateKey, 5, 600, 60);
            echo json_encode(['ok' => false, 'error' => "No account found matching '{$username}'."]);
            exit;
        }

        if ((int) ($userRow['is_active'] ?? 1) === 0) {
            echo json_encode(['ok' => false, 'error' => 'This account has been deactivated. Please contact an administrator.']);
            exit;
        }

        $passValid = verifyUserPasswordRow($userRow, $password);

        if (!$passValid) {
            recordFailedRateLimit($pdo, $loginRateKey, 5, 600, 60);
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Invalid username or password.']);
            exit;
        }

        clearSecurityRateLimit($pdo, $loginRateKey);
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_regenerate_id(true);
        }
        $_SESSION['auth_user_id'] = (int) $userRow['id'];
        $_SESSION['auth_user_role'] = strtolower((string)$userRow['role']);
        $freshCsrf = getSessionCsrfToken();
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $matchedMember = $full['currentUser'] ?? null;
        if (!$matchedMember) {
            foreach ($full['crew'] as $c) {
                if ((int)$c['id'] === (int)$userRow['id']) {
                    $matchedMember = $c;
                    break;
                }
            }
        }

        $requiresPwdChange = ((int) ($userRow['must_change_password'] ?? 0) === 1);
        echo json_encode([
            'ok' => true,
            'message' => "Welcome back, {$userRow['full_name']}!",
            'user' => $matchedMember ?: $userRow,
            'requires_password_change' => $requiresPwdChange,
            'csrfToken' => $freshCsrf,
            'dbSource' => $activeDb,
        ]);
        exit;
    }

    if ($action === 'register') {
        // Enforce strict Administrator-Only Registration Control
        $caller = getCallerUser($pdo);
        $callerRole = strtolower(trim((string)($caller['role'] ?? '')));
        $isAdminAuthorized = ($caller !== null && in_array($callerRole, ['admin', 'manager', 'administrator'], true));

        if (!$isAdminAuthorized) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'error' => 'Staff registration is restricted. Only authenticated System Administrators can provision new accounts.',
            ]);
            exit;
        }

        $fullName = trim((string) ($_POST['full_name'] ?? $jsonBody['full_name'] ?? ''));
        $username = strtolower(trim((string) ($_POST['username'] ?? $jsonBody['username'] ?? '')));
        $email = strtolower(trim((string) ($_POST['email'] ?? $jsonBody['email'] ?? '')));
        $phone = trim((string) ($_POST['phone'] ?? $jsonBody['phone'] ?? '+250 788 100 200'));
        $password = (string) ($_POST['password'] ?? $jsonBody['password'] ?? '');
        $role = strtolower(trim((string) ($_POST['role'] ?? $jsonBody['role'] ?? 'technician')));
        $department = trim((string) ($_POST['department'] ?? $jsonBody['department'] ?? 'Production'));

        if ($fullName === '') {
            echo json_encode(['ok' => false, 'error' => 'Full Name is required.']);
            exit;
        }
        if (strlen($username) < 3) {
            echo json_encode(['ok' => false, 'error' => 'Username must be at least 3 characters.']);
            exit;
        }
        if (!preg_match('/^[a-z0-9_.-]+$/', $username)) {
            echo json_encode(['ok' => false, 'error' => 'Username can only contain letters, numbers, dots, and underscores.']);
            exit;
        }
        if (strlen($password) < 4) {
            echo json_encode(['ok' => false, 'error' => 'Password must be at least 4 characters.']);
            exit;
        }

        $uCheck = $pdo->prepare("SELECT id FROM `users` WHERE LOWER(username) = ? LIMIT 1");
        $uCheck->execute([$username]);
        if ($uCheck->fetch()) {
            echo json_encode(['ok' => false, 'error' => "The username '{$username}' is already taken. Please choose another."]);
            exit;
        }

        if ($email !== '') {
            $eCheck = $pdo->prepare("SELECT id FROM `users` WHERE LOWER(email) = ? LIMIT 1");
            $eCheck->execute([$email]);
            if ($eCheck->fetch()) {
                echo json_encode(['ok' => false, 'error' => "An account with email '{$email}' already exists."]);
                exit;
            }
        } else {
            $email = $username . '@ability.rw';
        }

        $passwordHash = password_hash($password, PASSWORD_BCRYPT);

        if (usersTableHasPasswordCol($pdo)) {
            $insUser = $pdo->prepare("
                INSERT INTO `users` (`username`, `full_name`, `email`, `password_hash`, `password`, `phone`, `role`, `department`, `is_active`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            $insUser->execute([$username, $fullName, $email, $passwordHash, $passwordHash, $phone, $role, $department]);
        } else {
            $insUser = $pdo->prepare("
                INSERT INTO `users` (`username`, `full_name`, `email`, `password_hash`, `phone`, `role`, `department`, `is_active`)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1)
            ");
            $insUser->execute([$username, $fullName, $email, $passwordHash, $phone, $role, $department]);
        }
        $newUserId = (int) $pdo->lastInsertId();

        $tier = normalizeClearanceTier('', $role);
        $badgeCode = 'REW-BADGE-' . str_pad((string)$newUserId, 4, '0', STR_PAD_LEFT);
        $rfidUid = 'RFID-88' . str_pad((string)$newUserId, 2, '0', STR_PAD_LEFT);
        $stockMode = ($tier['code'] === 'L1') ? 'none' : 'all';
        $venueMode = 'all';

        $insBadge = $pdo->prepare("
            INSERT INTO `user_badges`
            (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status`, `issued_at`, `expires_at`)
            VALUES (?, ?, ?, ?, ?, ?, 'active', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR))
        ");
        $insBadge->execute([$newUserId, $badgeCode, $rfidUid, $tier['key'], $stockMode, $venueMode]);

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $newUserMember = null;
        foreach ($full['crew'] as $c) {
            if ((int)$c['id'] === $newUserId) {
                $newUserMember = $c;
                break;
            }
        }

        echo json_encode([
            'ok' => true,
            'message' => "Registration complete! Digital Badge {$badgeCode} ({$tier['code']}) generated.",
            'user' => $newUserMember,
            'badgeCode' => $badgeCode,
        ]);
        exit;
    }

    if ($action === 'logout') {
        $_SESSION = [];
        if (session_id()) {
            session_destroy();
        }
        echo json_encode([
            'ok' => true,
            'message' => 'Signed out successfully.',
        ]);
        exit;
    }

    if ($action === 'switch_user') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('switch_user', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $targetId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $targetBadge = trim((string) ($_POST['badge_code'] ?? $jsonBody['badge_code'] ?? ''));
        $targetEmail = strtolower(trim((string) ($_POST['email'] ?? $jsonBody['email'] ?? '')));
        $targetUsername = strtolower(trim((string) ($_POST['username'] ?? $jsonBody['username'] ?? '')));
        $targetRole = strtolower(trim((string) ($_POST['role'] ?? $jsonBody['role'] ?? '')));

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $found = null;

        // 1. Explicit ID
        if ($targetId > 0) {
            foreach ($full['crew'] as $c) {
                if ((int)$c['id'] === $targetId) {
                    $found = $c;
                    break;
                }
            }
        }
        // 2. Email
        if (!$found && $targetEmail !== '') {
            foreach ($full['crew'] as $c) {
                if (strtolower((string)($c['email'] ?? '')) === $targetEmail) {
                    $found = $c;
                    break;
                }
            }
        }
        // 3. Username
        if (!$found && $targetUsername !== '') {
            foreach ($full['crew'] as $c) {
                if (strtolower((string)($c['username'] ?? '')) === $targetUsername) {
                    $found = $c;
                    break;
                }
            }
        }
        // 4. Badge code
        if (!$found && $targetBadge !== '') {
            foreach ($full['crew'] as $c) {
                if (strtoupper($c['badge_code']) === strtoupper($targetBadge) || strtoupper($c['raw_badge_code']) === strtoupper($targetBadge)) {
                    $found = $c;
                    break;
                }
            }
        }
        // 5. Role match
        if (!$found && $targetRole !== '') {
            foreach ($full['crew'] as $c) {
                if (strtolower((string)($c['role'] ?? '')) === $targetRole) {
                    $found = $c;
                    break;
                }
            }
        }

        if (!$found) {
            echo json_encode(['ok' => false, 'error' => 'Target user or persona not found.']);
            exit;
        }

        $_SESSION['auth_user_id'] = (int) $found['id'];
        $_SESSION['auth_user_role'] = strtolower((string)($found['role'] ?? ''));
        $freshCsrf = getSessionCsrfToken();
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $found = $full['currentUser'] ?: $found;

        echo json_encode([
            'ok' => true,
            'message' => "Switched active operator to {$found['full_name']} ({$found['role_display']}).",
            'user' => $found,
            'currentUser' => $found,
            'csrfToken' => $freshCsrf,
        ]);
        exit;
    }

    if ($action === 'sync_db') {
        requireAuthorizedCaller($pdo);
        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $stats = [
            'database' => $activeDb,
            'status' => 'connected',
            'server_time' => date('Y-m-d H:i:s'),
            'total_users' => count($full['crew']),
            'active_checkpoints' => count($full['checkpoints']['directory']),
            'attendance_logs_count' => count($full['activityTimeline']),
        ];
        echo json_encode([
            'ok' => true,
            'message' => "Database connection active ({$activeDb}). All tables and credentials in sync.",
            'stats' => $stats,
            'payload' => $full,
        ]);
        exit;
    }

    if ($action === 'process_gate_scan') {
        $caller = requireAuthorizedCaller(
            $pdo,
            ['admin', 'manager', 'administrator', 'stock_manager', 'tech_lead', 'stock_controller'],
            'Permission denied: Gate scanning requires an authorized Gate Controller, Technical Lead, Site Manager, or Administrator.'
        );
        $scanInput = trim((string) ($_POST['scan_input'] ?? $jsonBody['scan_input'] ?? ''));
        $scanMode = strtolower(trim((string) ($_POST['scan_mode'] ?? $jsonBody['scan_mode'] ?? 'auto')));
        $rawOfflineAt = trim((string) ($_POST['offline_scanned_at'] ?? $jsonBody['offline_scanned_at'] ?? ''));

        $nowServerTs = time();
        $effectiveTs = $nowServerTs;
        $isOfflineSync = false;
        if ($rawOfflineAt !== '') {
            $parsedOfflineTs = strtotime($rawOfflineAt);
            if ($parsedOfflineTs !== false && $parsedOfflineTs >= ($nowServerTs - 72 * 3600) && $parsedOfflineTs <= ($nowServerTs + 300)) {
                $effectiveTs = min($parsedOfflineTs, $nowServerTs);
                $isOfflineSync = true;
            }
        }

        $lockCheck = assertControllerCheckpointLock($pdo, (string) $reqCpType, (string) $reqCpId);
        if (!$lockCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'allowed' => false, 'error' => $lockCheck['error']]);
            exit;
        }

        $activeCp = loadFastActiveCheckpoint($pdo, (string) $reqCpType, (int) $reqCpId);
        $visualConfirmed = !empty($_POST['visual_confirmed']) || !empty($jsonBody['visual_confirmed']);
        $reqUserId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $lookupKey = $reqUserId > 0 ? (string) $reqUserId : $scanInput;
        $supOverridePin = trim((string) ($_POST['supervisor_pin'] ?? $jsonBody['supervisor_pin'] ?? ''));
        $fastCrewPool = loadFastCrewPoolForScan($pdo, $lookupKey);

        $resolved = resolveScanInputWithAntiShadowing(
            $pdo,
            $fastCrewPool,
            $activeCp,
            $lookupKey,
            $scanMode,
            $visualConfirmed,
            $reqUserId > 0,
            $supOverridePin !== ''
        );
        if (empty($resolved['ok'])) {
            echo json_encode($resolved);
            exit;
        }
        if (!empty($resolved['hold_preview'])) {
            echo json_encode($resolved['hold_preview']);
            exit;
        }
        $targetMember = $resolved['member'];

        $scannedBy = (int) ($caller['id'] ?? $_SESSION['auth_user_id'] ?? 1);
        $result = executeGateScan(
            $pdo,
            $activeDb,
            $activeCp,
            $targetMember,
            $scanMode,
            $scannedBy,
            $effectiveTs,
            $isOfflineSync,
            [
                'checkin_method' => $isOfflineSync ? 'offline_operator_visual' : ($resolved['checkin_method'] ?? 'badge_scan'),
                'fast_mode' => true,
            ]
        );

        echo json_encode($result);
        exit;
    }

    if ($action === 'confirm_gate_action') {
        $caller = requireAuthorizedCaller(
            $pdo,
            ['admin', 'manager', 'administrator', 'stock_manager', 'tech_lead', 'stock_controller'],
            'Permission denied: Confirming gate actions requires an authorized Gate Controller, Technical Lead, Site Manager, or Administrator.'
        );
        $lockCheck = assertControllerCheckpointLock($pdo, (string) $reqCpType, (string) $reqCpId);
        if (!$lockCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $lockCheck['error']]);
            exit;
        }
        $userId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $badgeCode = trim((string) ($_POST['badge_code'] ?? $jsonBody['badge_code'] ?? ''));
        $decision = trim((string) ($_POST['decision'] ?? $jsonBody['decision'] ?? 'approve_in'));
        $declineReason = trim((string) ($_POST['decline_reason'] ?? $jsonBody['decline_reason'] ?? ''));
        $supervisorId = (int) ($_POST['supervisor_id'] ?? $jsonBody['supervisor_id'] ?? 0);
        $supervisorPin = trim((string) ($_POST['supervisor_pin'] ?? $jsonBody['supervisor_pin'] ?? ''));
        $overrideReason = trim((string) ($_POST['override_reason'] ?? $jsonBody['override_reason'] ?? ''));

        $activeCp = loadFastActiveCheckpoint($pdo, (string) $reqCpType, (int) $reqCpId);
        $cpType = (string) $activeCp['type'];
        $cpId = (int) $activeCp['id'];
        $cpName = (string) $activeCp['name'];
        $callTime = (string) ($activeCp['call_time'] ?? '08:00');

        $confirmLookupKey = $userId > 0 ? (string) $userId : $badgeCode;
        $fastCrewPool = loadFastCrewPoolForScan($pdo, $confirmLookupKey);
        $targetMember = null;
        if ($userId > 0) {
            foreach ($fastCrewPool as $c) {
                if ((int)$c['id'] === $userId) {
                    $targetMember = $c;
                    break;
                }
            }
        }
        if (!$targetMember && $badgeCode !== '') {
            $targetMember = findCrewMemberByScanInput($fastCrewPool, $badgeCode);
        }

        if (!$targetMember) {
            echo json_encode(['ok' => false, 'error' => 'Attendee record not found']);
            exit;
        }

        $nowTs = time();
        $schedDate = date('Y-m-d');
        if ($cpType === 'event_venue') {
            $evStartDate = trim((string) ($activeCp['start_date'] ?? $activeCp['date'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $evStartDate) && $evStartDate > $schedDate) {
                $schedDate = $evStartDate;
            }
        }
        $scheduledTs = strtotime($schedDate . ' ' . $callTime . ':00') ?: strtotime(date('Y-m-d 08:00:00'));
        $diffMinutes = (int) round(($nowTs - $scheduledTs) / 60);

        $scannedBy = (int) ($caller['id'] ?? $_SESSION['auth_user_id'] ?? 1);
        $overrideById = null;
        $savedOverrideReason = null;

        if ($decision === 'decline_in') {
            $accessStatus = 'denied';
            $resolvedAction = 'check_in';
            $punctuality = 'n/a';
            $punctualityLabel = 'ACCESS DECLINED';
            $denialReason = $declineReason ?: 'Declined by Gate Operator';
            $noteText = "Gate Check-In Declined at {$cpName}: {$denialReason}";
            $allowed = false;

            if (stripos($denialReason, 'late') !== false) {
                try {
                    $pdo->prepare("UPDATE `user_badges` SET `badge_status` = 'disabled_late' WHERE `user_id` = ?")->execute([$targetMember['id']]);
                } catch (Throwable $e) {}
            }
        } elseif ($decision === 'approve_out') {
            if (($targetMember['daily_state'] ?? 'ready') !== 'checked_in') {
                echo json_encode(['ok' => false, 'error' => "{$targetMember['full_name']} is already checked out."]);
                exit;
            }
            $accessStatus = 'granted';
            $resolvedAction = 'check_out';
            $denialReason = null;
            $punctuality = 'on_time';
            $punctualityLabel = 'SHIFT CHECK-OUT';
            $noteText = "Gate Check-Out approved at {$cpName}";
            $allowed = true;
        } elseif ($decision === 'supervisor_override') {
            // Verify supervisor authentication via supervisor/admin password or (for authenticated supervisors) checkpoint PIN
            $authOk = false;
            $authSupervisorName = 'Supervisor';
            $caller = getCallerUser($pdo);
            $callerRole = strtolower(trim((string)($caller['role'] ?? '')));
            $supervisorRoles = ['admin', 'manager', 'administrator', 'tech_lead', 'technical_lead', 'stock_manager', 'project_manager'];

            if ($supervisorPin !== '') {
                // 1. Check explicitly targeted supervisor_id first, then authenticated caller if supervisor
                $candidateIds = [];
                if ($supervisorId > 0) {
                    $candidateIds[] = $supervisorId;
                }
                if ($caller !== null && !empty($caller['id']) && !in_array((int)$caller['id'], $candidateIds, true)) {
                    $candidateIds[] = (int)$caller['id'];
                }

                $chkSup = $pdo->prepare("SELECT `id`, `full_name`, `password_hash`, `password`, `role` FROM `users` WHERE `id` = ? AND `is_active` = 1");
                foreach ($candidateIds as $candId) {
                    $chkSup->execute([$candId]);
                    $supRow = $chkSup->fetch(PDO::FETCH_ASSOC);
                    if ($supRow && in_array(strtolower(trim((string)$supRow['role'])), $supervisorRoles, true)) {
                        if (verifyUserPasswordRow($supRow, $supervisorPin)) {
                            $authOk = true;
                            $overrideById = (int) $supRow['id'];
                            $authSupervisorName = $supRow['full_name'] ?: 'Supervisor';
                            break;
                        }
                    }
                }

                // 2. Allow any active Supervisor/Administrator password (UI has a single credential prompt with no user selector)
                if (!$authOk) {
                    $supStmt = $pdo->query("SELECT `id`, `full_name`, `password_hash`, `password`, `role` FROM `users` WHERE `is_active` = 1");
                    while ($supRow = $supStmt->fetch(PDO::FETCH_ASSOC)) {
                        if (!in_array(strtolower(trim((string)$supRow['role'])), $supervisorRoles, true)) {
                            continue;
                        }
                        if (verifyUserPasswordRow($supRow, $supervisorPin)) {
                            $authOk = true;
                            $overrideById = (int) $supRow['id'];
                            $authSupervisorName = $supRow['full_name'] ?: 'Supervisor';
                            break;
                        }
                    }
                }

                // 3. When caller is already an authenticated Supervisor/Administrator, also allow the checkpoint's configured Terminal PIN
                if (!$authOk && $caller !== null && in_array($callerRole, $supervisorRoles, true)) {
                    $expectedCpPin = '';
                    try {
                        if ($cpType === 'stock_warehouse') {
                            $pinStmt = $pdo->prepare("SELECT `terminal_pin` FROM `stock_locations` WHERE `id` = ? LIMIT 1");
                            $pinStmt->execute([$cpId]);
                            $expectedCpPin = trim((string) ($pinStmt->fetchColumn() ?: ''));
                        } else {
                            $rawCpId = (string) ($activeCp['raw_id'] ?? $cpId);
                            $pinStmt = $pdo->prepare("SELECT `terminal_pin` FROM `events` WHERE `id` = ? LIMIT 1");
                            $pinStmt->execute([$rawCpId]);
                            $expectedCpPin = trim((string) ($pinStmt->fetchColumn() ?: ''));
                        }
                    } catch (Throwable $e) {}

                    if ($expectedCpPin !== '' && verifyTerminalPinSecret($supervisorPin, $expectedCpPin)) {
                        $authOk = true;
                        $overrideById = (int) $caller['id'];
                        $authSupervisorName = (string) ($caller['full_name'] ?: 'Supervisor');
                    }
                }
            } elseif ($caller !== null && in_array($callerRole, $supervisorRoles, true)) {
                $authOk = true;
                $overrideById = (int) $caller['id'];
                $authSupervisorName = (string) ($caller['full_name'] ?: 'Supervisor');
            }

            if (!$authOk) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Invalid Supervisor credentials or unauthorized role']);
                exit;
            }

            $accessStatus = 'granted';
            $resolvedAction = 'check_in';
            $denialReason = null;
            $punctuality = 'late_override';
            $punctualityLabel = 'LATE (OVERRIDE)';
            $savedOverrideReason = $overrideReason ?: "Authorized by Supervisor ({$authSupervisorName})";
            $noteText = "Supervisor Late Override at {$cpName}: {$savedOverrideReason}";
            $allowed = true;

            try {
                $pdo->prepare("UPDATE `user_badges` SET `badge_status` = 'active' WHERE `user_id` = ?")->execute([$targetMember['id']]);
            } catch (Throwable $e) {}
        } else {
            // Standard approve_in
            $eval = evaluateCheckpointAccess($targetMember, $cpType, $cpId);
            $allowed = (bool) $eval['allowed'];
            $reason = (string) $eval['reason'];

            if (!$allowed) {
                echo json_encode(['ok' => false, 'error' => "Clearance denied: {$reason}"]);
                exit;
            }

            $accessStatus = 'granted';
            $resolvedAction = 'check_in';
            $denialReason = null;

            if ($diffMinutes < -10) {
                $punctuality = 'early';
                $punctualityLabel = 'EARLY ARRIVAL';
            } elseif ($diffMinutes <= 15) {
                $punctuality = 'on_time';
                $punctualityLabel = 'ON TIME';
            } else {
                $punctuality = 'late';
                $punctualityLabel = 'LATE CALL-TIME';
            }

            // Option B: Cross-Facility Transit Transfer on approve_in
            $isCurrentlyCheckedIn = ($targetMember['daily_state'] === 'checked_in');
            $prevCpType = (string) ($targetMember['last_checkpoint_type'] ?? '');
            $prevCpId = (int) ($targetMember['last_checkpoint_id'] ?? 0);
            $prevCpName = (string) ($targetMember['last_checkpoint_name'] ?? '');

            $isCrossFacilityTransfer = $isCurrentlyCheckedIn && (
                ($prevCpType !== '' && $prevCpType !== $cpType) ||
                ($prevCpId > 0 && $prevCpId !== $cpId)
            );

            if ($isCurrentlyCheckedIn && !$isCrossFacilityTransfer) {
                echo json_encode(['ok' => false, 'error' => "{$targetMember['full_name']} is already checked in at {$cpName}."]);
                exit;
            }

            if ($isCrossFacilityTransfer) {
                $prevFacilityName = $prevCpName ?: ($prevCpType === 'stock_warehouse' ? 'Ndera Warehouse' : 'Kigali Convention Centre');
                $transitOutNotes = "Transit departure → Transferred to {$cpName}";
                $transitOutStmt = $pdo->prepare("
                    INSERT INTO `attendance_logs`
                      (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                    VALUES (?, ?, ?, ?, ?, 'check_out', 'granted', NULL, 'on_time', ?, 'transit_transfer', ?, NOW())
                ");
                $transitOutStmt->execute([
                    (int) $targetMember['id'],
                    (string) $targetMember['badge_code'],
                    $prevCpType ?: ($cpType === 'event_venue' ? 'stock_warehouse' : 'event_venue'),
                    $prevCpId ?: 1,
                    $prevFacilityName,
                    $scannedBy,
                    $transitOutNotes,
                ]);
                $noteText = "Arrived on site from {$prevFacilityName}";
            } else {
                $noteText = "Gate Check-In approved at {$cpName}";
            }

            try {
                $pdo->prepare("UPDATE `user_badges` SET `badge_status` = 'active' WHERE `user_id` = ?")->execute([$targetMember['id']]);
            } catch (Throwable $e) {}
        }

        $confirmMethod = ($decision === 'supervisor_override')
            ? 'supervisor_override'
            : (($decision === 'decline_in') ? 'manual_decline' : 'manual_confirm');

        $insStmt = $pdo->prepare("
            INSERT INTO `attendance_logs`
              (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `override_by`, `override_reason`, `checkin_method`, `notes`, `scanned_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $insStmt->execute([
            (int) $targetMember['id'],
            (string) $targetMember['badge_code'],
            $cpType,
            $cpId,
            $cpName,
            $resolvedAction,
            $accessStatus,
            $denialReason,
            $punctuality,
            $scannedBy,
            $overrideById,
            $savedOverrideReason,
            $confirmMethod,
            $noteText,
        ]);

        $updatedMember = $targetMember;
        if ($allowed) {
            if ($resolvedAction === 'check_in') {
                $updatedMember['daily_state'] = 'checked_in';
                $updatedMember['check_in_full'] = date('h:i:s A');
                $updatedMember['check_out_full'] = null;
                $updatedMember['badge_status'] = 'active';
                $updatedMember['punctuality_code'] = $punctuality;
                $updatedMember['punctuality'] = $punctualityLabel;
                $updatedMember['last_checkpoint_type'] = $cpType;
                $updatedMember['last_checkpoint_id'] = $cpId;
                $updatedMember['last_checkpoint_name'] = $cpName;
            } elseif ($resolvedAction === 'check_out') {
                $updatedMember['daily_state'] = 'checked_out';
                $updatedMember['check_out_full'] = date('h:i:s A');
                $updatedMember['last_checkpoint_type'] = $cpType;
                $updatedMember['last_checkpoint_id'] = $cpId;
                $updatedMember['last_checkpoint_name'] = $cpName;
            }
        } elseif ($decision === 'decline_in' && stripos((string) $denialReason, 'late') !== false) {
            $updatedMember['badge_status'] = 'disabled_late';
        }

        $verification = buildVerificationCardPayload(
            $pdo,
            $updatedMember,
            $cpType,
            $cpId,
            $cpName,
            [
                'allowed' => $allowed,
                'reason' => $denialReason ?: $noteText,
                'action' => $resolvedAction,
                'punctuality' => $punctuality,
                'punctuality_label' => $punctualityLabel,
                'call_time' => $callTime,
                'scanned_at' => date('H:i:s'),
                'check_in_time' => $updatedMember['check_in_full'] ?? ($resolvedAction === 'check_in' && $allowed ? date('h:i:s A') : null),
                'check_out_time' => $updatedMember['check_out_full'] ?? ($resolvedAction === 'check_out' && $allowed ? date('h:i:s A') : null),
            ]
        );

        $verification['fast_scan'] = true;
        $verification['decision'] = $decision;
        $verification['diff_minutes'] = $diffMinutes;
        echo json_encode($verification);
        exit;
    }

    if ($action === 'update_clearance') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('update_clearance', $caller);
        if (!$authCheck['ok']) {
            http_response_code($caller === null ? 401 : 403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $userId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $newLevel = trim((string) ($_POST['clearance_level'] ?? $jsonBody['clearance_level'] ?? 'L2_TECH_STAGE'));
        $badgeStatus = trim((string) ($_POST['badge_status'] ?? $jsonBody['badge_status'] ?? 'active'));

        if ($userId > 0) {
            $tier = normalizeClearanceTier($newLevel);
            $stockMode = ($tier['code'] === 'L1') ? 'none' : 'all';
            $upd = $pdo->prepare("
                UPDATE `user_badges`
                SET `clearance_level` = ?, `stock_access_mode` = ?, `badge_status` = ?
                WHERE `user_id` = ?
            ");
            $upd->execute([$tier['key'], $stockMode, $badgeStatus, $userId]);
        }

        echo json_encode(buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId));
        exit;
    }

    if (in_array($action, ['approve_batch', 'save_batch', 'delete_batch', 'get_batch'], true)) {
        http_response_code(410);
        echo json_encode([
            'ok' => false,
            'error' => 'Equipment batch workflows have been omitted in Attendance-Only Deployment.',
        ]);
        exit;
    }

    if ($action === 'save_clearance_tier') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_clearance_tier', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $code = strtoupper(trim((string) ($_POST['code'] ?? $jsonBody['code'] ?? '')));
        $title = trim((string) ($_POST['title'] ?? $jsonBody['title'] ?? ''));
        $shortName = trim((string) ($_POST['short_name'] ?? $jsonBody['short_name'] ?? ''));
        $levelKey = strtoupper(trim((string) ($_POST['level_key'] ?? $jsonBody['level_key'] ?? '')));
        $color = trim((string) ($_POST['color'] ?? $jsonBody['color'] ?? '#2563eb'));
        $venueRule = strtoupper(trim((string) ($_POST['venue_rule'] ?? $jsonBody['venue_rule'] ?? 'YES')));
        $stockRule = strtoupper(trim((string) ($_POST['stock_rule'] ?? $jsonBody['stock_rule'] ?? 'NO')));
        $description = trim((string) ($_POST['description'] ?? $jsonBody['description'] ?? ''));
        $sortOrder = (int) ($_POST['sort_order'] ?? $jsonBody['sort_order'] ?? 0);
        $isActive = isset($_POST['is_active']) ? (int) $_POST['is_active'] : (isset($jsonBody['is_active']) ? (int) $jsonBody['is_active'] : 1);
        $isSystem = isset($_POST['is_system']) ? (int) $_POST['is_system'] : (isset($jsonBody['is_system']) ? (int) $jsonBody['is_system'] : 0);

        if ($code === '' || $title === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Tier Code (e.g. L5) and Title are required.']);
            exit;
        }

        if ($levelKey === '') {
            $cleanTitle = preg_replace('/[^A-Z0-9]+/', '_', strtoupper($title));
            $levelKey = $code . '_' . trim($cleanTitle, '_');
        }

        if ($shortName === '') {
            $shortName = $title;
        }

        $badgeBg = 'rgba(' . hexToRgbString($color) . ', 0.16)';

        if ($id > 0) {
            $checkStmt = $pdo->prepare("SELECT * FROM `access_clearance_levels` WHERE `id` = ?");
            $checkStmt->execute([$id]);
            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Clearance tier not found.']);
                exit;
            }

            // Protect code and level_key for foundational core system tiers (L1..L4)
            if (in_array($existing['code'], ['L1', 'L2', 'L3', 'L4'], true)) {
                $code = $existing['code'];
                $levelKey = $existing['level_key'];
                $isSystem = 1;
            }

            $upd = $pdo->prepare("
                UPDATE `access_clearance_levels`
                SET `code` = ?,
                    `level_key` = ?,
                    `title` = ?,
                    `short_name` = ?,
                    `color` = ?,
                    `badge_bg` = ?,
                    `venue_rule` = ?,
                    `stock_rule` = ?,
                    `description` = ?,
                    `sort_order` = ?,
                    `is_system` = ?,
                    `is_active` = ?,
                    `updated_at` = NOW()
                WHERE `id` = ?
            ");
            $upd->execute([
                $code, $levelKey, $title, $shortName, $color, $badgeBg,
                $venueRule, $stockRule, $description, $sortOrder, $isSystem, $isActive, $id
            ]);
            $tierId = $id;
        } else {
            // Check uniqueness of code or key
            $dupStmt = $pdo->prepare("SELECT `id` FROM `access_clearance_levels` WHERE `code` = ? OR `level_key` = ?");
            $dupStmt->execute([$code, $levelKey]);
            if ($dupStmt->fetchColumn()) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => "Clearance tier with Code '{$code}' or Key '{$levelKey}' already exists."]);
                exit;
            }

            $ins = $pdo->prepare("
                INSERT INTO `access_clearance_levels`
                (`level_key`, `code`, `title`, `short_name`, `color`, `bg`, `border`, `badge_bg`, `icon`, `description`, `default_stock_access`, `default_venue_access`, `venue_rule`, `stock_rule`, `sort_order`, `is_system`, `is_active`, `created_at`, `updated_at`)
                VALUES (?, ?, ?, ?, ?, '#f8fafc', '#e2e8f0', ?, 'fa-shield-halved', ?, 'all', 'all', ?, ?, ?, ?, ?, NOW(), NOW())
            ");
            $ins->execute([
                $levelKey, $code, $title, $shortName, $color, $badgeBg,
                $description, $venueRule, $stockRule, $sortOrder, $isSystem, $isActive
            ]);
            $tierId = (int) $pdo->lastInsertId();
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => "Clearance tier {$code} " . ($id > 0 ? 'updated' : 'created') . ' successfully.',
            'tier_id' => $tierId,
            'clearanceMatrix' => $full['clearanceMatrix'],
            'full' => $full,
        ]);
        exit;
    }

    if ($action === 'delete_clearance_tier') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_clearance_tier', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $tierId = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        if ($tierId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid clearance tier ID.']);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM `access_clearance_levels` WHERE `id` = ?");
        $stmt->execute([$tierId]);
        $tier = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$tier) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Clearance tier not found.']);
            exit;
        }

        if ((int)($tier['is_system'] ?? 0) === 1) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => "System core clearance tier {$tier['code']} (L1–L4) is protected and cannot be deleted."]);
            exit;
        }

        $code = strtoupper(trim((string)$tier['code']));
        $key = strtoupper(trim((string)$tier['level_key']));

        $badgeCheck = $pdo->prepare("
            SELECT COUNT(*) FROM `user_badges`
            WHERE `clearance_level` = ? OR `clearance_level` = ? OR `clearance_level` LIKE ?
        ");
        $badgeCheck->execute([$key, $code, $code . '%']);
        $assignedCount = (int) $badgeCheck->fetchColumn();

        if ($assignedCount > 0) {
            http_response_code(400);
            echo json_encode([
                'ok' => false,
                'error' => "Cannot delete tier {$code}: {$assignedCount} staff member(s) are currently assigned to this clearance tier. Please reassign them first."
            ]);
            exit;
        }

        $del = $pdo->prepare("DELETE FROM `access_clearance_levels` WHERE `id` = ?");
        $del->execute([$tierId]);

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => "Clearance tier {$code} deleted successfully.",
            'clearanceMatrix' => $full['clearanceMatrix'],
            'full' => $full,
        ]);
        exit;
    }

    if ($action === 'get_clearance_tier') {
        $tierId = (int) ($_GET['id'] ?? $_POST['id'] ?? $jsonBody['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM `access_clearance_levels` WHERE `id` = ?");
        $stmt->execute([$tierId]);
        $tier = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$tier) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Clearance tier not found.']);
            exit;
        }
        echo json_encode(['ok' => true, 'tier' => $tier]);
        exit;
    }

    if ($action === 'update_call_time') {
        $caller = getCallerUser($pdo);
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? ''));
        $authCheck = canCallerPerformAction('update_call_time', $caller, ['checkpoint_type' => $cpType]);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $rawCpId = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? ''));
        $rawCallTime = trim((string) ($_POST['call_time'] ?? $jsonBody['call_time'] ?? ''));
        $extendMinutes = isset($_POST['extend_minutes']) ? (int) $_POST['extend_minutes'] : (isset($jsonBody['extend_minutes']) ? (int) $jsonBody['extend_minutes'] : 0);
        $resetToDefault = !empty($_POST['reset_to_default']) || !empty($jsonBody['reset_to_default']);

        if ($resetToDefault) {
            $formattedTime = '08:00';
            $formattedTimeFull = '08:00:00';
        } elseif ($extendMinutes > 0) {
            $currentCallTime = '08:00';
            if ($cpType === 'stock_warehouse') {
                try {
                    $st = $pdo->prepare("SELECT `open_time` FROM `stock_locations` WHERE `id` = ?");
                    $st->execute([(int)$rawCpId]);
                    $r = $st->fetch(PDO::FETCH_ASSOC);
                    if (!empty($r['open_time'])) $currentCallTime = substr($r['open_time'], 0, 5);
                } catch (Throwable $e) {}
            } elseif ($cpType === 'event_venue') {
                try {
                    $st = $pdo->prepare("SELECT `call_time` FROM `events` WHERE `id` = ?");
                    $st->execute([$rawCpId]);
                    $r = $st->fetch(PDO::FETCH_ASSOC);
                    if (!empty($r['call_time'])) $currentCallTime = substr($r['call_time'], 0, 5);
                } catch (Throwable $e) {}
            }
            $baseTs = strtotime("2026-01-01 {$currentCallTime}:00") ?: strtotime("2026-01-01 08:00:00");
            $newTs = $baseTs + ($extendMinutes * 60);
            $formattedTime = date('H:i', $newTs);
            $formattedTimeFull = date('H:i:s', $newTs);
        } else {
            if ($rawCallTime === '') $rawCallTime = '08:00';
            // Normalize time to HH:MM format
            $timeParts = explode(':', $rawCallTime);
            $hRaw = preg_replace('/\D/', '', $timeParts[0] ?? '08');
            $mRaw = preg_replace('/\D/', '', $timeParts[1] ?? '00');
            $hour = str_pad($hRaw !== '' ? $hRaw : '08', 2, '0', STR_PAD_LEFT);
            $min = str_pad(substr($mRaw !== '' ? $mRaw : '00', 0, 2), 2, '0', STR_PAD_LEFT);
            $formattedTime = "{$hour}:{$min}";
            $formattedTimeFull = "{$hour}:{$min}:00";
        }

        if ($cpType === 'stock_warehouse') {
            $numId = (int) $rawCpId;
            if ($numId > 0) {
                try {
                    $upd = $pdo->prepare("UPDATE `stock_locations` SET `open_time` = ? WHERE `id` = ?");
                    $upd->execute([$formattedTimeFull, $numId]);
                } catch (Throwable $e) {
                    // Ignore column error if schema differs
                }
            }
        } elseif ($cpType === 'event_venue') {
            $evRow = fetchAuthorizedEventOrFail(
                $pdo,
                $rawCpId,
                $caller,
                'Event Venue not found.',
                'Permission denied: You can only update call times for events assigned to you.'
            );
            $realCpId = (string) $evRow['id'];
            try {
                $upd = $pdo->prepare("UPDATE `events` SET `call_time` = ? WHERE `id` = ?");
                $upd->execute([$formattedTime, $realCpId]);
            } catch (Throwable $e) {
                // Ignore error if schema differs
            }
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'call_time_updated' => true,
                'updated_call_time' => $formattedTime,
                'updated_cp_type' => $cpType,
                'updated_cp_id' => $rawCpId,
                'is_extended' => ($extendMinutes > 0),
                'extended_by' => $extendMinutes,
                'is_reset' => $resetToDefault,
            ]
        ));
        exit;
    }

function resolveCheckpointByName(PDO $pdo, string $rawName): ?array
{
    $name = trim($rawName);
    if ($name === '') {
        return null;
    }

    // 1. Match Stock Warehouse by exact name or code (case-insensitive)
    $stStmt = $pdo->prepare("
        SELECT `id`, `name`
        FROM `stock_locations`
        WHERE `is_active` = 1
          AND (LOWER(TRIM(`name`)) = LOWER(?) OR LOWER(TRIM(`code`)) = LOWER(?))
        LIMIT 1
    ");
    $stStmt->execute([$name, $name]);
    $stRow = $stStmt->fetch(PDO::FETCH_ASSOC);
    if ($stRow) {
        return [
            'type' => 'stock_warehouse',
            'id' => (string) $stRow['id'],
            'name' => (string) $stRow['name'],
        ];
    }

    // 2. Match Event Venue by title, "title — location", or location (case-insensitive)
    $evStmt = $pdo->prepare("
        SELECT `id`, `title`, `location`
        FROM `events`
        WHERE LOWER(TRIM(`title`)) = LOWER(?)
           OR LOWER(TRIM(CONCAT(`title`, ' — ', COALESCE(`location`, '')))) = LOWER(?)
           OR LOWER(TRIM(CONCAT(`title`, ' - ', COALESCE(`location`, '')))) = LOWER(?)
           OR LOWER(TRIM(COALESCE(`location`, ''))) = LOWER(?)
        ORDER BY `date` DESC, `id` DESC
        LIMIT 1
    ");
    $evStmt->execute([$name, $name, $name, $name]);
    $evRow = $evStmt->fetch(PDO::FETCH_ASSOC);
    if ($evRow) {
        return [
            'type' => 'event_venue',
            'id' => (string) $evRow['id'],
            'name' => (string) $evRow['title'],
        ];
    }

    return null;
}

    if ($action === 'save_event' || $action === 'assign_event_crew') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_event', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_POST['id'] ?? $jsonBody['id'] ?? ''));
        if ($eventId === '0') {
            $eventId = '';
        }
        $titleIn = trim((string) ($_POST['title'] ?? $jsonBody['title'] ?? ''));
        $locationIn = trim((string) ($_POST['location'] ?? $jsonBody['location'] ?? ''));
        $dateIn = trim((string) ($_POST['date'] ?? $jsonBody['date'] ?? ''));
        $startDateIn = trim((string) ($_POST['start_date'] ?? $jsonBody['start_date'] ?? ''));
        $endDateIn = trim((string) ($_POST['end_date'] ?? $jsonBody['end_date'] ?? ''));
        if ($startDateIn === '' && $dateIn !== '') {
            $startDateIn = $dateIn;
        }
        $validStartIn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDateIn) ? $startDateIn : '';
        $validEndIn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDateIn) ? $endDateIn : '';
        if ($validStartIn !== '' && $validEndIn !== '' && $validEndIn < $validStartIn) {
            echo json_encode(['ok' => false, 'error' => 'Event end date cannot be earlier than the start date.']);
            exit;
        }
        $facilityName = trim((string) ($_POST['facility_name'] ?? $jsonBody['facility_name'] ?? $_POST['checkpoint_name'] ?? $jsonBody['checkpoint_name'] ?? ''));
        $rawCallTime = trim((string) ($_POST['call_time'] ?? $jsonBody['call_time'] ?? '08:00'));
        $hasTlIn = array_key_exists('tech_lead', $_POST) || array_key_exists('tech_lead', $jsonBody);
        $techLead = trim((string) ($_POST['tech_lead'] ?? $jsonBody['tech_lead'] ?? ''));
        $hasSmIn = array_key_exists('security_manager', $_POST) || array_key_exists('security_manager', $jsonBody);
        $securityManagerRaw = trim((string) ($_POST['security_manager'] ?? $jsonBody['security_manager'] ?? ''));
        $securityManager = isPlaceholderLeadershipValue($securityManagerRaw) ? '' : $securityManagerRaw;
        $hasSupportCountIn = array_key_exists('support_staff_count', $_POST) || array_key_exists('support_staff_count', $jsonBody);
        $supportCountIn = max(0, min(99, (int) ($_POST['support_staff_count'] ?? $jsonBody['support_staff_count'] ?? 0)));
        $hasSupportNotesIn = array_key_exists('support_notes', $_POST) || array_key_exists('support_notes', $jsonBody);
        $supportNotesIn = trim((string) ($_POST['support_notes'] ?? $jsonBody['support_notes'] ?? ''));
        $hasPmIn = array_key_exists('project_manager', $_POST) || array_key_exists('project_manager', $jsonBody);
        $hasCoordIn = array_key_exists('event_coordinator', $_POST) || array_key_exists('event_coordinator', $jsonBody);
        $projectManager = trim((string) ($_POST['project_manager'] ?? $jsonBody['project_manager'] ?? ''));
        $eventCoordinator = trim((string) ($_POST['event_coordinator'] ?? $jsonBody['event_coordinator'] ?? ''));
        $callerRoleLower = strtolower(trim((string) ($caller['role'] ?? '')));
        $callerDisplayName = trim((string) ($caller['full_name'] ?? $caller['username'] ?? ''));
        $isCallerAdmin = in_array($callerRoleLower, ['admin', 'administrator', 'manager'], true);
        $isCallerTlOnly = !$isCallerAdmin && in_array($callerRoleLower, ['tech_lead', 'technical_lead'], true);
        if ($action === 'save_event' && $eventId === '' && $isCallerTlOnly) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'error' => 'Creating new events is reserved for Project Managers, Event Coordinators, and Administrators. Technical Leads manage Tier 2 approval, call times, and crew staffing on assigned events.',
            ]);
            exit;
        }
        $eventPinRaw = trim((string) ($_POST['terminal_pin'] ?? $jsonBody['terminal_pin'] ?? ''));
        $assignedTechs = $_POST['assigned_technicians'] ?? $jsonBody['assigned_technicians'] ?? [];
        $hasRosterIn = array_key_exists('assigned_roster', $_POST) || array_key_exists('assigned_roster', $jsonBody);
        $hasAssignedTechsIn = array_key_exists('assigned_technicians', $_POST) || array_key_exists('assigned_technicians', $jsonBody) || $hasRosterIn;
        $removeImageIn = ((string) ($_POST['remove_image'] ?? $jsonBody['remove_image'] ?? '0')) === '1';
        $assignedRosterIn = $_POST['assigned_roster'] ?? $jsonBody['assigned_roster'] ?? null;
        if (is_string($assignedRosterIn) && $assignedRosterIn !== '') {
            $decodedRoster = json_decode($assignedRosterIn, true);
            $assignedRosterIn = is_array($decodedRoster) ? $decodedRoster : null;
        }
        $hasRadiusIn = isset($_POST['geofence_radius_m']) || isset($jsonBody['geofence_radius_m']);
        $geofenceRadiusM = max(50, min(5000, (int) ($_POST['geofence_radius_m'] ?? $jsonBody['geofence_radius_m'] ?? 200)));
        $latIn = $_POST['lat'] ?? $jsonBody['lat'] ?? null;
        $lngIn = $_POST['lng'] ?? $jsonBody['lng'] ?? null;
        $hasCoords = ($latIn !== null && $latIn !== '' && $lngIn !== null && $lngIn !== '' && is_numeric($latIn) && is_numeric($lngIn));
        $hasPolicyIn = $isCallerAdmin && (isset($_POST['checkin_policy']) || isset($jsonBody['checkin_policy']));
        $checkinPolicyIn = strtolower(trim((string) ($_POST['checkin_policy'] ?? $jsonBody['checkin_policy'] ?? 'hybrid')));
        if (!in_array($checkinPolicyIn, ['hybrid', 'qr_strict', 'manual_allowed'], true)) {
            $checkinPolicyIn = 'hybrid';
        }
        $hasVisualIn = $isCallerAdmin && (isset($_POST['require_visual_match']) || isset($jsonBody['require_visual_match']));
        $reqVisualIn = ((int) ($_POST['require_visual_match'] ?? $jsonBody['require_visual_match'] ?? 1) === 1) ? 1 : 0;
        $hasReqsIn = array_key_exists('requirements', $_POST) || array_key_exists('requirements', $jsonBody);
        $reqsRawIn = $_POST['requirements'] ?? $jsonBody['requirements'] ?? null;
        $reqsJsonIn = null;
        if ($hasReqsIn) {
            if (is_string($reqsRawIn)) {
                $decReq = json_decode($reqsRawIn, true);
                $reqsRawIn = is_array($decReq) ? $decReq : null;
            }
            if (is_array($reqsRawIn)) {
                $cleanBranches = [];
                foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation', 'Support Staff'] as $bk) {
                    $cleanBranches[$bk] = max(0, min(99, (int) ($reqsRawIn['branches'][$bk] ?? 0)));
                }
                $reqsJsonIn = json_encode([
                    'branches' => $cleanBranches,
                    'notes' => trim((string) ($reqsRawIn['notes'] ?? '')),
                    'support_notes' => $hasSupportNotesIn ? $supportNotesIn : trim((string) ($reqsRawIn['support_notes'] ?? '')),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }
        } elseif (($hasSupportCountIn || $hasSupportNotesIn) && $eventId === '' && ($supportCountIn > 0 || $supportNotesIn !== '')) {
            $cleanBranches = [
                'Video' => 0,
                'Sound' => 0,
                'Lighting' => 0,
                'Electrical' => 0,
                'Rigging' => 0,
                'Interpretation' => 0,
                'Support Staff' => $supportCountIn,
            ];
            $reqsJsonIn = json_encode([
                'branches' => $cleanBranches,
                'notes' => '',
                'support_notes' => $supportNotesIn,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $hasReqsIn = true;
        }

        if ($eventPinRaw !== '' && !preg_match('/^[A-Za-z0-9]{4,12}$/', $eventPinRaw)) {
            echo json_encode(['ok' => false, 'error' => 'Venue Terminal PIN must be 4–12 letters or digits']);
            exit;
        }

        if ($eventId === '' && $facilityName !== '' && $titleIn === '') {
            $resolvedEv = resolveCheckpointByName($pdo, $facilityName);
            if ($resolvedEv && $resolvedEv['type'] === 'event_venue') {
                $eventId = $resolvedEv['id'];
            }
        }

        if (!is_array($assignedTechs)) {
            $assignedTechs = json_decode((string)$assignedTechs, true) ?: [];
        }
        $assignedTechsInt = array_values(array_unique(array_filter(array_map('intval', (array)$assignedTechs))));
        $assignedRosterJson = null;
        if (is_array($assignedRosterIn)) {
            $normDepts = [];
            foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation'] as $dk) {
                $dIds = array_values(array_unique(array_filter(array_map('intval', (array) ($assignedRosterIn['departments'][$dk] ?? [])))));
                $normDepts[$dk] = $dIds;
                $assignedTechsInt = array_merge($assignedTechsInt, $dIds);
            }
            $supportIds = array_values(array_unique(array_filter(array_map('intval', (array) ($assignedRosterIn['support_staff'] ?? [])))));
            $assignedTechsInt = array_values(array_unique(array_merge($assignedTechsInt, $supportIds)));
            $assignedRosterJson = json_encode([
                'project_manager' => trim((string) ($assignedRosterIn['project_manager'] ?? $projectManager)),
                'tech_lead' => trim((string) ($assignedRosterIn['tech_lead'] ?? $techLead)),
                'security_manager' => trim((string) ($assignedRosterIn['security_manager'] ?? $securityManager)),
                'departments' => $normDepts,
                'support_staff' => $supportIds,
            ]);
        }

        // Normalize call time
        $timeParts = explode(':', $rawCallTime);
        $hRaw = preg_replace('/\D/', '', $timeParts[0] ?? '08');
        $mRaw = preg_replace('/\D/', '', $timeParts[1] ?? '00');
        $formattedTime = str_pad($hRaw !== '' ? $hRaw : '08', 2, '0', STR_PAD_LEFT) . ':' . str_pad(substr($mRaw !== '' ? $mRaw : '00', 0, 2), 2, '0', STR_PAD_LEFT);

        $eventDateSafe = $validStartIn !== '' ? $validStartIn : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateIn) ? $dateIn : date('Y-m-d'));
        $eventEndDateSafe = $validEndIn !== '' ? $validEndIn : $eventDateSafe;
        if ($eventEndDateSafe < $eventDateSafe) {
            $eventEndDateSafe = $eventDateSafe;
        }
        $computeEventDuration = static function (string $sDate, string $eDate): array {
            $days = 1;
            try {
                $d1 = new DateTimeImmutable($sDate);
                $d2 = new DateTimeImmutable($eDate);
                $days = max(1, (int) $d1->diff($d2)->days + 1);
            } catch (Throwable $e) {
                $days = 1;
            }
            $label = $days === 1 ? '1 day' : ($days . ' days');
            return [$days, $label];
        };
        [$durationDaysVal, $durationLabelVal] = $computeEventDuration($eventDateSafe, $eventEndDateSafe);
        $syncAssignedUsers = static function (string $realEventId, array $techIds) use ($pdo): void {
            try {
                $crcVal = (string) (is_numeric($realEventId) ? (int) $realEventId : crc32($realEventId));
                $clrStmt = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL WHERE `assigned_checkpoint_type` = 'event_venue' AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?)");
                $clrStmt->execute([$realEventId, $crcVal]);
                if (!empty($techIds)) {
                    $setStmt = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = 'event_venue', `assigned_checkpoint_id` = ? WHERE `id` = ?");
                    foreach ($techIds as $uid) {
                        $setStmt->execute([$realEventId, $uid]);
                    }
                }
            } catch (Throwable $e) {}
        };

        $syncDispatchAssignments = static function (string $realEventId, ?array $rosterArr, array $flatIds, int $actorId, string $actorRole, string $eventTitle) use ($pdo): void {
            try {
                // Build map user_id => list of branches from roster
                $userBranches = [];
                if (is_array($rosterArr)) {
                    foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation'] as $dk) {
                        foreach ((array) ($rosterArr['departments'][$dk] ?? []) as $uRaw) {
                            $uid = (int) $uRaw;
                            if ($uid > 0) {
                                $userBranches[$uid][] = $dk;
                            }
                        }
                    }
                    foreach ((array) ($rosterArr['support_staff'] ?? []) as $uRaw) {
                        $uid = (int) $uRaw;
                        if ($uid > 0 && empty($userBranches[$uid])) {
                            $userBranches[$uid][] = 'Support Staff';
                        }
                    }
                }
                foreach ($flatIds as $fUid) {
                    $uid = (int) $fUid;
                    if ($uid > 0 && empty($userBranches[$uid])) {
                        $dSt = $pdo->prepare("SELECT `department`, `role` FROM `users` WHERE `id` = ? LIMIT 1");
                        $dSt->execute([$uid]);
                        $uRow = $dSt->fetch(PDO::FETCH_ASSOC);
                        $uDept = trim((string) ($uRow['department'] ?? ''));
                        $uDeptLow = strtolower($uDept);
                        $uRole = strtolower(trim((string) ($uRow['role'] ?? '')));
                        if (in_array($uRole, ['driver', 'operations_crew', 'operations', 'runner', 'venue_crew', 'security', 'cleaning', 'catering', 'logistics', 'support_staff', 'support', 'decorator'], true) || str_contains($uDeptLow, 'support') || $uDeptLow === 'scurt') {
                            $userBranches[$uid][] = 'Support Staff';
                        } elseif (str_contains($uDeptLow, 'video') || $uDeptLow === 'vid') {
                            $userBranches[$uid][] = 'Video';
                        } elseif (str_contains($uDeptLow, 'sound') || str_contains($uDeptLow, 'audio') || $uDeptLow === 'snd') {
                            $userBranches[$uid][] = 'Sound';
                        } elseif (str_contains($uDeptLow, 'light') || $uDeptLow === 'lgt') {
                            $userBranches[$uid][] = 'Lighting';
                        } elseif (str_contains($uDeptLow, 'elect') || $uDeptLow === 'elc') {
                            $userBranches[$uid][] = 'Electrical';
                        } elseif (str_contains($uDeptLow, 'rig')) {
                            $userBranches[$uid][] = 'Rigging';
                        } elseif (str_contains($uDeptLow, 'interp') || $uDeptLow === 'int') {
                            $userBranches[$uid][] = 'Interpretation';
                        } else {
                            $userBranches[$uid][] = $uDept !== '' ? $uDept : 'Sound';
                        }
                    }
                }

                $targetIds = array_map('intval', array_keys($userBranches));
                $existingSt = $pdo->prepare("SELECT `user_id`, `branch_dept` FROM `event_crew_assignments` WHERE `event_id` = ?");
                $existingSt->execute([$realEventId]);
                $existingRows = $existingSt->fetchAll(PDO::FETCH_ASSOC);
                $existingIds = [];
                $existingSupportIds = [];
                foreach ($existingRows as $exRow) {
                    $exUid = (int) ($exRow['user_id'] ?? 0);
                    if ($exUid <= 0) continue;
                    $existingIds[] = $exUid;
                    if (strcasecmp(trim((string) ($exRow['branch_dept'] ?? '')), 'Support Staff') === 0) {
                        $existingSupportIds[] = $exUid;
                    }
                }
                $preserveExistingSupport = in_array(strtolower(trim($actorRole)), ['tech_lead', 'technical_lead'], true);

                $removedIds = array_diff($existingIds, $targetIds);
                if ($preserveExistingSupport && !empty($existingSupportIds)) {
                    $removedIds = array_diff($removedIds, $existingSupportIds);
                }
                if (!empty($removedIds)) {
                    $delSt = $pdo->prepare("DELETE FROM `event_crew_assignments` WHERE `event_id` = ? AND `user_id` = ?");
                    foreach ($removedIds as $remId) {
                        $delSt->execute([$realEventId, $remId]);
                    }
                }

                $upsertSt = $pdo->prepare("
                    INSERT INTO `event_crew_assignments` (`event_id`, `user_id`, `branch_dept`, `assigned_by_id`, `confirmation_status`)
                    VALUES (?, ?, ?, ?, 'pending')
                    ON DUPLICATE KEY UPDATE `branch_dept` = VALUES(`branch_dept`)
                ");
                $newlyAddedCount = 0;
                foreach ($targetIds as $uid) {
                    $brLabel = substr(implode(' / ', array_values(array_unique($userBranches[$uid]))), 0, 48);
                    if (!in_array($uid, $existingIds, true)) {
                        $newlyAddedCount++;
                    }
                    $upsertSt->execute([$realEventId, $uid, $brLabel, $actorId]);
                }

                if ($newlyAddedCount > 0) {
                    logEventDispatchAction(
                        $pdo,
                        $realEventId,
                        $actorId,
                        $actorRole,
                        'crew_assigned',
                        "Assigned {$newlyAddedCount} crew member(s) to {$eventTitle} (awaiting confirmation)",
                        ['assigned_count' => count($targetIds), 'newly_added' => $newlyAddedCount]
                    );
                } else {
                    logEventDispatchAction(
                        $pdo,
                        $realEventId,
                        $actorId,
                        $actorRole,
                        'event_updated',
                        "Updated event roster/settings for {$eventTitle}",
                        ['assigned_count' => count($targetIds)]
                    );
                }
                recalculateEventDispatchStatus($pdo, $realEventId);
            } catch (Throwable $e) {}
        };

        // Handle Event Venue Image Upload
        $uploadedEventImagePath = null;
        if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $dir = __DIR__ . '/uploads/events';
                if (!is_dir($dir)) mkdir($dir, 0777, true);
                $fileName = 'ev_' . time() . '_' . substr(md5(uniqid()), 0, 8) . '.' . $ext;
                $dest = $dir . '/' . $fileName;
                if (move_uploaded_file($_FILES['image']['tmp_name'], $dest)) {
                    $uploadedEventImagePath = 'uploads/events/' . $fileName;
                }
            }
        }

        $msg = 'Event updated successfully';
        $isRealPmIn = !isPlaceholderLeadershipValue($projectManager);
        $isRealCoordIn = !isPlaceholderLeadershipValue($eventCoordinator);
        if (!$isRealPmIn && $isRealCoordIn) {
            $projectManager = $eventCoordinator;
            $isRealPmIn = true;
        }
        if (!$isRealPmIn) {
            $projectManager = '';
        }
        $eventCoordinator = '';
        if ($eventId === '') {
            if (in_array($callerRoleLower, ['project_manager', 'event_coordinator'], true) && $callerDisplayName !== '') {
                $projectManager = $callerDisplayName;
                $eventCoordinator = '';
                $isRealPmIn = true;
            }
            if ($isCallerTlOnly && $callerDisplayName !== '') {
                $techLead = $callerDisplayName;
            }
            if ($isCallerTlOnly && !$isRealPmIn) {
                echo json_encode(['ok' => false, 'error' => 'Please select a Project Manager for this event.']);
                exit;
            }
        }
        if ($eventId !== '') {
            $existingEvRow = fetchAuthorizedEventOrFail(
                $pdo,
                $eventId,
                $caller,
                'Event not found or already deleted.',
                'Permission denied: You can only edit events assigned to you.'
            );
            $realEventId = (string) $existingEvRow['id'];
            if (((int) ($existingEvRow['is_active'] ?? 1) === 0) && !$isCallerAdmin) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'This event is currently disabled. Only an Administrator can re-enable or delete it.']);
                exit;
            }
            $oldPmRaw = trim((string) ($existingEvRow['project_manager'] ?? ''));
            $oldCoordRaw = trim((string) ($existingEvRow['event_coordinator'] ?? ''));
            $oldPmEffective = !isPlaceholderLeadershipValue($oldPmRaw)
                ? $oldPmRaw
                : (!isPlaceholderLeadershipValue($oldCoordRaw) ? $oldCoordRaw : '');
            $effPmVal = $hasPmIn
                ? $projectManager
                : ($oldPmEffective !== '' ? $oldPmEffective : $oldPmRaw);
            $effCoordVal = '';
            $effPmIsReal = !isPlaceholderLeadershipValue($effPmVal);
            if (!$isCallerAdmin && $hasPmIn && !$effPmIsReal && $oldPmEffective !== '') {
                echo json_encode(['ok' => false, 'error' => 'Please select a Project Manager for this event.']);
                exit;
            }
            $oldTechLead = trim((string) ($existingEvRow['tech_lead'] ?? ''));
            $oldSecurityManager = trim((string) ($existingEvRow['security_manager'] ?? ''));
            $oldSmEffective = isPlaceholderLeadershipValue($oldSecurityManager) ? '' : $oldSecurityManager;
            $effSecurityManager = $hasSmIn ? $securityManager : $oldSmEffective;
            $securityManagerChanged = $hasSmIn && (strcasecmp($effSecurityManager, $oldSmEffective) !== 0);
            $hasExistingTechLead = !isPlaceholderLeadershipValue($oldTechLead);
            // Preserve existing Security Manager & confirmed Support Staff when a Tech Lead updates technical branches
            if ($isCallerTlOnly && ($hasRosterIn || $hasAssignedTechsIn)) {
                $existingRosterDec = json_decode((string) ($existingEvRow['assigned_roster_json'] ?? ''), true);
                $existingSupportPool = is_array($existingRosterDec)
                    ? array_values(array_unique(array_filter(array_map('intval', (array) ($existingRosterDec['support_staff'] ?? [])))))
                    : [];
                try {
                    $exSupSt = $pdo->prepare("SELECT `user_id` FROM `event_crew_assignments` WHERE `event_id` = ? AND `branch_dept` = 'Support Staff'");
                    $exSupSt->execute([$realEventId]);
                    $existingSupportPool = array_values(array_unique(array_merge($existingSupportPool, array_map('intval', $exSupSt->fetchAll(PDO::FETCH_COLUMN)))));
                } catch (Throwable $e) {}
                if (!empty($existingSupportPool)) {
                    $assignedTechsInt = array_values(array_unique(array_merge($assignedTechsInt, $existingSupportPool)));
                    if (is_array($assignedRosterIn)) {
                        $assignedRosterIn['support_staff'] = $existingSupportPool;
                        $assignedRosterIn['security_manager'] = $effSecurityManager;
                        $normDeptsKeep = [];
                        foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation'] as $dk) {
                            $normDeptsKeep[$dk] = array_values(array_unique(array_filter(array_map('intval', (array) ($assignedRosterIn['departments'][$dk] ?? [])))));
                        }
                        $preservedRosterPayload = [
                            'project_manager' => trim((string) ($assignedRosterIn['project_manager'] ?? $effPmVal)),
                            'tech_lead' => trim((string) ($assignedRosterIn['tech_lead'] ?? ($techLead !== '' ? $techLead : $oldTechLead))),
                            'security_manager' => $effSecurityManager,
                            'departments' => $normDeptsKeep,
                            'support_staff' => $existingSupportPool,
                        ];
                        if (is_array($existingRosterDec)) {
                            foreach (['support_roster_confirmed', 'support_roster_confirmed_at', 'support_roster_confirmed_by', 'support_roster_confirmed_by_name', 'tech_confirm_mode', 'tech_confirmed_on_behalf_ids', 'tech_confirmed_on_behalf_by', 'tech_confirmed_on_behalf_by_name', 'tech_confirmed_on_behalf_at', 'tech_confirmed_on_behalf_note', 'event_timer'] as $rk) {
                                if (array_key_exists($rk, $existingRosterDec)) {
                                    $preservedRosterPayload[$rk] = $existingRosterDec[$rk];
                                }
                            }
                        }
                        $assignedRosterJson = json_encode($preservedRosterPayload);
                    }
                }
            } elseif ($hasRosterIn && is_array($assignedRosterIn) && !$hasSmIn && $effSecurityManager !== '') {
                $decCurRoster = json_decode((string) ($assignedRosterJson ?? ''), true);
                if (is_array($decCurRoster) && empty($decCurRoster['security_manager'])) {
                    $decCurRoster['security_manager'] = $effSecurityManager;
                    $assignedRosterJson = json_encode($decCurRoster);
                }
            }
            // Merge optional Create Event Support Staff headcount & notes into existing requirements_json without wiping technical branches
            if (!$hasReqsIn && ($hasSupportCountIn || $hasSupportNotesIn)) {
                $existingReqsDec = json_decode((string) ($existingEvRow['requirements_json'] ?? ''), true);
                if (!is_array($existingReqsDec)) {
                    $existingReqsDec = ['branches' => [], 'notes' => '', 'support_notes' => ''];
                }
                $mergedBranches = [];
                foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation', 'Support Staff'] as $bk) {
                    $mergedBranches[$bk] = max(0, min(99, (int) ($existingReqsDec['branches'][$bk] ?? 0)));
                }
                if ($hasSupportCountIn) {
                    $mergedBranches['Support Staff'] = $supportCountIn;
                }
                $mergedSupportNotes = $hasSupportNotesIn ? $supportNotesIn : trim((string) ($existingReqsDec['support_notes'] ?? ''));
                $hasAnyBranchReq = array_sum($mergedBranches) > 0 || trim((string) ($existingReqsDec['notes'] ?? '')) !== '' || $mergedSupportNotes !== '';
                if ($hasAnyBranchReq || !empty($existingEvRow['requirements_json'])) {
                    $reqsJsonIn = json_encode([
                        'branches' => $mergedBranches,
                        'notes' => trim((string) ($existingReqsDec['notes'] ?? '')),
                        'support_notes' => $mergedSupportNotes,
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    $hasReqsIn = true;
                }
            }
            $hasCreatorKnown = !empty($existingEvRow['created_by_id']) || !empty($existingEvRow['requirements_sent_by']);
            if (!$isCallerAdmin) {
                if ($hasTlIn && $hasExistingTechLead && ($techLead === '' || strcasecmp($techLead, $oldTechLead) !== 0)) {
                    http_response_code(403);
                    echo json_encode(['ok' => false, 'error' => 'Assigned Technical Lead is already locked and cannot be reassigned.']);
                    exit;
                }
                if ($hasPmIn && strcasecmp($effPmVal, $oldPmEffective) !== 0) {
                    http_response_code(403);
                    echo json_encode(['ok' => false, 'error' => $hasCreatorKnown && $oldPmEffective !== ''
                        ? 'Assigned Project Manager is locked because the event creator is recorded.'
                        : 'Project Manager is locked after event creation and cannot be reassigned.']);
                    exit;
                }
                if ($securityManagerChanged) {
                    http_response_code(403);
                    echo json_encode(['ok' => false, 'error' => 'Security Manager (Tier 4) is locked after event creation and cannot be reassigned.']);
                    exit;
                }
            }
            $evTitleFinal = $titleIn !== '' ? $titleIn : (string) ($existingEvRow['title'] ?? ('Event #' . $realEventId));
            $existingStart = trim((string) ($existingEvRow['start_date'] ?? $existingEvRow['date'] ?? ''));
            $existingEnd = trim((string) ($existingEvRow['end_date'] ?? ''));
            $effStart = $validStartIn !== '' ? $validStartIn : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $existingStart) ? $existingStart : $eventDateSafe);
            $effEnd = $validEndIn !== '' ? $validEndIn : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $existingEnd) ? $existingEnd : $effStart);
            if ($validEndIn !== '' && $effEnd < $effStart) {
                echo json_encode(['ok' => false, 'error' => 'Event end date cannot be earlier than the start date.']);
                exit;
            }
            if ($effEnd < $effStart) {
                $effEnd = $effStart;
            }
            [$effDurDays, $effDurLabel] = $computeEventDuration($effStart, $effEnd);
            $setClauses = [
                "`title` = CASE WHEN ? != '' THEN ? ELSE `title` END",
                "`location` = CASE WHEN ? != '' THEN ? ELSE `location` END",
                "`date` = ?",
                "`start_date` = ?",
                "`end_date` = ?",
                "`duration_days` = ?",
                "`duration_label` = ?",
                "`call_time` = ?",
                "`tech_lead` = CASE WHEN ? != '' THEN ? ELSE `tech_lead` END",
                "`security_manager` = ?",
                "`project_manager` = ?",
                "`event_coordinator` = ?",
                "`terminal_pin` = CASE WHEN ? != '' THEN ? ELSE `terminal_pin` END",
            ];
            $updParams = [
                $titleIn, $titleIn,
                $locationIn, $locationIn,
                $effStart,
                $effStart,
                $effEnd,
                $effDurDays,
                $effDurLabel,
                $formattedTime,
                $techLead, $techLead,
                $effSecurityManager,
                $effPmVal,
                $effCoordVal,
                $eventPinRaw, $eventPinRaw,
            ];
            if ($hasAssignedTechsIn) {
                $setClauses[] = "`assigned_technician` = ?";
                $updParams[] = json_encode($assignedTechsInt);
            }
            if ($hasRosterIn && $assignedRosterJson !== null) {
                $setClauses[] = "`assigned_roster_json` = ?";
                $updParams[] = $assignedRosterJson;
            }
            if ($hasRadiusIn) {
                $setClauses[] = "`geofence_radius_m` = ?";
                $updParams[] = $geofenceRadiusM;
            }
            if ($hasCoords) {
                $setClauses[] = "`lat` = ?, `lng` = ?";
                $updParams[] = (float) $latIn;
                $updParams[] = (float) $lngIn;
            }
            if ($hasPolicyIn) {
                $setClauses[] = "`checkin_policy` = ?";
                $updParams[] = $checkinPolicyIn;
            }
            if ($hasVisualIn) {
                $setClauses[] = "`require_visual_match` = ?";
                $updParams[] = $reqVisualIn;
            }
            if ($hasReqsIn && $reqsJsonIn !== null) {
                $setClauses[] = "`requirements_json` = ?, `requirements_sent_by` = ?, `requirements_sent_at` = NOW()";
                $updParams[] = $reqsJsonIn;
                $updParams[] = (int) ($caller['id'] ?? 1);
            }
            $oldTechLead = trim((string) ($existingEvRow['tech_lead'] ?? ''));
            $effTechLead = $techLead !== '' ? $techLead : $oldTechLead;
            $curDispatchStatus = strtolower(trim((string) ($existingEvRow['dispatch_status'] ?? 'draft')));
            $hasEffTechLead = ($effTechLead !== '' && strtolower($effTechLead) !== 'tech lead');
            $techLeadChanged = ($techLead !== '' && strcasecmp($techLead, $oldTechLead) !== 0);
            $isTlOrAdminCaller = in_array($callerRoleLower, ['admin', 'administrator', 'manager', 'tech_lead', 'technical_lead'], true);
            $callerMatchesTl = $isCallerAdmin
                || !$hasEffTechLead
                || ($callerDisplayName !== '' && strcasecmp($callerDisplayName, $effTechLead) === 0);
            $crewAssignedNow = ($hasRosterIn || ($hasAssignedTechsIn && !empty($assignedTechsInt)) || $action === 'assign_event_crew')
                && !empty($assignedTechsInt);

            if ($techLeadChanged && !($isTlOrAdminCaller && $crewAssignedNow && $callerMatchesTl)) {
                $setClauses[] = "`tech_lead_approved` = 0, `tech_lead_approved_by` = NULL, `tech_lead_approved_at` = NULL, `tech_lead_approval_note` = NULL";
            } elseif ($isTlOrAdminCaller && $crewAssignedNow && $callerMatchesTl && ((int) ($existingEvRow['tech_lead_approved'] ?? 0) !== 1)) {
                $setClauses[] = "`tech_lead_approved` = 1, `tech_lead_approved_by` = ?, `tech_lead_approved_at` = NOW()";
                $updParams[] = (int) ($caller['id'] ?? 1);
            }
            if ($securityManagerChanged) {
                $setClauses[] = "`security_manager_approved` = 0, `security_manager_approved_by` = NULL, `security_manager_approved_at` = NULL, `security_manager_approval_note` = NULL";
            }

            if ($hasEffTechLead && ((int) ($existingEvRow['tech_lead_approved'] ?? 0) !== 1) && !($isTlOrAdminCaller && $crewAssignedNow && $callerMatchesTl)) {
                $setClauses[] = "`dispatch_status` = 'awaiting_approval_from_tech_lead'";
            } elseif ($hasReqsIn && $reqsJsonIn !== null && !$hasEffTechLead && ($curDispatchStatus === '' || $curDispatchStatus === 'draft')) {
                $setClauses[] = "`dispatch_status` = 'requirements_sent'";
            }
            if ($uploadedEventImagePath !== null) {
                $oldImg = trim((string) ($existingEvRow['image'] ?? ''));
                if ($oldImg !== '' && str_starts_with($oldImg, 'uploads/events/') && is_file(__DIR__ . '/' . $oldImg)) {
                    @unlink(__DIR__ . '/' . $oldImg);
                }
                $setClauses[] = "`image` = ?";
                $updParams[] = $uploadedEventImagePath;
            } elseif ($removeImageIn) {
                $oldImg = trim((string) ($existingEvRow['image'] ?? ''));
                if ($oldImg !== '' && str_starts_with($oldImg, 'uploads/events/') && is_file(__DIR__ . '/' . $oldImg)) {
                    @unlink(__DIR__ . '/' . $oldImg);
                }
                $setClauses[] = "`image` = NULL";
            }
            $updParams[] = $realEventId;
            $stmtUpd = $pdo->prepare("UPDATE `events` SET " . implode(', ', $setClauses) . " WHERE `id` = ?");
            $stmtUpd->execute($updParams);
            if ($hasAssignedTechsIn) {
                $syncAssignedUsers($realEventId, $assignedTechsInt);
            }
            if ($hasRosterIn || ($hasAssignedTechsIn && !empty($assignedTechsInt)) || $action === 'assign_event_crew') {
                $syncDispatchAssignments(
                    $realEventId,
                    is_array($assignedRosterIn) ? $assignedRosterIn : null,
                    $assignedTechsInt,
                    (int) ($caller['id'] ?? 1),
                    (string) ($caller['role'] ?? 'admin'),
                    $evTitleFinal
                );
            } else {
                recalculateEventDispatchStatus($pdo, $realEventId);
                try {
                    $leadNotes = [];
                    if ($techLeadChanged) {
                        $leadNotes[] = "Tech Lead: " . ($oldTechLead !== '' ? $oldTechLead : 'Unassigned') . " → {$effTechLead}";
                    }
                    if ($securityManagerChanged) {
                        $leadNotes[] = "Security Manager: " . ($oldSecurityManager !== '' ? $oldSecurityManager : 'None') . " → " . ($effSecurityManager !== '' ? $effSecurityManager : 'None');
                    }
                    if (strcasecmp($oldPmRaw, $effPmVal) !== 0) {
                        $leadNotes[] = "PM: " . ($oldPmRaw !== '' ? $oldPmRaw : 'None') . " → " . ($effPmVal !== '' ? $effPmVal : 'None');
                    }
                    if (strcasecmp($oldCoordRaw, $effCoordVal) !== 0) {
                        $leadNotes[] = "Coordinator: " . ($oldCoordRaw !== '' ? $oldCoordRaw : 'None') . " → " . ($effCoordVal !== '' ? $effCoordVal : 'None');
                    }
                    $updSummary = "Updated event \"{$evTitleFinal}\" ({$effStart} → {$effEnd}, {$effDurLabel})"
                        . (!empty($leadNotes) ? ' · Reassigned [' . implode('; ', $leadNotes) . ']' : '');
                    logEventDispatchAction(
                        $pdo,
                        $realEventId,
                        (int) ($caller['id'] ?? 1),
                        (string) ($caller['role'] ?? 'admin'),
                        !empty($leadNotes) ? 'leadership_reassigned' : 'event_updated',
                        $updSummary,
                        ['start_date' => $effStart, 'end_date' => $effEnd, 'duration_days' => $effDurDays, 'lead_changes' => $leadNotes]
                    );
                } catch (Throwable $e) {}
            }
            $eventId = $realEventId;
            $msg = "Event \"{$evTitleFinal}\" updated successfully.";
        } else {
            if ($titleIn === '') {
                echo json_encode(['ok' => false, 'error' => 'Event Venue title is required.']);
                exit;
            }
            $maxId = 1004;
            try {
                foreach (['events' => 'id', 'event_dept_confirmations' => 'event_id', 'event_crew_assignments' => 'event_id', 'event_support_requests' => 'event_id', 'event_dispatch_logs' => 'event_id'] as $tbl => $col) {
                    foreach ($pdo->query("SELECT DISTINCT `{$col}` FROM `{$tbl}`")->fetchAll(PDO::FETCH_COLUMN) as $existingEvId) {
                        if (is_numeric($existingEvId)) {
                            $maxId = max($maxId, (int) $existingEvId);
                        }
                    }
                }
            } catch (Throwable $e) {}
            $newEventId = (string) ($maxId + 1);
            try {
                $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('events_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
            } catch (Throwable $e) {}
            $newLoc = $locationIn !== '' ? $locationIn : 'Kigali Event Venue';
            $newPin = $eventPinRaw !== '' ? $eventPinRaw : '1234';
            $hasAssignedTechLead = ($techLead !== '' && strtolower($techLead) !== 'tech lead');
            $hasAssignedSecurityManager = ($securityManager !== '' && !isPlaceholderLeadershipValue($securityManager));
            $isTlOrAdminCreator = in_array($callerRoleLower, ['admin', 'administrator', 'manager', 'tech_lead', 'technical_lead'], true);
            $creatorMatchesTl = $isCallerAdmin
                || !$hasAssignedTechLead
                || ($callerDisplayName !== '' && strcasecmp($callerDisplayName, $techLead) === 0);
            $initTechLeadApproved = ($hasAssignedTechLead && $isTlOrAdminCreator && !empty($assignedTechsInt) && $creatorMatchesTl) ? 1 : 0;
            if ($hasAssignedTechLead) {
                $initDispatchStatus = $initTechLeadApproved === 1
                    ? ($hasAssignedSecurityManager ? 'awaiting_approval_from_security_manager' : 'staffing_in_progress')
                    : 'awaiting_approval_from_tech_lead';
            } elseif ($hasAssignedSecurityManager) {
                $initDispatchStatus = 'awaiting_approval_from_security_manager';
            } elseif ($hasReqsIn && $reqsJsonIn !== null) {
                $initDispatchStatus = 'requirements_sent';
            } else {
                $initDispatchStatus = 'draft';
            }
            $stmtIns = $pdo->prepare("
                INSERT INTO `events` (`id`, `title`, `location`, `date`, `start_date`, `end_date`, `duration_days`, `duration_label`, `call_time`, `project_manager`, `event_coordinator`, `tech_lead`, `security_manager`, `assigned_technician`, `assigned_roster_json`, `geofence_radius_m`, `lat`, `lng`, `terminal_pin`, `image`, `checkin_policy`, `require_visual_match`, `requirements_json`, `dispatch_status`, `requirements_sent_by`, `requirements_sent_at`, `tech_lead_approved`, `tech_lead_approved_by`, `tech_lead_approved_at`, `created_by_id`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmtIns->execute([
                $newEventId,
                $titleIn,
                $newLoc,
                $eventDateSafe,
                $eventDateSafe,
                $eventEndDateSafe,
                $durationDaysVal,
                $durationLabelVal,
                $formattedTime,
                $projectManager !== '' ? $projectManager : ($isCallerAdmin ? '' : 'Operations PM'),
                '',
                $techLead !== '' ? $techLead : 'Tech Lead',
                $securityManager,
                json_encode($assignedTechsInt),
                $assignedRosterJson,
                $geofenceRadiusM,
                $hasCoords ? (float) $latIn : null,
                $hasCoords ? (float) $lngIn : null,
                $newPin,
                $uploadedEventImagePath,
                $checkinPolicyIn,
                $reqVisualIn,
                $reqsJsonIn,
                $initDispatchStatus,
                ($hasReqsIn && $reqsJsonIn !== null) ? (int) ($caller['id'] ?? 1) : null,
                ($hasReqsIn && $reqsJsonIn !== null) ? date('Y-m-d H:i:s') : null,
                $initTechLeadApproved,
                $initTechLeadApproved === 1 ? (int) ($caller['id'] ?? 1) : null,
                $initTechLeadApproved === 1 ? date('Y-m-d H:i:s') : null,
                (int) ($caller['id'] ?? 1),
            ]);
            $eventId = $newEventId;
            $syncAssignedUsers($newEventId, $assignedTechsInt);
            $createdSummary = "Created event venue \"{$titleIn}\" ({$newLoc}) at {$formattedTime}";
            if ($initDispatchStatus === 'awaiting_approval_from_tech_lead') {
                $createdSummary .= " — Awaiting approval from Tech Lead ({$techLead})";
            } elseif ($initTechLeadApproved === 1 && $hasAssignedTechLead) {
                $createdSummary .= " — Approved & staffed by Tech Lead ({$techLead})";
            }
            if ($hasAssignedSecurityManager) {
                $createdSummary .= " · Tier 4 Support assigned to Security Manager ({$securityManager})";
            }
            logEventDispatchAction(
                $pdo,
                $newEventId,
                (int) ($caller['id'] ?? 1),
                (string) ($caller['role'] ?? 'project_manager'),
                'event_created',
                $createdSummary,
                ['checkin_policy' => $checkinPolicyIn, 'has_requirements' => ($reqsJsonIn !== null), 'dispatch_status' => $initDispatchStatus, 'security_manager' => $securityManager]
            );
            if (!empty($assignedTechsInt) || is_array($assignedRosterIn)) {
                $syncDispatchAssignments(
                    $newEventId,
                    is_array($assignedRosterIn) ? $assignedRosterIn : null,
                    $assignedTechsInt,
                    (int) ($caller['id'] ?? 1),
                    (string) ($caller['role'] ?? 'project_manager'),
                    $titleIn
                );
            } else {
                recalculateEventDispatchStatus($pdo, $newEventId);
            }
            $msg = "Event Venue \"{$titleIn}\" created successfully.";
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => $msg,
                'event_id' => $eventId,
                'call_time' => $formattedTime,
                'assigned_technicians' => $assignedTechsInt,
                'assigned_count' => count($assignedTechsInt),
            ]
        ));
        exit;
    }

    if ($action === 'delete_event') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_event', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_POST['id'] ?? $jsonBody['id'] ?? ''));
        if ($eventId === '') {
            echo json_encode(['ok' => false, 'error' => 'Event Venue ID is required.']);
            exit;
        }
        $row = fetchAuthorizedEventOrFail(
            $pdo,
            $eventId,
            $caller,
            'Event Venue not found.',
            'Permission denied: You can only delete events assigned to you.'
        );
        $realId = (string) $row['id'];
        $oldImg = trim((string) ($row['image'] ?? ''));
        if ($oldImg !== '' && str_starts_with($oldImg, 'uploads/events/') && is_file(__DIR__ . '/' . $oldImg)) {
            @unlink(__DIR__ . '/' . $oldImg);
        }
        $crcVal = (string) (is_numeric($realId) ? (int) $realId : crc32($realId));
        try {
            $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL WHERE `assigned_checkpoint_type` = 'event_venue' AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?)")->execute([$realId, $crcVal]);
            $pdo->prepare("DELETE FROM `event_dept_confirmations` WHERE `event_id` = ?")->execute([$realId]);
            $pdo->prepare("DELETE FROM `event_crew_assignments` WHERE `event_id` = ?")->execute([$realId]);
            $pdo->prepare("DELETE FROM `event_support_requests` WHERE `event_id` = ?")->execute([$realId]);
            $pdo->prepare("DELETE FROM `event_dispatch_logs` WHERE `event_id` = ?")->execute([$realId]);
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('events_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        } catch (Throwable $e) {}
        $pdo->prepare("DELETE FROM `events` WHERE `id` = ?")->execute([$realId]);

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'deleted_event_id' => $realId,
                'message' => 'Deleted Event "' . (string) ($row['title'] ?? $realId) . '".',
            ]
        ));
        exit;
    }

    if ($action === 'disable_event') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('disable_event', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_POST['id'] ?? $jsonBody['id'] ?? ''));
        $reason = trim((string) ($_POST['reason'] ?? $jsonBody['reason'] ?? ''));
        if ($eventId === '') {
            echo json_encode(['ok' => false, 'error' => 'Event Venue ID is required.']);
            exit;
        }
        if (strlen($reason) < 3) {
            echo json_encode(['ok' => false, 'error' => 'Please enter a clear reason (at least 3 characters) for disabling this event.']);
            exit;
        }
        $row = fetchAuthorizedEventOrFail(
            $pdo,
            $eventId,
            $caller,
            'Event Venue not found.',
            'Permission denied: You can only disable events assigned to you.'
        );
        if ((int) ($row['is_active'] ?? 1) === 0) {
            echo json_encode(['ok' => false, 'error' => 'This event is already disabled.']);
            exit;
        }
        $realId = (string) $row['id'];
        $evTitle = (string) ($row['title'] ?? ('Event #' . $realId));
        $actorId = (int) ($caller['id'] ?? 1);
        $actorName = trim((string) ($caller['full_name'] ?? $caller['username'] ?? 'Staff'));
        $actorRole = strtolower(trim((string) ($caller['role'] ?? 'tech_lead')));
        $actorRoleDisplay = formatRoleDisplay($actorRole);

        $pdo->prepare("
            UPDATE `events`
            SET `is_active` = 0,
                `disabled_reason` = ?,
                `disabled_by_id` = ?,
                `disabled_by_name` = ?,
                `disabled_by_role` = ?,
                `disabled_at` = NOW()
            WHERE `id` = ?
        ")->execute([$reason, $actorId, $actorName, $actorRole, $realId]);

        logEventDispatchAction(
            $pdo,
            $realId,
            $actorId,
            $actorRole,
            'event_disabled',
            "Disabled event \"{$evTitle}\" by {$actorName} ({$actorRoleDisplay}) — Reason: {$reason}",
            ['reason' => $reason, 'disabled_by_name' => $actorName, 'disabled_by_role' => $actorRoleDisplay]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'disabled_event_id' => $realId,
                'message' => "Disabled Event \"{$evTitle}\". Administrators have been notified with your reason.",
            ]
        ));
        exit;
    }

    if ($action === 'enable_event') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('enable_event', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $eventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? $_POST['id'] ?? $jsonBody['id'] ?? ''));
        if ($eventId === '') {
            echo json_encode(['ok' => false, 'error' => 'Event Venue ID is required.']);
            exit;
        }
        $row = fetchAuthorizedEventOrFail(
            $pdo,
            $eventId,
            $caller,
            'Event Venue not found.',
            'Permission denied.'
        );
        $realId = (string) $row['id'];
        $evTitle = (string) ($row['title'] ?? ('Event #' . $realId));
        $actorId = (int) ($caller['id'] ?? 1);
        $actorName = trim((string) ($caller['full_name'] ?? $caller['username'] ?? 'Administrator'));
        $actorRole = strtolower(trim((string) ($caller['role'] ?? 'admin')));

        $pdo->prepare("
            UPDATE `events`
            SET `is_active` = 1,
                `disabled_reason` = NULL,
                `disabled_by_id` = NULL,
                `disabled_by_name` = NULL,
                `disabled_by_role` = NULL,
                `disabled_at` = NULL
            WHERE `id` = ?
        ")->execute([$realId]);

        logEventDispatchAction(
            $pdo,
            $realId,
            $actorId,
            $actorRole,
            'event_enabled',
            "Re-enabled event \"{$evTitle}\" by {$actorName} (Administrator)",
            ['is_active' => 1]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'enabled_event_id' => $realId,
                'message' => "Re-enabled Event \"{$evTitle}\".",
            ]
        ));
        exit;
    }

    if ($action === 'allocate_personnel') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_event', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $facilityName = trim((string) ($_POST['facility_name'] ?? $jsonBody['facility_name'] ?? $_POST['checkpoint_name'] ?? $jsonBody['checkpoint_name'] ?? $_POST['target_name'] ?? $jsonBody['target_name'] ?? ''));
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'event_venue'));
        $cpId = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? '1'));

        if ($facilityName !== '') {
            $resolved = resolveCheckpointByName($pdo, $facilityName);
            if (!$resolved) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => "No stock warehouse or event venue found matching '{$facilityName}'."]);
                exit;
            }
            $cpType = $resolved['type'];
            $cpId = $resolved['id'];
        }

        $userIds = $_POST['user_ids'] ?? $jsonBody['user_ids'] ?? [];
        if (!is_array($userIds)) {
            $userIds = json_decode((string)$userIds, true) ?: [];
        }
        $userIds = array_values(array_unique(array_filter(array_map('intval', (array)$userIds))));
        $notes = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? 'Real-time allocation via Map Radar'));

        if ($cpType === 'event_venue' && !empty($userIds)) {
            $ev = fetchAuthorizedEventOrFail(
                $pdo,
                $cpId,
                $caller,
                'Event Venue not found.',
                'Permission denied: You can only allocate personnel to events assigned to you.'
            );
            try {
                $realEventId = (string) $ev['id'];
                $existing = [];
                $rawAssigned = trim((string)($ev['assigned_technician'] ?? ''));
                if ($rawAssigned !== '') {
                    $dec = json_decode($rawAssigned, true);
                    if (is_array($dec)) {
                        $existing = $dec;
                    }
                }
                $merged = array_values(array_unique(array_merge($existing, $userIds)));
                $upd = $pdo->prepare("UPDATE `events` SET `assigned_technician` = ? WHERE `id` = ?");
                $upd->execute([json_encode($merged), $realEventId]);

                $crcVal = (string) (is_numeric($realEventId) ? (int)$realEventId : crc32($realEventId));
                $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = 'event_venue', `assigned_checkpoint_id` = ? WHERE `id` = ?");
                foreach ($userIds as $uid) {
                    $updUser->execute([$realEventId, $uid]);
                }
            } catch (Throwable $e) {}
        } elseif ($cpType === 'stock_warehouse' && !empty($userIds)) {
            try {
                $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = 'stock_warehouse', `assigned_checkpoint_id` = ? WHERE `id` = ?");
                foreach ($userIds as $uid) {
                    $updUser->execute([$cpId, $uid]);
                }
            } catch (Throwable $e) {}
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => 'Personnel allocated successfully in real time',
                'allocated_count' => count($userIds),
                'checkpoint_type' => $cpType,
                'checkpoint_id' => $cpId,
            ]
        ));
        exit;
    }

    if ($action === 'reset_facility_crew') {
        $caller = getCallerUser($pdo);
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'event_venue'));
        $cpId = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? '1'));
        $facilityName = trim((string) ($_POST['facility_name'] ?? $jsonBody['facility_name'] ?? $_POST['checkpoint_name'] ?? $jsonBody['checkpoint_name'] ?? $_POST['target_name'] ?? $jsonBody['target_name'] ?? ''));

        if ($facilityName !== '') {
            $resolved = resolveCheckpointByName($pdo, $facilityName);
            if ($resolved === null) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Stock or venue "' . $facilityName . '" was not found']);
                exit;
            }
            $cpType = $resolved['type'];
            $cpId = $resolved['id'];
        }

        $authCheck = canCallerPerformAction('assign_event_crew', $caller, ['checkpoint_type' => $cpType]);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        if ($cpType === 'event_venue') {
            $ev = fetchAuthorizedEventOrFail(
                $pdo,
                $cpId,
                $caller,
                'Event Venue not found.',
                'Permission denied: You can only reset rosters for events assigned to you.'
            );
            try {
                $realEventId = (string) $ev['id'];

                $upd = $pdo->prepare("UPDATE `events` SET `assigned_technician` = '[]' WHERE `id` = ? OR CRC32(`id`) = ?");
                $upd->execute([$realEventId, $cpId]);

                $crcVal = (string) (is_numeric($realEventId) ? (int)$realEventId : crc32($realEventId));
                $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `assigned_checkpoint_type` = 'event_venue' AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?)");
                $updUser->execute([$realEventId, $cpId, $crcVal]);
            } catch (Throwable $e) {}
        } elseif ($cpType === 'stock_warehouse') {
            try {
                if (is_numeric($cpId)) {
                    $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `assigned_checkpoint_type` = 'stock_warehouse' AND (`assigned_checkpoint_id` = ? OR CAST(`assigned_checkpoint_id` AS UNSIGNED) = ?)");
                    $updUser->execute([$cpId, (int)$cpId]);
                } else {
                    $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `assigned_checkpoint_type` = 'stock_warehouse' AND `assigned_checkpoint_id` = ?");
                    $updUser->execute([$cpId]);
                }
            } catch (Throwable $e) {}
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => 'Facility roster reset successfully. All crew members returned to Standby.',
                'checkpoint_type' => $cpType,
                'checkpoint_id' => $cpId,
            ]
        ));
        exit;
    }

    if ($action === 'unassign_personnel') {
        $caller = getCallerUser($pdo);
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'event_venue'));
        $cpId = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? '1'));
        $targetUid = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $facilityName = trim((string) ($_POST['facility_name'] ?? $jsonBody['facility_name'] ?? $_POST['checkpoint_name'] ?? $jsonBody['checkpoint_name'] ?? $_POST['target_name'] ?? $jsonBody['target_name'] ?? ''));

        if ($facilityName !== '') {
            $resolved = resolveCheckpointByName($pdo, $facilityName);
            if ($resolved === null) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Stock or venue "' . $facilityName . '" was not found']);
                exit;
            }
            $cpType = $resolved['type'];
            $cpId = $resolved['id'];
        }

        $authCheck = canCallerPerformAction('assign_event_crew', $caller, ['checkpoint_type' => $cpType]);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        if ($targetUid > 0) {
            $uInfo = $pdo->prepare("SELECT `id`, `full_name`, `username` FROM `users` WHERE `id` = ?");
            $uInfo->execute([$targetUid]);
            $targetUser = $uInfo->fetch(PDO::FETCH_ASSOC);
            $targetName = strtolower(trim((string)($targetUser['full_name'] ?? '')));
            $targetUsern = strtolower(trim((string)($targetUser['username'] ?? '')));

            if ($cpType === 'event_venue') {
                $ev = fetchAuthorizedEventOrFail(
                    $pdo,
                    $cpId,
                    $caller,
                    'Event Venue not found.',
                    'Permission denied: You can only unassign crew on events assigned to you.'
                );
                try {
                    $realEventId = (string) $ev['id'];
                    if ($ev) {
                        $rawAssigned = trim((string)($ev['assigned_technician'] ?? ''));
                        if ($rawAssigned !== '') {
                            $dec = json_decode($rawAssigned, true);
                            if (is_array($dec)) {
                                $filtered = array_values(array_filter($dec, function($id) use ($targetUid) {
                                    return (int)$id !== $targetUid;
                                }));
                                $upd = $pdo->prepare("UPDATE `events` SET `assigned_technician` = ? WHERE `id` = ?");
                                $upd->execute([json_encode($filtered), $realEventId]);
                            } else {
                                $parts = array_map('trim', explode(',', $rawAssigned));
                                $newParts = [];
                                foreach ($parts as $p) {
                                    $pLow = strtolower($p);
                                    if ($p === '' || (int)$p === $targetUid) continue;
                                    if ($targetName !== '' && ($pLow === $targetName || stripos($pLow, $targetName) !== false)) continue;
                                    if ($targetUsern !== '' && ($pLow === $targetUsern || stripos($pLow, $targetUsern) !== false)) continue;
                                    $newParts[] = $p;
                                }
                                $upd = $pdo->prepare("UPDATE `events` SET `assigned_technician` = ? WHERE `id` = ?");
                                $upd->execute([implode(', ', $newParts), $realEventId]);
                            }
                        }
                    }
                    $crcVal = (string) (is_numeric($realEventId) ? (int)$realEventId : crc32($realEventId));
                    $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `id` = ? AND `assigned_checkpoint_type` = 'event_venue' AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?)");
                    $updUser->execute([$targetUid, $realEventId, $cpId, $crcVal]);
                } catch (Throwable $e) {}
            } elseif ($cpType === 'stock_warehouse') {
                try {
                    if (is_numeric($cpId)) {
                        $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `id` = ? AND `assigned_checkpoint_type` = 'stock_warehouse' AND (`assigned_checkpoint_id` = ? OR CAST(`assigned_checkpoint_id` AS UNSIGNED) = ?)");
                        $updUser->execute([$targetUid, $cpId, (int)$cpId]);
                    } else {
                        $updUser = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `id` = ? AND `assigned_checkpoint_type` = 'stock_warehouse' AND `assigned_checkpoint_id` = ?");
                        $updUser->execute([$targetUid, $cpId]);
                    }
                } catch (Throwable $e) {}
            }
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => 'Personnel unassigned successfully',
                'checkpoint_type' => $cpType,
                'checkpoint_id' => $cpId,
                'unassigned_user_id' => $targetUid,
            ]
        ));
        exit;
    }

    if ($action === 'list_stock_manager') {
        // Fetch Warehouses / Facility Gates
        $whRows = $pdo->query("SELECT * FROM `stock_locations` ORDER BY `id` ASC")->fetchAll();
        $warehouses = [];
        foreach ($whRows as $wr) {
            $wid = (int) $wr['id'];
            $locName = (string) ($wr['name'] ?? 'Facility Gate');
            $warehouses[] = [
                'id' => $wid,
                'name' => $locName,
                'code' => (string) ($wr['code'] ?? $wr['location_code'] ?? 'STK-0' . $wid),
                'location_code' => (string) ($wr['location_code'] ?? ''),
                'location' => (string) ($wr['location'] ?? $wr['address'] ?? 'Kigali Hub'),
                'address' => (string) ($wr['address'] ?? ''),
                'description' => (string) ($wr['description'] ?? ''),
                'open_time' => substr((string) ($wr['open_time'] ?? '08:00:00'), 0, 5),
                'close_time' => substr((string) ($wr['close_time'] ?? '18:00:00'), 0, 5),
                'controller_name' => (string) ($wr['controller_name'] ?? ''),
                'controller_phone' => (string) ($wr['controller_phone'] ?? ''),
                'controller_email' => (string) ($wr['controller_email'] ?? ''),
                'is_active' => (int) ($wr['is_active'] ?? 1),
                'image' => resolveProfileImageUrl($wr['image'] ?? null),
                'terminal_pin' => resolveWarehouseTerminalPin($wr),
            ];
        }

        echo json_encode([
            'ok' => true,
            'warehouses' => $warehouses,
            'stats' => [
                'total_warehouses' => count($warehouses),
            ],
        ]);
        exit;
    }

    if ($action === 'save_warehouse') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_warehouse', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? $jsonBody['name'] ?? ''));
        $code = trim((string) ($_POST['code'] ?? $jsonBody['code'] ?? ''));
        $location = trim((string) ($_POST['location'] ?? $jsonBody['location'] ?? ''));
        $openTime = trim((string) ($_POST['open_time'] ?? $jsonBody['open_time'] ?? '08:00'));
        $closeTime = trim((string) ($_POST['close_time'] ?? $jsonBody['close_time'] ?? '18:00'));
        $controllerName = trim((string) ($_POST['controller_name'] ?? $jsonBody['controller_name'] ?? ''));
        $controllerPhone = trim((string) ($_POST['controller_phone'] ?? $jsonBody['controller_phone'] ?? ''));
        $isActive = isset($_POST['is_active']) ? (int) $_POST['is_active'] : (int) ($jsonBody['is_active'] ?? 1);
        $terminalPinRaw = trim((string) ($_POST['terminal_pin'] ?? $jsonBody['terminal_pin'] ?? ''));
        $hasRadiusIn = isset($_POST['geofence_radius_m']) || isset($jsonBody['geofence_radius_m']);
        $geofenceRadiusM = max(50, min(5000, (int) ($_POST['geofence_radius_m'] ?? $jsonBody['geofence_radius_m'] ?? 200)));
        $latIn = $_POST['lat'] ?? $jsonBody['lat'] ?? null;
        $lngIn = $_POST['lng'] ?? $jsonBody['lng'] ?? null;
        $hasCoords = ($latIn !== null && $latIn !== '' && $lngIn !== null && $lngIn !== '' && is_numeric($latIn) && is_numeric($lngIn));
        $hasPolicyIn = isset($_POST['checkin_policy']) || isset($jsonBody['checkin_policy']);
        $checkinPolicyIn = strtolower(trim((string) ($_POST['checkin_policy'] ?? $jsonBody['checkin_policy'] ?? 'hybrid')));
        if (!in_array($checkinPolicyIn, ['hybrid', 'qr_strict', 'manual_allowed'], true)) {
            $checkinPolicyIn = 'hybrid';
        }
        $hasVisualIn = isset($_POST['require_visual_match']) || isset($jsonBody['require_visual_match']);
        $reqVisualIn = ((int) ($_POST['require_visual_match'] ?? $jsonBody['require_visual_match'] ?? 1) === 1) ? 1 : 0;

        if ($name === '') {
            echo json_encode(['ok' => false, 'error' => 'Warehouse name is required']);
            exit;
        }

        if ($terminalPinRaw !== '' && !preg_match('/^[A-Za-z0-9]{4,12}$/', $terminalPinRaw)) {
            echo json_encode(['ok' => false, 'error' => 'Terminal PIN must be 4–12 alphanumeric characters or digits']);
            exit;
        }

        if (strlen($openTime) === 5) $openTime .= ':00';
        if (strlen($closeTime) === 5) $closeTime .= ':00';

        // Handle Image Upload
        $uploadedImagePath = null;
        if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $dir = __DIR__ . '/uploads/warehouses';
                if (!is_dir($dir)) mkdir($dir, 0777, true);
                $fileName = 'wh_' . time() . '_' . substr(md5(uniqid()), 0, 8) . '.' . $ext;
                $dest = $dir . '/' . $fileName;
                if (move_uploaded_file($_FILES['image']['tmp_name'], $dest)) {
                    $uploadedImagePath = 'uploads/warehouses/' . $fileName;
                }
            }
        }

        if ($id > 0) {
            $whSets = [
                '`name` = ?', '`code` = ?', '`location_code` = ?', '`location` = ?',
                '`open_time` = ?', '`close_time` = ?', '`controller_name` = ?',
                '`controller_phone` = ?', '`is_active` = ?'
            ];
            $whParams = [$name, $code, $code, $location, $openTime, $closeTime, $controllerName, $controllerPhone, $isActive];
            if ($uploadedImagePath) {
                $whSets[] = '`image` = ?';
                $whParams[] = $uploadedImagePath;
            }
            if ($terminalPinRaw !== '') {
                $whSets[] = '`terminal_pin` = ?';
                $whParams[] = $terminalPinRaw;
            }
            if ($hasRadiusIn) {
                $whSets[] = '`geofence_radius_m` = ?';
                $whParams[] = $geofenceRadiusM;
            }
            if ($hasCoords) {
                $whSets[] = '`lat` = ?, `lng` = ?';
                $whParams[] = (float) $latIn;
                $whParams[] = (float) $lngIn;
            }
            if ($hasPolicyIn) {
                $whSets[] = '`checkin_policy` = ?';
                $whParams[] = $checkinPolicyIn;
            }
            if ($hasVisualIn) {
                $whSets[] = '`require_visual_match` = ?';
                $whParams[] = $reqVisualIn;
            }
            $whParams[] = $id;
            $pdo->prepare("UPDATE `stock_locations` SET " . implode(', ', $whSets) . " WHERE `id` = ?")->execute($whParams);
        } else {
            $pinToInsert = $terminalPinRaw !== '' ? $terminalPinRaw : str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $stmt = $pdo->prepare("
                INSERT INTO `stock_locations`
                (`name`, `code`, `location_code`, `location`, `open_time`, `close_time`, `controller_name`, `controller_phone`, `is_active`, `geofence_radius_m`, `lat`, `lng`, `image`, `terminal_pin`, `checkin_policy`, `require_visual_match`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$name, $code, $code, $location, $openTime, $closeTime, $controllerName, $controllerPhone, $isActive, $geofenceRadiusM, $hasCoords ? (float) $latIn : null, $hasCoords ? (float) $lngIn : null, $uploadedImagePath, $pinToInsert, $checkinPolicyIn, $reqVisualIn]);
            $id = (int) $pdo->lastInsertId();
        }

        echo json_encode([
            'ok' => true,
            'message' => 'Warehouse saved successfully',
            'warehouse_id' => $id,
        ]);
        exit;
    }

    if ($action === 'save_standalone_portal') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_standalone_portal', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureStandalonePortalsTable($pdo);

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? $jsonBody['title'] ?? ''));
        $subtitle = trim((string) ($_POST['subtitle'] ?? $jsonBody['subtitle'] ?? ''));
        $portalType = strtolower(trim((string) ($_POST['portal_type'] ?? $jsonBody['portal_type'] ?? 'facility_gate')));
        if (!in_array($portalType, ['facility_gate', 'onsite_portal'], true)) {
            $portalType = 'facility_gate';
        }
        $rawKey = trim((string) ($_POST['portal_key'] ?? $jsonBody['portal_key'] ?? ''));
        $portalKey = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower($rawKey !== '' ? $rawKey : $title)), '-_');
        $whIdRaw = $_POST['wh_id'] ?? $jsonBody['wh_id'] ?? '';
        $whId = ($portalType === 'facility_gate' && $whIdRaw !== '' && (int) $whIdRaw > 0) ? (int) $whIdRaw : null;
        $entryUrlIn = trim((string) ($_POST['entry_url'] ?? $jsonBody['entry_url'] ?? ''));
        $overlayRaw = (float) ($_POST['overlay_opacity'] ?? $jsonBody['overlay_opacity'] ?? 0.78);
        $overlayOpacity = max(0.20, min(0.95, round($overlayRaw, 2)));
        $isActive = isset($_POST['is_active']) ? ((int) $_POST['is_active'] ? 1 : 0) : ((int) ($jsonBody['is_active'] ?? 1) ? 1 : 0);
        $sortOrder = max(1, (int) ($_POST['sort_order'] ?? $jsonBody['sort_order'] ?? 10));
        $removeBg = !empty($_POST['remove_background']) || !empty($jsonBody['remove_background']);
        $terminalPinRaw = trim((string) ($_POST['terminal_pin'] ?? $jsonBody['terminal_pin'] ?? ''));
        $onsitePwdRaw = trim((string) ($_POST['onsite_password'] ?? $jsonBody['onsite_password'] ?? ''));
        $hasBestFor = isset($_POST['best_for']) || isset($jsonBody['best_for']);
        $bestFor = trim((string) ($_POST['best_for'] ?? $jsonBody['best_for'] ?? ''));
        $hasPerms = isset($_POST['permissions_summary']) || isset($jsonBody['permissions_summary']);
        $permissionsSummary = trim((string) ($_POST['permissions_summary'] ?? $jsonBody['permissions_summary'] ?? ''));
        $allowScan = isset($_POST['allow_scan'])
            ? ((int) $_POST['allow_scan'] ? 1 : 0)
            : (isset($jsonBody['allow_scan']) ? ((int) $jsonBody['allow_scan'] ? 1 : 0) : ($portalType === 'onsite_portal' ? 0 : 1));
        $maskPhones = isset($_POST['mask_phones'])
            ? ((int) $_POST['mask_phones'] ? 1 : 0)
            : ((int) ($jsonBody['mask_phones'] ?? 0) ? 1 : 0);
        $hasExpires = array_key_exists('expires_at', $_POST) || array_key_exists('expires_at', $jsonBody);
        $expiresAtRaw = trim((string) ($_POST['expires_at'] ?? $jsonBody['expires_at'] ?? ''));
        $expiresAt = ($expiresAtRaw !== '' && strtotime($expiresAtRaw) !== false) ? date('Y-m-d H:i:s', strtotime($expiresAtRaw)) : null;
        $hasMaxSess = array_key_exists('max_sessions', $_POST) || array_key_exists('max_sessions', $jsonBody);
        $maxSessionsRaw = $_POST['max_sessions'] ?? $jsonBody['max_sessions'] ?? '';
        $maxSessions = ($maxSessionsRaw !== '' && (int) $maxSessionsRaw > 0) ? (int) $maxSessionsRaw : null;

        if ($title === '') {
            echo json_encode(['ok' => false, 'error' => 'Portal title is required.']);
            exit;
        }
        if ($portalKey === '') {
            $portalKey = 'gate-' . time();
        }
        if ($portalType === 'facility_gate' && !$whId) {
            echo json_encode(['ok' => false, 'error' => 'Please select a Facility Gate location for this standalone terminal.']);
            exit;
        }
        if ($terminalPinRaw !== '' && !preg_match('/^[A-Za-z0-9]{4,12}$/', $terminalPinRaw)) {
            echo json_encode(['ok' => false, 'error' => 'Gate Station PIN must be 4–12 letters or digits.']);
            exit;
        }
        if ($portalType === 'onsite_portal' && $onsitePwdRaw !== '' && strlen($onsitePwdRaw) < 6) {
            echo json_encode(['ok' => false, 'error' => 'Shared On-Site portal password must be at least 6 characters.']);
            exit;
        }

        $existing = null;
        if ($id > 0) {
            $exSt = $pdo->prepare("SELECT * FROM `standalone_portals` WHERE `id` = ? LIMIT 1");
            $exSt->execute([$id]);
            $existing = $exSt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                echo json_encode(['ok' => false, 'error' => 'Portal entry not found.']);
                exit;
            }
            if ((int) ($existing['is_system'] ?? 0) === 1) {
                $portalKey = (string) $existing['portal_key'];
                $portalType = (string) $existing['portal_type'];
                $entryUrl = (string) $existing['entry_url'];
            } else {
                $entryUrl = $entryUrlIn !== '' ? $entryUrlIn : ($portalType === 'onsite_portal' ? 'onsite.php' : ('gate.php?site=' . rawurlencode($portalKey)));
            }
        } else {
            $chk = $pdo->prepare("SELECT `id` FROM `standalone_portals` WHERE `portal_key` = ? LIMIT 1");
            $chk->execute([$portalKey]);
            if ($chk->fetch()) {
                $portalKey .= '-' . substr((string) time(), -4);
            }
            $entryUrl = $entryUrlIn !== '' ? $entryUrlIn : ($portalType === 'onsite_portal' ? 'onsite.php' : ('gate.php?site=' . rawurlencode($portalKey)));
        }

        $deleteManagedBgFile = static function (?string $rel): void {
            $clean = ltrim(str_replace('\\', '/', trim((string) $rel)), '/');
            if ($clean === '' || strpos($clean, 'uploads/portals/') !== 0 || strpos($clean, '..') !== false) {
                return;
            }
            $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
            if (is_file($abs)) {
                @unlink($abs);
            }
        };

        $finalBgPath = $existing ? ($existing['background_image'] ?? null) : null;
        if ($removeBg) {
            $deleteManagedBgFile($finalBgPath);
            $finalBgPath = null;
        }

        if (!empty($_FILES['background_image']['tmp_name']) && is_uploaded_file($_FILES['background_image']['tmp_name'])) {
            $tmpFile = (string) $_FILES['background_image']['tmp_name'];
            $fileSize = (int) ($_FILES['background_image']['size'] ?? 0);
            if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                echo json_encode(['ok' => false, 'error' => 'Background image must be smaller than 5 MB.']);
                exit;
            }
            $ext = strtolower(pathinfo((string) ($_FILES['background_image']['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                echo json_encode(['ok' => false, 'error' => 'Unsupported image format. Upload JPG, PNG, WEBP, or GIF.']);
                exit;
            }
            $imgInfo = @getimagesize($tmpFile);
            if ($imgInfo === false) {
                echo json_encode(['ok' => false, 'error' => 'Uploaded file is not a valid image.']);
                exit;
            }
            $dir = __DIR__ . '/uploads/portals';
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            $safeName = preg_replace('/[^a-z0-9_-]+/', '_', $portalKey);
            $fileName = 'portal_' . $safeName . '_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.' . $ext;
            $dest = $dir . '/' . $fileName;
            if (!move_uploaded_file($tmpFile, $dest)) {
                echo json_encode(['ok' => false, 'error' => 'Failed to save background image file on server.']);
                exit;
            }
            $deleteManagedBgFile($finalBgPath);
            $finalBgPath = 'uploads/portals/' . $fileName;
        }

        if ($id > 0) {
            if (!$hasBestFor) {
                $bestFor = (string) ($existing['best_for'] ?? '');
            }
            if (!$hasPerms) {
                $permissionsSummary = (string) ($existing['permissions_summary'] ?? '');
            }
            if (!$hasExpires) {
                $expiresAt = $existing['expires_at'] ?? null;
            }
            if (!$hasMaxSess) {
                $maxSessions = isset($existing['max_sessions']) && $existing['max_sessions'] !== null ? (int) $existing['max_sessions'] : null;
            }
            $stmt = $pdo->prepare("
                UPDATE `standalone_portals`
                SET `portal_key` = ?, `portal_type` = ?, `title` = ?, `subtitle` = ?, `entry_url` = ?,
                    `wh_id` = ?, `background_image` = ?, `overlay_opacity` = ?, `best_for` = ?,
                    `permissions_summary` = ?, `allow_scan` = ?, `mask_phones` = ?, `expires_at` = ?,
                    `max_sessions` = ?, `is_active` = ?, `sort_order` = ?
                WHERE `id` = ?
            ");
            $stmt->execute([
                $portalKey, $portalType, $title, $subtitle, $entryUrl,
                $whId, $finalBgPath, $overlayOpacity, $bestFor,
                $permissionsSummary, $allowScan, $maskPhones, $expiresAt,
                $maxSessions, $isActive, $sortOrder, $id
            ]);
            $msg = "Updated portal '{$title}'.";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO `standalone_portals`
                (`portal_key`, `portal_type`, `title`, `subtitle`, `entry_url`, `wh_id`, `background_image`, `overlay_opacity`, `best_for`, `permissions_summary`, `allow_scan`, `mask_phones`, `expires_at`, `max_sessions`, `is_active`, `is_system`, `sort_order`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
            ");
            $stmt->execute([
                $portalKey, $portalType, $title, $subtitle, $entryUrl, $whId, $finalBgPath, $overlayOpacity,
                $bestFor, $permissionsSummary, $allowScan, $maskPhones, $expiresAt, $maxSessions, $isActive, $sortOrder
            ]);
            $id = (int) $pdo->lastInsertId();
            $msg = "Created portal '{$title}'.";
        }

        if ($portalType === 'facility_gate' && $whId && $terminalPinRaw !== '') {
            $pdo->prepare("UPDATE `stock_locations` SET `terminal_pin` = ? WHERE `id` = ?")->execute([$terminalPinRaw, $whId]);
        }
        if ($portalType === 'onsite_portal' && $onsitePwdRaw !== '') {
            $pwdRes = updateOnsiteSharePasswordConfig($pdo, (bool) $isActive, $onsitePwdRaw, true);
            if (!$pwdRes['ok']) {
                echo json_encode(['ok' => false, 'error' => $pwdRes['error']]);
                exit;
            }
        }

        echo json_encode([
            'ok' => true,
            'message' => $msg,
            'portal_id' => $id,
            'standalonePortals' => getStandalonePortalsList($pdo, true),
        ]);
        exit;
    }

    if ($action === 'reset_portal_background') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_portal_background', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureStandalonePortalsTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $st = $pdo->prepare("SELECT `id`, `title`, `background_image` FROM `standalone_portals` WHERE `id` = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'error' => 'Portal not found.']);
            exit;
        }
        $clean = ltrim(str_replace('\\', '/', trim((string) ($row['background_image'] ?? ''))), '/');
        if ($clean !== '' && strpos($clean, 'uploads/portals/') === 0 && strpos($clean, '..') === false) {
            $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
            if (is_file($abs)) {
                @unlink($abs);
            }
        }
        $pdo->prepare("UPDATE `standalone_portals` SET `background_image` = NULL WHERE `id` = ?")->execute([$id]);
        echo json_encode([
            'ok' => true,
            'message' => "Reset custom background image for '{$row['title']}'.",
            'standalonePortals' => getStandalonePortalsList($pdo, true),
        ]);
        exit;
    }

    if ($action === 'delete_standalone_portal') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_standalone_portal', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureStandalonePortalsTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM `standalone_portals` WHERE `id` = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'error' => 'Portal not found.']);
            exit;
        }
        if ((int) ($row['is_system'] ?? 0) === 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Built-in core gates and On-Site portal cannot be deleted (you can customize, pause, or reset their background).']);
            exit;
        }
        $clean = ltrim(str_replace('\\', '/', trim((string) ($row['background_image'] ?? ''))), '/');
        if ($clean !== '' && strpos($clean, 'uploads/portals/') === 0 && strpos($clean, '..') === false) {
            $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
            if (is_file($abs)) {
                @unlink($abs);
            }
        }
        $pdo->prepare("DELETE FROM `standalone_portals` WHERE `id` = ?")->execute([$id]);
        echo json_encode([
            'ok' => true,
            'message' => "Deleted custom portal '{$row['title']}'.",
            'standalonePortals' => getStandalonePortalsList($pdo, true),
        ]);
        exit;
    }

    if ($action === 'save_warehouse_pin' || $action === 'save_checkpoint_pin') {
        $caller = getCallerUser($pdo);
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'stock_warehouse'));
        if ($cpType !== 'event_venue') {
            $cpType = 'stock_warehouse';
        }

        if ($cpType === 'stock_warehouse') {
            $authCheck = canCallerPerformAction('save_warehouse_pin', $caller);
            if (!$authCheck['ok']) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
                exit;
            }
        } else {
            $caller = requireAuthorizedCaller(
                $pdo,
                ['admin', 'manager', 'administrator', 'tech_lead', 'technical_lead', 'project_manager', 'event_coordinator', 'stock_manager'],
                'Permission denied: Updating Event Venue Terminal PINs requires Technical Lead, Project Manager, Event Coordinator, Site Manager, or Administrator privileges.'
            );
        }

        $cpIdRaw = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? $_POST['warehouse_id'] ?? $jsonBody['warehouse_id'] ?? '0'));
        $pin = trim((string) ($_POST['terminal_pin'] ?? $jsonBody['terminal_pin'] ?? ''));

        if ($cpIdRaw === '' || $cpIdRaw === '0') {
            echo json_encode(['ok' => false, 'error' => 'Valid checkpoint ID is required']);
            exit;
        }
        if (!preg_match('/^[A-Za-z0-9]{4,12}$/', $pin)) {
            echo json_encode(['ok' => false, 'error' => 'PIN must be 4–12 digits or alphanumeric characters']);
            exit;
        }

        if ($cpType === 'stock_warehouse') {
            $warehouseId = (int) $cpIdRaw;
            $upd = $pdo->prepare("UPDATE `stock_locations` SET `terminal_pin` = ? WHERE `id` = ?");
            $upd->execute([$pin, $warehouseId]);

            $whStmt = $pdo->prepare("SELECT `name` FROM `stock_locations` WHERE `id` = ?");
            $whStmt->execute([$warehouseId]);
            $whName = (string) ($whStmt->fetchColumn() ?: 'Stock Warehouse');

            echo json_encode([
                'ok' => true,
                'checkpoint_type' => 'stock_warehouse',
                'checkpoint_id' => $warehouseId,
                'warehouse_id' => $warehouseId,
                'checkpoint_name' => $whName,
                'warehouse_name' => $whName,
                'terminal_pin' => $pin,
                'message' => "Dedicated Terminal PIN updated for {$whName}",
                'standalonePortals' => getStandalonePortalsList($pdo, true),
            ]);
            exit;
        }

        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $cpIdRaw,
            $caller,
            'Event Venue checkpoint not found',
            'Permission denied: You can only update Terminal PINs for Event Venues assigned to you.'
        );
        $pdo->prepare("UPDATE `events` SET `terminal_pin` = ? WHERE `id` = ?")->execute([$pin, (string) $evRow['id']]);
        $evName = (string) ($evRow['title'] ?? 'Event Venue');
        echo json_encode([
            'ok' => true,
            'checkpoint_type' => 'event_venue',
            'checkpoint_id' => is_numeric($evRow['id']) ? (int) $evRow['id'] : crc32((string) $evRow['id']),
            'raw_id' => (string) $evRow['id'],
            'checkpoint_name' => $evName,
            'terminal_pin' => $pin,
            'message' => "Dedicated Terminal PIN updated for {$evName}",
        ]);
        exit;
    }

    if ($action === 'verify_terminal_pin') {
        $caller = requireAuthorizedCaller(
            $pdo,
            ['admin', 'manager', 'administrator', 'stock_manager', 'tech_lead', 'technical_lead', 'project_manager', 'event_coordinator', 'stock_controller'],
            'Permission denied: Unlocking a Gate Terminal requires an authorized operator session.'
        );
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'stock_warehouse'));
        $cpIdRaw = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? '0'));
        $cpId = (int) $cpIdRaw;
        $pin = trim((string) ($_POST['pin'] ?? $jsonBody['pin'] ?? ''));

        $lockCheck = assertControllerCheckpointLock($pdo, $cpType, $cpIdRaw);
        if (!$lockCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $lockCheck['error']]);
            exit;
        }

        if ($pin === '') {
            echo json_encode(['ok' => false, 'error' => 'Please enter a Terminal PIN']);
            exit;
        }

        $pinRateKey = 'pin:' . (int) ($caller['id'] ?? 0) . ':' . $cpType . ':' . $cpIdRaw;
        $pinRateCheck = checkSecurityRateLimit($pdo, $pinRateKey, 5, 600);
        if (!$pinRateCheck['allowed']) {
            http_response_code(429);
            echo json_encode([
                'ok' => false,
                'error' => "Too many invalid PIN attempts. Terminal PIN entry paused for {$pinRateCheck['retry_after']}s.",
            ]);
            exit;
        }

        if ($cpType === 'stock_warehouse') {
            $stmt = $pdo->prepare("SELECT * FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $stmt->execute([$cpId]);
            $row = $stmt->fetch();
            if (!$row) {
                echo json_encode(['ok' => false, 'error' => 'Facility checkpoint not found']);
                exit;
            }
            $expectedPin = resolveWarehouseTerminalPin($row);
            $cpName = (string) ($row['name'] ?? 'Facility Terminal');
            if ($expectedPin === '') {
                echo json_encode([
                    'ok' => false,
                    'error' => "No Terminal PIN is configured for {$cpName}. Ask an Administrator or Site Manager to configure one.",
                ]);
                exit;
            }
            if (!verifyTerminalPinSecret($pin, $expectedPin)) {
                recordFailedRateLimit($pdo, $pinRateKey, 5, 600, 60);
                echo json_encode([
                    'ok' => false,
                    'error' => "Invalid PIN for {$cpName}",
                ]);
                exit;
            }
            clearSecurityRateLimit($pdo, $pinRateKey);
            echo json_encode([
                'ok' => true,
                'checkpoint_type' => 'stock_warehouse',
                'checkpoint_id' => $cpId,
                'checkpoint_name' => $cpName,
                'message' => "PIN verified for {$cpName}",
            ]);
            exit;
        }

        // Event Venue PIN validation against DB `events.terminal_pin` (supports numeric IDs and UUIDs)
        $evRow = null;
        try {
            $evStmt = $pdo->query("SELECT * FROM `events`");
            while ($candidate = $evStmt->fetch()) {
                $cidRaw = (string) ($candidate['id'] ?? '');
                $cidNum = is_numeric($cidRaw) ? (int) $cidRaw : crc32($cidRaw);
                if ($cidRaw === $cpIdRaw || (is_numeric($cpIdRaw) && $cidNum === $cpId)) {
                    $evRow = $candidate;
                    break;
                }
            }
        } catch (Throwable $e) {}

        if (!$evRow) {
            echo json_encode(['ok' => false, 'error' => 'Event Venue checkpoint not found']);
            exit;
        }
        if (!canCallerAccessEventRecord($evRow, $caller)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: You can only unlock Event Venue terminals assigned to you.']);
            exit;
        }

        $expectedEvPin = trim((string) ($evRow['terminal_pin'] ?? ''));
        $evName = (string) ($evRow['title'] ?? 'Event Venue');
        if ($expectedEvPin === '') {
            echo json_encode([
                'ok' => false,
                'error' => "No Terminal PIN is configured for {$evName}. Ask an Administrator or Technical Lead to configure one.",
            ]);
            exit;
        }

        if (!verifyTerminalPinSecret($pin, $expectedEvPin)) {
            recordFailedRateLimit($pdo, $pinRateKey, 5, 600, 60);
            echo json_encode(['ok' => false, 'error' => "Invalid PIN for {$evName}"]);
            exit;
        }
        clearSecurityRateLimit($pdo, $pinRateKey);
        echo json_encode([
            'ok' => true,
            'checkpoint_type' => 'event_venue',
            'checkpoint_id' => $cpId,
            'checkpoint_name' => $evName,
            'message' => "PIN verified for {$evName}",
        ]);
        exit;
    }

    if ($action === 'delete_warehouse') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_warehouse', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        if ($id > 0) {
            $del = $pdo->prepare("DELETE FROM `stock_locations` WHERE `id` = ?");
            $del->execute([$id]);
        }
        echo json_encode(['ok' => true, 'message' => 'Warehouse deleted']);
        exit;
    }

    if (in_array($action, ['save_stock_item', 'sync_all_stock_images', 'delete_stock_item'], true)) {
        http_response_code(410);
        echo json_encode([
            'ok' => false,
            'error' => 'Equipment inventory endpoints have been omitted in Attendance-Only Deployment.',
        ]);
        exit;
    }

    if ($action === 'save_user') {
        $caller = getCallerUser($pdo);
        $reqClearance = trim((string) ($_POST['clearance_level'] ?? $jsonBody['clearance_level'] ?? 'L2_TECH_STAGE'));
        $reqRole = trim((string) ($_POST['role'] ?? $jsonBody['role'] ?? 'technician'));
        $authCheck = canCallerPerformAction('save_user', $caller, [
            'clearance_level' => $reqClearance,
            'role' => $reqRole,
        ]);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $fullName = trim((string) ($_POST['full_name'] ?? $jsonBody['full_name'] ?? ''));
        $username = trim((string) ($_POST['username'] ?? $jsonBody['username'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? $jsonBody['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? $jsonBody['phone'] ?? ''));
        $role = trim((string) ($_POST['role'] ?? $jsonBody['role'] ?? 'technician'));
        $department = trim((string) ($_POST['department'] ?? $jsonBody['department'] ?? 'Audio'));
        $clearanceLevel = trim((string) ($_POST['clearance_level'] ?? $jsonBody['clearance_level'] ?? 'L2_TECH_STAGE'));
        $stockAccessMode = trim((string) ($_POST['stock_access_mode'] ?? $jsonBody['stock_access_mode'] ?? 'assigned_only'));
        $venueAccessMode = trim((string) ($_POST['venue_access_mode'] ?? $jsonBody['venue_access_mode'] ?? 'all'));
        $badgeCode = trim((string) ($_POST['badge_code'] ?? $jsonBody['badge_code'] ?? ''));
        $rfidUid = trim((string) ($_POST['rfid_uid'] ?? $jsonBody['rfid_uid'] ?? ''));
        $badgeStatus = trim((string) ($_POST['badge_status'] ?? $jsonBody['badge_status'] ?? 'active'));
        $isActive = isset($_POST['is_active']) ? (int) $_POST['is_active'] : (int) ($jsonBody['is_active'] ?? 1);

        $assignedCpType = trim((string) ($_POST['assigned_checkpoint_type'] ?? $jsonBody['assigned_checkpoint_type'] ?? ''));
        $assignedCpId = trim((string) ($_POST['assigned_checkpoint_id'] ?? $jsonBody['assigned_checkpoint_id'] ?? ''));
        $hasAssignedCpField = array_key_exists('assigned_checkpoint_id', $_POST) || array_key_exists('assigned_checkpoint_id', $jsonBody);
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $canAssignCp = in_array($callerRole, ['admin', 'manager', 'administrator', 'stock_manager'], true);

        if ($fullName === '') {
            echo json_encode(['ok' => false, 'error' => 'Full name is required']);
            exit;
        }

        if ($username === '') {
            $username = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $fullName));
            if ($username === '') $username = 'user' . time();
        }

        // Check for duplicate username
        $checkUser = $pdo->prepare("SELECT `id` FROM `users` WHERE `username` = ? AND `id` != ?");
        $checkUser->execute([$username, $id]);
        if ($checkUser->fetch()) {
            $username .= '_' . rand(10, 99);
        }

        // Normalize email (NULL when empty to avoid UNIQUE index collision on '')
        $hasEmailField = array_key_exists('email', $_POST) || array_key_exists('email', $jsonBody);
        $emailDb = $email !== '' ? $email : null;
        if ($id > 0 && !$hasEmailField) {
            $existingEmailStmt = $pdo->prepare("SELECT `email` FROM `users` WHERE `id` = ? LIMIT 1");
            $existingEmailStmt->execute([$id]);
            $prevEmail = $existingEmailStmt->fetchColumn();
            if ($prevEmail !== false && trim((string) $prevEmail) !== '') {
                $emailDb = trim((string) $prevEmail);
            }
        }
        if ($emailDb !== null) {
            $checkEmail = $pdo->prepare("SELECT `id` FROM `users` WHERE `email` = ? AND `id` != ? LIMIT 1");
            $checkEmail->execute([$emailDb, $id]);
            if ($checkEmail->fetch()) {
                echo json_encode(['ok' => false, 'error' => "Email '{$emailDb}' is already registered to another personnel account."]);
                exit;
            }
        }

        // Handle profile photo upload
        $uploadedImagePath = null;
        if (!empty($_FILES['profile_image']['tmp_name']) && is_uploaded_file($_FILES['profile_image']['tmp_name'])) {
            $ext = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                $dir = __DIR__ . '/uploads/profiles';
                if (!is_dir($dir)) mkdir($dir, 0777, true);
                $fileName = 'profile_' . time() . '_' . substr(md5(uniqid()), 0, 8) . '.' . $ext;
                $dest = $dir . '/' . $fileName;
                if (move_uploaded_file($_FILES['profile_image']['tmp_name'], $dest)) {
                    $uploadedImagePath = 'uploads/profiles/' . $fileName;
                }
            }
        }

        $userPass = trim((string) ($_POST['password'] ?? $jsonBody['password'] ?? ''));
        $isNewRecord = ($id <= 0);
        if ($isNewRecord && strlen($userPass) < 6) {
            echo json_encode(['ok' => false, 'error' => 'Please set an initial password (minimum 6 characters) for new personnel accounts.']);
            exit;
        }
        if ($userPass !== '' && strlen($userPass) < 6) {
            echo json_encode(['ok' => false, 'error' => 'Password must be at least 6 characters.']);
            exit;
        }

        if ($id > 0) {
            if ($uploadedImagePath) {
                $stmt = $pdo->prepare("
                    UPDATE `users`
                    SET `username` = ?, `full_name` = ?, `email` = ?, `phone` = ?, `role` = ?, `department` = ?, `profile_image` = ?, `is_active` = ?
                    WHERE `id` = ?
                ");
                $stmt->execute([$username, $fullName, $emailDb, $phone, $role, $department, $uploadedImagePath, $isActive, $id]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE `users`
                    SET `username` = ?, `full_name` = ?, `email` = ?, `phone` = ?, `role` = ?, `department` = ?, `is_active` = ?
                    WHERE `id` = ?
                ");
                $stmt->execute([$username, $fullName, $emailDb, $phone, $role, $department, $isActive, $id]);
            }
            if ($userPass !== '') {
                $pHash = password_hash($userPass, PASSWORD_BCRYPT);
                if (usersTableHasPasswordCol($pdo)) {
                    $pdo->prepare("UPDATE `users` SET `password_hash` = ?, `password` = ? WHERE `id` = ?")->execute([$pHash, $pHash, $id]);
                } else {
                    $pdo->prepare("UPDATE `users` SET `password_hash` = ? WHERE `id` = ?")->execute([$pHash, $id]);
                }
            }
            if ($canAssignCp && $hasAssignedCpField) {
                if (strtolower($role) === 'stock_controller' && $assignedCpId !== '') {
                    $cpTypeSafe = in_array($assignedCpType, ['stock_warehouse', 'event_venue'], true) ? $assignedCpType : 'stock_warehouse';
                    $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = ?, `assigned_checkpoint_id` = ? WHERE `id` = ?")->execute([$cpTypeSafe, $assignedCpId, $id]);
                } else {
                    $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `id` = ?")->execute([$id]);
                }
            }
        } else {
            $pHash = password_hash($userPass, PASSWORD_BCRYPT);
            $insCpType = ($canAssignCp && strtolower($role) === 'stock_controller' && $assignedCpId !== '')
                ? (in_array($assignedCpType, ['stock_warehouse', 'event_venue'], true) ? $assignedCpType : 'stock_warehouse')
                : null;
            $insCpId = $insCpType ? $assignedCpId : null;
            if (usersTableHasPasswordCol($pdo)) {
                $stmt = $pdo->prepare("
                    INSERT INTO `users`
                    (`username`, `full_name`, `email`, `password_hash`, `password`, `phone`, `role`, `department`, `profile_image`, `assigned_checkpoint_type`, `assigned_checkpoint_id`, `is_active`, `must_change_password`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$username, $fullName, $emailDb, $pHash, $pHash, $phone, $role, $department, $uploadedImagePath, $insCpType, $insCpId, $isActive]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `users`
                    (`username`, `full_name`, `email`, `password_hash`, `phone`, `role`, `department`, `profile_image`, `assigned_checkpoint_type`, `assigned_checkpoint_id`, `is_active`, `must_change_password`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                ");
                $stmt->execute([$username, $fullName, $emailDb, $pHash, $phone, $role, $department, $uploadedImagePath, $insCpType, $insCpId, $isActive]);
            }
            $id = (int) $pdo->lastInsertId();
        }

        // Ensure badge values (use department-configured prefix like REAV-01, REMGT-01, REPDCT-01 when blank)
        $badgeCode = strtoupper($badgeCode);
        if ($badgeCode === '') {
            if (!$isNewRecord) {
                $prevBadgeSt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
                $prevBadgeSt->execute([$id]);
                $prevBadge = strtoupper(trim((string) ($prevBadgeSt->fetchColumn() ?: '')));
                $badgeCode = $prevBadge !== '' ? $prevBadge : generateNextDepartmentBadgeCode($pdo, $department, $id, 2);
            } else {
                $badgeCode = generateNextDepartmentBadgeCode($pdo, $department, $id, 2);
            }
        }
        if ($rfidUid === '') {
            $rfidUid = 'RFID-88' . str_pad((string) $id, 2, '0', STR_PAD_LEFT);
        }

        // Prevent duplicate badge_code
        $checkBadge = $pdo->prepare("SELECT `id` FROM `user_badges` WHERE `badge_code` = ? AND `user_id` != ?");
        $checkBadge->execute([$badgeCode, $id]);
        if ($checkBadge->fetch()) {
            $badgeCode .= '-' . rand(10, 99);
        }

        // Normalize clearance level
        $tier = normalizeClearanceTier($clearanceLevel, $role);
        $normClearance = $tier['key'];

        // Save or update user_badges
        $badgeCheck = $pdo->prepare("SELECT `id` FROM `user_badges` WHERE `user_id` = ?");
        $badgeCheck->execute([$id]);
        $existingBadge = $badgeCheck->fetch();

        if ($existingBadge) {
            $stmtB = $pdo->prepare("
                UPDATE `user_badges`
                SET `badge_code` = ?, `rfid_uid` = ?, `clearance_level` = ?, `stock_access_mode` = ?, `venue_access_mode` = ?, `badge_status` = ?
                WHERE `user_id` = ?
            ");
            $stmtB->execute([$badgeCode, $rfidUid, $normClearance, $stockAccessMode, $venueAccessMode, $badgeStatus, $id]);
        } else {
            $stmtB = $pdo->prepare("
                INSERT INTO `user_badges`
                (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status`, `issued_at`, `expires_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR))
            ");
            $stmtB->execute([$id, $badgeCode, $rfidUid, $normClearance, $stockAccessMode, $venueAccessMode, $badgeStatus]);
        }

        echo json_encode([
            'ok' => true,
            'message' => 'Personnel profile & permissions saved successfully',
            'user_id' => $id,
        ]);
        exit;
    }

    if ($action === 'download_bulk_users_template') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_user', $caller, [
            'clearance_level' => 'L1_VENUE_BASIC',
            'role' => 'user',
        ]);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        require_once __DIR__ . '/excel_helper.php';
        $deptsList = getDepartmentsList($pdo, []);
        $rolesList = getRolesList($pdo, []);
        $format = strtolower(trim((string) ($_GET['format'] ?? 'xlsx')));

        if ($format === 'csv') {
            $firstDept = !empty($deptsList) ? (string) ($deptsList[0]['name'] ?? 'Operations') : 'Operations';
            $csvLines = [
                'Full Name *,Username,Email,Phone,Department,Role,Password,Badge Code,RFID UID,Status',
                '"Jean Claude Mugisha","jcmugisha","jc.mugisha@ability.rw","+250 788 110 201","' . str_replace('"', '""', $firstDept) . '","technician","","","","active"',
                '"Alice Uwimana","","alice.uwimana@ability.rw","+250 788 110 202","","","","","","active"',
            ];
            $csvBody = "\xEF\xBB\xBF" . implode("\r\n", $csvLines) . "\r\n";
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="RE_LOCATE_Bulk_Users_Template.csv"');
            header('Content-Length: ' . strlen($csvBody));
            header('Cache-Control: no-store, no-cache, must-revalidate');
            echo $csvBody;
            exit;
        }

        $xlsxBytes = buildBulkUsersTemplateXlsx($deptsList, $rolesList);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="RE_LOCATE_Bulk_Users_Template.xlsx"');
        header('Content-Length: ' . strlen($xlsxBytes));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $xlsxBytes;
        exit;
    }

    if ($action === 'bulk_preview_users' || $action === 'bulk_import_users' || $action === 'bulk_update_users') {
        $caller = getCallerUser($pdo);
        $baseAuth = canCallerPerformAction('save_user', $caller, [
            'clearance_level' => 'L1_VENUE_BASIC',
            'role' => 'user',
        ]);
        if (!$baseAuth['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $baseAuth['error']]);
            exit;
        }

        $rolesList = getRolesList($pdo, []);
        $deptsList = getDepartmentsList($pdo, []);

        $roleByKey = [];
        $roleByTitle = [];
        $roleBySlug = [];
        foreach ($rolesList as $rItem) {
            $rk = strtolower(trim((string) ($rItem['role_key'] ?? '')));
            $rt = strtolower(trim((string) ($rItem['title'] ?? '')));
            if ($rk !== '') {
                $roleByKey[$rk] = $rItem;
                $roleBySlug[preg_replace('/[^a-z0-9]/', '', $rk)] = $rItem;
            }
            if ($rt !== '') {
                $roleByTitle[$rt] = $rItem;
                $roleBySlug[preg_replace('/[^a-z0-9]/', '', $rt)] = $rItem;
            }
        }
        $roleAliases = [
            'gatecontroller' => 'stock_controller',
            'stockcontroller' => 'stock_controller',
            'sitemanager' => 'stock_manager',
            'stockmanager' => 'stock_manager',
            'administrator' => 'admin',
            'systemadministrator' => 'admin',
            'sysadmin' => 'admin',
            'technicallead' => 'tech_lead',
            'techlead' => 'tech_lead',
            'projectmanager' => 'project_manager',
            'eventcoordinator' => 'event_coordinator',
            'securitymanager' => 'security_manager',
            'supportstaff' => 'support_staff',
            'venuecrew' => 'user',
            'crew' => 'user',
            'securityofficer' => 'security',
            'venuesecurityguard' => 'security',
            'logisticsdriver' => 'driver',
            'soundengineer' => 'sound_engineer',
            'leadsoundengineer' => 'sound_engineer',
            'lightingtechnician' => 'lighting_tech',
            'videodirector' => 'video_director',
            'stagemanager' => 'stage_manager',
            'rigginglead' => 'rigging_lead',
            'riggingspecialist' => 'rigging_lead',
            'stageaudiotechnician' => 'technician',
        ];

        $resolveRoleInfo = static function (string $rawRole, string $fallbackRoleKey) use ($roleByKey, $roleByTitle, $roleBySlug, $roleAliases): array {
            $raw = trim($rawRole);
            $usedDefault = false;
            if ($raw === '') {
                $raw = trim($fallbackRoleKey) !== '' ? trim($fallbackRoleKey) : 'technician';
                $usedDefault = true;
            }
            $lower = strtolower($raw);
            $slug = (string) preg_replace('/[^a-z0-9]/', '', $lower);
            $matched = null;
            if (isset($roleByKey[$lower])) {
                $matched = $roleByKey[$lower];
            } elseif (isset($roleByTitle[$lower])) {
                $matched = $roleByTitle[$lower];
            } elseif (isset($roleBySlug[$slug])) {
                $matched = $roleBySlug[$slug];
            } elseif (isset($roleAliases[$slug]) && isset($roleByKey[$roleAliases[$slug]])) {
                $matched = $roleByKey[$roleAliases[$slug]];
            } elseif (isset($roleAliases[$slug])) {
                $rk = $roleAliases[$slug];
                $tier = normalizeClearanceTier('', $rk);
                return [
                    'matched' => true,
                    'used_default' => $usedDefault,
                    'role_key' => $rk,
                    'title' => ucwords(str_replace('_', ' ', $rk)),
                    'clearance_level' => $tier['key'],
                    'clearance_code' => $tier['code'],
                    'default_department' => 'Operations',
                ];
            }

            if ($matched !== null) {
                $tier = normalizeClearanceTier((string) ($matched['clearance_level'] ?? ''), (string) $matched['role_key']);
                return [
                    'matched' => true,
                    'used_default' => $usedDefault,
                    'role_key' => (string) $matched['role_key'],
                    'title' => (string) ($matched['title'] ?? $matched['role_key']),
                    'clearance_level' => $tier['key'],
                    'clearance_code' => $tier['code'],
                    'default_department' => (string) ($matched['department'] ?? 'Operations'),
                ];
            }

            // Unknown role text -> fall back safely while flagging warning
            $fbKey = strtolower(trim($fallbackRoleKey)) !== '' ? strtolower(trim($fallbackRoleKey)) : 'technician';
            $fbRole = $roleByKey[$fbKey] ?? reset($roleByKey);
            $fbRk = is_array($fbRole) ? (string) ($fbRole['role_key'] ?? 'technician') : 'technician';
            $tier = normalizeClearanceTier(is_array($fbRole) ? (string) ($fbRole['clearance_level'] ?? '') : '', $fbRk);
            return [
                'matched' => false,
                'raw_input' => $raw,
                'used_default' => true,
                'role_key' => $fbRk,
                'title' => is_array($fbRole) ? (string) ($fbRole['title'] ?? ucwords(str_replace('_', ' ', $fbRk))) : 'Technician',
                'clearance_level' => $tier['key'],
                'clearance_code' => $tier['code'],
                'default_department' => is_array($fbRole) ? (string) ($fbRole['department'] ?? 'Operations') : 'Operations',
            ];
        };

        $deptByName = [];
        $deptByCode = [];
        foreach ($deptsList as $dItem) {
            $dn = trim((string) ($dItem['name'] ?? ''));
            $dc = strtoupper(trim((string) ($dItem['code'] ?? '')));
            if ($dn !== '') {
                $deptByName[strtolower($dn)] = $dn;
            }
            if ($dc !== '' && $dn !== '') {
                $deptByCode[$dc] = $dn;
            }
        }

        $resolveDeptInfo = static function (string $rawDept, string $fallbackDept, string $roleDefaultDept) use ($deptByName, $deptByCode): array {
            $raw = trim($rawDept);
            if ($raw === '') {
                if ($fallbackDept === '__role_default__' || $fallbackDept === '') {
                    $chosen = $roleDefaultDept !== '' ? $roleDefaultDept : 'Operations';
                } else {
                    $chosen = $fallbackDept;
                }
                $lChosen = strtolower($chosen);
                $canon = $deptByName[$lChosen] ?? $deptByCode[strtoupper($chosen)] ?? $chosen;
                return ['department' => $canon, 'used_default' => true, 'custom' => false];
            }
            $lower = strtolower($raw);
            $upper = strtoupper($raw);
            if (isset($deptByName[$lower])) {
                return ['department' => $deptByName[$lower], 'used_default' => false, 'custom' => false];
            }
            if (isset($deptByCode[$upper])) {
                return ['department' => $deptByCode[$upper], 'used_default' => false, 'custom' => false];
            }
            return ['department' => mb_substr($raw, 0, 50), 'used_default' => false, 'custom' => true];
        };

        $deriveAccessModesForTier = static function (string $clearanceKey, string $roleKey): array {
            $tier = normalizeClearanceTier($clearanceKey, $roleKey);
            $code = strtoupper((string) ($tier['code'] ?? 'L2'));
            $stockRule = strtolower((string) ($tier['stock_rule'] ?? ''));
            $venueRule = strtolower((string) ($tier['venue_rule'] ?? ''));
            if ($code === 'L4' || in_array($stockRule, ['all', 'full'], true)) {
                $stockMode = ($code === 'L3') ? 'assigned_only' : 'all';
                $venueMode = 'all';
            } elseif ($code === 'L3' || $code === 'L2' || $stockRule === 'yes') {
                $stockMode = 'assigned_only';
                $venueMode = ($venueRule === 'all' || $venueRule === 'yes') ? 'all' : 'assigned_only';
            } else {
                $stockMode = 'none';
                $venueMode = ($venueRule === 'all') ? 'all' : 'assigned_only';
            }
            return [
                'clearance_level' => (string) $tier['key'],
                'clearance_code' => $code,
                'stock_access_mode' => $stockMode,
                'venue_access_mode' => $venueMode,
            ];
        };

        if ($action === 'bulk_preview_users') {
            require_once __DIR__ . '/excel_helper.php';
            if (empty($_FILES['spreadsheet']['tmp_name']) || !is_uploaded_file($_FILES['spreadsheet']['tmp_name'])) {
                echo json_encode(['ok' => false, 'error' => 'Please choose an Excel (.xlsx) or CSV (.csv) file to upload.']);
                exit;
            }
            $origName = (string) ($_FILES['spreadsheet']['name'] ?? 'upload.xlsx');
            $fileSize = (int) ($_FILES['spreadsheet']['size'] ?? 0);
            if ($fileSize > 10 * 1024 * 1024) {
                echo json_encode(['ok' => false, 'error' => 'File is too large (maximum 10 MB).']);
                exit;
            }

            $parsed = parseBulkUsersSpreadsheet($_FILES['spreadsheet']['tmp_name'], $origName);
            if (empty($parsed['ok'])) {
                echo json_encode(['ok' => false, 'error' => (string) ($parsed['error'] ?? 'Failed to parse spreadsheet.')]);
                exit;
            }

            $defaultRole = trim((string) ($_POST['default_role'] ?? 'technician'));
            $defaultDept = trim((string) ($_POST['default_department'] ?? '__role_default__'));
            $duplicateMode = strtolower(trim((string) ($_POST['duplicate_mode'] ?? 'skip')));
            if (!in_array($duplicateMode, ['skip', 'update'], true)) {
                $duplicateMode = 'skip';
            }

            // Preload existing users by username and email
            $existingByEmail = [];
            $existingByUser = [];
            $exStmt = $pdo->query("SELECT `id`, `username`, `email`, `full_name`, `role`, `department` FROM `users`");
            while ($ex = $exStmt->fetch(PDO::FETCH_ASSOC)) {
                $eu = strtolower(trim((string) ($ex['username'] ?? '')));
                $ee = strtolower(trim((string) ($ex['email'] ?? '')));
                if ($eu !== '') {
                    $existingByUser[$eu] = $ex;
                }
                if ($ee !== '') {
                    $existingByEmail[$ee] = $ex;
                }
            }

            $seenFileEmails = [];
            $seenFileUsernames = [];
            $previewRows = [];
            $readyCount = 0;
            $updateCount = 0;
            $skipCount = 0;
            $errorCount = 0;
            $warningCount = 0;

            foreach (($parsed['records'] ?? []) as $rec) {
                $excelRow = (int) ($rec['excel_row'] ?? 0);
                $fullName = trim((string) ($rec['full_name'] ?? ''));
                $username = trim((string) ($rec['username'] ?? ''));
                $email = trim((string) ($rec['email'] ?? ''));
                $phone = trim((string) ($rec['phone'] ?? ''));
                $password = trim((string) ($rec['password'] ?? ''));
                $badgeCode = trim((string) ($rec['badge_code'] ?? ''));
                $rfidUid = trim((string) ($rec['rfid_uid'] ?? ''));
                $rawStatus = strtolower(trim((string) ($rec['status'] ?? 'active')));
                $status = in_array($rawStatus, ['suspended', 'inactive', 'revoked', '0', 'no', 'false'], true) ? 'suspended' : 'active';

                $roleInfo = $resolveRoleInfo((string) ($rec['role'] ?? ''), $defaultRole);
                $deptInfo = $resolveDeptInfo((string) ($rec['department'] ?? ''), $defaultDept, (string) $roleInfo['default_department']);

                $errors = [];
                $warnings = [];

                if ($fullName === '') {
                    $errors[] = 'Full Name is required.';
                }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "Invalid email format '{$email}'.";
                }
                if ($password !== '' && strlen($password) < 6) {
                    $errors[] = 'Custom password must be at least 6 characters (or leave blank to use default password).';
                }

                // Auto-derive preview username if blank
                $autoUsername = false;
                if ($username === '' && $fullName !== '') {
                    $username = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $fullName));
                    if ($username === '') {
                        $username = 'user' . $excelRow;
                    }
                    $username = substr($username, 0, 42);
                    $autoUsername = true;
                }

                if (!$roleInfo['matched']) {
                    $warnings[] = "Role '" . ($roleInfo['raw_input'] ?? '') . "' not recognized; defaulted to {$roleInfo['title']}.";
                } elseif ($roleInfo['used_default']) {
                    $warnings[] = "Blank role → {$roleInfo['title']} (editable below or in bulk after import).";
                }
                if ($deptInfo['custom']) {
                    $warnings[] = "Custom department '{$deptInfo['department']}'.";
                }

                // Permission validation for the resolved role & clearance
                $permCheck = canCallerPerformAction('save_user', $caller, [
                    'clearance_level' => $roleInfo['clearance_level'],
                    'role' => $roleInfo['role_key'],
                ]);
                if (!$permCheck['ok']) {
                    $errors[] = $permCheck['error'];
                }

                // Duplicate checks
                $matchedExisting = null;
                $emailLower = strtolower($email);
                $userLower = strtolower($username);
                if ($emailLower !== '' && isset($existingByEmail[$emailLower])) {
                    $matchedExisting = $existingByEmail[$emailLower];
                } elseif (!$autoUsername && $userLower !== '' && isset($existingByUser[$userLower])) {
                    $matchedExisting = $existingByUser[$userLower];
                } elseif ($autoUsername && $userLower !== '' && isset($existingByUser[$userLower])) {
                    $warnings[] = "Username '@{$username}' exists; a unique suffix will be added automatically.";
                }

                if ($emailLower !== '' && isset($seenFileEmails[$emailLower])) {
                    $errors[] = "Duplicate email '{$email}' appears more than once in this file (row {$seenFileEmails[$emailLower]}).";
                } elseif ($emailLower !== '') {
                    $seenFileEmails[$emailLower] = $excelRow;
                }

                if (!$autoUsername && $userLower !== '' && isset($seenFileUsernames[$userLower])) {
                    $warnings[] = "Duplicate username '@{$username}' in file (row {$seenFileUsernames[$userLower]}); suffix will be added.";
                } elseif ($userLower !== '') {
                    $seenFileUsernames[$userLower] = $excelRow;
                }

                $actionType = 'create';
                if (!empty($errors)) {
                    $actionType = 'error';
                    $errorCount++;
                } elseif ($matchedExisting !== null) {
                    if ($duplicateMode === 'update') {
                        $actionType = 'update';
                        $warnings[] = "Matches existing user #{$matchedExisting['id']} (@{$matchedExisting['username']}) — will update.";
                        $updateCount++;
                    } else {
                        $actionType = 'skip';
                        $warnings[] = "Already exists as @{$matchedExisting['username']} — will be skipped.";
                        $skipCount++;
                    }
                } else {
                    $readyCount++;
                }

                if (!empty($warnings)) {
                    $warningCount++;
                }

                $previewRows[] = [
                    'excel_row' => $excelRow,
                    'include' => in_array($actionType, ['create', 'update'], true),
                    'action_type' => $actionType,
                    'existing_user_id' => $matchedExisting ? (int) $matchedExisting['id'] : 0,
                    'full_name' => $fullName,
                    'username' => $username,
                    'auto_username' => $autoUsername,
                    'email' => $email,
                    'phone' => $phone,
                    'department' => $deptInfo['department'],
                    'role' => $roleInfo['role_key'],
                    'role_title' => $roleInfo['title'],
                    'clearance_level' => $roleInfo['clearance_level'],
                    'clearance_code' => $roleInfo['clearance_code'],
                    'password' => $password,
                    'badge_code' => $badgeCode,
                    'rfid_uid' => $rfidUid,
                    'status' => $status,
                    'errors' => $errors,
                    'warnings' => $warnings,
                ];
            }

            echo json_encode([
                'ok' => true,
                'file_name' => $origName,
                'detected_columns' => $parsed['detected_columns'] ?? [],
                'summary' => [
                    'total' => count($previewRows),
                    'ready' => $readyCount,
                    'updates' => $updateCount,
                    'skipped' => $skipCount,
                    'errors' => $errorCount,
                    'warnings' => $warningCount,
                ],
                'rows' => $previewRows,
            ]);
            exit;
        }

        if ($action === 'bulk_import_users') {
            $rowsIn = $jsonBody['rows'] ?? [];
            if (!is_array($rowsIn) || empty($rowsIn)) {
                echo json_encode(['ok' => false, 'error' => 'No rows provided for bulk import.']);
                exit;
            }
            $defaultPassword = trim((string) ($jsonBody['default_password'] ?? ''));
            $defaultRole = trim((string) ($jsonBody['default_role'] ?? 'technician'));
            $defaultDept = trim((string) ($jsonBody['default_department'] ?? '__role_default__'));
            $duplicateMode = strtolower(trim((string) ($jsonBody['duplicate_mode'] ?? 'skip')));
            if (!in_array($duplicateMode, ['skip', 'update'], true)) {
                $duplicateMode = 'skip';
            }

            $hasPasswordCol = usersTableHasPasswordCol($pdo);
            $defaultPassHash = strlen($defaultPassword) >= 6 ? password_hash($defaultPassword, PASSWORD_BCRYPT) : '';

            $createdIds = [];
            $updatedIds = [];
            $skippedRows = [];
            $errorRows = [];

            foreach ($rowsIn as $idx => $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (array_key_exists('include', $row) && !$row['include']) {
                    continue;
                }

                $excelRow = (int) ($row['excel_row'] ?? ($idx + 2));
                $fullName = trim((string) ($row['full_name'] ?? ''));
                $username = trim((string) ($row['username'] ?? ''));
                $autoUsername = !empty($row['auto_username']);
                $email = trim((string) ($row['email'] ?? ''));
                $phone = trim((string) ($row['phone'] ?? ''));
                $rowPass = trim((string) ($row['password'] ?? ''));
                $badgeCode = trim((string) ($row['badge_code'] ?? ''));
                $rfidUid = trim((string) ($row['rfid_uid'] ?? ''));
                $rawStatus = strtolower(trim((string) ($row['status'] ?? 'active')));
                $badgeStatus = in_array($rawStatus, ['suspended', 'inactive', 'revoked'], true) ? 'suspended' : 'active';
                $isActive = $badgeStatus === 'active' ? 1 : 0;

                if ($fullName === '') {
                    $errorRows[] = "Row {$excelRow}: Full Name is required.";
                    continue;
                }
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errorRows[] = "Row {$excelRow} ({$fullName}): Invalid email '{$email}'.";
                    continue;
                }

                $roleInfo = $resolveRoleInfo((string) ($row['role'] ?? ''), $defaultRole);
                $deptInfo = $resolveDeptInfo((string) ($row['department'] ?? ''), $defaultDept, (string) $roleInfo['default_department']);
                $roleKey = (string) $roleInfo['role_key'];
                $department = (string) $deptInfo['department'];
                $accessModes = $deriveAccessModesForTier((string) $roleInfo['clearance_level'], $roleKey);

                $permCheck = canCallerPerformAction('save_user', $caller, [
                    'clearance_level' => $accessModes['clearance_level'],
                    'role' => $roleKey,
                ]);
                if (!$permCheck['ok']) {
                    $errorRows[] = "Row {$excelRow} ({$fullName}): {$permCheck['error']}";
                    continue;
                }

                // Check existing user match by email or explicit username
                $existingUser = null;
                if ($email !== '') {
                    $stE = $pdo->prepare("SELECT `id`, `username`, `role` FROM `users` WHERE LOWER(`email`) = LOWER(?) LIMIT 1");
                    $stE->execute([$email]);
                    $existingUser = $stE->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if ($existingUser === null && $username !== '' && !$autoUsername) {
                    $stU = $pdo->prepare("SELECT `id`, `username`, `role` FROM `users` WHERE LOWER(`username`) = LOWER(?) LIMIT 1");
                    $stU->execute([$username]);
                    $existingUser = $stU->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                if ($existingUser !== null) {
                    if ($duplicateMode !== 'update') {
                        $skippedRows[] = "Row {$excelRow} ({$fullName}): Already exists as @{$existingUser['username']}.";
                        continue;
                    }
                    $targetId = (int) $existingUser['id'];
                    // Guard non-admin from overwriting higher-tier existing account
                    $existingBadgeSt = $pdo->prepare("SELECT `clearance_level` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
                    $existingBadgeSt->execute([$targetId]);
                    $existingClr = (string) ($existingBadgeSt->fetchColumn() ?: 'L1_VENUE_BASIC');
                    $existingPerm = canCallerPerformAction('save_user', $caller, [
                        'clearance_level' => $existingClr,
                        'role' => (string) ($existingUser['role'] ?? 'user'),
                    ]);
                    if (!$existingPerm['ok']) {
                        $errorRows[] = "Row {$excelRow} ({$fullName}): Cannot modify existing higher-privilege account @{$existingUser['username']}.";
                        continue;
                    }
                    if ($targetId === (int) ($caller['id'] ?? 0) && in_array(strtolower((string) ($caller['role'] ?? '')), ['admin', 'administrator', 'manager'], true) && !in_array($roleKey, ['admin', 'administrator', 'manager'], true)) {
                        $errorRows[] = "Row {$excelRow} ({$fullName}): Skipped self-demotion of your own Administrator account.";
                        continue;
                    }

                    try {
                        $upd = $pdo->prepare("
                            UPDATE `users`
                            SET `full_name` = ?, `phone` = COALESCE(NULLIF(?, ''), `phone`), `role` = ?, `department` = ?, `is_active` = ?
                            WHERE `id` = ?
                        ");
                        $upd->execute([$fullName, $phone, $roleKey, $department, $isActive, $targetId]);

                        if ($rowPass !== '' && strlen($rowPass) >= 6) {
                            $pHash = password_hash($rowPass, PASSWORD_BCRYPT);
                            if ($hasPasswordCol) {
                                $pdo->prepare("UPDATE `users` SET `password_hash` = ?, `password` = ? WHERE `id` = ?")->execute([$pHash, $pHash, $targetId]);
                            } else {
                                $pdo->prepare("UPDATE `users` SET `password_hash` = ? WHERE `id` = ?")->execute([$pHash, $targetId]);
                            }
                        }

                        $chkB = $pdo->prepare("SELECT `id` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
                        $chkB->execute([$targetId]);
                        if ($chkB->fetch()) {
                            $pdo->prepare("
                                UPDATE `user_badges`
                                SET `clearance_level` = ?, `stock_access_mode` = ?, `venue_access_mode` = ?, `badge_status` = ?
                                WHERE `user_id` = ?
                            ")->execute([$accessModes['clearance_level'], $accessModes['stock_access_mode'], $accessModes['venue_access_mode'], $badgeStatus, $targetId]);
                        }
                        $updatedIds[] = $targetId;
                    } catch (Throwable $e) {
                        $errorRows[] = "Row {$excelRow} ({$fullName}): Database update failed (" . $e->getMessage() . ').';
                    }
                    continue;
                }

                // Creating new user
                $finalPassHash = '';
                if ($rowPass !== '') {
                    if (strlen($rowPass) < 6) {
                        $errorRows[] = "Row {$excelRow} ({$fullName}): Password must be at least 6 characters.";
                        continue;
                    }
                    $finalPassHash = password_hash($rowPass, PASSWORD_BCRYPT);
                } elseif ($defaultPassHash !== '') {
                    $finalPassHash = $defaultPassHash;
                } else {
                    $errorRows[] = "Row {$excelRow} ({$fullName}): Provide a row Password or set a Default Initial Password (min 6 chars).";
                    continue;
                }

                if ($username === '') {
                    $username = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $fullName));
                    if ($username === '') {
                        $username = 'user' . time();
                    }
                }
                $username = substr($username, 0, 42);
                $baseUser = $username;
                $suffix = 1;
                while (true) {
                    $chkU = $pdo->prepare("SELECT `id` FROM `users` WHERE LOWER(`username`) = LOWER(?) LIMIT 1");
                    $chkU->execute([$username]);
                    if (!$chkU->fetch()) {
                        break;
                    }
                    $username = substr($baseUser, 0, 40) . '_' . $suffix;
                    $suffix++;
                    if ($suffix > 999) {
                        $username = substr($baseUser, 0, 36) . '_' . random_int(1000, 9999);
                        break;
                    }
                }

                $emailDb = $email !== '' ? $email : null;

                try {
                    if ($hasPasswordCol) {
                        $ins = $pdo->prepare("
                            INSERT INTO `users`
                            (`username`, `full_name`, `email`, `password_hash`, `password`, `phone`, `role`, `department`, `profile_image`, `assigned_checkpoint_type`, `assigned_checkpoint_id`, `is_active`, `must_change_password`)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, 1)
                        ");
                        $ins->execute([$username, $fullName, $emailDb, $finalPassHash, $finalPassHash, $phone, $roleKey, $department, $isActive]);
                    } else {
                        $ins = $pdo->prepare("
                            INSERT INTO `users`
                            (`username`, `full_name`, `email`, `password_hash`, `phone`, `role`, `department`, `profile_image`, `assigned_checkpoint_type`, `assigned_checkpoint_id`, `is_active`, `must_change_password`)
                            VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, 1)
                        ");
                        $ins->execute([$username, $fullName, $emailDb, $finalPassHash, $phone, $roleKey, $department, $isActive]);
                    }
                    $newId = (int) $pdo->lastInsertId();

                    $finalBadge = $badgeCode !== '' ? strtoupper($badgeCode) : generateNextDepartmentBadgeCode($pdo, $department, $newId, 2);
                    $finalRfid = $rfidUid !== '' ? $rfidUid : ('RFID-88' . str_pad((string) $newId, 2, '0', STR_PAD_LEFT));

                    $chkBadge = $pdo->prepare("SELECT `id` FROM `user_badges` WHERE `badge_code` = ? LIMIT 1");
                    $chkBadge->execute([$finalBadge]);
                    if ($chkBadge->fetch()) {
                        $finalBadge .= '-' . random_int(10, 99);
                    }

                    $pdo->prepare("
                        INSERT INTO `user_badges`
                        (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status`, `issued_at`, `expires_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR))
                    ")->execute([$newId, $finalBadge, $finalRfid, $accessModes['clearance_level'], $accessModes['stock_access_mode'], $accessModes['venue_access_mode'], $badgeStatus]);

                    $createdIds[] = $newId;
                } catch (Throwable $e) {
                    $errorRows[] = "Row {$excelRow} ({$fullName}): Could not save user (" . $e->getMessage() . ').';
                }
            }

            $totalImported = count($createdIds) + count($updatedIds);
            $payload = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
            echo json_encode([
                'ok' => $totalImported > 0 || empty($errorRows),
                'message' => $totalImported > 0
                    ? ('Bulk import complete: ' . count($createdIds) . ' created' . (count($updatedIds) > 0 ? ', ' . count($updatedIds) . ' updated' : '') . (count($skippedRows) > 0 ? ', ' . count($skippedRows) . ' skipped' : '') . '.')
                    : 'No users were imported. Review the row notes below.',
                'created_count' => count($createdIds),
                'updated_count' => count($updatedIds),
                'skipped_count' => count($skippedRows),
                'error_count' => count($errorRows),
                'created_ids' => $createdIds,
                'updated_ids' => $updatedIds,
                'imported_ids' => array_values(array_unique(array_merge($createdIds, $updatedIds))),
                'skipped' => $skippedRows,
                'errors' => $errorRows,
                'payload' => $payload,
            ]);
            exit;
        }

        if ($action === 'bulk_update_users') {
            $mode = strtolower(trim((string) ($jsonBody['mode'] ?? 'batch')));
            $syncClearanceDefault = !array_key_exists('sync_clearance', $jsonBody) || (bool) $jsonBody['sync_clearance'];
            $syncBadgeDefault = !empty($jsonBody['sync_badge_prefix']);
            $callerId = (int) ($caller['id'] ?? 0);
            $callerIsAdmin = in_array(strtolower(trim((string) ($caller['role'] ?? ''))), ['admin', 'administrator', 'manager'], true);

            $itemsToUpdate = [];
            if ($mode === 'rows') {
                $rawUpdates = $jsonBody['updates'] ?? [];
                if (!is_array($rawUpdates) || empty($rawUpdates)) {
                    echo json_encode(['ok' => false, 'error' => 'No user changes submitted.']);
                    exit;
                }
                foreach ($rawUpdates as $u) {
                    if (!is_array($u)) continue;
                    $uid = (int) ($u['id'] ?? $u['user_id'] ?? 0);
                    if ($uid <= 0) continue;
                    $itemsToUpdate[] = [
                        'id' => $uid,
                        'department' => array_key_exists('department', $u) ? trim((string) $u['department']) : null,
                        'role' => array_key_exists('role', $u) ? trim((string) $u['role']) : null,
                        'badge_status' => array_key_exists('badge_status', $u) ? trim((string) $u['badge_status']) : null,
                        'sync_clearance' => array_key_exists('sync_clearance', $u) ? (bool) $u['sync_clearance'] : $syncClearanceDefault,
                    ];
                }
            } else {
                $userIds = $jsonBody['user_ids'] ?? [];
                if (!is_array($userIds) || empty($userIds)) {
                    echo json_encode(['ok' => false, 'error' => 'Select at least one personnel record to bulk edit.']);
                    exit;
                }
                $batchDept = array_key_exists('department', $jsonBody) ? trim((string) $jsonBody['department']) : '';
                $batchRole = array_key_exists('role', $jsonBody) ? trim((string) $jsonBody['role']) : '';
                $batchStatus = array_key_exists('badge_status', $jsonBody) ? trim((string) $jsonBody['badge_status']) : '';
                if ($batchDept === '' && $batchRole === '' && $batchStatus === '') {
                    echo json_encode(['ok' => false, 'error' => 'Choose a new Department, Role, or Status to apply.']);
                    exit;
                }
                foreach ($userIds as $rawId) {
                    $uid = (int) $rawId;
                    if ($uid <= 0) continue;
                    $itemsToUpdate[] = [
                        'id' => $uid,
                        'department' => $batchDept !== '' ? $batchDept : null,
                        'role' => $batchRole !== '' ? $batchRole : null,
                        'badge_status' => $batchStatus !== '' ? $batchStatus : null,
                        'sync_clearance' => $syncClearanceDefault,
                    ];
                }
            }

            $updatedIds = [];
            $errors = [];

            foreach ($itemsToUpdate as $item) {
                $uid = (int) $item['id'];
                $uStmt = $pdo->prepare("
                    SELECT u.`id`, u.`username`, u.`full_name`, u.`role`, u.`department`, u.`is_active`,
                           ub.`clearance_level`, ub.`badge_status`
                    FROM `users` u
                    LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
                    WHERE u.`id` = ?
                    LIMIT 1
                ");
                $uStmt->execute([$uid]);
                $existing = $uStmt->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    $errors[] = "User #{$uid} not found.";
                    continue;
                }

                $curRole = strtolower(trim((string) ($existing['role'] ?? 'user')));
                $curDept = trim((string) ($existing['department'] ?? 'Operations'));
                $curClr = trim((string) ($existing['clearance_level'] ?? 'L1_VENUE_BASIC'));
                $curName = trim((string) ($existing['full_name'] ?: $existing['username'] ?: ('User #' . $uid)));

                // Verify caller is authorized to touch this existing user
                $curPerm = canCallerPerformAction('save_user', $caller, [
                    'clearance_level' => $curClr,
                    'role' => $curRole,
                ]);
                if (!$curPerm['ok']) {
                    $errors[] = "{$curName}: {$curPerm['error']}";
                    continue;
                }

                $newDept = ($item['department'] !== null && $item['department'] !== '') ? mb_substr($item['department'], 0, 50) : $curDept;
                $newRoleKey = $curRole;
                $newAccessModes = null;
                $roleChanged = false;

                if ($item['role'] !== null && $item['role'] !== '') {
                    $rInfo = $resolveRoleInfo($item['role'], $curRole);
                    $newRoleKey = (string) $rInfo['role_key'];
                    $roleChanged = (strcasecmp($newRoleKey, $curRole) !== 0);
                    $newAccessModes = $deriveAccessModesForTier((string) $rInfo['clearance_level'], $newRoleKey);

                    if ($uid === $callerId && $callerIsAdmin && !in_array($newRoleKey, ['admin', 'administrator', 'manager'], true)) {
                        $errors[] = "{$curName}: Skipped role change to prevent demoting your own Administrator account.";
                        continue;
                    }

                    $newPerm = canCallerPerformAction('save_user', $caller, [
                        'clearance_level' => $item['sync_clearance'] ? $newAccessModes['clearance_level'] : $curClr,
                        'role' => $newRoleKey,
                    ]);
                    if (!$newPerm['ok']) {
                        $errors[] = "{$curName}: {$newPerm['error']}";
                        continue;
                    }
                }

                $newBadgeStatus = null;
                $newIsActive = (int) ($existing['is_active'] ?? 1);
                if ($item['badge_status'] !== null && $item['badge_status'] !== '') {
                    $stLower = strtolower($item['badge_status']);
                    if (in_array($stLower, ['active', 'suspended', 'revoked'], true)) {
                        $newBadgeStatus = $stLower;
                        $newIsActive = ($stLower === 'active') ? 1 : 0;
                    }
                }

                try {
                    $pdo->prepare("UPDATE `users` SET `department` = ?, `role` = ?, `is_active` = ? WHERE `id` = ?")
                        ->execute([$newDept, $newRoleKey, $newIsActive, $uid]);

                    // If user is no longer a Gate Controller, clear locked checkpoint assignment
                    if ($roleChanged && $curRole === 'stock_controller' && $newRoleKey !== 'stock_controller') {
                        $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL WHERE `id` = ?")
                            ->execute([$uid]);
                    }

                    $deptChanged = (strcasecmp($newDept, $curDept) !== 0);
                    $shouldSyncBadge = ($newAccessModes !== null && $item['sync_clearance']) || $newBadgeStatus !== null || ($syncBadgeDefault && $deptChanged);
                    if ($shouldSyncBadge) {
                        $chkB = $pdo->prepare("SELECT `id`, `badge_code`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
                        $chkB->execute([$uid]);
                        $bRow = $chkB->fetch(PDO::FETCH_ASSOC);

                        $clrVal = ($newAccessModes !== null && $item['sync_clearance']) ? $newAccessModes['clearance_level'] : (string) ($bRow['clearance_level'] ?? $curClr);
                        $stkVal = ($newAccessModes !== null && $item['sync_clearance']) ? $newAccessModes['stock_access_mode'] : (string) ($bRow['stock_access_mode'] ?? 'assigned_only');
                        $venVal = ($newAccessModes !== null && $item['sync_clearance']) ? $newAccessModes['venue_access_mode'] : (string) ($bRow['venue_access_mode'] ?? 'all');
                        $stVal = $newBadgeStatus !== null ? $newBadgeStatus : (string) ($bRow['badge_status'] ?? 'active');
                        $newBadgeCodeVal = (string) ($bRow['badge_code'] ?? '');
                        if ($syncBadgeDefault && $deptChanged) {
                            $newBadgeCodeVal = generateNextDepartmentBadgeCode($pdo, $newDept, $uid, 2);
                        }

                        if ($bRow) {
                            if ($newBadgeCodeVal !== '' && $newBadgeCodeVal !== (string) ($bRow['badge_code'] ?? '')) {
                                $pdo->prepare("
                                    UPDATE `user_badges`
                                    SET `badge_code` = ?, `clearance_level` = ?, `stock_access_mode` = ?, `venue_access_mode` = ?, `badge_status` = ?
                                    WHERE `user_id` = ?
                                ")->execute([$newBadgeCodeVal, $clrVal, $stkVal, $venVal, $stVal, $uid]);
                            } else {
                                $pdo->prepare("
                                    UPDATE `user_badges`
                                    SET `clearance_level` = ?, `stock_access_mode` = ?, `venue_access_mode` = ?, `badge_status` = ?
                                    WHERE `user_id` = ?
                                ")->execute([$clrVal, $stkVal, $venVal, $stVal, $uid]);
                            }
                        } else {
                            $bCode = $newBadgeCodeVal !== '' ? $newBadgeCodeVal : generateNextDepartmentBadgeCode($pdo, $newDept, $uid, 2);
                            $rUid = 'RFID-88' . str_pad((string) $uid, 2, '0', STR_PAD_LEFT);
                            $pdo->prepare("
                                INSERT INTO `user_badges`
                                (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status`, `issued_at`, `expires_at`)
                                VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR))
                            ")->execute([$uid, $bCode, $rUid, $clrVal, $stkVal, $venVal, $stVal]);
                        }
                    }

                    $updatedIds[] = $uid;
                } catch (Throwable $e) {
                    $errors[] = "{$curName}: Update failed (" . $e->getMessage() . ').';
                }
            }

            $payload = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
            echo json_encode([
                'ok' => count($updatedIds) > 0,
                'message' => count($updatedIds) > 0
                    ? ('Updated ' . count($updatedIds) . ' personnel ' . (count($updatedIds) === 1 ? 'record' : 'records') . ' successfully.')
                    : (!empty($errors) ? $errors[0] : 'No records were updated.'),
                'updated_count' => count($updatedIds),
                'updated_ids' => $updatedIds,
                'errors' => $errors,
                'payload' => $payload,
            ]);
            exit;
        }
    }

    
    if ($action === 'get_roles') {
        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode(['ok' => true, 'roles' => $full['roles']]);
        exit;
    }

    if ($action === 'save_role') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_role', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        ensureRolesTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $title = trim((string) ($_POST['title'] ?? $jsonBody['title'] ?? ''));
        $roleKey = strtolower(trim((string) ($_POST['role_key'] ?? $jsonBody['role_key'] ?? '')));
        $clearanceLevel = trim((string) ($_POST['clearance_level'] ?? $jsonBody['clearance_level'] ?? 'L2_TECH_STAGE'));
        $department = trim((string) ($_POST['department'] ?? $jsonBody['department'] ?? 'Audio'));
        $description = trim((string) ($_POST['description'] ?? $jsonBody['description'] ?? ''));
        $isActive = isset($_POST['is_active']) ? (int) $_POST['is_active'] : (int) ($jsonBody['is_active'] ?? 1);

        if ($title === '') {
            echo json_encode(['ok' => false, 'error' => 'Role title is required.']);
            exit;
        }
        if ($roleKey === '') {
            $roleKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $title));
        }

        $tier = normalizeClearanceTier($clearanceLevel, $roleKey);
        $normClearance = $tier['key'];

        if ($id > 0) {
            $upd = $pdo->prepare("
                UPDATE `roles`
                SET `title` = ?, `role_name` = ?, `role_key` = ?, `clearance_level` = ?, `department` = ?, `description` = ?, `is_active` = ?
                WHERE `id` = ?
            ");
            $upd->execute([$title, $title, $roleKey, $normClearance, $department, $description, $isActive, $id]);
        } else {
            $dup = $pdo->prepare("SELECT `id` FROM `roles` WHERE `role_key` = ?");
            $dup->execute([$roleKey]);
            if ($dup->fetch()) {
                $roleKey .= '_' . rand(10, 99);
            }
            $ins = $pdo->prepare("
                INSERT INTO `roles` (`role_key`, `role_name`, `title`, `clearance_level`, `department`, `description`, `is_system`, `is_active`)
                VALUES (?, ?, ?, ?, ?, ?, 0, ?)
            ");
            $ins->execute([$roleKey, $title, $title, $normClearance, $department, $description, $isActive]);
            $id = (int) $pdo->lastInsertId();
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => 'Role definition saved successfully.',
            'role_id' => $id,
            'roles' => $full['roles'],
        ]);
        exit;
    }

    if ($action === 'delete_role') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_role', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        ensureRolesTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $roleKey = strtolower(trim((string) ($_POST['role_key'] ?? $jsonBody['role_key'] ?? '')));

        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT * FROM `roles` WHERE `id` = ?");
            $stmt->execute([$id]);
            $r = $stmt->fetch();
        } elseif ($roleKey !== '') {
            $stmt = $pdo->prepare("SELECT * FROM `roles` WHERE `role_key` = ?");
            $stmt->execute([$roleKey]);
            $r = $stmt->fetch();
        } else {
            $r = null;
        }

        if (!$r) {
            echo json_encode(['ok' => false, 'error' => 'Role not found.']);
            exit;
        }

        $rKey = strtolower((string)$r['role_key']);
        if ((int)$r['is_system'] === 1 || in_array($rKey, ['admin', 'stock_controller'], true)) {
            echo json_encode(['ok' => false, 'error' => "System core role '{$r['title']}' is protected and cannot be deleted."]);
            exit;
        }

        $checkUsers = $pdo->prepare("SELECT COUNT(*) FROM `users` WHERE `role` = ?");
        $checkUsers->execute([$rKey]);
        $assignedCount = (int) $checkUsers->fetchColumn();
        if ($assignedCount > 0) {
            echo json_encode([
                'ok' => false,
                'error' => "Cannot delete '{$r['title']}': {$assignedCount} personnel members are currently assigned to this role. Please reassign them first.",
            ]);
            exit;
        }

        $del = $pdo->prepare("DELETE FROM `roles` WHERE `id` = ?");
        $del->execute([(int)$r['id']]);

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => "Role '{$r['title']}' deleted successfully.",
            'roles' => $full['roles'],
        ]);
        exit;
    }

    if ($action === 'get_departments') {
        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode(['ok' => true, 'departments' => $full['departments']]);
        exit;
    }

    if ($action === 'save_department') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_department', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? $jsonBody['name'] ?? ''));
        $code = strtoupper(trim((string) ($_POST['code'] ?? $jsonBody['code'] ?? '')));
        $badgePrefix = sanitizeBadgePrefix((string) ($_POST['badge_prefix'] ?? $jsonBody['badge_prefix'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? $jsonBody['description'] ?? ''));
        $isActive = isset($_POST['is_active']) ? (int) $_POST['is_active'] : (int) ($jsonBody['is_active'] ?? 1);

        if ($name === '') {
            echo json_encode(['ok' => false, 'error' => 'Department name is required.']);
            exit;
        }
        if ($code === '') {
            $code = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $name), 0, 6));
        }
        if ($badgePrefix === '') {
            $badgePrefix = defaultBadgePrefixForDepartment($name, $code);
        }

        ensureDepartmentsTable($pdo);

        if ($id > 0) {
            $chk = $pdo->prepare("SELECT `id` FROM `departments` WHERE `code` = ? AND `id` != ?");
            $chk->execute([$code, $id]);
            if ($chk->fetch()) {
                echo json_encode(['ok' => false, 'error' => "Department code '{$code}' is already in use by another department."]);
                exit;
            }
            $stmt = $pdo->prepare("UPDATE `departments` SET `name` = ?, `code` = ?, `badge_prefix` = ?, `description` = ?, `is_active` = ? WHERE `id` = ?");
            $stmt->execute([$name, $code, $badgePrefix, $description, $isActive, $id]);
            $msg = "Department '{$name}' updated successfully (Badge Prefix: {$badgePrefix}).";
        } else {
            $chk = $pdo->prepare("SELECT `id` FROM `departments` WHERE `code` = ?");
            $chk->execute([$code]);
            if ($chk->fetch()) {
                echo json_encode(['ok' => false, 'error' => "Department code '{$code}' already exists."]);
                exit;
            }
            $stmt = $pdo->prepare("INSERT INTO `departments` (`name`, `code`, `badge_prefix`, `description`, `is_active`) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$name, $code, $badgePrefix, $description, $isActive]);
            $id = (int) $pdo->lastInsertId();
            $msg = "Department '{$name}' created successfully (Badge Prefix: {$badgePrefix}).";
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => $msg,
            'department_id' => $id,
            'departments' => $full['departments'],
        ]);
        exit;
    }

    if ($action === 'save_department_badge_prefixes') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_department', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureDepartmentsTable($pdo);
        $prefixes = $jsonBody['prefixes'] ?? [];
        if (!is_array($prefixes) || empty($prefixes)) {
            echo json_encode(['ok' => false, 'error' => 'No department badge prefixes submitted.']);
            exit;
        }
        $upd = $pdo->prepare("UPDATE `departments` SET `badge_prefix` = ? WHERE `id` = ?");
        $updated = 0;
        foreach ($prefixes as $item) {
            if (!is_array($item)) continue;
            $did = (int) ($item['id'] ?? 0);
            $pref = sanitizeBadgePrefix((string) ($item['badge_prefix'] ?? ''));
            if ($did > 0 && $pref !== '') {
                $upd->execute([$pref, $did]);
                $updated++;
            }
        }
        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => "Saved badge prefixes for {$updated} departments.",
            'updated_count' => $updated,
            'payload' => $full,
        ]);
        exit;
    }

    if ($action === 'department_badges_sync') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_department', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureDepartmentsTable($pdo);

        $apply = !empty($jsonBody['apply']);
        $savePrefixes = !array_key_exists('save_prefixes', $jsonBody) || (bool) $jsonBody['save_prefixes'];
        $padDigits = max(2, min(4, (int) ($jsonBody['pad_digits'] ?? 2)));
        $scopeDept = trim((string) ($jsonBody['scope_department'] ?? 'all'));
        $onlyLegacy = !empty($jsonBody['only_legacy']);
        $customPrefixesIn = is_array($jsonBody['prefixes'] ?? null) ? $jsonBody['prefixes'] : [];

        // Build effective department -> prefix map (DB + unsaved overrides from modal)
        $deptRows = $pdo->query("SELECT `id`, `code`, `name`, `badge_prefix` FROM `departments` ORDER BY `name` ASC")->fetchAll(PDO::FETCH_ASSOC);
        $overrideById = [];
        $overrideByName = [];
        foreach ($customPrefixesIn as $pItem) {
            if (!is_array($pItem)) continue;
            $pref = sanitizeBadgePrefix((string) ($pItem['badge_prefix'] ?? ''));
            if ($pref === '') continue;
            $did = (int) ($pItem['id'] ?? 0);
            $dname = strtolower(trim((string) ($pItem['name'] ?? '')));
            if ($did > 0) $overrideById[$did] = $pref;
            if ($dname !== '') $overrideByName[$dname] = $pref;
        }

        $deptPrefixLookup = [];
        foreach ($deptRows as $dr) {
            $did = (int) $dr['id'];
            $dn = strtolower(trim((string) $dr['name']));
            $dc = strtolower(trim((string) $dr['code']));
            $pref = $overrideById[$did]
                ?? $overrideByName[$dn]
                ?? sanitizeBadgePrefix((string) ($dr['badge_prefix'] ?? ''))
                ?: defaultBadgePrefixForDepartment((string) $dr['name'], (string) $dr['code']);
            if ($dn !== '') $deptPrefixLookup[$dn] = $pref;
            if ($dc !== '') $deptPrefixLookup[$dc] = $pref;
        }
        foreach ($overrideByName as $dn => $pref) {
            $deptPrefixLookup[$dn] = $pref;
        }

        // Persist updated department prefixes first if applying
        if ($apply && $savePrefixes && !empty($overrideById)) {
            $updPref = $pdo->prepare("UPDATE `departments` SET `badge_prefix` = ? WHERE `id` = ?");
            foreach ($overrideById as $did => $pref) {
                $updPref->execute([$pref, $did]);
            }
        }

        // Load all users + current badges ordered stably by ID
        $users = $pdo->query("
            SELECT u.`id`, u.`full_name`, u.`username`, u.`department`, u.`role`,
                   ub.`badge_code`, ub.`clearance_level`
            FROM `users` u
            LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
            ORDER BY u.`id` ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $scopeLower = strtolower($scopeDept);
        $isLegacyBadge = static function (string $code): bool {
            $u = strtoupper(trim($code));
            return $u === '' || strpos($u, 'REW-BADGE-') === 0 || strpos($u, 'ABL-BDG-') === 0 || strpos($u, 'ABL-') === 0;
        };

        // Determine which users are selected for re-numbering vs untouched
        $targetUsers = [];
        $untouchedCodes = [];
        foreach ($users as $u) {
            $uid = (int) $u['id'];
            $uDept = trim((string) ($u['department'] ?? 'Operations'));
            $uDeptLower = strtolower($uDept);
            $curBadge = strtoupper(trim((string) ($u['badge_code'] ?? '')));

            $prefix = $deptPrefixLookup[$uDeptLower] ?? defaultBadgePrefixForDepartment($uDept, '');
            $inScope = ($scopeLower === 'all' || $scopeLower === '' || $uDeptLower === $scopeLower || strtolower($prefix) === $scopeLower);
            $matchesLegacy = (!$onlyLegacy || $isLegacyBadge($curBadge));

            if ($inScope && $matchesLegacy) {
                $targetUsers[] = [
                    'id' => $uid,
                    'full_name' => (string) ($u['full_name'] ?: $u['username'] ?: ('User #' . $uid)),
                    'username' => (string) ($u['username'] ?? ''),
                    'department' => $uDept,
                    'role' => (string) ($u['role'] ?? 'user'),
                    'old_badge' => $curBadge !== '' ? $curBadge : ('REW-BADGE-' . str_pad((string) $uid, 4, '0', STR_PAD_LEFT)),
                    'prefix' => $prefix,
                    'has_badge_row' => ($u['badge_code'] !== null),
                ];
            } elseif ($curBadge !== '') {
                $untouchedCodes[$curBadge] = true;
            }
        }

        // Assign sequential numbers per prefix (skipping any codes already held by untouched users)
        $prefixCounters = [];
        $plan = [];
        $changedCount = 0;
        foreach ($targetUsers as $tu) {
            $pref = $tu['prefix'];
            $seq = ($prefixCounters[$pref] ?? 0) + 1;
            while (true) {
                $cand = $pref . '-' . str_pad((string) $seq, $padDigits, '0', STR_PAD_LEFT);
                if (!isset($untouchedCodes[strtoupper($cand)])) {
                    break;
                }
                $seq++;
            }
            $prefixCounters[$pref] = $seq;
            $untouchedCodes[strtoupper($cand)] = true;

            $changed = (strtoupper($tu['old_badge']) !== strtoupper($cand));
            if ($changed) $changedCount++;

            $plan[] = [
                'user_id' => $tu['id'],
                'full_name' => $tu['full_name'],
                'username' => $tu['username'],
                'department' => $tu['department'],
                'prefix' => $pref,
                'old_badge' => $tu['old_badge'],
                'new_badge' => $cand,
                'changed' => $changed,
                'has_badge_row' => $tu['has_badge_row'],
            ];
        }

        if (!$apply) {
            echo json_encode([
                'ok' => true,
                'preview' => true,
                'total_matched' => count($plan),
                'changed_count' => $changedCount,
                'plan' => $plan,
            ]);
            exit;
        }

        // Safe two-phase update inside transaction so swapping e.g. REAV-02 <-> REAV-01 never hits UNIQUE constraint
        $appliedCount = 0;
        try {
            $pdo->beginTransaction();
            $toSwap = array_values(array_filter($plan, static fn($p) => $p['changed'] || !$p['has_badge_row']));

            // Phase 1: Assign temporary unique codes for existing badge rows being changed
            $tmpUpd = $pdo->prepare("UPDATE `user_badges` SET `badge_code` = ? WHERE `user_id` = ?");
            foreach ($toSwap as $p) {
                if ($p['has_badge_row']) {
                    $tmpCode = 'TMP-' . $p['user_id'] . '-' . substr(md5((string) $p['user_id'] . microtime(true)), 0, 6);
                    $tmpUpd->execute([$tmpCode, $p['user_id']]);
                }
            }

            // Phase 2: Write final department-prefixed badge codes (or insert missing user_badges row)
            $finalUpd = $pdo->prepare("UPDATE `user_badges` SET `badge_code` = ? WHERE `user_id` = ?");
            $finalIns = $pdo->prepare("
                INSERT INTO `user_badges`
                (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status`, `issued_at`, `expires_at`)
                VALUES (?, ?, ?, 'L2_TECH_STAGE', 'assigned_only', 'all', 'active', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR))
            ");
            foreach ($toSwap as $p) {
                if ($p['has_badge_row']) {
                    $finalUpd->execute([$p['new_badge'], $p['user_id']]);
                } else {
                    $rfid = 'RFID-88' . str_pad((string) $p['user_id'], 2, '0', STR_PAD_LEFT);
                    $finalIns->execute([$p['user_id'], $p['new_badge'], $rfid]);
                }
                $appliedCount++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            echo json_encode(['ok' => false, 'error' => 'Failed to update badge codes: ' . $e->getMessage()]);
            exit;
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'applied' => true,
            'updated_count' => $appliedCount,
            'message' => "Updated {$appliedCount} badge " . ($appliedCount === 1 ? 'code' : 'codes') . " using department prefixes.",
            'payload' => $full,
        ]);
        exit;
    }

    if ($action === 'regenerate_user_badge') {
        $caller = getCallerUser($pdo);
        $uid = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        if ($uid <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Valid user_id is required.']);
            exit;
        }
        $uSt = $pdo->prepare("
            SELECT u.`id`, u.`full_name`, u.`username`, u.`department`, u.`role`,
                   ub.`badge_code`, ub.`clearance_level`
            FROM `users` u
            LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
            WHERE u.`id` = ?
            LIMIT 1
        ");
        $uSt->execute([$uid]);
        $target = $uSt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            echo json_encode(['ok' => false, 'error' => 'User not found.']);
            exit;
        }
        $authCheck = canCallerPerformAction('save_user', $caller, [
            'clearance_level' => (string) ($target['clearance_level'] ?? 'L2_TECH_STAGE'),
            'role' => (string) ($target['role'] ?? 'user'),
        ]);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $customCode = strtoupper(trim((string) ($_POST['badge_code'] ?? $jsonBody['badge_code'] ?? '')));
        $padDigits = max(2, min(4, (int) ($_POST['pad_digits'] ?? $jsonBody['pad_digits'] ?? 2)));
        $prefixOverride = trim((string) ($_POST['prefix'] ?? $jsonBody['prefix'] ?? ''));

        if ($customCode !== '') {
            if (!preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,30}$/', $customCode)) {
                echo json_encode(['ok' => false, 'error' => 'Badge code may only contain letters, numbers, hyphens, and underscores.']);
                exit;
            }
            $dup = $pdo->prepare("SELECT `user_id` FROM `user_badges` WHERE UPPER(`badge_code`) = UPPER(?) AND `user_id` != ? LIMIT 1");
            $dup->execute([$customCode, $uid]);
            if ($dup->fetch()) {
                echo json_encode(['ok' => false, 'error' => "Badge code '{$customCode}' is already assigned to another staff member."]);
                exit;
            }
            $newBadge = $customCode;
        } else {
            $newBadge = generateNextDepartmentBadgeCode(
                $pdo,
                (string) ($target['department'] ?? 'Operations'),
                $uid,
                $padDigits,
                $prefixOverride !== '' ? $prefixOverride : null
            );
        }

        if ($target['badge_code'] !== null) {
            $pdo->prepare("UPDATE `user_badges` SET `badge_code` = ? WHERE `user_id` = ?")->execute([$newBadge, $uid]);
        } else {
            $rfid = 'RFID-88' . str_pad((string) $uid, 2, '0', STR_PAD_LEFT);
            $tier = normalizeClearanceTier('', (string) ($target['role'] ?? 'user'));
            $pdo->prepare("
                INSERT INTO `user_badges`
                (`user_id`, `badge_code`, `rfid_uid`, `clearance_level`, `stock_access_mode`, `venue_access_mode`, `badge_status`, `issued_at`, `expires_at`)
                VALUES (?, ?, ?, ?, 'assigned_only', 'all', 'active', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR))
            ")->execute([$uid, $newBadge, $rfid, $tier['key']]);
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'user_id' => $uid,
            'badge_code' => $newBadge,
            'message' => "Updated badge code for {$target['full_name']} to {$newBadge}.",
            'payload' => $full,
        ]);
        exit;
    }

    if ($action === 'delete_department') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_department', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM `departments` WHERE `id` = ?");
        $stmt->execute([$id]);
        $dept = $stmt->fetch();
        if (!$dept) {
            echo json_encode(['ok' => false, 'error' => 'Department not found.']);
            exit;
        }

        $deptName = $dept['name'];
        $deptCode = $dept['code'];
        $chkUsers = $pdo->prepare("SELECT COUNT(*) FROM `users` WHERE LOWER(`department`) = ? OR LOWER(`department`) = ?");
        $chkUsers->execute([strtolower($deptName), strtolower($deptCode)]);
        $userCount = (int) $chkUsers->fetchColumn();

        if ($userCount > 0) {
            echo json_encode([
                'ok' => false,
                'error' => "Cannot delete department '{$deptName}': {$userCount} staff members are currently assigned to it. Please reassign them first.",
            ]);
            exit;
        }

        // Mark initial seeding complete so deleted default departments are never re-inserted
        try {
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('departments_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        } catch (Throwable $e) {}

        $delStmt = $pdo->prepare("DELETE FROM `departments` WHERE `id` = ?");
        $delStmt->execute([$id]);
        if ($delStmt->rowCount() <= 0) {
            echo json_encode([
                'ok' => false,
                'error' => "Failed to delete department '{$deptName}'. Please refresh and try again.",
            ]);
            exit;
        }
        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode([
            'ok' => true,
            'message' => "Department '{$deptName}' deleted successfully.",
            'departments' => $full['departments'],
        ]);
        exit;
    }

    if ($action === 'get_navigation') {
        echo json_encode([
            'ok' => true,
            'navigationConfig' => getNavigationConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'toggle_main_nav') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureNavigationTables($pdo);
        $group = trim((string) ($_POST['group'] ?? $jsonBody['group'] ?? 'main'));
        $settingKey = ($group === 'workspace') ? 'workspace_nav_enabled' : 'main_nav_enabled';
        $enabledRaw = $_POST['enabled'] ?? $jsonBody['enabled'] ?? 1;
        $enabledStr = ((int) $enabledRaw === 1 || $enabledRaw === true || $enabledRaw === 'true') ? '1' : '0';
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = ?")
            ->execute([$settingKey, $enabledStr, $enabledStr]);

        $navCfg = getNavigationConfig($pdo);
        $labelTxt = ($group === 'workspace') ? 'Checkpoint Controls bar' : 'Main navigation bar';
        echo json_encode([
            'ok' => true,
            'message' => $enabledStr === '1' ? "{$labelTxt} enabled." : "{$labelTxt} disabled.",
            'navigationConfig' => $navCfg,
        ]);
        exit;
    }

    if ($action === 'save_nav_item') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureNavigationTables($pdo);

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $navGroup = trim((string) ($_POST['nav_group'] ?? $jsonBody['nav_group'] ?? 'main'));
        $navGroup = ($navGroup === 'workspace') ? 'workspace' : 'main';
        $label = trim((string) ($_POST['label'] ?? $jsonBody['label'] ?? ''));
        $navKeyRaw = trim((string) ($_POST['nav_key'] ?? $jsonBody['nav_key'] ?? ''));
        $navTarget = trim((string) ($_POST['nav_target'] ?? $jsonBody['nav_target'] ?? 'overview'));
        $icon = trim((string) ($_POST['icon'] ?? $jsonBody['icon'] ?? 'assets/nav-overview-inactive.svg'));
        $activeIcon = trim((string) ($_POST['active_icon'] ?? $jsonBody['active_icon'] ?? ''));
        $badgeType = trim((string) ($_POST['badge_type'] ?? $jsonBody['badge_type'] ?? 'none'));
        $badgeText = trim((string) ($_POST['badge_text'] ?? $jsonBody['badge_text'] ?? ''));
        $allowedRoles = trim((string) ($_POST['allowed_roles'] ?? $jsonBody['allowed_roles'] ?? 'all'));
        $sortOrder = (int) ($_POST['sort_order'] ?? $jsonBody['sort_order'] ?? 10);
        $isEnabled = isset($_POST['is_enabled']) ? ((int) $_POST['is_enabled'] ? 1 : 0) : ((int) ($jsonBody['is_enabled'] ?? 1) ? 1 : 0);

        if ($label === '') {
            echo json_encode(['ok' => false, 'error' => 'Navigation item label is required.']);
            exit;
        }
        if ($navTarget === '') {
            echo json_encode(['ok' => false, 'error' => 'Navigation target screen or action is required.']);
            exit;
        }

        $navKey = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '_', $navKeyRaw !== '' ? $navKeyRaw : $label));
        $navKey = trim($navKey, '_');
        if ($navKey === '') {
            $navKey = 'nav_' . time();
        }
        if ($allowedRoles === '') {
            $allowedRoles = 'all';
        }

        $badgeIdMap = [
            'events' => 'sidebar-events-count',
            'users' => 'sidebar-users-count',
            'stock' => 'sidebar-stock-count',
            'shift_relief' => 'sidebar-shift-relief-badge',
            'calltime' => 'sidebar-active-calltime-pill',
            'standalone_portals' => 'sidebar-portals-count',
        ];
        $badgeId = $badgeIdMap[$badgeType] ?? '';

        if ($id > 0) {
            $chk = $pdo->prepare("SELECT `id` FROM `navigation_items` WHERE `nav_key` = ? AND `id` != ?");
            $chk->execute([$navKey, $id]);
            if ($chk->fetch()) {
                echo json_encode(['ok' => false, 'error' => "Navigation key '{$navKey}' is already used by another item."]);
                exit;
            }
            $stmt = $pdo->prepare("
                UPDATE `navigation_items`
                SET `nav_group` = ?, `nav_key` = ?, `label` = ?, `nav_target` = ?, `icon` = ?, `active_icon` = ?, `badge_type` = ?, `badge_id` = ?, `badge_text` = ?, `allowed_roles` = ?, `sort_order` = ?, `is_enabled` = ?
                WHERE `id` = ?
            ");
            $stmt->execute([$navGroup, $navKey, $label, $navTarget, $icon, $activeIcon, $badgeType, $badgeId, $badgeText, $allowedRoles, $sortOrder, $isEnabled, $id]);
            $msg = "Navigation item '{$label}' updated.";
        } else {
            $chk = $pdo->prepare("SELECT `id` FROM `navigation_items` WHERE `nav_key` = ?");
            $chk->execute([$navKey]);
            if ($chk->fetch()) {
                $navKey .= '_' . rand(10, 99);
            }
            $domId = 'nav-custom-' . $navKey;
            $stmt = $pdo->prepare("
                INSERT INTO `navigation_items`
                (`nav_group`, `nav_key`, `label`, `nav_target`, `dom_id`, `node_id`, `icon`, `active_icon`, `icon_id`, `badge_type`, `badge_id`, `badge_text`, `allowed_roles`, `sort_order`, `is_enabled`, `is_system`)
                VALUES (?, ?, ?, ?, ?, '', ?, ?, '', ?, ?, ?, ?, ?, ?, 0)
            ");
            $stmt->execute([$navGroup, $navKey, $label, $navTarget, $domId, $icon, $activeIcon, $badgeType, $badgeId, $badgeText, $allowedRoles, $sortOrder, $isEnabled]);
            $id = (int) $pdo->lastInsertId();
            $msg = "Navigation item '{$label}' created.";
        }

        echo json_encode([
            'ok' => true,
            'message' => $msg,
            'item_id' => $id,
            'navigationConfig' => getNavigationConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'toggle_nav_item') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureNavigationTables($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $isEnabled = isset($_POST['is_enabled']) ? ((int) $_POST['is_enabled'] ? 1 : 0) : ((int) ($jsonBody['is_enabled'] ?? 1) ? 1 : 0);
        $stmt = $pdo->prepare("SELECT `label` FROM `navigation_items` WHERE `id` = ?");
        $stmt->execute([$id]);
        $lbl = $stmt->fetchColumn();
        if ($lbl === false) {
            echo json_encode(['ok' => false, 'error' => 'Navigation item not found.']);
            exit;
        }
        $pdo->prepare("UPDATE `navigation_items` SET `is_enabled` = ? WHERE `id` = ?")->execute([$isEnabled, $id]);
        echo json_encode([
            'ok' => true,
            'message' => ($isEnabled ? "Enabled" : "Disabled") . " '{$lbl}'.",
            'navigationConfig' => getNavigationConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'delete_nav_item') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureNavigationTables($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT `label` FROM `navigation_items` WHERE `id` = ?");
        $stmt->execute([$id]);
        $lbl = $stmt->fetchColumn();
        if ($lbl === false) {
            echo json_encode(['ok' => false, 'error' => 'Navigation item not found.']);
            exit;
        }
        $pdo->prepare("DELETE FROM `navigation_items` WHERE `id` = ?")->execute([$id]);
        echo json_encode([
            'ok' => true,
            'message' => "Deleted navigation item '{$lbl}'.",
            'navigationConfig' => getNavigationConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'reset_navigation_defaults') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureNavigationTables($pdo, true);
        echo json_encode([
            'ok' => true,
            'message' => 'Main navigation restored to default items and enabled.',
            'navigationConfig' => getNavigationConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'get_overview_widgets') {
        echo json_encode([
            'ok' => true,
            'overviewWidgetsConfig' => getOverviewWidgetsConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'toggle_overview_widgets_master') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureOverviewWidgetsTables($pdo);
        $enabledRaw = $_POST['enabled'] ?? $jsonBody['enabled'] ?? 1;
        $enabledStr = ((int) $enabledRaw === 1 || $enabledRaw === true || $enabledRaw === 'true') ? '1' : '0';
        $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('overview_widgets_enabled', ?) ON DUPLICATE KEY UPDATE `setting_value` = ?")
            ->execute([$enabledStr, $enabledStr]);
        echo json_encode([
            'ok' => true,
            'message' => $enabledStr === '1' ? 'Gate Dashboard custom layout controls active.' : 'Gate Dashboard sections temporarily disabled.',
            'overviewWidgetsConfig' => getOverviewWidgetsConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'toggle_overview_widget') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureOverviewWidgetsTables($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $widgetKey = trim((string) ($_POST['widget_key'] ?? $jsonBody['widget_key'] ?? ''));
        $isEnabled = isset($_POST['is_enabled']) ? ((int) $_POST['is_enabled'] ? 1 : 0) : ((int) ($jsonBody['is_enabled'] ?? 1) ? 1 : 0);

        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT `id`, `label`, `widget_key` FROM `overview_widget_controls` WHERE `id` = ?");
            $stmt->execute([$id]);
        } else {
            $stmt = $pdo->prepare("SELECT `id`, `label`, `widget_key` FROM `overview_widget_controls` WHERE `widget_key` = ?");
            $stmt->execute([$widgetKey]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(['ok' => false, 'error' => 'Dashboard widget item not found.']);
            exit;
        }
        $pdo->prepare("UPDATE `overview_widget_controls` SET `is_enabled` = ? WHERE `id` = ?")->execute([$isEnabled, (int) $row['id']]);
        echo json_encode([
            'ok' => true,
            'message' => ($isEnabled ? 'Enabled' : 'Disabled') . " '{$row['label']}'.",
            'overviewWidgetsConfig' => getOverviewWidgetsConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'save_overview_widget') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureOverviewWidgetsTables($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $label = trim((string) ($_POST['label'] ?? $jsonBody['label'] ?? ''));
        $allowedRoles = trim((string) ($_POST['allowed_roles'] ?? $jsonBody['allowed_roles'] ?? 'all'));
        $isEnabled = isset($_POST['is_enabled']) ? ((int) $_POST['is_enabled'] ? 1 : 0) : ((int) ($jsonBody['is_enabled'] ?? 1) ? 1 : 0);
        if ($allowedRoles === '') {
            $allowedRoles = 'all';
        }
        if ($id <= 0 || $label === '') {
            echo json_encode(['ok' => false, 'error' => 'Valid widget ID and label are required.']);
            exit;
        }
        $chk = $pdo->prepare("SELECT `id` FROM `overview_widget_controls` WHERE `id` = ?");
        $chk->execute([$id]);
        if (!$chk->fetch()) {
            echo json_encode(['ok' => false, 'error' => 'Dashboard widget item not found.']);
            exit;
        }
        $pdo->prepare("UPDATE `overview_widget_controls` SET `label` = ?, `allowed_roles` = ?, `is_enabled` = ? WHERE `id` = ?")
            ->execute([$label, $allowedRoles, $isEnabled, $id]);
        echo json_encode([
            'ok' => true,
            'message' => "Saved settings for '{$label}'.",
            'overviewWidgetsConfig' => getOverviewWidgetsConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'reset_overview_widgets_defaults') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('manage_navigation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureOverviewWidgetsTables($pdo, true);
        echo json_encode([
            'ok' => true,
            'message' => 'Gate Dashboard widget defaults restored.',
            'overviewWidgetsConfig' => getOverviewWidgetsConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'delete_user') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_user', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("DELETE FROM `attendance_logs` WHERE `user_id` = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM `user_badges` WHERE `user_id` = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM `users` WHERE `id` = ?")->execute([$id]);
        }
        echo json_encode(['ok' => true, 'message' => 'User deleted successfully']);
        exit;
    }

    if ($action === 'reset_today_scans' || $action === 'reset_demo' || $action === 'reset_activity_logs' || $action === 'reset_timeline_logs' || $action === 'reset_attendance_all_roles') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_attendance_all_roles', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $confirmPassword = (string) ($_POST['confirm_password'] ?? $jsonBody['confirm_password'] ?? '');
        if ($confirmPassword === '' || !verifyUserPasswordRow($caller, $confirmPassword)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Administrator password confirmation required to reset attendance records.']);
            exit;
        }
        $roleScope = strtolower(trim((string) ($_POST['role_scope'] ?? $jsonBody['role_scope'] ?? 'all')));
        if ($roleScope === '') {
            $roleScope = 'all';
        }

        $clearedLogs = 0;
        $clearedRollCalls = 0;
        if ($roleScope === 'all') {
            try {
                $clearedLogs = (int) $pdo->query("SELECT COUNT(*) FROM `attendance_logs`")->fetchColumn();
            } catch (Throwable $e) {}
            try {
                $pdo->exec("TRUNCATE TABLE `attendance_logs`");
            } catch (Throwable $e) {
                $pdo->exec("DELETE FROM `attendance_logs`");
            }
            try {
                $clearedRollCalls = (int) $pdo->query("SELECT COUNT(*) FROM `roll_call_entries`")->fetchColumn();
                $pdo->exec("DELETE FROM `roll_call_entries`");
                $pdo->exec("DELETE FROM `roll_call_sessions`");
            } catch (Throwable $e) {}
            try {
                $pdo->exec("DELETE FROM `venue_qr_challenges`");
            } catch (Throwable $e) {}
            try {
                $pdo->exec("UPDATE `user_badges` SET `badge_status` = 'active' WHERE LOWER(TRIM(COALESCE(`badge_status`, ''))) = 'disabled_late'");
            } catch (Throwable $e) {}
            try {
                $pdo->exec("DELETE FROM `user_notification_reads`");
            } catch (Throwable $e) {}
            $msg = "Attendance has been reset for ALL roles ({$clearedLogs} gate log(s) and {$clearedRollCalls} roll-call entry(s) cleared). Every user across all roles is now Ready / Not Checked In (0 on-site).";
        } else {
            $stRoleUids = $pdo->prepare("SELECT `id` FROM `users` WHERE LOWER(TRIM(COALESCE(`role`, ''))) = ?");
            $stRoleUids->execute([$roleScope]);
            $uids = array_values(array_filter(array_map('intval', $stRoleUids->fetchAll(PDO::FETCH_COLUMN))));
            if (!empty($uids)) {
                $ph = implode(',', array_fill(0, count($uids), '?'));
                try {
                    $delAl = $pdo->prepare("DELETE FROM `attendance_logs` WHERE `user_id` IN ({$ph})");
                    $delAl->execute($uids);
                    $clearedLogs = (int) $delAl->rowCount();
                } catch (Throwable $e) {}
                try {
                    $delRc = $pdo->prepare("DELETE FROM `roll_call_entries` WHERE `user_id` IN ({$ph})");
                    $delRc->execute($uids);
                    $clearedRollCalls = (int) $delRc->rowCount();
                } catch (Throwable $e) {}
                try {
                    $updUb = $pdo->prepare("UPDATE `user_badges` SET `badge_status` = 'active' WHERE `user_id` IN ({$ph}) AND LOWER(TRIM(COALESCE(`badge_status`, ''))) = 'disabled_late'");
                    $updUb->execute($uids);
                } catch (Throwable $e) {}
            }
            $roleLabel = ucwords(str_replace('_', ' ', $roleScope));
            $msg = "Attendance has been reset for role \"{$roleLabel}\" ({$clearedLogs} gate log(s) and {$clearedRollCalls} roll-call entry(s) cleared).";
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => $msg,
                'today_reset' => true,
                'role_scope' => $roleScope,
                'cleared_attendance' => $clearedLogs,
                'cleared_rollcalls' => $clearedRollCalls,
            ]
        ));
        exit;
    }

    if ($action === 'reset_events') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_events', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $confirmPassword = (string) ($_POST['confirm_password'] ?? $jsonBody['confirm_password'] ?? '');
        if ($confirmPassword === '' || !verifyUserPasswordRow($caller, $confirmPassword)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Administrator password confirmation required to reset events.']);
            exit;
        }

        $mode = strtolower(trim((string) ($_POST['mode'] ?? $jsonBody['mode'] ?? 'delete_all')));
        if (!in_array($mode, ['delete_all', 'reset_state'], true)) {
            $mode = 'delete_all';
        }
        $targetEventId = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? 'all'));
        if ($targetEventId === '') {
            $targetEventId = 'all';
        }

        // Prevent sample events from auto-respawning after an explicit reset
        try {
            $pdo->prepare("INSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('events_seeded_v1', '1') ON DUPLICATE KEY UPDATE `setting_value` = '1'")->execute();
        } catch (Throwable $e) {}

        $affectedCount = 0;
        if ($targetEventId === 'all') {
            $evRows = $pdo->query("SELECT `id`, `title`, `image` FROM `events`")->fetchAll(PDO::FETCH_ASSOC);
            $affectedCount = count($evRows);

            if ($mode === 'delete_all') {
                foreach ($evRows as $er) {
                    $oldImg = trim((string) ($er['image'] ?? ''));
                    if ($oldImg !== '' && str_starts_with($oldImg, 'uploads/events/') && is_file(__DIR__ . '/' . $oldImg)) {
                        @unlink(__DIR__ . '/' . $oldImg);
                    }
                }
                foreach (['event_crew_assignments', 'event_dept_confirmations', 'event_support_requests', 'event_dispatch_logs'] as $tbl) {
                    try {
                        $pdo->exec("DELETE FROM `{$tbl}`");
                    } catch (Throwable $e) {}
                }
                try { $pdo->exec("DELETE FROM `attendance_logs` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `roll_call_entries` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `roll_call_sessions` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `venue_qr_challenges` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL WHERE `assigned_checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("UPDATE `user_badges` SET `allowed_event_ids` = NULL"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `user_notification_reads`"); } catch (Throwable $e) {}
                $pdo->exec("DELETE FROM `events`");

                // Switch active checkpoint back to first active facility gate so UI stays valid
                $reqCpType = 'stock_warehouse';
                $firstWhId = (int) ($pdo->query("SELECT `id` FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC LIMIT 1")->fetchColumn() ?: 1);
                $reqCpId = $firstWhId;

                $msg = "All {$affectedCount} event(s) (added & existing) along with their dispatch rosters, confirmations, timers, and venue scans have been permanently deleted.";
            } else {
                // reset_state: keep event records, clear all dispatch/roster/timer/venue-scan progress
                $pdo->exec("
                    UPDATE `events`
                    SET `dispatch_status` = 'draft',
                        `assigned_technician` = '[]',
                        `assigned_roster_json` = NULL,
                        `requirements_json` = NULL,
                        `requirements_sent_by` = NULL,
                        `requirements_sent_at` = NULL,
                        `tech_lead_approved` = 0,
                        `tech_lead_approved_by` = NULL,
                        `tech_lead_approved_at` = NULL,
                        `tech_lead_approval_note` = NULL,
                        `security_manager_approved` = 0,
                        `security_manager_approved_by` = NULL,
                        `security_manager_approved_at` = NULL,
                        `security_manager_approval_note` = NULL,
                        `is_active` = 1,
                        `disabled_reason` = NULL,
                        `disabled_by_id` = NULL,
                        `disabled_by_name` = NULL,
                        `disabled_by_role` = NULL,
                        `disabled_at` = NULL
                ");
                foreach (['event_crew_assignments', 'event_dept_confirmations', 'event_support_requests', 'event_dispatch_logs'] as $tbl) {
                    try {
                        $pdo->exec("DELETE FROM `{$tbl}`");
                    } catch (Throwable $e) {}
                }
                try { $pdo->exec("DELETE FROM `attendance_logs` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `roll_call_entries` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `roll_call_sessions` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}
                try { $pdo->exec("DELETE FROM `venue_qr_challenges` WHERE `checkpoint_type` = 'event_venue'"); } catch (Throwable $e) {}

                $msg = "All {$affectedCount} event(s) have been reset to clean Draft state (crew rosters, approvals, timers, and venue scans cleared; event details preserved).";
            }
        } else {
            // Single selected event reset
            $stEv = $pdo->prepare("SELECT `id`, `title`, `image` FROM `events` WHERE `id` = ? LIMIT 1");
            $stEv->execute([$targetEventId]);
            $evRow = $stEv->fetch(PDO::FETCH_ASSOC);
            if (!$evRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Selected event was not found.']);
                exit;
            }
            $realId = (string) $evRow['id'];
            $evTitle = trim((string) ($evRow['title'] ?? $realId));
            $crcVal = (string) (is_numeric($realId) ? (int) $realId : sprintf('%u', crc32($realId)));
            $affectedCount = 1;

            foreach (['event_crew_assignments', 'event_dept_confirmations', 'event_support_requests', 'event_dispatch_logs'] as $tbl) {
                try {
                    $pdo->prepare("DELETE FROM `{$tbl}` WHERE `event_id` = ?")->execute([$realId]);
                } catch (Throwable $e) {}
            }
            try {
                $pdo->prepare("DELETE FROM `attendance_logs` WHERE `checkpoint_type` = 'event_venue' AND (CAST(`checkpoint_id` AS CHAR) = ? OR CAST(`checkpoint_id` AS CHAR) = ? OR LOWER(TRIM(COALESCE(`checkpoint_name`, ''))) = LOWER(?) OR LOWER(TRIM(COALESCE(`checkpoint_name`, ''))) LIKE LOWER(?))")
                    ->execute([$realId, $crcVal, $evTitle, $evTitle . ' — %']);
            } catch (Throwable $e) {}
            try {
                $pdo->prepare("DELETE FROM `roll_call_entries` WHERE `checkpoint_type` = 'event_venue' AND (CAST(`checkpoint_id` AS CHAR) = ? OR CAST(`checkpoint_id` AS CHAR) = ?)")->execute([$realId, $crcVal]);
                $pdo->prepare("DELETE FROM `roll_call_sessions` WHERE `checkpoint_type` = 'event_venue' AND (CAST(`checkpoint_id` AS CHAR) = ? OR CAST(`checkpoint_id` AS CHAR) = ?)")->execute([$realId, $crcVal]);
                $pdo->prepare("DELETE FROM `venue_qr_challenges` WHERE `checkpoint_type` = 'event_venue' AND (CAST(`checkpoint_id` AS CHAR) = ? OR CAST(`checkpoint_id` AS CHAR) = ?)")->execute([$realId, $crcVal]);
            } catch (Throwable $e) {}

            if ($mode === 'delete_all') {
                $oldImg = trim((string) ($evRow['image'] ?? ''));
                if ($oldImg !== '' && str_starts_with($oldImg, 'uploads/events/') && is_file(__DIR__ . '/' . $oldImg)) {
                    @unlink(__DIR__ . '/' . $oldImg);
                }
                try {
                    $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL WHERE `assigned_checkpoint_type` = 'event_venue' AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?)")->execute([$realId, $crcVal]);
                } catch (Throwable $e) {}
                $pdo->prepare("DELETE FROM `events` WHERE `id` = ?")->execute([$realId]);
                if ($reqCpType === 'event_venue' && (string) $reqCpId === $realId) {
                    $reqCpType = 'stock_warehouse';
                    $reqCpId = (int) ($pdo->query("SELECT `id` FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC LIMIT 1")->fetchColumn() ?: 1);
                }
                $msg = "Event \"{$evTitle}\" and all associated dispatch & attendance records have been permanently deleted.";
            } else {
                $pdo->prepare("
                    UPDATE `events`
                    SET `dispatch_status` = 'draft',
                        `assigned_technician` = '[]',
                        `assigned_roster_json` = NULL,
                        `requirements_json` = NULL,
                        `requirements_sent_by` = NULL,
                        `requirements_sent_at` = NULL,
                        `tech_lead_approved` = 0,
                        `tech_lead_approved_by` = NULL,
                        `tech_lead_approved_at` = NULL,
                        `tech_lead_approval_note` = NULL,
                        `security_manager_approved` = 0,
                        `security_manager_approved_by` = NULL,
                        `security_manager_approved_at` = NULL,
                        `security_manager_approval_note` = NULL,
                        `is_active` = 1,
                        `disabled_reason` = NULL,
                        `disabled_by_id` = NULL,
                        `disabled_by_name` = NULL,
                        `disabled_by_role` = NULL,
                        `disabled_at` = NULL
                    WHERE `id` = ?
                ")->execute([$realId]);
                $msg = "Event \"{$evTitle}\" has been reset to clean Draft state (rosters, approvals, timers, and venue scans cleared).";
            }
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => $msg,
                'events_reset' => true,
                'mode' => $mode,
                'event_id' => $targetEventId,
                'affected_count' => $affectedCount,
            ]
        ));
        exit;
    }

    if ($action === 'save_attendance_log') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_attendance_log', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $inLogId = (int) ($_POST['in_log_id'] ?? $jsonBody['in_log_id'] ?? 0);
        $outLogId = (int) ($_POST['out_log_id'] ?? $jsonBody['out_log_id'] ?? 0);
        $userId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'stock_warehouse'));
        $cpIdRaw = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? '1'));
        $mode = strtolower(trim((string) ($_POST['scan_action'] ?? $jsonBody['scan_action'] ?? 'check_in')));
        $accessStatus = strtolower(trim((string) ($_POST['access_status'] ?? $jsonBody['access_status'] ?? 'granted')));
        $punctuality = strtolower(trim((string) ($_POST['punctuality_status'] ?? $jsonBody['punctuality_status'] ?? 'on_time')));
        $inTimeRaw = trim((string) ($_POST['scanned_at'] ?? $jsonBody['scanned_at'] ?? ''));
        $outTimeRaw = trim((string) ($_POST['check_out_at'] ?? $jsonBody['check_out_at'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? ''));
        $denialReason = trim((string) ($_POST['denial_reason'] ?? $jsonBody['denial_reason'] ?? ''));

        if ($userId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Please select a staff member.']);
            exit;
        }
        if (!in_array($cpType, ['stock_warehouse', 'event_venue'], true)) {
            $cpType = 'stock_warehouse';
        }
        if (!in_array($mode, ['check_in', 'check_out', 'access_verify', 'session_complete'], true)) {
            $mode = 'check_in';
        }
        if (!in_array($accessStatus, ['granted', 'denied'], true)) {
            $accessStatus = 'granted';
        }
        if (!in_array($punctuality, ['early', 'on_time', 'late', 'n/a'], true)) {
            $punctuality = 'on_time';
        }

        $uStmt = $pdo->prepare("
            SELECT u.`id`, u.`full_name`, u.`username`, b.`badge_code`
            FROM `users` u
            LEFT JOIN `user_badges` b ON b.`user_id` = u.`id`
            WHERE u.`id` = ? LIMIT 1
        ");
        $uStmt->execute([$userId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$uRow) {
            echo json_encode(['ok' => false, 'error' => 'Staff member not found.']);
            exit;
        }
        $badgeCode = formatRewBadgeCode($userId, $uRow['badge_code'] ?? null);

        $lookup = loadCheckpointsLookup($pdo);
        $cpRec = findCheckpointRecord($lookup['stock_warehouses'], $lookup['event_venues'], $cpType, $cpIdRaw);
        $cpIdNum = $cpRec ? (int) $cpRec['id'] : (is_numeric($cpIdRaw) ? (int) $cpIdRaw : crc32($cpIdRaw));
        $cpName = $cpRec ? $cpRec['name'] : ($cpType === 'stock_warehouse' ? 'Facility Gate' : 'Event Venue');

        $normalizeTs = static function (string $raw): string {
            if ($raw === '') {
                return date('Y-m-d H:i:s');
            }
            $ts = strtotime(str_replace('T', ' ', $raw));
            return $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');
        };
        $inTsFormatted = $normalizeTs($inTimeRaw);
        $scannedBy = (int) ($caller['id'] ?? 1);

        $upsertSingle = static function (int $rowId, string $scanAct, string $scanTs) use (
            $pdo, $userId, $badgeCode, $cpType, $cpIdNum, $cpName, $accessStatus, $denialReason, $punctuality, $scannedBy, $notes
        ): void {
            $denialSafe = ($accessStatus === 'denied') ? ($denialReason !== '' ? $denialReason : 'Denied via Timeline Audit') : null;
            if ($rowId > 0) {
                $upd = $pdo->prepare("
                    UPDATE `attendance_logs`
                    SET `user_id` = ?, `badge_code` = ?, `checkpoint_type` = ?, `checkpoint_id` = ?, `checkpoint_name` = ?,
                        `scan_action` = ?, `access_status` = ?, `denial_reason` = ?, `punctuality_status` = ?, `notes` = ?, `scanned_at` = ?
                    WHERE `id` = ?
                ");
                $upd->execute([$userId, $badgeCode, $cpType, $cpIdNum, $cpName, $scanAct, $accessStatus, $denialSafe, $punctuality, $notes, $scanTs, $rowId]);
            } else {
                $ins = $pdo->prepare("
                    INSERT INTO `attendance_logs`
                      (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `notes`, `scanned_at`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $ins->execute([$userId, $badgeCode, $cpType, $cpIdNum, $cpName, $scanAct, $accessStatus, $denialSafe, $punctuality, $scannedBy, $notes, $scanTs]);
            }
        };

        if ($mode === 'session_complete' && $accessStatus === 'granted') {
            $outTsFormatted = $normalizeTs($outTimeRaw !== '' ? $outTimeRaw : $inTsFormatted);
            $targetInId = $inLogId > 0 ? $inLogId : ($id > 0 && $outLogId <= 0 ? $id : 0);
            $upsertSingle($targetInId, 'check_in', $inTsFormatted);
            $upsertSingle($outLogId, 'check_out', $outTsFormatted);
        } else {
            $targetId = $id > 0 ? $id : ($inLogId > 0 ? $inLogId : $outLogId);
            $singleAct = ($mode === 'session_complete') ? 'check_in' : $mode;
            $upsertSingle($targetId, $singleAct, $inTsFormatted);
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => ($id > 0 || $inLogId > 0 || $outLogId > 0)
                    ? 'Activity timeline log updated.'
                    : 'Activity timeline log recorded.',
            ]
        ));
        exit;
    }

    if ($action === 'delete_attendance_log') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_attendance_log', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $singleId = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $rawIds = $_POST['ids'] ?? $jsonBody['ids'] ?? [];
        if (!is_array($rawIds)) {
            $rawIds = json_decode((string) $rawIds, true) ?: [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $rawIds))));
        if ($singleId > 0 && !in_array($singleId, $ids, true)) {
            $ids[] = $singleId;
        }
        if (empty($ids)) {
            echo json_encode(['ok' => false, 'error' => 'Log ID is required.']);
            exit;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $del = $pdo->prepare("DELETE FROM `attendance_logs` WHERE `id` IN ({$placeholders})");
        $del->execute($ids);

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => count($ids) > 1 ? 'Deleted attendance session (Check-In & Check-Out).' : 'Deleted activity timeline log.',
            ]
        ));
        exit;
    }

    if ($action === 'seed_demo_scans') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_logs', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        seedSampleAttendanceLogs($pdo);
        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'message' => "Sample demo scans have been loaded.",
            ]
        ));
        exit;
    }

    if ($action === 'mark_notifications_read') {
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $callerId = (int) ($caller['id'] ?? 0);
        $rawIds = $jsonBody['notif_ids'] ?? $_POST['notif_ids'] ?? [];
        if (is_string($rawIds)) {
            $decoded = json_decode($rawIds, true);
            $rawIds = is_array($decoded) ? $decoded : explode(',', $rawIds);
        }
        $cleanIds = [];
        if (is_array($rawIds)) {
            foreach ($rawIds as $nid) {
                $nidStr = trim((string) $nid);
                if ($nidStr !== '' && strlen($nidStr) <= 160) {
                    $cleanIds[] = $nidStr;
                }
                if (count($cleanIds) >= 200) {
                    break;
                }
            }
        }
        $cleanIds = array_values(array_unique($cleanIds));
        if (!empty($cleanIds) && $callerId > 0) {
            $insStmt = $pdo->prepare("INSERT IGNORE INTO `user_notification_reads` (`user_id`, `notif_id`) VALUES (?, ?)");
            foreach ($cleanIds as $cid) {
                $insStmt->execute([$callerId, $cid]);
            }
        }
        $readStmt = $pdo->prepare("SELECT `notif_id` FROM `user_notification_reads` WHERE `user_id` = ? ORDER BY `read_at` DESC LIMIT 500");
        $readStmt->execute([$callerId]);
        $savedIds = array_values(array_filter(array_map('strval', $readStmt->fetchAll(PDO::FETCH_COLUMN))));
        echo json_encode([
            'ok' => true,
            'read_notif_ids' => $savedIds,
        ]);
        exit;
    }

    if ($action === 'request_controller_shift') {
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        if (!in_array($callerRole, ['admin', 'manager', 'administrator', 'project_manager', 'event_coordinator', 'stock_manager', 'tech_lead', 'stock_controller'], true)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: Submitting gate controller relief requests requires Gate Controller, Technical Lead, Site Manager, or Administrator access.']);
            exit;
        }

        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'stock_warehouse'));
        $cpIdRaw = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? ''));
        $lookup = loadCheckpointsLookup($pdo);
        $cpMeta = findCheckpointRecord($lookup['stock_warehouses'], $lookup['event_venues'], $cpType, $cpIdRaw);
        if (!$cpMeta) {
            echo json_encode(['ok' => false, 'error' => 'Please select a valid target terminal/checkpoint.']);
            exit;
        }

        $repId = (int) ($_POST['replacement_controller_id'] ?? $jsonBody['replacement_controller_id'] ?? 0);
        if ($repId <= 0 && $callerRole === 'stock_controller') {
            $repId = (int) $caller['id'];
        }
        if ($repId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Please select a Gate Controller for this assignment/relief request.']);
            exit;
        }

        $repStmt = $pdo->prepare("SELECT `id`, `full_name`, `role` FROM `users` WHERE `id` = ? LIMIT 1");
        $repStmt->execute([$repId]);
        $repUser = $repStmt->fetch();
        $repRole = strtolower(trim((string) ($repUser['role'] ?? '')));
        $eligibleShiftRoles = ['stock_controller', 'stock_manager', 'tech_lead', 'support_staff', 'admin', 'administrator', 'manager'];
        if (!$repUser || !in_array($repRole, $eligibleShiftRoles, true)) {
            echo json_encode(['ok' => false, 'error' => 'Selected personnel must be an eligible Gate Controller, Site Manager, Technical Lead, or Operations Support member.']);
            exit;
        }

        $outIdRaw = (int) ($_POST['outgoing_controller_id'] ?? $jsonBody['outgoing_controller_id'] ?? 0);
        $outId = $outIdRaw > 0 ? $outIdRaw : null;
        if ($outId === null) {
            $curHolder = $pdo->prepare("SELECT `id` FROM `users` WHERE `assigned_checkpoint_type` = ? AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?) AND `id` != ? ORDER BY (`role` = 'stock_controller') DESC, `id` ASC LIMIT 1");
            $curHolder->execute([$cpMeta['type'], (string) $cpMeta['id'], (string) $cpMeta['raw_id'], $repId]);
            $foundHolder = $curHolder->fetchColumn();
            if ($foundHolder) {
                $outId = (int) $foundHolder;
            }
        }

        $reasonType = strtolower(trim((string) ($_POST['reason_type'] ?? $jsonBody['reason_type'] ?? 'shift_swap')));
        $allowedReasons = ['sick_leave', 'shift_swap', 'high_volume', 'night_shift', 'new_assignment'];
        if (!in_array($reasonType, $allowedReasons, true)) {
            $reasonType = 'shift_swap';
        }
        $notes = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? ''));
        $reliefMode = strtolower(trim((string) ($_POST['relief_mode'] ?? $jsonBody['relief_mode'] ?? 'standard')));
        if (!in_array($reliefMode, ['standard', 'geo_qr', 'geo_qr_totp'], true)) {
            $reliefMode = 'standard';
        }
        $shiftStartRaw = trim((string) ($_POST['shift_start'] ?? $jsonBody['shift_start'] ?? ''));
        $shiftEndRaw = trim((string) ($_POST['shift_end'] ?? $jsonBody['shift_end'] ?? ''));
        $shiftStart = $shiftStartRaw !== '' ? date('Y-m-d H:i:s', strtotime($shiftStartRaw)) : null;
        $shiftEnd = $shiftEndRaw !== '' ? date('Y-m-d H:i:s', strtotime($shiftEndRaw)) : null;

        $ins = $pdo->prepare("
            INSERT INTO `controller_shift_requests`
            (`checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `requested_by_id`, `outgoing_controller_id`, `replacement_controller_id`, `reason_type`, `relief_mode`, `notes`, `shift_start`, `shift_end`, `status`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ");
        $ins->execute([
            $cpMeta['type'],
            (string) $cpMeta['id'],
            $cpMeta['name'],
            (int) $caller['id'],
            $outId,
            $repId,
            $reasonType,
            $reliefMode,
            $notes,
            $shiftStart,
            $shiftEnd,
        ]);
        $reqId = (int) $pdo->lastInsertId();

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode(array_merge($full, [
            'ok' => true,
            'request_id' => $reqId,
            'message' => "Shift relief request #{$reqId} submitted for {$cpMeta['name']}. Pending Administrator or Site Manager approval.",
        ]));
        exit;
    }

    if ($action === 'review_controller_shift') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('review_controller_shift', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $requestId = (int) ($_POST['request_id'] ?? $jsonBody['request_id'] ?? 0);
        $decision = strtolower(trim((string) ($_POST['decision'] ?? $jsonBody['decision'] ?? '')));
        if ($decision === 'approve') $decision = 'approved';
        if ($decision === 'reject') $decision = 'rejected';
        $reviewNotes = trim((string) ($_POST['review_notes'] ?? $jsonBody['review_notes'] ?? ''));

        if ($requestId <= 0 || !in_array($decision, ['approved', 'rejected'], true)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid request ID or decision.']);
            exit;
        }

        $reqStmt = $pdo->prepare("SELECT * FROM `controller_shift_requests` WHERE `id` = ? LIMIT 1");
        $reqStmt->execute([$requestId]);
        $sr = $reqStmt->fetch();
        if (!$sr) {
            echo json_encode(['ok' => false, 'error' => 'Shift relief request not found.']);
            exit;
        }
        if (strtolower((string) ($sr['status'] ?? '')) !== 'pending') {
            echo json_encode(['ok' => false, 'error' => 'This request has already been processed.']);
            exit;
        }

        $upd = $pdo->prepare("
            UPDATE `controller_shift_requests`
            SET `status` = ?, `reviewed_by_id` = ?, `reviewed_at` = NOW(), `review_notes` = ?
            WHERE `id` = ?
        ");
        $upd->execute([$decision, (int) $caller['id'], $reviewNotes, $requestId]);

        if ($decision === 'approved') {
            $repId = (int) ($sr['replacement_controller_id'] ?? 0);
            $outId = (int) ($sr['outgoing_controller_id'] ?? 0);
            $cpType = (string) ($sr['checkpoint_type'] ?? 'stock_warehouse');
            $cpId = (string) ($sr['checkpoint_id'] ?? '');
            $expiresAt = !empty($sr['shift_end']) ? $sr['shift_end'] : null;

            if ($repId > 0) {
                $pdo->prepare("
                    UPDATE `users`
                    SET `assigned_checkpoint_type` = ?, `assigned_checkpoint_id` = ?, `assignment_expires_at` = ?
                    WHERE `id` = ?
                ")->execute([$cpType, $cpId, $expiresAt, $repId]);

                if ($cpType === 'stock_warehouse' && ctype_digit($cpId)) {
                    try {
                        $repNameStmt = $pdo->prepare("SELECT `full_name` FROM `users` WHERE `id` = ? LIMIT 1");
                        $repNameStmt->execute([$repId]);
                        $repFullName = trim((string) ($repNameStmt->fetchColumn() ?: ''));
                        if ($repFullName !== '') {
                            $pdo->prepare("UPDATE `stock_locations` SET `controller_name` = ? WHERE `id` = ?")
                                ->execute([$repFullName, (int) $cpId]);
                        }
                    } catch (Throwable $e) {}
                }
            }

            if ($outId > 0 && $outId !== $repId && in_array((string) ($sr['reason_type'] ?? ''), ['sick_leave', 'shift_swap'], true)) {
                $pdo->prepare("
                    UPDATE `users`
                    SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL, `assignment_expires_at` = NULL
                    WHERE `id` = ? AND `assigned_checkpoint_type` = ? AND `assigned_checkpoint_id` = ?
                ")->execute([$outId, $cpType, $cpId]);
            }
        }

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $verb = $decision === 'approved' ? 'Approved' : 'Rejected';
        echo json_encode(array_merge($full, [
            'ok' => true,
            'message' => "{$verb} shift relief request #{$requestId} for {$sr['checkpoint_name']}.",
        ]));
        exit;
    }

    if ($action === 'attendance_report') {
        $range = strtolower(trim((string) ($_GET['range'] ?? $_POST['range'] ?? $jsonBody['range'] ?? 'today')));
        $dateFromIn = trim((string) ($_GET['date_from'] ?? $_POST['date_from'] ?? $jsonBody['date_from'] ?? ''));
        $dateToIn = trim((string) ($_GET['date_to'] ?? $_POST['date_to'] ?? $jsonBody['date_to'] ?? ''));
        $filterCpType = trim((string) ($_GET['checkpoint_type'] ?? $_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'all'));
        $filterCpIdRaw = trim((string) ($_GET['checkpoint_id'] ?? $_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? ''));
        $myOnlyParam = strtolower(trim((string) ($_GET['my_only'] ?? $_POST['my_only'] ?? $jsonBody['my_only'] ?? '0')));

        $caller = getCallerUser($pdo);
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $lookup = loadCheckpointsLookup($pdo);

        $isSupervisorOrGate = in_array($callerRole, [
            'admin', 'manager', 'administrator', 'cto', 'executive', 'director', 'hr', 'hr_manager', 'human_resources',
            'project_manager', 'event_coordinator', 'tech_lead', 'technical_lead', 'security_manager', 'stock_manager', 'stock_controller',
        ], true);
        $wantsMyOnly = ($myOnlyParam === '1' || $myOnlyParam === 'true');
        if ($wantsMyOnly && !$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Sign in required to view personal attendance logs.']);
            exit;
        }
        $scopedUserId = ($caller && (!$isSupervisorOrGate || $wantsMyOnly)) ? (int) ($caller['id'] ?? 0) : 0;

        $scopedCpType = ($filterCpType !== '' && $filterCpType !== 'all') ? $filterCpType : 'all';
        $scopedCpId = ($filterCpIdRaw !== '' && $filterCpIdRaw !== '0' && $filterCpIdRaw !== 'all') ? (int) $filterCpIdRaw : 0;

        if ($callerRole === 'stock_controller' && $scopedUserId === 0) {
            $assignedType = trim((string) ($caller['assigned_checkpoint_type'] ?? ''));
            $assignedId = trim((string) ($caller['assigned_checkpoint_id'] ?? ''));
            if ($assignedType === '' || $assignedId === '') {
                http_response_code(403);
                echo json_encode([
                    'ok' => false,
                    'error' => 'Terminal unassigned: Gate Controller must be assigned to a checkpoint to view attendance reports.',
                ]);
                exit;
            }
            $assignedCp = findCheckpointRecord($lookup['stock_warehouses'], $lookup['event_venues'], $assignedType, $assignedId);
            $resolvedAssignedId = $assignedCp ? (int) $assignedCp['id'] : (int) $assignedId;
            if ($scopedCpType !== 'all' || $scopedCpId > 0) {
                $targetCheckType = $scopedCpType !== 'all' ? $scopedCpType : $assignedType;
                $targetCheckId = $scopedCpId > 0 ? (string) $scopedCpId : (string) $resolvedAssignedId;
                $lockCheck = assertControllerCheckpointLock($pdo, $targetCheckType, $targetCheckId);
                if (!$lockCheck['ok']) {
                    http_response_code(403);
                    echo json_encode(['ok' => false, 'error' => $lockCheck['error']]);
                    exit;
                }
            }
            $scopedCpType = $assignedType;
            $scopedCpId = $resolvedAssignedId;
        }

        $todayStr = date('Y-m-d');
        $nowHour = (int) date('G');
        $isNightFilter = false;
        $applyDateBounds = true;
        $fromDt = '';
        $toDt = '';

        if ($range === 'all' || $range === 'recent') {
            $applyDateBounds = false;
            $startDate = '';
            $endDate = $todayStr;
            $windowLabel = 'All Attendance History';
        } elseif ($range === 'night_shift') {
            $isNightFilter = true;
            if ($dateFromIn !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromIn)) {
                $startDate = $dateFromIn;
                $endDate = date('Y-m-d', strtotime($startDate . ' +1 day'));
            } elseif ($nowHour < 14) {
                $startDate = date('Y-m-d', strtotime('-1 day'));
                $endDate = $todayStr;
            } else {
                $startDate = $todayStr;
                $endDate = date('Y-m-d', strtotime('+1 day'));
            }
            $fromDt = $startDate . ' 18:00:00';
            $toDt = $endDate . ' 09:00:00';
            $windowLabel = 'Night Shift (' . date('M j', strtotime($startDate)) . ' 18:00 → ' . date('M j', strtotime($endDate)) . ' 09:00)';
        } elseif ($range === '30d') {
            $startDate = date('Y-m-d', strtotime('-29 days'));
            $endDate = $todayStr;
            $fromDt = $startDate . ' 00:00:00';
            $toDt = $endDate . ' 23:59:59';
            $windowLabel = 'Last 30 Days (' . date('M j', strtotime($startDate)) . ' – ' . date('M j, Y', strtotime($endDate)) . ')';
        } elseif ($range === '7d') {
            $startDate = date('Y-m-d', strtotime('-6 days'));
            $endDate = $todayStr;
            $fromDt = $startDate . ' 00:00:00';
            $toDt = $endDate . ' 23:59:59';
            $windowLabel = 'Last 7 Days (' . date('M j', strtotime($startDate)) . ' – ' . date('M j, Y', strtotime($endDate)) . ')';
        } elseif ($range === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromIn)) {
            $startDate = $dateFromIn;
            $endDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateToIn) && $dateToIn >= $startDate) ? $dateToIn : $startDate;
            $fromDt = $startDate . ' 00:00:00';
            $toDt = $endDate . ' 23:59:59';
            $windowLabel = $startDate === $endDate
                ? date('M j, Y', strtotime($startDate))
                : (date('M j', strtotime($startDate)) . ' – ' . date('M j, Y', strtotime($endDate)));
        } else {
            $range = 'today';
            $startDate = $todayStr;
            $endDate = $todayStr;
            $fromDt = $todayStr . ' 00:00:00';
            $toDt = $todayStr . ' 23:59:59';
            $windowLabel = 'Today (' . date('M j, Y') . ')';
        }

        $where = [];
        $params = [];
        if ($applyDateBounds) {
            $where[] = "al.`scanned_at` >= ?";
            $where[] = "al.`scanned_at` <= ?";
            $params[] = $fromDt;
            $params[] = $toDt;
        }
        if ($scopedUserId > 0) {
            $where[] = "al.`user_id` = ?";
            $params[] = $scopedUserId;
        }
        if ($scopedCpType !== 'all') {
            $where[] = "al.`checkpoint_type` = ?";
            $params[] = $scopedCpType;
        }
        if ($scopedCpId > 0) {
            $where[] = "al.`checkpoint_id` = ?";
            $params[] = $scopedCpId;
        }
        $whereSql = count($where) > 0 ? ('WHERE ' . implode(' AND ', $where)) : '';

        $rptSql = "
            SELECT *
            FROM (
                SELECT
                    al.`id`,
                    al.`user_id`,
                    al.`badge_code`,
                    al.`checkpoint_type`,
                    al.`checkpoint_id`,
                    al.`checkpoint_name`,
                    al.`scan_action`,
                    al.`access_status`,
                    al.`denial_reason`,
                    al.`punctuality_status`,
                    al.`notes`,
                    al.`scanned_at`,
                    u.`full_name`,
                    u.`username`,
                    u.`role`,
                    u.`department`
                FROM `attendance_logs` al
                LEFT JOIN `users` u ON u.`id` = al.`user_id`
                {$whereSql}
                ORDER BY al.`scanned_at` DESC, al.`id` DESC
                LIMIT 1000
            ) rpt_recent
            ORDER BY `scanned_at` ASC, `id` ASC
        ";
        $rptStmt = $pdo->prepare($rptSql);
        $rptStmt->execute($params);
        $rawLogs = $rptStmt->fetchAll(PDO::FETCH_ASSOC);

        // Pair check_in -> check_out durations chronologically per staff member
        $openCheckins = [];
        $uniqueStaff = [];
        $totalCheckIns = 0;
        $totalCheckOuts = 0;
        $lateCount = 0;
        $deniedCount = 0;
        $totalClosedMinutes = 0;
        $enrichedRows = [];

        foreach ($rawLogs as $r) {
            $uid = (int) ($r['user_id'] ?? 0);
            $actionType = strtolower((string) ($r['scan_action'] ?? 'check_in'));
            $accessSt = strtolower((string) ($r['access_status'] ?? 'granted'));
            $punctSt = strtolower((string) ($r['punctuality_status'] ?? 'on_time'));
            $cpTypeRow = (string) ($r['checkpoint_type'] ?? 'event_venue');
            $scanTs = strtotime((string) $r['scanned_at']) ?: time();
            $scanHour = (int) date('G', $scanTs);
            $cpNameRow = (string) ($r['checkpoint_name'] ?? 'Gate Checkpoint');
            $notesRow = (string) ($r['notes'] ?? '');
            $isTransitRow = (stripos($notesRow, 'Transit departure') !== false || stripos($notesRow, 'Transferred') !== false || stripos($notesRow, 'Arrived on site from') !== false);
            $durationMinutes = null;
            $durationLabel = '—';
            $pairedInTime = null;
            $isOvernightLog = ($scanHour >= 18 || $scanHour < 8);

            if ($uid > 0) {
                $uniqueStaff[$uid] = true;
            }

            if ($accessSt === 'denied') {
                $deniedCount++;
            } elseif ($actionType === 'check_in') {
                $totalCheckIns++;
                if ($punctSt === 'late') {
                    $lateCount++;
                }
                $openCheckins[$uid] = [
                    'ts' => $scanTs,
                    'hour' => $scanHour,
                    'date' => date('Y-m-d', $scanTs),
                    'short' => date('h:i A', $scanTs),
                    'checkpoint' => $cpNameRow,
                ];
            } elseif ($actionType === 'check_out') {
                $totalCheckOuts++;
                if (isset($openCheckins[$uid])) {
                    $inInfo = $openCheckins[$uid];
                    $mins = max(1, (int) round(($scanTs - $inInfo['ts']) / 60));
                    $durationMinutes = $mins;
                    $hrs = intdiv($mins, 60);
                    $rem = $mins % 60;
                    $durationLabel = $hrs > 0 ? "{$hrs}h {$rem}m" : "{$rem}m";
                    $pairedInTime = $inInfo['short'];
                    $totalClosedMinutes += $mins;
                    if ($inInfo['hour'] >= 18 || $inInfo['hour'] < 6 || $inInfo['date'] !== date('Y-m-d', $scanTs)) {
                        $isOvernightLog = true;
                    }
                    unset($openCheckins[$uid]);
                }
            }

            if ($accessSt === 'denied') {
                $actionTitleRow = 'Access Denied at ' . ($cpTypeRow === 'stock_warehouse' ? 'Facility Gate — ' : 'Venue — ') . $cpNameRow;
            } elseif ($actionType === 'check_out') {
                $actionTitleRow = (stripos($notesRow, 'Transit departure') !== false)
                    ? ('Transit Departure from ' . $cpNameRow)
                    : (($cpTypeRow === 'stock_warehouse' ? 'Checked Out from Facility Gate — ' : 'Checked Out from Venue — ') . $cpNameRow);
            } elseif ($actionType === 'access_verify') {
                $actionTitleRow = 'Verified Clearance at ' . $cpNameRow;
            } else {
                $actionTitleRow = (stripos($notesRow, 'Arrived on site from') !== false)
                    ? ('Arrived at Venue — ' . $cpNameRow . ' (Transferred from Stock)')
                    : (($cpTypeRow === 'stock_warehouse' ? 'Checked In at Facility Gate — ' : 'Checked In at Venue — ') . $cpNameRow);
            }

            $enrichedRows[] = [
                'id' => (int) $r['id'],
                'user_id' => $uid,
                'full_name' => trim((string) ($r['full_name'] ?: $r['username'] ?: 'Staff #' . $uid)),
                'role' => formatRoleDisplay((string) ($r['role'] ?? 'technician')),
                'department' => (string) ($r['department'] ?? 'Operations'),
                'badge_code' => formatRewBadgeCode($uid, $r['badge_code'] ?? null),
                'checkpoint_type' => $cpTypeRow,
                'checkpoint_id' => (int) ($r['checkpoint_id'] ?? 1),
                'checkpoint_name' => $cpNameRow,
                'scan_action' => $actionType,
                'access_status' => $accessSt,
                'denial_reason' => $r['denial_reason'] ?? null,
                'punctuality_status' => $punctSt,
                'notes' => $notesRow,
                'is_transit' => $isTransitRow,
                'action_title' => $actionTitleRow,
                'scanned_at' => (string) $r['scanned_at'],
                'scanned_date' => date('Y-m-d', $scanTs),
                'scanned_time' => date('h:i:s A', $scanTs),
                'formatted_time' => date('M j, Y • h:i:s A', $scanTs),
                'paired_in_time' => $pairedInTime,
                'duration_minutes' => $durationMinutes,
                'duration_label' => $durationLabel,
                'is_night_shift' => $isOvernightLog,
            ];
        }

        // Reverse for newest-first display in timeline/report views
        $enrichedRows = array_reverse($enrichedRows);

        echo json_encode([
            'ok' => true,
            'range' => $range,
            'is_night_shift_filter' => $isNightFilter,
            'window_label' => $windowLabel,
            'date_from' => $startDate,
            'date_to' => $endDate,
            'checkpoint_type' => $scopedCpType,
            'checkpoint_id' => $scopedCpId,
            'summary' => [
                'total_scans' => count($enrichedRows),
                'total_check_ins' => $totalCheckIns,
                'total_check_outs' => $totalCheckOuts,
                'active_open_shifts' => count($openCheckins),
                'late_count' => $lateCount,
                'denied_count' => $deniedCount,
                'unique_staff_count' => count($uniqueStaff),
                'total_hours_worked' => round($totalClosedMinutes / 60, 1),
            ],
            'rows' => $enrichedRows,
        ]);
        exit;
    }

    if ($action === 'get_branding_config') {
        echo json_encode([
            'ok' => true,
            'brandingConfig' => getBrandingConfig($pdo),
            'brandingFonts' => getBrandingFontsList($pdo),
        ]);
        exit;
    }

    if ($action === 'save_branding_config') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_branding_config', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $payloadIn = !empty($jsonBody) ? $jsonBody : $_POST;
        $saved = saveBrandingConfig($pdo, $payloadIn);
        echo json_encode([
            'ok' => true,
            'message' => 'Branding theme configuration saved and applied.',
            'brandingConfig' => $saved,
            'brandingFonts' => getBrandingFontsList($pdo),
        ]);
        exit;
    }

    if ($action === 'get_hero_banner_config') {
        echo json_encode([
            'ok' => true,
            'heroBannerConfig' => getHeroBannerConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'save_hero_banner_config') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_hero_banner_config', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $payloadIn = !empty($jsonBody) ? $jsonBody : $_POST;
        $saved = saveHeroBannerConfig($pdo, $payloadIn);
        echo json_encode([
            'ok' => true,
            'message' => !empty($payloadIn['reset_defaults'])
                ? 'Hero banner layout reset to defaults.'
                : 'Hero banner layout saved and applied across all workspaces.',
            'heroBannerConfig' => $saved,
        ]);
        exit;
    }

    if ($action === 'list_branding_fonts') {
        echo json_encode([
            'ok' => true,
            'brandingFonts' => getBrandingFontsList($pdo),
        ]);
        exit;
    }

    if ($action === 'save_branding_font') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_branding_font', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureBrandingFontsTable($pdo);

        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $fontNameRaw = trim((string) ($_POST['font_name'] ?? $jsonBody['font_name'] ?? ''));
        $fontName = trim((string) preg_replace('/[^A-Za-z0-9 _-]+/', '', $fontNameRaw));
        $cssStackIn = trim((string) ($_POST['css_stack'] ?? $jsonBody['css_stack'] ?? ''));
        $cssStack = trim((string) preg_replace('/[<>;{}]/', '', $cssStackIn));
        $fontUrl = normalizeBrandingFontUrl((string) ($_POST['font_url'] ?? $jsonBody['font_url'] ?? ''));
        $isActive = isset($_POST['is_active']) ? ((int) $_POST['is_active'] ? 1 : 0) : ((int) ($jsonBody['is_active'] ?? 1) ? 1 : 0);
        $activateAfterSave = !empty($_POST['activate']) || !empty($jsonBody['activate']);

        if ($fontName === '' || strlen($fontName) < 2) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Enter a valid font name (letters, numbers, spaces, hyphen).']);
            exit;
        }
        if ($fontUrl !== '' && !preg_match('#^https://[^\s<>"\']+$#i', $fontUrl)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'External font stylesheet URL must start with https://.']);
            exit;
        }
        if ($cssStack === '') {
            $cssStack = '"' . $fontName . '", "Segoe UI", -apple-system, BlinkMacSystemFont, sans-serif';
        }

        $existing = null;
        if ($id > 0) {
            $exSt = $pdo->prepare("SELECT * FROM `branding_fonts` WHERE `id` = ? LIMIT 1");
            $exSt->execute([$id]);
            $existing = $exSt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Font entry not found.']);
                exit;
            }
        }

        $finalFilePath = $existing ? (string) ($existing['file_path'] ?? '') : '';
        $finalFormat = $existing ? (string) ($existing['font_format'] ?? '') : '';

        $deleteManagedFontFile = static function (?string $rel): void {
            $clean = ltrim(str_replace('\\', '/', trim((string) $rel)), '/');
            if ($clean === '' || strpos($clean, 'uploads/branding/fonts/') !== 0 || strpos($clean, '..') !== false) {
                return;
            }
            $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
            if (is_file($abs)) {
                @unlink($abs);
            }
        };

        if (!empty($_FILES['font_file']['tmp_name']) && is_uploaded_file($_FILES['font_file']['tmp_name'])) {
            $tmpFile = (string) $_FILES['font_file']['tmp_name'];
            $fileSize = (int) ($_FILES['font_file']['size'] ?? 0);
            if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Font file must be under 5 MB.']);
                exit;
            }
            $ext = strtolower(pathinfo((string) ($_FILES['font_file']['name'] ?? ''), PATHINFO_EXTENSION));
            $fmtMap = ['woff2' => 'woff2', 'woff' => 'woff', 'ttf' => 'truetype', 'otf' => 'opentype'];
            if (!isset($fmtMap[$ext])) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Supported font files: .woff2, .woff, .ttf, .otf.']);
                exit;
            }
            $dir = __DIR__ . '/uploads/branding/fonts';
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            $slug = strtolower((string) preg_replace('/[^a-z0-9_-]+/', '_', $fontName));
            $fileName = 'font_' . $slug . '_' . time() . '.' . $ext;
            if (!move_uploaded_file($tmpFile, $dir . '/' . $fileName)) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'Unable to store uploaded font file.']);
                exit;
            }
            $deleteManagedFontFile($finalFilePath);
            $finalFilePath = 'uploads/branding/fonts/' . $fileName;
            $finalFormat = $fmtMap[$ext];
        }

        try {
            if ($id > 0) {
                $oldName = (string) ($existing['font_name'] ?? '');
                $pdo->prepare("
                    UPDATE `branding_fonts`
                    SET `font_name` = ?, `css_stack` = ?, `font_url` = ?, `file_path` = ?, `font_format` = ?, `is_active` = ?
                    WHERE `id` = ?
                ")->execute([$fontName, $cssStack, $fontUrl !== '' ? $fontUrl : null, $finalFilePath !== '' ? $finalFilePath : null, $finalFormat !== '' ? $finalFormat : null, $isActive, $id]);

                $curBrand = getBrandingConfig($pdo);
                if ($oldName !== '' && $oldName === ($curBrand['font_family'] ?? '') && $oldName !== $fontName) {
                    saveBrandingConfig($pdo, ['font_family' => $fontName]);
                }
                $msg = "Font '{$fontName}' updated.";
            } else {
                $pdo->prepare("
                    INSERT INTO `branding_fonts` (`font_name`, `css_stack`, `font_url`, `file_path`, `font_format`, `is_system`, `is_active`)
                    VALUES (?, ?, ?, ?, ?, 0, ?)
                ")->execute([$fontName, $cssStack, $fontUrl !== '' ? $fontUrl : null, $finalFilePath !== '' ? $finalFilePath : null, $finalFormat !== '' ? $finalFormat : null, $isActive]);
                $id = (int) $pdo->lastInsertId();
                $msg = "Font '{$fontName}' created.";
            }
        } catch (Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'A font with that name already exists or could not be saved.']);
            exit;
        }

        if ($activateAfterSave && $isActive === 1) {
            saveBrandingConfig($pdo, ['font_family' => $fontName]);
        }

        echo json_encode([
            'ok' => true,
            'message' => $msg,
            'font_id' => $id,
            'brandingFonts' => getBrandingFontsList($pdo),
            'brandingConfig' => getBrandingConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'delete_branding_font') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_branding_font', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureBrandingFontsTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM `branding_fonts` WHERE `id` = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Font not found.']);
            exit;
        }
        if ((int) ($row['is_system'] ?? 0) === 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'System preset fonts cannot be deleted. You can disable or add custom fonts instead.']);
            exit;
        }

        $rel = ltrim(str_replace('\\', '/', trim((string) ($row['file_path'] ?? ''))), '/');
        if ($rel !== '' && strpos($rel, 'uploads/branding/fonts/') === 0 && strpos($rel, '..') === false) {
            $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (is_file($abs)) {
                @unlink($abs);
            }
        }

        $pdo->prepare("DELETE FROM `branding_fonts` WHERE `id` = ?")->execute([$id]);
        $curBrand = getBrandingConfig($pdo);
        if (($curBrand['font_family'] ?? '') === ($row['font_name'] ?? '')) {
            saveBrandingConfig($pdo, ['font_family' => 'Marvel']);
        }

        echo json_encode([
            'ok' => true,
            'message' => "Deleted font '{$row['font_name']}'.",
            'brandingFonts' => getBrandingFontsList($pdo),
            'brandingConfig' => getBrandingConfig($pdo),
        ]);
        exit;
    }

    if ($action === 'upload_branding_logo') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('upload_branding_logo', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $curBrand = getBrandingConfig($pdo);
        $oldLogo = trim((string) ($curBrand['logo_path'] ?? ''));
        $oldFavicon = trim((string) ($curBrand['favicon_path'] ?? ''));
        $deleteManagedBrandingAsset = static function (string $rel): void {
            $clean = ltrim(str_replace('\\', '/', $rel), '/');
            if ($clean !== '' && strpos($clean, 'uploads/branding/') === 0 && strpos($clean, 'uploads/branding/fonts/') !== 0 && strpos($clean, '..') === false) {
                $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
                if (is_file($abs)) {
                    @unlink($abs);
                }
            }
        };

        $generateSquareFaviconFromFile = static function (string $srcRel, string $dir): string {
            $absSrc = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $srcRel);
            if (!is_file($absSrc) || !function_exists('imagecreatetruecolor')) {
                return $srcRel;
            }
            $ext = strtolower(pathinfo($absSrc, PATHINFO_EXTENSION));
            if ($ext === 'svg') {
                return $srcRel;
            }
            $rawData = @file_get_contents($absSrc);
            $srcImg = $rawData ? @imagecreatefromstring($rawData) : false;
            if (!$srcImg) {
                return $srcRel;
            }
            $sw = imagesx($srcImg);
            $sh = imagesy($srcImg);
            if ($sw <= 0 || $sh <= 0) {
                imagedestroy($srcImg);
                return $srcRel;
            }
            $size = 64;
            $dst = imagecreatetruecolor($size, $size);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $trans = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $size, $size, $trans);
            imagealphablending($dst, true);
            $maxInner = 58.0;
            $scale = min($maxInner / $sw, $maxInner / $sh);
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            $dx = (int) floor(($size - $dw) / 2);
            $dy = (int) floor(($size - $dh) / 2);
            imagecopyresampled($dst, $srcImg, $dx, $dy, 0, 0, $dw, $dh, $sw, $sh);
            $favName = 'favicon_' . time() . '_' . substr(md5(uniqid('', true)), 0, 5) . '.png';
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            $savedOk = @imagepng($dst, $dir . '/' . $favName);
            imagedestroy($dst);
            imagedestroy($srcImg);
            return $savedOk ? ('uploads/branding/' . $favName) : $srcRel;
        };

        $presetPath = trim((string) ($_POST['preset_path'] ?? $jsonBody['preset_path'] ?? ''));
        $newLogoPath = '';
        $newFavPath = '';
        $dir = __DIR__ . '/uploads/branding';
        if ($presetPath !== '') {
            $allowedPresets = ['assets/rwanda-events-logo.png', 'assets/brand-mark.svg', 'reLogo.png', 'reTransparentLogo.png'];
            if (!in_array($presetPath, $allowedPresets, true) || !is_file(__DIR__ . '/' . $presetPath)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Selected preset logo file does not exist.']);
                exit;
            }
            $deleteManagedBrandingAsset($oldLogo);
            $deleteManagedBrandingAsset($oldFavicon);
            if ($presetPath === 'assets/rwanda-events-logo.png') {
                $newLogoPath = '';
                $newFavPath = '';
            } else {
                $newLogoPath = $presetPath;
                $newFavPath = $presetPath === 'assets/brand-mark.svg' ? $presetPath : $generateSquareFaviconFromFile($presetPath, $dir);
            }
        } elseif (!empty($_FILES['logo']['tmp_name']) && is_uploaded_file($_FILES['logo']['tmp_name'])) {
            $tmpFile = (string) $_FILES['logo']['tmp_name'];
            $fileSize = (int) ($_FILES['logo']['size'] ?? 0);
            if ($fileSize <= 0 || $fileSize > 5 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Logo image must be smaller than 5 MB.']);
                exit;
            }
            $ext = strtolower(pathinfo((string) ($_FILES['logo']['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg'], true)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Unsupported logo format. Upload PNG, JPG, WEBP, GIF, or clean SVG.']);
                exit;
            }
            if ($ext === 'svg') {
                $svgContent = (string) file_get_contents($tmpFile);
                if (stripos($svgContent, '<svg') === false || preg_match('/<\s*script|on[a-z]+\s*=|javascript:/i', $svgContent)) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => 'Invalid or unsafe SVG logo file.']);
                    exit;
                }
            } elseif (@getimagesize($tmpFile) === false) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Uploaded logo is not a valid image file.']);
                exit;
            }
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            $fileName = 'logo_' . time() . '_' . substr(md5(uniqid('', true)), 0, 6) . '.' . $ext;
            if (!move_uploaded_file($tmpFile, $dir . '/' . $fileName)) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'Failed to save logo image on server.']);
                exit;
            }
            $deleteManagedBrandingAsset($oldLogo);
            $deleteManagedBrandingAsset($oldFavicon);
            $newLogoPath = 'uploads/branding/' . $fileName;
            $newFavPath = ($ext === 'svg') ? $newLogoPath : $generateSquareFaviconFromFile($newLogoPath, $dir);
        } else {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Select a logo image or preset to apply.']);
            exit;
        }

        $brandNameIn = trim((string) ($_POST['brand_name'] ?? $jsonBody['brand_name'] ?? ''));
        $savePayload = ['logo_path' => $newLogoPath, 'favicon_path' => $newFavPath];
        if ($brandNameIn !== '') {
            $savePayload['brand_name'] = $brandNameIn;
        }
        $saved = saveBrandingConfig($pdo, $savePayload);
        echo json_encode([
            'ok' => true,
            'message' => 'Brand logo and favicon updated across portals.',
            'brandingConfig' => $saved,
        ]);
        exit;
    }

    if ($action === 'reset_branding_logo') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_branding_logo', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $curBrand = getBrandingConfig($pdo);
        foreach (['logo_path', 'favicon_path'] as $key) {
            $oldAsset = ltrim(str_replace('\\', '/', trim((string) ($curBrand[$key] ?? ''))), '/');
            if ($oldAsset !== '' && strpos($oldAsset, 'uploads/branding/') === 0 && strpos($oldAsset, 'uploads/branding/fonts/') !== 0 && strpos($oldAsset, '..') === false) {
                $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldAsset);
                if (is_file($abs)) {
                    @unlink($abs);
                }
            }
        }
        $saved = saveBrandingConfig($pdo, ['logo_path' => '', 'favicon_path' => '']);
        echo json_encode([
            'ok' => true,
            'message' => 'Brand logo and favicon reset to default.',
            'brandingConfig' => $saved,
        ]);
        exit;
    }

    if ($action === 'list_login_themes') {
        echo json_encode([
            'ok' => true,
            'loginThemes' => getLoginPageThemesList($pdo),
            'activeLoginTheme' => getActiveLoginPageTheme($pdo),
        ]);
        exit;
    }

    if ($action === 'save_login_theme') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_login_theme', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureLoginPageThemesTable($pdo);

        $in = !empty($jsonBody) ? $jsonBody : $_POST;
        $d = getDefaultLoginPageTheme();
        $id = (int) ($in['id'] ?? 0);
        $themeName = substr(trim((string) ($in['theme_name'] ?? '')), 0, 100);
        if ($themeName === '' || strlen($themeName) < 2) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Enter a login theme name (at least 2 characters).']);
            exit;
        }

        $existing = null;
        if ($id > 0) {
            $exSt = $pdo->prepare("SELECT * FROM `login_page_themes` WHERE `id` = ? LIMIT 1");
            $exSt->execute([$id]);
            $existing = $exSt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Login theme not found.']);
                exit;
            }
        }

        $allowedPositions = ['center center', 'left center', 'right center', 'center top', 'center bottom'];
        $bgPosition = trim((string) ($in['bg_position'] ?? ($existing['bg_position'] ?? $d['bg_position'])));
        if (!in_array($bgPosition, $allowedPositions, true)) {
            $bgPosition = $d['bg_position'];
        }
        $overlayColor = sanitizeLoginThemeHex($in['overlay_color'] ?? ($existing['overlay_color'] ?? ''), $d['overlay_color']);
        $overlayOpacity = round(max(0.0, min(0.85, (float) ($in['overlay_opacity'] ?? ($existing['overlay_opacity'] ?? $d['overlay_opacity'])))), 2);
        $panelBg = sanitizeLoginThemeHex($in['panel_bg_color'] ?? ($existing['panel_bg_color'] ?? ''), $d['panel_bg_color']);
        $cardBg = sanitizeLoginThemeHex($in['card_bg_color'] ?? ($existing['card_bg_color'] ?? ''), $d['card_bg_color']);
        $primaryBtn = sanitizeLoginThemeHex($in['primary_btn_color'] ?? ($existing['primary_btn_color'] ?? ''), $d['primary_btn_color']);
        $primaryBtnHover = sanitizeLoginThemeHex($in['primary_btn_hover'] ?? ($existing['primary_btn_hover'] ?? ''), $d['primary_btn_hover']);
        $primaryBtnText = sanitizeLoginThemeHex($in['primary_btn_text'] ?? ($existing['primary_btn_text'] ?? ''), $d['primary_btn_text']);
        $linkColor = sanitizeLoginThemeHex($in['link_color'] ?? ($existing['link_color'] ?? ''), $d['link_color']);
        $addonBg = sanitizeLoginThemeHex($in['addon_bg_color'] ?? ($existing['addon_bg_color'] ?? ''), $d['addon_bg_color']);
        $headingText = substr(trim((string) ($in['heading_text'] ?? ($existing['heading_text'] ?? $d['heading_text']))) ?: $d['heading_text'], 0, 80);
        $subtitleText = substr(trim((string) ($in['subtitle_text'] ?? ($existing['subtitle_text'] ?? $d['subtitle_text']))) ?: $d['subtitle_text'], 0, 160);
        $btnLabel = substr(trim((string) ($in['btn_label'] ?? ($existing['btn_label'] ?? $d['btn_label']))) ?: $d['btn_label'], 0, 40);
        $activateAfterSave = !empty($in['activate']) && (string) $in['activate'] !== '0';

        $finalBgPath = resolveLoginThemeBgPath($in['bg_image_path'] ?? ($existing['bg_image_path'] ?? $d['bg_image_path']));
        $oldBgPath = $existing ? (string) ($existing['bg_image_path'] ?? '') : '';

        if (!empty($_FILES['bg_image']['tmp_name']) && is_uploaded_file($_FILES['bg_image']['tmp_name'])) {
            $tmpFile = (string) $_FILES['bg_image']['tmp_name'];
            $fileSize = (int) ($_FILES['bg_image']['size'] ?? 0);
            if ($fileSize <= 0 || $fileSize > 8 * 1024 * 1024) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Background image must be smaller than 8 MB.']);
                exit;
            }
            $ext = strtolower(pathinfo((string) ($_FILES['bg_image']['name'] ?? ''), PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Unsupported image format. Upload JPG, PNG, WEBP, or GIF.']);
                exit;
            }
            if (@getimagesize($tmpFile) === false) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Uploaded file is not a valid image.']);
                exit;
            }
            $dir = __DIR__ . '/uploads/branding/login';
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            $slug = strtolower((string) preg_replace('/[^a-z0-9_-]+/', '_', $themeName));
            $slug = trim($slug, '_') ?: 'bg';
            $fileName = 'login_bg_' . substr($slug, 0, 24) . '_' . time() . '_' . substr(md5(uniqid('', true)), 0, 5) . '.' . $ext;
            if (!move_uploaded_file($tmpFile, $dir . '/' . $fileName)) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'Unable to save uploaded background image.']);
                exit;
            }
            $finalBgPath = 'uploads/branding/login/' . $fileName;
        }

        try {
            if ($id > 0) {
                $pdo->prepare("
                    UPDATE `login_page_themes`
                    SET `theme_name` = ?, `bg_image_path` = ?, `bg_position` = ?, `overlay_color` = ?, `overlay_opacity` = ?,
                        `panel_bg_color` = ?, `card_bg_color` = ?, `primary_btn_color` = ?, `primary_btn_hover` = ?,
                        `primary_btn_text` = ?, `link_color` = ?, `addon_bg_color` = ?,
                        `heading_text` = ?, `subtitle_text` = ?, `btn_label` = ?
                    WHERE `id` = ?
                ")->execute([
                    $themeName, $finalBgPath, $bgPosition, $overlayColor, $overlayOpacity,
                    $panelBg, $cardBg, $primaryBtn, $primaryBtnHover,
                    $primaryBtnText, $linkColor, $addonBg,
                    $headingText, $subtitleText, $btnLabel, $id,
                ]);
                $msg = "Login theme '{$themeName}' updated.";

                // Clean up replaced managed image if no longer referenced by any theme
                if ($oldBgPath !== '' && $oldBgPath !== $finalBgPath && strpos($oldBgPath, 'uploads/branding/login/') === 0 && strpos($oldBgPath, '..') === false) {
                    $refSt = $pdo->prepare("SELECT COUNT(*) FROM `login_page_themes` WHERE `bg_image_path` = ?");
                    $refSt->execute([$oldBgPath]);
                    if ((int) $refSt->fetchColumn() === 0) {
                        $oldAbs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $oldBgPath);
                        if (is_file($oldAbs)) {
                            @unlink($oldAbs);
                        }
                    }
                }
            } else {
                $pdo->prepare("
                    INSERT INTO `login_page_themes`
                    (`theme_name`, `bg_image_path`, `bg_position`, `overlay_color`, `overlay_opacity`,
                     `panel_bg_color`, `card_bg_color`, `primary_btn_color`, `primary_btn_hover`,
                     `primary_btn_text`, `link_color`, `addon_bg_color`,
                     `heading_text`, `subtitle_text`, `btn_label`, `is_system`, `is_active`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0)
                ")->execute([
                    $themeName, $finalBgPath, $bgPosition, $overlayColor, $overlayOpacity,
                    $panelBg, $cardBg, $primaryBtn, $primaryBtnHover,
                    $primaryBtnText, $linkColor, $addonBg,
                    $headingText, $subtitleText, $btnLabel,
                ]);
                $id = (int) $pdo->lastInsertId();
                $msg = "Login theme '{$themeName}' created.";
            }

            if ($activateAfterSave && $id > 0) {
                $pdo->exec("UPDATE `login_page_themes` SET `is_active` = 0");
                $pdo->prepare("UPDATE `login_page_themes` SET `is_active` = 1 WHERE `id` = ?")->execute([$id]);
                $msg .= ' Set as active login page.';
            }
        } catch (Throwable $e) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Unable to save login theme: ' . $e->getMessage()]);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'message' => $msg,
            'theme_id' => $id,
            'loginThemes' => getLoginPageThemesList($pdo),
            'activeLoginTheme' => getActiveLoginPageTheme($pdo),
        ]);
        exit;
    }

    if ($action === 'activate_login_theme') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('activate_login_theme', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureLoginPageThemesTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $st = $pdo->prepare("SELECT `id`, `theme_name` FROM `login_page_themes` WHERE `id` = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Login theme not found.']);
            exit;
        }
        $pdo->exec("UPDATE `login_page_themes` SET `is_active` = 0");
        $pdo->prepare("UPDATE `login_page_themes` SET `is_active` = 1 WHERE `id` = ?")->execute([$id]);

        echo json_encode([
            'ok' => true,
            'message' => "Activated login page theme '{$row['theme_name']}'.",
            'loginThemes' => getLoginPageThemesList($pdo),
            'activeLoginTheme' => getActiveLoginPageTheme($pdo),
        ]);
        exit;
    }

    if ($action === 'delete_login_theme') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('delete_login_theme', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureLoginPageThemesTable($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $st = $pdo->prepare("SELECT * FROM `login_page_themes` WHERE `id` = ? LIMIT 1");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Login theme not found.']);
            exit;
        }
        if ((int) ($row['is_system'] ?? 0) === 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'The system default login theme cannot be deleted. You can edit or reset it instead.']);
            exit;
        }
        $pdo->prepare("DELETE FROM `login_page_themes` WHERE `id` = ?")->execute([$id]);

        $bgPath = ltrim(str_replace('\\', '/', trim((string) ($row['bg_image_path'] ?? ''))), '/');
        if ($bgPath !== '' && strpos($bgPath, 'uploads/branding/login/') === 0 && strpos($bgPath, '..') === false) {
            $refSt = $pdo->prepare("SELECT COUNT(*) FROM `login_page_themes` WHERE `bg_image_path` = ?");
            $refSt->execute([$bgPath]);
            if ((int) $refSt->fetchColumn() === 0) {
                $abs = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $bgPath);
                if (is_file($abs)) {
                    @unlink($abs);
                }
            }
        }

        if ((int) ($row['is_active'] ?? 0) === 1) {
            $fallbackId = (int) $pdo->query("SELECT `id` FROM `login_page_themes` ORDER BY `is_system` DESC, `id` ASC LIMIT 1")->fetchColumn();
            if ($fallbackId > 0) {
                $pdo->prepare("UPDATE `login_page_themes` SET `is_active` = 1 WHERE `id` = ?")->execute([$fallbackId]);
            }
        }

        echo json_encode([
            'ok' => true,
            'message' => "Deleted login theme '{$row['theme_name']}'.",
            'loginThemes' => getLoginPageThemesList($pdo),
            'activeLoginTheme' => getActiveLoginPageTheme($pdo),
        ]);
        exit;
    }

    if ($action === 'reset_login_theme_defaults') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_login_theme_defaults', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        ensureLoginPageThemesTable($pdo);
        $d = getDefaultLoginPageTheme();
        $sysId = (int) $pdo->query("SELECT `id` FROM `login_page_themes` WHERE `is_system` = 1 ORDER BY `id` ASC LIMIT 1")->fetchColumn();
        if ($sysId > 0) {
            $pdo->prepare("
                UPDATE `login_page_themes`
                SET `theme_name` = ?, `bg_image_path` = ?, `bg_position` = ?, `overlay_color` = ?, `overlay_opacity` = ?,
                    `panel_bg_color` = ?, `card_bg_color` = ?, `primary_btn_color` = ?, `primary_btn_hover` = ?,
                    `primary_btn_text` = ?, `link_color` = ?, `addon_bg_color` = ?,
                    `heading_text` = ?, `subtitle_text` = ?, `btn_label` = ?
                WHERE `id` = ?
            ")->execute([
                $d['theme_name'], $d['bg_image_path'], $d['bg_position'], $d['overlay_color'], $d['overlay_opacity'],
                $d['panel_bg_color'], $d['card_bg_color'], $d['primary_btn_color'], $d['primary_btn_hover'],
                $d['primary_btn_text'], $d['link_color'], $d['addon_bg_color'],
                $d['heading_text'], $d['subtitle_text'], $d['btn_label'], $sysId,
            ]);
            $pdo->exec("UPDATE `login_page_themes` SET `is_active` = 0");
            $pdo->prepare("UPDATE `login_page_themes` SET `is_active` = 1 WHERE `id` = ?")->execute([$sysId]);
        }

        echo json_encode([
            'ok' => true,
            'message' => 'Login page reset to default split-screen theme.',
            'loginThemes' => getLoginPageThemesList($pdo),
            'activeLoginTheme' => getActiveLoginPageTheme($pdo),
        ]);
        exit;
    }

    if ($action === 'get_network_links_config' || $action === 'save_network_links_config') {
        $caller = !empty($_SESSION['auth_user_id']) ? getCallerUser($pdo) : null;
        $isAdminCaller = $caller && in_array(strtolower((string) ($caller['role'] ?? '')), ['admin', 'manager', 'administrator'], true);

        if ($action === 'save_network_links_config') {
            if (strtoupper((string) $method) !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
                exit;
            }
            $authCheck = canCallerPerformAction('save_network_links_config', $caller);
            if (!$authCheck['ok']) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
                exit;
            }
            $in = !empty($jsonBody) ? $jsonBody : $_POST;
            $cfg = saveNetworkLinksConfig($pdo, $in);
        } else {
            $cfg = getNetworkLinksConfig($pdo);
        }

        $activeBase = resolveActivePortalBaseUrl($pdo, $cfg);
        $facilities = [];
        try {
            $wRows = $pdo->query("SELECT `id`, `name`, `code`, `location_code`, `location`, `open_time`, `close_time`, `terminal_pin`, `checkin_policy`, `geofence_radius_m` FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($wRows as $w) {
                $wid = (int) $w['id'];
                $wName = (string) ($w['name'] ?? 'Facility Gate');
                $wCode = strtoupper(trim((string) ($w['code'] ?? '')));
                $relPath = 'gate.php?wh_id=' . $wid;
                if ($wCode === 'NDR-STK' || stripos($wName, 'ndera') !== false) {
                    $relPath = 'ndera-gate.php';
                } elseif ($wCode === 'BKA-STK' || stripos($wName, 'bk arena') !== false) {
                    $relPath = 'bk-arena-gate.php';
                } elseif ($wCode === 'KCC-STK' || stripos($wName, 'kcc') !== false) {
                    $relPath = 'kcc-gate.php';
                }
                $facilities[] = [
                    'id' => $wid,
                    'name' => $wName,
                    'code' => (string) ($w['code'] ?? ''),
                    'location' => (string) ($w['location'] ?? ''),
                    'hours' => substr((string) ($w['open_time'] ?? '08:00'), 0, 5) . ' - ' . substr((string) ($w['close_time'] ?? '18:00'), 0, 5),
                    'has_pin' => trim((string) ($w['terminal_pin'] ?? '')) !== '',
                    'policy' => (string) ($w['checkin_policy'] ?? 'hybrid'),
                    'rel_path' => $relPath,
                ];
            }
        } catch (Throwable $e) {}

        $venues = [];
        try {
            $eRows = $pdo->query("SELECT * FROM `events` WHERE `is_active` IS NULL OR `is_active` = 1 ORDER BY COALESCE(`start_date`, `date`) DESC, `id` DESC")->fetchAll(PDO::FETCH_ASSOC);
            $scopedNetCaller = ($caller && isCallerEventScopedRole($caller));
            $netCallerAsgMap = [];
            if ($scopedNetCaller && !empty($caller['id'])) {
                try {
                    $ns = $pdo->prepare("SELECT DISTINCT `event_id` FROM `event_crew_assignments` WHERE `user_id` = ?");
                    $ns->execute([(int) $caller['id']]);
                    foreach ($ns->fetchAll(PDO::FETCH_COLUMN) as $nEid) {
                        $netCallerAsgMap[(string) $nEid] = true;
                    }
                } catch (Throwable $e2) {}
            }
            foreach ($eRows as $e) {
                $eid = (string) $e['id'];
                if ($scopedNetCaller && !isset($netCallerAsgMap[$eid]) && !canCallerAccessEventRecord($e, $caller)) {
                    continue;
                }
                $venues[] = [
                    'id' => $eid,
                    'title' => (string) ($e['title'] ?? 'Event Venue'),
                    'location' => (string) ($e['location'] ?? ''),
                    'start_date' => (string) ($e['start_date'] ?: ($e['date'] ?? '')),
                    'end_date' => (string) ($e['end_date'] ?: ($e['start_date'] ?: ($e['date'] ?? ''))),
                    'call_time' => substr((string) ($e['call_time'] ?? '08:00'), 0, 5),
                    'has_pin' => trim((string) ($e['terminal_pin'] ?? '')) !== '',
                    'policy' => (string) ($e['checkin_policy'] ?? 'hybrid'),
                    'dispatch_status' => (string) ($e['dispatch_status'] ?? 'active'),
                    'rel_path' => 'gate.php?event_id=' . rawurlencode($eid),
                ];
            }
        } catch (Throwable $e) {}

        echo json_encode([
            'ok' => true,
            'message' => $action === 'save_network_links_config' ? 'Network link mode saved and applied globally.' : 'Loaded network links.',
            'can_manage' => $isAdminCaller,
            'config' => $cfg,
            'active_base_url' => $activeBase,
            'facilities' => $facilities,
            'venues' => $venues,
            'csrf_token' => getSessionCsrfToken(),
        ]);
        exit;
    }

    if ($action === 'change_own_password') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $curPwd = (string) ($_POST['current_password'] ?? $jsonBody['current_password'] ?? '');
        $newPwd = (string) ($_POST['new_password'] ?? $jsonBody['new_password'] ?? '');
        $confPwd = (string) ($_POST['confirm_password'] ?? $jsonBody['confirm_password'] ?? '');

        if (!verifyUserPasswordRow($caller, $curPwd)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Current password is incorrect.']);
            exit;
        }
        if (strlen($newPwd) < 8) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'New password must be at least 8 characters long.']);
            exit;
        }
        if ($confPwd !== '' && $newPwd !== $confPwd) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'New password and confirmation do not match.']);
            exit;
        }
        if ($curPwd === $newPwd) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'New password must differ from your current password.']);
            exit;
        }

        $newHash = password_hash($newPwd, PASSWORD_DEFAULT);
        if (usersTableHasPasswordCol($pdo)) {
            $pdo->prepare("UPDATE `users` SET `password_hash` = ?, `password` = ?, `must_change_password` = 0 WHERE `id` = ?")
                ->execute([$newHash, $newHash, (int) $caller['id']]);
        } else {
            $pdo->prepare("UPDATE `users` SET `password_hash` = ?, `must_change_password` = 0 WHERE `id` = ?")
                ->execute([$newHash, (int) $caller['id']]);
        }
        echo json_encode([
            'ok' => true,
            'message' => 'Your password has been updated cleanly.',
            'must_change_password' => 0,
        ]);
        exit;
    }

    if ($action === 'totp_status') {
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $st = $pdo->prepare("SELECT `is_enabled`, `verified_at`, `updated_at` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $st->execute([(int) $caller['id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        echo json_encode([
            'ok' => true,
            'enabled' => $row ? ((int) $row['is_enabled'] === 1) : false,
            'has_pending_secret' => ($row && (int) $row['is_enabled'] === 0),
            'verified_at' => $row['verified_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ]);
        exit;
    }

    if ($action === 'totp_setup') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $secret = base32Encode(random_bytes(20));
        $pdo->prepare("
            INSERT INTO `user_totp_secrets` (`user_id`, `secret_base32`, `is_enabled`, `verified_at`)
            VALUES (?, ?, 0, NULL)
            ON DUPLICATE KEY UPDATE `secret_base32` = VALUES(`secret_base32`), `is_enabled` = 0, `verified_at` = NULL
        ")->execute([(int) $caller['id'], $secret]);

        $account = (string) ($caller['username'] ?: ($caller['email'] ?: ('user' . $caller['id'])));
        $issuer = 'aBility Manager';
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        $otpauthUri = "otpauth://totp/{$label}?secret={$secret}&issuer=" . rawurlencode($issuer) . "&digits=6&period=30";

        echo json_encode([
            'ok' => true,
            'secret' => $secret,
            'otpauth_uri' => $otpauthUri,
            'account' => $account,
            'issuer' => $issuer,
            'message' => 'Scan the QR code in Google Authenticator / Authy and enter the 6-digit code to enable.',
        ]);
        exit;
    }

    if ($action === 'totp_verify_enable') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $code = preg_replace('/\D+/', '', (string) ($_POST['code'] ?? $jsonBody['code'] ?? ''));
        $st = $pdo->prepare("SELECT `secret_base32` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $st->execute([(int) $caller['id']]);
        $secret = (string) ($st->fetchColumn() ?: '');
        if ($secret === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'No Authenticator setup found. Click Setup Authenticator first.']);
            exit;
        }
        if (!verifyTotpCode($secret, $code, 1)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Invalid 6-digit Authenticator code. Check device time sync and try again.']);
            exit;
        }
        $pdo->prepare("UPDATE `user_totp_secrets` SET `is_enabled` = 1, `verified_at` = NOW() WHERE `user_id` = ?")
            ->execute([(int) $caller['id']]);
        echo json_encode([
            'ok' => true,
            'enabled' => true,
            'message' => 'Authenticator (TOTP) 2FA verified and active on your account.',
        ]);
        exit;
    }

    if ($action === 'totp_disable') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        if (!$caller) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        $pwd = (string) ($_POST['password'] ?? $jsonBody['password'] ?? '');
        if (!verifyUserPasswordRow($caller, $pwd)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Account password required to disable Authenticator 2FA.']);
            exit;
        }
        $pdo->prepare("DELETE FROM `user_totp_secrets` WHERE `user_id` = ?")->execute([(int) $caller['id']]);
        echo json_encode([
            'ok' => true,
            'enabled' => false,
            'message' => 'Authenticator (TOTP) 2FA disabled.',
        ]);
        exit;
    }

    if ($action === 'generate_relief_qr') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('generate_relief_qr', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $shiftRequestId = (int) ($_POST['shift_request_id'] ?? $jsonBody['shift_request_id'] ?? 0);
        $assignedUserId = (int) ($_POST['assigned_user_id'] ?? $jsonBody['assigned_user_id'] ?? $_POST['replacement_controller_id'] ?? $jsonBody['replacement_controller_id'] ?? 0);
        $cpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'stock_warehouse'));
        $cpIdRaw = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? ''));
        $durationHours = max(1, min(72, (int) ($_POST['duration_hours'] ?? $jsonBody['duration_hours'] ?? 8)));
        $expiresMinutes = max(5, min(1440, (int) ($_POST['expires_minutes'] ?? $jsonBody['expires_minutes'] ?? 60)));
        $requireTotp = isset($_POST['require_totp'])
            ? ((int) $_POST['require_totp'] ? 1 : 0)
            : (isset($jsonBody['require_totp']) ? ((int) $jsonBody['require_totp'] ? 1 : 0) : 1);
        $requireGeofence = isset($_POST['require_geofence'])
            ? ((int) $_POST['require_geofence'] ? 1 : 0)
            : (isset($jsonBody['require_geofence']) ? ((int) $jsonBody['require_geofence'] ? 1 : 0) : 1);
        $notes = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? 'Geo-Fenced Temporary Relief QR'));

        if ($shiftRequestId > 0) {
            $srSt = $pdo->prepare("SELECT * FROM `controller_shift_requests` WHERE `id` = ? LIMIT 1");
            $srSt->execute([$shiftRequestId]);
            $srRow = $srSt->fetch(PDO::FETCH_ASSOC);
            if ($srRow) {
                if ($assignedUserId <= 0) {
                    $assignedUserId = (int) ($srRow['replacement_controller_id'] ?? 0);
                }
                if ($cpIdRaw === '') {
                    $cpType = (string) ($srRow['checkpoint_type'] ?? 'stock_warehouse');
                    $cpIdRaw = (string) ($srRow['checkpoint_id'] ?? '');
                }
            } else {
                $shiftRequestId = 0;
            }
        }

        if ($assignedUserId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Select a Relief Gate Controller before generating a Geo-Fenced QR token.']);
            exit;
        }

        $uSt = $pdo->prepare("SELECT `id`, `full_name`, `username`, `role` FROM `users` WHERE `id` = ? LIMIT 1");
        $uSt->execute([$assignedUserId]);
        $targetUser = $uSt->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Target controller account not found.']);
            exit;
        }

        $lookup = loadCheckpointsLookup($pdo);
        $cpMeta = findCheckpointRecord($lookup['stock_warehouses'], $lookup['event_venues'], $cpType, $cpIdRaw);
        if (!$cpMeta) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Select a valid checkpoint terminal.']);
            exit;
        }

        $cpDbRadius = 200;
        $cpHasCoords = false;
        try {
            if ($cpMeta['type'] === 'event_venue') {
                $cSt = $pdo->prepare("SELECT `lat`, `lng`, `geofence_radius_m` FROM `events` WHERE `id` = ? LIMIT 1");
                $cSt->execute([(string) $cpMeta['raw_id']]);
            } else {
                $cSt = $pdo->prepare("SELECT `lat`, `lng`, `geofence_radius_m` FROM `stock_locations` WHERE `id` = ? LIMIT 1");
                $cSt->execute([(int) $cpMeta['id']]);
            }
            $cRow = $cSt->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $cpDbRadius = max(50, min(5000, (int) ($cRow['geofence_radius_m'] ?? 200)));
                $cpHasCoords = ($cRow['lat'] !== null && $cRow['lng'] !== null);
            }
        } catch (Throwable $e) {}

        $radiusM = isset($_POST['geofence_radius_m']) || isset($jsonBody['geofence_radius_m'])
            ? max(50, min(5000, (int) ($_POST['geofence_radius_m'] ?? $jsonBody['geofence_radius_m'] ?? $cpDbRadius)))
            : $cpDbRadius;

        $totpCheck = $pdo->prepare("SELECT `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $totpCheck->execute([$assignedUserId]);
        $targetTotpEnabled = ((int) $totpCheck->fetchColumn() === 1);

        $shiftStartStr = date('Y-m-d H:i:s');
        $shiftEndStr = date('Y-m-d H:i:s', time() + $durationHours * 3600);
        $qrExpiresAt = date('Y-m-d H:i:s', time() + $expiresMinutes * 60);
        $reliefModeVal = $requireTotp ? 'geo_qr_totp' : 'geo_qr';

        if ($shiftRequestId <= 0) {
            $insSr = $pdo->prepare("
                INSERT INTO `controller_shift_requests`
                (`checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `requested_by_id`, `replacement_controller_id`, `reason_type`, `relief_mode`, `notes`, `shift_start`, `shift_end`, `status`)
                VALUES (?, ?, ?, ?, ?, 'shift_swap', ?, ?, ?, ?, 'pending')
            ");
            $insSr->execute([
                $cpMeta['type'],
                (string) $cpMeta['id'],
                $cpMeta['name'],
                (int) $caller['id'],
                $assignedUserId,
                $reliefModeVal,
                $notes,
                $shiftStartStr,
                $shiftEndStr,
            ]);
            $shiftRequestId = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare("UPDATE `controller_shift_requests` SET `relief_mode` = ?, `shift_end` = COALESCE(`shift_end`, ?) WHERE `id` = ?")
                ->execute([$reliefModeVal, $shiftEndStr, $shiftRequestId]);
        }

        $rawToken = bin2hex(random_bytes(24));
        $tokenHash = hash('sha256', $rawToken);
        $insTok = $pdo->prepare("
            INSERT INTO `relief_qr_tokens`
            (`shift_request_id`, `token_hash`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `assigned_user_id`, `require_totp`, `require_geofence`, `geofence_radius_m`, `expires_at`, `created_by_id`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insTok->execute([
            $shiftRequestId,
            $tokenHash,
            $cpMeta['type'],
            (string) $cpMeta['id'],
            $cpMeta['name'],
            $assignedUserId,
            $requireTotp,
            $requireGeofence,
            $radiusM,
            $qrExpiresAt,
            (int) $caller['id'],
        ]);
        $tokenId = (int) $pdo->lastInsertId();

        $full = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        echo json_encode(array_merge($full, [
            'ok' => true,
            'token' => $rawToken,
            'token_id' => $tokenId,
            'shift_request_id' => $shiftRequestId,
            'relief_url' => 'relief.php?token=' . $rawToken,
            'checkpoint_name' => $cpMeta['name'],
            'assigned_user_name' => (string) ($targetUser['full_name'] ?: $targetUser['username']),
            'geofence_radius_m' => $radiusM,
            'checkpoint_has_coords' => $cpHasCoords,
            'require_totp' => $requireTotp,
            'require_geofence' => $requireGeofence,
            'target_totp_enabled' => $targetTotpEnabled,
            'expires_at' => $qrExpiresAt,
            'shift_end' => $shiftEndStr,
            'message' => "Geo-Fenced Relief QR generated for {$targetUser['full_name']} at {$cpMeta['name']}.",
        ]));
        exit;
    }

    if ($action === 'get_relief_token_info') {
        $rawToken = trim((string) ($_GET['token'] ?? $_POST['token'] ?? $jsonBody['token'] ?? ''));
        if ($rawToken === '' || !preg_match('/^[a-f0-9]{16,128}$/i', $rawToken)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid or missing Relief QR token.']);
            exit;
        }
        $tokenHash = hash('sha256', $rawToken);
        $st = $pdo->prepare("SELECT * FROM `relief_qr_tokens` WHERE `token_hash` = ? LIMIT 1");
        $st->execute([$tokenHash]);
        $tok = $st->fetch(PDO::FETCH_ASSOC);
        if (!$tok) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Relief QR token was not found.']);
            exit;
        }

        $uSt = $pdo->prepare("SELECT `id`, `username`, `full_name`, `role` FROM `users` WHERE `id` = ? LIMIT 1");
        $uSt->execute([(int) $tok['assigned_user_id']]);
        $targetUser = $uSt->fetch(PDO::FETCH_ASSOC) ?: null;

        $tSt = $pdo->prepare("SELECT `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $tSt->execute([(int) $tok['assigned_user_id']]);
        $targetTotpEnabled = ((int) $tSt->fetchColumn() === 1);

        $cpLat = null;
        $cpLng = null;
        $cpLoc = '';
        if ($tok['checkpoint_type'] === 'event_venue') {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `location` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
            $cSt->execute([(string) $tok['checkpoint_id'], (string) $tok['checkpoint_id']]);
        } else {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `location` FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $cSt->execute([(int) $tok['checkpoint_id']]);
        }
        $cpRow = $cSt->fetch(PDO::FETCH_ASSOC);
        if ($cpRow) {
            $cpLat = $cpRow['lat'] !== null ? (float) $cpRow['lat'] : null;
            $cpLng = $cpRow['lng'] !== null ? (float) $cpRow['lng'] : null;
            $cpLoc = (string) ($cpRow['location'] ?? '');
        }

        $shiftEnd = null;
        if ((int) $tok['shift_request_id'] > 0) {
            $sSt = $pdo->prepare("SELECT `shift_end` FROM `controller_shift_requests` WHERE `id` = ? LIMIT 1");
            $sSt->execute([(int) $tok['shift_request_id']]);
            $shiftEnd = $sSt->fetchColumn() ?: null;
        }

        $isRedeemed = !empty($tok['redeemed_at']);
        $isExpired = !empty($tok['expires_at']) && strtotime((string) $tok['expires_at']) < time();
        $sessionUserId = (int) ($_SESSION['auth_user_id'] ?? 0);

        echo json_encode([
            'ok' => true,
            'csrf_token' => getSessionCsrfToken(),
            'session_user_id' => $sessionUserId,
            'token_info' => [
                'id' => (int) $tok['id'],
                'status' => $isRedeemed ? 'redeemed' : ($isExpired ? 'expired' : 'active'),
                'checkpoint_type' => (string) $tok['checkpoint_type'],
                'checkpoint_id' => (string) $tok['checkpoint_id'],
                'checkpoint_name' => (string) $tok['checkpoint_name'],
                'checkpoint_location' => $cpLoc,
                'checkpoint_lat' => $cpLat,
                'checkpoint_lng' => $cpLng,
                'geofence_radius_m' => (int) $tok['geofence_radius_m'],
                'require_geofence' => (int) $tok['require_geofence'],
                'require_totp' => (int) $tok['require_totp'],
                'assigned_user_id' => (int) $tok['assigned_user_id'],
                'assigned_user_name' => $targetUser ? (string) ($targetUser['full_name'] ?: $targetUser['username']) : 'Relief Controller',
                'assigned_username' => $targetUser ? (string) $targetUser['username'] : '',
                'target_totp_enabled' => $targetTotpEnabled,
                'expires_at' => (string) $tok['expires_at'],
                'redeemed_at' => $tok['redeemed_at'] ?: null,
                'shift_end' => $shiftEnd,
            ],
        ]);
        exit;
    }

    if ($action === 'redeem_relief_qr') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        if (!validateCsrfForAuthenticatedPost($jsonBody)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Invalid or expired security token. Refresh the page and retry.']);
            exit;
        }

        $rawToken = trim((string) ($_POST['token'] ?? $jsonBody['token'] ?? ''));
        $totpCode = preg_replace('/\D+/', '', (string) ($_POST['totp_code'] ?? $jsonBody['totp_code'] ?? ''));
        $supervisorPin = trim((string) ($_POST['supervisor_pin'] ?? $jsonBody['supervisor_pin'] ?? ''));
        $latIn = $_POST['lat'] ?? $jsonBody['lat'] ?? null;
        $lngIn = $_POST['lng'] ?? $jsonBody['lng'] ?? null;
        $hasGps = ($latIn !== null && $latIn !== '' && $lngIn !== null && $lngIn !== '' && is_numeric($latIn) && is_numeric($lngIn));
        $loginUsername = trim((string) ($_POST['username'] ?? $jsonBody['username'] ?? ''));
        $loginPassword = (string) ($_POST['password'] ?? $jsonBody['password'] ?? '');

        if ($rawToken === '' || !preg_match('/^[a-f0-9]{16,128}$/i', $rawToken)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid Relief QR token.']);
            exit;
        }

        $tokenHash = hash('sha256', $rawToken);
        $clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'local'));
        $rateKey = 'relief_redeem:' . substr($tokenHash, 0, 16) . ':' . sha1(strtolower($clientIp));
        $rateCheck = checkSecurityRateLimit($pdo, $rateKey, 6, 600);
        if (!$rateCheck['allowed']) {
            http_response_code(429);
            echo json_encode(['ok' => false, 'error' => "Too many attempts. Wait {$rateCheck['retry_after']}s and retry."]);
            exit;
        }

        $st = $pdo->prepare("SELECT * FROM `relief_qr_tokens` WHERE `token_hash` = ? LIMIT 1");
        $st->execute([$tokenHash]);
        $tok = $st->fetch(PDO::FETCH_ASSOC);
        if (!$tok) {
            recordFailedRateLimit($pdo, $rateKey, 6, 600, 60);
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Relief QR token not found.']);
            exit;
        }
        if (!empty($tok['redeemed_at'])) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'This Relief QR code was already redeemed at ' . $tok['redeemed_at'] . '. Request a fresh QR code from a Supervisor.']);
            exit;
        }
        if (!empty($tok['expires_at']) && strtotime((string) $tok['expires_at']) < time()) {
            http_response_code(410);
            echo json_encode(['ok' => false, 'error' => 'This Relief QR code expired at ' . $tok['expires_at'] . '. Request a fresh QR code.']);
            exit;
        }

        $assignedUserId = (int) $tok['assigned_user_id'];
        $uSt = $pdo->prepare("SELECT * FROM `users` WHERE `id` = ? LIMIT 1");
        $uSt->execute([$assignedUserId]);
        $targetUser = $uSt->fetch(PDO::FETCH_ASSOC);
        if (!$targetUser) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Assigned relief controller account no longer exists.']);
            exit;
        }

        // Verify caller identity (active matching/supervisor session OR target user's login credentials)
        $sessionUserId = (int) ($_SESSION['auth_user_id'] ?? 0);
        $caller = $sessionUserId > 0 ? getCallerUser($pdo) : null;
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $isSupervisorSession = ($caller && in_array($callerRole, ['admin', 'administrator', 'manager', 'stock_manager', 'project_manager', 'event_coordinator'], true));

        if ($sessionUserId > 0 && $sessionUserId !== $assignedUserId && !$isSupervisorSession) {
            recordFailedRateLimit($pdo, $rateKey, 6, 600, 60);
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => "This Relief QR is issued for {$targetUser['full_name']}. Sign in with their account or ask an Administrator to activate it."]);
            exit;
        }
        if ($sessionUserId <= 0) {
            if ($loginUsername === '' || $loginPassword === '') {
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => "Enter {$targetUser['username']}'s username and password to verify your identity before activating relief."]);
                exit;
            }
            $uMatch = (strtolower($loginUsername) === strtolower((string) $targetUser['username']) || strtolower($loginUsername) === strtolower((string) ($targetUser['email'] ?? '')));
            if (!$uMatch || !verifyUserPasswordRow($targetUser, $loginPassword)) {
                recordFailedRateLimit($pdo, $rateKey, 6, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Incorrect username or password for this Relief QR assignee.']);
                exit;
            }
        }

        // Lookup checkpoint coordinates & terminal PIN
        $cpLat = null;
        $cpLng = null;
        $expectedPin = '';
        if ($tok['checkpoint_type'] === 'event_venue') {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `terminal_pin` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
            $cSt->execute([(string) $tok['checkpoint_id'], (string) $tok['checkpoint_id']]);
            $cRow = $cSt->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $cpLat = $cRow['lat'] !== null ? (float) $cRow['lat'] : null;
                $cpLng = $cRow['lng'] !== null ? (float) $cRow['lng'] : null;
                $expectedPin = trim((string) ($cRow['terminal_pin'] ?? ''));
            }
        } else {
            $cSt = $pdo->prepare("SELECT * FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $cSt->execute([(int) $tok['checkpoint_id']]);
            $cRow = $cSt->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $cpLat = $cRow['lat'] !== null ? (float) $cRow['lat'] : null;
                $cpLng = $cRow['lng'] !== null ? (float) $cRow['lng'] : null;
                $expectedPin = resolveWarehouseTerminalPin($cRow);
            }
        }

        // Check Geo-Fence OR Supervisor Override PIN
        $overrideUsed = 0;
        $distanceM = null;
        if ($hasGps && $cpLat !== null && $cpLng !== null) {
            $distanceM = (int) round(calculateHaversineMeters($cpLat, $cpLng, (float) $latIn, (float) $lngIn));
        }

        if ($supervisorPin !== '') {
            if ($expectedPin === '' || !verifyTerminalPinSecret($supervisorPin, $expectedPin)) {
                recordFailedRateLimit($pdo, $rateKey, 6, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Incorrect Supervisor Override PIN for this checkpoint.']);
                exit;
            }
            $overrideUsed = 1;
        } elseif ((int) $tok['require_geofence'] === 1) {
            if ($cpLat === null || $cpLng === null) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Checkpoint GPS coordinates are not configured yet. Enter Supervisor Override PIN or configure Lat/Lng in Settings > Relief & Geo-QR.']);
                exit;
            }
            if (!$hasGps) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'GPS location permission is required to verify you are within ' . (int) $tok['geofence_radius_m'] . 'm of the gate, or enter Supervisor Override PIN.']);
                exit;
            }
            if ($distanceM > (int) $tok['geofence_radius_m']) {
                recordFailedRateLimit($pdo, $rateKey, 6, 600, 60);
                http_response_code(403);
                echo json_encode(['ok' => false, 'distance_m' => $distanceM, 'error' => "Outside Geo-Fence: {$distanceM}m away from {$tok['checkpoint_name']} (max {$tok['geofence_radius_m']}m)."]);
                exit;
            }
        }

        // Check Authenticator (TOTP)
        $tSt = $pdo->prepare("SELECT `secret_base32`, `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $tSt->execute([$assignedUserId]);
        $totpRow = $tSt->fetch(PDO::FETCH_ASSOC);
        $totpIsEnabled = ($totpRow && (int) $totpRow['is_enabled'] === 1);

        if ((int) $tok['require_totp'] === 1 || $totpIsEnabled) {
            if (!$totpIsEnabled) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Authenticator (TOTP) is required for this Relief QR, but is not yet enabled for this controller. Open Settings > Relief & Geo-QR to enroll TOTP.']);
                exit;
            }
            if (!verifyTotpCode((string) $totpRow['secret_base32'], $totpCode, 1)) {
                recordFailedRateLimit($pdo, $rateKey, 6, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Invalid or expired 6-digit Authenticator (TOTP) code.']);
                exit;
            }
        }

        // Atomic single-use redemption & temporary checkpoint activation
        $pdo->beginTransaction();
        try {
            $redeemStmt = $pdo->prepare("
                UPDATE `relief_qr_tokens`
                SET `redeemed_at` = NOW(), `redeemed_by_id` = ?, `verified_lat` = ?, `verified_lng` = ?, `distance_m` = ?, `override_used` = ?
                WHERE `id` = ? AND `redeemed_at` IS NULL
            ");
            $redeemStmt->execute([
                $assignedUserId,
                $hasGps ? (float) $latIn : null,
                $hasGps ? (float) $lngIn : null,
                $distanceM,
                $overrideUsed,
                (int) $tok['id'],
            ]);
            if ($redeemStmt->rowCount() !== 1) {
                $pdo->rollBack();
                http_response_code(409);
                echo json_encode(['ok' => false, 'error' => 'This Relief QR code was already redeemed.']);
                exit;
            }

            $assignmentExpiresAt = date('Y-m-d H:i:s', time() + 8 * 3600);
            if ((int) $tok['shift_request_id'] > 0) {
                $sSt = $pdo->prepare("SELECT `shift_end` FROM `controller_shift_requests` WHERE `id` = ? LIMIT 1");
                $sSt->execute([(int) $tok['shift_request_id']]);
                $srEnd = $sSt->fetchColumn();
                if ($srEnd) {
                    $assignmentExpiresAt = (string) $srEnd;
                }
                $pdo->prepare("
                    UPDATE `controller_shift_requests`
                    SET `status` = 'approved', `reviewed_by_id` = COALESCE(`reviewed_by_id`, ?), `reviewed_at` = NOW(),
                        `review_notes` = CONCAT(COALESCE(`review_notes`, ''), CASE WHEN COALESCE(`review_notes`, '') != '' THEN ' · ' ELSE '' END, ?)
                    WHERE `id` = ?
                ")->execute([
                    (int) $tok['created_by_id'],
                    ($overrideUsed ? 'Redeemed via Supervisor PIN Override' : 'Redeemed via Geo-Fenced QR') . ($distanceM !== null ? " ({$distanceM}m)" : ''),
                    (int) $tok['shift_request_id'],
                ]);
            }

            $pdo->prepare("
                UPDATE `users`
                SET `assigned_checkpoint_type` = ?, `assigned_checkpoint_id` = ?, `assignment_expires_at` = ?
                WHERE `id` = ?
            ")->execute([
                (string) $tok['checkpoint_type'],
                (string) $tok['checkpoint_id'],
                $assignmentExpiresAt,
                $assignedUserId,
            ]);

            if ($tok['checkpoint_type'] === 'stock_warehouse' && ctype_digit((string) $tok['checkpoint_id']) && !empty($targetUser['full_name'])) {
                try {
                    $pdo->prepare("UPDATE `stock_locations` SET `controller_name` = ? WHERE `id` = ?")
                        ->execute([(string) $targetUser['full_name'], (int) $tok['checkpoint_id']]);
                } catch (Throwable $e) {}
            }

            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        clearSecurityRateLimit($pdo, $rateKey);
        if ($sessionUserId <= 0) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_regenerate_id(true);
            }
            $_SESSION['auth_user_id'] = $assignedUserId;
            $_SESSION['auth_user_role'] = strtolower((string) ($targetUser['role'] ?? 'stock_controller'));
        }

        echo json_encode([
            'ok' => true,
            'message' => "Temporary relief activated for {$tok['checkpoint_name']} until {$assignmentExpiresAt}.",
            'checkpoint_type' => (string) $tok['checkpoint_type'],
            'checkpoint_id' => (string) $tok['checkpoint_id'],
            'checkpoint_name' => (string) $tok['checkpoint_name'],
            'assignment_expires_at' => $assignmentExpiresAt,
            'distance_m' => $distanceM,
            'override_used' => $overrideUsed,
            'redirect_url' => 'index.php',
        ]);
        exit;
    }

    // -------------------------------------------------------------------------
    // MODULE A: Anti-Shadowing Dynamic Pass QR, Rotating Gate QR & Device Lock
    // -------------------------------------------------------------------------
    if ($action === 'get_dynamic_pass_qr') {
        $caller = requireAuthorizedCaller($pdo, [], 'Sign in required to load your personal pass.');
        $uid = (int) $caller['id'];
        $passTok = buildSignedDynamicPassToken($pdo, $uid, 30);

        $bSt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
        $bSt->execute([$uid]);
        $badgeCode = (string) ($bSt->fetchColumn() ?: formatRewBadgeCode($uid, $caller['staff_code'] ?? null));

        $devSt = $pdo->prepare("SELECT `id`, `device_label`, `last_seen_at`, `bound_at` FROM `user_trusted_devices` WHERE `user_id` = ? AND `is_active` = 1 ORDER BY `id` DESC");
        $devSt->execute([$uid]);
        $devices = $devSt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok' => true,
            'user_id' => $uid,
            'full_name' => (string) ($caller['full_name'] ?? ''),
            'badge_code' => $badgeCode,
            'token' => $passTok['token'],
            'slice' => $passTok['slice'],
            'ttl_seconds' => $passTok['ttl_seconds'],
            'expires_in' => $passTok['expires_in'],
            'trusted_device_count' => count($devices),
            'trusted_devices' => $devices,
        ]);
        exit;
    }

    if ($action === 'issue_venue_checkin_qr') {
        $siteKey = trim((string) ($_GET['site_key'] ?? $_POST['site_key'] ?? $jsonBody['site_key'] ?? ''));
        $whIdIn = (int) ($_GET['wh_id'] ?? $_POST['wh_id'] ?? $jsonBody['wh_id'] ?? 0);
        $eventIdIn = trim((string) ($_GET['event_id'] ?? $_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $caller = !empty($_SESSION['auth_user_id']) ? getCallerUser($pdo) : null;
        $isStandaloneMode = ($siteKey !== '' || $whIdIn > 0 || $eventIdIn !== '');

        $cpType = strtolower(trim((string) ($_GET['checkpoint_type'] ?? $_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? $reqCpType)));
        if (!in_array($cpType, ['stock_warehouse', 'event_venue', 'main_office'], true)) {
            $cpType = 'stock_warehouse';
        }
        $cpIdRaw = trim((string) ($_GET['checkpoint_id'] ?? $_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? $reqCpId));
        $issuedById = 0;

        if ($isStandaloneMode && $eventIdIn !== '') {
            $evRow = resolveStandaloneEventGate($pdo, $eventIdIn);
            if (!$evRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Event venue location not found.']);
                exit;
            }
            if (!isStandaloneEventGateAuthorized($pdo, $evRow)) {
                http_response_code(401);
                echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Unlock event gate PIN to display the rotating Check-In QR.']);
                exit;
            }
            $cpType = 'event_venue';
            $cpIdRaw = (string) $evRow['id'];
            $issuedById = $caller ? (int) $caller['id'] : 0;
        } elseif ($isStandaloneMode) {
            $whRow = resolveStandaloneFacilityGate($pdo, $siteKey, $whIdIn);
            if (!$whRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Facility gate location not found.']);
                exit;
            }
            $portalCfg = resolveStandalonePortalConfig($pdo, $siteKey, (int) $whRow['id']);
            if ($portalCfg && (((int) ($portalCfg['is_active'] ?? 1) === 0) || (!empty($portalCfg['expires_at']) && strtotime((string) $portalCfg['expires_at']) < time()))) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'This gate portal link is expired or disabled.']);
                exit;
            }
            if (!isStandaloneGateAuthorized($pdo, $whRow)) {
                http_response_code(401);
                echo json_encode(['ok' => false, 'authorized' => false, 'error' => 'Unlock gate PIN to display the rotating Check-In QR.']);
                exit;
            }
            $cpType = 'stock_warehouse';
            $cpIdRaw = (string) ((int) $whRow['id']);
            $issuedById = $caller ? (int) $caller['id'] : 0;
        } else {
            $caller = requireAuthorizedCaller(
                $pdo,
                ['admin', 'administrator', 'manager', 'project_manager', 'event_coordinator', 'stock_manager', 'tech_lead', 'technical_lead', 'stock_controller'],
                'Permission denied: Displaying a rotating gate Check-In QR requires Gate Operator or Supervisor clearance.'
            );
            $lockCheck = assertControllerCheckpointLock($pdo, $cpType, $cpIdRaw);
            if (!$lockCheck['ok']) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => $lockCheck['error']]);
                exit;
            }
            $issuedById = (int) $caller['id'];
        }

        $cpName = 'Facility Gate';
        $cpLat = null;
        $cpLng = null;
        $geoRadius = 200;
        $storedCpId = $cpIdRaw;

        if ($cpType === 'event_venue') {
            $eSt = $pdo->prepare("SELECT `id`, `title`, `lat`, `lng`, `geofence_radius_m` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
            $eSt->execute([$cpIdRaw, $cpIdRaw]);
            $eRow = $eSt->fetch(PDO::FETCH_ASSOC);
            if (!$eRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Event venue checkpoint not found.']);
                exit;
            }
            $storedCpId = (string) $eRow['id'];
            $cpName = (string) ($eRow['title'] ?: 'Event Venue');
            $cpLat = $eRow['lat'] !== null ? (float) $eRow['lat'] : null;
            $cpLng = $eRow['lng'] !== null ? (float) $eRow['lng'] : null;
            $geoRadius = (int) ($eRow['geofence_radius_m'] ?? 200);
        } elseif ($cpType === 'main_office') {
            $storedCpId = '1';
            $cpName = 'Main Office HQ';
        } else {
            $wSt = $pdo->prepare("SELECT `id`, `name`, `lat`, `lng`, `geofence_radius_m` FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $wSt->execute([(int) $cpIdRaw]);
            $wRow = $wSt->fetch(PDO::FETCH_ASSOC);
            if (!$wRow) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Warehouse gate not found.']);
                exit;
            }
            $storedCpId = (string) ((int) $wRow['id']);
            $cpName = (string) ($wRow['name'] ?: 'Warehouse Gate');
            $cpLat = $wRow['lat'] !== null ? (float) $wRow['lat'] : null;
            $cpLng = $wRow['lng'] !== null ? (float) $wRow['lng'] : null;
            $geoRadius = (int) ($wRow['geofence_radius_m'] ?? 200);
        }

        try {
            $pdo->exec("DELETE FROM `venue_qr_challenges` WHERE `expires_at` < DATE_SUB(NOW(), INTERVAL 2 MINUTE)");
        } catch (Throwable $e) {}

        $rawChallenge = bin2hex(random_bytes(16));
        $tokHash = hash('sha256', $rawChallenge);
        $validTtl = 45; // Rotates on screen every 20s; valid 45s so mobile phone open + GPS permission completes cleanly
        $expSql = date('Y-m-d H:i:s', time() + $validTtl);

        $insCh = $pdo->prepare("
            INSERT INTO `venue_qr_challenges` (`token_hash`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `issued_by_id`, `expires_at`)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $insCh->execute([$tokHash, $cpType, $storedCpId, $cpName, $issuedById, $expSql]);

        echo json_encode([
            'ok' => true,
            'token' => $rawChallenge,
            'checkin_url' => 'venue-checkin.php?c=' . $rawChallenge,
            'checkpoint_type' => $cpType,
            'checkpoint_id' => $storedCpId,
            'checkpoint_name' => $cpName,
            'geofence_radius_m' => $geoRadius,
            'has_geofence' => ($cpLat !== null && $cpLng !== null),
            'ttl_seconds' => $validTtl,
            'rotate_seconds' => 20,
            'expires_at' => $expSql,
            'csrf_token' => getSessionCsrfToken(),
        ]);
        exit;
    }

    if ($action === 'get_venue_checkin_info') {
        $rawTok = trim((string) ($_GET['c'] ?? $_GET['token'] ?? $_POST['token'] ?? $jsonBody['token'] ?? ''));
        if ($rawTok === '' || !preg_match('/^[a-f0-9]{16,64}$/i', $rawTok)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid or missing rotating Gate QR token.']);
            exit;
        }
        $tokHash = hash('sha256', $rawTok);
        $st = $pdo->prepare("SELECT * FROM `venue_qr_challenges` WHERE `token_hash` = ? LIMIT 1");
        $st->execute([$tokHash]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Venue Check-In QR not found or expired. Rescan the live gate screen.']);
            exit;
        }
        $secondsLeft = max(0, (strtotime((string) $row['expires_at']) ?: 0) - time());

        $cpLat = null;
        $cpLng = null;
        $geoRadius = 200;
        if ($row['checkpoint_type'] === 'event_venue') {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `geofence_radius_m` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
            $cSt->execute([(string) $row['checkpoint_id'], (string) $row['checkpoint_id']]);
            if ($cr = $cSt->fetch(PDO::FETCH_ASSOC)) {
                $cpLat = $cr['lat'] !== null ? (float) $cr['lat'] : null;
                $cpLng = $cr['lng'] !== null ? (float) $cr['lng'] : null;
                $geoRadius = (int) ($cr['geofence_radius_m'] ?? 200);
            }
        } elseif ($row['checkpoint_type'] === 'stock_warehouse') {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `geofence_radius_m` FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $cSt->execute([(int) $row['checkpoint_id']]);
            if ($cr = $cSt->fetch(PDO::FETCH_ASSOC)) {
                $cpLat = $cr['lat'] !== null ? (float) $cr['lat'] : null;
                $cpLng = $cr['lng'] !== null ? (float) $cr['lng'] : null;
                $geoRadius = (int) ($cr['geofence_radius_m'] ?? 200);
            }
        }

        $sessionUser = !empty($_SESSION['auth_user_id']) ? getCallerUser($pdo) : null;
        $sessionUserSummary = null;
        if ($sessionUser) {
            $suId = (int) $sessionUser['id'];
            $totpOn = false;
            try {
                $tSt = $pdo->prepare("SELECT `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
                $tSt->execute([$suId]);
                $totpOn = ((int) $tSt->fetchColumn() === 1);
            } catch (Throwable $e) {}
            $devCnt = 0;
            try {
                $dSt = $pdo->prepare("SELECT COUNT(*) FROM `user_trusted_devices` WHERE `user_id` = ? AND `is_active` = 1");
                $dSt->execute([$suId]);
                $devCnt = (int) $dSt->fetchColumn();
            } catch (Throwable $e) {}
            $sessionUserSummary = [
                'id' => $suId,
                'full_name' => (string) $sessionUser['full_name'],
                'username' => (string) $sessionUser['username'],
                'role' => (string) $sessionUser['role'],
                'department' => (string) ($sessionUser['department'] ?? ''),
                'checked_in' => isUserCurrentlyCheckedInDb($pdo, $suId),
                'totp_enabled' => $totpOn,
                'trusted_device_count' => $devCnt,
            ];
        }

        echo json_encode([
            'ok' => true,
            'expired' => $secondsLeft <= 0,
            'seconds_left' => $secondsLeft,
            'checkpoint_type' => (string) $row['checkpoint_type'],
            'checkpoint_id' => (string) $row['checkpoint_id'],
            'checkpoint_name' => (string) $row['checkpoint_name'],
            'geofence_radius_m' => $geoRadius,
            'has_geofence' => ($cpLat !== null && $cpLng !== null),
            'session_user' => $sessionUserSummary,
            'csrf_token' => getSessionCsrfToken(),
        ]);
        exit;
    }

    if ($action === 'redeem_venue_checkin_qr') {
        if (strtoupper((string) $method) !== 'POST') {
            http_response_code(405);
            echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
            exit;
        }
        $clientIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        $rateKey = 'venue_qr_' . $clientIp;
        $rateCheck = checkSecurityRateLimit($pdo, $rateKey, 12, 600);
        if (!$rateCheck['allowed']) {
            http_response_code(429);
            echo json_encode(['ok' => false, 'error' => $rateCheck['error']]);
            exit;
        }

        $rawTok = trim((string) ($_POST['token'] ?? $_POST['c'] ?? $jsonBody['token'] ?? $jsonBody['c'] ?? ''));
        $deviceToken = trim((string) ($_POST['device_token'] ?? $jsonBody['device_token'] ?? ($_COOKIE['ability_device_tok'] ?? '')));
        $deviceLabel = trim((string) ($_POST['device_label'] ?? $jsonBody['device_label'] ?? 'Mobile Browser'));
        $loginUsername = trim((string) ($_POST['username'] ?? $jsonBody['username'] ?? ''));
        $loginPassword = (string) ($_POST['password'] ?? $jsonBody['password'] ?? '');
        $latIn = $_POST['lat'] ?? $jsonBody['lat'] ?? null;
        $lngIn = $_POST['lng'] ?? $jsonBody['lng'] ?? null;
        $totpCode = trim((string) ($_POST['totp_code'] ?? $jsonBody['totp_code'] ?? ''));
        $rebindWithTotp = !empty($_POST['rebind_with_totp']) || !empty($jsonBody['rebind_with_totp']);
        $supervisorPin = trim((string) ($_POST['supervisor_pin'] ?? $jsonBody['supervisor_pin'] ?? ''));
        $scanMode = strtolower(trim((string) ($_POST['scan_mode'] ?? $jsonBody['scan_mode'] ?? 'auto')));
        if (!in_array($scanMode, ['auto', 'check_in', 'check_out'], true)) {
            $scanMode = 'auto';
        }

        if ($rawTok === '' || !preg_match('/^[a-f0-9]{16,64}$/i', $rawTok)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid rotating Venue QR token. Scan the live QR at the gate screen.']);
            exit;
        }

        $tokHash = hash('sha256', $rawTok);
        $chSt = $pdo->prepare("SELECT * FROM `venue_qr_challenges` WHERE `token_hash` = ? LIMIT 1");
        $chSt->execute([$tokHash]);
        $challenge = $chSt->fetch(PDO::FETCH_ASSOC);
        if (!$challenge) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Gate Check-In QR expired or missing. Point your camera at the current QR on the gate screen.']);
            exit;
        }
        if ((strtotime((string) $challenge['expires_at']) ?: 0) < time()) {
            http_response_code(410);
            echo json_encode(['ok' => false, 'error' => 'This 45s Gate QR snapshot has expired (anti-shadowing timeout). Scan the fresh QR currently displayed at the gate.']);
            exit;
        }

        // Authenticate target staff user (either active login session or submitted credentials)
        $targetUser = null;
        $sessionUid = (int) ($_SESSION['auth_user_id'] ?? 0);
        if ($loginUsername !== '' && $loginPassword !== '') {
            $uSt = $pdo->prepare("SELECT * FROM `users` WHERE (LOWER(`username`) = LOWER(?) OR LOWER(`email`) = LOWER(?)) AND `is_active` = 1 LIMIT 1");
            $uSt->execute([$loginUsername, $loginUsername]);
            $cand = $uSt->fetch(PDO::FETCH_ASSOC);
            if (!$cand || !verifyUserPasswordRow($cand, $loginPassword)) {
                recordFailedRateLimit($pdo, $rateKey, 12, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Incorrect username or password.']);
                exit;
            }
            $targetUser = $cand;
        } elseif ($sessionUid > 0) {
            $targetUser = getCallerUser($pdo);
            if (!$targetUser || (int) ($targetUser['is_active'] ?? 1) === 0) {
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Signed-in account is inactive.']);
                exit;
            }
        } else {
            http_response_code(401);
            echo json_encode(['ok' => false, 'auth_required' => true, 'error' => 'Sign in with your Ability staff username and password to verify your identity.']);
            exit;
        }
        $targetUid = (int) $targetUser['id'];

        // Check TOTP if user has 2FA enrolled
        $tSt = $pdo->prepare("SELECT `secret_base32`, `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $tSt->execute([$targetUid]);
        $totpRow = $tSt->fetch(PDO::FETCH_ASSOC);
        $totpEnabled = ($totpRow && (int) $totpRow['is_enabled'] === 1);
        if ($totpEnabled) {
            if ($totpCode === '' || !verifyTotpCode((string) $totpRow['secret_base32'], $totpCode, 1)) {
                recordFailedRateLimit($pdo, $rateKey, 12, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'totp_required' => true, 'error' => 'Valid 6-digit Authenticator (TOTP) code is required for your account.']);
                exit;
            }
        }

        // Physical Device Lock verification (or TOTP self-rebind if previously checked)
        $devCheck = verifyOrBindTrustedDevice($pdo, $targetUid, $deviceToken, $deviceLabel, true);
        if (!$devCheck['ok']) {
            if (!empty($devCheck['device_mismatch']) && $rebindWithTotp && $totpEnabled) {
                // TOTP already verified above -> revoke old device(s) and bind this one safely
                $tokDeviceHash = hash('sha256', trim($deviceToken));
                $otherDev = $pdo->prepare("SELECT `user_id` FROM `user_trusted_devices` WHERE `device_token_hash` = ? AND `is_active` = 1 AND `user_id` != ? LIMIT 1");
                $otherDev->execute([$tokDeviceHash, $targetUid]);
                if ($otherDev->fetchColumn()) {
                    http_response_code(403);
                    echo json_encode(['ok' => false, 'error' => 'This phone is currently bound to another staff member and cannot be rebound without Admin reset.']);
                    exit;
                }
                $pdo->prepare("UPDATE `user_trusted_devices` SET `is_active` = 0, `revoked_by_id` = ?, `revoked_at` = NOW() WHERE `user_id` = ? AND `is_active` = 1")
                    ->execute([$targetUid, $targetUid]);
                $devCheck = verifyOrBindTrustedDevice($pdo, $targetUid, $deviceToken, $deviceLabel, true);
            }
        }
        if (!$devCheck['ok']) {
            http_response_code(403);
            echo json_encode([
                'ok' => false,
                'device_mismatch' => !empty($devCheck['device_mismatch']),
                'totp_enabled' => $totpEnabled,
                'error' => $devCheck['error'],
            ]);
            exit;
        }

        // Lookup checkpoint lat/lng/geofence_radius_m/pin
        $cpType = (string) $challenge['checkpoint_type'];
        $cpIdStr = (string) $challenge['checkpoint_id'];
        $cpLat = null;
        $cpLng = null;
        $geoRadius = 200;
        $expectedPin = '';
        if ($cpType === 'event_venue') {
            $cSt = $pdo->prepare("SELECT `id`, `lat`, `lng`, `geofence_radius_m`, `terminal_pin` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
            $cSt->execute([$cpIdStr, $cpIdStr]);
            if ($cr = $cSt->fetch(PDO::FETCH_ASSOC)) {
                $cpLat = $cr['lat'] !== null ? (float) $cr['lat'] : null;
                $cpLng = $cr['lng'] !== null ? (float) $cr['lng'] : null;
                $geoRadius = (int) ($cr['geofence_radius_m'] ?? 200);
                $expectedPin = trim((string) ($cr['terminal_pin'] ?? ''));
            }
        } elseif ($cpType === 'stock_warehouse') {
            $cSt = $pdo->prepare("SELECT * FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $cSt->execute([(int) $cpIdStr]);
            if ($cr = $cSt->fetch(PDO::FETCH_ASSOC)) {
                $cpLat = $cr['lat'] !== null ? (float) $cr['lat'] : null;
                $cpLng = $cr['lng'] !== null ? (float) $cr['lng'] : null;
                $geoRadius = (int) ($cr['geofence_radius_m'] ?? 200);
                $expectedPin = resolveWarehouseTerminalPin($cr);
            }
        }

        $hasGps = ($latIn !== null && $latIn !== '' && $lngIn !== null && $lngIn !== '' && is_numeric($latIn) && is_numeric($lngIn));
        $distanceM = null;
        if ($hasGps && $cpLat !== null && $cpLng !== null) {
            $distanceM = (int) round(calculateHaversineMeters($cpLat, $cpLng, (float) $latIn, (float) $lngIn));
        }

        $overrideUsed = false;
        if ($supervisorPin !== '') {
            if ($expectedPin === '' || !verifyTerminalPinSecret($supervisorPin, $expectedPin)) {
                recordFailedRateLimit($pdo, $rateKey, 12, 600, 60);
                http_response_code(401);
                echo json_encode(['ok' => false, 'error' => 'Incorrect Supervisor Override PIN for this gate.']);
                exit;
            }
            $overrideUsed = true;
        } elseif ($cpLat !== null && $cpLng !== null) {
            if (!$hasGps) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => "GPS permission is required to confirm you are within {$geoRadius}m of {$challenge['checkpoint_name']}, or enter Gate Override PIN."]);
                exit;
            }
            if ($distanceM > $geoRadius) {
                recordFailedRateLimit($pdo, $rateKey, 12, 600, 60);
                http_response_code(403);
                echo json_encode(['ok' => false, 'distance_m' => $distanceM, 'error' => "Geo-Fence blocked ({$distanceM}m away from {$challenge['checkpoint_name']}, max {$geoRadius}m). You must be physically at the gate."]);
                exit;
            }
        }

        // Single-use per user on this rotating Gate QR challenge
        if (!consumeQrNonce($pdo, $tokHash, $targetUid, 'venue', $cpType, $cpIdStr, 180)) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'This Gate QR snapshot was already redeemed for your account. Wait 20s for the next rotating QR if checking out.']);
            exit;
        }

        $numericCpId = is_numeric($cpIdStr) ? (int) $cpIdStr : crc32($cpIdStr);
        $fullPayload = buildFullPayload($pdo, $activeDb, $cpType, $numericCpId);
        $activeCp = $fullPayload['activeCheckpoint'];
        $targetMember = findCrewMemberByScanInput($fullPayload['crew'], (string) $targetUid);
        if (!$targetMember) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Staff profile not active in crew roster.']);
            exit;
        }

        $scanResult = executeGateScan(
            $pdo,
            $activeDb,
            $activeCp,
            $targetMember,
            $scanMode,
            $targetUid,
            time(),
            false,
            [
                'checkin_method' => $overrideUsed ? 'supervisor_override' : 'dynamic_gate_qr',
                'verified_lat' => $hasGps ? (float) $latIn : null,
                'verified_lng' => $hasGps ? (float) $lngIn : null,
                'distance_m' => $distanceM,
                'device_id' => (int) ($devCheck['device_id'] ?? 0) ?: null,
            ]
        );
        unset($scanResult['bootstrap']);
        clearSecurityRateLimit($pdo, $rateKey);

        if ($sessionUid <= 0 && !empty($scanResult['allowed'])) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                @session_regenerate_id(true);
            }
            $_SESSION['auth_user_id'] = $targetUid;
            $_SESSION['auth_user_role'] = strtolower((string) ($targetUser['role'] ?? 'user'));
        }

        $scanResult['distance_m'] = $distanceM;
        $scanResult['newly_bound_device'] = !empty($devCheck['newly_bound']);
        $scanResult['device_id'] = (int) ($devCheck['device_id'] ?? 0) ?: null;
        $scanResult['checkpoint_name'] = (string) $challenge['checkpoint_name'];
        echo json_encode($scanResult);
        exit;
    }

    if ($action === 'rebind_trusted_device_totp') {
        $caller = requireAuthorizedCaller($pdo, [], 'Sign in required to rebind your trusted device.');
        $uid = (int) $caller['id'];
        $deviceToken = trim((string) ($_POST['device_token'] ?? $jsonBody['device_token'] ?? ($_COOKIE['ability_device_tok'] ?? '')));
        $deviceLabel = trim((string) ($_POST['device_label'] ?? $jsonBody['device_label'] ?? 'Verified Browser / Phone'));
        $totpCode = trim((string) ($_POST['totp_code'] ?? $jsonBody['totp_code'] ?? ''));

        if (strlen($deviceToken) < 16) {
            echo json_encode(['ok' => false, 'error' => 'Missing device identity token.']);
            exit;
        }
        $tSt = $pdo->prepare("SELECT `secret_base32`, `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
        $tSt->execute([$uid]);
        $totpRow = $tSt->fetch(PDO::FETCH_ASSOC);
        if (!$totpRow || (int) $totpRow['is_enabled'] !== 1) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Authenticator (TOTP) is not enabled on your account. Ask an Admin or Site Manager to reset your device lock instead.']);
            exit;
        }
        if (!verifyTotpCode((string) $totpRow['secret_base32'], $totpCode, 1)) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Invalid or expired 6-digit Authenticator (TOTP) code.']);
            exit;
        }

        $tokHash = hash('sha256', $deviceToken);
        $otherSt = $pdo->prepare("SELECT `user_id` FROM `user_trusted_devices` WHERE `device_token_hash` = ? AND `is_active` = 1 AND `user_id` != ? LIMIT 1");
        $otherSt->execute([$tokHash, $uid]);
        if ($otherSt->fetchColumn()) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'This device is already bound to a different user. Admin reset required.']);
            exit;
        }

        $pdo->prepare("UPDATE `user_trusted_devices` SET `is_active` = 0, `revoked_by_id` = ?, `revoked_at` = NOW() WHERE `user_id` = ? AND `is_active` = 1")
            ->execute([$uid, $uid]);
        $devRes = verifyOrBindTrustedDevice($pdo, $uid, $deviceToken, $deviceLabel, true);
        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => !empty($devRes['ok']), 'message' => !empty($devRes['ok']) ? 'Trusted device rebound via TOTP.' : ($devRes['error'] ?? 'Could not bind device.')]
        ));
        exit;
    }

    if ($action === 'reset_user_trusted_device') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('reset_user_trusted_device', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $targetUid = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        if ($targetUid <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Target user_id is required.']);
            exit;
        }
        $upd = $pdo->prepare("UPDATE `user_trusted_devices` SET `is_active` = 0, `revoked_by_id` = ?, `revoked_at` = NOW() WHERE `user_id` = ? AND `is_active` = 1");
        $upd->execute([(int) $caller['id'], $targetUid]);
        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'revoked_count' => $upd->rowCount(), 'message' => 'Trusted device lock reset. Next phone scan will bind the staff member\'s current device.']
        ));
        exit;
    }

    // -------------------------------------------------------------------------
    // MODULE B: Random Roll-Call (Check-In & Check-Out Reconciliation)
    // -------------------------------------------------------------------------
    if ($action === 'start_random_roll_call') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('start_random_roll_call', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $scopeCpType = trim((string) ($_POST['checkpoint_type'] ?? $jsonBody['checkpoint_type'] ?? 'all'));
        $scopeCpId = trim((string) ($_POST['checkpoint_id'] ?? $jsonBody['checkpoint_id'] ?? 'all'));
        if ($scopeCpType !== 'all' && $scopeCpId !== 'all') {
            $lockCheck = assertControllerCheckpointLock($pdo, $scopeCpType, $scopeCpId);
            if (!$lockCheck['ok']) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => $lockCheck['error']]);
                exit;
            }
        }

        $selMode = strtolower(trim((string) ($_POST['selection_mode'] ?? $jsonBody['selection_mode'] ?? 'random_count')));
        if (!in_array($selMode, ['random_count', 'random_percent'], true)) {
            $selMode = 'random_count';
        }
        $sampleVal = max(1, min(100, (int) ($_POST['sample_value'] ?? $jsonBody['sample_value'] ?? 5)));
        $deadlineMinutes = max(2, min(120, (int) ($_POST['deadline_minutes'] ?? $jsonBody['deadline_minutes'] ?? 10)));
        $reqGeoOrQr = isset($_POST['require_geo_or_qr']) || isset($jsonBody['require_geo_or_qr'])
            ? (((int) ($_POST['require_geo_or_qr'] ?? $jsonBody['require_geo_or_qr']) === 1) ? 1 : 0)
            : 1;
        $autoOutOnMiss = isset($_POST['auto_checkout_on_miss']) || isset($jsonBody['auto_checkout_on_miss'])
            ? (((int) ($_POST['auto_checkout_on_miss'] ?? $jsonBody['auto_checkout_on_miss']) === 1) ? 1 : 0)
            : 1;
        $deptFilter = trim((string) ($_POST['department_filter'] ?? $jsonBody['department_filter'] ?? ''));

        $payloadBefore = buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId);
        $alreadyPendingUids = [];
        try {
            $pRows = $pdo->query("
                SELECT e.`user_id`
                FROM `roll_call_entries` e
                INNER JOIN `roll_call_sessions` s ON s.`id` = e.`session_id`
                WHERE s.`status` = 'active' AND e.`status` = 'pending'
            ")->fetchAll(PDO::FETCH_COLUMN);
            $alreadyPendingUids = array_map('intval', $pRows);
        } catch (Throwable $e) {}

        $scopeCpName = 'All Checkpoints';
        $normScopeEventId = '';
        if ($scopeCpType !== 'all' && $scopeCpId !== 'all') {
            foreach (($payloadBefore['checkpoints']['all'] ?? []) as $cpItem) {
                if ((string) $cpItem['type'] === $scopeCpType && ((string) $cpItem['id'] === $scopeCpId || (string) ($cpItem['raw_id'] ?? '') === $scopeCpId)) {
                    $scopeCpName = (string) $cpItem['name'];
                    $normScopeEventId = (string) ($cpItem['id'] ?? $scopeCpId);
                    break;
                }
            }
        }

        $candidates = [];
        foreach (($payloadBefore['rollCallList'] ?? []) as $rc) {
            $rcUid = (int) ($rc['user_id'] ?? 0);
            if ($rcUid <= 0 || in_array($rcUid, $alreadyPendingUids, true)) {
                continue;
            }
            if ($scopeCpType !== 'all' && $scopeCpId !== 'all') {
                $rcCpType = (string) ($rc['checkpoint_type'] ?? '');
                $rcCpId = (string) ($rc['checkpoint_id'] ?? '');
                if ($rcCpType !== $scopeCpType || ($rcCpId !== $scopeCpId && $rcCpId !== $normScopeEventId && (string) ((int) $rcCpId) !== (string) ((int) $scopeCpId))) {
                    continue;
                }
            }
            if ($deptFilter !== '' && strcasecmp((string) ($rc['department'] ?? ''), $deptFilter) !== 0) {
                continue;
            }
            $lastVerTs = !empty($rc['last_presence_verified_at']) ? (strtotime((string) $rc['last_presence_verified_at']) ?: time()) : (time() - 7200);
            $hoursSince = max(0.0, (time() - $lastVerTs) / 3600.0);
            $weight = max(1, min(20, 1 + (int) floor($hoursSince * 3)));
            $candidates[] = ['row' => $rc, 'weight' => $weight];
        }

        if (empty($candidates)) {
            echo json_encode(['ok' => false, 'error' => 'No eligible checked-in personnel found for this Roll-Call scope (or they already have an active challenge).']);
            exit;
        }

        $desiredCount = ($selMode === 'random_percent')
            ? max(1, (int) ceil(count($candidates) * ($sampleVal / 100.0)))
            : max(1, min(count($candidates), $sampleVal));
        $desiredCount = min($desiredCount, count($candidates));

        // Weighted random sampling without replacement using CSPRNG random_int()
        $selected = [];
        $pool = $candidates;
        while (count($selected) < $desiredCount && !empty($pool)) {
            $totalWeight = 0;
            foreach ($pool as $item) {
                $totalWeight += $item['weight'];
            }
            $pick = random_int(1, max(1, $totalWeight));
            $running = 0;
            $pickedIdx = 0;
            foreach ($pool as $idx => $item) {
                $running += $item['weight'];
                if ($pick <= $running) {
                    $pickedIdx = $idx;
                    break;
                }
            }
            $selected[] = $pool[$pickedIdx]['row'];
            array_splice($pool, $pickedIdx, 1);
        }

        $deadlineAt = date('Y-m-d H:i:s', time() + ($deadlineMinutes * 60));
        $insSess = $pdo->prepare("
            INSERT INTO `roll_call_sessions` (`checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `triggered_by_id`, `selection_mode`, `sample_value`, `require_geo_or_qr`, `auto_checkout_on_miss`, `deadline_at`, `status`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')
        ");
        $insSess->execute([
            $scopeCpType,
            $scopeCpId,
            $scopeCpName,
            (int) $caller['id'],
            $selMode,
            $sampleVal,
            $reqGeoOrQr,
            $autoOutOnMiss,
            $deadlineAt,
        ]);
        $sessionId = (int) $pdo->lastInsertId();

        $insEntry = $pdo->prepare("
            INSERT INTO `roll_call_entries` (`session_id`, `user_id`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `status`)
            VALUES (?, ?, ?, ?, ?, 'pending')
        ");
        foreach ($selected as $sel) {
            $insEntry->execute([
                $sessionId,
                (int) $sel['user_id'],
                (string) ($sel['checkpoint_type'] ?? 'event_venue'),
                (string) ($sel['checkpoint_id'] ?? '1'),
                (string) ($sel['checkpoint_name'] ?: $scopeCpName),
            ]);
        }

        if ($scopeCpType === 'event_venue' && $scopeCpId !== 'all') {
            logEventDispatchAction(
                $pdo,
                $scopeCpId,
                (int) $caller['id'],
                (string) ($caller['role'] ?? 'supervisor'),
                'roll_call_started',
                "Started Random Roll-Call #{$sessionId} for " . count($selected) . " crew ({$deadlineMinutes}m window)",
                ['session_id' => $sessionId, 'selected_count' => count($selected)]
            );
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'session_id' => $sessionId,
                'selected_count' => count($selected),
                'deadline_at' => $deadlineAt,
                'message' => 'Random Roll-Call #' . $sessionId . ' dispatched to ' . count($selected) . ' checked-in crew member(s) (' . $deadlineMinutes . ' min window).',
            ]
        ));
        exit;
    }

    if ($action === 'respond_roll_call') {
        $caller = requireAuthorizedCaller($pdo, [], 'Sign in required to answer your Roll-Call verification.');
        $uid = (int) $caller['id'];
        $entryId = (int) ($_POST['entry_id'] ?? $jsonBody['entry_id'] ?? 0);
        $deviceToken = trim((string) ($_POST['device_token'] ?? $jsonBody['device_token'] ?? ($_COOKIE['ability_device_tok'] ?? '')));
        $deviceLabel = trim((string) ($_POST['device_label'] ?? $jsonBody['device_label'] ?? 'Mobile Browser'));
        $venueQrTok = trim((string) ($_POST['venue_qr_token'] ?? $jsonBody['venue_qr_token'] ?? ''));
        $latIn = $_POST['lat'] ?? $jsonBody['lat'] ?? null;
        $lngIn = $_POST['lng'] ?? $jsonBody['lng'] ?? null;

        processExpiredRollCallSessions($pdo);

        if ($entryId > 0) {
            $eSt = $pdo->prepare("SELECT e.*, s.`require_geo_or_qr`, s.`deadline_at`, s.`status` AS `sess_status` FROM `roll_call_entries` e INNER JOIN `roll_call_sessions` s ON s.`id` = e.`session_id` WHERE e.`id` = ? AND e.`user_id` = ? LIMIT 1");
            $eSt->execute([$entryId, $uid]);
        } else {
            $eSt = $pdo->prepare("SELECT e.*, s.`require_geo_or_qr`, s.`deadline_at`, s.`status` AS `sess_status` FROM `roll_call_entries` e INNER JOIN `roll_call_sessions` s ON s.`id` = e.`session_id` WHERE e.`user_id` = ? AND e.`status` = 'pending' AND s.`status` = 'active' ORDER BY e.`id` DESC LIMIT 1");
            $eSt->execute([$uid]);
        }
        $entry = $eSt->fetch(PDO::FETCH_ASSOC);
        if (!$entry) {
            echo json_encode(['ok' => false, 'error' => 'No active pending Roll-Call ping found for your account.']);
            exit;
        }
        if (strtolower((string) $entry['sess_status']) !== 'active' || strtolower((string) $entry['status']) !== 'pending') {
            echo json_encode(['ok' => false, 'error' => 'This Roll-Call challenge has already been closed or resolved.']);
            exit;
        }

        // Device lock check
        $devCheck = verifyOrBindTrustedDevice($pdo, $uid, $deviceToken, $deviceLabel, true);
        if (!$devCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'device_mismatch' => !empty($devCheck['device_mismatch']), 'error' => $devCheck['error']]);
            exit;
        }

        $cpType = (string) ($entry['checkpoint_type'] ?? 'event_venue');
        $cpIdStr = (string) ($entry['checkpoint_id'] ?? '1');
        $cpName = (string) ($entry['checkpoint_name'] ?? 'Site Checkpoint');
        $reqProof = ((int) ($entry['require_geo_or_qr'] ?? 1) === 1);

        $cpLat = null;
        $cpLng = null;
        $geoRadius = 200;
        if ($cpType === 'event_venue') {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `geofence_radius_m` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
            $cSt->execute([$cpIdStr, $cpIdStr]);
            if ($cr = $cSt->fetch(PDO::FETCH_ASSOC)) {
                $cpLat = $cr['lat'] !== null ? (float) $cr['lat'] : null;
                $cpLng = $cr['lng'] !== null ? (float) $cr['lng'] : null;
                $geoRadius = (int) ($cr['geofence_radius_m'] ?? 200);
            }
        } elseif ($cpType === 'stock_warehouse') {
            $cSt = $pdo->prepare("SELECT `lat`, `lng`, `geofence_radius_m` FROM `stock_locations` WHERE `id` = ? LIMIT 1");
            $cSt->execute([(int) $cpIdStr]);
            if ($cr = $cSt->fetch(PDO::FETCH_ASSOC)) {
                $cpLat = $cr['lat'] !== null ? (float) $cr['lat'] : null;
                $cpLng = $cr['lng'] !== null ? (float) $cr['lng'] : null;
                $geoRadius = (int) ($cr['geofence_radius_m'] ?? 200);
            }
        }

        $hasGps = ($latIn !== null && $latIn !== '' && $lngIn !== null && $lngIn !== '' && is_numeric($latIn) && is_numeric($lngIn));
        $distanceM = ($hasGps && $cpLat !== null && $cpLng !== null)
            ? (int) round(calculateHaversineMeters($cpLat, $cpLng, (float) $latIn, (float) $lngIn))
            : null;

        $verMethod = 'self_geo_device';
        if ($venueQrTok !== '') {
            // Accept either raw challenge hash URL query or challenge token directly
            $extractedTok = $venueQrTok;
            if (preg_match('/[?&]c=([a-f0-9]{16,64})/i', $venueQrTok, $m)) {
                $extractedTok = $m[1];
            }
            $chHash = hash('sha256', trim($extractedTok));
            $vSt = $pdo->prepare("SELECT * FROM `venue_qr_challenges` WHERE `token_hash` = ? AND `expires_at` >= NOW() LIMIT 1");
            $vSt->execute([$chHash]);
            $chRow = $vSt->fetch(PDO::FETCH_ASSOC);
            if (!$chRow) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Scanned Gate QR token is expired or invalid. Scan the live gate QR screen.']);
                exit;
            }
            $verMethod = 'venue_qr';
            $cpType = (string) $chRow['checkpoint_type'];
            $cpIdStr = (string) $chRow['checkpoint_id'];
            $cpName = (string) $chRow['checkpoint_name'];
        } elseif ($reqProof) {
            if ($cpLat !== null && $cpLng !== null) {
                if (!$hasGps) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => "Enable GPS location to prove you are within {$geoRadius}m of {$cpName}, or show your Digital Pass QR to the gate supervisor."]);
                    exit;
                }
                if ($distanceM > $geoRadius) {
                    http_response_code(403);
                    echo json_encode(['ok' => false, 'distance_m' => $distanceM, 'error' => "Outside premise geo-fence ({$distanceM}m from {$cpName}, max {$geoRadius}m). Return on-site or check out."]);
                    exit;
                }
            }
        }

        $pdo->prepare("
            UPDATE `roll_call_entries`
            SET `status` = 'present', `verification_method` = ?, `verified_by_id` = ?, `verified_lat` = ?, `verified_lng` = ?, `distance_m` = ?, `verified_at` = NOW(), `notes` = ?
            WHERE `id` = ?
        ")->execute([
            $verMethod,
            $uid,
            $hasGps ? (float) $latIn : null,
            $hasGps ? (float) $lngIn : null,
            $distanceM,
            ($distanceM !== null ? "Verified on-premise ({$distanceM}m via {$verMethod})" : "Verified on-premise via {$verMethod}"),
            (int) $entry['id'],
        ]);

        $bSt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
        $bSt->execute([$uid]);
        $bCode = (string) ($bSt->fetchColumn() ?: formatRewBadgeCode($uid, $caller['staff_code'] ?? null));
        $numCpId = is_numeric($cpIdStr) ? (int) $cpIdStr : crc32($cpIdStr);

        $pdo->prepare("
            INSERT INTO `attendance_logs`
              (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `verified_lat`, `verified_lng`, `distance_m`, `device_id`, `notes`, `scanned_at`)
            VALUES (?, ?, ?, ?, ?, 'access_verify', 'granted', NULL, 'on_time', ?, 'roll_call_verify', ?, ?, ?, ?, ?, NOW())
        ")->execute([
            $uid,
            $bCode,
            in_array($cpType, ['stock_warehouse', 'event_venue', 'main_office'], true) ? $cpType : 'event_venue',
            $numCpId,
            $cpName,
            $uid,
            $hasGps ? (float) $latIn : null,
            $hasGps ? (float) $lngIn : null,
            $distanceM,
            (int) ($devCheck['device_id'] ?? 0) ?: null,
            "Random Roll-Call #{$entry['session_id']} verified present" . ($distanceM !== null ? " ({$distanceM}m)" : ''),
        ]);

        // Auto-close session if no remaining pending/unaccounted entries
        $remSt = $pdo->prepare("SELECT COUNT(*) FROM `roll_call_entries` WHERE `session_id` = ? AND `status` IN ('pending', 'unaccounted')");
        $remSt->execute([(int) $entry['session_id']]);
        if ((int) $remSt->fetchColumn() === 0) {
            $pdo->prepare("UPDATE `roll_call_sessions` SET `status` = 'closed', `closed_at` = NOW() WHERE `id` = ?")
                ->execute([(int) $entry['session_id']]);
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'message' => "Presence verified at {$cpName}" . ($distanceM !== null ? " ({$distanceM}m)" : '') . '.']
        ));
        exit;
    }

    if ($action === 'resolve_roll_call_entry') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('resolve_roll_call_entry', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $entryId = (int) ($_POST['entry_id'] ?? $jsonBody['entry_id'] ?? 0);
        $decision = strtolower(trim((string) ($_POST['decision'] ?? $jsonBody['decision'] ?? 'present')));
        $passQrTok = trim((string) ($_POST['pass_qr_token'] ?? $jsonBody['pass_qr_token'] ?? ''));
        $notesIn = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? ''));
        if (!in_array($decision, ['present', 'absent', 'excused'], true) || $entryId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Valid entry_id and decision (present/absent/excused) are required.']);
            exit;
        }

        $eSt = $pdo->prepare("SELECT * FROM `roll_call_entries` WHERE `id` = ? LIMIT 1");
        $eSt->execute([$entryId]);
        $entry = $eSt->fetch(PDO::FETCH_ASSOC);
        if (!$entry) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Roll-Call entry not found.']);
            exit;
        }
        $targetUid = (int) $entry['user_id'];
        $sid = (int) $entry['session_id'];
        $cpType = in_array((string) $entry['checkpoint_type'], ['stock_warehouse', 'event_venue', 'main_office'], true)
            ? (string) $entry['checkpoint_type']
            : 'event_venue';
        $cpIdStr = (string) ($entry['checkpoint_id'] ?? '1');
        $numCpId = is_numeric($cpIdStr) ? (int) $cpIdStr : crc32($cpIdStr);
        $cpName = (string) ($entry['checkpoint_name'] ?? 'Site Checkpoint');

        $bSt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
        $bSt->execute([$targetUid]);
        $bCode = (string) ($bSt->fetchColumn() ?: formatRewBadgeCode($targetUid, null));

        $verMethod = 'supervisor_spot';
        if ($decision === 'present') {
            if ($passQrTok !== '') {
                $parsed = verifySignedDynamicPassToken($pdo, $passQrTok, 30);
                if (!$parsed || empty($parsed['valid']) || (int) $parsed['user_id'] !== $targetUid) {
                    echo json_encode(['ok' => false, 'error' => 'Scanned QR does not match this staff member\'s live 30s Pass QR.']);
                    exit;
                }
                if (!consumeQrNonce($pdo, (string) $parsed['nonce'], $targetUid, 'rollcall', $cpType, $cpIdStr, 120)) {
                    echo json_encode(['ok' => false, 'error' => 'Replay blocked: this 30s QR snapshot was already used. Ask the staff member for their fresh live pass.']);
                    exit;
                }
                $verMethod = 'supervisor_qr';
            }
            $pdo->prepare("UPDATE `roll_call_entries` SET `status` = 'present', `verification_method` = ?, `verified_by_id` = ?, `verified_at` = NOW(), `notes` = ? WHERE `id` = ?")
                ->execute([$verMethod, (int) $caller['id'], $notesIn ?: "Supervisor spot-verified via {$verMethod}", $entryId]);

            $pdo->prepare("
                INSERT INTO `attendance_logs`
                  (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                VALUES (?, ?, ?, ?, ?, 'access_verify', 'granted', NULL, 'on_time', ?, 'roll_call_verify', ?, NOW())
            ")->execute([$targetUid, $bCode, $cpType, $numCpId, $cpName, (int) $caller['id'], "Roll-Call #{$sid} verified on-site ({$verMethod})"]);

            if (!empty($entry['auto_checkout_log_id']) && !isUserCurrentlyCheckedInDb($pdo, $targetUid)) {
                $pdo->prepare("
                    INSERT INTO `attendance_logs`
                      (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                    VALUES (?, ?, ?, ?, ?, 'check_in', 'granted', NULL, 'rollcall_reinstated', ?, 'roll_call_restore', ?, NOW())
                ")->execute([$targetUid, $bCode, $cpType, $numCpId, $cpName, (int) $caller['id'], "Reinstated on-site after Roll-Call #{$sid} confirmation"]);
            }
        } elseif ($decision === 'absent') {
            $outLogId = $entry['auto_checkout_log_id'] ? (int) $entry['auto_checkout_log_id'] : null;
            if (isUserCurrentlyCheckedInDb($pdo, $targetUid)) {
                $insOut = $pdo->prepare("
                    INSERT INTO `attendance_logs`
                      (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                    VALUES (?, ?, ?, ?, ?, 'check_out', 'granted', NULL, 'rollcall_manual_out', ?, 'roll_call_manual_out', ?, NOW())
                ");
                $insOut->execute([$targetUid, $bCode, $cpType, $numCpId, $cpName, (int) $caller['id'], $notesIn ?: "Checked Out: Confirmed absent during Roll-Call #{$sid}"]);
                $outLogId = (int) $pdo->lastInsertId();
            }
            $pdo->prepare("UPDATE `roll_call_entries` SET `status` = 'absent', `verification_method` = 'supervisor_absent', `verified_by_id` = ?, `auto_checkout_log_id` = ?, `verified_at` = NOW(), `notes` = ? WHERE `id` = ?")
                ->execute([(int) $caller['id'], $outLogId, $notesIn ?: 'Marked absent off-premise & checked out', $entryId]);
        } else {
            // excused
            $pdo->prepare("UPDATE `roll_call_entries` SET `status` = 'excused', `verification_method` = 'supervisor_excused', `verified_by_id` = ?, `verified_at` = NOW(), `notes` = ? WHERE `id` = ?")
                ->execute([(int) $caller['id'], $notesIn ?: 'Excused by Supervisor', $entryId]);
            if (!empty($entry['auto_checkout_log_id']) && !isUserCurrentlyCheckedInDb($pdo, $targetUid)) {
                $pdo->prepare("
                    INSERT INTO `attendance_logs`
                      (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                    VALUES (?, ?, ?, ?, ?, 'check_in', 'granted', NULL, 'rollcall_excused_restore', ?, 'roll_call_restore', ?, NOW())
                ")->execute([$targetUid, $bCode, $cpType, $numCpId, $cpName, (int) $caller['id'], "Check-in restored: Roll-Call #{$sid} excused"]);
            }
        }

        $remSt = $pdo->prepare("SELECT COUNT(*) FROM `roll_call_entries` WHERE `session_id` = ? AND `status` IN ('pending', 'unaccounted')");
        $remSt->execute([$sid]);
        if ((int) $remSt->fetchColumn() === 0) {
            $pdo->prepare("UPDATE `roll_call_sessions` SET `status` = 'closed', `closed_at` = NOW() WHERE `id` = ?")->execute([$sid]);
        }

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'message' => 'Roll-Call entry updated (' . strtoupper($decision) . ').']
        ));
        exit;
    }

    if ($action === 'close_roll_call_session') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('resolve_roll_call_entry', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $sid = (int) ($_POST['session_id'] ?? $jsonBody['session_id'] ?? 0);
        $autoOutRemaining = !empty($_POST['auto_checkout_remaining']) || !empty($jsonBody['auto_checkout_remaining']);
        if ($sid <= 0) {
            echo json_encode(['ok' => false, 'error' => 'session_id is required.']);
            exit;
        }
        $pendingSt = $pdo->prepare("SELECT * FROM `roll_call_entries` WHERE `session_id` = ? AND `status` IN ('pending', 'unaccounted')");
        $pendingSt->execute([$sid]);
        foreach ($pendingSt->fetchAll(PDO::FETCH_ASSOC) as $ent) {
            $uid = (int) $ent['user_id'];
            $eid = (int) $ent['id'];
            $cpType = in_array((string) $ent['checkpoint_type'], ['stock_warehouse', 'event_venue', 'main_office'], true) ? (string) $ent['checkpoint_type'] : 'event_venue';
            $numCpId = is_numeric((string) $ent['checkpoint_id']) ? (int) $ent['checkpoint_id'] : crc32((string) $ent['checkpoint_id']);
            $cpName = (string) ($ent['checkpoint_name'] ?? 'Site Checkpoint');
            if ($autoOutRemaining && isUserCurrentlyCheckedInDb($pdo, $uid)) {
                $bSt = $pdo->prepare("SELECT `badge_code` FROM `user_badges` WHERE `user_id` = ? LIMIT 1");
                $bSt->execute([$uid]);
                $bCode = (string) ($bSt->fetchColumn() ?: formatRewBadgeCode($uid, null));
                $insOut = $pdo->prepare("
                    INSERT INTO `attendance_logs`
                      (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`, `scan_action`, `access_status`, `denial_reason`, `punctuality_status`, `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
                    VALUES (?, ?, ?, ?, ?, 'check_out', 'granted', NULL, 'rollcall_auto_out', ?, 'roll_call_auto_out', ?, NOW())
                ");
                $insOut->execute([$uid, $bCode, $cpType, $numCpId, $cpName, (int) $caller['id'], "Checked Out when closing Roll-Call #{$sid}"]);
                $pdo->prepare("UPDATE `roll_call_entries` SET `status` = 'timed_out', `verification_method` = 'session_closed_out', `auto_checkout_log_id` = ?, `verified_by_id` = ?, `verified_at` = NOW(), `notes` = 'Auto checked out on session close' WHERE `id` = ?")
                    ->execute([(int) $pdo->lastInsertId(), (int) $caller['id'], $eid]);
            } else {
                $pdo->prepare("UPDATE `roll_call_entries` SET `status` = 'absent', `verification_method` = 'session_closed', `verified_by_id` = ?, `verified_at` = NOW(), `notes` = 'Marked absent when Roll-Call closed' WHERE `id` = ?")
                    ->execute([(int) $caller['id'], $eid]);
            }
        }
        $pdo->prepare("UPDATE `roll_call_sessions` SET `status` = 'closed', `closed_at` = NOW() WHERE `id` = ?")->execute([$sid]);
        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'message' => "Roll-Call #{$sid} closed."]
        ));
        exit;
    }

    // -------------------------------------------------------------------------
    // MODULE C/D: Event Requirements -> Support Staff Requests -> Tech Confirm
    // -------------------------------------------------------------------------
    if ($action === 'send_event_requirements') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('send_event_requirements', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $branchesIn = $_POST['branches'] ?? $jsonBody['branches'] ?? [];
        if (is_string($branchesIn)) {
            $branchesIn = json_decode($branchesIn, true) ?: [];
        }
        $reqNotes = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? ''));
        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }

        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event Venue not found.',
            'Permission denied: You can only send requirements for events assigned to you.'
        );
        $realId = (string) $evRow['id'];

        $cleanBranches = [];
        $summaryParts = [];
        foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation', 'Support Staff'] as $bk) {
            $cnt = max(0, min(99, (int) ($branchesIn[$bk] ?? 0)));
            $cleanBranches[$bk] = $cnt;
            if ($cnt > 0) {
                $summaryParts[] = "{$bk}:{$cnt}";
            }
        }
        $prevReqsDec = json_decode((string) ($evRow['requirements_json'] ?? ''), true);
        $prevSupportNotes = is_array($prevReqsDec) ? trim((string) ($prevReqsDec['support_notes'] ?? '')) : '';
        $supportNotesParam = array_key_exists('support_notes', $_POST) || array_key_exists('support_notes', $jsonBody)
            ? trim((string) ($_POST['support_notes'] ?? $jsonBody['support_notes'] ?? ''))
            : $prevSupportNotes;
        $reqObj = [
            'branches' => $cleanBranches,
            'notes' => $reqNotes,
            'support_notes' => $supportNotesParam,
            'sent_by_name' => (string) ($caller['full_name'] ?? 'PM / Coordinator'),
            'updated_at' => date('Y-m-d H:i:s'),
        ];

        $pdo->prepare("UPDATE `events` SET `requirements_json` = ?, `dispatch_status` = 'requirements_sent', `requirements_sent_by` = ?, `requirements_sent_at` = NOW() WHERE `id` = ?")
            ->execute([json_encode($reqObj), (int) $caller['id'], $realId]);
        recalculateEventDispatchStatus($pdo, $realId);

        $briefSummary = !empty($summaryParts) ? implode(', ', $summaryParts) : 'Technical brief updated';
        logEventDispatchAction(
            $pdo,
            $realId,
            (int) $caller['id'],
            (string) ($caller['role'] ?? 'project_manager'),
            'requirements_sent',
            "Sent branch requirements for {$evRow['title']} to Tech Lead ({$briefSummary})",
            $reqObj
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'message' => "Technical branch requirements sent to Tech Lead ({$evRow['tech_lead']})."]
        ));
        exit;
    }

    if ($action === 'request_support_staff') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('request_support_staff', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $rolesIn = $_POST['requested_roles'] ?? $jsonBody['requested_roles'] ?? [];
        if (is_string($rolesIn)) {
            $rolesIn = json_decode($rolesIn, true) ?: [];
        }
        $reqNotes = trim((string) ($_POST['notes'] ?? $jsonBody['notes'] ?? ''));
        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event Venue not found.',
            'Permission denied: You can only request support staff for events assigned to you.'
        );
        $realId = (string) $evRow['id'];

        $cleanRoles = [];
        $summaryParts = [];
        foreach ((array) $rolesIn as $rKey => $rCnt) {
            $kClean = trim((string) $rKey);
            $vInt = max(0, min(50, (int) $rCnt));
            if ($kClean !== '' && $vInt > 0) {
                $cleanRoles[$kClean] = $vInt;
                $summaryParts[] = "{$vInt}x {$kClean}";
            }
        }
        if (empty($cleanRoles)) {
            $cleanRoles = ['Support Crew' => 2];
            $summaryParts[] = '2x Support Crew';
        }

        $ins = $pdo->prepare("
            INSERT INTO `event_support_requests` (`event_id`, `requested_by_id`, `requested_roles_json`, `notes`, `status`)
            VALUES (?, ?, ?, ?, 'pending')
        ");
        $ins->execute([$realId, (int) $caller['id'], json_encode($cleanRoles), $reqNotes]);
        $reqId = (int) $pdo->lastInsertId();
        recalculateEventDispatchStatus($pdo, $realId);

        logEventDispatchAction(
            $pdo,
            $realId,
            (int) $caller['id'],
            (string) ($caller['role'] ?? 'project_manager'),
            'support_requested',
            "Requested Tier 4 Support Staff for {$evRow['title']}: " . implode(', ', $summaryParts),
            ['request_id' => $reqId, 'requested_roles' => $cleanRoles]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'request_id' => $reqId, 'message' => 'Support staff request submitted (' . implode(', ', $summaryParts) . ').']
        ));
        exit;
    }

    if ($action === 'fulfill_support_request') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('fulfill_support_request', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $reqId = (int) ($_POST['request_id'] ?? $jsonBody['request_id'] ?? 0);
        $uIdsRaw = $_POST['user_ids'] ?? $jsonBody['user_ids'] ?? [];
        if (is_string($uIdsRaw)) {
            $uIdsRaw = json_decode($uIdsRaw, true) ?: [];
        }
        $uIds = array_values(array_unique(array_filter(array_map('intval', (array) $uIdsRaw))));
        if ($reqId <= 0 || empty($uIds)) {
            echo json_encode(['ok' => false, 'error' => 'Select at least one Tier 4 Support Staff member to fulfill this request.']);
            exit;
        }

        $rSt = $pdo->prepare("SELECT * FROM `event_support_requests` WHERE `id` = ? LIMIT 1");
        $rSt->execute([$reqId]);
        $reqRow = $rSt->fetch(PDO::FETCH_ASSOC);
        if (!$reqRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Support staff request not found.']);
            exit;
        }
        $realEventId = (string) $reqRow['event_id'];

        $evSt = $pdo->prepare("SELECT * FROM `events` WHERE `id` = ? LIMIT 1");
        $evSt->execute([$realEventId]);
        $evRow = $evSt->fetch(PDO::FETCH_ASSOC);
        if (!$evRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Linked event venue no longer exists.']);
            exit;
        }

        $pdo->prepare("UPDATE `event_support_requests` SET `status` = 'fulfilled', `fulfilled_by_id` = ?, `assigned_user_ids_json` = ?, `fulfilled_at` = NOW() WHERE `id` = ?")
            ->execute([(int) $caller['id'], json_encode($uIds), $reqId]);

        $rosterArr = json_decode((string) ($evRow['assigned_roster_json'] ?? ''), true);
        if (!is_array($rosterArr)) {
            $rosterArr = [
                'project_manager' => (string) ($evRow['project_manager'] ?? ''),
                'event_coordinator' => (string) ($evRow['event_coordinator'] ?? ''),
                'tech_lead' => (string) ($evRow['tech_lead'] ?? ''),
                'departments' => ['Video' => [], 'Sound' => [], 'Lighting' => [], 'Electrical' => [], 'Rigging' => [], 'Interpretation' => []],
                'support_staff' => [],
            ];
        }
        $callerRoleFulfill = strtolower(trim((string) ($caller['role'] ?? '')));
        $autoConfirmSupport = in_array($callerRoleFulfill, ['security_manager', 'admin', 'administrator', 'manager'], true);

        $rosterArr['support_staff'] = array_values(array_unique(array_merge(array_map('intval', (array) ($rosterArr['support_staff'] ?? [])), $uIds)));
        if ($autoConfirmSupport && !empty($uIds)) {
            $fulfillName = trim((string) ($caller['full_name'] ?? '')) ?: trim((string) ($caller['username'] ?? 'Security Manager'));
            $rosterArr['support_roster_confirmed'] = true;
            $rosterArr['support_roster_confirmed_at'] = date('Y-m-d H:i:s');
            $rosterArr['support_roster_confirmed_by'] = (int) ($caller['id'] ?? 1);
            $rosterArr['support_roster_confirmed_by_name'] = $fulfillName;
        }
        $flatTechs = json_decode((string) ($evRow['assigned_technician'] ?? '[]'), true) ?: [];
        $flatTechs = array_values(array_unique(array_merge(array_map('intval', (array) $flatTechs), $uIds)));

        if ($autoConfirmSupport && ((int) ($evRow['security_manager_approved'] ?? 0) !== 1)) {
            $pdo->prepare("UPDATE `events` SET `assigned_technician` = ?, `assigned_roster_json` = ?, `security_manager_approved` = 1, `security_manager_approved_by` = ?, `security_manager_approved_at` = NOW() WHERE `id` = ?")
                ->execute([json_encode($flatTechs), json_encode($rosterArr), (int) $caller['id'], $realEventId]);
        } else {
            $pdo->prepare("UPDATE `events` SET `assigned_technician` = ?, `assigned_roster_json` = ? WHERE `id` = ?")
                ->execute([json_encode($flatTechs), json_encode($rosterArr), $realEventId]);
        }

        $uUpd = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = 'event_venue', `assigned_checkpoint_id` = ? WHERE `id` = ?");
        $ecaUpsert = $autoConfirmSupport
            ? $pdo->prepare("
                INSERT INTO `event_crew_assignments` (`event_id`, `user_id`, `branch_dept`, `role_slot`, `assigned_by_id`, `confirmation_status`, `decline_reason`, `responded_at`)
                VALUES (?, ?, 'Support Staff', 'Support Crew', ?, 'confirmed', NULL, NOW())
                ON DUPLICATE KEY UPDATE
                    `branch_dept` = IF(`branch_dept` = '' OR `branch_dept` = 'Support Staff', 'Support Staff', `branch_dept`),
                    `confirmation_status` = 'confirmed',
                    `decline_reason` = NULL,
                    `responded_at` = NOW()
            ")
            : $pdo->prepare("
                INSERT INTO `event_crew_assignments` (`event_id`, `user_id`, `branch_dept`, `role_slot`, `assigned_by_id`, `confirmation_status`)
                VALUES (?, ?, 'Support Staff', 'Support Crew', ?, 'pending')
                ON DUPLICATE KEY UPDATE `branch_dept` = IF(`branch_dept` = '', 'Support Staff', `branch_dept`)
            ");
        foreach ($uIds as $suid) {
            $uUpd->execute([$realEventId, $suid]);
            $ecaUpsert->execute([$realEventId, $suid, (int) $caller['id']]);
        }

        recalculateEventDispatchStatus($pdo, $realEventId);
        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) $caller['id'],
            (string) ($caller['role'] ?? 'stock_manager'),
            'support_fulfilled',
            "Assigned " . count($uIds) . " Tier 4 Support Staff member(s) to {$evRow['title']} (Request #{$reqId})",
            ['request_id' => $reqId, 'assigned_user_ids' => $uIds]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'message' => 'Support request #' . $reqId . ' fulfilled with ' . count($uIds) . ' support staff member(s).']
        ));
        exit;
    }

    if ($action === 'respond_event_assignment') {
        $caller = requireAuthorizedCaller($pdo, [], 'Sign in required to confirm your event assignment.');
        $uid = (int) $caller['id'];
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $decision = strtolower(trim((string) ($_POST['decision'] ?? $jsonBody['decision'] ?? 'confirmed')));
        $declineReason = trim((string) ($_POST['decline_reason'] ?? $jsonBody['decline_reason'] ?? ''));
        if (!in_array($decision, ['confirmed', 'declined'], true) || $evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'Valid event_id and decision (confirmed/declined) are required.']);
            exit;
        }

        $evChk = $pdo->prepare("SELECT `id`, `title` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
        $evChk->execute([$evIdIn, $evIdIn]);
        $evRow = $evChk->fetch(PDO::FETCH_ASSOC);
        $realEventId = $evRow ? (string) $evRow['id'] : $evIdIn;
        $evTitle = $evRow ? (string) $evRow['title'] : ('Event #' . $evIdIn);

        $asgChk = $pdo->prepare("SELECT * FROM `event_crew_assignments` WHERE `event_id` = ? AND `user_id` = ? LIMIT 1");
        $asgChk->execute([$realEventId, $uid]);
        $asgRow = $asgChk->fetch(PDO::FETCH_ASSOC);
        if (!$asgRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'You do not have an active assignment row for this event.']);
            exit;
        }

        $pdo->prepare("UPDATE `event_crew_assignments` SET `confirmation_status` = ?, `decline_reason` = ?, `responded_at` = NOW() WHERE `id` = ?")
            ->execute([$decision, $decision === 'declined' ? ($declineReason ?: 'Unavailable for event schedule') : null, (int) $asgRow['id']]);

        $newStatus = recalculateEventDispatchStatus($pdo, $realEventId);
        logEventDispatchAction(
            $pdo,
            $realEventId,
            $uid,
            (string) ($caller['role'] ?? 'technician'),
            $decision === 'confirmed' ? 'crew_confirmed' : 'crew_declined',
            "{$caller['full_name']} ({$asgRow['branch_dept']}) {$decision} dispatch for {$evTitle}" . ($decision === 'declined' && $declineReason !== '' ? ": {$declineReason}" : ''),
            ['branch_dept' => $asgRow['branch_dept'], 'decision' => $decision, 'dispatch_status' => $newStatus]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'decision' => $decision, 'dispatch_status' => $newStatus, 'message' => $decision === 'confirmed' ? "Assignment confirmed for {$evTitle}." : "Declined assignment for {$evTitle} — Tech Lead notified."]
        ));
        exit;
    }

    if ($action === 'approve_event_tech_lead') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('approve_event_tech_lead', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $noteIn = trim((string) ($_POST['note'] ?? $jsonBody['note'] ?? ''));
        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        $evChk = $pdo->prepare("SELECT `id`, `title`, `tech_lead`, `tech_lead_approved`, `is_active` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
        $evChk->execute([$evIdIn, $evIdIn]);
        $evRow = $evChk->fetch(PDO::FETCH_ASSOC);
        if (!$evRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Event not found.']);
            exit;
        }
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $isAdminApprover = in_array($callerRole, ['admin', 'administrator', 'manager'], true);
        if (((int) ($evRow['is_active'] ?? 1) === 0) && !$isAdminApprover) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'This event is currently disabled. Only an Administrator can re-enable or delete it.']);
            exit;
        }
        $assignedTl = trim((string) ($evRow['tech_lead'] ?? ''));
        $hasSpecificTl = ($assignedTl !== '' && strtolower($assignedTl) !== 'tech lead');
        $callerFull = trim((string) ($caller['full_name'] ?? ''));
        $callerUser = trim((string) ($caller['username'] ?? ''));
        if (!$isAdminApprover && $hasSpecificTl && strcasecmp($callerFull, $assignedTl) !== 0 && strcasecmp($callerUser, $assignedTl) !== 0) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => "Only the assigned Technical Lead ({$assignedTl}) or an Administrator can approve this request."]);
            exit;
        }
        $realEventId = (string) $evRow['id'];
        $evTitle = (string) ($evRow['title'] ?? ('Event #' . $realEventId));
        $approverName = $callerFull !== '' ? $callerFull : ($callerUser !== '' ? $callerUser : 'Technical Lead');
        $updTl = $hasSpecificTl ? $assignedTl : $approverName;

        $pdo->prepare("
            UPDATE `events`
            SET `tech_lead` = ?, `tech_lead_approved` = 1, `tech_lead_approved_by` = ?, `tech_lead_approved_at` = NOW(), `tech_lead_approval_note` = ?
            WHERE `id` = ?
        ")->execute([
            $updTl,
            (int) ($caller['id'] ?? 1),
            $noteIn !== '' ? substr($noteIn, 0, 255) : null,
            $realEventId,
        ]);

        $newStatus = recalculateEventDispatchStatus($pdo, $realEventId);
        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) ($caller['id'] ?? 1),
            (string) ($caller['role'] ?? 'tech_lead'),
            'tech_lead_approved',
            "Approved Tier 1 dispatch request for {$evTitle} ({$approverName}) — Tier 2 Tech Lead unlocked" . ($noteIn !== '' ? ": {$noteIn}" : ''),
            ['dispatch_status' => $newStatus, 'tech_lead_approved' => true]
        );

        echo json_encode([
            'ok' => true,
            'fast_dispatch_patch' => true,
            'event_id' => $realEventId,
            'dispatch_status' => $newStatus,
            'tech_lead_approved' => true,
            'event_patch' => [
                'tech_lead' => $updTl,
                'tech_lead_approved' => true,
                'tech_lead_approved_by' => (int) ($caller['id'] ?? 1),
                'tech_lead_approved_by_name' => $approverName,
                'tech_lead_approved_at' => date('Y-m-d H:i:s'),
                'tech_lead_approval_note' => $noteIn !== '' ? substr($noteIn, 0, 255) : '',
                'dispatch_status' => $newStatus,
            ],
            'message' => "Request approved by {$approverName} — Tier 2 · Tech Lead is now unlocked.",
        ]);
        exit;
    }

    if ($action === 'get_whatsapp_dispatch_links') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('get_whatsapp_dispatch_links', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_REQUEST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $trackIn = strtolower(trim((string) ($_REQUEST['track'] ?? $jsonBody['track'] ?? 'all')));
        if (!in_array($trackIn, ['all', 'tech', 'support'], true)) {
            $trackIn = 'all';
        }
        if ($evIdIn === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event not found.',
            'Permission denied: You can only generate WhatsApp dispatch links for events assigned to you.'
        );
        $realEvId = (string) $evRow['id'];
        $evTitle = trim((string) ($evRow['title'] ?? 'Production Event'));
        $evLocation = trim((string) ($evRow['location'] ?? 'Kigali Venue'));
        $startDate = trim((string) ($evRow['start_date'] ?: $evRow['date'] ?: date('Y-m-d')));
        $endDate = trim((string) ($evRow['end_date'] ?: $startDate));
        $callTime = substr(trim((string) ($evRow['call_time'] ?? '08:00')), 0, 5);
        $techLeadName = trim((string) ($evRow['tech_lead'] ?? ''));
        $secMgrName = trim((string) ($evRow['security_manager'] ?? ''));

        $reqArr = [];
        if (!empty($evRow['requirements_json'])) {
            $decReq = json_decode((string) $evRow['requirements_json'], true);
            if (is_array($decReq)) {
                $reqArr = $decReq;
            }
        }
        $techNotes = trim((string) ($reqArr['notes'] ?? ''));
        $supportNotes = trim((string) ($reqArr['support_notes'] ?? ''));

        $endTs = strtotime($endDate . ' 23:59:59') ?: time();
        $expiresTs = max(time() + (86400 * 3), $endTs + (86400 * 2));
        $fmtNiceDate = static function (string $d): string {
            $ts = strtotime($d);
            return $ts ? date('d M Y', $ts) : $d;
        };
        $dateLabel = ($endDate && $endDate !== $startDate)
            ? ($fmtNiceDate($startDate) . ' -> ' . $fmtNiceDate($endDate))
            : $fmtNiceDate($startDate);
        $baseUrl = buildAppPublicBaseUrl();

        $stAsg = $pdo->prepare("
            SELECT eca.user_id, eca.branch_dept, eca.role_slot, eca.confirmation_status,
                   u.full_name, u.username, u.phone, u.role, u.department
            FROM `event_crew_assignments` eca
            INNER JOIN `users` u ON u.id = eca.user_id
            WHERE eca.event_id = ?
            ORDER BY eca.branch_dept ASC, u.full_name ASC
        ");
        $stAsg->execute([$realEvId]);
        $asgRows = $stAsg->fetchAll(PDO::FETCH_ASSOC);

        $members = [];
        $groupedForBroadcast = [];
        foreach ($asgRows as $row) {
            $branch = trim((string) ($row['branch_dept'] ?? 'Technical'));
            $isSupport = (strcasecmp($branch, 'Support Staff') === 0);
            if ($trackIn === 'tech' && $isSupport) {
                continue;
            }
            if ($trackIn === 'support' && !$isSupport) {
                continue;
            }
            $uid = (int) $row['user_id'];
            $fullName = trim((string) ($row['full_name'] ?: $row['username'] ?: "Crew #{$uid}"));
            $rawPhone = trim((string) ($row['phone'] ?? ''));
            $waPhone = normalizeRwandaWhatsAppPhone($rawPhone);
            $status = strtolower(trim((string) ($row['confirmation_status'] ?? 'pending')));
            $leadDisplay = $isSupport ? ($secMgrName ?: 'Security Manager') : ($techLeadName ?: 'Technical Lead');
            $briefNote = $isSupport ? $supportNotes : $techNotes;

            $token = createDispatchConfirmToken($pdo, $realEvId, $uid, $expiresTs);
            $confirmUrl = "{$baseUrl}/confirm.php?t=" . rawurlencode($token);

            $lines = [
                "*REAV · CREW DISPATCH NOTICE*",
                "━━━━━━━━━━━━━━━━━━━━━━",
                "Hello *{$fullName}*,",
                "You have been scheduled for:",
                "",
                "*Event:* {$evTitle}",
                "*Venue:* {$evLocation}",
                "*Date:* {$dateLabel}",
                "*Call Time:* {$callTime} CAT",
                "*Department:* {$branch}",
                "*Lead:* {$leadDisplay}",
            ];
            if ($briefNote !== '') {
                $lines[] = "*Brief:* _{$briefNote}_";
            }
            $lines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $lines[] = "*Confirm your attendance (1 tap, no login):*";
            $lines[] = $confirmUrl;
            $lines[] = "";
            $lines[] = "_Powered by REAV App · Rwanda Events Operations_";
            $messageText = implode("\n", $lines);
            $waUrl = $waPhone !== '' ? ('https://wa.me/' . $waPhone . '?text=' . rawurlencode($messageText)) : '';

            $remLines = [
                "*REAV · ATTENDANCE REMINDER*",
                "━━━━━━━━━━━━━━━━━━━━━━",
                "Hi *{$fullName}*,",
                "Friendly reminder: we still need your confirmation for *{$evTitle}*.",
                "",
                "*Venue:* {$evLocation}",
                "*Date:* {$dateLabel}",
                "*Call Time:* {$callTime} CAT",
                "*Department:* {$branch}",
                "*Lead:* {$leadDisplay}",
                "━━━━━━━━━━━━━━━━━━━━━━",
                "*Please tap below to confirm now (1 tap):*",
                $confirmUrl,
                "",
                "_Powered by REAV App · Rwanda Events Operations_",
            ];
            $reminderMsgText = implode("\n", $remLines);
            $reminderWaUrl = $waPhone !== '' ? ('https://wa.me/' . $waPhone . '?text=' . rawurlencode($reminderMsgText)) : '';

            $memberObj = [
                'user_id' => $uid,
                'full_name' => $fullName,
                'phone' => $rawPhone,
                'wa_phone' => $waPhone,
                'branch_dept' => $branch,
                'is_support' => $isSupport,
                'confirmation_status' => $status,
                'confirm_url' => $confirmUrl,
                'message_text' => $messageText,
                'wa_url' => $waUrl,
                'reminder_message_text' => $reminderMsgText,
                'reminder_wa_url' => $reminderWaUrl,
            ];
            $members[] = $memberObj;

            $stTag = $status === 'confirmed' ? 'Confirmed' : ($status === 'declined' ? 'Declined' : 'Pending');
            $groupedForBroadcast[$branch][] = "  - {$fullName} ({$stTag})";
        }

        $unconfirmedMembers = array_values(array_filter($members, static fn(array $m): bool => ($m['confirmation_status'] ?? 'pending') === 'pending'));
        $remBcLines = [
            "*REAV · CONFIRMATION REMINDER*",
            "━━━━━━━━━━━━━━━━━━━━━━",
            "*Event:* {$evTitle}",
            "*Venue:* {$evLocation}",
            "*Date:* {$dateLabel}",
            "*Call Time:* {$callTime} CAT",
        ];
        if (!empty($unconfirmedMembers)) {
            $remBcLines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $remBcLines[] = "*Still Awaiting Confirmation (" . count($unconfirmedMembers) . "):*";
            foreach ($unconfirmedMembers as $um) {
                $remBcLines[] = "  - {$um['full_name']} ({$um['branch_dept']})";
            }
        }
        $remBcLines[] = "━━━━━━━━━━━━━━━━━━━━━━";
        $remBcLines[] = "_Please tap your personal REAV link to confirm attendance ASAP so gate clearance is locked in._";
        $reminderBroadcastText = implode("\n", $remBcLines);

        $t1hLines = [
            "*REAV · T-1 HOUR CHECK-IN ALERT*",
            "━━━━━━━━━━━━━━━━━━━━━━",
            "*Event:* {$evTitle}",
            "*Venue:* {$evLocation}",
            "*Call Time:* {$callTime} CAT (Gates Opening Soon)",
            "",
            "*Check-In Checklist:*",
            "  1. Arrive at least 15 mins before call time",
            "  2. Open your *30s REAV Digital Pass QR* on your phone",
            "  3. Check in at the *{$evLocation}* venue gate",
        ];
        if ($techLeadName !== '' && $trackIn !== 'support') {
            $t1hLines[] = "  4. Report to Tech Lead: *{$techLeadName}*";
        } elseif ($secMgrName !== '' && $trackIn === 'support') {
            $t1hLines[] = "  4. Report to Security Mgr: *{$secMgrName}*";
        }
        $t1hLines[] = "━━━━━━━━━━━━━━━━━━━━━━";
        $t1hLines[] = "_See you on site! · Powered by REAV App_";
        $t1hBroadcastText = implode("\n", $t1hLines);

        $trackHeading = $trackIn === 'tech' ? 'TECHNICAL CREW CALL SHEET' : ($trackIn === 'support' ? 'SUPPORT STAFF DEPLOYMENT SHEET' : 'EVENT CREW DISPATCH CALL SHEET');
        $bcLines = [
            "*REAV · {$trackHeading}*",
            "━━━━━━━━━━━━━━━━━━━━━━",
            "*Event:* {$evTitle}",
            "*Venue:* {$evLocation}",
            "*Date:* {$dateLabel}",
            "*Call Time:* {$callTime} CAT",
        ];
        if ($trackIn !== 'support' && $techLeadName !== '') {
            $bcLines[] = "*Tech Lead:* {$techLeadName}";
        }
        if ($trackIn !== 'tech' && $secMgrName !== '') {
            $bcLines[] = "*Security Mgr:* {$secMgrName}";
        }
        $bcNote = $trackIn === 'support' ? $supportNotes : ($techNotes ?: $supportNotes);
        if ($bcNote !== '') {
            $bcLines[] = "*Brief:* _{$bcNote}_";
        }
        if (!empty($groupedForBroadcast)) {
            $bcLines[] = "━━━━━━━━━━━━━━━━━━━━━━";
            $bcLines[] = "*Assigned Crew (" . count($members) . "):*";
            foreach ($groupedForBroadcast as $dept => $names) {
                $bcLines[] = "*{$dept}*";
                foreach ($names as $n) {
                    $bcLines[] = $n;
                }
            }
        }
        $bcLines[] = "━━━━━━━━━━━━━━━━━━━━━━";
        $bcLines[] = "_Please confirm via your individual REAV link before call time._";
        $groupBroadcastText = implode("\n", $bcLines);

        echo json_encode([
            'ok' => true,
            'event_id' => $realEvId,
            'event_title' => $evTitle,
            'track' => $trackIn,
            'expires_at' => date('Y-m-d H:i:s', $expiresTs),
            'member_count' => count($members),
            'unconfirmed_count' => count($unconfirmedMembers),
            'members' => $members,
            'unconfirmed_members' => $unconfirmedMembers,
            'group_broadcast_text' => $groupBroadcastText,
            'group_whatsapp_url' => 'https://wa.me/?text=' . rawurlencode($groupBroadcastText),
            'reminder_broadcast_text' => $reminderBroadcastText,
            't1h_broadcast_text' => $t1hBroadcastText,
        ]);
        exit;
    }

    if ($action === 'event_wrapup_report') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('event_wrapup_report', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_REQUEST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $formatIn = strtolower(trim((string) ($_REQUEST['format'] ?? 'json')));
        if ($evIdIn === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event not found.',
            'Permission denied: You can only view wrap-up reports for events assigned to you.',
            true
        );
        $realEvId = (string) $evRow['id'];
        $evTitle = trim((string) ($evRow['title'] ?? 'Event'));
        $evLocation = trim((string) ($evRow['location'] ?? ''));
        $startDate = trim((string) ($evRow['start_date'] ?: ($evRow['date'] ?: date('Y-m-d'))));
        $endDate = trim((string) ($evRow['end_date'] ?: $startDate));
        $callTime = substr(trim((string) ($evRow['call_time'] ?? '08:00')), 0, 5);
        $durationDays = max(1, (int) ($evRow['duration_days'] ?? 1));

        $rosterJson = [];
        if (!empty($evRow['assigned_roster_json'])) {
            $decR = json_decode((string) $evRow['assigned_roster_json'], true);
            if (is_array($decR)) {
                $rosterJson = $decR;
            }
        }
        $evTimer = (isset($rosterJson['event_timer']) && is_array($rosterJson['event_timer'])) ? $rosterJson['event_timer'] : [];
        $scheduledShiftMins = max(60, (int) ($evTimer['duration_minutes'] ?? 480));
        $timerElapsedSec = 0;
        if (!empty($evTimer)) {
            $baseSec = (int) ($evTimer['elapsed_seconds'] ?? 0);
            $tStatus = strtolower(trim((string) ($evTimer['status'] ?? '')));
            if ($tStatus === 'running' && !empty($evTimer['started_at'])) {
                $stTs = strtotime((string) $evTimer['started_at']);
                if ($stTs) {
                    $baseSec += max(0, time() - $stTs);
                }
            }
            $timerElapsedSec = $baseSec;
        }
        $timerOvertimeMins = ($evTimer && ($evTimer['mode'] ?? 'countdown') !== 'stopwatch' && $timerElapsedSec > ($scheduledShiftMins * 60))
            ? (int) round(($timerElapsedSec - ($scheduledShiftMins * 60)) / 60)
            : 0;

        // 1. Load assigned crew
        $stAsg = $pdo->prepare("
            SELECT eca.user_id, eca.branch_dept, eca.confirmation_status, eca.responded_at,
                   u.full_name, u.username, u.phone, u.role, u.department
            FROM `event_crew_assignments` eca
            INNER JOIN `users` u ON u.id = eca.user_id
            WHERE eca.event_id = ?
            ORDER BY eca.branch_dept ASC, u.full_name ASC
        ");
        $stAsg->execute([$realEvId]);
        $crewMap = [];
        foreach ($stAsg->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $uid = (int) $r['user_id'];
            $crewMap[$uid] = [
                'user_id' => $uid,
                'full_name' => trim((string) ($r['full_name'] ?: $r['username'] ?: "Staff #{$uid}")),
                'phone' => trim((string) ($r['phone'] ?? '')),
                'role' => trim((string) ($r['role'] ?? 'technician')),
                'branch_dept' => trim((string) ($r['branch_dept'] ?: ($r['department'] ?: 'Technical'))),
                'confirmation_status' => strtolower(trim((string) ($r['confirmation_status'] ?? 'pending'))),
                'is_assigned' => true,
                'logs' => [],
            ];
        }

        // 2. Load attendance logs for this event window (+/- 1 day buffer for load-in / overnight strike)
        $winStart = date('Y-m-d 00:00:00', strtotime($startDate . ' -1 day') ?: time());
        $winEnd = date('Y-m-d 23:59:59', strtotime($endDate . ' +1 day') ?: time());
        $evCrc = (string) sprintf('%u', crc32($realEvId));
        $stLogs = $pdo->prepare("
            SELECT al.user_id, al.scan_action, al.access_status, al.punctuality_status, al.scanned_at, al.checkpoint_name,
                   u.full_name, u.username, u.phone, u.role, u.department
            FROM `attendance_logs` al
            LEFT JOIN `users` u ON u.id = al.user_id
            WHERE al.access_status = 'granted'
              AND (
                  (al.checkpoint_type = 'event_venue' AND (CAST(al.checkpoint_id AS CHAR) = ? OR CAST(al.checkpoint_id AS CHAR) = ?))
                  OR (
                      al.scanned_at BETWEEN ? AND ?
                      AND (
                          LOWER(TRIM(COALESCE(al.checkpoint_name, ''))) = LOWER(?)
                          OR LOWER(TRIM(COALESCE(al.checkpoint_name, ''))) LIKE LOWER(?)
                      )
                  )
              )
            ORDER BY al.scanned_at ASC, al.id ASC
        ");
        $stLogs->execute([$realEvId, $evCrc, $winStart, $winEnd, $evTitle, $evTitle . ' — %']);
        foreach ($stLogs->fetchAll(PDO::FETCH_ASSOC) as $lg) {
            $uid = (int) ($lg['user_id'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            if (!isset($crewMap[$uid])) {
                $crewMap[$uid] = [
                    'user_id' => $uid,
                    'full_name' => trim((string) ($lg['full_name'] ?: $lg['username'] ?: "Staff #{$uid}")),
                    'phone' => trim((string) ($lg['phone'] ?? '')),
                    'role' => trim((string) ($lg['role'] ?? 'crew')),
                    'branch_dept' => trim((string) ($lg['department'] ?: 'Walk-In / Unscheduled')),
                    'confirmation_status' => 'walk_in',
                    'is_assigned' => false,
                    'logs' => [],
                ];
            }
            $crewMap[$uid]['logs'][] = $lg;
        }

        // 3. Pair check-in/check-out & compute hours, late minutes, overtime
        $callBaselineTs = strtotime($startDate . ' ' . $callTime . ':00') ?: 0;
        $graceCutoffTs = $callBaselineTs > 0 ? ($callBaselineTs + (15 * 60)) : 0;
        $rowsOut = [];
        $summary = [
            'assigned_count' => 0,
            'confirmed_count' => 0,
            'checked_in_count' => 0,
            'completed_shifts' => 0,
            'open_shifts' => 0,
            'late_count' => 0,
            'no_show_count' => 0,
            'walkin_count' => 0,
            'total_worked_minutes' => 0,
            'total_overtime_minutes' => 0,
        ];

        foreach ($crewMap as $m) {
            if ($m['is_assigned']) {
                $summary['assigned_count']++;
                if ($m['confirmation_status'] === 'confirmed') {
                    $summary['confirmed_count']++;
                }
            } else {
                $summary['walkin_count']++;
            }

            $firstInTs = null;
            $lastOutTs = null;
            $openInTs = null;
            $workedMins = 0;
            $pairCount = 0;
            $markedLate = false;

            foreach ($m['logs'] as $lg) {
                $act = strtolower(trim((string) ($lg['scan_action'] ?? '')));
                $ts = strtotime((string) ($lg['scanned_at'] ?? '')) ?: 0;
                if ($ts <= 0) {
                    continue;
                }
                if ($act === 'check_in') {
                    if ($firstInTs === null) {
                        $firstInTs = $ts;
                    }
                    if (strtolower(trim((string) ($lg['punctuality_status'] ?? ''))) === 'late') {
                        $markedLate = true;
                    }
                    if ($openInTs === null) {
                        $openInTs = $ts;
                    }
                } elseif ($act === 'check_out') {
                    $lastOutTs = $ts;
                    if ($openInTs !== null && $ts >= $openInTs) {
                        $workedMins += (int) round(($ts - $openInTs) / 60);
                        $pairCount++;
                        $openInTs = null;
                    }
                }
            }

            $hasOpenShift = ($openInTs !== null);
            if ($hasOpenShift) {
                $capTs = ($evTimer && !empty($evTimer['stopped_at']))
                    ? (strtotime((string) $evTimer['stopped_at']) ?: time())
                    : min(time(), strtotime($endDate . ' 23:59:59') ?: time());
                if ($capTs > $openInTs) {
                    $workedMins += min(24 * 60, (int) round(($capTs - $openInTs) / 60));
                }
            }

            $lateMins = 0;
            if ($firstInTs !== null && $graceCutoffTs > 0 && date('Y-m-d', $firstInTs) === $startDate && $firstInTs > $graceCutoffTs) {
                $lateMins = (int) round(($firstInTs - $callBaselineTs) / 60);
            } elseif ($markedLate && $firstInTs !== null && $callBaselineTs > 0 && $firstInTs > $callBaselineTs) {
                $lateMins = (int) round(($firstInTs - $callBaselineTs) / 60);
            }

            $otMins = ($workedMins > ($scheduledShiftMins * $durationDays))
                ? ($workedMins - ($scheduledShiftMins * $durationDays))
                : 0;

            $attState = 'Pending · No Scan';
            if ($firstInTs !== null) {
                $summary['checked_in_count']++;
                if ($hasOpenShift) {
                    $attState = 'On-Site (Open Shift)';
                    $summary['open_shifts']++;
                } else {
                    $attState = 'Completed';
                    $summary['completed_shifts']++;
                }
                $checkedInBeforeOrAtGrace = ($graceCutoffTs > 0 && $firstInTs <= $graceCutoffTs);
                if (!$checkedInBeforeOrAtGrace && ($lateMins > 0 || $markedLate)) {
                    $summary['late_count']++;
                }
            } else {
                if ($m['confirmation_status'] === 'declined') {
                    $attState = 'Declined';
                } elseif ($m['confirmation_status'] === 'confirmed') {
                    $attState = 'Confirmed · No Scan';
                    $summary['no_show_count']++;
                } else {
                    $summary['no_show_count']++;
                }
            }

            $summary['total_worked_minutes'] += $workedMins;
            $summary['total_overtime_minutes'] += $otMins;

            $rowsOut[] = [
                'user_id' => $m['user_id'],
                'full_name' => $m['full_name'],
                'phone' => $m['phone'],
                'role' => $m['role'],
                'branch_dept' => $m['branch_dept'],
                'confirmation_status' => $m['confirmation_status'],
                'is_assigned' => $m['is_assigned'],
                'attendance_state' => $attState,
                'first_check_in' => $firstInTs ? date('Y-m-d H:i', $firstInTs) : '',
                'first_check_in_short' => $firstInTs ? date('d M · H:i', $firstInTs) : '—',
                'last_check_out' => $lastOutTs ? date('Y-m-d H:i', $lastOutTs) : '',
                'last_check_out_short' => $lastOutTs ? date('d M · H:i', $lastOutTs) : ($hasOpenShift ? 'Still On-Site' : '—'),
                'worked_minutes' => $workedMins,
                'worked_hours_label' => $workedMins > 0 ? sprintf('%dh %02dm', intdiv($workedMins, 60), $workedMins % 60) : '0h 00m',
                'late_minutes' => $lateMins,
                'overtime_minutes' => $otMins,
                'scan_pairs' => $pairCount,
            ];
        }

        usort($rowsOut, static function (array $a, array $b): int {
            $dCmp = strcasecmp($a['branch_dept'], $b['branch_dept']);
            return $dCmp !== 0 ? $dCmp : strcasecmp($a['full_name'], $b['full_name']);
        });

        $summary['total_worked_hours'] = round($summary['total_worked_minutes'] / 60, 2);
        $summary['total_overtime_hours'] = round($summary['total_overtime_minutes'] / 60, 2);

        if ($formatIn === 'csv') {
            $slug = preg_replace('/[^A-Za-z0-9_-]+/', '_', $evTitle) ?: 'Event';
            $fname = "REAV_WrapUp_{$slug}_{$startDate}.csv";
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['REAV Event Wrap-Up & Crew Timesheet Report']);
            fputcsv($out, ['Event', $evTitle, 'Venue', $evLocation, 'Dates', "{$startDate} to {$endDate}", 'Call Time', $callTime]);
            fputcsv($out, ['Project Manager', (string) ($evRow['project_manager'] ?? ''), 'Tech Lead', (string) ($evRow['tech_lead'] ?? ''), 'Security Manager', (string) ($evRow['security_manager'] ?? '')]);
            fputcsv($out, []);
            fputcsv($out, ['Crew Member', 'Department', 'Role', 'Phone', 'Dispatch Status', 'Attendance State', 'Scheduled Call Time', 'First Check-In', 'Last Check-Out', 'Worked Time', 'Worked (hrs)', 'Late (min)', 'Overtime (min)']);
            foreach ($rowsOut as $r) {
                fputcsv($out, [
                    $r['full_name'],
                    $r['branch_dept'],
                    $r['role'],
                    $r['phone'],
                    ucfirst(str_replace('_', ' ', $r['confirmation_status'])),
                    $r['attendance_state'],
                    $callTime,
                    $r['first_check_in'] ?: '—',
                    $r['last_check_out'] ?: ($r['attendance_state'] === 'On-Site (Open Shift)' ? 'Open Shift' : '—'),
                    $r['worked_hours_label'],
                    number_format($r['worked_minutes'] / 60, 2, '.', ''),
                    $r['late_minutes'],
                    $r['overtime_minutes'],
                ]);
            }
            fputcsv($out, []);
            fputcsv($out, ['TOTALS', "Assigned: {$summary['assigned_count']}", "Checked In: {$summary['checked_in_count']}", "Completed: {$summary['completed_shifts']}", "Late: {$summary['late_count']}", "No-Show: {$summary['no_show_count']}", '', '', '', sprintf('%dh %02dm', intdiv($summary['total_worked_minutes'], 60), $summary['total_worked_minutes'] % 60), number_format($summary['total_worked_hours'], 2, '.', ''), '', $summary['total_overtime_minutes']]);
            fclose($out);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'event' => [
                'id' => $realEvId,
                'title' => $evTitle,
                'location' => $evLocation,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'duration_days' => $durationDays,
                'call_time' => $callTime,
                'project_manager' => trim((string) ($evRow['project_manager'] ?? '')),
                'tech_lead' => trim((string) ($evRow['tech_lead'] ?? '')),
                'security_manager' => trim((string) ($evRow['security_manager'] ?? '')),
                'dispatch_status' => trim((string) ($evRow['dispatch_status'] ?? 'draft')),
                'timer_mode' => (string) ($evTimer['mode'] ?? 'countdown'),
                'timer_status' => (string) ($evTimer['status'] ?? ''),
                'timer_phase' => (string) ($evTimer['phase'] ?? 'Show Live'),
                'timer_elapsed_seconds' => $timerElapsedSec,
                'timer_scheduled_minutes' => $scheduledShiftMins,
                'timer_overtime_minutes' => $timerOvertimeMins,
            ],
            'summary' => $summary,
            'rows' => $rowsOut,
            'csv_url' => "api.php?action=event_wrapup_report&event_id=" . rawurlencode($realEvId) . "&format=csv",
            'generated_at' => date('Y-m-d H:i:s'),
        ]);
        exit;
    }

    if ($action === 'all_events_wrapup_report') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('all_events_wrapup_report', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $stageFilter = strtolower(trim((string) ($_REQUEST['stage'] ?? 'all')));
        if (!in_array($stageFilter, ['all', 'ongoing', 'confirmed', 'pending', 'ended'], true)) {
            $stageFilter = 'all';
        }
        $formatIn = strtolower(trim((string) ($_REQUEST['format'] ?? 'json')));

        $allEvRows = $pdo->query("SELECT * FROM `events` ORDER BY COALESCE(start_date, date) DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $visibleEvRows = [];
        foreach ($allEvRows as $er) {
            if (canCallerAccessEventRecord($er, $caller)) {
                $visibleEvRows[] = $er;
            }
        }

        // Preload crew assignments grouped by event_id
        $asgByEvent = [];
        $stAllAsg = $pdo->query("SELECT event_id, user_id, branch_dept, confirmation_status FROM `event_crew_assignments`");
        foreach ($stAllAsg->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $asgByEvent[(string) $a['event_id']][] = $a;
        }

        // Preload granted venue attendance logs
        $logsAll = $pdo->query("
            SELECT user_id, checkpoint_type, checkpoint_id, checkpoint_name, scan_action, punctuality_status, scanned_at
            FROM `attendance_logs`
            WHERE access_status = 'granted' AND checkpoint_type = 'event_venue'
            ORDER BY scanned_at ASC, id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        $todayIso = date('Y-m-d');
        $nowTs = time();
        $eventsOut = [];
        $totals = [
            'total_events' => 0,
            'ongoing_count' => 0,
            'confirmed_count' => 0,
            'pending_count' => 0,
            'ended_count' => 0,
            'assigned_crew' => 0,
            'confirmed_crew' => 0,
            'checked_in_crew' => 0,
            'late_arrivals' => 0,
            'total_worked_minutes' => 0,
            'total_overtime_minutes' => 0,
        ];

        foreach ($visibleEvRows as $ev) {
            $realId = (string) $ev['id'];
            $evCrc = (string) sprintf('%u', crc32($realId));
            $title = trim((string) ($ev['title'] ?? 'Event'));
            $loc = trim((string) ($ev['location'] ?? ''));
            $startDate = trim((string) ($ev['start_date'] ?: ($ev['date'] ?: $todayIso)));
            $endDate = trim((string) ($ev['end_date'] ?: $startDate));
            $callTime = substr(trim((string) ($ev['call_time'] ?? '08:00')), 0, 5);
            $durDays = max(1, (int) ($ev['duration_days'] ?? 1));
            $dispatchStatus = strtolower(trim((string) ($ev['dispatch_status'] ?? 'draft')));

            $rosterJson = [];
            if (!empty($ev['assigned_roster_json'])) {
                $decR = json_decode((string) $ev['assigned_roster_json'], true);
                if (is_array($decR)) {
                    $rosterJson = $decR;
                }
            }
            $evTimer = (isset($rosterJson['event_timer']) && is_array($rosterJson['event_timer'])) ? $rosterJson['event_timer'] : [];
            $tStatus = strtolower(trim((string) ($evTimer['status'] ?? '')));
            $schedMins = max(60, (int) ($evTimer['duration_minutes'] ?? 480));

            // Determine 4-stage lifecycle matching frontend board
            $startTs = strtotime($startDate . ' ' . $callTime . ':00') ?: $nowTs;
            $endTs = strtotime($endDate . ' 23:59:59') ?: $nowTs;
            if ($tStatus === 'running' || $tStatus === 'paused') {
                $stage = 'ongoing';
            } elseif ($tStatus === 'stopped' || $endDate < $todayIso) {
                $stage = 'ended';
            } elseif ($dispatchStatus === 'ready' && $nowTs >= $startTs && $nowTs <= $endTs) {
                $stage = 'ongoing';
            } elseif ($dispatchStatus === 'ready') {
                $stage = 'confirmed';
            } else {
                $stage = 'pending';
            }

            $totals['total_events']++;
            $totals[$stage . '_count']++;

            // Crew counts
            $asgList = $asgByEvent[$realId] ?? [];
            $assignedCnt = count($asgList);
            $confirmedCnt = 0;
            $pendingCnt = 0;
            $declinedCnt = 0;
            foreach ($asgList as $a) {
                $st = strtolower(trim((string) ($a['confirmation_status'] ?? 'pending')));
                if ($st === 'confirmed') $confirmedCnt++;
                elseif ($st === 'declined') $declinedCnt++;
                else $pendingCnt++;
            }

            // Match logs in event window
            $winStartTs = strtotime($startDate . ' -1 day 00:00:00') ?: 0;
            $winEndTs = strtotime($endDate . ' +1 day 23:59:59') ?: PHP_INT_MAX;
            $perUserLogs = [];
            $titleLower = strtolower($title);
            foreach ($logsAll as $lg) {
                $ts = strtotime((string) ($lg['scanned_at'] ?? '')) ?: 0;
                $cid = trim((string) ($lg['checkpoint_id'] ?? ''));
                $cname = strtolower(trim((string) ($lg['checkpoint_name'] ?? '')));
                $matchesById = ($cid !== '' && ($cid === $realId || $cid === $evCrc));
                $matchesByTitle = ($titleLower !== '' && ($cname === $titleLower || str_starts_with($cname, $titleLower . ' — ') || str_starts_with($cname, $titleLower . ' - ')));
                if (!$matchesById) {
                    if (!$matchesByTitle || $ts < $winStartTs || $ts > $winEndTs) {
                        continue;
                    }
                }
                $uId = (int) ($lg['user_id'] ?? 0);
                if ($uId > 0) {
                    $perUserLogs[$uId][] = $lg;
                }
            }

            $checkedInCnt = 0;
            $lateCnt = 0;
            $workedMinsTotal = 0;
            $otMinsTotal = 0;
            $graceCutoffTs = $startTs + (15 * 60);

            foreach ($perUserLogs as $uLogs) {
                $firstIn = null;
                $openIn = null;
                $uWorked = 0;
                $uLate = false;
                foreach ($uLogs as $lg) {
                    $act = strtolower(trim((string) ($lg['scan_action'] ?? '')));
                    $ts = strtotime((string) ($lg['scanned_at'] ?? '')) ?: 0;
                    if ($act === 'check_in') {
                        if ($firstIn === null) $firstIn = $ts;
                        if (strtolower(trim((string) ($lg['punctuality_status'] ?? ''))) === 'late') $uLate = true;
                        if ($openIn === null) $openIn = $ts;
                    } elseif ($act === 'check_out' && $openIn !== null && $ts >= $openIn) {
                        $uWorked += (int) round(($ts - $openIn) / 60);
                        $openIn = null;
                    }
                }
                if ($openIn !== null) {
                    $capTs = min($nowTs, $endTs);
                    if ($capTs > $openIn) {
                        $uWorked += min(24 * 60, (int) round(($capTs - $openIn) / 60));
                    }
                }
                if ($firstIn !== null) {
                    $checkedInCnt++;
                    $checkedInBeforeOrAtGrace = ($graceCutoffTs > 0 && $firstIn <= $graceCutoffTs);
                    if (!$checkedInBeforeOrAtGrace && ($uLate || (date('Y-m-d', $firstIn) === $startDate && $firstIn > $graceCutoffTs))) {
                        $lateCnt++;
                    }
                }
                $workedMinsTotal += $uWorked;
                if ($uWorked > ($schedMins * $durDays)) {
                    $otMinsTotal += ($uWorked - ($schedMins * $durDays));
                }
            }

            if ($stageFilter !== 'all' && $stage !== $stageFilter) {
                continue;
            }

            $totals['assigned_crew'] += $assignedCnt;
            $totals['confirmed_crew'] += $confirmedCnt;
            $totals['checked_in_crew'] += $checkedInCnt;
            $totals['late_arrivals'] += $lateCnt;
            $totals['total_worked_minutes'] += $workedMinsTotal;
            $totals['total_overtime_minutes'] += $otMinsTotal;

            $eventsOut[] = [
                'id' => $realId,
                'title' => $title,
                'location' => $loc,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'duration_days' => $durDays,
                'call_time' => $callTime,
                'stage' => $stage,
                'dispatch_status' => $dispatchStatus,
                'project_manager' => trim((string) ($ev['project_manager'] ?? '')),
                'tech_lead' => trim((string) ($ev['tech_lead'] ?? '')),
                'security_manager' => trim((string) ($ev['security_manager'] ?? '')),
                'assigned_count' => $assignedCnt,
                'confirmed_count' => $confirmedCnt,
                'pending_count' => $pendingCnt,
                'declined_count' => $declinedCnt,
                'checked_in_count' => $checkedInCnt,
                'late_count' => $lateCnt,
                'worked_minutes' => $workedMinsTotal,
                'worked_hours_label' => $workedMinsTotal > 0 ? sprintf('%dh %02dm', intdiv($workedMinsTotal, 60), $workedMinsTotal % 60) : '0h 00m',
                'overtime_minutes' => $otMinsTotal,
                'overtime_hours_label' => $otMinsTotal > 0 ? sprintf('%dh %02dm', intdiv($otMinsTotal, 60), $otMinsTotal % 60) : '0h 00m',
                'timer_status' => $tStatus,
                'timer_phase' => (string) ($evTimer['phase'] ?? 'Show Live'),
                'csv_url' => 'api.php?action=event_wrapup_report&event_id=' . rawurlencode($realId) . '&format=csv',
            ];
        }

        $stageOrder = ['ongoing' => 0, 'confirmed' => 1, 'pending' => 2, 'ended' => 3];
        usort($eventsOut, static function (array $a, array $b) use ($stageOrder): int {
            $oa = $stageOrder[$a['stage']] ?? 9;
            $ob = $stageOrder[$b['stage']] ?? 9;
            if ($oa !== $ob) return $oa <=> $ob;
            return strcmp($b['start_date'], $a['start_date']);
        });

        $totals['total_worked_hours'] = round($totals['total_worked_minutes'] / 60, 2);
        $totals['total_overtime_hours'] = round($totals['total_overtime_minutes'] / 60, 2);

        if ($formatIn === 'csv') {
            $fname = "REAV_All_Events_WrapUp_{$stageFilter}_" . date('Y-m-d') . ".csv";
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $fname . '"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['REAV Multi-Event Wrap-Up & Attendance Summary Report']);
            fputcsv($out, ['Stage Filter', strtoupper($stageFilter), 'Generated At', date('Y-m-d H:i:s'), 'Events Included', count($eventsOut)]);
            fputcsv($out, []);
            fputcsv($out, ['Event', 'Stage', 'Venue', 'Start Date', 'End Date', 'Call Time', 'Project Manager', 'Tech Lead', 'Security Manager', 'Assigned Crew', 'Confirmed', 'Pending', 'Checked In', 'Late', 'Worked Time', 'Worked (hrs)', 'Overtime (min)']);
            foreach ($eventsOut as $e) {
                fputcsv($out, [
                    $e['title'],
                    ucfirst($e['stage']),
                    $e['location'],
                    $e['start_date'],
                    $e['end_date'],
                    $e['call_time'],
                    $e['project_manager'] ?: '—',
                    $e['tech_lead'] ?: '—',
                    $e['security_manager'] ?: '—',
                    $e['assigned_count'],
                    $e['confirmed_count'],
                    $e['pending_count'],
                    $e['checked_in_count'],
                    $e['late_count'],
                    $e['worked_hours_label'],
                    number_format($e['worked_minutes'] / 60, 2, '.', ''),
                    $e['overtime_minutes'],
                ]);
            }
            fputcsv($out, []);
            fputcsv($out, ['TOTALS', strtoupper($stageFilter), '', '', '', '', '', '', '', $totals['assigned_crew'], $totals['confirmed_crew'], '', $totals['checked_in_crew'], $totals['late_arrivals'], sprintf('%dh %02dm', intdiv($totals['total_worked_minutes'], 60), $totals['total_worked_minutes'] % 60), number_format($totals['total_worked_hours'], 2, '.', ''), $totals['total_overtime_minutes']]);
            fclose($out);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'stage' => $stageFilter,
            'totals' => $totals,
            'events' => $eventsOut,
            'csv_url' => 'api.php?action=all_events_wrapup_report&stage=' . rawurlencode($stageFilter) . '&format=csv',
            'generated_at' => date('Y-m-d H:i:s'),
        ]);
        exit;
    }

    if ($action === 'dashboard_reports') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('dashboard_reports', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        $formatIn = strtolower(trim((string) ($_REQUEST['format'] ?? 'json')));
        $scopeIn = strtolower(trim((string) ($_REQUEST['scope'] ?? 'events')));
        $filterEventId = trim((string) ($_REQUEST['event_id'] ?? ''));
        $filterStatus = strtolower(trim((string) ($_REQUEST['status'] ?? 'all')));
        $filterDept = strtolower(trim((string) ($_REQUEST['department'] ?? 'all')));
        $filterWarehouse = strtolower(trim((string) ($_REQUEST['warehouse'] ?? 'all')));
        $filterDateFrom = trim((string) ($_REQUEST['date_from'] ?? ''));
        $filterDateTo = trim((string) ($_REQUEST['date_to'] ?? ''));
        $filterQ = strtolower(trim((string) ($_REQUEST['q'] ?? '')));

        // Preload users + badge lookup
        $usersById = [];
        try {
            $stU = $pdo->query("
                SELECT u.id, u.full_name, u.username, u.phone, u.role, u.department, b.badge_code
                FROM `users` u
                LEFT JOIN `user_badges` b ON b.user_id = u.id
            ");
            foreach ($stU->fetchAll(PDO::FETCH_ASSOC) as $ur) {
                $usersById[(int) $ur['id']] = $ur;
            }
        } catch (Throwable $e) {
        }

        // Preload active stock locations / warehouses
        $warehouses = [];
        try {
            $warehouses = $pdo->query("
                SELECT `id`, `name`, `code`, `location`, `open_time`, `close_time`
                FROM `stock_locations`
                WHERE `is_active` = 1
                ORDER BY `id` ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
        }

        // Preload visible events
        $allEvRows = [];
        try {
            $allEvRows = $pdo->query("SELECT * FROM `events` ORDER BY COALESCE(start_date, date) DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
        }
        $visibleEvRows = [];
        foreach ($allEvRows as $er) {
            if (canCallerAccessEventRecord($er, $caller)) {
                $visibleEvRows[] = $er;
            }
        }

        // Preload event_crew_assignments
        $asgByEvent = [];
        try {
            $stAsgAll = $pdo->query("
                SELECT event_id, user_id, branch_dept, confirmation_status, responded_at
                FROM `event_crew_assignments`
            ");
            foreach ($stAsgAll->fetchAll(PDO::FETCH_ASSOC) as $a) {
                $asgByEvent[(string) $a['event_id']][(int) $a['user_id']] = $a;
            }
        } catch (Throwable $e) {
        }

        // Preload latest roll_call_entries per (checkpoint_type, checkpoint_id/name, user_id)
        $rollCallByEventUser = [];
        try {
            $stRc = $pdo->query("
                SELECT id, checkpoint_type, checkpoint_id, checkpoint_name, user_id, status, verified_at
                FROM `roll_call_entries`
                ORDER BY id ASC
            ");
            foreach ($stRc->fetchAll(PDO::FETCH_ASSOC) as $rce) {
                $rcUid = (int) ($rce['user_id'] ?? 0);
                if ($rcUid <= 0) {
                    continue;
                }
                if (strtolower((string) ($rce['checkpoint_type'] ?? '')) === 'event_venue') {
                    $cidKey = trim((string) ($rce['checkpoint_id'] ?? ''));
                    if ($cidKey !== '') {
                        $rollCallByEventUser[$cidKey . ':' . $rcUid] = strtolower(trim((string) ($rce['status'] ?? 'pending')));
                    }
                    $cnameKey = strtolower(trim((string) ($rce['checkpoint_name'] ?? '')));
                    if ($cnameKey !== '') {
                        $rollCallByEventUser['name:' . $cnameKey . ':' . $rcUid] = strtolower(trim((string) ($rce['status'] ?? 'pending')));
                    }
                }
            }
        } catch (Throwable $e) {
        }

        // Preload attendance_logs (event_venue + stock_warehouse)
        $venueLogsAll = [];
        $stockGateLogsRaw = [];
        try {
            $stLogsAll = $pdo->query("
                SELECT al.id, al.user_id, al.badge_code, al.checkpoint_type, al.checkpoint_id, al.checkpoint_name,
                       al.scan_action, al.access_status, al.denial_reason, al.punctuality_status,
                       al.checkin_method, al.notes, al.scanned_at
                FROM `attendance_logs` al
                ORDER BY al.scanned_at ASC, al.id ASC
            ");
            foreach ($stLogsAll->fetchAll(PDO::FETCH_ASSOC) as $lg) {
                $cpt = strtolower(trim((string) ($lg['checkpoint_type'] ?? '')));
                if ($cpt === 'stock_warehouse') {
                    $stockGateLogsRaw[] = $lg;
                } elseif ($cpt === 'event_venue' && strtolower(trim((string) ($lg['access_status'] ?? ''))) === 'granted') {
                    $venueLogsAll[] = $lg;
                }
            }
        } catch (Throwable $e) {
        }

        $todayIso = date('Y-m-d');
        $nowTs = time();
        $eventsSummary = [];
        $eventAttendanceRows = [];
        $deptSet = [];
        $eventTotals = [
            'total_events' => 0,
            'assigned_count' => 0,
            'confirmed_count' => 0,
            'attended_count' => 0,
            'on_time_count' => 0,
            'late_count' => 0,
            'checked_out_count' => 0,
            'still_onsite_count' => 0,
            'no_show_count' => 0,
            'declined_count' => 0,
            'walkin_count' => 0,
            'total_worked_minutes' => 0,
            'total_overtime_minutes' => 0,
        ];

        foreach ($visibleEvRows as $ev) {
            $realId = (string) $ev['id'];
            $evCrc = (string) sprintf('%u', crc32($realId));
            $title = trim((string) ($ev['title'] ?? 'Event'));
            $loc = trim((string) ($ev['location'] ?? ''));
            $startDate = trim((string) ($ev['start_date'] ?: ($ev['date'] ?: $todayIso)));
            $endDate = trim((string) ($ev['end_date'] ?: $startDate));
            $callTime = substr(trim((string) ($ev['call_time'] ?? '08:00')), 0, 5);
            $durDays = max(1, (int) ($ev['duration_days'] ?? 1));
            $dispatchStatus = strtolower(trim((string) ($ev['dispatch_status'] ?? 'draft')));

            $rosterJson = [];
            if (!empty($ev['assigned_roster_json'])) {
                $decR = json_decode((string) $ev['assigned_roster_json'], true);
                if (is_array($decR)) {
                    $rosterJson = $decR;
                }
            }
            $evTimer = (isset($rosterJson['event_timer']) && is_array($rosterJson['event_timer'])) ? $rosterJson['event_timer'] : [];
            $tStatus = strtolower(trim((string) ($evTimer['status'] ?? '')));
            $schedMins = max(60, (int) ($evTimer['duration_minutes'] ?? 480));

            $startTs = strtotime($startDate . ' ' . $callTime . ':00') ?: $nowTs;
            $endTs = strtotime($endDate . ' 23:59:59') ?: $nowTs;
            if ($tStatus === 'running' || $tStatus === 'paused') {
                $stage = 'ongoing';
            } elseif ($tStatus === 'stopped' || $endDate < $todayIso) {
                $stage = 'ended';
            } elseif ($dispatchStatus === 'ready' && $nowTs >= $startTs && $nowTs <= $endTs) {
                $stage = 'ongoing';
            } elseif ($dispatchStatus === 'ready') {
                $stage = 'confirmed';
            } else {
                $stage = 'pending';
            }

            // Build unified crew map for this event (event_crew_assignments + roster fallback)
            $crewMap = [];
            $asgForEv = $asgByEvent[$realId] ?? [];
            foreach ($asgForEv as $uid => $aRow) {
                $u = $usersById[$uid] ?? null;
                $dept = trim((string) ($aRow['branch_dept'] ?: ($u['department'] ?? 'Technical')));
                $crewMap[$uid] = [
                    'user_id' => $uid,
                    'full_name' => trim((string) (($u['full_name'] ?? '') ?: ($u['username'] ?? "Staff #{$uid}"))),
                    'badge_code' => trim((string) ($u['badge_code'] ?? '')),
                    'phone' => trim((string) ($u['phone'] ?? '')),
                    'role' => trim((string) ($u['role'] ?? 'technician')),
                    'department' => $dept !== '' ? $dept : 'Technical',
                    'confirmation_status' => strtolower(trim((string) ($aRow['confirmation_status'] ?? 'pending'))),
                    'is_assigned' => true,
                    'logs' => [],
                ];
            }
            // Fallback: include any assigned_technician JSON user IDs not yet in event_crew_assignments
            if (!empty($ev['assigned_technician']) && is_string($ev['assigned_technician'])) {
                $legacyIds = json_decode($ev['assigned_technician'], true);
                if (is_array($legacyIds)) {
                    foreach ($legacyIds as $lid) {
                        $uid = (int) $lid;
                        if ($uid <= 0 || isset($crewMap[$uid])) {
                            continue;
                        }
                        $u = $usersById[$uid] ?? null;
                        if (!$u) {
                            continue;
                        }
                        $crewMap[$uid] = [
                            'user_id' => $uid,
                            'full_name' => trim((string) (($u['full_name'] ?? '') ?: ($u['username'] ?? "Staff #{$uid}"))),
                            'badge_code' => trim((string) ($u['badge_code'] ?? '')),
                            'phone' => trim((string) ($u['phone'] ?? '')),
                            'role' => trim((string) ($u['role'] ?? 'technician')),
                            'department' => trim((string) (($u['department'] ?? '') ?: 'Technical')),
                            'confirmation_status' => 'pending',
                            'is_assigned' => true,
                            'logs' => [],
                        ];
                    }
                }
            }

            // Attach granted venue logs: always match explicit event checkpoint_id; apply +/-1 day window to title-only fallback matches
            $winStartTs = strtotime($startDate . ' -1 day 00:00:00') ?: 0;
            $winEndTs = strtotime($endDate . ' +1 day 23:59:59') ?: PHP_INT_MAX;
            $titleLower = strtolower($title);
            foreach ($venueLogsAll as $lg) {
                $ts = strtotime((string) ($lg['scanned_at'] ?? '')) ?: 0;
                $cid = trim((string) ($lg['checkpoint_id'] ?? ''));
                $cname = strtolower(trim((string) ($lg['checkpoint_name'] ?? '')));
                $matchesById = ($cid !== '' && ($cid === $realId || $cid === $evCrc));
                $matchesByTitle = ($titleLower !== '' && ($cname === $titleLower || str_starts_with($cname, $titleLower . ' — ') || str_starts_with($cname, $titleLower . ' - ')));
                if (!$matchesById) {
                    if (!$matchesByTitle || $ts < $winStartTs || $ts > $winEndTs) {
                        continue;
                    }
                }
                $uid = (int) ($lg['user_id'] ?? 0);
                if ($uid <= 0) {
                    continue;
                }
                if (!isset($crewMap[$uid])) {
                    $u = $usersById[$uid] ?? null;
                    $crewMap[$uid] = [
                        'user_id' => $uid,
                        'full_name' => trim((string) (($u['full_name'] ?? '') ?: ($u['username'] ?? "Staff #{$uid}"))),
                        'badge_code' => trim((string) (($lg['badge_code'] ?? '') ?: ($u['badge_code'] ?? ''))),
                        'phone' => trim((string) ($u['phone'] ?? '')),
                        'role' => trim((string) ($u['role'] ?? 'crew')),
                        'department' => trim((string) (($u['department'] ?? '') ?: 'Walk-In')),
                        'confirmation_status' => 'walk_in',
                        'is_assigned' => false,
                        'logs' => [],
                    ];
                }
                $crewMap[$uid]['logs'][] = $lg;
            }

            $graceCutoffTs = $startTs + (15 * 60);
            $evStat = [
                'assigned_count' => 0,
                'confirmed_count' => 0,
                'attended_count' => 0,
                'on_time_count' => 0,
                'late_count' => 0,
                'checked_out_count' => 0,
                'still_onsite_count' => 0,
                'no_show_count' => 0,
                'declined_count' => 0,
                'walkin_count' => 0,
                'rollcall_present' => 0,
                'rollcall_missing' => 0,
                'total_worked_minutes' => 0,
                'total_overtime_minutes' => 0,
            ];

            foreach ($crewMap as $m) {
                $uid = (int) $m['user_id'];
                $dept = $m['department'];
                if ($dept !== '') {
                    $deptSet[$dept] = true;
                }

                if ($m['is_assigned']) {
                    $evStat['assigned_count']++;
                    if ($m['confirmation_status'] === 'confirmed') {
                        $evStat['confirmed_count']++;
                    }
                } else {
                    $evStat['walkin_count']++;
                }

                $firstInTs = null;
                $lastOutTs = null;
                $openInTs = null;
                $workedMins = 0;
                $markedLate = false;
                $markedEarly = false;

                foreach ($m['logs'] as $lg) {
                    $act = strtolower(trim((string) ($lg['scan_action'] ?? '')));
                    $ts = strtotime((string) ($lg['scanned_at'] ?? '')) ?: 0;
                    if ($ts <= 0) {
                        continue;
                    }
                    if ($act === 'check_in') {
                        if ($firstInTs === null) {
                            $firstInTs = $ts;
                        }
                        $pSt = strtolower(trim((string) ($lg['punctuality_status'] ?? '')));
                        if ($pSt === 'late') {
                            $markedLate = true;
                        } elseif ($pSt === 'early') {
                            $markedEarly = true;
                        }
                        if ($openInTs === null) {
                            $openInTs = $ts;
                        }
                    } elseif ($act === 'check_out') {
                        $lastOutTs = $ts;
                        if ($openInTs !== null && $ts >= $openInTs) {
                            $workedMins += (int) round(($ts - $openInTs) / 60);
                            $openInTs = null;
                        }
                    }
                }

                $hasOpenShift = ($openInTs !== null);
                if ($hasOpenShift) {
                    $capTs = ($evTimer && !empty($evTimer['stopped_at']))
                        ? (strtotime((string) $evTimer['stopped_at']) ?: $nowTs)
                        : min($nowTs, $endTs);
                    if ($capTs > $openInTs) {
                        $workedMins += min(24 * 60, (int) round(($capTs - $openInTs) / 60));
                    }
                }

                $lateMins = 0;
                if ($firstInTs !== null && $graceCutoffTs > 0 && date('Y-m-d', $firstInTs) === $startDate && $firstInTs > $graceCutoffTs) {
                    $lateMins = (int) round(($firstInTs - $startTs) / 60);
                } elseif ($markedLate && $firstInTs !== null && $startTs > 0 && $firstInTs > $startTs) {
                    $lateMins = (int) round(($firstInTs - $startTs) / 60);
                }

                $otMins = ($workedMins > ($schedMins * $durDays))
                    ? ($workedMins - ($schedMins * $durDays))
                    : 0;

                $attended = ($firstInTs !== null);
                $checkedInBeforeOrAtGrace = ($attended && $graceCutoffTs > 0 && $firstInTs <= $graceCutoffTs);
                $isLate = $attended && !$checkedInBeforeOrAtGrace && ($lateMins > 0 || $markedLate);
                $isCheckedOut = $attended && !$hasOpenShift;
                $isOnsite = $attended && $hasOpenShift;
                $isDeclined = !$attended && $m['confirmation_status'] === 'declined';
                $isNoShow = !$attended && !$isDeclined && $m['is_assigned'];
                $isWalkin = !$m['is_assigned'];

                if ($attended) {
                    $evStat['attended_count']++;
                    if ($isLate) {
                        $evStat['late_count']++;
                    } else {
                        $evStat['on_time_count']++;
                    }
                    if ($isOnsite) {
                        $evStat['still_onsite_count']++;
                    } else {
                        $evStat['checked_out_count']++;
                    }
                } elseif ($isDeclined) {
                    $evStat['declined_count']++;
                } elseif ($isNoShow) {
                    $evStat['no_show_count']++;
                }

                $rcStatus = $rollCallByEventUser[$realId . ':' . $uid]
                    ?? $rollCallByEventUser[$evCrc . ':' . $uid]
                    ?? $rollCallByEventUser['name:' . $titleLower . ':' . $uid]
                    ?? '';
                if ($rcStatus === 'present' || $rcStatus === 'verified') {
                    $evStat['rollcall_present']++;
                } elseif ($rcStatus === 'missing' || $rcStatus === 'absent') {
                    $evStat['rollcall_missing']++;
                }

                if ($attended) {
                    if ($isWalkin) {
                        $attKey = 'walk_in';
                        $attLabel = $isLate ? 'Walk-In (Late)' : 'Walk-In (Attended)';
                    } elseif ($isLate) {
                        $attKey = 'late';
                        $attLabel = $isOnsite ? 'Attended · Late (On-Site)' : 'Attended · Late (Out)';
                    } else {
                        $attKey = 'attended';
                        $attLabel = $isOnsite
                            ? ($markedEarly ? 'Attended · Early (On-Site)' : 'Attended · On-Time (On-Site)')
                            : ($markedEarly ? 'Attended · Early (Completed)' : 'Attended · On-Time (Completed)');
                    }
                } elseif ($isDeclined) {
                    $attKey = 'declined';
                    $attLabel = 'Declined';
                } else {
                    $attKey = 'no_show';
                    $attLabel = $m['confirmation_status'] === 'confirmed'
                        ? "Didn't Show Up (Confirmed)"
                        : "Didn't Show Up (Unconfirmed)";
                }

                $evStat['total_worked_minutes'] += $workedMins;
                $evStat['total_overtime_minutes'] += $otMins;

                $eventAttendanceRows[] = [
                    'event_id' => $realId,
                    'event_title' => $title,
                    'event_location' => $loc,
                    'event_start_date' => $startDate,
                    'event_end_date' => $endDate,
                    'event_stage' => $stage,
                    'call_time' => $callTime,
                    'user_id' => $uid,
                    'full_name' => $m['full_name'],
                    'badge_code' => $m['badge_code'],
                    'phone' => $m['phone'],
                    'role' => $m['role'],
                    'department' => $dept,
                    'confirmation_status' => $m['confirmation_status'],
                    'attendance_key' => $attKey,
                    'attendance_label' => $attLabel,
                    'attended' => $attended,
                    'is_late' => $isLate,
                    'is_checked_out' => $isCheckedOut,
                    'is_onsite' => $isOnsite,
                    'is_no_show' => $isNoShow,
                    'is_declined' => $isDeclined,
                    'is_walkin' => $isWalkin,
                    'first_check_in' => $firstInTs ? date('Y-m-d H:i', $firstInTs) : '',
                    'first_check_in_short' => $firstInTs ? date('d M · H:i', $firstInTs) : '—',
                    'last_check_out' => $lastOutTs ? date('Y-m-d H:i', $lastOutTs) : '',
                    'last_check_out_short' => $lastOutTs ? date('d M · H:i', $lastOutTs) : ($isOnsite ? 'Still On-Site' : '—'),
                    'worked_minutes' => $workedMins,
                    'worked_hours_label' => $workedMins > 0 ? sprintf('%dh %02dm', intdiv($workedMins, 60), $workedMins % 60) : '0h 00m',
                    'late_minutes' => $lateMins,
                    'overtime_minutes' => $otMins,
                    'roll_call_status' => $rcStatus,
                ];
            }

            $attRate = $evStat['assigned_count'] > 0
                ? (int) round((min($evStat['attended_count'], $evStat['assigned_count']) / $evStat['assigned_count']) * 100)
                : ($evStat['attended_count'] > 0 ? 100 : 0);

            $eventsSummary[] = [
                'id' => $realId,
                'title' => $title,
                'location' => $loc,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'call_time' => $callTime,
                'stage' => $stage,
                'dispatch_status' => $dispatchStatus,
                'project_manager' => trim((string) ($ev['project_manager'] ?? '')),
                'tech_lead' => trim((string) ($ev['tech_lead'] ?? '')),
                'security_manager' => trim((string) ($ev['security_manager'] ?? '')),
                'assigned_count' => $evStat['assigned_count'],
                'confirmed_count' => $evStat['confirmed_count'],
                'attended_count' => $evStat['attended_count'],
                'on_time_count' => $evStat['on_time_count'],
                'late_count' => $evStat['late_count'],
                'checked_out_count' => $evStat['checked_out_count'],
                'still_onsite_count' => $evStat['still_onsite_count'],
                'no_show_count' => $evStat['no_show_count'],
                'declined_count' => $evStat['declined_count'],
                'walkin_count' => $evStat['walkin_count'],
                'rollcall_present' => $evStat['rollcall_present'],
                'rollcall_missing' => $evStat['rollcall_missing'],
                'attendance_rate_pct' => $attRate,
                'worked_minutes' => $evStat['total_worked_minutes'],
                'worked_hours_label' => $evStat['total_worked_minutes'] > 0
                    ? sprintf('%dh %02dm', intdiv($evStat['total_worked_minutes'], 60), $evStat['total_worked_minutes'] % 60)
                    : '0h 00m',
                'overtime_minutes' => $evStat['total_overtime_minutes'],
            ];

            $eventTotals['total_events']++;
            foreach (['assigned_count', 'confirmed_count', 'attended_count', 'on_time_count', 'late_count', 'checked_out_count', 'still_onsite_count', 'no_show_count', 'declined_count', 'walkin_count', 'total_worked_minutes', 'total_overtime_minutes'] as $tk) {
                $eventTotals[$tk] += $evStat[$tk];
            }
        }

        // Build Stock Facility Gate Staff Attendance (`attendance_logs` where checkpoint_type='stock_warehouse')
        $stockTotals = [
            'gate_total_scans' => 0,
            'gate_check_ins' => 0,
            'gate_check_outs' => 0,
            'gate_granted' => 0,
            'gate_denied' => 0,
            'gate_late' => 0,
        ];
        $stockGateLogsOut = [];
        $whStatsMap = [];
        foreach ($warehouses as $w) {
            $wName = trim((string) ($w['name'] ?? 'Facility Gate'));
            $whStatsMap[strtolower($wName)] = [
                'id' => (int) ($w['id'] ?? 0),
                'name' => $wName,
                'code' => trim((string) ($w['code'] ?? '')),
                'location' => trim((string) ($w['location'] ?? '')),
                'total_scans' => 0,
                'check_ins' => 0,
                'check_outs' => 0,
                'granted_count' => 0,
                'denied_count' => 0,
                'late_count' => 0,
                'unique_users' => [],
                'last_action_by_user' => [],
            ];
        }

        foreach ($stockGateLogsRaw as $lg) {
            $uid = (int) ($lg['user_id'] ?? 0);
            $u = $uid > 0 ? ($usersById[$uid] ?? null) : null;
            $fullName = trim((string) (($u['full_name'] ?? '') ?: ($u['username'] ?? ($uid > 0 ? "Staff #{$uid}" : 'Unknown'))));
            $badgeCode = trim((string) (($lg['badge_code'] ?? '') ?: ($u['badge_code'] ?? '')));
            $roleName = trim((string) ($u['role'] ?? 'crew'));
            $deptName = trim((string) (($u['department'] ?? '') ?: 'Operations'));
            $cpName = trim((string) ($lg['checkpoint_name'] ?? 'Facility Gate'));
            $scanAct = strtolower(trim((string) ($lg['scan_action'] ?? 'check_in')));
            $accSt = strtolower(trim((string) ($lg['access_status'] ?? 'granted')));
            $puncSt = strtolower(trim((string) ($lg['punctuality_status'] ?? 'on_time')));
            $scannedAt = trim((string) ($lg['scanned_at'] ?? ''));
            $scannedTs = $scannedAt !== '' ? (strtotime($scannedAt) ?: 0) : 0;

            $stockTotals['gate_total_scans']++;
            if ($scanAct === 'check_in') $stockTotals['gate_check_ins']++;
            elseif ($scanAct === 'check_out') $stockTotals['gate_check_outs']++;
            if ($accSt === 'granted') $stockTotals['gate_granted']++;
            else $stockTotals['gate_denied']++;
            if ($puncSt === 'late' && $accSt === 'granted') $stockTotals['gate_late']++;

            $wk = strtolower($cpName);
            if (!isset($whStatsMap[$wk])) {
                $whStatsMap[$wk] = [
                    'id' => (int) ($lg['checkpoint_id'] ?? 0),
                    'name' => $cpName,
                    'code' => '',
                    'location' => '',
                    'total_scans' => 0,
                    'check_ins' => 0,
                    'check_outs' => 0,
                    'granted_count' => 0,
                    'denied_count' => 0,
                    'late_count' => 0,
                    'unique_users' => [],
                    'last_action_by_user' => [],
                ];
            }
            $whStatsMap[$wk]['total_scans']++;
            if ($scanAct === 'check_in') $whStatsMap[$wk]['check_ins']++;
            elseif ($scanAct === 'check_out') $whStatsMap[$wk]['check_outs']++;
            if ($accSt === 'granted') {
                $whStatsMap[$wk]['granted_count']++;
                if ($uid > 0) {
                    $whStatsMap[$wk]['unique_users'][$uid] = true;
                    if ($scanAct === 'check_in' || $scanAct === 'check_out') {
                        $whStatsMap[$wk]['last_action_by_user'][$uid] = $scanAct;
                    }
                }
                if ($puncSt === 'late') {
                    $whStatsMap[$wk]['late_count']++;
                }
            } else {
                $whStatsMap[$wk]['denied_count']++;
            }

            $stockGateLogsOut[] = [
                'id' => (int) ($lg['id'] ?? 0),
                'user_id' => $uid,
                'full_name' => $fullName,
                'badge_code' => $badgeCode,
                'role' => $roleName,
                'department' => $deptName,
                'checkpoint_id' => (int) ($lg['checkpoint_id'] ?? 0),
                'checkpoint_name' => $cpName,
                'scan_action' => $scanAct,
                'scan_action_label' => ucwords(str_replace('_', ' ', $scanAct)),
                'access_status' => $accSt,
                'denial_reason' => trim((string) ($lg['denial_reason'] ?? '')),
                'punctuality_status' => $puncSt,
                'checkin_method' => trim((string) ($lg['checkin_method'] ?? '')),
                'notes' => trim((string) ($lg['notes'] ?? '')),
                'scanned_at' => $scannedAt,
                'scanned_date' => $scannedTs > 0 ? date('Y-m-d', $scannedTs) : '',
                'scanned_at_short' => $scannedTs > 0 ? date('d M Y · H:i', $scannedTs) : ($scannedAt ?: '—'),
            ];
        }

        // Reverse gate logs so newest appear first
        $stockGateLogsOut = array_reverse($stockGateLogsOut);

        $stockGateSummary = [];
        foreach ($whStatsMap as $ws) {
            $onsiteNow = 0;
            foreach ($ws['last_action_by_user'] as $la) {
                if ($la === 'check_in') $onsiteNow++;
            }
            $stockGateSummary[] = [
                'id' => $ws['id'],
                'name' => $ws['name'],
                'code' => $ws['code'],
                'location' => $ws['location'],
                'total_scans' => $ws['total_scans'],
                'check_ins' => $ws['check_ins'],
                'check_outs' => $ws['check_outs'],
                'granted_count' => $ws['granted_count'],
                'denied_count' => $ws['denied_count'],
                'late_count' => $ws['late_count'],
                'unique_staff' => count($ws['unique_users']),
                'currently_onsite_count' => $onsiteNow,
            ];
        }

        $departmentsList = array_keys($deptSet);
        sort($departmentsList, SORT_NATURAL | SORT_FLAG_CASE);

        // Optional filtered CSV export (Attendance Only: events | stock_gate)
        if ($formatIn === 'csv') {
            header('Content-Type: text/csv; charset=UTF-8');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            if ($scopeIn === 'stock_gate') {
                header('Content-Disposition: attachment; filename="REAV_Stock_Gate_Attendance_' . date('Y-m-d') . '.csv"');
                fputcsv($out, ['REAV Stock Facility Gate Attendance Report', 'Generated At', date('Y-m-d H:i:s')]);
                fputcsv($out, []);
                fputcsv($out, ['Timestamp', 'Stock Facility Gate', 'Staff Member', 'Badge', 'Department', 'Role', 'Action', 'Access Status', 'Punctuality', 'Method', 'Denial / Notes']);
                foreach ($stockGateLogsOut as $r) {
                    if ($filterWarehouse !== '' && $filterWarehouse !== 'all' && strtolower($r['checkpoint_name']) !== $filterWarehouse) continue;
                    if ($filterStatus !== '' && $filterStatus !== 'all') {
                        if ($filterStatus === 'granted' && $r['access_status'] !== 'granted') continue;
                        if ($filterStatus === 'denied' && $r['access_status'] !== 'denied') continue;
                        if ($filterStatus === 'check_in' && $r['scan_action'] !== 'check_in') continue;
                        if ($filterStatus === 'check_out' && $r['scan_action'] !== 'check_out') continue;
                        if ($filterStatus === 'late' && $r['punctuality_status'] !== 'late') continue;
                    }
                    if ($filterDateFrom !== '' && $r['scanned_date'] !== '' && $r['scanned_date'] < $filterDateFrom) continue;
                    if ($filterDateTo !== '' && $r['scanned_date'] !== '' && $r['scanned_date'] > $filterDateTo) continue;
                    if ($filterQ !== '') {
                        $hay = strtolower($r['full_name'] . ' ' . $r['badge_code'] . ' ' . $r['checkpoint_name'] . ' ' . $r['department'] . ' ' . $r['scan_action'] . ' ' . $r['notes'] . ' ' . $r['denial_reason']);
                        if (!str_contains($hay, $filterQ)) continue;
                    }
                    fputcsv($out, [
                        $r['scanned_at'], $r['checkpoint_name'], $r['full_name'], $r['badge_code'],
                        $r['department'], $r['role'], $r['scan_action_label'], ucfirst($r['access_status']),
                        ucfirst(str_replace('_', ' ', $r['punctuality_status'])), $r['checkin_method'],
                        $r['denial_reason'] ?: $r['notes'],
                    ]);
                }
            } else {
                header('Content-Disposition: attachment; filename="REAV_Event_Attendance_Report_' . date('Y-m-d') . '.csv"');
                fputcsv($out, ['REAV Event Attendance & No-Show Report', 'Generated At', date('Y-m-d H:i:s')]);
                fputcsv($out, []);
                fputcsv($out, ['Event', 'Venue', 'Event Date', 'Call Time', 'Crew Member', 'Badge', 'Department', 'Role', 'Phone', 'Dispatch Status', 'Attendance Status', 'First Check-In', 'Last Check-Out', 'Worked Time', 'Late (min)', 'Overtime (min)', 'Roll-Call']);
                foreach ($eventAttendanceRows as $r) {
                    if ($filterEventId !== '' && $filterEventId !== 'all' && $r['event_id'] !== $filterEventId) continue;
                    if ($filterDept !== '' && $filterDept !== 'all' && strtolower($r['department']) !== $filterDept) continue;
                    if ($filterDateFrom !== '' && $r['event_end_date'] < $filterDateFrom) continue;
                    if ($filterDateTo !== '' && $r['event_start_date'] > $filterDateTo) continue;
                    if ($filterStatus !== '' && $filterStatus !== 'all') {
                        if ($filterStatus === 'attended' && !$r['attended']) continue;
                        elseif ($filterStatus === 'on_time' && (!$r['attended'] || $r['is_late'])) continue;
                        elseif ($filterStatus === 'late' && !$r['is_late']) continue;
                        elseif ($filterStatus === 'onsite' && !$r['is_onsite']) continue;
                        elseif ($filterStatus === 'checked_out' && !$r['is_checked_out']) continue;
                        elseif ($filterStatus === 'no_show' && !$r['is_no_show']) continue;
                        elseif ($filterStatus === 'declined' && !$r['is_declined']) continue;
                        elseif ($filterStatus === 'walk_in' && !$r['is_walkin']) continue;
                    }
                    if ($filterQ !== '') {
                        $hay = strtolower($r['full_name'] . ' ' . $r['badge_code'] . ' ' . $r['department'] . ' ' . $r['role'] . ' ' . $r['event_title'] . ' ' . $r['event_location'] . ' ' . $r['attendance_label']);
                        if (!str_contains($hay, $filterQ)) continue;
                    }
                    fputcsv($out, [
                        $r['event_title'], $r['event_location'], $r['event_start_date'], $r['call_time'],
                        $r['full_name'], $r['badge_code'], $r['department'], $r['role'], $r['phone'],
                        ucfirst(str_replace('_', ' ', $r['confirmation_status'])), $r['attendance_label'],
                        $r['first_check_in'] ?: '—', $r['last_check_out'] ?: ($r['is_onsite'] ? 'Still On-Site' : '—'),
                        $r['worked_hours_label'], $r['late_minutes'], $r['overtime_minutes'],
                        $r['roll_call_status'] !== '' ? ucfirst($r['roll_call_status']) : '—',
                    ]);
                }
            }
            fclose($out);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'generated_at' => date('Y-m-d H:i:s'),
            'event_totals' => $eventTotals,
            'stock_totals' => $stockTotals,
            'events' => $eventsSummary,
            'event_attendance_rows' => $eventAttendanceRows,
            'stock_gate_logs' => $stockGateLogsOut,
            'stock_gate_summary' => $stockGateSummary,
            'warehouses' => $warehouses,
            'departments' => $departmentsList,
        ]);
        exit;
    }

    if ($action === 'tech_lead_confirm_crew') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('tech_lead_confirm_crew', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $modeIn = strtolower(trim((string) ($_POST['mode'] ?? $jsonBody['mode'] ?? 'on_behalf')));
        $noteIn = trim((string) ($_POST['note'] ?? $jsonBody['note'] ?? ''));
        $confirmAllPending = ((string) ($_POST['confirm_all_pending'] ?? $jsonBody['confirm_all_pending'] ?? '0')) === '1';
        $resetToPending = ((string) ($_POST['reset_to_pending'] ?? $jsonBody['reset_to_pending'] ?? '0')) === '1';
        $resetScope = strtolower(trim((string) ($_POST['reset_scope'] ?? $jsonBody['reset_scope'] ?? 'on_behalf')));
        $uIdsRaw = $_POST['user_ids'] ?? $jsonBody['user_ids'] ?? [];
        if (is_string($uIdsRaw)) {
            $uIdsRaw = json_decode($uIdsRaw, true) ?: [];
        }
        $uIdsIn = array_values(array_unique(array_filter(array_map('intval', (array) $uIdsRaw))));

        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        if (!in_array($modeIn, ['on_behalf', 'self'], true)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid confirmation mode.']);
            exit;
        }

        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event not found.',
            'Permission denied: You can only manage technician confirmations for events assigned to you.'
        );
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $isAdminCaller = in_array($callerRole, ['admin', 'administrator', 'manager'], true);
        $assignedTl = trim((string) ($evRow['tech_lead'] ?? ''));
        $hasSpecificTl = !isPlaceholderLeadershipValue($assignedTl);
        $callerFull = trim((string) ($caller['full_name'] ?? ''));
        $callerUser = trim((string) ($caller['username'] ?? ''));
        $callerMatchesTl = ($callerFull !== '' && strcasecmp($callerFull, $assignedTl) === 0)
            || ($callerUser !== '' && strcasecmp($callerUser, $assignedTl) === 0);
        if (!$isAdminCaller && $hasSpecificTl && !$callerMatchesTl) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => "Only the assigned Technical Lead ({$assignedTl}) or an Administrator can manage Tier 3 technician confirmations for this event."]);
            exit;
        }

        $realEventId = (string) $evRow['id'];
        $evTitle = (string) ($evRow['title'] ?? ('Event #' . $realEventId));
        $actorName = $callerFull !== '' ? $callerFull : ($callerUser !== '' ? $callerUser : 'Technical Lead');

        $rosterArr = json_decode((string) ($evRow['assigned_roster_json'] ?? ''), true);
        if (!is_array($rosterArr)) {
            $rosterArr = [
                'project_manager' => (string) ($evRow['project_manager'] ?? ''),
                'event_coordinator' => (string) ($evRow['event_coordinator'] ?? ''),
                'tech_lead' => (string) ($evRow['tech_lead'] ?? ''),
                'security_manager' => (string) ($evRow['security_manager'] ?? ''),
                'departments' => ['Video' => [], 'Sound' => [], 'Lighting' => [], 'Electrical' => [], 'Rigging' => [], 'Interpretation' => []],
                'support_staff' => [],
            ];
        }

        // Load all assigned technical (non-Support Staff) crew rows for this event
        $techAsgSt = $pdo->prepare("SELECT `id`, `user_id`, `branch_dept`, `confirmation_status` FROM `event_crew_assignments` WHERE `event_id` = ? AND LOWER(TRIM(COALESCE(`branch_dept`, ''))) != 'support staff'");
        $techAsgSt->execute([$realEventId]);
        $techAsgRows = $techAsgSt->fetchAll(PDO::FETCH_ASSOC);
        $techAsgByUid = [];
        foreach ($techAsgRows as $tr) {
            $techAsgByUid[(int) $tr['user_id']] = $tr;
        }

        // Map department slots from assigned_roster_json as fallback for any tech assigned in roster without an eca row
        $deptByUid = [];
        foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation'] as $dk) {
            foreach ((array) ($rosterArr['departments'][$dk] ?? []) as $tid) {
                $tInt = (int) $tid;
                if ($tInt > 0 && !isset($deptByUid[$tInt])) {
                    $deptByUid[$tInt] = $dk;
                }
            }
        }
        $allowedTechIds = array_values(array_unique(array_merge(array_keys($techAsgByUid), array_keys($deptByUid))));
        $prevOnBehalfIds = array_values(array_unique(array_filter(array_map('intval', (array) ($rosterArr['tech_confirmed_on_behalf_ids'] ?? [])))));

        if ($modeIn === 'on_behalf') {
            $targetIds = [];
            if (!empty($uIdsIn)) {
                $targetIds = array_values(array_intersect($uIdsIn, $allowedTechIds));
            } elseif ($confirmAllPending) {
                foreach ($allowedTechIds as $tid) {
                    $stCur = strtolower((string) ($techAsgByUid[$tid]['confirmation_status'] ?? 'pending'));
                    if ($stCur !== 'confirmed' && $stCur !== 'declined') {
                        $targetIds[] = $tid;
                    }
                }
            }
            if (empty($targetIds)) {
                echo json_encode(['ok' => false, 'error' => 'Select at least one pending assigned technician to confirm on their behalf.']);
                exit;
            }

            $ecaConfirm = $pdo->prepare("
                INSERT INTO `event_crew_assignments` (`event_id`, `user_id`, `branch_dept`, `role_slot`, `assigned_by_id`, `confirmation_status`, `decline_reason`, `responded_at`)
                VALUES (?, ?, ?, 'Technician', ?, 'confirmed', NULL, NOW())
                ON DUPLICATE KEY UPDATE
                    `confirmation_status` = 'confirmed',
                    `decline_reason` = NULL,
                    `responded_at` = NOW()
            ");
            foreach ($targetIds as $tid) {
                $br = isset($techAsgByUid[$tid])
                    ? (string) ($techAsgByUid[$tid]['branch_dept'] ?: ($deptByUid[$tid] ?? 'Sound'))
                    : (string) ($deptByUid[$tid] ?? 'Sound');
                $ecaConfirm->execute([$realEventId, $tid, $br, (int) ($caller['id'] ?? 1)]);
            }

            $nextOnBehalfIds = array_values(array_unique(array_merge($prevOnBehalfIds, $targetIds)));
            $rosterArr['tech_confirm_mode'] = 'tech_lead';
            $rosterArr['tech_confirmed_on_behalf_ids'] = $nextOnBehalfIds;
            $rosterArr['tech_confirmed_on_behalf_by'] = (int) ($caller['id'] ?? 1);
            $rosterArr['tech_confirmed_on_behalf_by_name'] = $actorName;
            $rosterArr['tech_confirmed_on_behalf_at'] = date('Y-m-d H:i:s');
            if ($noteIn !== '') {
                $rosterArr['tech_confirmed_on_behalf_note'] = substr($noteIn, 0, 255);
            }

            $pdo->prepare("UPDATE `events` SET `assigned_roster_json` = ? WHERE `id` = ?")
                ->execute([json_encode($rosterArr), $realEventId]);

            $newStatus = recalculateEventDispatchStatus($pdo, $realEventId);
            $cnt = count($targetIds);
            logEventDispatchAction(
                $pdo,
                $realEventId,
                (int) ($caller['id'] ?? 1),
                (string) ($caller['role'] ?? 'tech_lead'),
                'tech_lead_confirmed_crew',
                "{$actorName} confirmed {$cnt} technician(s) on their behalf for {$evTitle}" . ($noteIn !== '' ? " — {$noteIn}" : ''),
                ['confirmed_user_ids' => $targetIds, 'confirmed_count' => $cnt, 'mode' => 'tech_lead', 'dispatch_status' => $newStatus]
            );

            echo json_encode(array_merge(
                buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
                [
                    'ok' => true,
                    'mode' => 'tech_lead',
                    'confirmed_user_ids' => $targetIds,
                    'confirmed_count' => $cnt,
                    'dispatch_status' => $newStatus,
                    'message' => "Confirmed {$cnt} technician" . ($cnt === 1 ? '' : 's') . " on their behalf for {$evTitle}.",
                ]
            ));
            exit;
        }

        // Mode: 'self' (Let technicians confirm on their own)
        $resetIds = [];
        if ($resetToPending) {
            if (!empty($uIdsIn)) {
                $resetIds = array_values(array_intersect($uIdsIn, $allowedTechIds));
            } elseif ($resetScope === 'all') {
                foreach ($allowedTechIds as $tid) {
                    $stCur = strtolower((string) ($techAsgByUid[$tid]['confirmation_status'] ?? 'pending'));
                    if ($stCur === 'confirmed') {
                        $resetIds[] = $tid;
                    }
                }
            } else {
                // Default: reopen technicians confirmed on their behalf (fallback to all confirmed if none tracked yet)
                $candidates = !empty($prevOnBehalfIds) ? $prevOnBehalfIds : $allowedTechIds;
                foreach ($candidates as $tid) {
                    $stCur = strtolower((string) ($techAsgByUid[$tid]['confirmation_status'] ?? 'pending'));
                    if ($stCur === 'confirmed') {
                        $resetIds[] = $tid;
                    }
                }
            }

            if (!empty($resetIds)) {
                $rstSt = $pdo->prepare("UPDATE `event_crew_assignments` SET `confirmation_status` = 'pending', `decline_reason` = NULL, `responded_at` = NULL WHERE `event_id` = ? AND `user_id` = ? AND LOWER(TRIM(COALESCE(`branch_dept`, ''))) != 'support staff'");
                foreach ($resetIds as $rid) {
                    $rstSt->execute([$realEventId, $rid]);
                }
            }
        }

        $rosterArr['tech_confirm_mode'] = 'self';
        $rosterArr['tech_confirmed_on_behalf_ids'] = array_values(array_diff($prevOnBehalfIds, $resetIds));
        $pdo->prepare("UPDATE `events` SET `assigned_roster_json` = ? WHERE `id` = ?")
            ->execute([json_encode($rosterArr), $realEventId]);

        $newStatus = recalculateEventDispatchStatus($pdo, $realEventId);
        $resetCnt = count($resetIds);
        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) ($caller['id'] ?? 1),
            (string) ($caller['role'] ?? 'tech_lead'),
            'tech_confirm_mode_self',
            $resetCnt > 0
                ? "{$actorName} reopened {$resetCnt} technician slot(s) for self-confirmation on {$evTitle}"
                : "{$actorName} set {$evTitle} to technician self-confirmation mode",
            ['reset_user_ids' => $resetIds, 'reset_count' => $resetCnt, 'mode' => 'self', 'dispatch_status' => $newStatus]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'mode' => 'self',
                'reset_user_ids' => $resetIds,
                'reset_count' => $resetCnt,
                'dispatch_status' => $newStatus,
                'message' => $resetCnt > 0
                    ? "Reopened {$resetCnt} technician" . ($resetCnt === 1 ? '' : 's') . " to confirm on their own."
                    : "Technicians will confirm their own assignments for {$evTitle}.",
            ]
        ));
        exit;
    }

    if ($action === 'save_event_timer') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_event_timer', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $timerAction = strtolower(trim((string) ($_POST['timer_action'] ?? $jsonBody['timer_action'] ?? 'set')));
        $timerModeIn = strtolower(trim((string) ($_POST['timer_mode'] ?? $jsonBody['timer_mode'] ?? '')));
        $durationMinIn = (int) ($_POST['duration_minutes'] ?? $jsonBody['duration_minutes'] ?? 0);
        $deltaMinIn = (int) ($_POST['delta_minutes'] ?? $jsonBody['delta_minutes'] ?? 0);
        $phaseIn = trim((string) ($_POST['phase'] ?? $jsonBody['phase'] ?? ''));
        $noteIn = trim((string) ($_POST['note'] ?? $jsonBody['note'] ?? ''));
        $autoStart = ((string) ($_POST['auto_start'] ?? $jsonBody['auto_start'] ?? '0')) === '1';

        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        if (!in_array($timerAction, ['set', 'start', 'pause', 'extend', 'set_phase', 'stop', 'clear'], true)) {
            echo json_encode(['ok' => false, 'error' => 'Invalid timer_action.']);
            exit;
        }

        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event not found.',
            'Permission denied: You can only manage timers for events assigned to you.'
        );
        $realEventId = (string) $evRow['id'];
        $evTitle = (string) ($evRow['title'] ?? ('Event #' . $realEventId));
        $actorName = trim((string) ($caller['full_name'] ?? '')) ?: trim((string) ($caller['username'] ?? 'Administrator'));

        $rosterArr = json_decode((string) ($evRow['assigned_roster_json'] ?? ''), true);
        if (!is_array($rosterArr)) {
            $rosterArr = [
                'project_manager' => (string) ($evRow['project_manager'] ?? ''),
                'event_coordinator' => (string) ($evRow['event_coordinator'] ?? ''),
                'tech_lead' => (string) ($evRow['tech_lead'] ?? ''),
                'security_manager' => (string) ($evRow['security_manager'] ?? ''),
                'departments' => ['Video' => [], 'Sound' => [], 'Lighting' => [], 'Electrical' => [], 'Rigging' => [], 'Interpretation' => []],
                'support_staff' => [],
            ];
        }

        $nowMs = (int) round(microtime(true) * 1000);
        $existingTimer = is_array($rosterArr['event_timer'] ?? null) ? $rosterArr['event_timer'] : null;
        $curMode = in_array($timerModeIn, ['countdown', 'stopwatch'], true)
            ? $timerModeIn
            : (in_array((string) ($existingTimer['mode'] ?? ''), ['countdown', 'stopwatch'], true) ? (string) $existingTimer['mode'] : 'countdown');
        $curDurationMin = max(1, min(14400, $durationMinIn > 0 ? $durationMinIn : (int) ($existingTimer['duration_minutes'] ?? 240)));
        $curPhase = $phaseIn !== '' ? substr($phaseIn, 0, 64) : (string) ($existingTimer['phase'] ?? 'Show Live');
        $curLaps = is_array($existingTimer['laps'] ?? null) ? array_values($existingTimer['laps']) : [];
        $curAccumMs = max(0, (int) ($existingTimer['accumulated_ms'] ?? 0));
        $wasRunning = ($existingTimer && ($existingTimer['status'] ?? '') === 'running' && !empty($existingTimer['started_at_ms']));
        if ($wasRunning) {
            $curAccumMs += max(0, $nowMs - (int) $existingTimer['started_at_ms']);
        }
        $cleanNote = substr($noteIn, 0, 255);

        $logSummary = '';
        $toastMsg = '';
        if ($timerAction === 'clear') {
            unset($rosterArr['event_timer']);
            $logSummary = "{$actorName} cleared manual event timer for {$evTitle}";
            $toastMsg = "Timer cleared for {$evTitle}.";
        } elseif ($timerAction === 'set') {
            $lapsInit = $autoStart ? [['phase' => $curPhase, 'at_ms' => $nowMs, 'elapsed_ms' => 0, 'by' => $actorName]] : $curLaps;
            $rosterArr['event_timer'] = [
                'status' => $autoStart ? 'running' : 'idle',
                'mode' => $curMode,
                'duration_minutes' => $curDurationMin,
                'phase' => $curPhase,
                'laps' => $lapsInit,
                'started_at_ms' => $autoStart ? $nowMs : null,
                'accumulated_ms' => 0,
                'stopped_at_ms' => null,
                'note' => $cleanNote,
                'started_by' => $autoStart ? (int) ($caller['id'] ?? 1) : ($existingTimer['started_by'] ?? null),
                'started_by_name' => $autoStart ? $actorName : (string) ($existingTimer['started_by_name'] ?? ''),
                'updated_by' => (int) ($caller['id'] ?? 1),
                'updated_by_name' => $actorName,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $modeLabel = $curMode === 'stopwatch' ? 'Stopwatch' : "{$curDurationMin}m Countdown";
            $logSummary = $autoStart
                ? "{$actorName} started {$modeLabel} timer ({$curPhase}) for {$evTitle}" . ($cleanNote !== '' ? " — {$cleanNote}" : '')
                : "{$actorName} configured {$modeLabel} timer ({$curPhase}) for {$evTitle}";
            $toastMsg = $autoStart
                ? "Live {$modeLabel} started for {$evTitle} ({$curPhase})."
                : "{$modeLabel} timer added for {$evTitle} — ready to start.";
        } elseif ($timerAction === 'start') {
            $resumeAccum = ($existingTimer && ($existingTimer['status'] ?? '') === 'paused') ? $curAccumMs : 0;
            if ($resumeAccum === 0) {
                $curLaps = [['phase' => $curPhase, 'at_ms' => $nowMs, 'elapsed_ms' => 0, 'by' => $actorName]];
            }
            $rosterArr['event_timer'] = [
                'status' => 'running',
                'mode' => $curMode,
                'duration_minutes' => $curDurationMin,
                'phase' => $curPhase,
                'laps' => $curLaps,
                'started_at_ms' => $nowMs,
                'accumulated_ms' => $resumeAccum,
                'stopped_at_ms' => null,
                'note' => $cleanNote !== '' ? $cleanNote : (string) ($existingTimer['note'] ?? ''),
                'started_by' => (int) ($caller['id'] ?? 1),
                'started_by_name' => $actorName,
                'updated_by' => (int) ($caller['id'] ?? 1),
                'updated_by_name' => $actorName,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $logSummary = "{$actorName} " . ($resumeAccum > 0 ? 'resumed' : 'started') . " live timer ({$curPhase}) for {$evTitle}";
            $toastMsg = ($resumeAccum > 0 ? "Timer resumed" : "Timer started") . " for {$evTitle} — now Ongoing.";
        } elseif ($timerAction === 'pause') {
            $rosterArr['event_timer'] = [
                'status' => 'paused',
                'mode' => $curMode,
                'duration_minutes' => $curDurationMin,
                'phase' => $curPhase,
                'laps' => $curLaps,
                'started_at_ms' => null,
                'accumulated_ms' => $curAccumMs,
                'stopped_at_ms' => null,
                'note' => $cleanNote !== '' ? $cleanNote : (string) ($existingTimer['note'] ?? ''),
                'started_by' => $existingTimer['started_by'] ?? (int) ($caller['id'] ?? 1),
                'started_by_name' => (string) ($existingTimer['started_by_name'] ?? $actorName),
                'updated_by' => (int) ($caller['id'] ?? 1),
                'updated_by_name' => $actorName,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $logSummary = "{$actorName} paused live timer for {$evTitle}" . ($cleanNote !== '' ? " — {$cleanNote}" : '');
            $toastMsg = "Timer paused for {$evTitle}.";
        } elseif ($timerAction === 'extend') {
            $delta = $deltaMinIn !== 0 ? $deltaMinIn : 15;
            $nextDurationMin = max(5, min(14400, (int) ($existingTimer['duration_minutes'] ?? $curDurationMin) + $delta));
            $nextStatus = $existingTimer ? (string) ($existingTimer['status'] ?? 'running') : 'running';
            if (!in_array($nextStatus, ['running', 'paused', 'idle'], true)) {
                $nextStatus = 'running';
            }
            $rosterArr['event_timer'] = [
                'status' => $nextStatus,
                'mode' => 'countdown',
                'duration_minutes' => $nextDurationMin,
                'phase' => $curPhase,
                'laps' => $curLaps,
                'started_at_ms' => $nextStatus === 'running' ? $nowMs : null,
                'accumulated_ms' => $curAccumMs,
                'stopped_at_ms' => null,
                'note' => $cleanNote !== '' ? $cleanNote : (string) ($existingTimer['note'] ?? ''),
                'started_by' => $existingTimer['started_by'] ?? (int) ($caller['id'] ?? 1),
                'started_by_name' => (string) ($existingTimer['started_by_name'] ?? $actorName),
                'updated_by' => (int) ($caller['id'] ?? 1),
                'updated_by_name' => $actorName,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $signStr = $delta > 0 ? "+{$delta}m" : "{$delta}m";
            $logSummary = "{$actorName} adjusted {$evTitle} timer by {$signStr} (now {$nextDurationMin}m)" . ($cleanNote !== '' ? " — {$cleanNote}" : '');
            $toastMsg = "Timer adjusted by {$signStr} for {$evTitle}.";
        } elseif ($timerAction === 'set_phase') {
            $curLaps[] = [
                'phase' => $curPhase,
                'at_ms' => $nowMs,
                'elapsed_ms' => $curAccumMs,
                'by' => $actorName,
            ];
            if (count($curLaps) > 25) {
                $curLaps = array_slice($curLaps, -25);
            }
            $nextStatus = $existingTimer ? (string) ($existingTimer['status'] ?? 'running') : 'running';
            $rosterArr['event_timer'] = [
                'status' => $nextStatus,
                'mode' => $curMode,
                'duration_minutes' => $curDurationMin,
                'phase' => $curPhase,
                'laps' => $curLaps,
                'started_at_ms' => $nextStatus === 'running' ? $nowMs : null,
                'accumulated_ms' => $curAccumMs,
                'stopped_at_ms' => $existingTimer['stopped_at_ms'] ?? null,
                'note' => $cleanNote !== '' ? $cleanNote : (string) ($existingTimer['note'] ?? ''),
                'started_by' => $existingTimer['started_by'] ?? (int) ($caller['id'] ?? 1),
                'started_by_name' => (string) ($existingTimer['started_by_name'] ?? $actorName),
                'updated_by' => (int) ($caller['id'] ?? 1),
                'updated_by_name' => $actorName,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $logSummary = "{$actorName} switched {$evTitle} phase to {$curPhase}";
            $toastMsg = "Phase updated to {$curPhase} for {$evTitle}.";
        } elseif ($timerAction === 'stop') {
            $rosterArr['event_timer'] = [
                'status' => 'stopped',
                'mode' => $curMode,
                'duration_minutes' => $curDurationMin,
                'phase' => $curPhase,
                'laps' => $curLaps,
                'started_at_ms' => null,
                'accumulated_ms' => $curAccumMs,
                'stopped_at_ms' => $nowMs,
                'note' => $cleanNote !== '' ? $cleanNote : (string) ($existingTimer['note'] ?? ''),
                'started_by' => $existingTimer['started_by'] ?? (int) ($caller['id'] ?? 1),
                'started_by_name' => (string) ($existingTimer['started_by_name'] ?? $actorName),
                'updated_by' => (int) ($caller['id'] ?? 1),
                'updated_by_name' => $actorName,
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            $logSummary = "{$actorName} stopped live timer for {$evTitle} — marked Ended" . ($cleanNote !== '' ? " — {$cleanNote}" : '');
            $toastMsg = "Timer stopped for {$evTitle} — moved to Ended.";
        }

        $pdo->prepare("UPDATE `events` SET `assigned_roster_json` = ? WHERE `id` = ?")
            ->execute([json_encode($rosterArr), $realEventId]);

        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) ($caller['id'] ?? 1),
            (string) ($caller['role'] ?? 'admin'),
            'event_timer_' . $timerAction,
            $logSummary,
            ['timer_action' => $timerAction, 'event_timer' => $rosterArr['event_timer'] ?? null]
        );

        echo json_encode([
            'ok' => true,
            'fast_timer' => true,
            'event_id' => $realEventId,
            'event_timer' => $rosterArr['event_timer'] ?? null,
            'message' => $toastMsg,
        ]);
        exit;
    }

    if ($action === 'approve_event_security_manager') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('approve_event_security_manager', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $noteIn = trim((string) ($_POST['note'] ?? $jsonBody['note'] ?? ''));
        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        $evChk = $pdo->prepare("SELECT `id`, `title`, `security_manager`, `security_manager_approved`, `is_active` FROM `events` WHERE `id` = ? OR CRC32(`id`) = ? LIMIT 1");
        $evChk->execute([$evIdIn, $evIdIn]);
        $evRow = $evChk->fetch(PDO::FETCH_ASSOC);
        if (!$evRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Event not found.']);
            exit;
        }
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $isAdminApprover = in_array($callerRole, ['admin', 'administrator', 'manager'], true);
        if (((int) ($evRow['is_active'] ?? 1) === 0) && !$isAdminApprover) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'This event is currently disabled. Only an Administrator can re-enable or delete it.']);
            exit;
        }
        $assignedSm = trim((string) ($evRow['security_manager'] ?? ''));
        $hasSpecificSm = !isPlaceholderLeadershipValue($assignedSm);
        $callerFull = trim((string) ($caller['full_name'] ?? ''));
        $callerUser = trim((string) ($caller['username'] ?? ''));
        if (!$isAdminApprover && $hasSpecificSm && strcasecmp($callerFull, $assignedSm) !== 0 && strcasecmp($callerUser, $assignedSm) !== 0) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => "Only the assigned Security Manager ({$assignedSm}) or an Administrator can approve this support request."]);
            exit;
        }
        $realEventId = (string) $evRow['id'];
        $evTitle = (string) ($evRow['title'] ?? ('Event #' . $realEventId));
        $approverName = $callerFull !== '' ? $callerFull : ($callerUser !== '' ? $callerUser : 'Security Manager');
        $updSm = $hasSpecificSm ? $assignedSm : $approverName;

        $pdo->prepare("
            UPDATE `events`
            SET `security_manager` = ?, `security_manager_approved` = 1, `security_manager_approved_by` = ?, `security_manager_approved_at` = NOW(), `security_manager_approval_note` = ?
            WHERE `id` = ?
        ")->execute([
            $updSm,
            (int) ($caller['id'] ?? 1),
            $noteIn !== '' ? substr($noteIn, 0, 255) : null,
            $realEventId,
        ]);

        $newStatus = recalculateEventDispatchStatus($pdo, $realEventId);
        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) ($caller['id'] ?? 1),
            (string) ($caller['role'] ?? 'security_manager'),
            'security_manager_approved',
            "Approved Tier 4 Support request for {$evTitle} ({$approverName}) — Support Staff selection ready" . ($noteIn !== '' ? ": {$noteIn}" : ''),
            ['dispatch_status' => $newStatus, 'security_manager_approved' => true]
        );

        echo json_encode([
            'ok' => true,
            'fast_dispatch_patch' => true,
            'event_id' => $realEventId,
            'dispatch_status' => $newStatus,
            'security_manager_approved' => true,
            'event_patch' => [
                'security_manager' => $updSm,
                'security_manager_approved' => true,
                'security_manager_approved_by' => (int) ($caller['id'] ?? 1),
                'security_manager_approved_by_name' => $approverName,
                'security_manager_approved_at' => date('Y-m-d H:i:s'),
                'security_manager_approval_note' => $noteIn !== '' ? substr($noteIn, 0, 255) : '',
                'dispatch_status' => $newStatus,
            ],
            'message' => "Tier 4 Support request approved by {$approverName} — confirm which Support Staff to deploy.",
        ]);
        exit;
    }

    if ($action === 'assign_event_support_staff') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('assign_event_support_staff', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $noteProvided = ((string) ($_POST['note_provided'] ?? $jsonBody['note_provided'] ?? '0')) === '1';
        $noteIn = trim((string) ($_POST['note'] ?? $jsonBody['note'] ?? ''));
        $allowEmpty = ((string) ($_POST['allow_empty'] ?? $jsonBody['allow_empty'] ?? '0')) === '1';
        $uIdsRaw = $_POST['user_ids'] ?? $jsonBody['user_ids'] ?? [];
        if (is_string($uIdsRaw)) {
            $uIdsRaw = json_decode($uIdsRaw, true) ?: [];
        }
        $uIds = array_values(array_unique(array_filter(array_map('intval', (array) $uIdsRaw))));
        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        if (empty($uIds) && !$allowEmpty) {
            echo json_encode(['ok' => false, 'error' => 'Select at least one Support Staff member to confirm for deployment.']);
            exit;
        }

        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event not found.',
            'Permission denied: You can only confirm Support Staff for events assigned to you.'
        );
        $callerRole = strtolower(trim((string) ($caller['role'] ?? '')));
        $isAdminCaller = in_array($callerRole, ['admin', 'administrator', 'manager'], true);
        $assignedSm = trim((string) ($evRow['security_manager'] ?? ''));
        $hasSpecificSm = !isPlaceholderLeadershipValue($assignedSm);
        $callerFull = trim((string) ($caller['full_name'] ?? ''));
        $callerUser = trim((string) ($caller['username'] ?? ''));
        $callerMatchesSm = ($callerFull !== '' && strcasecmp($callerFull, $assignedSm) === 0)
            || ($callerUser !== '' && strcasecmp($callerUser, $assignedSm) === 0);

        if (!$isAdminCaller) {
            if ($callerRole === 'security_manager' && $hasSpecificSm && !$callerMatchesSm) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => "Only the assigned Security Manager ({$assignedSm}) or an Administrator can confirm Support Staff for this event."]);
                exit;
            }
            if (in_array($callerRole, ['project_manager', 'event_coordinator'], true) && $hasSpecificSm) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => "Support Staff deployment is owned by the assigned Security Manager ({$assignedSm})."]);
                exit;
            }
        }

        $realEventId = (string) $evRow['id'];
        $evTitle = (string) ($evRow['title'] ?? ('Event #' . $realEventId));
        $approverName = $callerFull !== '' ? $callerFull : ($callerUser !== '' ? $callerUser : 'Security Manager');
        $updSm = $hasSpecificSm ? $assignedSm : ($callerRole === 'security_manager' ? $approverName : $assignedSm);

        // Preserve Tech Lead's 6 technical branches untouched; replace only support_staff in assigned_roster_json
        $rosterArr = json_decode((string) ($evRow['assigned_roster_json'] ?? ''), true);
        if (!is_array($rosterArr)) {
            $rosterArr = [
                'project_manager' => (string) ($evRow['project_manager'] ?? ''),
                'event_coordinator' => (string) ($evRow['event_coordinator'] ?? ''),
                'tech_lead' => (string) ($evRow['tech_lead'] ?? ''),
                'security_manager' => $updSm,
                'departments' => ['Video' => [], 'Sound' => [], 'Lighting' => [], 'Electrical' => [], 'Rigging' => [], 'Interpretation' => []],
                'support_staff' => [],
            ];
        }
        $rosterArr['security_manager'] = $updSm;
        $rosterArr['support_staff'] = $uIds;
        $confirmedAtStr = date('Y-m-d H:i:s');
        if (!empty($uIds)) {
            $rosterArr['support_roster_confirmed'] = true;
            $rosterArr['support_roster_confirmed_at'] = $confirmedAtStr;
            $rosterArr['support_roster_confirmed_by'] = (int) ($caller['id'] ?? 1);
            $rosterArr['support_roster_confirmed_by_name'] = $approverName;
        } else {
            $rosterArr['support_roster_confirmed'] = false;
            $rosterArr['support_roster_confirmed_at'] = null;
            $rosterArr['support_roster_confirmed_by'] = null;
            $rosterArr['support_roster_confirmed_by_name'] = '';
        }

        // Collect all technical (non-Support Staff) user IDs to keep flat assigned_technician union accurate
        $techBranchIds = [];
        foreach (['Video', 'Sound', 'Lighting', 'Electrical', 'Rigging', 'Interpretation'] as $dk) {
            foreach ((array) ($rosterArr['departments'][$dk] ?? []) as $tid) {
                $tInt = (int) $tid;
                if ($tInt > 0) $techBranchIds[] = $tInt;
            }
        }
        try {
            $nonSupSt = $pdo->prepare("SELECT `user_id` FROM `event_crew_assignments` WHERE `event_id` = ? AND `branch_dept` != 'Support Staff'");
            $nonSupSt->execute([$realEventId]);
            foreach ($nonSupSt->fetchAll(PDO::FETCH_COLUMN) as $tid) {
                $tInt = (int) $tid;
                if ($tInt > 0) $techBranchIds[] = $tInt;
            }
        } catch (Throwable $e) {}
        $techBranchIds = array_values(array_unique($techBranchIds));
        $flatUnionIds = array_values(array_unique(array_merge($techBranchIds, $uIds)));

        $cleanNote = substr($noteIn, 0, 255);
        $shouldUpdateNote = $noteProvided || $cleanNote !== '';
        $pdo->prepare("
            UPDATE `events`
            SET `security_manager` = ?,
                `security_manager_approved` = 1,
                `security_manager_approved_by` = COALESCE(`security_manager_approved_by`, ?),
                `security_manager_approved_at` = COALESCE(`security_manager_approved_at`, NOW()),
                `security_manager_approval_note` = CASE WHEN ? = 1 THEN ? ELSE `security_manager_approval_note` END,
                `assigned_roster_json` = ?,
                `assigned_technician` = ?
            WHERE `id` = ?
        ")->execute([
            $updSm,
            (int) ($caller['id'] ?? 1),
            $shouldUpdateNote ? 1 : 0,
            $cleanNote !== '' ? $cleanNote : null,
            json_encode($rosterArr),
            json_encode($flatUnionIds),
            $realEventId,
        ]);

        // Sync ONLY Support Staff rows in event_crew_assignments as immediately 'confirmed'
        $exSupSt = $pdo->prepare("SELECT `user_id` FROM `event_crew_assignments` WHERE `event_id` = ? AND `branch_dept` = 'Support Staff'");
        $exSupSt->execute([$realEventId]);
        $existingSupIds = array_map('intval', $exSupSt->fetchAll(PDO::FETCH_COLUMN));
        $removedSupIds = array_diff($existingSupIds, $uIds);
        $crcVal = (string) (is_numeric($realEventId) ? (int) $realEventId : crc32($realEventId));
        if (!empty($removedSupIds)) {
            $delSup = $pdo->prepare("DELETE FROM `event_crew_assignments` WHERE `event_id` = ? AND `branch_dept` = 'Support Staff' AND `user_id` = ?");
            $clrUserCp = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = NULL, `assigned_checkpoint_id` = NULL WHERE `id` = ? AND `assigned_checkpoint_type` = 'event_venue' AND (`assigned_checkpoint_id` = ? OR `assigned_checkpoint_id` = ?)");
            foreach ($removedSupIds as $remUid) {
                $delSup->execute([$realEventId, $remUid]);
                if (!in_array($remUid, $techBranchIds, true)) {
                    $clrUserCp->execute([$remUid, $realEventId, $crcVal]);
                }
            }
        }

        $uUpd = $pdo->prepare("UPDATE `users` SET `assigned_checkpoint_type` = 'event_venue', `assigned_checkpoint_id` = ? WHERE `id` = ?");
        $ecaUpsert = $pdo->prepare("
            INSERT INTO `event_crew_assignments` (`event_id`, `user_id`, `branch_dept`, `role_slot`, `assigned_by_id`, `confirmation_status`, `decline_reason`, `responded_at`)
            VALUES (?, ?, 'Support Staff', 'Support Crew', ?, 'confirmed', NULL, NOW())
            ON DUPLICATE KEY UPDATE
                `branch_dept` = IF(`branch_dept` = '' OR `branch_dept` = 'Support Staff', 'Support Staff', `branch_dept`),
                `confirmation_status` = 'confirmed',
                `decline_reason` = NULL,
                `responded_at` = NOW()
        ");
        foreach ($uIds as $suid) {
            $uUpd->execute([$realEventId, $suid]);
            $ecaUpsert->execute([$realEventId, $suid, (int) ($caller['id'] ?? 1)]);
        }

        // Auto-fulfill any pending ad-hoc support requests on this event once Security Manager confirms Support Staff
        if (!empty($uIds)) {
            try {
                $pdo->prepare("
                    UPDATE `event_support_requests`
                    SET `status` = 'fulfilled', `fulfilled_by_id` = ?, `assigned_user_ids_json` = ?, `fulfilled_at` = NOW()
                    WHERE `event_id` = ? AND `status` = 'pending'
                ")->execute([(int) ($caller['id'] ?? 1), json_encode($uIds), $realEventId]);
            } catch (Throwable $e) {}
        }

        $newStatus = recalculateEventDispatchStatus($pdo, $realEventId);
        $supCount = count($uIds);
        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) ($caller['id'] ?? 1),
            (string) ($caller['role'] ?? 'security_manager'),
            'security_manager_support_confirmed',
            "{$approverName} confirmed {$supCount} Tier 4 Support Staff deployment(s) for {$evTitle}" . ($noteIn !== '' ? " — {$noteIn}" : ''),
            ['assigned_user_ids' => $uIds, 'confirmed_count' => $supCount, 'dispatch_status' => $newStatus]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            [
                'ok' => true,
                'dispatch_status' => $newStatus,
                'security_manager_approved' => true,
                'support_user_ids' => $uIds,
                'message' => $supCount > 0
                    ? "Confirmed {$supCount} Support Staff member(s) for {$evTitle}."
                    : "Updated Support Staff roster for {$evTitle}.",
            ]
        ));
        exit;
    }

    if ($action === 'save_event_dept_confirmation') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('save_event_dept_confirmation', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }
        $evIdIn = trim((string) ($_POST['event_id'] ?? $jsonBody['event_id'] ?? ''));
        $deptIn = trim((string) ($_POST['department'] ?? $jsonBody['department'] ?? ''));
        $statusIn = strtolower(trim((string) ($_POST['confirmation_status'] ?? $jsonBody['confirmation_status'] ?? 'confirmed')));
        $commentIn = trim((string) ($_POST['comment'] ?? $jsonBody['comment'] ?? ''));
        if ($evIdIn === '') {
            echo json_encode(['ok' => false, 'error' => 'event_id is required.']);
            exit;
        }
        if (!in_array($statusIn, ['confirmed', 'needs_adjustment', 'commented'], true)) {
            $statusIn = 'commented';
        }
        if ($commentIn === '') {
            if ($statusIn === 'confirmed') {
                $commentIn = 'Confirmed department staffing readiness.';
            } else {
                echo json_encode(['ok' => false, 'error' => 'Please enter a comment or confirmation note.']);
                exit;
            }
        }
        if ($deptIn === '') {
            $deptIn = trim((string) ($caller['department'] ?? 'General')) ?: 'General';
        }
        $evRow = fetchAuthorizedEventOrFail(
            $pdo,
            $evIdIn,
            $caller,
            'Event not found.',
            'Permission denied: You can only confirm departments for events assigned to you.'
        );
        $realEventId = (string) $evRow['id'];
        $evTitle = (string) ($evRow['title'] ?? ('Event #' . $realEventId));

        $insEdc = $pdo->prepare("
            INSERT INTO `event_dept_confirmations` (`event_id`, `user_id`, `department`, `confirmation_status`, `comment`)
            VALUES (?, ?, ?, ?, ?)
        ");
        $insEdc->execute([$realEventId, (int) $caller['id'], substr($deptIn, 0, 64), $statusIn, $commentIn]);

        $statusLabel = $statusIn === 'confirmed' ? 'Confirmed' : ($statusIn === 'needs_adjustment' ? 'Needs Adjustment' : 'Commented');
        logEventDispatchAction(
            $pdo,
            $realEventId,
            (int) $caller['id'],
            (string) ($caller['role'] ?? 'tech_lead'),
            'dept_techlead_confirmation',
            "{$caller['full_name']} ({$deptIn} Tech Lead) [{$statusLabel}] on {$evTitle}: " . substr($commentIn, 0, 120),
            ['department' => $deptIn, 'confirmation_status' => $statusIn]
        );

        echo json_encode(array_merge(
            buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId),
            ['ok' => true, 'message' => "{$deptIn} confirmation & comment saved."]
        ));
        exit;
    }

    // =========================================================================
    // LEAVE REQUESTS MODULE — 4-STEP FLOW (Tech → Tech Lead → CTO → HR) + CRUD
    // =========================================================================
    $getLeaveRoleFlags = static function (?array $caller): array {
        $r = strtolower(trim((string) ($caller['role'] ?? 'user')));
        $isAdmin    = in_array($r, ['admin', 'administrator'], true);
        $isTechLead = in_array($r, ['tech_lead', 'technical_lead'], true);
        $isStockMgr = in_array($r, ['stock_manager', 'site_manager'], true);
        $isGateCtrl = ($r === 'stock_controller');
        $isCto      = in_array($r, ['cto', 'executive', 'director'], true);
        $isHr       = in_array($r, ['hr', 'hr_manager', 'human_resources'], true);
        $isManager  = ($r === 'manager');
        return [
            'role' => $r,
            'is_admin' => $isAdmin,
            'is_tech_lead' => $isTechLead,
            'is_stock_manager' => $isStockMgr,
            'is_gate_controller' => $isGateCtrl,
            'is_cto' => $isCto,
            'is_hr' => $isHr,
            'is_manager' => $isManager,
            'can_manage_policy' => $isAdmin || $isHr,
            'can_apply_for_others' => $isAdmin || $isHr,
            'can_see_all' => $isAdmin || $isCto || $isHr || $isManager,
        ];
    };

    $parseLeaveApproverIds = static function (?string $csv, int $primaryId = 0): array {
        $out = [];
        if ($csv !== null && trim($csv) !== '') {
            foreach (explode(',', $csv) as $tok) {
                $n = (int) trim($tok);
                if ($n > 0 && !in_array($n, $out, true)) {
                    $out[] = $n;
                }
            }
        }
        if ($primaryId > 0 && !in_array($primaryId, $out, true)) {
            array_unshift($out, $primaryId);
        }
        return $out;
    };

    $buildLeaveRequestsPayload = static function (PDO $pdo, array $caller) use ($getLeaveRoleFlags, $parseLeaveApproverIds): array {
        ensureLeaveRequestsSchema($pdo);
        $flags = $getLeaveRoleFlags($caller);
        $callerId = (int) ($caller['id'] ?? 0);
        $callerDeptLow = strtolower(trim((string) ($caller['department'] ?? '')));
        $currentYear = (int) date('Y');

        $leaveTypes = getActiveLeaveTypes($pdo, true);
        $allowancesMap = [];
        $typeIdToName = [];
        foreach ($leaveTypes as $lt) {
            $allowancesMap[(string) $lt['name']] = (float) $lt['annual_days'];
            $typeIdToName[(int) $lt['id']] = (string) $lt['name'];
        }

        // Tech Leads & Stock Managers lists (with departments)
        $tlRows = $pdo->query("SELECT `id`, `full_name`, `department`, `email`, `role` FROM `users` WHERE `is_active` = 1 AND LOWER(`role`) IN ('tech_lead', 'technical_lead') ORDER BY `department` ASC, `full_name` ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $techLeads = array_map(static fn($t) => [
            'id' => (int) $t['id'],
            'full_name' => (string) $t['full_name'],
            'department' => trim((string) ($t['department'] ?? 'General')) ?: 'General',
            'email' => (string) ($t['email'] ?? ''),
            'role' => strtolower((string) ($t['role'] ?? 'tech_lead')),
        ], $tlRows);

        $smRows = $pdo->query("SELECT `id`, `full_name`, `department`, `email`, `role` FROM `users` WHERE `is_active` = 1 AND LOWER(`role`) IN ('stock_manager', 'site_manager') ORDER BY `department` ASC, `full_name` ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $stockManagers = array_map(static fn($s) => [
            'id' => (int) $s['id'],
            'full_name' => (string) $s['full_name'],
            'department' => trim((string) ($s['department'] ?? 'Warehouse')) ?: 'Warehouse',
            'email' => (string) ($s['email'] ?? ''),
            'role' => strtolower((string) ($s['role'] ?? 'stock_manager')),
        ], $smRows);

        $approverNameById = [];
        foreach (array_merge($techLeads, $stockManagers) as $ap) {
            $approverNameById[(int) $ap['id']] = (string) $ap['full_name'];
        }
        foreach ($pdo->query("SELECT `id`, `full_name` FROM `users`")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $au) {
            $approverNameById[(int) $au['id']] = (string) $au['full_name'];
        }

        // Balance adjustments for current year
        $adjRows = $pdo->query("
            SELECT lba.*, u.full_name AS user_name, u.department AS user_dept, lt.name AS leave_type_name, cu.full_name AS created_by_name
            FROM `leave_balance_adjustments` lba
            LEFT JOIN `users` u ON u.id = lba.user_id
            LEFT JOIN `leave_types` lt ON lt.id = lba.leave_type_id
            LEFT JOIN `users` cu ON cu.id = lba.created_by
            ORDER BY lba.leave_year DESC, lba.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $adjByUserType = [];
        $adjustmentsOut = [];
        foreach ($adjRows as $ar) {
            $auid = (int) $ar['user_id'];
            $ltName = (string) ($ar['leave_type_name'] ?: ($typeIdToName[(int) $ar['leave_type_id']] ?? ''));
            if ((int) $ar['leave_year'] === $currentYear && $ltName !== '') {
                $adjByUserType[$auid][$ltName] = (float) ($adjByUserType[$auid][$ltName] ?? 0) + (float) $ar['delta_days'];
            }
            if ($flags['can_manage_policy'] || $auid === $callerId) {
                $adjustmentsOut[] = [
                    'id' => (int) $ar['id'],
                    'user_id' => $auid,
                    'user_name' => (string) ($ar['user_name'] ?? ('Staff #' . $auid)),
                    'user_department' => (string) ($ar['user_dept'] ?? ''),
                    'leave_type_id' => (int) $ar['leave_type_id'],
                    'leave_type_name' => $ltName,
                    'leave_year' => (int) $ar['leave_year'],
                    'delta_days' => (float) $ar['delta_days'],
                    'note' => (string) ($ar['note'] ?? ''),
                    'created_by_name' => (string) ($ar['created_by_name'] ?? ''),
                    'created_at' => (string) ($ar['created_at'] ?? ''),
                ];
            }
        }

        // Approved days used per user per leave type in current year
        $yearStart = $currentYear . '-01-01';
        $usedByUser = [];
        $usedSt = $pdo->prepare("SELECT `user_id`, `leave_type`, SUM(`days_count`) AS `used` FROM `leave_requests` WHERE `status` = 'approved' AND `start_date` >= ? GROUP BY `user_id`, `leave_type`");
        $usedSt->execute([$yearStart]);
        foreach ($usedSt->fetchAll(PDO::FETCH_ASSOC) as $uRow) {
            $usedByUser[(int) $uRow['user_id']][(string) $uRow['leave_type']] = (float) $uRow['used'];
        }

        $computeBalancesForUser = static function (int $uid) use ($leaveTypes, $usedByUser, $adjByUserType): array {
            $out = [];
            foreach ($leaveTypes as $lt) {
                if ((int) ($lt['is_active'] ?? 1) !== 1) continue;
                $type = (string) $lt['name'];
                $base = (float) $lt['annual_days'];
                $adj = (float) ($adjByUserType[$uid][$type] ?? 0);
                $total = max(0.0, round($base + $adj, 1));
                $used = (float) ($usedByUser[$uid][$type] ?? 0);
                $remaining = max(0.0, round($total - $used, 1));
                $out[] = [
                    'leave_type_id' => (int) $lt['id'],
                    'leave_type' => $type,
                    'icon_key' => (string) ($lt['icon_key'] ?? 'calendar'),
                    'base_total' => $base,
                    'adjustment' => $adj,
                    'total' => $total,
                    'used' => $used,
                    'remaining' => $remaining,
                ];
            }
            return $out;
        };

        $sql = "
            SELECT lr.*,
                   u.full_name AS emp_name,
                   u.username AS emp_username,
                   u.email AS emp_email,
                   u.phone AS emp_phone,
                   u.department AS emp_dept,
                   u.role AS emp_role,
                   u.profile_image AS emp_image,
                   (SELECT ub.badge_code FROM `user_badges` ub WHERE ub.user_id = lr.user_id ORDER BY ub.id DESC LIMIT 1) AS emp_badge,
                   u.created_at AS emp_joined_at,
                   tlu.full_name AS assigned_tech_lead_name,
                   tlu.department AS assigned_tech_lead_dept,
                   tla.full_name AS tech_lead_approver_name,
                   ctoa.full_name AS cto_approver_name,
                   hra.full_name AS hr_approver_name,
                   hu.full_name AS handover_user_name,
                   ru.full_name AS reviewer_name
            FROM `leave_requests` lr
            LEFT JOIN `users` u ON u.id = lr.user_id
            LEFT JOIN `users` tlu ON tlu.id = lr.tech_lead_user_id
            LEFT JOIN `users` tla ON tla.id = lr.tech_lead_approved_by
            LEFT JOIN `users` ctoa ON ctoa.id = lr.cto_approved_by
            LEFT JOIN `users` hra ON hra.id = lr.hr_approved_by
            LEFT JOIN `users` hu ON hu.id = lr.handover_to_user_id
            LEFT JOIN `users` ru ON ru.id = lr.reviewed_by
        ";
        $params = [];
        if (!$flags['can_see_all']) {
            if ($flags['is_tech_lead']) {
                $sql .= " WHERE (lr.user_id = ? OR lr.tech_lead_user_id = ? OR FIND_IN_SET(?, COALESCE(lr.tech_lead_user_ids, '')) > 0 OR (lr.tech_lead_user_id IS NULL AND LOWER(u.department) = ?)) ";
                $params = [$callerId, $callerId, $callerId, $callerDeptLow];
            } elseif ($flags['is_stock_manager']) {
                $sql .= " WHERE (lr.user_id = ? OR lr.tech_lead_user_id = ? OR FIND_IN_SET(?, COALESCE(lr.tech_lead_user_ids, '')) > 0 OR LOWER(COALESCE(u.role, '')) = 'stock_controller') ";
                $params = [$callerId, $callerId, $callerId];
            } else {
                $sql .= " WHERE lr.user_id = ? ";
                $params = [$callerId];
            }
        }
        $sql .= " ORDER BY FIELD(lr.status, 'pending_tech_lead', 'pending', 'pending_cto', 'pending_hr', 'approved', 'rejected'), lr.created_at DESC, lr.id DESC";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        // Overlapping leaves for coverage indicator
        $covRows = $pdo->query("
            SELECT lr.id, lr.user_id, lr.start_date, lr.end_date, u.department
            FROM `leave_requests` lr
            LEFT JOIN `users` u ON u.id = lr.user_id
            WHERE lr.status IN ('pending', 'pending_tech_lead', 'pending_cto', 'pending_hr', 'approved')
        ")->fetchAll(PDO::FETCH_ASSOC);

        $counts = [
            'pending' => 0,
            'pending_tech_lead' => 0,
            'pending_cto' => 0,
            'pending_hr' => 0,
            'approved' => 0,
            'rejected' => 0,
            'all' => 0,
        ];
        $pendingStages = ['pending_tech_lead', 'pending_cto', 'pending_hr'];
        $requests = [];
        $seenRequestIds = [];
        $nowMs = (int) round(microtime(true) * 1000);

        foreach ($rows as $r) {
            $rowId = (int) ($r['id'] ?? 0);
            if ($rowId <= 0 || isset($seenRequestIds[$rowId])) {
                continue;
            }
            $seenRequestIds[$rowId] = true;
            $stKey = strtolower((string) ($r['status'] ?? 'pending_tech_lead'));
            if ($stKey === 'pending') $stKey = 'pending_tech_lead';
            if (!isset($counts[$stKey])) $stKey = 'pending_tech_lead';
            $counts[$stKey]++;
            if (in_array($stKey, $pendingStages, true)) {
                $counts['pending']++;
            }
            $counts['all']++;

            $uid = (int) $r['user_id'];
            $empDept = trim((string) ($r['emp_dept'] ?? 'General')) ?: 'General';
            $empDeptLow = strtolower($empDept);
            $empName = (string) ($r['emp_name'] ?: ('Staff #' . $uid));
            $leaveType = (string) ($r['leave_type'] ?: 'Vacation');
            $daysCount = (float) ($r['days_count'] ?? 1);
            $baseAllowance = (float) ($allowancesMap[$leaveType] ?? 10);
            $adjDays = (float) ($adjByUserType[$uid][$leaveType] ?? 0);
            $effectiveAllowance = max(0.0, round($baseAllowance + $adjDays, 1));
            $used = (float) ($usedByUser[$uid][$leaveType] ?? 0);
            $remainingNow = max(0.0, round($effectiveAllowance - $used, 1));
            $remainingAfter = $stKey === 'approved'
                ? $remainingNow
                : max(0.0, round($remainingNow - $daysCount, 1));

            $overlaps = 0;
            foreach ($covRows as $cr) {
                if ((int) $cr['id'] === (int) $r['id']) continue;
                if ((int) $cr['user_id'] === $uid) continue;
                if (strtolower(trim((string) ($cr['department'] ?? ''))) !== $empDeptLow) continue;
                if ($cr['start_date'] <= $r['end_date'] && $cr['end_date'] >= $r['start_date']) {
                    $overlaps++;
                }
            }
            $teamCoverage = $overlaps >= 2 ? 'Tight' : 'OK';

            $empRoleLow = strtolower(trim((string) ($r['emp_role'] ?? 'staff')));
            $isGateCtrlReq = ($empRoleLow === 'stock_controller');
            $step2RoleTitle = $isGateCtrlReq ? 'Stock Manager' : 'Tech Lead';

            $assignedTlId = (int) ($r['tech_lead_user_id'] ?? 0);
            $assignedApproverIds = $parseLeaveApproverIds($r['tech_lead_user_ids'] ?? null, $assignedTlId);
            $assignedApproverNames = [];
            foreach ($assignedApproverIds as $aid) {
                if (!empty($approverNameById[$aid])) {
                    $assignedApproverNames[] = $approverNameById[$aid];
                }
            }
            $assignedTlName = count($assignedApproverNames) > 0
                ? implode(' & ', $assignedApproverNames)
                : (string) ($r['assigned_tech_lead_name'] ?: '');
            if ($assignedTlName === '') {
                if ($isGateCtrlReq) {
                    foreach ($stockManagers as $sm) {
                        if (strtolower($sm['department']) === $empDeptLow) {
                            $assignedTlName = $sm['full_name'];
                            break;
                        }
                    }
                    if ($assignedTlName === '' && !empty($stockManagers[0]['full_name'])) {
                        $assignedTlName = $stockManagers[0]['full_name'];
                    }
                } else {
                    foreach ($techLeads as $tl) {
                        if (strtolower($tl['department']) === $empDeptLow) {
                            $assignedTlName = $tl['full_name'];
                            break;
                        }
                    }
                }
            }
            $reportsTo = $assignedTlName ?: ($isGateCtrlReq ? 'Stock Manager' : 'Operations Admin');

            // Stage-specific approval authorization
            $canApproveNow = false;
            $nextStepLabel = '';
            $stageLabel = 'Pending';
            $callerIsAssignedApprover = in_array($callerId, $assignedApproverIds, true);
            if ($stKey === 'pending_tech_lead') {
                $stageLabel = $isGateCtrlReq ? 'Awaiting Stock Manager' : 'Awaiting Tech Lead';
                $nextStepLabel = 'Confirm (Send to CTO)';
                $canApproveNow = $flags['is_admin']
                    || ($flags['is_tech_lead'] && ($callerIsAssignedApprover || (empty($assignedApproverIds) && !$isGateCtrlReq && $empDeptLow === $callerDeptLow)))
                    || ($flags['is_stock_manager'] && ($callerIsAssignedApprover || ($isGateCtrlReq && empty($assignedApproverIds))));
            } elseif ($stKey === 'pending_cto') {
                $stageLabel = 'Awaiting CTO';
                $nextStepLabel = 'Confirm (Send to HR)';
                $canApproveNow = $flags['is_admin'] || $flags['is_cto'];
            } elseif ($stKey === 'pending_hr') {
                $stageLabel = 'Awaiting HR';
                $nextStepLabel = 'Final Approve (HR)';
                $canApproveNow = $flags['is_admin'] || $flags['is_hr'];
            } elseif ($stKey === 'approved') {
                $stageLabel = 'Approved';
            } elseif ($stKey === 'rejected') {
                $rejStg = strtolower((string) ($r['rejected_stage'] ?? ''));
                $stageLabel = $rejStg === 'tech_lead' ? "Rejected ({$step2RoleTitle})" : ($rejStg === 'cto' ? 'Rejected (CTO)' : ($rejStg === 'hr' ? 'Rejected (HR)' : 'Rejected'));
            }

            $canEdit = $flags['is_admin'] || $flags['is_hr'] || ($uid === $callerId && $stKey === 'pending_tech_lead');
            $canDelete = $flags['is_admin'] || $flags['is_hr'] || ($uid === $callerId && $stKey === 'pending_tech_lead');
            $canManageTimer = $flags['is_admin']
                || $flags['is_hr']
                || ($flags['is_tech_lead'] && ($callerIsAssignedApprover || (empty($assignedApproverIds) && $empDeptLow === $callerDeptLow)))
                || ($flags['is_stock_manager'] && ($callerIsAssignedApprover || $isGateCtrlReq));

            $defaultStartSql = ((string) $r['start_date']) . ' 00:00:00';
            $isHalfDayRow = (int) ($r['is_half_day'] ?? 0) === 1;
            $timerStartSql = !empty($r['timer_start_at']) ? (string) $r['timer_start_at'] : $defaultStartSql;
            $timerStartEpoch = strtotime($timerStartSql) ?: (strtotime($defaultStartSql) ?: time());
            if (!empty($r['timer_end_at'])) {
                $timerEndSql = (string) $r['timer_end_at'];
            } elseif ($isHalfDayRow) {
                $timerEndSql = date('Y-m-d H:i:s', $timerStartEpoch + (12 * 3600));
            } else {
                $timerEndSql = ((string) $r['end_date']) . ' 23:59:59';
            }
            $timerEndEpoch = strtotime($timerEndSql) ?: ($timerStartEpoch + 86399);
            if ($timerEndEpoch <= $timerStartEpoch) {
                $timerEndEpoch = $timerStartEpoch + ($isHalfDayRow ? (12 * 3600) : 86399);
                $timerEndSql = date('Y-m-d H:i:s', $timerEndEpoch);
            }
            $timerIsCustom = ((int) ($r['timer_custom_start'] ?? 0) === 1) || ($timerStartSql !== $defaultStartSql);

            $requests[] = [
                'id' => (int) $r['id'],
                'user_id' => $uid,
                'employee_name' => $empName,
                'employee_initials' => computeInitials($empName),
                'employee_username' => (string) ($r['emp_username'] ?? ''),
                'employee_email' => (string) ($r['emp_email'] ?? ''),
                'employee_phone' => (string) ($r['emp_phone'] ?? ''),
                'employee_department' => $empDept,
                'employee_role' => (string) ($r['emp_role'] ?? 'staff'),
                'employee_role_display' => formatRoleDisplay((string) ($r['emp_role'] ?? 'staff')),
                'employee_image_url' => resolveProfileImageUrl($r['emp_image'] ?? null),
                'employee_badge_code' => formatRewBadgeCode($uid, $r['emp_badge'] ?? null),
                'employee_joined_at' => (string) ($r['emp_joined_at'] ?? ''),
                'reports_to' => $reportsTo,
                'step2_role_title' => $step2RoleTitle,
                'tech_lead_user_id' => $assignedTlId > 0 ? $assignedTlId : null,
                'assigned_approver_ids' => $assignedApproverIds,
                'assigned_approver_names' => $assignedApproverNames,
                'assigned_tech_lead_name' => $assignedTlName,
                'leave_type' => $leaveType,
                'start_date' => (string) $r['start_date'],
                'end_date' => (string) $r['end_date'],
                'days_count' => $daysCount,
                'is_half_day' => (int) ($r['is_half_day'] ?? 0) === 1,
                'handover_to_user_id' => $r['handover_to_user_id'] !== null ? (int) $r['handover_to_user_id'] : null,
                'handover_to_name' => (string) ($r['handover_user_name'] ?: ($r['handover_to_name'] ?? '')),
                'reason' => (string) ($r['reason'] ?? ''),
                'status' => $stKey,
                'stage_label' => $stageLabel,
                'is_pending' => in_array($stKey, $pendingStages, true),
                'can_approve_now' => $canApproveNow,
                'next_step_label' => $nextStepLabel,
                'can_edit' => $canEdit,
                'can_delete' => $canDelete,
                'can_reopen' => ($flags['is_admin'] || $flags['is_hr']) && in_array($stKey, ['approved', 'rejected'], true),
                'tech_lead_approver_name' => (string) ($r['tech_lead_approver_name'] ?? ''),
                'tech_lead_approved_at' => $r['tech_lead_approved_at'] ?? null,
                'tech_lead_note' => (string) ($r['tech_lead_note'] ?? ''),
                'cto_approver_name' => (string) ($r['cto_approver_name'] ?? ''),
                'cto_approved_at' => $r['cto_approved_at'] ?? null,
                'cto_note' => (string) ($r['cto_note'] ?? ''),
                'hr_approver_name' => (string) ($r['hr_approver_name'] ?? ''),
                'hr_approved_at' => $r['hr_approved_at'] ?? null,
                'hr_note' => (string) ($r['hr_note'] ?? ''),
                'rejected_stage' => (string) ($r['rejected_stage'] ?? ''),
                'reviewer_name' => (string) ($r['reviewer_name'] ?? ''),
                'reviewed_at' => $r['reviewed_at'] ?? null,
                'review_note' => (string) ($r['review_note'] ?? ''),
                'created_at' => (string) ($r['created_at'] ?? ''),
                'allowance_total' => $effectiveAllowance,
                'used_days' => $used,
                'balance_remaining' => $remainingNow,
                'balance_after_approval' => $remainingAfter,
                'balances' => $computeBalancesForUser($uid),
                'team_coverage' => $teamCoverage,
                'overlapping_count' => $overlaps,
                'timer_start_at' => $timerStartSql,
                'timer_end_at' => $timerEndSql,
                'timer_start_ts' => $timerStartEpoch * 1000,
                'timer_end_ts' => $timerEndEpoch * 1000,
                'timer_start_time' => substr($timerStartSql, 11, 5),
                'timer_is_custom' => $timerIsCustom,
                'can_manage_timer' => $canManageTimer,
            ];
        }

        // Role-specific actionable pending count for sidebar badge
        $actionableCount = 0;
        if ($flags['is_admin']) {
            $actionableCount = $counts['pending'];
        } elseif ($flags['is_tech_lead'] || $flags['is_stock_manager']) {
            foreach ($requests as $rq) {
                if ($rq['status'] === 'pending_tech_lead' && $rq['can_approve_now']) $actionableCount++;
            }
        } elseif ($flags['is_cto']) {
            $actionableCount = $counts['pending_cto'];
        } elseif ($flags['is_hr']) {
            $actionableCount = $counts['pending_hr'];
        } else {
            $actionableCount = $counts['pending'];
        }

        return [
            'ok' => true,
            'server_now_ms' => $nowMs,
            'requests' => $requests,
            'counts' => $counts,
            'actionable_count' => $actionableCount,
            'can_approve' => $flags['is_admin'] || $flags['is_tech_lead'] || $flags['is_stock_manager'] || $flags['is_cto'] || $flags['is_hr'],
            'permissions' => $flags,
            'leave_types' => array_map(static fn($lt) => [
                'id' => (int) $lt['id'],
                'name' => (string) $lt['name'],
                'annual_days' => (float) $lt['annual_days'],
                'icon_key' => (string) ($lt['icon_key'] ?? 'calendar'),
                'color_hex' => (string) ($lt['color_hex'] ?? '#2A835F'),
                'is_active' => (int) ($lt['is_active'] ?? 1) === 1,
                'sort_order' => (int) ($lt['sort_order'] ?? 10),
            ], $leaveTypes),
            'balance_adjustments' => $adjustmentsOut,
            'tech_leads' => $techLeads,
            'stock_managers' => $stockManagers,
            'allowances' => $allowancesMap,
            'my_balances' => $computeBalancesForUser($callerId),
        ];
    };

    if ($action === 'list_leave_requests') {
        $caller = getCallerUser($pdo);
        if ($caller === null) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        echo json_encode($buildLeaveRequestsPayload($pdo, $caller));
        exit;
    }

    if ($action === 'save_leave_request') {
        $caller = getCallerUser($pdo);
        if ($caller === null) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $flags = $getLeaveRoleFlags($caller);
        $callerId = (int) $caller['id'];
        $editId = (int) ($_POST['request_id'] ?? $jsonBody['request_id'] ?? 0);

        $leaveTypes = getActiveLeaveTypes($pdo, true);
        $validNames = array_map(static fn($lt) => (string) $lt['name'], $leaveTypes);
        $leaveType = trim((string) ($_POST['leave_type'] ?? $jsonBody['leave_type'] ?? ($validNames[0] ?? 'Vacation')));
        if (!in_array($leaveType, $validNames, true) && !empty($validNames)) {
            $leaveType = $validNames[0];
        }
        $startDate = trim((string) ($_POST['start_date'] ?? $jsonBody['start_date'] ?? ''));
        $endDate = trim((string) ($_POST['end_date'] ?? $jsonBody['end_date'] ?? $startDate));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
            echo json_encode(['ok' => false, 'error' => 'Please provide valid Start and End dates.']);
            exit;
        }
        if ($endDate < $startDate) {
            echo json_encode(['ok' => false, 'error' => 'End date cannot be earlier than start date.']);
            exit;
        }
        $isHalfDay = !empty($_POST['is_half_day']) || !empty($jsonBody['is_half_day']) ? 1 : 0;
        if ($isHalfDay && $startDate === $endDate) {
            $daysCount = 0.5;
        } else {
            $isHalfDay = 0;
            $dt1 = new DateTimeImmutable($startDate);
            $dt2 = new DateTimeImmutable($endDate);
            $daysCount = (float) ($dt1->diff($dt2)->days + 1);
        }
        $rawPrimaryApproverId = (int) ($_POST['tech_lead_user_id'] ?? $jsonBody['tech_lead_user_id'] ?? 0);
        $rawSecondaryApproverId = (int) ($_POST['secondary_tech_lead_user_id'] ?? $jsonBody['secondary_tech_lead_user_id'] ?? 0);
        $rawApproverIdsIn = $_POST['tech_lead_user_ids'] ?? $jsonBody['tech_lead_user_ids'] ?? '';
        $approverIdsRaw = [];
        if (is_array($rawApproverIdsIn)) {
            foreach ($rawApproverIdsIn as $v) {
                $n = (int) $v;
                if ($n > 0 && !in_array($n, $approverIdsRaw, true)) $approverIdsRaw[] = $n;
            }
        } elseif (is_string($rawApproverIdsIn) && trim($rawApproverIdsIn) !== '') {
            $approverIdsRaw = $parseLeaveApproverIds($rawApproverIdsIn, 0);
        }
        if ($rawPrimaryApproverId > 0 && !in_array($rawPrimaryApproverId, $approverIdsRaw, true)) {
            array_unshift($approverIdsRaw, $rawPrimaryApproverId);
        }
        if ($rawSecondaryApproverId > 0 && !in_array($rawSecondaryApproverId, $approverIdsRaw, true)) {
            $approverIdsRaw[] = $rawSecondaryApproverId;
        }
        if (empty($approverIdsRaw)) {
            echo json_encode(['ok' => false, 'error' => 'Please select at least one Step 2 approver (Tech Lead or Stock Manager).']);
            exit;
        }
        $validApproverIds = [];
        $tlChk = $pdo->prepare("SELECT `id` FROM `users` WHERE `id` = ? LIMIT 1");
        foreach ($approverIdsRaw as $candId) {
            $tlChk->execute([$candId]);
            if ($tlChk->fetchColumn()) {
                $validApproverIds[] = $candId;
            }
        }
        if (empty($validApproverIds)) {
            echo json_encode(['ok' => false, 'error' => 'Selected Step 2 approver account was not found.']);
            exit;
        }
        $techLeadUserId = $validApproverIds[0];
        $techLeadUserIdsCsv = implode(',', $validApproverIds);
        $handoverId = (int) ($_POST['handover_to_user_id'] ?? $jsonBody['handover_to_user_id'] ?? 0);
        $handoverName = null;
        if ($handoverId > 0) {
            $hSt = $pdo->prepare("SELECT `full_name` FROM `users` WHERE `id` = ? LIMIT 1");
            $hSt->execute([$handoverId]);
            $handoverName = $hSt->fetchColumn() ?: null;
        } else {
            $handoverId = null;
        }
        $reason = trim((string) ($_POST['reason'] ?? $jsonBody['reason'] ?? ''));
        if ($reason === '') {
            echo json_encode(['ok' => false, 'error' => 'Please provide a brief reason for your leave request.']);
            exit;
        }

        // Parse optional leave timer start time / datetime (defaults to 00:00 of start_date)
        $rawTimerStartAt = trim((string) ($_POST['timer_start_at'] ?? $jsonBody['timer_start_at'] ?? ''));
        $rawStartTime = trim((string) ($_POST['start_time'] ?? $jsonBody['start_time'] ?? '00:00'));
        $defaultTimerStartSql = $startDate . ' 00:00:00';
        $timerStartSql = $defaultTimerStartSql;
        if ($rawTimerStartAt !== '') {
            $normDt = str_replace('T', ' ', $rawTimerStartAt);
            if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $normDt)) {
                $parsedTs = strtotime($normDt);
                if ($parsedTs !== false) {
                    $timerStartSql = date('Y-m-d H:i:s', $parsedTs);
                }
            }
        } elseif (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $rawStartTime)) {
            $timerStartSql = $startDate . ' ' . $rawStartTime . ':00';
        }
        $timerCustomStart = ($timerStartSql !== $defaultTimerStartSql) ? 1 : 0;
        $tStartEpoch = strtotime($timerStartSql) ?: strtotime($defaultTimerStartSql);
        if ($isHalfDay) {
            $timerEndSql = date('Y-m-d H:i:s', $tStartEpoch + (12 * 3600));
        } else {
            $candEndEpoch = strtotime($endDate . ' 23:59:59') ?: ($tStartEpoch + 86399);
            if ($candEndEpoch <= $tStartEpoch) {
                $spanSec = max(86399, (int) round($daysCount * 86400) - 1);
                $candEndEpoch = $tStartEpoch + $spanSec;
            }
            $timerEndSql = date('Y-m-d H:i:s', $candEndEpoch);
        }

        if ($editId > 0) {
            $exSt = $pdo->prepare("SELECT `id`, `user_id`, `status` FROM `leave_requests` WHERE `id` = ? LIMIT 1");
            $exSt->execute([$editId]);
            $existing = $exSt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Leave request not found.']);
                exit;
            }
            $exStatus = (string) ($existing['status'] === 'pending' ? 'pending_tech_lead' : $existing['status']);
            $canEdit = $flags['is_admin'] || $flags['is_hr'] || ((int) $existing['user_id'] === $callerId && $exStatus === 'pending_tech_lead');
            if (!$canEdit) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'You can only edit your own request while it is awaiting Tech Lead confirmation.']);
                exit;
            }
            $updUserId = (int) $existing['user_id'];
            if ($flags['can_apply_for_others']) {
                $candUid = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? $updUserId);
                if ($candUid > 0) $updUserId = $candUid;
            }
            $dupChk = $pdo->prepare("
                SELECT `id`, `leave_type`, `start_date`, `end_date`
                FROM `leave_requests`
                WHERE `user_id` = ?
                  AND `id` != ?
                  AND `status` IN ('pending', 'pending_tech_lead', 'pending_cto', 'pending_hr', 'approved')
                  AND `start_date` <= ?
                  AND `end_date` >= ?
                LIMIT 1
            ");
            $dupChk->execute([$updUserId, $editId, $endDate, $startDate]);
            if ($dupRow = $dupChk->fetch(PDO::FETCH_ASSOC)) {
                echo json_encode([
                    'ok' => false,
                    'error' => "An active or approved {$dupRow['leave_type']} request ({$dupRow['start_date']} to {$dupRow['end_date']}) already overlaps these dates for this employee.",
                ]);
                exit;
            }
            $updLr = $pdo->prepare("
                UPDATE `leave_requests`
                SET `user_id` = ?, `leave_type` = ?, `start_date` = ?, `end_date` = ?, `days_count` = ?, `is_half_day` = ?, `tech_lead_user_id` = ?, `tech_lead_user_ids` = ?, `handover_to_user_id` = ?, `handover_to_name` = ?, `reason` = ?, `timer_start_at` = ?, `timer_end_at` = ?, `timer_custom_start` = ?
                WHERE `id` = ?
            ");
            $updLr->execute([$updUserId, $leaveType, $startDate, $endDate, $daysCount, $isHalfDay, $techLeadUserId, $techLeadUserIdsCsv, $handoverId, $handoverName, $reason, $timerStartSql, $timerEndSql, $timerCustomStart, $editId]);
            echo json_encode(array_merge(
                $buildLeaveRequestsPayload($pdo, $caller),
                ['id' => $editId, 'message' => 'Leave request updated.']
            ));
            exit;
        }

        $reqUserId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? $callerId);
        if (!$flags['can_apply_for_others'] || $reqUserId <= 0) {
            $reqUserId = $callerId;
        }
        $dupChkNew = $pdo->prepare("
            SELECT `id`, `leave_type`, `start_date`, `end_date`
            FROM `leave_requests`
            WHERE `user_id` = ?
              AND `status` IN ('pending', 'pending_tech_lead', 'pending_cto', 'pending_hr', 'approved')
              AND `start_date` <= ?
              AND `end_date` >= ?
            LIMIT 1
        ");
        $dupChkNew->execute([$reqUserId, $endDate, $startDate]);
        if ($dupRow = $dupChkNew->fetch(PDO::FETCH_ASSOC)) {
            echo json_encode([
                'ok' => false,
                'error' => "An active or approved {$dupRow['leave_type']} request ({$dupRow['start_date']} to {$dupRow['end_date']}) already exists for these dates.",
            ]);
            exit;
        }
        $insLr = $pdo->prepare("
            INSERT INTO `leave_requests`
                (`user_id`, `leave_type`, `start_date`, `end_date`, `days_count`, `is_half_day`, `tech_lead_user_id`, `tech_lead_user_ids`, `handover_to_user_id`, `handover_to_name`, `reason`, `status`, `timer_start_at`, `timer_end_at`, `timer_custom_start`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending_tech_lead', ?, ?, ?)
        ");
        $insLr->execute([$reqUserId, $leaveType, $startDate, $endDate, $daysCount, $isHalfDay, $techLeadUserId, $techLeadUserIdsCsv, $handoverId, $handoverName, $reason, $timerStartSql, $timerEndSql, $timerCustomStart]);
        $newId = (int) $pdo->lastInsertId();

        $reqRoleSt = $pdo->prepare("SELECT `role` FROM `users` WHERE `id` = ? LIMIT 1");
        $reqRoleSt->execute([$reqUserId]);
        $reqEmpRole = strtolower((string) ($reqRoleSt->fetchColumn() ?: ''));
        $step2DestLabel = $reqEmpRole === 'stock_controller'
            ? (count($validApproverIds) > 1 ? 'selected Stock Managers' : 'Stock Manager')
            : (count($validApproverIds) > 1 ? 'both selected Tech Leads (either can confirm)' : 'Tech Lead');

        echo json_encode(array_merge(
            $buildLeaveRequestsPayload($pdo, $caller),
            ['id' => $newId, 'message' => "Leave request submitted and sent to {$step2DestLabel} for Step 2 confirmation."]
        ));
        exit;
    }

    if ($action === 'update_leave_request_status') {
        $caller = getCallerUser($pdo);
        if ($caller === null) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $flags = $getLeaveRoleFlags($caller);
        $callerId = (int) $caller['id'];
        $callerDeptLow = strtolower(trim((string) ($caller['department'] ?? '')));

        $requestId = (int) ($_POST['request_id'] ?? $jsonBody['request_id'] ?? 0);
        $decision = strtolower(trim((string) ($_POST['decision'] ?? $jsonBody['decision'] ?? '')));
        if ($decision === 'approve') $decision = 'approved';
        if ($decision === 'reject') $decision = 'rejected';
        if ($decision === 'reopen') $decision = 'pending';
        $note = trim((string) ($_POST['review_note'] ?? $jsonBody['review_note'] ?? ''));
        $noteVal = $note !== '' ? substr($note, 0, 255) : null;

        if ($requestId <= 0 || !in_array($decision, ['approved', 'rejected', 'pending'], true)) {
            echo json_encode(['ok' => false, 'error' => 'Valid request_id and decision are required.']);
            exit;
        }
        $chkSt = $pdo->prepare("SELECT lr.*, u.department AS emp_dept, u.role AS emp_role FROM `leave_requests` lr LEFT JOIN `users` u ON u.id = lr.user_id WHERE lr.id = ? LIMIT 1");
        $chkSt->execute([$requestId]);
        $lrRow = $chkSt->fetch(PDO::FETCH_ASSOC);
        if (!$lrRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Leave request not found.']);
            exit;
        }
        $curStatus = strtolower((string) ($lrRow['status'] ?? 'pending_tech_lead'));
        if ($curStatus === 'pending') $curStatus = 'pending_tech_lead';
        $assignedTlId = (int) ($lrRow['tech_lead_user_id'] ?? 0);
        $assignedApproverIds = $parseLeaveApproverIds($lrRow['tech_lead_user_ids'] ?? null, $assignedTlId);
        $empDeptLow = strtolower(trim((string) ($lrRow['emp_dept'] ?? '')));
        $isGateCtrlReq = strtolower(trim((string) ($lrRow['emp_role'] ?? ''))) === 'stock_controller';
        $step2Label = $isGateCtrlReq ? 'Stock Manager' : 'Tech Lead';

        $canActStage = static function (string $stage) use ($flags, $assignedApproverIds, $callerId, $empDeptLow, $callerDeptLow, $isGateCtrlReq): bool {
            if ($flags['is_admin']) return true;
            if ($stage === 'pending_tech_lead') {
                $isAssigned = in_array($callerId, $assignedApproverIds, true);
                if ($flags['is_tech_lead']) {
                    return $isAssigned || (empty($assignedApproverIds) && !$isGateCtrlReq && $empDeptLow === $callerDeptLow);
                }
                if ($flags['is_stock_manager']) {
                    return $isAssigned || ($isGateCtrlReq && empty($assignedApproverIds));
                }
                return false;
            }
            if ($stage === 'pending_cto') return $flags['is_cto'];
            if ($stage === 'pending_hr') return $flags['is_hr'];
            return false;
        };

        if ($decision === 'approved') {
            if (!in_array($curStatus, ['pending_tech_lead', 'pending_cto', 'pending_hr'], true)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'This request is not currently awaiting approval.']);
                exit;
            }
            if (!$canActStage($curStatus)) {
                http_response_code(403);
                $needed = $curStatus === 'pending_tech_lead' ? "an assigned {$step2Label}" : ($curStatus === 'pending_cto' ? 'the CTO' : 'HR');
                echo json_encode(['ok' => false, 'error' => "Permission denied: This step must be confirmed by {$needed}."]);
                exit;
            }
            if ($curStatus === 'pending_tech_lead') {
                $pdo->prepare("UPDATE `leave_requests` SET `status` = 'pending_cto', `tech_lead_approved_by` = ?, `tech_lead_approved_at` = NOW(), `tech_lead_note` = ?, `manager_approved_by` = ?, `manager_approved_at` = NOW() WHERE `id` = ?")
                    ->execute([$callerId, $noteVal, $callerId, $requestId]);
                $msg = "Step 2 confirmed by {$step2Label}. Forwarded to CTO for Step 3 confirmation.";
            } elseif ($curStatus === 'pending_cto') {
                $pdo->prepare("UPDATE `leave_requests` SET `status` = 'pending_hr', `cto_approved_by` = ?, `cto_approved_at` = NOW(), `cto_note` = ? WHERE `id` = ?")
                    ->execute([$callerId, $noteVal, $requestId]);
                $msg = 'Step 3 confirmed by CTO. Forwarded to HR for final approval.';
            } else {
                $defaultStartSql = ((string) $lrRow['start_date']) . ' 00:00:00';
                $isHalfDayRow = (int) ($lrRow['is_half_day'] ?? 0) === 1;
                $rawApproveTimerStart = trim((string) ($_POST['timer_start_at'] ?? $jsonBody['timer_start_at'] ?? ''));
                $finalTimerStartSql = !empty($lrRow['timer_start_at']) ? (string) $lrRow['timer_start_at'] : $defaultStartSql;
                if ($rawApproveTimerStart !== '') {
                    $normDt = str_replace('T', ' ', $rawApproveTimerStart);
                    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $normDt)) {
                        $pTs = strtotime($normDt);
                        if ($pTs !== false) {
                            $finalTimerStartSql = date('Y-m-d H:i:s', $pTs);
                        }
                    }
                }
                $finalCustomFlag = ($finalTimerStartSql !== $defaultStartSql) ? 1 : 0;
                $fStartEpoch = strtotime($finalTimerStartSql) ?: strtotime($defaultStartSql);
                if ($isHalfDayRow) {
                    $finalTimerEndSql = date('Y-m-d H:i:s', $fStartEpoch + (12 * 3600));
                } else {
                    $candEnd = strtotime(((string) $lrRow['end_date']) . ' 23:59:59') ?: ($fStartEpoch + 86399);
                    if ($candEnd <= $fStartEpoch) {
                        $spanSec = max(86399, (int) round(((float) ($lrRow['days_count'] ?? 1)) * 86400) - 1);
                        $candEnd = $fStartEpoch + $spanSec;
                    }
                    $finalTimerEndSql = date('Y-m-d H:i:s', $candEnd);
                }
                $pdo->prepare("
                    UPDATE `leave_requests`
                    SET `status` = 'approved',
                        `hr_approved_by` = ?, `hr_approved_at` = NOW(), `hr_note` = ?,
                        `reviewed_by` = ?, `reviewed_at` = NOW(), `review_note` = ?,
                        `timer_start_at` = ?, `timer_end_at` = ?, `timer_custom_start` = ?
                    WHERE `id` = ?
                ")->execute([$callerId, $noteVal, $callerId, $noteVal, $finalTimerStartSql, $finalTimerEndSql, $finalCustomFlag, $requestId]);
                $msg = 'Step 4 final approval confirmed by HR. Leave is now Approved and timer armed for ' . date('M j, Y H:i', $fStartEpoch) . '!';
            }
        } elseif ($decision === 'rejected') {
            if (!in_array($curStatus, ['pending_tech_lead', 'pending_cto', 'pending_hr'], true)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Only pending requests can be rejected.']);
                exit;
            }
            if (!$canActStage($curStatus)) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Permission denied: You are not authorized to reject this stage.']);
                exit;
            }
            $rejStage = $curStatus === 'pending_tech_lead' ? 'tech_lead' : ($curStatus === 'pending_cto' ? 'cto' : 'hr');
            $pdo->prepare("UPDATE `leave_requests` SET `status` = 'rejected', `rejected_stage` = ?, `reviewed_by` = ?, `reviewed_at` = NOW(), `review_note` = ? WHERE `id` = ?")
                ->execute([$rejStage, $callerId, $noteVal, $requestId]);
            $msg = 'Leave request rejected.';
        } else {
            if (!$flags['is_admin'] && !$flags['is_hr']) {
                http_response_code(403);
                echo json_encode(['ok' => false, 'error' => 'Permission denied: Only Administrators or HR can reopen leave requests.']);
                exit;
            }
            $pdo->prepare("
                UPDATE `leave_requests`
                SET `status` = 'pending_tech_lead',
                    `tech_lead_approved_by` = NULL, `tech_lead_approved_at` = NULL, `tech_lead_note` = NULL,
                    `manager_approved_by` = NULL, `manager_approved_at` = NULL,
                    `cto_approved_by` = NULL, `cto_approved_at` = NULL, `cto_note` = NULL,
                    `hr_approved_by` = NULL, `hr_approved_at` = NULL, `hr_note` = NULL,
                    `rejected_stage` = NULL, `reviewed_by` = NULL, `reviewed_at` = NULL, `review_note` = NULL
                WHERE `id` = ?
            ")->execute([$requestId]);
            $msg = 'Leave request reopened at Step 2 (Awaiting Tech Lead).';
        }

        echo json_encode(array_merge(
            $buildLeaveRequestsPayload($pdo, $caller),
            ['message' => $msg]
        ));
        exit;
    }

    if ($action === 'delete_leave_request') {
        $caller = getCallerUser($pdo);
        if ($caller === null) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $flags = $getLeaveRoleFlags($caller);
        $callerId = (int) $caller['id'];
        $requestId = (int) ($_POST['request_id'] ?? $jsonBody['request_id'] ?? 0);
        if ($requestId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'request_id is required.']);
            exit;
        }
        $st = $pdo->prepare("SELECT `id`, `user_id`, `status` FROM `leave_requests` WHERE `id` = ? LIMIT 1");
        $st->execute([$requestId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Leave request not found.']);
            exit;
        }
        $stNorm = $row['status'] === 'pending' ? 'pending_tech_lead' : (string) $row['status'];
        $canDel = $flags['is_admin'] || $flags['is_hr'] || ((int) $row['user_id'] === $callerId && $stNorm === 'pending_tech_lead');
        if (!$canDel) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'You can only withdraw your own request before Tech Lead confirmation.']);
            exit;
        }
        $pdo->prepare("DELETE FROM `leave_requests` WHERE `id` = ?")->execute([$requestId]);
        echo json_encode(array_merge(
            $buildLeaveRequestsPayload($pdo, $caller),
            ['message' => 'Leave request deleted.']
        ));
        exit;
    }

    if ($action === 'save_leave_type') {
        $caller = getCallerUser($pdo);
        $flags = $getLeaveRoleFlags($caller);
        if (!$caller || !$flags['can_manage_policy']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: Only Administrators or HR can manage leave types.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? $jsonBody['name'] ?? ''));
        $annualDays = max(0.0, min(365.0, (float) ($_POST['annual_days'] ?? $jsonBody['annual_days'] ?? 10)));
        $iconKey = trim((string) ($_POST['icon_key'] ?? $jsonBody['icon_key'] ?? 'calendar'));
        $colorHex = trim((string) ($_POST['color_hex'] ?? $jsonBody['color_hex'] ?? '#2A835F'));
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $colorHex)) $colorHex = '#2A835F';
        $isActive = array_key_exists('is_active', $_POST) ? (!empty($_POST['is_active']) ? 1 : 0)
            : (array_key_exists('is_active', $jsonBody ?? []) ? (!empty($jsonBody['is_active']) ? 1 : 0) : 1);
        $sortOrder = (int) ($_POST['sort_order'] ?? $jsonBody['sort_order'] ?? 10);
        if ($name === '') {
            echo json_encode(['ok' => false, 'error' => 'Leave type name is required.']);
            exit;
        }
        if ($id > 0) {
            $oldSt = $pdo->prepare("SELECT `name` FROM `leave_types` WHERE `id` = ? LIMIT 1");
            $oldSt->execute([$id]);
            $oldName = (string) ($oldSt->fetchColumn() ?: '');
            $pdo->prepare("UPDATE `leave_types` SET `name` = ?, `annual_days` = ?, `icon_key` = ?, `color_hex` = ?, `is_active` = ?, `sort_order` = ? WHERE `id` = ?")
                ->execute([$name, $annualDays, $iconKey, $colorHex, $isActive, $sortOrder, $id]);
            if ($oldName !== '' && $oldName !== $name) {
                $pdo->prepare("UPDATE `leave_requests` SET `leave_type` = ? WHERE `leave_type` = ?")->execute([$name, $oldName]);
            }
            $msg = "Leave type \"{$name}\" updated.";
        } else {
            $pdo->prepare("INSERT INTO `leave_types` (`name`, `annual_days`, `icon_key`, `color_hex`, `is_active`, `sort_order`) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$name, $annualDays, $iconKey, $colorHex, $isActive, $sortOrder]);
            $id = (int) $pdo->lastInsertId();
            $msg = "Leave type \"{$name}\" created.";
        }
        echo json_encode(array_merge($buildLeaveRequestsPayload($pdo, $caller), ['id' => $id, 'message' => $msg]));
        exit;
    }

    if ($action === 'delete_leave_type') {
        $caller = getCallerUser($pdo);
        $flags = $getLeaveRoleFlags($caller);
        if (!$caller || !$flags['can_manage_policy']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: Only Administrators or HR can delete leave types.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $st = $pdo->prepare("SELECT `name` FROM `leave_types` WHERE `id` = ? LIMIT 1");
        $st->execute([$id]);
        $ltName = $st->fetchColumn();
        if (!$ltName) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Leave type not found.']);
            exit;
        }
        $refSt = $pdo->prepare("SELECT COUNT(*) FROM `leave_requests` WHERE `leave_type` = ?");
        $refSt->execute([$ltName]);
        if ((int) $refSt->fetchColumn() > 0) {
            echo json_encode(['ok' => false, 'error' => 'Cannot delete: existing leave requests use this type. Edit and deactivate it instead.']);
            exit;
        }
        $pdo->prepare("DELETE FROM `leave_balance_adjustments` WHERE `leave_type_id` = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM `leave_types` WHERE `id` = ?")->execute([$id]);
        echo json_encode(array_merge($buildLeaveRequestsPayload($pdo, $caller), ['message' => "Leave type \"{$ltName}\" deleted."]));
        exit;
    }

    if ($action === 'save_leave_balance_adjustment') {
        $caller = getCallerUser($pdo);
        $flags = $getLeaveRoleFlags($caller);
        if (!$caller || !$flags['can_manage_policy']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: Only Administrators or HR can adjust leave balances.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        $userId = (int) ($_POST['user_id'] ?? $jsonBody['user_id'] ?? 0);
        $leaveTypeId = (int) ($_POST['leave_type_id'] ?? $jsonBody['leave_type_id'] ?? 0);
        $leaveYear = (int) ($_POST['leave_year'] ?? $jsonBody['leave_year'] ?? date('Y'));
        $deltaDays = (float) ($_POST['delta_days'] ?? $jsonBody['delta_days'] ?? 0);
        $note = trim((string) ($_POST['note'] ?? $jsonBody['note'] ?? ''));
        if ($userId <= 0 || $leaveTypeId <= 0 || $deltaDays == 0.0) {
            echo json_encode(['ok' => false, 'error' => 'Select employee, leave type, and non-zero adjustment days (+/-).']);
            exit;
        }
        if ($id > 0) {
            $pdo->prepare("UPDATE `leave_balance_adjustments` SET `user_id` = ?, `leave_type_id` = ?, `leave_year` = ?, `delta_days` = ?, `note` = ? WHERE `id` = ?")
                ->execute([$userId, $leaveTypeId, $leaveYear, $deltaDays, $note !== '' ? substr($note, 0, 255) : null, $id]);
            $msg = 'Balance adjustment updated.';
        } else {
            $pdo->prepare("INSERT INTO `leave_balance_adjustments` (`user_id`, `leave_type_id`, `leave_year`, `delta_days`, `note`, `created_by`) VALUES (?, ?, ?, ?, ?, ?)")
                ->execute([$userId, $leaveTypeId, $leaveYear, $deltaDays, $note !== '' ? substr($note, 0, 255) : null, (int) $caller['id']]);
            $id = (int) $pdo->lastInsertId();
            $msg = 'Balance adjustment saved.';
        }
        echo json_encode(array_merge($buildLeaveRequestsPayload($pdo, $caller), ['id' => $id, 'message' => $msg]));
        exit;
    }

    if ($action === 'delete_leave_balance_adjustment') {
        $caller = getCallerUser($pdo);
        $flags = $getLeaveRoleFlags($caller);
        if (!$caller || !$flags['can_manage_policy']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: Only Administrators or HR can delete balance adjustments.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $id = (int) ($_POST['id'] ?? $jsonBody['id'] ?? 0);
        if ($id <= 0) {
            echo json_encode(['ok' => false, 'error' => 'id is required.']);
            exit;
        }
        $pdo->prepare("DELETE FROM `leave_balance_adjustments` WHERE `id` = ?")->execute([$id]);
        echo json_encode(array_merge($buildLeaveRequestsPayload($pdo, $caller), ['message' => 'Balance adjustment deleted.']));
        exit;
    }

    if ($action === 'save_leave_timer') {
        $caller = getCallerUser($pdo);
        if ($caller === null) {
            http_response_code(401);
            echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
            exit;
        }
        ensureLeaveRequestsSchema($pdo);
        $flags = $getLeaveRoleFlags($caller);
        $callerId = (int) $caller['id'];
        $callerDeptLow = strtolower(trim((string) ($caller['department'] ?? '')));

        $requestId = (int) ($_POST['request_id'] ?? $jsonBody['request_id'] ?? 0);
        $mode = strtolower(trim((string) ($_POST['mode'] ?? $jsonBody['mode'] ?? 'custom')));
        $rawStart = trim((string) ($_POST['timer_start_at'] ?? $jsonBody['timer_start_at'] ?? ''));

        if ($requestId <= 0) {
            echo json_encode(['ok' => false, 'error' => 'Valid request_id is required.']);
            exit;
        }
        $chkSt = $pdo->prepare("SELECT lr.*, u.department AS emp_dept, u.role AS emp_role FROM `leave_requests` lr LEFT JOIN `users` u ON u.id = lr.user_id WHERE lr.id = ? LIMIT 1");
        $chkSt->execute([$requestId]);
        $lrRow = $chkSt->fetch(PDO::FETCH_ASSOC);
        if (!$lrRow) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Leave request not found.']);
            exit;
        }
        $assignedTlId = (int) ($lrRow['tech_lead_user_id'] ?? 0);
        $assignedApproverIds = $parseLeaveApproverIds($lrRow['tech_lead_user_ids'] ?? null, $assignedTlId);
        $empDeptLow = strtolower(trim((string) ($lrRow['emp_dept'] ?? '')));
        $isGateCtrlReq = strtolower(trim((string) ($lrRow['emp_role'] ?? ''))) === 'stock_controller';
        $canManage = $flags['is_admin']
            || $flags['is_hr']
            || ($flags['is_tech_lead'] && (in_array($callerId, $assignedApproverIds, true) || (empty($assignedApproverIds) && $empDeptLow === $callerDeptLow)))
            || ($flags['is_stock_manager'] && (in_array($callerId, $assignedApproverIds, true) || $isGateCtrlReq));
        if (!$canManage) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Permission denied: Only Administrators, HR, or the assigned Tech Lead / Stock Manager can configure the approved leave timer.']);
            exit;
        }

        $startDate = (string) $lrRow['start_date'];
        $endDate = (string) $lrRow['end_date'];
        $isHalfDayRow = (int) ($lrRow['is_half_day'] ?? 0) === 1;
        $daysCount = max(0.5, (float) ($lrRow['days_count'] ?? 1));
        $defaultStartSql = $startDate . ' 00:00:00';

        if ($mode === 'default_midnight') {
            $newStartSql = $defaultStartSql;
            $customFlag = 0;
        } elseif ($mode === 'start_now') {
            $newStartSql = date('Y-m-d H:i:s');
            $customFlag = ($newStartSql !== $defaultStartSql) ? 1 : 0;
        } else {
            $normDt = str_replace('T', ' ', $rawStart);
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $normDt)) {
                echo json_encode(['ok' => false, 'error' => 'Please choose a valid start date & time for the leave timer.']);
                exit;
            }
            $parsedTs = strtotime($normDt);
            if ($parsedTs === false) {
                echo json_encode(['ok' => false, 'error' => 'Invalid leave timer start timestamp.']);
                exit;
            }
            $newStartSql = date('Y-m-d H:i:s', $parsedTs);
            $customFlag = ($newStartSql !== $defaultStartSql) ? 1 : 0;
        }

        $startEpoch = strtotime($newStartSql) ?: time();
        if ($isHalfDayRow) {
            $newEndSql = date('Y-m-d H:i:s', $startEpoch + (12 * 3600));
        } else {
            $defaultEndEpoch = strtotime($endDate . ' 23:59:59') ?: ($startEpoch + 86399);
            // If custom start time is shifted from 00:00 or moved after default end, preserve full leave duration from custom start when start > defaultStartSql on single/shifted windows
            if ($customFlag === 1 && ($newStartSql > $defaultStartSql || $defaultEndEpoch <= $startEpoch)) {
                $spanSec = max(43200, (int) round($daysCount * 86400) - ($newStartSql === $defaultStartSql ? 1 : 0));
                $endEpoch = max($defaultEndEpoch, $startEpoch + $spanSec);
            } else {
                $endEpoch = max($startEpoch + 3600, $defaultEndEpoch);
            }
            $newEndSql = date('Y-m-d H:i:s', $endEpoch);
        }

        $pdo->prepare("
            UPDATE `leave_requests`
            SET `timer_start_at` = ?, `timer_end_at` = ?, `timer_custom_start` = ?
            WHERE `id` = ?
        ")->execute([$newStartSql, $newEndSql, $customFlag, $requestId]);

        $labelFmt = date('M j, Y · H:i', $startEpoch);
        echo json_encode(array_merge(
            $buildLeaveRequestsPayload($pdo, $caller),
            ['id' => $requestId, 'message' => $customFlag === 0
                ? "Leave timer set to default 00:00 of start date ({$labelFmt})."
                : "Leave timer start updated to {$labelFmt}."]
        ));
        exit;
    }

    if ($action === 'workforce_analytics_summary') {
        $caller = getCallerUser($pdo);
        $authCheck = canCallerPerformAction('workforce_analytics_summary', $caller);
        if (!$authCheck['ok']) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => $authCheck['error']]);
            exit;
        }

        ensureAnalyticsAndScalingSchema($pdo);
        ensureLeaveRequestsSchema($pdo);

        $todayIso = date('Y-m-d');
        $yesterdayIso = date('Y-m-d', strtotime($todayIso . ' -1 day'));
        $rangeIn = strtolower(trim((string) ($_REQUEST['range'] ?? '30d')));
        $dateFromIn = trim((string) ($_REQUEST['date_from'] ?? ''));
        $dateToIn = trim((string) ($_REQUEST['date_to'] ?? ''));
        $deptFilter = strtolower(trim((string) ($_REQUEST['department'] ?? 'all')));
        $statusFilter = strtolower(trim((string) ($_REQUEST['status'] ?? 'all')));
        $qFilter = strtolower(trim((string) ($_REQUEST['q'] ?? '')));
        $formatIn = strtolower(trim((string) ($_REQUEST['format'] ?? 'json')));

        if ($rangeIn === '90d') {
            $fromDate = date('Y-m-d', strtotime($todayIso . ' -89 days'));
            $toDate = $todayIso;
            $windowLabel = 'Last 90 Days';
        } elseif ($rangeIn === 'ytd') {
            $fromDate = date('Y-01-01');
            $toDate = $todayIso;
            $windowLabel = 'Year-to-Date (' . date('Y') . ')';
        } elseif ($rangeIn === '365d') {
            $fromDate = date('Y-m-d', strtotime($todayIso . ' -364 days'));
            $toDate = $todayIso;
            $windowLabel = 'Rolling 365 Days';
        } elseif ($rangeIn === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFromIn)) {
            $fromDate = $dateFromIn;
            $toDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateToIn) && $dateToIn >= $fromDate) ? $dateToIn : $todayIso;
            $maxSpanFrom = date('Y-m-d', strtotime($toDate . ' -730 days'));
            if ($fromDate < $maxSpanFrom) {
                $fromDate = $maxSpanFrom;
            }
            $windowLabel = $fromDate . ' → ' . $toDate;
        } else {
            $rangeIn = '30d';
            $fromDate = date('Y-m-d', strtotime($todayIso . ' -29 days'));
            $toDate = $todayIso;
            $windowLabel = 'Last 30 Days';
        }

        $overtimeThresholdMin = max(60, (int) appEnv('OVERTIME_DAILY_MINUTES', '480'));
        $fatigueStreakDays = max(3, (int) appEnv('FATIGUE_STREAK_DAYS', '6'));

        // Refresh compact daily rollups (look back 14 extra days prior to fromDate for accurate streak continuity)
        $streakLookbackFrom = date('Y-m-d', strtotime($fromDate . ' -14 days'));
        refreshDailyAttendanceRollups($pdo, $streakLookbackFrom, $toDate);

        // Preload staff directory
        $roleTitles = [];
        try {
            foreach ($pdo->query("SELECT `role_key`, COALESCE(`title`, `role_name`, `role_key`) AS `lbl` FROM `roles`") as $rr) {
                $roleTitles[strtolower((string) $rr['role_key'])] = (string) $rr['lbl'];
            }
        } catch (Throwable $e) {}

        $users = [];
        $allDeptsMap = [];
        $uSt = $pdo->query("
            SELECT u.`id`, u.`full_name`, u.`username`, u.`role`, u.`department`, ub.`badge_code`
            FROM `users` u
            LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
            ORDER BY u.`full_name` ASC, u.`id` ASC
        ");
        foreach ($uSt->fetchAll(PDO::FETCH_ASSOC) as $ur) {
            $uid = (int) ($ur['id'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $deptRaw = trim((string) ($ur['department'] ?? '')) ?: 'General';
            $deptKey = strtolower($deptRaw);
            if (!isset($allDeptsMap[$deptKey])) {
                $allDeptsMap[$deptKey] = $deptRaw;
            }
            $rKey = strtolower(trim((string) ($ur['role'] ?? 'crew'))) ?: 'crew';
            $users[$uid] = [
                'user_id' => $uid,
                'full_name' => trim((string) ($ur['full_name'] ?? '')) ?: ((string) ($ur['username'] ?? "User #{$uid}")),
                'username' => (string) ($ur['username'] ?? ''),
                'badge_code' => (string) ($ur['badge_code'] ?? ''),
                'department' => $allDeptsMap[$deptKey],
                'department_key' => $deptKey,
                'role' => $rKey,
                'role_display' => $roleTitles[$rKey] ?? ucwords(str_replace('_', ' ', $rKey)),
                'is_active_account' => true,
            ];
        }

        // Load all rollups in [streakLookbackFrom, toDate] in a single indexed range scan (NO 1,000-row cap)
        $darSt = $pdo->prepare("
            SELECT `work_date`, `user_id`, `department`, `role_key`,
                   `first_checkin_at`, `last_checkout_at`,
                   `worked_minutes`, `overtime_minutes`, `late_minutes`,
                   `scan_count`, `checkin_count`, `checkout_count`, `denied_count`,
                   `checkpoint_name`, `leave_type`, `attendance_state`
            FROM `daily_attendance_rollups`
            WHERE `work_date` >= ? AND `work_date` <= ?
            ORDER BY `user_id` ASC, `work_date` ASC
        ");
        $darSt->execute([$streakLookbackFrom, $toDate]);
        $rollupRows = $darSt->fetchAll(PDO::FETCH_ASSOC);

        $rollupsByUser = [];
        foreach ($rollupRows as $rr) {
            $uid = (int) ($rr['user_id'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $rollupsByUser[$uid][] = $rr;
        }

        $formatMinutes = static function (int $mins): string {
            $mins = max(0, $mins);
            return sprintf('%dh %02dm', intdiv($mins, 60), $mins % 60);
        };

        $staffRowsAll = [];
        $deptAgg = [];
        foreach ($allDeptsMap as $dKey => $dLabel) {
            $deptAgg[$dKey] = [
                'department' => $dLabel,
                'department_key' => $dKey,
                'total_staff' => 0,
                'active_staff' => 0,
                'days_present' => 0,
                'days_ontime' => 0,
                'days_late' => 0,
                'days_on_leave' => 0,
                'worked_minutes' => 0,
                'overtime_minutes' => 0,
                'fatigue_alerts' => 0,
            ];
        }

        foreach ($users as $uid => $uInfo) {
            $dKey = $uInfo['department_key'];
            $deptAgg[$dKey]['total_staff']++;

            $uRollups = $rollupsByUser[$uid] ?? [];
            $presentDatesSet = [];
            $daysPresent = 0;
            $daysOntime = 0;
            $daysLate = 0;
            $daysOnLeave = 0;
            $workedMin = 0;
            $overtimeMin = 0;
            $lateMin = 0;
            $scanCount = 0;
            $deniedCount = 0;
            $lastWorkDate = '';
            $lastCheckpoint = '';

            foreach ($uRollups as $rr) {
                $wDate = (string) $rr['work_date'];
                $state = (string) $rr['attendance_state'];
                $isPresent = ($state === 'present_ontime' || $state === 'present_late');
                if ($isPresent) {
                    $presentDatesSet[$wDate] = true;
                }
                if ($wDate < $fromDate || $wDate > $toDate) {
                    continue;
                }
                $scanCount += (int) $rr['scan_count'];
                $deniedCount += (int) $rr['denied_count'];
                if ($isPresent) {
                    $daysPresent++;
                    if ($state === 'present_late') {
                        $daysLate++;
                    } else {
                        $daysOntime++;
                    }
                    $workedMin += (int) $rr['worked_minutes'];
                    $overtimeMin += (int) $rr['overtime_minutes'];
                    $lateMin += (int) $rr['late_minutes'];
                    if ($wDate >= $lastWorkDate) {
                        $lastWorkDate = $wDate;
                        if (!empty($rr['checkpoint_name'])) {
                            $lastCheckpoint = (string) $rr['checkpoint_name'];
                        }
                    }
                } elseif ($state === 'on_leave') {
                    $daysOnLeave++;
                }
            }

            // Compute max consecutive workday streak touching [fromDate, toDate] and current active streak
            $sortedPresentDates = array_keys($presentDatesSet);
            sort($sortedPresentDates);
            $maxStreakInWindow = 0;
            $runLen = 0;
            $prevDateStr = null;
            foreach ($sortedPresentDates as $pDate) {
                if ($prevDateStr !== null && date('Y-m-d', strtotime($prevDateStr . ' +1 day')) === $pDate) {
                    $runLen++;
                } else {
                    $runLen = 1;
                }
                if ($pDate >= $fromDate && $pDate <= $toDate && $runLen > $maxStreakInWindow) {
                    $maxStreakInWindow = $runLen;
                }
                $prevDateStr = $pDate;
            }

            $currentStreak = 0;
            $anchorDate = null;
            if (isset($presentDatesSet[$toDate])) {
                $anchorDate = $toDate;
            } elseif ($toDate === $todayIso && isset($presentDatesSet[$yesterdayIso])) {
                $anchorDate = $yesterdayIso;
            }
            if ($anchorDate !== null) {
                $cursor = $anchorDate;
                while (isset($presentDatesSet[$cursor])) {
                    $currentStreak++;
                    $cursor = date('Y-m-d', strtotime($cursor . ' -1 day'));
                }
            }

            $peakStreak = max($currentStreak, $maxStreakInWindow);
            $hasFatigue = ($peakStreak >= $fatigueStreakDays);
            $punctualityPct = $daysPresent > 0 ? (int) round(($daysOntime / $daysPresent) * 100) : 100;

            if ($daysPresent > 0) {
                $deptAgg[$dKey]['active_staff']++;
            }
            $deptAgg[$dKey]['days_present'] += $daysPresent;
            $deptAgg[$dKey]['days_ontime'] += $daysOntime;
            $deptAgg[$dKey]['days_late'] += $daysLate;
            $deptAgg[$dKey]['days_on_leave'] += $daysOnLeave;
            $deptAgg[$dKey]['worked_minutes'] += $workedMin;
            $deptAgg[$dKey]['overtime_minutes'] += $overtimeMin;
            if ($hasFatigue) {
                $deptAgg[$dKey]['fatigue_alerts']++;
            }

            $staffRowsAll[] = [
                'user_id' => $uid,
                'full_name' => $uInfo['full_name'],
                'username' => $uInfo['username'],
                'badge_code' => $uInfo['badge_code'],
                'department' => $uInfo['department'],
                'department_key' => $dKey,
                'role' => $uInfo['role'],
                'role_display' => $uInfo['role_display'],
                'days_present' => $daysPresent,
                'days_ontime' => $daysOntime,
                'days_late' => $daysLate,
                'days_on_leave' => $daysOnLeave,
                'worked_minutes' => $workedMin,
                'worked_hours' => round($workedMin / 60, 1),
                'worked_hours_label' => $formatMinutes($workedMin),
                'overtime_minutes' => $overtimeMin,
                'overtime_hours' => round($overtimeMin / 60, 1),
                'overtime_hours_label' => $formatMinutes($overtimeMin),
                'late_minutes' => $lateMin,
                'scan_count' => $scanCount,
                'denied_count' => $deniedCount,
                'punctuality_pct' => $punctualityPct,
                'current_streak_days' => $currentStreak,
                'max_streak_days' => $peakStreak,
                'has_fatigue_alert' => $hasFatigue,
                'last_work_date' => $lastWorkDate,
                'last_checkpoint' => $lastCheckpoint,
            ];
        }

        // Sort staff: highest worked minutes first, then days_present, then on_leave, then alphabetical
        usort($staffRowsAll, static function (array $a, array $b): int {
            if ($a['has_fatigue_alert'] !== $b['has_fatigue_alert']) {
                return $b['has_fatigue_alert'] <=> $a['has_fatigue_alert'];
            }
            if ($a['worked_minutes'] !== $b['worked_minutes']) {
                return $b['worked_minutes'] <=> $a['worked_minutes'];
            }
            if ($a['days_present'] !== $b['days_present']) {
                return $b['days_present'] <=> $a['days_present'];
            }
            if ($a['days_on_leave'] !== $b['days_on_leave']) {
                return $b['days_on_leave'] <=> $a['days_on_leave'];
            }
            return strcasecmp($a['full_name'], $b['full_name']);
        });

        // Apply optional department / status / search filters for KPIs & CSV consistency
        $filteredStaff = array_values(array_filter($staffRowsAll, static function (array $r) use ($deptFilter, $statusFilter, $qFilter): bool {
            if ($deptFilter !== '' && $deptFilter !== 'all' && $r['department_key'] !== $deptFilter) {
                return false;
            }
            if ($statusFilter !== '' && $statusFilter !== 'all') {
                if ($statusFilter === 'fatigue' && !$r['has_fatigue_alert']) return false;
                if ($statusFilter === 'overtime' && $r['overtime_minutes'] <= 0) return false;
                if ($statusFilter === 'late' && $r['days_late'] <= 0) return false;
                if ($statusFilter === 'on_leave' && $r['days_on_leave'] <= 0) return false;
                if ($statusFilter === 'active' && $r['days_present'] <= 0) return false;
            }
            if ($qFilter !== '') {
                $hay = strtolower($r['full_name'] . ' ' . $r['badge_code'] . ' ' . $r['department'] . ' ' . $r['role_display'] . ' ' . $r['last_checkpoint']);
                if (strpos($hay, $qFilter) === false) {
                    return false;
                }
            }
            return true;
        }));

        // Compute KPIs across filteredStaff
        $kpiActiveStaff = 0;
        $kpiPersonDays = 0;
        $kpiOntimeDays = 0;
        $kpiLateDays = 0;
        $kpiLeaveDays = 0;
        $kpiWorkedMin = 0;
        $kpiOvertimeMin = 0;
        $kpiFatigueAlerts = 0;

        foreach ($filteredStaff as $sr) {
            if ($sr['days_present'] > 0) {
                $kpiActiveStaff++;
            }
            $kpiPersonDays += $sr['days_present'];
            $kpiOntimeDays += $sr['days_ontime'];
            $kpiLateDays += $sr['days_late'];
            $kpiLeaveDays += $sr['days_on_leave'];
            $kpiWorkedMin += $sr['worked_minutes'];
            $kpiOvertimeMin += $sr['overtime_minutes'];
            if ($sr['has_fatigue_alert']) {
                $kpiFatigueAlerts++;
            }
        }
        $kpiOntimePct = $kpiPersonDays > 0 ? (int) round(($kpiOntimeDays / $kpiPersonDays) * 100) : 100;

        // Finalize department summary cards (sorted by worked_minutes DESC, then total_staff DESC)
        $departmentsOut = [];
        foreach ($deptAgg as $dRow) {
            $dRow['worked_hours'] = round($dRow['worked_minutes'] / 60, 1);
            $dRow['worked_hours_label'] = $formatMinutes($dRow['worked_minutes']);
            $dRow['overtime_hours'] = round($dRow['overtime_minutes'] / 60, 1);
            $dRow['overtime_hours_label'] = $formatMinutes($dRow['overtime_minutes']);
            $dRow['ontime_rate_pct'] = $dRow['days_present'] > 0
                ? (int) round(($dRow['days_ontime'] / $dRow['days_present']) * 100)
                : 100;
            $departmentsOut[] = $dRow;
        }
        usort($departmentsOut, static function (array $a, array $b): int {
            if ($a['worked_minutes'] !== $b['worked_minutes']) {
                return $b['worked_minutes'] <=> $a['worked_minutes'];
            }
            return $b['total_staff'] <=> $a['total_staff'];
        });

        // Local XAMPP DB Storage Footprint telemetry
        $rawLogCount = 0;
        $totalRollupCount = 0;
        $dbSizeMb = 0.0;
        try {
            $rawLogCount = (int) $pdo->query("SELECT COUNT(*) FROM `attendance_logs`")->fetchColumn();
            $totalRollupCount = (int) $pdo->query("SELECT COUNT(*) FROM `daily_attendance_rollups`")->fetchColumn();
            $dbSizeMb = (float) ($pdo->query("
                SELECT ROUND(COALESCE(SUM(data_length + index_length), 0) / 1048576, 2)
                FROM information_schema.TABLES
                WHERE table_schema = DATABASE()
            ")->fetchColumn() ?: 0.0);
        } catch (Throwable $e) {}

        if ($formatIn === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="REAV_Workforce_Analytics_' . $rangeIn . '_' . date('Y-m-d') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['REAV 365-Day Workforce Analytics Rollup', 'Window', $windowLabel, 'From', $fromDate, 'To', $toDate, 'Generated At', date('Y-m-d H:i:s')]);
            fputcsv($out, [
                'Active Staff', $kpiActiveStaff,
                'Person-Days Worked', $kpiPersonDays,
                'Total Worked', $formatMinutes($kpiWorkedMin),
                'Overtime (>8h/day)', $formatMinutes($kpiOvertimeMin),
                'On-Time Punctuality %', $kpiOntimePct . '%',
                'Approved Leave Days', $kpiLeaveDays,
                'Fatigue Alerts (>=' . $fatigueStreakDays . 'd streak)', $kpiFatigueAlerts,
            ]);
            fputcsv($out, []);
            fputcsv($out, [
                'Employee Name',
                'Badge Code',
                'Department',
                'Role',
                'Days Present',
                'On-Time Days',
                'Late Days',
                'Punctuality %',
                'Approved Leave Days',
                'Worked Hours',
                'Overtime (>8h/d)',
                'Current Streak (Days)',
                'Peak Streak in Window (Days)',
                'Fatigue Alert',
                'Gate Scans',
                'Denied Attempts',
                'Last Active Date',
                'Last Checkpoint',
            ]);
            foreach ($filteredStaff as $sr) {
                fputcsv($out, [
                    $sr['full_name'],
                    $sr['badge_code'] ?: '—',
                    $sr['department'],
                    $sr['role_display'],
                    $sr['days_present'],
                    $sr['days_ontime'],
                    $sr['days_late'],
                    $sr['punctuality_pct'] . '%',
                    $sr['days_on_leave'],
                    $sr['worked_hours_label'],
                    $sr['overtime_hours_label'],
                    $sr['current_streak_days'],
                    $sr['max_streak_days'],
                    $sr['has_fatigue_alert'] ? ('YES (' . $sr['max_streak_days'] . 'd >= ' . $fatigueStreakDays . 'd)') : 'No',
                    $sr['scan_count'],
                    $sr['denied_count'],
                    $sr['last_work_date'] ?: '—',
                    $sr['last_checkpoint'] ?: '—',
                ]);
            }
            fclose($out);
            exit;
        }

        echo json_encode([
            'ok' => true,
            'range' => $rangeIn,
            'window_label' => $windowLabel,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'thresholds' => [
                'overtime_daily_minutes' => $overtimeThresholdMin,
                'overtime_daily_hours' => round($overtimeThresholdMin / 60, 1),
                'fatigue_streak_days' => $fatigueStreakDays,
            ],
            'kpis' => [
                'total_directory_staff' => count($staffRowsAll),
                'filtered_staff_count' => count($filteredStaff),
                'active_staff' => $kpiActiveStaff,
                'total_person_days' => $kpiPersonDays,
                'ontime_days' => $kpiOntimeDays,
                'late_days' => $kpiLateDays,
                'ontime_rate_pct' => $kpiOntimePct,
                'approved_leave_days' => $kpiLeaveDays,
                'total_worked_minutes' => $kpiWorkedMin,
                'total_worked_hours' => round($kpiWorkedMin / 60, 1),
                'total_worked_label' => $formatMinutes($kpiWorkedMin),
                'total_overtime_minutes' => $kpiOvertimeMin,
                'total_overtime_hours' => round($kpiOvertimeMin / 60, 1),
                'total_overtime_label' => $formatMinutes($kpiOvertimeMin),
                'fatigue_alert_count' => $kpiFatigueAlerts,
            ],
            'db_storage' => [
                'database' => $activeDb,
                'engine' => 'Local XAMPP MariaDB (InnoDB)',
                'db_size_mb' => $dbSizeMb,
                'raw_log_rows' => $rawLogCount,
                'rollup_rows' => $totalRollupCount,
            ],
            'departments' => $departmentsOut,
            'staff_rows' => $staffRowsAll,
            'generated_at' => date('Y-m-d H:i:s'),
        ]);
        exit;
    }

    echo json_encode(buildFullPayload($pdo, $activeDb, $reqCpType, $reqCpId));
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
    ]);
}
