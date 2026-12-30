<?php
/**
 * RE_LOCATE Lite — Streamlined Attendance Operations + Gemini AI Copilot
 * Runs alongside the existing full application without altering any existing files.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

liteEnsureSession();
$csrfToken = liteCsrfToken();

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$cookieTheme = (!empty($_COOKIE['ability_theme']) && in_array($_COOKIE['ability_theme'], ['dark', 'light'], true))
    ? $_COOKIE['ability_theme']
    : 'light';

$dbInfo = liteConnectDb();
$currentUser = liteFetchCurrentUser($dbInfo['pdo']);
$isAuthed = $currentUser !== null;
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?= htmlspecialchars($cookieTheme, ENT_QUOTES, 'UTF-8') ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
  <title>RE_LOCATE Lite — Operations &amp; Gemini Copilot</title>
  <link rel="icon" type="image/png" href="../assets/icons/favicon-64.png" />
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
  <link rel="stylesheet" href="styles.css?v=20261230_v1" />
</head>
<body>
  <!-- =================================================================== -->
  <!-- SIGN-IN GATE (Shares session & users table with Full RE_LOCATE App) -->
  <!-- =================================================================== -->
  <section id="lite-login-screen" class="login-screen<?= $isAuthed ? ' is-hidden' : '' ?>">
    <div class="login-card">
      <div class="login-brand">
        <img src="../assets/rwanda-events-logo.png" alt="RE_LOCATE" class="brand-logo" onerror="this.style.display='none'" />
        <div>
          <div class="brand-title-row">
            <h1>RE_LOCATE</h1>
            <span class="lite-pill">LITE + GEMINI</span>
          </div>
          <p class="muted">Lightweight Gate Operations &amp; AI Attendance Analyst</p>
        </div>
      </div>

      <div id="login-db-warning" class="banner banner-warn<?= $dbInfo['pdo'] ? ' is-hidden' : '' ?>">
        <?= htmlspecialchars((string) ($dbInfo['error'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
      </div>

      <form id="lite-login-form" class="login-form" autocomplete="on">
        <label class="field">
          <span>Username or Email</span>
          <input type="text" id="login-identifier" name="identifier" placeholder="e.g. admin or name@company.rw" required autocomplete="username" />
        </label>
        <label class="field">
          <span>Password</span>
          <input type="password" id="login-password" name="password" placeholder="Enter your password" required autocomplete="current-password" />
        </label>
        <div id="login-error" class="banner banner-danger is-hidden"></div>
        <button type="submit" id="login-submit-btn" class="btn btn-primary btn-block">Sign In to RE_LOCATE Lite</button>
      </form>

      <div class="login-footer">
        <a href="../index.php" class="text-link">Switch to Full RE_LOCATE App &rarr;</a>
      </div>
    </div>
  </section>

  <!-- =================================================================== -->
  <!-- MAIN LITE WORKSPACE (2-Column: Live Operations + Gemini Copilot)    -->
  <!-- =================================================================== -->
  <div id="lite-app-shell" class="app-shell<?= $isAuthed ? '' : ' is-hidden' ?>">
    <header class="topbar">
      <div class="topbar-left">
        <div class="brand-inline">
          <img src="../assets/rwanda-events-logo.png" alt="RE_LOCATE" class="brand-logo-sm" onerror="this.style.display='none'" />
          <span class="brand-text">RE_LOCATE</span>
          <span class="lite-pill">LITE</span>
        </div>
        <span class="status-pill" id="db-status-pill" title="Shared MySQL database connection">
          <span class="dot" id="db-status-dot"></span>
          <span id="db-status-text">Connecting...</span>
        </span>
        <span class="status-pill gemini-pill" id="gemini-status-pill" title="Gemini Interactions API status">
          <span class="dot" id="gemini-status-dot"></span>
          <span id="gemini-status-text">Gemini</span>
        </span>
      </div>

      <div class="topbar-right">
        <a href="../index.php" class="btn btn-ghost btn-sm" title="Open the full existing RE_LOCATE application">
          Full App &nearr;
        </a>
        <button type="button" id="btn-refresh" class="btn btn-ghost btn-sm" title="Refresh live database telemetry">
          &#8635; Refresh
        </button>
        <button type="button" id="btn-theme-toggle" class="btn btn-ghost btn-sm" title="Toggle Light / Dark theme">
          &#9680; Theme
        </button>
        <div class="user-chip" id="user-chip">
          <span class="user-name" id="user-chip-name">—</span>
          <span class="user-meta" id="user-chip-meta">—</span>
        </div>
        <button type="button" id="btn-logout" class="btn btn-danger-soft btn-sm">Sign Out</button>
      </div>
    </header>

    <div id="global-db-banner" class="banner banner-warn top-banner is-hidden"></div>

    <main class="workspace-grid">
      <!-- LEFT COLUMN: Live Operations (Lite) -->
      <section class="ops-column">
        <!-- KPI Row -->
        <div class="kpi-grid">
          <article class="kpi-card">
            <span class="kpi-label">On-Site Now</span>
            <strong class="kpi-value" id="kpi-onsite">—</strong>
            <span class="kpi-sub" id="kpi-staff-total">of — active staff</span>
          </article>
          <article class="kpi-card">
            <span class="kpi-label">Today Check-Ins</span>
            <strong class="kpi-value" id="kpi-checkins">—</strong>
            <span class="kpi-sub" id="kpi-late">— late · — check-outs</span>
          </article>
          <article class="kpi-card kpi-alert">
            <span class="kpi-label">Denied Scans</span>
            <strong class="kpi-value" id="kpi-denied-today">—</strong>
            <span class="kpi-sub" id="kpi-denied-7d">— in last 7 days</span>
          </article>
          <article class="kpi-card">
            <span class="kpi-label">Active Events</span>
            <strong class="kpi-value" id="kpi-events">—</strong>
            <span class="kpi-sub" id="kpi-requests">— pending requests</span>
          </article>
        </div>

        <!-- Quick Gate Terminal Bar -->
        <section class="card quick-scan-card">
          <div class="card-header-compact">
            <div>
              <h2>Quick Gate Check-In / Check-Out</h2>
              <p class="muted-sm">Paired badge scanner — writes directly to live <code>attendance_logs</code></p>
            </div>
            <span class="updated-at" id="telemetry-updated-at">Updated —</span>
          </div>
          <form id="quick-scan-form" class="quick-scan-form">
            <select id="scan-checkpoint" aria-label="Checkpoint">
              <option value="event_venue|1|Main Venue Gate">Event Venue · Main Gate</option>
            </select>
            <input type="text" id="scan-badge-input" placeholder="Scan or type Badge Code (e.g. REW-BADGE-0001) or username..." autocomplete="off" required />
            <button type="submit" id="scan-submit-btn" class="btn btn-primary">Record Scan</button>
          </form>
          <div id="scan-result-banner" class="banner is-hidden"></div>
        </section>

        <!-- Tabbed Live Telemetry Panel -->
        <section class="card tabs-card">
          <div class="tabs-bar">
            <div class="tabs-nav" role="tablist">
              <button type="button" class="tab-btn active" data-tab="onsite">On-Site Crew <span class="tab-count" id="tab-count-onsite">0</span></button>
              <button type="button" class="tab-btn" data-tab="logs">Gate Logs <span class="tab-count" id="tab-count-logs">0</span></button>
              <button type="button" class="tab-btn" data-tab="events">Events &amp; Requests <span class="tab-count" id="tab-count-events">0</span></button>
              <button type="button" class="tab-btn" data-tab="risk">Overtime &amp; Fatigue <span class="tab-count" id="tab-count-risk">0</span></button>
            </div>
            <input type="search" id="ops-filter-input" class="search-mini" placeholder="Filter rows..." aria-label="Filter operations list" />
          </div>

          <!-- Tab 1: On-Site Crew -->
          <div class="tab-pane active" id="pane-onsite">
            <div class="table-wrap">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>Staff &amp; Badge</th>
                    <th>Dept / Clearance</th>
                    <th>Checkpoint</th>
                    <th>Checked In</th>
                  </tr>
                </thead>
                <tbody id="tbody-onsite">
                  <tr><td colspan="4" class="empty-cell">Loading live roll-call...</td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Tab 2: Recent Gate Logs -->
          <div class="tab-pane" id="pane-logs">
            <div class="table-wrap">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>Staff</th>
                    <th>Action / Status</th>
                    <th>Checkpoint</th>
                    <th>Time</th>
                  </tr>
                </thead>
                <tbody id="tbody-logs">
                  <tr><td colspan="4" class="empty-cell">Loading gate logs...</td></tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Tab 3: Events & Pending Requests -->
          <div class="tab-pane" id="pane-events">
            <div class="split-list">
              <div>
                <h3 class="subhead">Active Events</h3>
                <div id="list-events" class="stack-list"></div>
              </div>
              <div>
                <h3 class="subhead">Pending Leave &amp; Shift Relief</h3>
                <div id="list-requests" class="stack-list"></div>
              </div>
            </div>
          </div>

          <!-- Tab 4: 14-Day Overtime & Fatigue Risk -->
          <div class="tab-pane" id="pane-risk">
            <div class="table-wrap">
              <table class="data-table">
                <thead>
                  <tr>
                    <th>Staff</th>
                    <th>Active Days (14d)</th>
                    <th>Worked / OT</th>
                    <th>Risk</th>
                  </tr>
                </thead>
                <tbody id="tbody-risk">
                  <tr><td colspan="4" class="empty-cell">Loading workforce analytics...</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </section>
      </section>

      <!-- RIGHT COLUMN: Gemini Operations Copilot -->
      <aside class="copilot-column card">
        <div class="copilot-header">
          <div class="copilot-title-block">
            <div class="copilot-badge">
              <span class="sparkle" aria-hidden="true">&#10022;</span>
              <span>Gemini Operations Copilot</span>
            </div>
            <p class="muted-sm">Grounded live on <code>attendance_app</code> · Stateful multi-turn Interactions API</p>
          </div>
          <div class="copilot-controls">
            <select id="gemini-model-select" class="model-select" aria-label="Gemini Model"></select>
            <button type="button" id="btn-new-chat" class="btn btn-ghost btn-sm" title="Start a fresh conversation">New Chat</button>
          </div>
        </div>

        <!-- Missing API Key Setup Notice -->
        <div id="gemini-setup-notice" class="banner banner-info is-hidden">
          <strong>Gemini API Key Required:</strong> Add <code>GEMINI_API_KEY=your_key</code> to
          <code>lite/.env</code> (copy from <code>lite/.env.example</code>) or to the root <code>.env</code>, then click
          <strong>Refresh</strong>. Get a key at
          <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener">aistudio.google.com/apikey</a>.
        </div>

        <!-- One-Click Smart Briefings -->
        <div class="presets-bar" aria-label="Quick AI Briefings">
          <button type="button" class="preset-chip" data-preset="executive_brief">Executive Shift Brief</button>
          <button type="button" class="preset-chip" data-preset="anomaly_audit">Denied Scan &amp; Risk Audit</button>
          <button type="button" class="preset-chip" data-preset="fatigue_report">Fatigue &amp; Overtime Check</button>
          <button type="button" class="preset-chip" data-preset="whatsapp_wrapup">WhatsApp Status Update</button>
        </div>

        <!-- Chat Messages -->
        <div id="copilot-messages" class="copilot-messages" aria-live="polite">
          <div class="msg msg-assistant">
            <div class="msg-meta">
              <span>Gemini Copilot</span>
              <span>Ready</span>
            </div>
            <div class="msg-body">
              <p>Welcome to <strong>RE_LOCATE Lite</strong>. I'm connected directly to your live <code>attendance_app</code> telemetry (on-site roll-call, gate alerts, active events, pending requests, and 14-day overtime/fatigue metrics).</p>
              <p>Click a quick briefing chip above or ask anything — for example: <em>"Who is on-site right now and are there any denied scans I should investigate?"</em></p>
            </div>
          </div>
        </div>

        <!-- Prompt Composer -->
        <form id="copilot-form" class="copilot-composer">
          <textarea id="copilot-input" rows="2" placeholder="Ask about on-site crew, denied scans, event readiness, overtime risk, or draft a supervisor update..."></textarea>
          <div class="composer-footer">
            <span class="composer-hint" id="copilot-session-meta">New stateful thread · Enter to send, Shift+Enter for newline</span>
            <button type="submit" id="copilot-send-btn" class="btn btn-primary">Send &rarr;</button>
          </div>
        </form>
      </aside>
    </main>
  </div>

  <script src="app.js?v=20261230_v1"></script>
</body>
</html>
