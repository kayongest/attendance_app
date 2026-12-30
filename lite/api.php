<?php
/**
 * RE_LOCATE Lite — Lightweight JSON API
 * Powers live dashboard bootstrap, session auth, quick gate scan, and Gemini Copilot.
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/telemetry.php';
require_once __DIR__ . '/gemini_client.php';

liteEnsureSession();

function liteJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$body = [];
if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        $parsed = json_decode($raw, true);
        if (is_array($parsed)) {
            $body = $parsed;
        }
    }
    if (empty($body) && !empty($_POST)) {
        $body = $_POST;
    }
}

$action = trim((string) ($_GET['action'] ?? ($body['action'] ?? 'bootstrap')));

$dbInfo = liteConnectDb();
$pdo = $dbInfo['pdo'];

// Public-safe actions (login / logout / bootstrap)
if ($action === 'login' && $method === 'POST') {
    if (!liteVerifyCsrf()) {
        liteJson(['ok' => false, 'error' => 'Invalid CSRF token. Reload the page and try again.'], 403);
    }
    if (!$pdo) {
        liteJson(['ok' => false, 'error' => $dbInfo['error'] ?: 'Database unavailable.'], 503);
    }
    $identifier = trim((string) ($body['identifier'] ?? ''));
    $password = (string) ($body['password'] ?? '');
    if ($identifier === '' || $password === '') {
        liteJson(['ok' => false, 'error' => 'Enter your username/email and password.'], 400);
    }
    try {
        $stmt = $pdo->prepare("
            SELECT `id`, `username`, `email`, `password_hash`, `password`, `is_active`
            FROM `users`
            WHERE LOWER(`username`) = LOWER(?) OR LOWER(`email`) = LOWER(?)
            LIMIT 1
        ");
        $stmt->execute([$identifier, $identifier]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) ($row['is_active'] ?? 1) === 0) {
            liteJson(['ok' => false, 'error' => 'Invalid credentials or inactive account.'], 401);
        }
        $storedHash = trim((string) ($row['password_hash'] ?: $row['password'] ?: ''));
        $valid = false;
        if ($storedHash !== '' && password_verify($password, $storedHash)) {
            $valid = true;
        } elseif ($storedHash !== '' && hash_equals($storedHash, $password)) {
            // Support legacy plaintext seeded accounts if present
            $valid = true;
        }
        if (!$valid) {
            liteJson(['ok' => false, 'error' => 'Invalid username/email or password.'], 401);
        }
        session_regenerate_id(true);
        $_SESSION['auth_user_id'] = (int) $row['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $user = liteFetchCurrentUser($pdo);
        liteJson([
            'ok' => true,
            'user' => $user,
            'csrf_token' => $_SESSION['csrf_token'],
        ]);
    } catch (Throwable $e) {
        liteJson(['ok' => false, 'error' => 'Sign-in failed: ' . $e->getMessage()], 500);
    }
}

if ($action === 'logout' && $method === 'POST') {
    if (!liteVerifyCsrf()) {
        liteJson(['ok' => false, 'error' => 'Invalid CSRF token.'], 403);
    }
    $_SESSION = [];
    if (session_id()) {
        session_destroy();
    }
    liteJson(['ok' => true]);
}

$currentUser = liteFetchCurrentUser($pdo);

if ($action === 'bootstrap') {
    $authenticated = $currentUser !== null;
    $telemetry = $authenticated ? liteCollectTelemetry($pdo) : null;
    liteJson([
        'ok' => true,
        'authenticated' => $authenticated,
        'user' => $currentUser,
        'csrf_token' => liteCsrfToken(),
        'db' => [
            'online' => $pdo !== null,
            'name' => $dbInfo['db_name'],
            'error' => $dbInfo['error'],
        ],
        'gemini' => [
            'configured' => getLiteGeminiApiKey() !== '',
            'default_model' => getLiteGeminiModel(),
            'models' => array_values(LITE_ALLOWED_GEMINI_MODELS),
        ],
        'telemetry' => $telemetry,
    ]);
}

// All remaining actions require authentication + CSRF on POST
if (!$currentUser) {
    liteJson(['ok' => false, 'error' => 'Authentication required. Please sign in first.'], 401);
}
if ($method === 'POST' && !liteVerifyCsrf()) {
    liteJson(['ok' => false, 'error' => 'Invalid CSRF token. Please refresh the page.'], 403);
}

if ($action === 'telemetry') {
    liteJson([
        'ok' => true,
        'telemetry' => liteCollectTelemetry($pdo),
    ]);
}

if ($action === 'quick_scan' && $method === 'POST') {
    if (!$pdo) {
        liteJson(['ok' => false, 'error' => $dbInfo['error'] ?: 'Database unavailable.'], 503);
    }

    $badgeInput = strtoupper(trim((string) ($body['badge_code'] ?? '')));
    $checkpointType = trim((string) ($body['checkpoint_type'] ?? 'event_venue'));
    if (!in_array($checkpointType, ['event_venue', 'stock_warehouse', 'main_office'], true)) {
        $checkpointType = 'event_venue';
    }
    $checkpointName = trim((string) ($body['checkpoint_name'] ?? 'Main Gate'));
    $checkpointIdRaw = trim((string) ($body['checkpoint_id'] ?? '1'));
    $checkpointIdInt = max(1, (int) preg_replace('/[^0-9]/', '', $checkpointIdRaw));

    if ($badgeInput === '') {
        liteJson(['ok' => false, 'error' => 'Enter a badge code or username to scan.'], 400);
    }

    try {
        $uStmt = $pdo->prepare("
            SELECT u.`id`, u.`username`, u.`full_name`, u.`department`, u.`role`, u.`is_active`,
                   ub.`badge_code`, ub.`clearance_level`, ub.`badge_status`, ub.`stock_access_mode`
            FROM `users` u
            LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
            WHERE UPPER(COALESCE(ub.`badge_code`, '')) = ?
               OR UPPER(u.`username`) = ?
            LIMIT 1
        ");
        $uStmt->execute([$badgeInput, $badgeInput]);
        $target = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            liteJson(['ok' => false, 'error' => "No crew member found matching '{$badgeInput}'."], 404);
        }

        $targetId = (int) $target['id'];
        $badgeCode = strtoupper(trim((string) ($target['badge_code'] ?: ('REW-BADGE-' . str_pad((string) $targetId, 4, '0', STR_PAD_LEFT)))));
        $badgeStatus = strtolower(trim((string) ($target['badge_status'] ?? 'active')));
        $clearance = strtoupper(trim((string) ($target['clearance_level'] ?? 'L1_VENUE_BASIC')));

        $accessStatus = 'granted';
        $denialReason = null;

        if ((int) ($target['is_active'] ?? 1) === 0 || $badgeStatus !== 'active') {
            $accessStatus = 'denied';
            $denialReason = 'Badge status is ' . ($badgeStatus !== 'active' ? $badgeStatus : 'inactive account');
        } elseif ($checkpointType === 'stock_warehouse' && strpos($clearance, 'L1') === 0 && strtolower((string) ($target['stock_access_mode'] ?? 'none')) === 'none') {
            $accessStatus = 'denied';
            $denialReason = 'L1 Event Venue Crew badge does not permit Stock Warehouse entry';
        }

        // Determine paired check_in / check_out action for today
        $lastStmt = $pdo->prepare("
            SELECT `scan_action`
            FROM `attendance_logs`
            WHERE `user_id` = ? AND `access_status` = 'granted'
              AND `scan_action` IN ('check_in', 'check_out')
              AND DATE(`scanned_at`) = CURDATE()
            ORDER BY `id` DESC
            LIMIT 1
        ");
        $lastStmt->execute([$targetId]);
        $lastAction = (string) ($lastStmt->fetchColumn() ?: '');
        $nextAction = ($lastAction === 'check_in') ? 'check_out' : 'check_in';
        if ($accessStatus === 'denied') {
            $nextAction = 'access_verify';
        }

        $punctuality = 'on_time';
        if ($nextAction === 'check_in' && (int) date('H') >= 9) {
            $punctuality = 'late';
        } elseif ($nextAction !== 'check_in') {
            $punctuality = 'n/a';
        }

        $ins = $pdo->prepare("
            INSERT INTO `attendance_logs`
                (`user_id`, `badge_code`, `checkpoint_type`, `checkpoint_id`, `checkpoint_name`,
                 `scan_action`, `access_status`, `denial_reason`, `punctuality_status`,
                 `scanned_by`, `checkin_method`, `notes`, `scanned_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'lite_terminal', 'Recorded via RE_LOCATE Lite', NOW())
        ");
        $ins->execute([
            $targetId,
            $badgeCode,
            $checkpointType,
            $checkpointIdInt,
            $checkpointName,
            $nextAction,
            $accessStatus,
            $denialReason,
            $punctuality,
            $currentUser['id'],
        ]);

        liteJson([
            'ok' => true,
            'scan' => [
                'name' => trim((string) ($target['full_name'] ?: $target['username'])),
                'badge_code' => $badgeCode,
                'action' => $nextAction,
                'access_status' => $accessStatus,
                'denial_reason' => $denialReason,
                'checkpoint_name' => $checkpointName,
                'punctuality' => $punctuality,
            ],
            'telemetry' => liteCollectTelemetry($pdo),
        ]);
    } catch (Throwable $e) {
        liteJson(['ok' => false, 'error' => 'Scan failed: ' . $e->getMessage()], 500);
    }
}

if ($action === 'gemini_chat' && $method === 'POST') {
    $preset = trim((string) ($body['preset'] ?? ''));
    $message = trim((string) ($body['message'] ?? ''));
    $prevInteractionId = trim((string) ($body['previous_interaction_id'] ?? ''));
    $requestedModel = trim((string) ($body['model'] ?? ''));

    $presetPrompts = [
        'executive_brief' => 'Generate a concise Executive Shift Briefing based on the live telemetry: headcount on-site right now, today\'s punctuality, active events readiness, any denied gate alerts, and top 3 immediate supervisor actions.',
        'anomaly_audit' => 'Audit all denied gate scans, late arrivals, and pending shift-relief or leave requests from the live telemetry. Group findings by severity (High / Medium / Low) with specific staff names, badge codes, and recommended supervisor actions.',
        'fatigue_report' => 'Analyze the 14-day workforce overtime and fatigue data against company policy thresholds. Identify crew at High or Watch fatigue risk, highlight department workload imbalance, and suggest rotation or relief recommendations.',
        'whatsapp_wrapup' => 'Draft a concise, executive-ready WhatsApp Operations Status Update for Kigali management summarizing current on-site headcount, active event statuses, notable gate alerts, and pending approvals. Keep it crisp and ready to paste.',
    ];

    if ($preset !== '' && isset($presetPrompts[$preset])) {
        $message = $presetPrompts[$preset];
    }

    if ($message === '') {
        liteJson(['ok' => false, 'error' => 'Please enter a question or pick a quick briefing preset.'], 400);
    }

    $telemetry = liteCollectTelemetry($pdo);
    $systemInstruction = buildLiteGeminiSystemInstruction($telemetry, $currentUser);

    $result = callGeminiInteraction([
        'input' => $message,
        'system_instruction' => $systemInstruction,
        'model' => $requestedModel,
        'previous_interaction_id' => $prevInteractionId,
        'temperature' => 0.35,
    ]);

    if (!$result['ok']) {
        liteJson([
            'ok' => false,
            'error' => $result['error'] ?? 'Gemini request failed.',
        ], (int) ($result['http_status'] ?? 502));
    }

    liteJson([
        'ok' => true,
        'reply' => $result['text'],
        'interaction_id' => $result['interaction_id'],
        'model' => $result['model'],
        'usage' => $result['usage'],
        'grounded_at' => $telemetry['generated_at'],
        'db_online' => $telemetry['db_online'],
    ]);
}

liteJson(['ok' => false, 'error' => "Unknown action '{$action}'."], 404);
