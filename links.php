<?php
/**
 * aBility Manager — Dedicated Gate & Venue Links Hub
 * Alternate cleanly between "On Same Wi-Fi (LAN)" and "Online (Hosted)" modes
 * for all Facility Gates, Event Venues, Technician Mobile QR Scanner, and On-Site portals.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$brandingHtml = '';
$defaultBrandingTheme = null;
$csrfToken = '';
$isAdmin = false;
$callerName = '';
$initialPayload = [
    'config' => [
        'active_mode' => 'lan',
        'lan_scheme' => 'https',
        'lan_host' => '127.0.0.1',
        'lan_base_path' => '/attendance_app',
        'hosted_base_url' => '',
        'detected_lan_ip' => '127.0.0.1',
        'lan_base_url' => 'https://127.0.0.1/attendance_app',
    ],
    'active_base_url' => 'https://127.0.0.1/attendance_app',
    'facilities' => [],
    'venues' => [],
];

try {
    require_once __DIR__ . '/db.php';
    $activeDb = '';
    $pdo = getDbConnection($activeDb);
    $csrfToken = getSessionCsrfToken();
    $brandingHtml = renderBrandingHeadHtml($pdo);
    $bCfg = getBrandingConfig($pdo);
    if (!empty($bCfg['default_theme']) && in_array($bCfg['default_theme'], ['dark', 'light'], true)) {
        $defaultBrandingTheme = $bCfg['default_theme'];
    }
    if (!empty($_SESSION['auth_user_id'])) {
        $uSt = $pdo->prepare("SELECT `full_name`, `username`, `role` FROM `users` WHERE `id` = ? LIMIT 1");
        $uSt->execute([(int) $_SESSION['auth_user_id']]);
        $uRow = $uSt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $callerName = (string) ($uRow['full_name'] ?: $uRow['username']);
            $role = strtolower(trim((string) ($uRow['role'] ?? '')));
            $isAdmin = in_array($role, ['admin', 'manager', 'administrator'], true);
        }
    }

    $netCfg = getNetworkLinksConfig($pdo);
    $activeBase = resolveActivePortalBaseUrl($pdo, $netCfg);

    $facilities = [];
    $wRows = $pdo->query("SELECT `id`, `name`, `code`, `location`, `open_time`, `close_time`, `terminal_pin`, `checkin_policy` FROM `stock_locations` WHERE `is_active` = 1 ORDER BY `id` ASC")->fetchAll(PDO::FETCH_ASSOC);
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
            'hours' => substr((string) ($w['open_time'] ?? '08:00'), 0, 5) . ' – ' . substr((string) ($w['close_time'] ?? '18:00'), 0, 5),
            'has_pin' => trim((string) ($w['terminal_pin'] ?? '')) !== '',
            'policy' => (string) ($w['checkin_policy'] ?? 'hybrid'),
            'rel_path' => $relPath,
        ];
    }

    $venues = [];
    $eRows = $pdo->query("SELECT `id`, `title`, `location`, `date`, `start_date`, `end_date`, `call_time`, `terminal_pin`, `checkin_policy`, `dispatch_status` FROM `events` WHERE `is_active` IS NULL OR `is_active` = 1 ORDER BY COALESCE(`start_date`, `date`) DESC, `id` DESC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($eRows as $e) {
        $eid = (string) $e['id'];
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

    $initialPayload = [
        'config' => $netCfg,
        'active_base_url' => $activeBase,
        'facilities' => $facilities,
        'venues' => $venues,
    ];
} catch (Throwable $e) {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    $csrfToken = (string) $_SESSION['csrf_token'];
}

$initialTheme = $defaultBrandingTheme ?: 'light';
if (!empty($_COOKIE['ability_theme']) && in_array($_COOKIE['ability_theme'], ['dark', 'light'], true)) {
    $initialTheme = $_COOKIE['ability_theme'];
}
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo htmlspecialchars($initialTheme, ENT_QUOTES, 'UTF-8'); ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>" />
  <link rel="icon" type="image/png" href="assets/icons/favicon-64.png" />
  <?php echo $brandingHtml . "\n"; ?>
  <title>Gate &amp; Venue Links Hub (Wi-Fi / Hosted) — aBility Manager</title>
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('ability_theme');
        if (saved === 'dark' || saved === 'light') {
          document.documentElement.setAttribute('data-theme', saved);
        }
      } catch (e) {}
    })();
  </script>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    :root {
      --bg-page: #f3f6f5;
      --bg-card: #ffffff;
      --bg-subtle: #f6f9f8;
      --border: #dce6e3;
      --text-main: #1b2430;
      --text-sub: #5c6b7a;
      --text-muted: #8494a4;
      --accent: #24695c;
      --accent-hover: #1b5247;
      --accent-soft: #e8f3f0;
      --blue: #2563eb;
      --blue-soft: #eff6ff;
      --amber: #b45309;
      --amber-soft: #fffbeb;
      --shadow: 0 8px 24px rgba(15, 23, 42, 0.06);
    }
    [data-theme="dark"] {
      --bg-page: #0c1218;
      --bg-card: #131c24;
      --bg-subtle: #19242f;
      --border: #253442;
      --text-main: #edf4f7;
      --text-sub: #9cb0bf;
      --text-muted: #6e8394;
      --accent: #2f9682;
      --accent-hover: #247867;
      --accent-soft: rgba(47, 150, 130, 0.16);
      --blue: #60a5fa;
      --blue-soft: rgba(59, 130, 246, 0.15);
      --amber: #fbbf24;
      --amber-soft: rgba(245, 158, 11, 0.15);
      --shadow: 0 14px 36px rgba(0, 0, 0, 0.45);
    }
    body {
      background: var(--bg-page);
      color: var(--text-main);
      font-family: var(--brand-font-family, 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif);
      min-height: 100vh;
      padding: 20px 16px 48px;
      line-height: 1.45;
    }
    .shell {
      max-width: 1120px;
      margin: 0 auto;
    }
    .topbar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      flex-wrap: wrap;
      margin-bottom: 18px;
    }
    .brand-left {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .brand-left img {
      width: 34px;
      height: 34px;
      border-radius: 8px;
      object-fit: contain;
    }
    .brand-left h1 {
      font-size: 19px;
      font-weight: 800;
      letter-spacing: -0.01em;
    }
    .brand-left p {
      font-size: 12.5px;
      color: var(--text-sub);
    }
    .topbar-actions {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      border-radius: 8px;
      font-size: 12.5px;
      font-weight: 600;
      padding: 8px 13px;
      cursor: pointer;
      text-decoration: none;
      font-family: inherit;
      transition: all 0.15s ease;
      border: 1px solid var(--border);
      background: var(--bg-card);
      color: var(--text-main);
      white-space: nowrap;
    }
    .btn:hover { border-color: var(--accent); color: var(--accent); }
    .btn-primary {
      background: var(--accent);
      border-color: var(--accent);
      color: #ffffff;
    }
    .btn-primary:hover {
      background: var(--accent-hover);
      border-color: var(--accent-hover);
      color: #ffffff;
    }
    .btn-sm {
      padding: 6px 10px;
      font-size: 11.5px;
      border-radius: 6px;
    }
    .card {
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: 14px;
      padding: 20px;
      box-shadow: var(--shadow);
      margin-bottom: 18px;
    }
    .mode-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 14px;
      flex-wrap: wrap;
      margin-bottom: 16px;
    }
    .mode-switch-group {
      display: inline-grid;
      grid-template-columns: 1fr 1fr;
      gap: 6px;
      padding: 5px;
      background: var(--bg-subtle);
      border: 1px solid var(--border);
      border-radius: 12px;
      width: 100%;
      max-width: 480px;
    }
    .mode-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      border: 1px solid transparent;
      border-radius: 9px;
      padding: 10px 14px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      background: transparent;
      color: var(--text-sub);
      font-family: inherit;
      transition: all 0.16s ease;
    }
    .mode-btn.active {
      background: var(--accent);
      color: #ffffff;
      box-shadow: 0 4px 12px rgba(36, 105, 92, 0.25);
    }
    .active-url-strip {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
      padding: 11px 14px;
      border-radius: 10px;
      background: var(--accent-soft);
      border: 1px solid var(--border);
      margin-bottom: 16px;
    }
    .active-url-strip code {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 13px;
      font-weight: 700;
      color: var(--accent);
      word-break: break-all;
    }
    .pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      font-size: 11px;
      font-weight: 700;
      padding: 3px 9px;
      border-radius: 999px;
      background: var(--bg-subtle);
      border: 1px solid var(--border);
      color: var(--text-sub);
    }
    .pill.green { background: var(--accent-soft); color: var(--accent); border-color: transparent; }
    .pill.blue { background: var(--blue-soft); color: var(--blue); border-color: transparent; }
    .pill.amber { background: var(--amber-soft); color: var(--amber); border-color: transparent; }
    .config-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 14px;
    }
    .config-box {
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 14px;
      background: var(--bg-subtle);
      transition: border-color 0.15s ease;
    }
    .config-box.is-selected {
      border-color: var(--accent);
      box-shadow: 0 0 0 2px rgba(36, 105, 92, 0.12);
    }
    .config-box h3 {
      font-size: 13.5px;
      font-weight: 700;
      margin-bottom: 4px;
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .config-box .desc {
      font-size: 11.5px;
      color: var(--text-sub);
      margin-bottom: 10px;
    }
    .field-row {
      display: grid;
      grid-template-columns: 96px 1fr 1fr;
      gap: 8px;
    }
    .field label {
      display: block;
      font-size: 11px;
      font-weight: 700;
      color: var(--text-sub);
      margin-bottom: 4px;
    }
    .input {
      width: 100%;
      padding: 8px 10px;
      border-radius: 7px;
      border: 1px solid var(--border);
      background: var(--bg-card);
      color: var(--text-main);
      font-size: 12.5px;
      font-family: inherit;
      outline: none;
    }
    .input:focus { border-color: var(--accent); }
    .section-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
      margin-bottom: 12px;
    }
    .section-head h2 {
      font-size: 15.5px;
      font-weight: 800;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .links-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
      gap: 12px;
    }
    .link-card {
      border: 1px solid var(--border);
      border-radius: 11px;
      padding: 14px;
      background: var(--bg-subtle);
      display: flex;
      flex-direction: column;
      gap: 9px;
    }
    .link-card.featured {
      background: var(--bg-card);
      border-color: var(--accent);
    }
    .link-card-top {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 8px;
    }
    .link-card-title {
      font-size: 14px;
      font-weight: 800;
      color: var(--text-main);
    }
    .link-card-meta {
      font-size: 11.5px;
      color: var(--text-sub);
      margin-top: 2px;
    }
    .url-box {
      font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
      font-size: 11.5px;
      padding: 8px 10px;
      border-radius: 7px;
      background: var(--bg-card);
      border: 1px solid var(--border);
      color: var(--text-main);
      word-break: break-all;
      user-select: all;
    }
    .link-card-actions {
      display: flex;
      align-items: center;
      gap: 6px;
      flex-wrap: wrap;
      margin-top: auto;
    }
    .toast {
      position: fixed;
      top: 18px;
      right: 18px;
      background: var(--accent);
      color: #ffffff;
      padding: 10px 16px;
      border-radius: 8px;
      font-size: 12.5px;
      font-weight: 600;
      box-shadow: 0 10px 26px rgba(0, 0, 0, 0.22);
      z-index: 9999;
      opacity: 0;
      transform: translateY(-10px);
      pointer-events: none;
      transition: all 0.2s ease;
    }
    .toast.show { opacity: 1; transform: translateY(0); }
    .toast.err { background: #dc2626; }
    .modal-backdrop {
      position: fixed;
      inset: 0;
      background: rgba(10, 18, 26, 0.65);
      display: none;
      align-items: center;
      justify-content: center;
      z-index: 10000;
      padding: 16px;
    }
    .modal-backdrop.open { display: flex; }
    .modal-card {
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: 14px;
      padding: 22px;
      width: 360px;
      max-width: 100%;
      text-align: center;
      box-shadow: 0 22px 48px rgba(0, 0, 0, 0.35);
    }
    .qr-stage {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 14px;
      background: #ffffff;
      border-radius: 12px;
      border: 1px solid #e2e8f0;
      margin: 14px 0;
    }
    @media (max-width: 820px) {
      .config-grid { grid-template-columns: 1fr; }
      .field-row { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
  <div id="toast" class="toast" role="status" aria-live="polite"></div>

  <div class="shell">
    <!-- Top Navigation -->
    <header class="topbar">
      <div class="brand-left">
        <img class="js-brand-logo-img" data-brand-logo="1" src="assets/rwanda-events-logo.png" alt="aBility" />
        <div>
          <h1>Dedicated Gate &amp; Venue Links Hub</h1>
          <p>Switch all facility gate, event venue &amp; mobile scanner links between <strong>Same Wi-Fi (LAN)</strong> and <strong>Online (Hosted)</strong>.</p>
        </div>
      </div>
      <div class="topbar-actions">
        <a href="index.php" class="btn">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
          <span>Dashboard</span>
        </a>
        <button type="button" id="btn-theme-toggle" class="btn">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 3a9 9 0 0 0 0 18z" fill="currentColor" stroke="none"/></svg>
          <span>Theme</span>
        </button>
      </div>
    </header>

    <!-- Network Mode Switcher Card -->
    <section class="card">
      <div class="mode-header">
        <div>
          <div style="font-size:15px;font-weight:800;margin-bottom:2px;">Environment Mode</div>
          <div style="font-size:12px;color:var(--text-sub);">Alternate instantly between local Wi-Fi testing and your live hosted domain.</div>
        </div>
        <div class="mode-switch-group" role="tablist" aria-label="Network Link Mode">
          <button type="button" class="mode-btn" id="mode-btn-lan" data-mode="lan">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
            <span>On Same Wi-Fi (LAN)</span>
          </button>
          <button type="button" class="mode-btn" id="mode-btn-hosted" data-mode="hosted">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
            <span>Online (Hosted)</span>
          </button>
        </div>
      </div>

      <div class="active-url-strip">
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span class="pill green" id="active-mode-pill">Active: Same Wi-Fi (LAN)</span>
          <code id="active-base-url-display">—</code>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <?php if ($isAdmin): ?>
            <button type="button" id="btn-save-network-cfg" class="btn btn-primary btn-sm">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
              <span>Save Mode Globally</span>
            </button>
          <?php else: ?>
            <a href="login.php" class="pill amber" style="text-decoration:none;">Sign in as Admin to save globally</a>
          <?php endif; ?>
        </div>
      </div>

      <div class="config-grid">
        <!-- LAN Settings -->
        <div class="config-box" id="box-lan-cfg">
          <h3>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
            <span>Same Wi-Fi (LAN) Settings</span>
          </h3>
          <div class="desc">Used when gate laptops &amp; technician phones are on the same local Wi-Fi router. HTTPS enables mobile camera + GPS.</div>
          <div class="field-row">
            <div class="field">
              <label for="cfg-lan-scheme">Protocol</label>
              <select id="cfg-lan-scheme" class="input">
                <option value="https">https://</option>
                <option value="http">http://</option>
              </select>
            </div>
            <div class="field">
              <label for="cfg-lan-host">PC Wi-Fi IP</label>
              <input type="text" id="cfg-lan-host" class="input" placeholder="10.37.241.12" />
            </div>
            <div class="field">
              <label for="cfg-lan-path">Folder Path</label>
              <input type="text" id="cfg-lan-path" class="input" placeholder="/attendance_app" />
            </div>
          </div>
          <div style="display:flex;align-items:center;justify-content:space-between;margin-top:8px;font-size:11px;color:var(--text-sub);gap:8px;flex-wrap:wrap;">
            <span>Detected PC IP: <strong id="detected-lan-ip-label">—</strong></span>
            <button type="button" id="btn-use-detected-ip" class="btn btn-sm">Use Detected IP</button>
          </div>
        </div>

        <!-- Hosted Settings -->
        <div class="config-box" id="box-hosted-cfg">
          <h3>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
            <span>Online (Hosted) Domain</span>
          </h3>
          <div class="desc">Enter your production domain once deployed (works over 4G/5G anywhere with automatic HTTPS for camera &amp; GPS).</div>
          <div class="field">
            <label for="cfg-hosted-url">Hosted Base URL (no trailing slash)</label>
            <input type="url" id="cfg-hosted-url" class="input" placeholder="https://attendance.rwandaevents.com" />
          </div>
          <div style="margin-top:8px;font-size:11px;color:var(--text-sub);">
            Saving Hosted mode updates every gate terminal's rotating Venue QR automatically.
          </div>
        </div>
      </div>
    </section>

    <!-- Core Mobile & Portal Links -->
    <section class="card">
      <div class="section-head">
        <h2>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
          <span>Technician Mobile Scanner &amp; Core Portals</span>
        </h2>
        <span class="pill blue">Bookmark on Technician Phones</span>
      </div>
      <div class="links-grid" id="core-links-grid"></div>
    </section>

    <!-- All Facility Gates -->
    <section class="card">
      <div class="section-head">
        <h2>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 8.35V20a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V8.35A2 2 0 0 1 3.26 6.5l8-3.2a2 2 0 0 1 1.48 0l8 3.2A2 2 0 0 1 22 8.35Z"/><rect x="6" y="10" width="12" height="12"/></svg>
          <span>All Facility Gates</span>
        </h2>
        <span class="pill" id="facility-count-pill">0 Gates</span>
      </div>
      <div class="links-grid" id="facilities-links-grid"></div>
    </section>

    <!-- All Event Venues -->
    <section class="card">
      <div class="section-head">
        <h2>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 21h18"/><path d="M4 21V9l8-5 8 5v12"/><path d="M9 21v-6h6v6"/></svg>
          <span>All Event Venues (Dedicated Event Gates)</span>
        </h2>
        <span class="pill" id="venue-count-pill">0 Venues</span>
      </div>
      <div class="links-grid" id="venues-links-grid"></div>
    </section>
  </div>

  <!-- QR Share Modal -->
  <div class="modal-backdrop" id="qr-modal" role="dialog" aria-modal="true" aria-labelledby="qr-modal-title">
    <div class="modal-card">
      <h3 id="qr-modal-title" style="font-size:16px;font-weight:800;margin-bottom:4px;">Scan Link QR</h3>
      <p id="qr-modal-sub" style="font-size:12px;color:var(--text-sub);">Point a phone camera here to open directly.</p>
      <div class="qr-stage" id="qr-modal-stage"></div>
      <div class="url-box" id="qr-modal-url" style="margin-bottom:14px;text-align:left;"></div>
      <div style="display:flex;gap:8px;justify-content:center;">
        <button type="button" id="qr-modal-copy" class="btn btn-primary btn-sm">Copy URL</button>
        <a href="#" id="qr-modal-open" target="_blank" rel="noopener" class="btn btn-sm">Open ↗</a>
        <button type="button" id="qr-modal-close" class="btn btn-sm">Close</button>
      </div>
    </div>
  </div>

  <script src="assets/vendor/qrcode.js"></script>
  <script>
    (function () {
      'use strict';
      const INITIAL = <?php echo json_encode($initialPayload, JSON_UNESCAPED_SLASHES); ?>;
      const IS_ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
      let csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

      let cfg = Object.assign({
        active_mode: 'lan',
        lan_scheme: 'https',
        lan_host: '127.0.0.1',
        lan_base_path: '/attendance_app',
        hosted_base_url: '',
        detected_lan_ip: '127.0.0.1',
      }, INITIAL.config || {});
      const facilities = Array.isArray(INITIAL.facilities) ? INITIAL.facilities : [];
      const venues = Array.isArray(INITIAL.venues) ? INITIAL.venues : [];

      const toastEl = document.getElementById('toast');
      let toastTimer = null;
      function showToast(msg, isErr = false) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.className = 'toast show' + (isErr ? ' err' : '');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('show'), 2800);
      }

      function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
      }

      function computeBaseUrl() {
        const lanScheme = (document.getElementById('cfg-lan-scheme')?.value || cfg.lan_scheme || 'https');
        let lanHost = (document.getElementById('cfg-lan-host')?.value || cfg.lan_host || cfg.detected_lan_ip || '127.0.0.1').trim();
        lanHost = lanHost.replace(/^https?:\/\//i, '').replace(/\/.*$/, '') || '127.0.0.1';
        let lanPath = (document.getElementById('cfg-lan-path')?.value ?? cfg.lan_base_path ?? '').trim();
        if (lanPath && !lanPath.startsWith('/')) lanPath = '/' + lanPath;
        lanPath = lanPath.replace(/\/+$/, '');
        const lanBase = `${lanScheme}://${lanHost}${lanPath}`;

        let hosted = (document.getElementById('cfg-hosted-url')?.value || cfg.hosted_base_url || '').trim().replace(/\/+$/, '');
        if (hosted && !/^https?:\/\//i.test(hosted)) hosted = 'https://' + hosted;

        if (cfg.active_mode === 'hosted') {
          return hosted || lanBase;
        }
        return lanBase;
      }

      function buildFullUrl(relPath) {
        const base = computeBaseUrl().replace(/\/+$/, '');
        const rel = String(relPath || '').replace(/^\/+/, '');
        return `${base}/${rel}`;
      }

      const ICON_COPY = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
      const ICON_QR = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="3" height="3"/><line x1="21" y1="14" x2="21" y2="21"/><line x1="14" y1="21" x2="21" y2="21"/></svg>';
      const ICON_EXT = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>';

      function renderCard(item) {
        const fullUrl = buildFullUrl(item.relPath);
        return `
          <div class="link-card${item.featured ? ' featured' : ''}">
            <div class="link-card-top">
              <div>
                <div class="link-card-title">${esc(item.title)}</div>
                <div class="link-card-meta">${esc(item.meta)}</div>
              </div>
              <span class="pill ${esc(item.badgeCls || '')}">${esc(item.badgeText || '')}</span>
            </div>
            <div class="url-box">${esc(fullUrl)}</div>
            <div class="link-card-actions">
              <button type="button" class="btn btn-primary btn-sm js-copy-url" data-url="${esc(fullUrl)}" data-label="${esc(item.title)}">${ICON_COPY}<span>Copy</span></button>
              <button type="button" class="btn btn-sm js-show-qr" data-url="${esc(fullUrl)}" data-title="${esc(item.title)}" data-sub="${esc(item.meta)}">${ICON_QR}<span>QR</span></button>
              <a href="${esc(fullUrl)}" target="_blank" rel="noopener" class="btn btn-sm">${ICON_EXT}<span>Open</span></a>
            </div>
          </div>
        `;
      }

      function renderAll() {
        const isHosted = cfg.active_mode === 'hosted';
        const hostedVal = (document.getElementById('cfg-hosted-url')?.value || cfg.hosted_base_url || '').trim();
        const activeBase = computeBaseUrl();

        document.getElementById('mode-btn-lan')?.classList.toggle('active', !isHosted);
        document.getElementById('mode-btn-hosted')?.classList.toggle('active', isHosted);
        document.getElementById('box-lan-cfg')?.classList.toggle('is-selected', !isHosted);
        document.getElementById('box-hosted-cfg')?.classList.toggle('is-selected', isHosted);

        const modePill = document.getElementById('active-mode-pill');
        if (modePill) {
          if (isHosted && !hostedVal) {
            modePill.textContent = 'Hosted Mode (Enter domain below — falling back to LAN)';
            modePill.className = 'pill amber';
          } else if (isHosted) {
            modePill.textContent = 'Active: Online (Hosted)';
            modePill.className = 'pill blue';
          } else {
            modePill.textContent = 'Active: Same Wi-Fi (LAN)';
            modePill.className = 'pill green';
          }
        }
        const baseDisp = document.getElementById('active-base-url-display');
        if (baseDisp) baseDisp.textContent = activeBase;

        const coreItems = [
          {
            title: 'Technician Mobile QR Scanner',
            meta: 'Single bookmarkable link for technicians to scan any Gate or Venue QR',
            badgeText: 'Mobile Scanner',
            badgeCls: 'green',
            relPath: 'venue-checkin.php',
            featured: true,
          },
          {
            title: 'Live On-Site Crew Portal',
            meta: 'Read-only live headcount & on-site personnel directory',
            badgeText: 'On-Site View',
            badgeCls: 'blue',
            relPath: 'onsite.php',
          },
          {
            title: 'Staff & Technician Login',
            meta: 'Sign in to access Live Pass QR (ABPASS1) & shift assignments',
            badgeText: 'Auth',
            badgeCls: '',
            relPath: 'login.php',
          },
        ];
        document.getElementById('core-links-grid').innerHTML = coreItems.map(renderCard).join('');

        document.getElementById('facility-count-pill').textContent = `${facilities.length} Gate${facilities.length === 1 ? '' : 's'}`;
        document.getElementById('facilities-links-grid').innerHTML = facilities.length
          ? facilities.map((f) => renderCard({
              title: f.name,
              meta: `${f.code ? f.code + ' · ' : ''}${f.location || 'Kigali'} · ${f.hours}`,
              badgeText: f.has_pin ? 'PIN Locked' : 'No PIN',
              badgeCls: f.has_pin ? 'green' : 'amber',
              relPath: f.rel_path,
            })).join('')
          : '<div style="font-size:12.5px;color:var(--text-sub);">No active facility gates found.</div>';

        document.getElementById('venue-count-pill').textContent = `${venues.length} Venue${venues.length === 1 ? '' : 's'}`;
        document.getElementById('venues-links-grid').innerHTML = venues.length
          ? venues.map((v) => renderCard({
              title: v.title,
              meta: `${v.location || 'Event Venue'}${v.start_date ? ' · ' + v.start_date : ''} · Call ${v.call_time}`,
              badgeText: v.has_pin ? 'PIN Locked' : 'No PIN',
              badgeCls: v.has_pin ? 'blue' : 'amber',
              relPath: v.rel_path,
            })).join('')
          : '<div style="font-size:12.5px;color:var(--text-sub);">No active event venues found.</div>';
      }

      async function saveGlobalConfig(silentIfNotAdmin = false) {
        if (!IS_ADMIN) {
          if (!silentIfNotAdmin) showToast('Sign in as Administrator to save globally.', true);
          return;
        }
        const payload = {
          active_mode: cfg.active_mode,
          lan_scheme: document.getElementById('cfg-lan-scheme')?.value || 'https',
          lan_host: (document.getElementById('cfg-lan-host')?.value || '').trim(),
          lan_base_path: (document.getElementById('cfg-lan-path')?.value || '').trim(),
          hosted_base_url: (document.getElementById('cfg-hosted-url')?.value || '').trim(),
          csrf_token: csrfToken,
        };
        const btn = document.getElementById('btn-save-network-cfg');
        if (btn) btn.disabled = true;
        try {
          const res = await fetch('api.php?action=save_network_links_config', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(payload),
          });
          const data = await res.json().catch(() => null);
          if (data && data.csrf_token) csrfToken = data.csrf_token;
          if (res.ok && data && data.ok) {
            cfg = Object.assign(cfg, data.config || {});
            hydrateInputs();
            renderAll();
            showToast(cfg.active_mode === 'hosted' ? 'Switched globally to Online (Hosted) mode.' : 'Switched globally to Same Wi-Fi (LAN) mode.');
          } else {
            showToast((data && data.error) || 'Could not save network mode.', true);
          }
        } catch (e) {
          showToast('Network error saving mode.', true);
        } finally {
          if (btn) btn.disabled = false;
        }
      }

      function hydrateInputs() {
        const s = document.getElementById('cfg-lan-scheme');
        const h = document.getElementById('cfg-lan-host');
        const p = document.getElementById('cfg-lan-path');
        const hu = document.getElementById('cfg-hosted-url');
        const det = document.getElementById('detected-lan-ip-label');
        if (s) s.value = cfg.lan_scheme || 'https';
        if (h) h.value = cfg.lan_host || cfg.detected_lan_ip || '';
        if (p) p.value = cfg.lan_base_path ?? '/attendance_app';
        if (hu) hu.value = cfg.hosted_base_url || '';
        if (det) det.textContent = cfg.detected_lan_ip || '127.0.0.1';
      }

      document.getElementById('mode-btn-lan')?.addEventListener('click', () => {
        cfg.active_mode = 'lan';
        renderAll();
        if (IS_ADMIN) saveGlobalConfig(true);
      });

      document.getElementById('mode-btn-hosted')?.addEventListener('click', () => {
        cfg.active_mode = 'hosted';
        renderAll();
        const hu = document.getElementById('cfg-hosted-url');
        if (hu && !hu.value.trim()) {
          hu.focus();
          showToast('Enter your hosted domain URL, then click Save Mode Globally.');
        } else if (IS_ADMIN) {
          saveGlobalConfig(true);
        }
      });

      ['cfg-lan-scheme', 'cfg-lan-host', 'cfg-lan-path', 'cfg-hosted-url'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) {
          el.addEventListener('input', renderAll);
          el.addEventListener('change', renderAll);
        }
      });

      document.getElementById('btn-use-detected-ip')?.addEventListener('click', () => {
        const h = document.getElementById('cfg-lan-host');
        if (h) h.value = cfg.detected_lan_ip || '127.0.0.1';
        renderAll();
        showToast('Applied detected PC Wi-Fi IP: ' + (cfg.detected_lan_ip || '127.0.0.1'));
      });

      document.getElementById('btn-save-network-cfg')?.addEventListener('click', () => saveGlobalConfig(false));

      // Copy & QR Modal Delegation
      const qrModal = document.getElementById('qr-modal');
      const qrStage = document.getElementById('qr-modal-stage');
      const qrUrlEl = document.getElementById('qr-modal-url');
      const qrTitleEl = document.getElementById('qr-modal-title');
      const qrSubEl = document.getElementById('qr-modal-sub');
      const qrOpenEl = document.getElementById('qr-modal-open');
      let activeQrUrl = '';

      document.body.addEventListener('click', async (e) => {
        const copyBtn = e.target.closest('.js-copy-url');
        if (copyBtn) {
          const u = copyBtn.getAttribute('data-url') || '';
          const lbl = copyBtn.getAttribute('data-label') || 'URL';
          try {
            await navigator.clipboard.writeText(u);
            showToast('Copied ' + lbl);
          } catch (_) {
            showToast('Copy failed — select URL text manually.', true);
          }
          return;
        }
        const qrBtn = e.target.closest('.js-show-qr');
        if (qrBtn) {
          activeQrUrl = qrBtn.getAttribute('data-url') || '';
          if (qrTitleEl) qrTitleEl.textContent = qrBtn.getAttribute('data-title') || 'Link QR';
          if (qrSubEl) qrSubEl.textContent = qrBtn.getAttribute('data-sub') || '';
          if (qrUrlEl) qrUrlEl.textContent = activeQrUrl;
          if (qrOpenEl) qrOpenEl.href = activeQrUrl;
          if (qrStage) {
            if (window.AbilityQRCode && typeof window.AbilityQRCode.toSvg === 'function') {
              qrStage.innerHTML = window.AbilityQRCode.toSvg(activeQrUrl, 196);
            } else {
              qrStage.textContent = activeQrUrl;
            }
          }
          qrModal?.classList.add('open');
        }
      });

      document.getElementById('qr-modal-copy')?.addEventListener('click', async () => {
        if (!activeQrUrl) return;
        try {
          await navigator.clipboard.writeText(activeQrUrl);
          showToast('Copied link to clipboard');
        } catch (_) {}
      });
      document.getElementById('qr-modal-close')?.addEventListener('click', () => qrModal?.classList.remove('open'));
      qrModal?.addEventListener('click', (e) => { if (e.target === qrModal) qrModal.classList.remove('open'); });

      document.getElementById('btn-theme-toggle')?.addEventListener('click', () => {
        const cur = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
        const next = cur === 'dark' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', next);
        try {
          localStorage.setItem('ability_theme', next);
          document.cookie = `ability_theme=${next};path=/;max-age=31536000;SameSite=Lax`;
        } catch (_) {}
      });

      hydrateInputs();
      renderAll();
    })();
  </script>
</body>
</html>
