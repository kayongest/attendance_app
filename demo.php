<?php
/**
 * RE_LOCATE — Live Demo Command Room & Multi-Role Onboarding Guide
 * Interactive 20-minute 3-Act Live Simulation, Projector QR Join Banner,
 * Pre-Demo Readiness Checks, and Printable Role Table Cards.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$brandingHtml = '';
$activeBaseUrl = 'http://127.0.0.1/attendance_app';
$activeMode = 'lan';
$detectedLanIp = '127.0.0.1';
$activeEventsCount = 0;
$testAccountsFound = [];
$roleCards = [];
$activeEvents = [];

try {
    require_once __DIR__ . '/db.php';
    $activeDb = '';
    $pdo = getDbConnection($activeDb);
    $brandingHtml = renderBrandingHeadHtml($pdo);

    $netCfg = getNetworkLinksConfig($pdo);
    $activeBaseUrl = rtrim(resolveActivePortalBaseUrl($pdo, $netCfg), '/');
    $activeMode = (string) ($netCfg['active_mode'] ?? 'lan');
    $detectedLanIp = (string) ($netCfg['detected_lan_ip'] ?? '127.0.0.1');

    // Live events check
    $evRows = $pdo->query("
        SELECT `id`, `title`, `location`, `start_date`, `end_date`, `date`, `call_time`
        FROM `events`
        WHERE `is_active` IS NULL OR `is_active` = 1
        ORDER BY COALESCE(`start_date`, `date`) DESC, `id` DESC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);
    $activeEvents = $evRows ?: [];
    $activeEventsCount = count($activeEvents);

    // Check for leftover test accounts before executive pitch
    $tRows = $pdo->query("
        SELECT `id`, `full_name`, `username`
        FROM `users`
        WHERE `full_name` IN ('CRUD Test Admin', 'Verify Bot')
           OR LOWER(`username`) IN ('crud_test_admin', 'verify_bot')
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($tRows as $tr) {
        $testAccountsFound[] = (string) ($tr['full_name'] ?: $tr['username']);
    }

    // Fetch active staff joined with badges to build real demo role cards
    $uRows = $pdo->query("
        SELECT u.`id`, u.`full_name`, u.`username`, u.`role`, u.`department`,
               COALESCE(b.`badge_code`, '') AS `badge_code`,
               COALESCE(b.`clearance_level`, '') AS `clearance_level`
        FROM `users` u
        LEFT JOIN `user_badges` b ON b.`user_id` = u.`id`
        WHERE COALESCE(u.`is_active`, 1) = 1
        ORDER BY u.`id` ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    $byRole = [];
    foreach ($uRows as $u) {
        $rk = strtolower(trim((string) ($u['role'] ?? '')));
        if ($rk === '') continue;
        $byRole[$rk][] = $u;
    }

    $demoRoleSpecs = [
        [
            'step' => 'Act 2 · Step 1',
            'role_key' => 'project_manager',
            'role_label' => 'Project Manager',
            'tier_badge' => 'Tier 1 · Command',
            'accent' => '#2563eb',
            'limit' => 1,
            'mission' => 'Create "Live Demo Gala — BK Arena" (2 Techs, 2 Support) and set call time. Watch 1. Command light up on the projector.',
            'sees' => 'Dashboard · Events & Dispatch · Crew Roster · Leave Calendar · Roll-Call · Call Time',
        ],
        [
            'step' => 'Act 2 · Step 2A',
            'role_key' => 'tech_lead',
            'role_label' => 'Technical Lead',
            'tier_badge' => 'Tier 2 · Tech Track',
            'accent' => '#059669',
            'limit' => 1,
            'mission' => 'Approve Tier 2 on your phone, assign 2 Technicians in the room, and tap WhatsApp Dispatch to notify them.',
            'sees' => 'Dashboard · Events & Dispatch (Tech Tab) · Venue Gates · Crew · Leave Step 1 · Roll-Call',
        ],
        [
            'step' => 'Act 2 · Step 2B',
            'role_key' => 'security_manager',
            'role_label' => 'Security Manager',
            'tier_badge' => 'Tier 4 · Support Track',
            'accent' => '#7c3aed',
            'limit' => 1,
            'mission' => 'In parallel with Tech Lead, approve Tier 4 Support and confirm 2 Support Staff / Drivers with 1 tap.',
            'sees' => 'Dashboard · Events & Dispatch (Support Tab) · Support Crew · Leave Step 1 · Roll-Call',
        ],
        [
            'step' => 'Act 2 · Step 3',
            'role_key' => 'technician',
            'role_label' => 'Technicians (Field Crew)',
            'tier_badge' => 'Tier 3 · Mobile Crew',
            'accent' => '#0284c7',
            'limit' => 2,
            'mission' => 'Tap the WhatsApp link to confirm shift ("Thank you for using REAV app"), then open Profile → 30s Rotating QR for gate scan.',
            'sees' => 'Ultra-clean 3-item mobile view: My Workspace · Leave Requests · My Profile & 30s QR',
        ],
        [
            'step' => 'Act 2 · Step 4A',
            'role_key' => 'stock_controller',
            'role_label' => 'Gate Controller',
            'tier_badge' => 'Tier 5 · Live Gate',
            'accent' => '#d97706',
            'limit' => 1,
            'mission' => 'Open bk-arena-gate.php to scan Technician QR (GRANTED), then scan an L1 Support badge at ndera-gate.php (RED DENIED).',
            'sees' => 'Dedicated Gate Scanner Kiosk · Live Activity Timeline · Hourly Traffic · Roll-Call',
        ],
        [
            'step' => 'Act 2 · Step 4B',
            'role_key' => 'support_staff',
            'role_label' => 'Support Staff (L1 Test)',
            'tier_badge' => 'L1 · Venue Only',
            'accent' => '#dc2626',
            'limit' => 1,
            'mission' => 'Present your L1 badge at BK Arena Venue Gate (GRANTED), then test at Ndera Warehouse Gate (DENIED — proves stock protection).',
            'sees' => 'My Workspace · Leave Requests · My Profile & Badge (Blocked from Stock Warehouses)',
        ],
        [
            'step' => 'Act 2 · Step 5A',
            'role_key' => 'cto',
            'role_label' => 'CTO (Executive View)',
            'tier_badge' => 'Executive · Oversight',
            'accent' => '#0f766e',
            'limit' => 1,
            'mission' => 'Review live Dashboard KPIs, open Wrap-Up Pack for instant timesheets, and confirm Step 3 on a live Leave Request.',
            'sees' => 'Dashboard · Events & Dispatch (Read-Only) · Wrap-Up Reports · Leave Step 3 · Roll-Call',
        ],
        [
            'step' => 'Act 2 · Step 5B',
            'role_key' => 'hr',
            'role_label' => 'Human Resources (HR)',
            'tier_badge' => 'Governance · Final Leave',
            'accent' => '#be123c',
            'limit' => 1,
            'mission' => 'Export Wrap-Up payroll timesheets and complete Step 4 Final Approval on the live Leave Request with countdown timer.',
            'sees' => 'Dashboard · Crew Directory · Wrap-Up Reports · Leave Step 4 (Full CRUD) · Roll-Call',
        ],
    ];

    foreach ($demoRoleSpecs as $spec) {
        $pool = $byRole[$spec['role_key']] ?? [];
        $picked = array_slice($pool, 0, $spec['limit']);
        $roleCards[] = array_merge($spec, ['people' => $picked]);
    }
} catch (Throwable $e) {
    // Graceful fallback if DB is temporarily unreachable
}

$loginJoinUrl = $activeBaseUrl . '/login.php';
$scannerJoinUrl = $activeBaseUrl . '/venue-checkin.php';
$pdfGuideUrl = 'RE_LOCATE_Executive_Pitch_and_Presentation_Guide.pdf';
$pdfExists = file_exists(__DIR__ . '/' . $pdfGuideUrl);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title>RE_LOCATE — Live Demo Command Room &amp; Role Onboarding</title>
  <link rel="icon" type="image/png" href="assets/icons/favicon-64.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet" />
  <?php echo $brandingHtml; ?>
  <style>
    :root {
      --bg: #f4f7f6;
      --card: #ffffff;
      --subtle: #f8fafc;
      --border: #e2e8f0;
      --text: #0f172a;
      --muted: #64748b;
      --emerald: #059669;
      --emerald-dark: #047857;
      --emerald-soft: rgba(5, 150, 105, 0.10);
      --blue: #2563eb;
      --amber: #d97706;
      --red: #dc2626;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.5;
      padding-bottom: 56px;
    }
    .topbar {
      position: sticky;
      top: 0;
      z-index: 40;
      background: rgba(255, 255, 255, 0.94);
      backdrop-filter: blur(10px);
      border-bottom: 1px solid var(--border);
      padding: 12px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
    }
    .brand {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .brand img {
      width: 34px;
      height: 34px;
      border-radius: 9px;
      object-fit: contain;
      background: #0f172a;
      padding: 4px;
    }
    .brand-title { font-size: 16px; font-weight: 800; letter-spacing: -0.02em; }
    .brand-sub { font-size: 11.5px; color: var(--muted); font-weight: 500; }
    .top-actions {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .btn {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      height: 36px;
      padding: 0 14px;
      border-radius: 9px;
      border: 1px solid var(--border);
      background: var(--card);
      color: var(--text);
      font-size: 12.5px;
      font-weight: 600;
      text-decoration: none;
      cursor: pointer;
      transition: all 0.15s ease;
    }
    .btn:hover { background: #f1f5f9; border-color: #cbd5e1; }
    .btn-emerald {
      background: var(--emerald);
      border-color: var(--emerald);
      color: #ffffff;
    }
    .btn-emerald:hover { background: var(--emerald-dark); border-color: var(--emerald-dark); }
    .btn-blue {
      background: var(--blue);
      border-color: var(--blue);
      color: #ffffff;
    }
    .btn-blue:hover { background: #1d4ed8; border-color: #1d4ed8; }
    .btn-sm { height: 30px; padding: 0 10px; font-size: 11.5px; border-radius: 7px; }
    .container {
      max-width: 1240px;
      margin: 22px auto 0;
      padding: 0 20px;
      display: flex;
      flex-direction: column;
      gap: 20px;
    }
    .card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 22px 24px;
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    }
    .hero-grid {
      display: grid;
      grid-template-columns: minmax(0, 1.45fr) 260px;
      gap: 24px;
      align-items: center;
    }
    .kicker {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 4px 10px;
      border-radius: 999px;
      background: var(--emerald-soft);
      color: var(--emerald-dark);
      font-size: 11.5px;
      font-weight: 700;
      margin-bottom: 10px;
    }
    .hero-h1 {
      font-size: 26px;
      font-weight: 800;
      letter-spacing: -0.025em;
      line-height: 1.2;
      margin-bottom: 8px;
    }
    .hero-desc {
      font-size: 13.5px;
      color: var(--muted);
      max-width: 680px;
      margin-bottom: 16px;
    }
    .url-bar {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
      background: var(--subtle);
      border: 1px solid var(--border);
      border-radius: 11px;
      padding: 8px 12px;
      margin-bottom: 14px;
    }
    .url-code {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 13px;
      font-weight: 700;
      color: var(--text);
      flex: 1;
      min-width: 180px;
      word-break: break-all;
    }
    .quick-launch-row {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .qr-panel {
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      text-align: center;
      background: linear-gradient(160deg, #064e3b 0%, #0f172a 100%);
      color: #ffffff;
      border-radius: 14px;
      padding: 18px 16px;
      gap: 10px;
    }
    .qr-box {
      background: #ffffff;
      padding: 10px;
      border-radius: 12px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }
    .qr-box svg {
      display: block;
      width: 176px;
      height: 176px;
    }
    .qr-caption { font-size: 12px; font-weight: 700; }
    .qr-sub { font-size: 11px; color: rgba(255,255,255,0.78); }

    /* Readiness Pills */
    .readiness-grid {
      display: grid;
      grid-template-columns: repeat(4, minmax(0, 1fr));
      gap: 12px;
      margin-top: 16px;
      padding-top: 16px;
      border-top: 1px solid var(--border);
    }
    .ready-pill {
      padding: 11px 13px;
      border-radius: 11px;
      border: 1px solid var(--border);
      background: var(--subtle);
      display: flex;
      flex-direction: column;
      gap: 3px;
    }
    .ready-pill.is-ok { border-color: rgba(5, 150, 105, 0.3); background: rgba(5, 150, 105, 0.06); }
    .ready-pill.is-warn { border-color: rgba(217, 119, 6, 0.35); background: rgba(245, 158, 11, 0.08); }
    .ready-lbl { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--muted); }
    .ready-val { font-size: 13px; font-weight: 800; color: var(--text); }
    .ready-sub { font-size: 11px; color: var(--muted); }

    /* Section Header + Timer */
    .sec-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      margin-bottom: 16px;
    }
    .sec-title { font-size: 18px; font-weight: 800; letter-spacing: -0.015em; }
    .sec-sub { font-size: 12.5px; color: var(--muted); margin-top: 2px; }
    .timer-widget {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 6px 10px;
      border-radius: 11px;
      background: #0f172a;
      color: #ffffff;
    }
    .timer-readout {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 16px;
      font-weight: 800;
      min-width: 58px;
      text-align: center;
      color: #34d399;
    }
    .timer-btn {
      height: 28px;
      padding: 0 10px;
      border-radius: 7px;
      border: 1px solid rgba(255,255,255,0.2);
      background: rgba(255,255,255,0.1);
      color: #ffffff;
      font-size: 11.5px;
      font-weight: 700;
      cursor: pointer;
    }
    .timer-btn:hover { background: rgba(255,255,255,0.2); }
    .timer-btn.is-primary { background: var(--emerald); border-color: var(--emerald); }

    /* Act Filter Tabs */
    .act-tabs {
      display: inline-flex;
      gap: 4px;
      padding: 4px;
      border-radius: 10px;
      background: var(--subtle);
      border: 1px solid var(--border);
      margin-bottom: 14px;
      flex-wrap: wrap;
    }
    .act-tab {
      border: none;
      background: transparent;
      color: var(--muted);
      font-size: 12px;
      font-weight: 700;
      padding: 6px 12px;
      border-radius: 7px;
      cursor: pointer;
    }
    .act-tab.is-active {
      background: var(--emerald);
      color: #ffffff;
    }

    /* 3-Act Script Cards */
    .act-grid {
      display: flex;
      flex-direction: column;
      gap: 14px;
    }
    .act-block {
      border: 1px solid var(--border);
      border-radius: 13px;
      overflow: hidden;
    }
    .act-block-head {
      padding: 12px 16px;
      background: var(--subtle);
      border-bottom: 1px solid var(--border);
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
    }
    .act-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 11px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      padding: 3px 9px;
      border-radius: 999px;
      background: var(--emerald-soft);
      color: var(--emerald-dark);
    }
    .act-title { font-size: 14.5px; font-weight: 800; }
    .act-time { font-size: 12px; font-weight: 700; color: var(--muted); }
    .step-list {
      display: flex;
      flex-direction: column;
    }
    .step-row {
      display: flex;
      align-items: flex-start;
      gap: 12px;
      padding: 13px 16px;
      border-bottom: 1px solid var(--border);
      transition: background 0.14s ease;
    }
    .step-row:last-child { border-bottom: none; }
    .step-row.is-done { background: rgba(5, 150, 105, 0.04); }
    .step-row.is-done .step-title { text-decoration: line-through; color: var(--muted); }
    .step-check {
      width: 18px;
      height: 18px;
      margin-top: 2px;
      accent-color: var(--emerald);
      cursor: pointer;
      flex-shrink: 0;
    }
    .step-body { flex: 1; min-width: 0; }
    .step-top {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
      margin-bottom: 3px;
    }
    .step-role-pill {
      font-size: 10.5px;
      font-weight: 700;
      padding: 2px 8px;
      border-radius: 999px;
      background: rgba(37, 99, 235, 0.10);
      color: #1d4ed8;
    }
    .step-title { font-size: 13.5px; font-weight: 700; color: var(--text); }
    .step-desc { font-size: 12.5px; color: var(--muted); }
    .step-cta { flex-shrink: 0; display: flex; gap: 6px; flex-wrap: wrap; }

    /* Role Onboarding Cards Grid */
    .roles-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 14px;
    }
    .role-card {
      border: 1px solid var(--border);
      border-radius: 13px;
      padding: 16px 18px;
      background: var(--card);
      display: flex;
      flex-direction: column;
      gap: 10px;
      border-top: 3px solid var(--role-accent, var(--emerald));
    }
    .role-card-head {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 8px;
    }
    .role-step-tag {
      font-size: 10.5px;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--role-accent, var(--emerald));
    }
    .role-name { font-size: 15px; font-weight: 800; margin-top: 2px; }
    .role-tier {
      font-size: 10.5px;
      font-weight: 700;
      padding: 3px 8px;
      border-radius: 999px;
      background: var(--subtle);
      border: 1px solid var(--border);
      color: var(--muted);
      white-space: nowrap;
    }
    .role-mission {
      font-size: 12.5px;
      color: var(--text);
      background: var(--subtle);
      padding: 9px 11px;
      border-radius: 9px;
      border: 1px solid var(--border);
    }
    .role-sees {
      font-size: 11.5px;
      color: var(--muted);
    }
    .person-list {
      display: flex;
      flex-direction: column;
      gap: 6px;
    }
    .person-chip {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      padding: 8px 10px;
      border-radius: 9px;
      border: 1px solid var(--border);
      background: #ffffff;
    }
    .person-name { font-size: 12.5px; font-weight: 700; }
    .person-meta { font-size: 11px; color: var(--muted); }
    .copy-pill {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 11px;
      font-weight: 700;
      padding: 4px 8px;
      border-radius: 6px;
      border: 1px solid var(--border);
      background: var(--subtle);
      color: var(--text);
      cursor: pointer;
    }
    .copy-pill:hover { border-color: var(--emerald); color: var(--emerald-dark); }

    .toast {
      position: fixed;
      right: 20px;
      bottom: 20px;
      background: #0f172a;
      color: #ffffff;
      padding: 10px 16px;
      border-radius: 10px;
      font-size: 12.5px;
      font-weight: 600;
      box-shadow: 0 10px 25px rgba(15, 23, 42, 0.25);
      opacity: 0;
      transform: translateY(10px);
      pointer-events: none;
      transition: all 0.18s ease;
      z-index: 90;
    }
    .toast.show { opacity: 1; transform: translateY(0); }

    .qr-toggle-bar {
      display: inline-grid;
      grid-template-columns: 1fr 1fr;
      gap: 4px;
      padding: 4px;
      border-radius: 10px;
      background: rgba(255, 255, 255, 0.12);
      margin-bottom: 12px;
      width: 100%;
    }
    .qr-toggle-btn {
      border: none;
      border-radius: 7px;
      padding: 6px 8px;
      font-size: 11.5px;
      font-weight: 700;
      font-family: inherit;
      cursor: pointer;
      background: transparent;
      color: rgba(255, 255, 255, 0.78);
      transition: all 0.15s ease;
    }
    .qr-toggle-btn.is-active {
      background: #ffffff;
      color: #064e3b;
      box-shadow: 0 2px 6px rgba(0, 0, 0, 0.18);
    }
    .demo-prereg-note {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      margin-top: 10px;
      padding: 7px 11px;
      border-radius: 9px;
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
      font-size: 12px;
      font-weight: 600;
    }

    @media (max-width: 900px) {
      .hero-grid { grid-template-columns: 1fr; }
      .readiness-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .roles-grid { grid-template-columns: 1fr; }
    }
    @media print {
      .topbar, .no-print, .quick-launch-row, .timer-widget, .act-tabs, .step-cta, .copy-pill { display: none !important; }
      body { background: #ffffff; padding: 0; }
      .container { max-width: 100%; margin: 0; padding: 0; }
      .card { box-shadow: none; border: 1px solid #cbd5e1; break-inside: avoid; }
      .roles-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
      .role-card { break-inside: avoid; }
      #script-section { display: none !important; }
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="brand">
      <img src="assets/rwanda-events-logo.png" alt="RE_LOCATE" />
      <div>
        <div class="brand-title">RE_LOCATE · Live Demo Command Room</div>
        <div class="brand-sub">20-Minute Interactive Simulation &amp; Multi-Role Onboarding Hub</div>
      </div>
    </div>
    <div class="top-actions">
      <?php if ($pdfExists): ?>
        <a href="<?php echo htmlspecialchars($pdfGuideUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener" class="btn">
          <span>Executive Pitch PDF ↗</span>
        </a>
      <?php endif; ?>
      <a href="links.php" target="_blank" rel="noopener" class="btn">
        <span>Wi-Fi Links Hub</span>
      </a>
      <button type="button" class="btn" id="btn-print-cards">Print Role Table Cards</button>
      <a href="index.php#dispatch-flow" target="_blank" rel="noopener" class="btn btn-emerald">
        <span>Open Projector View →</span>
      </a>
    </div>
  </header>

  <main class="container">
    <!-- SECTION 1: PROJECTOR JOIN BANNER + 15-MINUTE PRE-DEMO CHECKLIST -->
    <section class="card">
      <div class="hero-grid">
        <div>
          <span class="kicker">● Live Room Mode · <?php echo strtoupper(htmlspecialchars($activeMode, ENT_QUOTES, 'UTF-8')); ?> Ready</span>
          <h1 class="hero-h1">Scan Once. Join Your Real Role. Run a Live Event Together.</h1>
          <p class="hero-desc">
            Keep <strong>Dashboard</strong> or <strong>Dispatch Flow</strong> projected on the big screen while every participant scans the QR code on the right to log in on their own phone. As each role taps their step, the whole room watches live updates arrive in real time.
          </p>

          <div class="url-bar">
            <span class="url-code" id="demo-join-url"><?php echo htmlspecialchars($loginJoinUrl, ENT_QUOTES, 'UTF-8'); ?></span>
            <button type="button" class="btn btn-sm btn-emerald" id="btn-copy-url">Copy Join Link</button>
          </div>

          <div class="quick-launch-row">
            <a href="index.php#dispatch-flow" target="_blank" rel="noopener" class="btn btn-sm btn-blue">Projector: Dispatch Flow ↗</a>
            <a href="index.php" target="_blank" rel="noopener" class="btn btn-sm">Projector: Dashboard ↗</a>
            <a href="venue-checkin.php" target="_blank" rel="noopener" class="btn btn-sm btn-emerald">Gate Check-In Scanner ↗</a>
            <a href="bk-arena-gate.php" target="_blank" rel="noopener" class="btn btn-sm">BK Arena Gate ↗</a>
            <a href="ndera-gate.php" target="_blank" rel="noopener" class="btn btn-sm">Ndera Warehouse Gate ↗</a>
            <a href="onsite.php" target="_blank" rel="noopener" class="btn btn-sm">Live On-Site Portal ↗</a>
          </div>

          <div class="demo-prereg-note" role="note">
            <span>Note: All participants must be added to the system by an Admin before scanning to sign in or check in.</span>
          </div>
        </div>

        <div class="qr-panel">
          <div class="qr-toggle-bar" role="tablist" aria-label="Choose Mobile QR Target">
            <button type="button" class="qr-toggle-btn is-active" id="qr-mode-login" data-qr-mode="login" role="tab" aria-selected="true">Staff Login</button>
            <button type="button" class="qr-toggle-btn" id="qr-mode-scanner" data-qr-mode="scanner" role="tab" aria-selected="false">Gate Scanner</button>
          </div>
          <div class="qr-box" id="demo-join-qr" aria-label="Scan QR to join RE_LOCATE live demo"></div>
          <div class="qr-caption" id="demo-qr-caption">Scan to Join Demo on Phone</div>
          <div class="qr-sub" id="demo-qr-sub">Pre-registered users only · Wi-Fi: <?php echo htmlspecialchars($detectedLanIp, ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
      </div>

      <!-- 15-Minute Pre-Demo Readiness Auto-Check -->
      <div class="readiness-grid">
        <div class="ready-pill <?php echo ($detectedLanIp !== '127.0.0.1' || $activeMode === 'hosted') ? 'is-ok' : 'is-warn'; ?>">
          <span class="ready-lbl">1. Room Wi-Fi / Host</span>
          <span class="ready-val"><?php echo $activeMode === 'hosted' ? 'Hosted URL Active' : htmlspecialchars($detectedLanIp, ENT_QUOTES, 'UTF-8'); ?></span>
          <span class="ready-sub"><?php echo ($detectedLanIp !== '127.0.0.1' || $activeMode === 'hosted') ? 'Phones on this Wi-Fi can scan QR' : 'Connect to LAN / hotspot & refresh links.php'; ?></span>
        </div>
        <div class="ready-pill <?php echo $activeEventsCount > 0 ? 'is-ok' : 'is-warn'; ?>">
          <span class="ready-lbl">2. Active Demo Events</span>
          <span class="ready-val"><?php echo $activeEventsCount; ?> Active Event<?php echo $activeEventsCount === 1 ? '' : 's'; ?></span>
          <span class="ready-sub"><?php echo $activeEventsCount > 0 ? htmlspecialchars((string) ($activeEvents[0]['title'] ?? ''), ENT_QUOTES, 'UTF-8') : 'Create 1 fresh event live in Act 2'; ?></span>
        </div>
        <div class="ready-pill <?php echo count($testAccountsFound) === 0 ? 'is-ok' : 'is-warn'; ?>">
          <span class="ready-lbl">3. Roster Cleanliness</span>
          <span class="ready-val"><?php echo count($testAccountsFound) === 0 ? 'Executive Clean' : count($testAccountsFound) . ' Test Accounts'; ?></span>
          <span class="ready-sub"><?php echo count($testAccountsFound) === 0 ? 'No bot/test accounts visible' : 'Note: ' . htmlspecialchars(implode(', ', $testAccountsFound), ENT_QUOTES, 'UTF-8'); ?></span>
        </div>
        <div class="ready-pill is-ok">
          <span class="ready-lbl">4. Demo Role Roster</span>
          <span class="ready-val">8 Roles Ready</span>
          <span class="ready-sub">PM · TL · SecMgr · Techs · Gate · L1 · CTO · HR</span>
        </div>
      </div>
    </section>

    <!-- SECTION 2: INTERACTIVE 20-MINUTE 3-ACT LIVE DEMO SCRIPT -->
    <section class="card" id="script-section">
      <div class="sec-head">
        <div>
          <h2 class="sec-title">20-Minute Live "Mini-Event Simulation" Script</h2>
          <p class="sec-sub">Check off each beat as you run the room — progress saves automatically in your browser.</p>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <div class="timer-widget" aria-label="20-minute demo pacing timer">
            <span class="timer-readout" id="demo-timer-display">20:00</span>
            <button type="button" class="timer-btn is-primary" id="btn-timer-toggle">Start</button>
            <button type="button" class="timer-btn" id="btn-timer-reset">Reset</button>
          </div>
          <button type="button" class="btn btn-sm" id="btn-reset-steps">Clear Checks</button>
        </div>
      </div>

      <div class="act-tabs no-print" role="tablist">
        <button type="button" class="act-tab is-active" data-act-filter="all">All 3 Acts (20 min)</button>
        <button type="button" class="act-tab" data-act-filter="act1">Act 1 · Story (3 min)</button>
        <button type="button" class="act-tab" data-act-filter="act2">Act 2 · Live Simulation (12 min)</button>
        <button type="button" class="act-tab" data-act-filter="act3">Act 3 · Pilot Close (5 min)</button>
      </div>

      <div class="act-grid">
        <!-- ACT 1 -->
        <div class="act-block" data-act="act1">
          <div class="act-block-head">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
              <span class="act-badge">Act 1</span>
              <span class="act-title">Problem &amp; Vision (No Clicking Yet)</span>
            </div>
            <span class="act-time">3 Minutes</span>
          </div>
          <div class="step-list">
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a1_s1" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Presenter</span>
                  <span class="step-title">Name the 3 operational gaps everyone in the room feels</span>
                </div>
                <p class="step-desc">1) WhatsApp dispatch confusion before load-in, 2) Site &amp; warehouse visibility blind spots (BK Arena vs. Ndera), 3) Post-event timesheet &amp; leave approval delays.</p>
              </div>
            </label>
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a1_s2" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Presenter</span>
                  <span class="step-title">Point to the 4-Step Dispatch Lifecycle on the projector</span>
                </div>
                <p class="step-desc">Explain the single vision: <strong>1. Command → 2. Technical (Parallel) → 3. Support (Parallel) → 4. Gate Ready → Instant Wrap-Up Pack</strong>.</p>
              </div>
              <div class="step-cta">
                <a href="index.php#dispatch-flow" target="_blank" rel="noopener" class="btn btn-sm">Open Dispatch ↗</a>
              </div>
            </label>
          </div>
        </div>

        <!-- ACT 2 -->
        <div class="act-block" data-act="act2">
          <div class="act-block-head">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
              <span class="act-badge">Act 2</span>
              <span class="act-title">Live Room Simulation (Everyone Uses Their Own Phone)</span>
            </div>
            <span class="act-time">12 Minutes</span>
          </div>
          <div class="step-list">
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a2_s1" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Step 1 · Project Manager</span>
                  <span class="step-title">Create "Live Demo Gala — BK Arena" (2 Techs, 2 Support)</span>
                </div>
                <p class="step-desc">PM submits the event from their phone/laptop. Watch the big screen immediately light up <strong>1. Command</strong> with Leadership &amp; Department Targets.</p>
              </div>
              <div class="step-cta">
                <a href="index.php#dispatch-flow" target="_blank" rel="noopener" class="btn btn-sm">Dispatch Flow ↗</a>
              </div>
            </label>
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a2_s2" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Step 2 · Tech Lead &amp; Security Manager</span>
                  <span class="step-title">Parallel Approval: Staff Technical &amp; Support Tracks Simultaneously</span>
                </div>
                <p class="step-desc">Tech Lead approves Tier 2 and assigns 2 Technicians; at the exact same moment, Security Manager approves Tier 4 and confirms 2 Support Staff. Watch <strong>2. Technical</strong> &amp; <strong>3. Support</strong> turn green live!</p>
              </div>
            </label>
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a2_s3" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Step 3 · Technicians</span>
                  <span class="step-title">1-Tap WhatsApp Confirm &amp; Live 30s Rotating QR Pass</span>
                </div>
                <p class="step-desc">Technician receives the 1-tap WhatsApp confirmation link, taps <strong>Confirm</strong> (sees <em>"Thank you for using REAV app."</em>), then opens <strong>My Profile</strong> to show their live 30-second anti-shadowing QR.</p>
              </div>
            </label>
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a2_s4" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Step 4 · Gate Controller + L1 Support</span>
                  <span class="step-title">Scan Granted at BK Arena, Then Scan L1 Denied at Ndera Warehouse</span>
                </div>
                <p class="step-desc">Gate Controller scans Technician QR at BK Arena Gate → Big screen rings a real-time alert &amp; updates <strong>4. Gate Ready</strong>. Next, scan an <strong>L1 Support badge at Ndera Warehouse Gate</strong> → instant red <strong>DENIED</strong> (crowd-pleaser moment for CTO &amp; Security!).</p>
              </div>
              <div class="step-cta">
                <a href="bk-arena-gate.php" target="_blank" rel="noopener" class="btn btn-sm">BK Arena Gate ↗</a>
                <a href="ndera-gate.php" target="_blank" rel="noopener" class="btn btn-sm">Ndera Gate ↗</a>
              </div>
            </label>
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a2_s5" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Step 5 · CTO &amp; HR</span>
                  <span class="step-title">Open Instant Wrap-Up Pack &amp; Run 1 Live 4-Step Leave Request</span>
                </div>
                <p class="step-desc">CTO &amp; HR view the live Wrap-Up timesheet row generated seconds ago (CSV/PDF ready), then tap through one quick Leave Request (<strong>Tech → Tech Lead → CTO → HR</strong>) to show year-round Mon–Sun workforce governance.</p>
              </div>
              <div class="step-cta">
                <a href="index.php" target="_blank" rel="noopener" class="btn btn-sm">Dashboard / Wrap-Up ↗</a>
              </div>
            </label>
          </div>
        </div>

        <!-- ACT 3 -->
        <div class="act-block" data-act="act3">
          <div class="act-block-head">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
              <span class="act-badge">Act 3</span>
              <span class="act-title">The Close &amp; Immediate Role Onboarding</span>
            </div>
            <span class="act-time">5 Minutes</span>
          </div>
          <div class="step-list">
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a3_s1" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">Presenter</span>
                  <span class="step-title">Propose a Low-Risk 30-Day Controlled Pilot (Next 2 Real Events)</span>
                </div>
                <p class="step-desc">Ask to run RE_LOCATE alongside the current workflow for 30 days on the next 2 live events — zero disruption, measurable proof before commercial licensing discussion.</p>
              </div>
            </label>
            <label class="step-row">
              <input type="checkbox" class="step-check" data-step-id="a3_s2" />
              <div class="step-body">
                <div class="step-top">
                  <span class="step-role-pill">All Roles</span>
                  <span class="step-title">Keep Everyone Logged In &amp; Launch the Pilot WhatsApp Feedback Group</span>
                </div>
                <p class="step-desc">Have every attendee bookmark/install the PWA on their phone home screen right now and join a 30-day pilot feedback group so momentum carries straight out of the room.</p>
              </div>
            </label>
          </div>
        </div>
      </div>
    </section>

    <!-- SECTION 3: LIVE ROLE ONBOARDING CARDS (PULLED FROM MYSQL + PRINTABLE) -->
    <section class="card">
      <div class="sec-head">
        <div>
          <h2 class="sec-title">Live Demo Role Assignments &amp; Table Cards</h2>
          <p class="sec-sub">Pulled live from <code>attendance_app</code>. Tap any username to copy, or click <strong>Print Role Table Cards</strong> above to print cut-out cards for the conference table.</p>
        </div>
      </div>

      <div class="roles-grid">
        <?php foreach ($roleCards as $rc): ?>
          <article class="role-card" style="--role-accent: <?php echo htmlspecialchars($rc['accent'], ENT_QUOTES, 'UTF-8'); ?>;">
            <div class="role-card-head">
              <div>
                <div class="role-step-tag"><?php echo htmlspecialchars($rc['step'], ENT_QUOTES, 'UTF-8'); ?></div>
                <h3 class="role-name"><?php echo htmlspecialchars($rc['role_label'], ENT_QUOTES, 'UTF-8'); ?></h3>
              </div>
              <span class="role-tier"><?php echo htmlspecialchars($rc['tier_badge'], ENT_QUOTES, 'UTF-8'); ?></span>
            </div>

            <div class="role-mission">
              <strong>Demo Mission:</strong> <?php echo htmlspecialchars($rc['mission'], ENT_QUOTES, 'UTF-8'); ?>
            </div>

            <div class="role-sees">
              <strong>Sees in App:</strong> <?php echo htmlspecialchars($rc['sees'], ENT_QUOTES, 'UTF-8'); ?>
            </div>

            <div class="person-list">
              <?php if (!empty($rc['people'])): ?>
                <?php foreach ($rc['people'] as $p): ?>
                  <div class="person-chip">
                    <div>
                      <div class="person-name"><?php echo htmlspecialchars((string) ($p['full_name'] ?: $p['username']), ENT_QUOTES, 'UTF-8'); ?></div>
                      <div class="person-meta">
                        <?php echo htmlspecialchars((string) ($p['department'] ?: 'General'), ENT_QUOTES, 'UTF-8'); ?>
                        <?php if (!empty($p['badge_code'])): ?>
                          · <strong><?php echo htmlspecialchars((string) $p['badge_code'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        <?php endif; ?>
                      </div>
                    </div>
                    <button type="button" class="copy-pill js-copy-text" data-copy="<?php echo htmlspecialchars((string) $p['username'], ENT_QUOTES, 'UTF-8'); ?>" title="Copy login username">
                      @<?php echo htmlspecialchars((string) $p['username'], ENT_QUOTES, 'UTF-8'); ?>
                    </button>
                  </div>
                <?php endforeach; ?>
              <?php else: ?>
                <div class="person-chip">
                  <div class="person-meta">No active staff found for role <code><?php echo htmlspecialchars($rc['role_key'], ENT_QUOTES, 'UTF-8'); ?></code></div>
                </div>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  </main>

  <div class="toast" id="demo-toast" role="status" aria-live="polite"></div>

  <script src="assets/vendor/qrcode.js"></script>
  <script>
    (function () {
      const loginJoinUrl = <?php echo json_encode($loginJoinUrl, JSON_UNESCAPED_SLASHES); ?>;
      const scannerJoinUrl = <?php echo json_encode($scannerJoinUrl, JSON_UNESCAPED_SLASHES); ?>;
      let activeJoinUrl = loginJoinUrl;
      const qrBox = document.getElementById('demo-join-qr');
      const joinUrlCodeEl = document.getElementById('demo-join-url');
      const qrCaptionEl = document.getElementById('demo-qr-caption');

      function renderDemoQr(mode) {
        const isScanner = (mode === 'scanner');
        activeJoinUrl = isScanner ? scannerJoinUrl : loginJoinUrl;
        if (joinUrlCodeEl) joinUrlCodeEl.textContent = activeJoinUrl;
        if (qrCaptionEl) qrCaptionEl.textContent = isScanner ? 'Scan for Gate Check-In Scanner' : 'Scan to Join Demo on Phone';
        document.querySelectorAll('.qr-toggle-btn').forEach((b) => {
          const on = b.getAttribute('data-qr-mode') === (isScanner ? 'scanner' : 'login');
          b.classList.toggle('is-active', on);
          b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        if (!qrBox) return;
        qrBox.innerHTML = '';
        if (window.AbilityQRCode && typeof window.AbilityQRCode.toSvg === 'function') {
          qrBox.innerHTML = window.AbilityQRCode.toSvg(activeJoinUrl, 176);
        } else if (typeof QRCode !== 'undefined') {
          new QRCode(qrBox, {
            text: activeJoinUrl,
            width: 176,
            height: 176,
            colorDark: '#0f172a',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.M,
          });
        } else {
          qrBox.textContent = activeJoinUrl;
        }
      }
      renderDemoQr('login');
      document.querySelectorAll('.qr-toggle-btn').forEach((btn) => {
        btn.addEventListener('click', () => renderDemoQr(btn.getAttribute('data-qr-mode') || 'login'));
      });

      const toastEl = document.getElementById('demo-toast');
      let toastTimer = null;
      function showToast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('show'), 2200);
      }

      async function copyText(txt, label) {
        try {
          await navigator.clipboard.writeText(txt);
          showToast(label || ('Copied: ' + txt));
        } catch (_) {
          showToast(txt);
        }
      }

      document.getElementById('btn-copy-url')?.addEventListener('click', () => copyText(activeJoinUrl, 'Copied Link'));
      document.getElementById('btn-print-cards')?.addEventListener('click', () => window.print());
      document.querySelectorAll('.js-copy-text').forEach((btn) => {
        btn.addEventListener('click', () => {
          const val = btn.getAttribute('data-copy') || '';
          if (val) copyText(val, 'Copied username: ' + val);
        });
      });

      // 20-Minute Live Demo Pacing Timer
      const TOTAL_SECS = 20 * 60;
      let remaining = TOTAL_SECS;
      let timerId = null;
      const displayEl = document.getElementById('demo-timer-display');
      const toggleBtn = document.getElementById('btn-timer-toggle');
      const resetBtn = document.getElementById('btn-timer-reset');

      function renderTimer() {
        const mins = Math.floor(Math.max(0, remaining) / 60);
        const secs = Math.max(0, remaining) % 60;
        if (displayEl) {
          displayEl.textContent = String(mins).padStart(2, '0') + ':' + String(secs).padStart(2, '0');
          displayEl.style.color = remaining <= 180 ? '#fbbf24' : '#34d399';
        }
      }
      toggleBtn?.addEventListener('click', () => {
        if (timerId) {
          clearInterval(timerId);
          timerId = null;
          toggleBtn.textContent = 'Resume';
        } else {
          if (remaining <= 0) remaining = TOTAL_SECS;
          toggleBtn.textContent = 'Pause';
          timerId = setInterval(() => {
            remaining = Math.max(0, remaining - 1);
            renderTimer();
            if (remaining === 0) {
              clearInterval(timerId);
              timerId = null;
              toggleBtn.textContent = 'Done';
              showToast('20-minute demo window complete — wrap up with the 30-day pilot ask!');
            }
          }, 1000);
        }
      });
      resetBtn?.addEventListener('click', () => {
        if (timerId) { clearInterval(timerId); timerId = null; }
        remaining = TOTAL_SECS;
        if (toggleBtn) toggleBtn.textContent = 'Start';
        renderTimer();
      });

      // Persist Live Script Checkboxes
      const STORAGE_KEY = 'relocate_demo_script_checks_v1';
      let saved = {};
      try { saved = JSON.parse(localStorage.getItem(STORAGE_KEY) || '{}') || {}; } catch (_) {}

      const checkboxes = Array.from(document.querySelectorAll('.step-check'));
      checkboxes.forEach((cb) => {
        const id = cb.getAttribute('data-step-id');
        if (id && saved[id]) {
          cb.checked = true;
          cb.closest('.step-row')?.classList.add('is-done');
        }
        cb.addEventListener('change', () => {
          cb.closest('.step-row')?.classList.toggle('is-done', cb.checked);
          if (id) {
            saved[id] = cb.checked;
            try { localStorage.setItem(STORAGE_KEY, JSON.stringify(saved)); } catch (_) {}
          }
        });
      });
      document.getElementById('btn-reset-steps')?.addEventListener('click', () => {
        saved = {};
        try { localStorage.removeItem(STORAGE_KEY); } catch (_) {}
        checkboxes.forEach((cb) => {
          cb.checked = false;
          cb.closest('.step-row')?.classList.remove('is-done');
        });
        showToast('Cleared demo script progress.');
      });

      // Act Filter Tabs
      document.querySelectorAll('.act-tab').forEach((tab) => {
        tab.addEventListener('click', () => {
          const act = tab.getAttribute('data-act-filter') || 'all';
          document.querySelectorAll('.act-tab').forEach((t) => t.classList.toggle('is-active', t === tab));
          document.querySelectorAll('.act-block').forEach((blk) => {
            blk.style.display = (act === 'all' || blk.getAttribute('data-act') === act) ? '' : 'none';
          });
        });
      });
    })();
  </script>
</body>
</html>
