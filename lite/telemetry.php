<?php
/**
 * RE_LOCATE Lite — Live Operational Telemetry & Gemini Grounding Context Builder
 * Reads directly from the shared `attendance_app` database tables.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

function liteCollectTelemetry(?PDO $pdo): array
{
    $now = date('Y-m-d H:i:s');
    $today = date('Y-m-d');
    $overtimeThresholdMin = max(60, (int) liteEnv('OVERTIME_DAILY_MINUTES', '480'));
    $fatigueStreakDays = max(2, (int) liteEnv('FATIGUE_STREAK_DAYS', '6'));

    $empty = [
        'generated_at' => $now,
        'today' => $today,
        'db_online' => false,
        'policy' => [
            'overtime_daily_minutes' => $overtimeThresholdMin,
            'fatigue_streak_days' => $fatigueStreakDays,
        ],
        'kpis' => [
            'total_active_staff' => 0,
            'onsite_now' => 0,
            'today_checkins' => 0,
            'today_checkouts' => 0,
            'today_late' => 0,
            'today_denied' => 0,
            'denied_7d' => 0,
            'active_events' => 0,
            'pending_leave_requests' => 0,
            'pending_shift_requests' => 0,
            'active_roll_calls' => 0,
        ],
        'onsite_crew' => [],
        'recent_logs' => [],
        'denied_alerts' => [],
        'events' => [],
        'warehouses' => [],
        'pending_requests' => [
            'leave' => [],
            'shift_relief' => [],
        ],
        'workforce_risk' => [],
    ];

    if (!$pdo) {
        return $empty;
    }

    $data = $empty;
    $data['db_online'] = true;

    // 1. Active staff count
    try {
        $data['kpis']['total_active_staff'] = (int) $pdo->query("SELECT COUNT(*) FROM `users` WHERE COALESCE(`is_active`, 1) = 1")->fetchColumn();
    } catch (Throwable $e) {}

    // 2. Today's attendance scan stats
    try {
        $st = $pdo->prepare("
            SELECT
                SUM(CASE WHEN `scan_action` = 'check_in' AND `access_status` = 'granted' THEN 1 ELSE 0 END) AS checkins,
                SUM(CASE WHEN `scan_action` = 'check_out' AND `access_status` = 'granted' THEN 1 ELSE 0 END) AS checkouts,
                SUM(CASE WHEN `scan_action` = 'check_in' AND `access_status` = 'granted' AND LOWER(COALESCE(`punctuality_status`, '')) = 'late' THEN 1 ELSE 0 END) AS late_cnt,
                SUM(CASE WHEN `access_status` = 'denied' THEN 1 ELSE 0 END) AS denied_cnt
            FROM `attendance_logs`
            WHERE DATE(`scanned_at`) = ?
        ");
        $st->execute([$today]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $data['kpis']['today_checkins'] = (int) ($row['checkins'] ?? 0);
        $data['kpis']['today_checkouts'] = (int) ($row['checkouts'] ?? 0);
        $data['kpis']['today_late'] = (int) ($row['late_cnt'] ?? 0);
        $data['kpis']['today_denied'] = (int) ($row['denied_cnt'] ?? 0);
    } catch (Throwable $e) {}

    // 3. Denied scans in past 7 days
    try {
        $data['kpis']['denied_7d'] = (int) $pdo->query("
            SELECT COUNT(*) FROM `attendance_logs`
            WHERE `access_status` = 'denied' AND `scanned_at` >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        ")->fetchColumn();
    } catch (Throwable $e) {}

    // 4. Currently On-Site Crew (latest granted check_in/check_out today is check_in)
    try {
        $st = $pdo->prepare("
            SELECT l.`id`, l.`user_id`, l.`badge_code`, l.`checkpoint_type`, l.`checkpoint_name`,
                   l.`scan_action`, l.`punctuality_status`, l.`checkin_method`, l.`scanned_at`,
                   u.`full_name`, u.`username`, u.`department`, u.`role`, ub.`clearance_level`
            FROM `attendance_logs` l
            INNER JOIN (
                SELECT `user_id`, MAX(`id`) AS max_id
                FROM `attendance_logs`
                WHERE `access_status` = 'granted'
                  AND `scan_action` IN ('check_in', 'check_out')
                  AND DATE(`scanned_at`) = ?
                GROUP BY `user_id`
            ) latest ON latest.`max_id` = l.`id`
            LEFT JOIN `users` u ON u.`id` = l.`user_id`
            LEFT JOIN `user_badges` ub ON ub.`user_id` = l.`user_id`
            WHERE l.`scan_action` = 'check_in'
            ORDER BY l.`scanned_at` DESC
            LIMIT 60
        ");
        $st->execute([$today]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $data['onsite_crew'][] = [
                'user_id' => (int) $r['user_id'],
                'name' => trim((string) ($r['full_name'] ?: $r['username'] ?: ('Staff #' . $r['user_id']))),
                'badge_code' => (string) ($r['badge_code'] ?? ''),
                'department' => (string) ($r['department'] ?: 'General'),
                'role' => (string) ($r['role'] ?: 'user'),
                'clearance' => (string) ($r['clearance_level'] ?: 'L1'),
                'checkpoint_type' => (string) ($r['checkpoint_type'] ?? 'event_venue'),
                'checkpoint_name' => (string) ($r['checkpoint_name'] ?? 'Gate'),
                'punctuality' => (string) ($r['punctuality_status'] ?? 'on_time'),
                'method' => (string) ($r['checkin_method'] ?? 'badge_scan'),
                'checked_in_at' => (string) ($r['scanned_at'] ?? ''),
            ];
        }
        $data['kpis']['onsite_now'] = count($data['onsite_crew']);
    } catch (Throwable $e) {}

    // 5. Recent gate logs (last 25)
    try {
        $rows = $pdo->query("
            SELECT l.`id`, l.`user_id`, l.`badge_code`, l.`checkpoint_type`, l.`checkpoint_name`,
                   l.`scan_action`, l.`access_status`, l.`denial_reason`, l.`punctuality_status`,
                   l.`checkin_method`, l.`notes`, l.`scanned_at`,
                   u.`full_name`, u.`username`, u.`department`
            FROM `attendance_logs` l
            LEFT JOIN `users` u ON u.`id` = l.`user_id`
            ORDER BY l.`scanned_at` DESC, l.`id` DESC
            LIMIT 25
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $item = [
                'id' => (int) $r['id'],
                'user_id' => (int) $r['user_id'],
                'name' => trim((string) ($r['full_name'] ?: $r['username'] ?: ('Staff #' . $r['user_id']))),
                'department' => (string) ($r['department'] ?: 'General'),
                'badge_code' => (string) ($r['badge_code'] ?? ''),
                'checkpoint_type' => (string) ($r['checkpoint_type'] ?? ''),
                'checkpoint_name' => (string) ($r['checkpoint_name'] ?? ''),
                'scan_action' => (string) ($r['scan_action'] ?? ''),
                'access_status' => (string) ($r['access_status'] ?? 'granted'),
                'denial_reason' => (string) ($r['denial_reason'] ?? ''),
                'punctuality' => (string) ($r['punctuality_status'] ?? 'on_time'),
                'method' => (string) ($r['checkin_method'] ?? 'badge_scan'),
                'notes' => (string) ($r['notes'] ?? ''),
                'scanned_at' => (string) ($r['scanned_at'] ?? ''),
            ];
            $data['recent_logs'][] = $item;
        }
    } catch (Throwable $e) {}

    // 6. Denied alerts (last 7 days, up to 12)
    try {
        $rows = $pdo->query("
            SELECT l.`id`, l.`badge_code`, l.`checkpoint_name`, l.`denial_reason`, l.`scanned_at`,
                   u.`full_name`, u.`username`, u.`department`
            FROM `attendance_logs` l
            LEFT JOIN `users` u ON u.`id` = l.`user_id`
            WHERE l.`access_status` = 'denied'
              AND l.`scanned_at` >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            ORDER BY l.`scanned_at` DESC
            LIMIT 12
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $data['denied_alerts'][] = [
                'id' => (int) $r['id'],
                'name' => trim((string) ($r['full_name'] ?: $r['username'] ?: 'Unknown')),
                'badge_code' => (string) ($r['badge_code'] ?? ''),
                'department' => (string) ($r['department'] ?: 'General'),
                'checkpoint_name' => (string) ($r['checkpoint_name'] ?? ''),
                'reason' => (string) ($r['denial_reason'] ?: 'Clearance / badge restriction'),
                'scanned_at' => (string) ($r['scanned_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {}

    // 7. Active Events
    try {
        $rows = $pdo->query("
            SELECT `id`, `title`, `location`, `date`, `start_date`, `end_date`, `call_time`,
                   `project_manager`, `tech_lead`, `dispatch_status`, COALESCE(`is_active`, 1) AS is_active
            FROM `events`
            WHERE COALESCE(`is_active`, 1) = 1
            ORDER BY COALESCE(`start_date`, `date`, '2099-01-01') ASC
            LIMIT 20
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $data['events'][] = [
                'id' => (string) $r['id'],
                'title' => (string) $r['title'],
                'location' => (string) ($r['location'] ?: 'Kigali'),
                'date' => (string) ($r['start_date'] ?: $r['date'] ?: ''),
                'end_date' => (string) ($r['end_date'] ?: ''),
                'call_time' => (string) ($r['call_time'] ?: '08:00'),
                'project_manager' => (string) ($r['project_manager'] ?: ''),
                'tech_lead' => (string) ($r['tech_lead'] ?: ''),
                'dispatch_status' => (string) ($r['dispatch_status'] ?: 'draft'),
            ];
        }
        $data['kpis']['active_events'] = count($data['events']);
    } catch (Throwable $e) {}

    // 8. Active Stock Warehouses
    try {
        $rows = $pdo->query("
            SELECT `id`, `name`, `code`, `location`, `open_time`, `close_time`
            FROM `stock_locations`
            WHERE COALESCE(`is_active`, 1) = 1
            ORDER BY `id` ASC
            LIMIT 20
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $data['warehouses'][] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'code' => (string) ($r['code'] ?: ''),
                'location' => (string) ($r['location'] ?: ''),
                'hours' => trim((string) ($r['open_time'] ?: '08:00')) . ' - ' . trim((string) ($r['close_time'] ?: '18:00')),
            ];
        }
    } catch (Throwable $e) {}

    // 9. Pending Leave Requests
    try {
        $rows = $pdo->query("
            SELECT lr.`id`, lr.`leave_type`, lr.`start_date`, lr.`end_date`, lr.`days_count`, lr.`status`, lr.`reason`,
                   u.`full_name`, u.`username`, u.`department`
            FROM `leave_requests` lr
            LEFT JOIN `users` u ON u.`id` = lr.`user_id`
            WHERE lr.`status` LIKE 'pending%'
            ORDER BY lr.`start_date` ASC
            LIMIT 15
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $data['pending_requests']['leave'][] = [
                'id' => (int) $r['id'],
                'name' => trim((string) ($r['full_name'] ?: $r['username'] ?: 'Staff')),
                'department' => (string) ($r['department'] ?: 'General'),
                'leave_type' => (string) $r['leave_type'],
                'start_date' => (string) $r['start_date'],
                'end_date' => (string) $r['end_date'],
                'days' => (float) $r['days_count'],
                'status' => (string) $r['status'],
                'reason' => substr(trim((string) ($r['reason'] ?? '')), 0, 120),
            ];
        }
        $data['kpis']['pending_leave_requests'] = count($data['pending_requests']['leave']);
    } catch (Throwable $e) {}

    // 10. Pending Shift Relief Requests
    try {
        $rows = $pdo->query("
            SELECT sr.`id`, sr.`checkpoint_name`, sr.`reason_type`, sr.`shift_start`, sr.`shift_end`, sr.`status`, sr.`notes`,
                   u1.`full_name` AS requester_name, u2.`full_name` AS replacement_name
            FROM `controller_shift_requests` sr
            LEFT JOIN `users` u1 ON u1.`id` = sr.`requested_by_id`
            LEFT JOIN `users` u2 ON u2.`id` = sr.`replacement_controller_id`
            WHERE sr.`status` = 'pending'
            ORDER BY sr.`created_at` DESC
            LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $data['pending_requests']['shift_relief'][] = [
                'id' => (int) $r['id'],
                'checkpoint_name' => (string) $r['checkpoint_name'],
                'reason_type' => (string) $r['reason_type'],
                'requester' => (string) ($r['requester_name'] ?: 'Controller'),
                'replacement' => (string) ($r['replacement_name'] ?: 'Assigned'),
                'shift_start' => (string) ($r['shift_start'] ?: ''),
                'notes' => substr(trim((string) ($r['notes'] ?? '')), 0, 120),
            ];
        }
        $data['kpis']['pending_shift_requests'] = count($data['pending_requests']['shift_relief']);
    } catch (Throwable $e) {}

    // 11. Active Roll-Calls
    try {
        $data['kpis']['active_roll_calls'] = (int) $pdo->query("SELECT COUNT(*) FROM `roll_call_sessions` WHERE `status` = 'active'")->fetchColumn();
    } catch (Throwable $e) {}

    // 12. 14-day Overtime & Fatigue Risk (from daily_attendance_rollups, with attendance_logs fallback)
    try {
        $rows = $pdo->query("
            SELECT r.`user_id`, u.`full_name`, u.`username`, u.`department`,
                   COUNT(DISTINCT r.`work_date`) AS active_days,
                   SUM(r.`worked_minutes`) AS worked_minutes,
                   SUM(r.`overtime_minutes`) AS overtime_minutes,
                   SUM(r.`late_minutes`) AS late_minutes,
                   SUM(r.`denied_count`) AS denied_count
            FROM `daily_attendance_rollups` r
            LEFT JOIN `users` u ON u.`id` = r.`user_id`
            WHERE r.`work_date` >= DATE_SUB(CURDATE(), INTERVAL 14 DAY)
            GROUP BY r.`user_id`, u.`full_name`, u.`username`, u.`department`
            ORDER BY overtime_minutes DESC, active_days DESC
            LIMIT 12
        ")->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $rows = $pdo->query("
                SELECT l.`user_id`, u.`full_name`, u.`username`, u.`department`,
                       COUNT(DISTINCT DATE(l.`scanned_at`)) AS active_days,
                       SUM(CASE WHEN l.`scan_action` = 'check_in' AND l.`access_status` = 'granted' THEN 1 ELSE 0 END) * 480 AS worked_minutes,
                       0 AS overtime_minutes,
                       SUM(CASE WHEN LOWER(COALESCE(l.`punctuality_status`, '')) = 'late' THEN 15 ELSE 0 END) AS late_minutes,
                       SUM(CASE WHEN l.`access_status` = 'denied' THEN 1 ELSE 0 END) AS denied_count
                FROM `attendance_logs` l
                LEFT JOIN `users` u ON u.`id` = l.`user_id`
                WHERE l.`scanned_at` >= DATE_SUB(NOW(), INTERVAL 14 DAY)
                GROUP BY l.`user_id`, u.`full_name`, u.`username`, u.`department`
                ORDER BY active_days DESC, late_minutes DESC
                LIMIT 12
            ")->fetchAll(PDO::FETCH_ASSOC);
        }

        foreach ($rows as $r) {
            $activeDays = (int) ($r['active_days'] ?? 0);
            $otMin = (int) ($r['overtime_minutes'] ?? 0);
            $lateMin = (int) ($r['late_minutes'] ?? 0);
            $risk = 'normal';
            if ($activeDays >= $fatigueStreakDays || $otMin >= 240) {
                $risk = 'high';
            } elseif ($activeDays >= max(3, $fatigueStreakDays - 2) || $otMin >= 90 || $lateMin >= 30) {
                $risk = 'watch';
            }
            $data['workforce_risk'][] = [
                'user_id' => (int) $r['user_id'],
                'name' => trim((string) ($r['full_name'] ?: $r['username'] ?: ('Staff #' . $r['user_id']))),
                'department' => (string) ($r['department'] ?: 'General'),
                'active_days_14d' => $activeDays,
                'worked_hours_14d' => round(((int) ($r['worked_minutes'] ?? 0)) / 60, 1),
                'overtime_hours_14d' => round($otMin / 60, 1),
                'late_minutes_14d' => $lateMin,
                'denied_14d' => (int) ($r['denied_count'] ?? 0),
                'risk_level' => $risk,
            ];
        }
    } catch (Throwable $e) {}

    return $data;
}

/**
 * Formats live telemetry into a crisp system instruction for Gemini (`gemini-helium`).
 */
function buildLiteGeminiSystemInstruction(array $snapshot, ?array $user): string
{
    $userLabel = $user
        ? sprintf('%s (%s, Role: %s, Clearance: %s)', $user['full_name'], $user['department'], $user['role'], $user['clearance_code'])
        : 'Operations Supervisor';

    $compactPayload = [
        'generated_at_kigali' => $snapshot['generated_at'],
        'db_online' => $snapshot['db_online'],
        'policy' => $snapshot['policy'],
        'kpis' => $snapshot['kpis'],
        'onsite_crew' => array_slice($snapshot['onsite_crew'], 0, 35),
        'denied_alerts_7d' => array_slice($snapshot['denied_alerts'], 0, 12),
        'recent_gate_logs' => array_slice($snapshot['recent_logs'], 0, 15),
        'active_events' => array_slice($snapshot['events'], 0, 12),
        'stock_warehouses' => array_slice($snapshot['warehouses'], 0, 10),
        'pending_requests' => $snapshot['pending_requests'],
        'workforce_overtime_fatigue_14d' => array_slice($snapshot['workforce_risk'], 0, 12),
    ];

    $jsonContext = json_encode($compactPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return <<<PROMPT
You are the RE_LOCATE Operations Copilot & Attendance Analyst for aBilityTech / Rwanda Events (Kigali, Africa/Kigali timezone).
You are assisting: {$userLabel}.

Rules:
1. Ground every answer strictly in the LIVE TELEMETRY JSON below. Never fabricate staff names, badge codes, scan times, or event details.
2. If a metric is 0 or a list is empty (or if db_online is false), state that transparently and suggest practical next steps.
3. Keep answers crisp, operational, and scannable: use short headings, bullet points, or compact Markdown tables.
4. Highlight concrete operational risks first (denied badge scans, late arrivals, fatigue streaks >= policy threshold, unapproved events, pending relief/leave requests) with specific names and badge codes when present.
5. When asked for WhatsApp or client wrap-ups, write clean, ready-to-send operational messages with timestamps.

LIVE TELEMETRY JSON (attendance_app):
{$jsonContext}
PROMPT;
}
