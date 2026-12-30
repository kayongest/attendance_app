<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/db.php';

$brandingHtml = '';
$initialSessionUser = null;
try {
    $activeDb = '';
    $pdo = getDbConnection($activeDb);
    $brandingHtml = renderBrandingHeadHtml($pdo);
    $authId = (int) ($_SESSION['auth_user_id'] ?? 0);
    if ($authId > 0) {
        $uSt = $pdo->prepare("SELECT `id`, `full_name`, `username`, `role`, `is_active` FROM `users` WHERE `id` = ? LIMIT 1");
        $uSt->execute([$authId]);
        $uRow = $uSt->fetch(PDO::FETCH_ASSOC);
        if ($uRow && (int) ($uRow['is_active'] ?? 1) === 1) {
            $totpOn = false;
            try {
                $tSt = $pdo->prepare("SELECT `is_enabled` FROM `user_totp_secrets` WHERE `user_id` = ? LIMIT 1");
                $tSt->execute([$authId]);
                $totpOn = ((int) $tSt->fetchColumn() === 1);
            } catch (Throwable $e) {}
            $initialSessionUser = [
                'id' => (int) $uRow['id'],
                'full_name' => (string) $uRow['full_name'],
                'username' => (string) $uRow['username'],
                'role' => (string) ($uRow['role'] ?? ''),
                'totp_enabled' => $totpOn,
                'checked_in' => null,
            ];
        }
    }
} catch (Throwable $e) {
    $brandingHtml = '';
}

$csrfToken = getSessionCsrfToken() ?: (string) $_SESSION['csrf_token'];
$rawToken = trim((string) ($_GET['c'] ?? $_GET['token'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="csrf-token" content="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>" />
  <title>Gate Check-In | aBility</title>
  <link rel="stylesheet" href="styles.css?v=20261218_v75" />
  <?= $brandingHtml ?>
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body {
      min-height: 100dvh;
      margin: 0;
      padding: max(0.85rem, env(safe-area-inset-top)) 0.85rem max(1.25rem, env(safe-area-inset-bottom));
      display: flex;
      align-items: center;
      justify-content: center;
      font-family: var(--brand-font-family, var(--font-sans, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif));
      background: radial-gradient(circle at top right, rgba(37, 99, 235, 0.08), transparent 48%), var(--bg-canvas, #f4f7fb);
      color: var(--text-primary, #0f172a);
      -webkit-font-smoothing: antialiased;
    }

    .vchk-shell {
      width: 100%;
      max-width: 430px;
      background: var(--bg-surface, #ffffff);
      border: 1px solid var(--border-subtle, #e2e8f0);
      border-radius: 20px;
      box-shadow: 0 18px 42px rgba(15, 23, 42, 0.09);
      padding: 1.15rem;
      overflow: hidden;
    }

    /* Header */
    .vchk-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 0.65rem;
      margin-bottom: 0.85rem;
    }
    .vchk-brand-left {
      display: flex;
      align-items: center;
      gap: 0.6rem;
      min-width: 0;
    }
    .vchk-brand-left img {
      width: 34px;
      height: 34px;
      border-radius: 9px;
      object-fit: contain;
      flex-shrink: 0;
    }
    .vchk-brand-left h1 {
      font-size: 1.04rem;
      font-weight: 800;
      margin: 0;
      line-height: 1.2;
      color: var(--text-primary, #0f172a);
    }
    .vchk-sub {
      font-size: 0.74rem;
      color: var(--text-muted, #64748b);
      margin-top: 1px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    /* Status pill */
    .vchk-pill {
      display: inline-flex;
      align-items: center;
      gap: 0.32rem;
      font-size: 0.72rem;
      font-weight: 700;
      padding: 0.28rem 0.65rem;
      border-radius: 999px;
      background: #eff6ff;
      color: #1d4ed8;
      border: 1px solid #bfdbfe;
      white-space: nowrap;
      flex-shrink: 0;
    }
    .vchk-pill.ok { background: #ecfdf5; color: #047857; border-color: #a7f3d0; }
    .vchk-pill.warn { background: #fffbeb; color: #b45309; border-color: #fde68a; }
    .vchk-pill.err { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .vchk-pill.muted { background: #f8fafc; color: #475569; border-color: #e2e8f0; }

    /* Compact live strip (GPS + User) */
    .vchk-status-strip {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 0.5rem;
      padding: 0.5rem 0.72rem;
      border-radius: 11px;
      background: var(--bg-surface-muted, #f8fafc);
      border: 1px solid var(--border-subtle, #e2e8f0);
      font-size: 0.75rem;
      color: var(--text-secondary, #475569);
      margin-bottom: 0.9rem;
    }
    .strip-item {
      display: inline-flex;
      align-items: center;
      gap: 0.38rem;
      min-width: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
    .strip-dot {
      width: 7px;
      height: 7px;
      border-radius: 50%;
      background: #94a3b8;
      flex-shrink: 0;
    }
    .strip-dot.ok { background: #10b981; }
    .strip-dot.warn { background: #f59e0b; }
    .strip-dot.err { background: #ef4444; }
    .strip-dot.pulse {
      background: #2563eb;
      animation: vchkPulse 1.3s infinite ease-in-out;
    }
    @keyframes vchkPulse {
      0%, 100% { opacity: 1; transform: scale(1); }
      50% { opacity: 0.4; transform: scale(0.85); }
    }
    .strip-action {
      background: none;
      border: none;
      padding: 0.15rem 0.35rem;
      font-size: 0.73rem;
      font-weight: 700;
      color: var(--brand-primary, #2563eb);
      cursor: pointer;
      flex-shrink: 0;
      border-radius: 6px;
    }
    .strip-action:hover { background: rgba(37, 99, 235, 0.08); }

    /* Alerts */
    .status-banner {
      display: none;
      border-radius: 12px;
      padding: 0.78rem 0.9rem;
      font-size: 0.83rem;
      font-weight: 600;
      margin-bottom: 0.9rem;
      line-height: 1.45;
    }
    .status-banner.err { display: block; background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
    .status-banner.ok { display: block; background: #ecfdf5; color: #065f46; border: 1px solid #a7f3d0; }
    .status-banner.warn { display: block; background: #fffbeb; color: #92400e; border: 1px solid #fde68a; }

    /* Buttons */
    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 0.48rem;
      font-family: inherit;
      font-weight: 700;
      font-size: 0.95rem;
      border-radius: 12px;
      padding: 0.82rem 1rem;
      min-height: 48px;
      border: none;
      cursor: pointer;
      width: 100%;
      text-decoration: none;
      transition: transform 0.08s ease, opacity 0.15s ease, background 0.15s ease;
      -webkit-tap-highlight-color: transparent;
    }
    .btn:active:not(:disabled) { transform: scale(0.985); }
    .btn-primary {
      background: var(--brand-primary, #2563eb);
      color: #ffffff;
      box-shadow: 0 6px 16px rgba(37, 99, 235, 0.22);
    }
    .btn-primary:disabled {
      opacity: 0.5;
      cursor: not-allowed;
      box-shadow: none;
    }
    .btn-success {
      background: var(--brand-accent, #059669);
      color: #ffffff;
      box-shadow: 0 6px 16px rgba(5, 150, 105, 0.2);
    }
    .btn-secondary {
      background: var(--bg-surface-muted, #f1f5f9);
      color: var(--text-primary, #0f172a);
      border: 1px solid var(--border-subtle, #cbd5e1);
    }
    .btn-sm {
      width: auto;
      min-height: 34px;
      padding: 0.36rem 0.72rem;
      font-size: 0.76rem;
      border-radius: 9px;
      box-shadow: none;
    }

    /* Stage A: Scanner Hero */
    .scan-stage {
      text-align: center;
    }
    .scan-viewfinder {
      position: relative;
      border-radius: 16px;
      background: var(--bg-surface-muted, #f8fafc);
      border: 1.5px dashed #cbd5e1;
      padding: 1.7rem 1rem 1.4rem;
      margin-bottom: 0.9rem;
      overflow: hidden;
      cursor: pointer;
    }
    .scan-viewfinder.cam-active {
      padding: 0;
      border: 2px solid var(--brand-primary, #2563eb);
      background: #0f172a;
      cursor: default;
    }
    .scan-icon-ring {
      width: 64px;
      height: 64px;
      border-radius: 18px;
      margin: 0 auto 0.85rem;
      display: flex;
      align-items: center;
      justify-content: center;
      background: #eff6ff;
      color: var(--brand-primary, #2563eb);
    }
    .scan-title {
      font-size: 1.05rem;
      font-weight: 800;
      margin: 0 0 0.3rem;
      color: var(--text-primary, #0f172a);
    }
    .scan-hint {
      font-size: 0.82rem;
      color: var(--text-muted, #64748b);
      margin: 0 auto;
      max-width: 280px;
      line-height: 1.45;
    }
    .scanner-video {
      display: none;
      width: 100%;
      aspect-ratio: 4 / 3;
      max-height: 300px;
      object-fit: cover;
      background: #0f172a;
      vertical-align: middle;
    }
    .scanner-video.active { display: block; }
    .scan-reticle {
      display: none;
      position: absolute;
      inset: 0;
      pointer-events: none;
      align-items: center;
      justify-content: center;
    }
    .scan-viewfinder.cam-active .scan-reticle { display: flex; }
    .scan-reticle-box {
      width: 176px;
      height: 176px;
      border-radius: 18px;
      border: 2.5px solid rgba(255, 255, 255, 0.92);
      box-shadow: 0 0 0 9999px rgba(15, 23, 42, 0.38);
    }
    .cam-caption {
      font-size: 0.78rem;
      color: var(--text-muted, #64748b);
      margin: 0.65rem 0 0;
      line-height: 1.4;
    }
    .cam-caption:empty { display: none; }

    /* Collapsible Manual Code & More Options */
    details.vchk-drawer {
      margin-top: 0.85rem;
      text-align: left;
      border-radius: 12px;
      background: var(--bg-surface-muted, #f8fafc);
      border: 1px solid var(--border-subtle, #e2e8f0);
      padding: 0.62rem 0.8rem;
    }
    details.vchk-drawer > summary {
      font-size: 0.79rem;
      font-weight: 700;
      color: var(--text-secondary, #475569);
      cursor: pointer;
      list-style: none;
      display: flex;
      align-items: center;
      justify-content: space-between;
      user-select: none;
    }
    details.vchk-drawer > summary::-webkit-details-marker { display: none; }
    details.vchk-drawer > summary::after {
      content: "▾";
      font-size: 0.85rem;
      color: var(--text-muted, #94a3b8);
      transition: transform 0.15s ease;
    }
    details.vchk-drawer[open] > summary::after { transform: rotate(180deg); }
    .drawer-body {
      margin-top: 0.7rem;
      padding-top: 0.65rem;
      border-top: 1px solid var(--border-subtle, #e2e8f0);
    }

    .manual-row {
      display: flex;
      gap: 0.45rem;
    }
    .manual-row input {
      flex: 1;
      min-width: 0;
    }
    .manual-row button {
      width: auto;
      min-height: 44px;
      padding: 0 0.95rem;
      font-size: 0.84rem;
      white-space: nowrap;
    }

    /* Stage B: Confirm Check-In */
    .gate-banner {
      background: linear-gradient(135deg, #eff6ff 0%, #f8fafc 100%);
      border: 1px solid #bfdbfe;
      border-radius: 14px;
      padding: 0.85rem 0.9rem;
      margin-bottom: 0.95rem;
    }
    .gate-banner-top {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 0.5rem;
    }
    .gate-label {
      font-size: 0.66rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: #1d4ed8;
      margin-bottom: 0.15rem;
    }
    .gate-name {
      font-size: 1.08rem;
      font-weight: 800;
      color: var(--text-primary, #0f172a);
      line-height: 1.25;
      word-break: break-word;
    }
    .gate-chips {
      display: flex;
      flex-wrap: wrap;
      gap: 0.4rem;
      margin-top: 0.6rem;
    }
    .gate-chip {
      display: inline-flex;
      align-items: center;
      gap: 0.3rem;
      font-size: 0.72rem;
      font-weight: 700;
      padding: 0.22rem 0.55rem;
      border-radius: 8px;
      background: #ffffff;
      border: 1px solid #dbeafe;
      color: #334155;
    }
    .gate-chip.expired {
      background: #fef2f2;
      border-color: #fecaca;
      color: #b91c1c;
    }

    /* Identity & Inputs */
    .identity-pill-box {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 0.6rem;
      padding: 0.75rem 0.85rem;
      border-radius: 12px;
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      margin-bottom: 0.9rem;
    }
    .identity-pill-box strong {
      display: block;
      font-size: 0.88rem;
      color: #065f46;
    }
    .identity-pill-box span {
      font-size: 0.75rem;
      color: #047857;
    }

    .field-group { margin-bottom: 0.75rem; }
    .field-label {
      display: block;
      font-size: 0.76rem;
      font-weight: 700;
      color: var(--text-secondary, #475569);
      margin-bottom: 0.32rem;
    }
    input[type="text"], input[type="password"] {
      width: 100%;
      padding: 0.72rem 0.85rem;
      border: 1px solid #cbd5e1;
      border-radius: 11px;
      font-size: 16px; /* Prevents iOS Safari zoom on focus */
      font-family: inherit;
      background: #ffffff;
      color: var(--text-primary, #0f172a);
      outline: none;
      transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }
    input[type="text"]:focus, input[type="password"]:focus {
      border-color: var(--brand-primary, #2563eb);
      box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
    }
    .totp-card {
      background: #fffbeb;
      border: 1px solid #fde68a;
      border-radius: 13px;
      padding: 0.85rem;
      margin-bottom: 0.9rem;
    }
    .totp-input {
      font-family: var(--font-mono, ui-monospace, SFMono-Regular, Menlo, monospace);
      font-size: 1.4rem !important;
      font-weight: 800;
      letter-spacing: 0.35em;
      text-align: center;
    }
    .rebind-label {
      display: none;
      margin-top: 0.6rem;
      font-size: 0.78rem;
      color: #1e293b;
      align-items: center;
      gap: 0.45rem;
      cursor: pointer;
    }

    /* Mode pills inside More Options */
    .mode-pills {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 0.38rem;
      margin-bottom: 0.85rem;
    }
    .mode-pill-btn {
      padding: 0.5rem 0.35rem;
      border: 1px solid #cbd5e1;
      border-radius: 9px;
      background: #ffffff;
      font-size: 0.74rem;
      font-weight: 700;
      color: #334155;
      cursor: pointer;
      font-family: inherit;
    }
    .mode-pill-btn.active {
      background: #eff6ff;
      border-color: var(--brand-primary, #2563eb);
      color: #1d4ed8;
    }
    .tech-meta {
      display: flex;
      flex-direction: column;
      gap: 0.35rem;
      margin-top: 0.75rem;
      padding-top: 0.65rem;
      border-top: 1px dashed #cbd5e1;
      font-size: 0.74rem;
      color: var(--text-muted, #64748b);
    }
    .tech-meta-row {
      display: flex;
      justify-content: space-between;
      gap: 0.5rem;
    }
    .tech-meta-row strong {
      color: var(--text-primary, #0f172a);
      font-weight: 600;
      text-align: right;
    }

    /* Quick inline GPS helper when GPS is unavailable during confirm */
    .gps-help-row {
      display: none;
      align-items: center;
      justify-content: space-between;
      gap: 0.5rem;
      padding: 0.6rem 0.75rem;
      border-radius: 11px;
      background: #fffbeb;
      border: 1px solid #fde68a;
      font-size: 0.76rem;
      color: #92400e;
      margin-bottom: 0.85rem;
    }
    .gps-help-row.show { display: flex; }
    .gps-help-actions {
      display: flex;
      gap: 0.45rem;
      flex-shrink: 0;
    }

    /* Stage C: Success */
    .success-stage {
      text-align: center;
      padding: 0.5rem 0 0.25rem;
    }
    .success-icon {
      width: 64px;
      height: 64px;
      border-radius: 50%;
      margin: 0 auto 0.85rem;
      background: #ecfdf5;
      color: #059669;
      border: 2px solid #a7f3d0;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .success-title {
      font-size: 1.2rem;
      font-weight: 800;
      color: #065f46;
      margin: 0 0 0.3rem;
    }
    .success-detail {
      font-size: 0.86rem;
      color: var(--text-secondary, #475569);
      margin: 0 0 1.15rem;
      line-height: 1.45;
    }
    .success-actions {
      display: flex;
      flex-direction: column;
      gap: 0.55rem;
    }

    /* Footer */
    .vchk-footer {
      margin-top: 1rem;
      padding-top: 0.75rem;
      border-top: 1px solid var(--border-subtle, #f1f5f9);
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 0.74rem;
      color: var(--text-muted, #64748b);
    }
    .vchk-footer a {
      color: inherit;
      text-decoration: none;
      font-weight: 600;
    }
    .vchk-footer a:hover { color: var(--text-primary, #0f172a); }

    @media (max-width: 520px) {
      body {
        align-items: flex-start;
        padding: max(0.65rem, env(safe-area-inset-top)) 0.65rem max(1rem, env(safe-area-inset-bottom));
      }
      .vchk-shell {
        border-radius: 18px;
        padding: 1rem;
        box-shadow: 0 10px 28px rgba(15, 23, 42, 0.07);
      }
    }
  </style>
</head>
<body>
  <main class="vchk-shell">
    <!-- Compact Header -->
    <header class="vchk-header">
      <div class="vchk-brand-left">
        <img class="js-brand-logo-img" data-brand-logo="1" src="assets/rwanda-events-logo.png" alt="aBility" />
        <div style="min-width:0;">
          <h1>Gate Check-In</h1>
          <div class="vchk-sub" id="vchk-header-sub">Mobile QR Scanner</div>
        </div>
      </div>
      <span id="vchk-status-badge" class="vchk-pill">Ready</span>
    </header>

    <!-- Single-line GPS + Account Strip -->
    <div class="vchk-status-strip" aria-live="polite">
      <div class="strip-item">
        <span id="gps-dot" class="strip-dot pulse"></span>
        <span id="gps-strip-text">Locating GPS…</span>
      </div>
      <button type="button" id="btn-refresh-gps" class="strip-action">Refresh</button>
    </div>

    <!-- Alert Banner -->
    <div id="vchk-alert" class="status-banner" role="alert"></div>

    <!-- STAGE A: SCAN GATE QR -->
    <section id="stage-scan" class="scan-stage" aria-label="Scan Gate QR">
      <div id="scan-viewfinder" class="scan-viewfinder">
        <div id="scan-placeholder">
          <div class="scan-icon-ring">
            <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M3 7V5a2 2 0 0 1 2-2h2" />
              <path d="M17 3h2a2 2 0 0 1 2 2v2" />
              <path d="M21 17v2a2 2 0 0 1-2 2h-2" />
              <path d="M7 21H5a2 2 0 0 1-2-2v-2" />
              <rect x="7" y="7" width="4" height="4" rx="0.5" />
              <rect x="13" y="7" width="4" height="4" rx="0.5" />
              <rect x="7" y="13" width="4" height="4" rx="0.5" />
              <path d="M13 13h4v4h-4" />
            </svg>
          </div>
          <h2 class="scan-title">Scan Gate Screen QR</h2>
          <p class="scan-hint">Point your phone camera at the rotating QR code displayed at the gate.</p>
        </div>
        <video id="vchk-cam-video" class="scanner-video" playsinline muted></video>
        <div class="scan-reticle" aria-hidden="true">
          <div class="scan-reticle-box"></div>
        </div>
      </div>

      <button type="button" id="btn-toggle-qr-cam" class="btn btn-primary">
        <svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z" />
          <circle cx="12" cy="13" r="3" />
        </svg>
        <span id="btn-toggle-qr-label">Start Camera</span>
      </button>

      <p id="vchk-cam-status" class="cam-caption"></p>

      <details class="vchk-drawer" id="manual-code-drawer">
        <summary>Enter gate code manually</summary>
        <div class="drawer-body">
          <div class="manual-row">
            <input id="vchk-manual-token" type="text" placeholder="Paste gate link or token…" autocomplete="off" />
            <button type="button" id="btn-load-manual-token" class="btn btn-primary">Load</button>
          </div>
        </div>
      </details>

      <p id="vchk-prereg-note" class="cam-caption" style="margin-top:0.75rem;">
        Registered staff only — if you haven't been added to the system yet, ask your Administrator before scanning.
      </p>
    </section>

    <!-- STAGE B: CONFIRM CHECK-IN / CHECK-OUT -->
    <section id="stage-confirm" style="display:none;" aria-label="Confirm Check-In">
      <div class="gate-banner">
        <div class="gate-banner-top">
          <div style="min-width:0;">
            <div class="gate-label">Gate Checkpoint</div>
            <div class="gate-name" id="meta-cp-name">—</div>
          </div>
          <button type="button" id="btn-rescan-top" class="btn btn-secondary btn-sm">Rescan</button>
        </div>
        <div class="gate-chips">
          <span class="gate-chip" id="chip-timer">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            <span id="meta-timer">—</span>
          </span>
          <span class="gate-chip" id="chip-geo">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
            <span id="meta-geo-radius">Gate verified</span>
          </span>
        </div>
      </div>

      <!-- Inline GPS fallback helper (only appears if checkpoint needs GPS & GPS is missing) -->
      <div id="gps-help-row" class="gps-help-row">
        <span>GPS needed for this gate</span>
        <div class="gps-help-actions">
          <button type="button" id="btn-inline-retry-gps" class="strip-action">Retry GPS</button>
          <button type="button" id="btn-inline-use-pin" class="strip-action">Use PIN</button>
        </div>
      </div>

      <form id="vchk-form" novalidate>
        <!-- Signed-in state -->
        <div id="session-user-box" class="identity-pill-box" style="display:none;">
          <div style="min-width:0;">
            <strong id="session-user-name">—</strong>
            <span id="session-user-state">Ready to check in</span>
          </div>
          <span class="vchk-pill ok">Signed In</span>
        </div>

        <!-- Login inputs (only if not signed in) -->
        <div id="login-inputs-box">
          <div class="status-banner warn" style="display:block;margin-bottom:0.75rem;font-size:0.77rem;">
            <strong>Registered staff only:</strong> Your account must be added to the system by an Administrator before you can check in.
          </div>
          <div class="field-group">
            <label class="field-label" for="vchk-username">Username or Email</label>
            <input id="vchk-username" type="text" autocomplete="username" placeholder="Your Ability username" />
          </div>
          <div class="field-group">
            <label class="field-label" for="vchk-password">Password</label>
            <input id="vchk-password" type="password" autocomplete="current-password" placeholder="Enter password" />
          </div>
        </div>

        <!-- 2FA TOTP (only when enabled or device mismatch) -->
        <div id="totp-box" class="totp-card" style="display:none;">
          <label class="field-label" for="vchk-totp" style="color:#92400e;">6-Digit Authenticator Code</label>
          <input id="vchk-totp" class="totp-input" type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" placeholder="000000" />
          <label id="rebind-row" class="rebind-label">
            <input type="checkbox" id="vchk-rebind-chk" style="width:auto;" />
            <span>Rebind my account to this phone using the code above</span>
          </label>
        </div>

        <button type="submit" id="btn-submit-vchk" class="btn btn-primary">Confirm Check-In / Out</button>

        <!-- Tucked-away Advanced / Override Options -->
        <details class="vchk-drawer" id="more-options-drawer">
          <summary>More options (Mode &amp; Gate PIN)</summary>
          <div class="drawer-body">
            <label class="field-label">Check-In Action</label>
            <div class="mode-pills" id="mode-pills">
              <button type="button" class="mode-pill-btn active" data-mode="auto">Auto</button>
              <button type="button" class="mode-pill-btn" data-mode="check_in">Check-In</button>
              <button type="button" class="mode-pill-btn" data-mode="check_out">Check-Out</button>
            </div>

            <div class="field-group" style="margin-bottom:0;">
              <label class="field-label" for="vchk-sup-pin">Supervisor Override PIN (if GPS unavailable)</label>
              <input id="vchk-sup-pin" type="password" inputmode="numeric" placeholder="Optional gate terminal PIN" />
            </div>

            <div class="tech-meta">
              <div class="tech-meta-row">
                <span>Device</span>
                <strong id="meta-device-id">—</strong>
              </div>
              <div class="tech-meta-row">
                <span>Coordinates</span>
                <strong id="gps-detail">Waiting…</strong>
              </div>
            </div>
          </div>
        </details>
      </form>
    </section>

    <!-- STAGE C: SUCCESS -->
    <section id="stage-success" class="success-stage" style="display:none;" aria-live="polite">
      <div class="success-icon">
        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <polyline points="20 6 9 17 4 12" />
        </svg>
      </div>
      <h2 class="success-title" id="success-title">Checked In</h2>
      <p class="success-detail" id="success-detail">—</p>
      <div class="success-actions">
        <button type="button" id="btn-scan-another" class="btn btn-primary">Scan Another Gate</button>
        <a href="index.php" class="btn btn-secondary">Open My Pass &amp; Shifts</a>
      </div>
    </section>

    <footer class="vchk-footer">
      <a href="index.php">← Dashboard</a>
      <span id="vchk-footer-note">Verified device check-in</span>
    </footer>
  </main>

  <script>
    (function () {
      let token = <?= json_encode($rawToken) ?>;
      let csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      let sessionUser = <?= json_encode($initialSessionUser) ?>;
      let currentCoords = null;
      let gpsState = 'locating'; // locating | ok | warn | unavailable
      let checkpointHasGeofence = false;
      let scanMode = 'auto';
      let timerSecs = 0;
      let timerHandle = null;
      let qrCamStream = null;
      let qrCamTimer = null;

      function getOrCreateDeviceToken() {
        let devTok = '';
        try { devTok = localStorage.getItem('ability_device_tok') || ''; } catch (e) {}
        if (!devTok || devTok.length < 16) {
          const m = document.cookie.match(/(?:^|;\s*)ability_device_tok=([^;]+)/);
          if (m) devTok = decodeURIComponent(m[1]);
        }
        if (!devTok || devTok.length < 16) {
          const arr = new Uint8Array(24);
          if (window.crypto && crypto.getRandomValues) {
            crypto.getRandomValues(arr);
          } else {
            for (let i = 0; i < arr.length; i++) arr[i] = Math.floor(Math.random() * 256);
          }
          devTok = 'ABDEV-' + Array.from(arr, b => b.toString(16).padStart(2, '0')).join('');
        }
        try { localStorage.setItem('ability_device_tok', devTok); } catch (e) {}
        document.cookie = 'ability_device_tok=' + encodeURIComponent(devTok) + '; path=/; max-age=31536000; SameSite=Lax';
        return devTok;
      }

      function inferDeviceLabel() {
        const ua = navigator.userAgent || '';
        if (/Android/i.test(ua)) return 'Android Phone';
        if (/iPhone|iPad/i.test(ua)) return 'iPhone / iPad';
        if (/Windows/i.test(ua)) return 'Windows Browser';
        if (/Mac/i.test(ua)) return 'Mac Browser';
        return 'Web Device';
      }

      const deviceToken = getOrCreateDeviceToken();
      const deviceLabel = inferDeviceLabel();
      document.getElementById('meta-device-id').textContent = deviceLabel + ' (' + deviceToken.slice(-6) + ')';

      const stageScan = document.getElementById('stage-scan');
      const stageConfirm = document.getElementById('stage-confirm');
      const stageSuccess = document.getElementById('stage-success');

      const alertBox = document.getElementById('vchk-alert');
      const statusBadge = document.getElementById('vchk-status-badge');
      const headerSub = document.getElementById('vchk-header-sub');
      const gpsDot = document.getElementById('gps-dot');
      const gpsStripText = document.getElementById('gps-strip-text');
      const gpsDetail = document.getElementById('gps-detail');
      const gpsHelpRow = document.getElementById('gps-help-row');
      const submitBtn = document.getElementById('btn-submit-vchk');

      const scanViewfinder = document.getElementById('scan-viewfinder');
      const scanPlaceholder = document.getElementById('scan-placeholder');
      const camVideo = document.getElementById('vchk-cam-video');
      const camStatus = document.getElementById('vchk-cam-status');
      const camToggleBtn = document.getElementById('btn-toggle-qr-cam');
      const camToggleLabel = document.getElementById('btn-toggle-qr-label');
      const manualTokInput = document.getElementById('vchk-manual-token');
      const manualDrawer = document.getElementById('manual-code-drawer');
      const moreDrawer = document.getElementById('more-options-drawer');

      function showStage(stage) {
        stageScan.style.display = stage === 'scan' ? 'block' : 'none';
        stageConfirm.style.display = stage === 'confirm' ? 'block' : 'none';
        stageSuccess.style.display = stage === 'success' ? 'block' : 'none';
      }

      function showAlert(msg, kind) {
        if (!msg) {
          alertBox.className = 'status-banner';
          alertBox.textContent = '';
          return;
        }
        alertBox.textContent = msg;
        alertBox.className = 'status-banner ' + (kind === 'ok' ? 'ok' : (kind === 'warn' ? 'warn' : 'err'));
      }

      function updateSubmitButtonLabel() {
        if (scanMode === 'check_in') {
          submitBtn.textContent = 'Confirm Check-In';
          return;
        }
        if (scanMode === 'check_out') {
          submitBtn.textContent = 'Confirm Check-Out';
          return;
        }
        if (sessionUser && sessionUser.checked_in === true) {
          submitBtn.textContent = 'Confirm Check-Out';
        } else if (sessionUser && sessionUser.checked_in === false) {
          submitBtn.textContent = 'Confirm Check-In';
        } else {
          submitBtn.textContent = 'Verify & Check In / Out';
        }
      }

      function applySessionUserUI(su) {
        if (!su) return;
        sessionUser = su;
        headerSub.textContent = su.full_name || 'Mobile QR Scanner';
        document.getElementById('session-user-box').style.display = 'flex';
        document.getElementById('login-inputs-box').style.display = 'none';
        const preregNote = document.getElementById('vchk-prereg-note');
        if (preregNote) preregNote.style.display = 'none';
        document.getElementById('session-user-name').textContent = su.full_name + ' (@' + su.username + ')';
        if (su.checked_in === true) {
          document.getElementById('session-user-state').textContent = 'Checked in — tap below to check out';
        } else if (su.checked_in === false) {
          document.getElementById('session-user-state').textContent = 'Ready — tap below to check in';
        } else {
          document.getElementById('session-user-state').textContent = 'Signed in on this device';
        }
        if (su.totp_enabled) {
          document.getElementById('totp-box').style.display = 'block';
        }
        updateSubmitButtonLabel();
      }

      function syncGpsHelper() {
        const needsHelp = checkpointHasGeofence && !currentCoords && gpsState !== 'locating';
        gpsHelpRow.classList.toggle('show', needsHelp);
      }

      function setGpsUi(state, stripMsg, detailMsg) {
        gpsState = state;
        gpsDot.className = 'strip-dot ' + (state === 'ok' ? 'ok' : (state === 'locating' ? 'pulse' : (state === 'warn' ? 'warn' : 'err')));
        gpsStripText.textContent = stripMsg;
        if (detailMsg !== undefined) gpsDetail.textContent = detailMsg;
        syncGpsHelper();
      }

      function requestGps() {
        if (!navigator.geolocation) {
          currentCoords = null;
          setGpsUi('unavailable', 'Location unavailable (use Gate PIN)', 'Geolocation unsupported');
          return;
        }
        setGpsUi('locating', 'Finding location…', 'Requesting GPS…');

        const onSuccess = (pos) => {
          currentCoords = {
            lat: Number(pos.coords.latitude.toFixed(6)),
            lng: Number(pos.coords.longitude.toFixed(6)),
            accuracy: Math.round(pos.coords.accuracy || 0),
          };
          setGpsUi('ok', 'Location ready (±' + currentCoords.accuracy + 'm)', currentCoords.lat + ', ' + currentCoords.lng);
        };

        const onFinalError = (err) => {
          currentCoords = null;
          const denied = err && err.code === 1;
          const stripMsg = denied
            ? 'Location permission off'
            : 'Weak GPS signal indoors';
          const detailMsg = denied
            ? 'Allow location in browser or use Gate PIN'
            : 'Timed out — retry GPS or use Gate PIN';
          setGpsUi('warn', stripMsg, detailMsg);
        };

        // Try high-accuracy GPS first; fall back to network/coarse location if indoors times out
        navigator.geolocation.getCurrentPosition(
          onSuccess,
          (err) => {
            if (err && err.code === 1) {
              onFinalError(err);
              return;
            }
            navigator.geolocation.getCurrentPosition(
              onSuccess,
              onFinalError,
              { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 }
            );
          },
          { enableHighAccuracy: true, timeout: 7000, maximumAge: 20000 }
        );
      }

      function startTimer(secs) {
        timerSecs = Math.max(0, Number(secs || 0));
        if (timerHandle) clearInterval(timerHandle);
        const timerEl = document.getElementById('meta-timer');
        const chipTimer = document.getElementById('chip-timer');
        const render = () => {
          if (timerSecs <= 0) {
            clearInterval(timerHandle);
            timerHandle = null;
            timerEl.textContent = 'Expired';
            chipTimer.classList.add('expired');
            statusBadge.textContent = 'Expired';
            statusBadge.className = 'vchk-pill err';
            submitBtn.disabled = true;
            showAlert('Gate QR expired. Tap Rescan to scan the new QR on the gate screen.', 'warn');
            return;
          }
          chipTimer.classList.remove('expired');
          timerEl.textContent = timerSecs + 's left';
          timerSecs--;
        };
        render();
        timerHandle = setInterval(render, 1000);
      }

      document.getElementById('mode-pills').addEventListener('click', (e) => {
        const btn = e.target.closest('.mode-pill-btn');
        if (!btn) return;
        scanMode = btn.getAttribute('data-mode') || 'auto';
        document.querySelectorAll('.mode-pill-btn').forEach(b => b.classList.remove('active'));
        btn.classList.add('active');
        updateSubmitButtonLabel();
      });

      document.getElementById('btn-refresh-gps').addEventListener('click', requestGps);
      document.getElementById('btn-inline-retry-gps').addEventListener('click', requestGps);
      document.getElementById('btn-inline-use-pin').addEventListener('click', () => {
        moreDrawer.open = true;
        const pinInput = document.getElementById('vchk-sup-pin');
        if (pinInput) {
          pinInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
          pinInput.focus();
        }
      });

      function extractTokenFromScan(rawValue) {
        const txt = String(rawValue || '').trim();
        if (!txt) return '';
        try {
          const u = new URL(txt, window.location.href);
          const q = (u.searchParams.get('c') || u.searchParams.get('token') || '').trim();
          if (/^[a-f0-9]{16,64}$/i.test(q)) return q;
        } catch (e) {}
        const m = txt.match(/[?&](?:c|token)=([a-f0-9]{16,64})/i);
        if (m) return m[1];
        if (/^[a-f0-9]{16,64}$/i.test(txt)) return txt;
        return '';
      }

      function stopQrCamera() {
        if (qrCamTimer) { clearInterval(qrCamTimer); qrCamTimer = null; }
        if (qrCamStream) {
          qrCamStream.getTracks().forEach(t => t.stop());
          qrCamStream = null;
        }
        camVideo.srcObject = null;
        camVideo.classList.remove('active');
        scanViewfinder.classList.remove('cam-active');
        scanPlaceholder.style.display = 'block';
        camToggleLabel.textContent = 'Start Camera';
        camToggleBtn.classList.remove('btn-secondary');
        camToggleBtn.classList.add('btn-primary');
      }

      async function startQrCamera() {
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
          camStatus.innerHTML = 'Camera needs <strong>HTTPS</strong>. Open via HTTPS, use your phone\'s Camera app, or paste a Gate Code below.';
          if (manualDrawer) manualDrawer.open = true;
          return;
        }
        camStatus.textContent = 'Starting camera…';
        try {
          try {
            qrCamStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } } });
          } catch (firstErr) {
            if (firstErr && (firstErr.name === 'NotAllowedError' || firstErr.name === 'PermissionDeniedError')) {
              throw firstErr;
            }
            qrCamStream = await navigator.mediaDevices.getUserMedia({ video: true });
          }
          camVideo.srcObject = qrCamStream;
          await camVideo.play();
          camVideo.classList.add('active');
          scanPlaceholder.style.display = 'none';
          scanViewfinder.classList.add('cam-active');
          camToggleLabel.textContent = 'Stop Camera';
          camToggleBtn.classList.remove('btn-primary');
          camToggleBtn.classList.add('btn-secondary');

          if (!('BarcodeDetector' in window)) {
            camStatus.textContent = 'In-browser QR reading isn\'t supported on this browser. Point your phone\'s Camera app at the gate QR, or paste a Gate Code below.';
            if (manualDrawer) manualDrawer.open = true;
            return;
          }
          const detector = new window.BarcodeDetector({ formats: ['qr_code'] });
          camStatus.textContent = 'Aim the frame at the rotating Gate QR code.';
          qrCamTimer = setInterval(async () => {
            if (!camVideo || camVideo.readyState < 2) return;
            try {
              const codes = await detector.detect(camVideo);
              if (codes && codes.length && codes[0].rawValue) {
                const parsed = extractTokenFromScan(codes[0].rawValue);
                if (parsed) {
                  stopQrCamera();
                  applyScannedToken(parsed);
                }
              }
            } catch (e) {}
          }, 280);
        } catch (err) {
          const name = (err && err.name) ? err.name : '';
          if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
            camStatus.textContent = 'Camera permission is blocked in this browser. Allow camera access in the address bar, or paste a Gate Code below.';
          } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
            camStatus.textContent = 'No camera was found on this device. Paste a Gate Code below instead.';
          } else if (name === 'NotReadableError' || name === 'TrackStartError') {
            camStatus.textContent = 'Camera is currently in use by another app. Close it and retry, or paste a Gate Code below.';
          } else {
            camStatus.textContent = 'Camera unavailable on this device/browser. Paste a Gate Code below or scan using your phone\'s Camera app.';
          }
          if (manualDrawer) {
            manualDrawer.open = true;
            setTimeout(() => { try { manualTokInput.focus(); } catch (e) {} }, 60);
          }
        }
      }

      function resetToScanner(autoStartCam) {
        if (timerHandle) { clearInterval(timerHandle); timerHandle = null; }
        token = '';
        checkpointHasGeofence = false;
        showAlert('');
        camStatus.textContent = '';
        statusBadge.textContent = 'Ready';
        statusBadge.className = 'vchk-pill';
        showStage('scan');
        try {
          const u = new URL(window.location.href);
          u.searchParams.delete('c');
          u.searchParams.delete('token');
          window.history.replaceState({}, '', u.toString());
        } catch (e) {}
        if (autoStartCam) startQrCamera();
      }

      function applyScannedToken(nextTok) {
        token = nextTok;
        showAlert('');
        submitBtn.disabled = false;
        updateSubmitButtonLabel();
        try {
          const u = new URL(window.location.href);
          u.searchParams.set('c', nextTok);
          window.history.replaceState({}, '', u.toString());
        } catch (e) {}
        loadInfo();
      }

      camToggleBtn.addEventListener('click', () => {
        if (qrCamStream) {
          stopQrCamera();
          camStatus.textContent = '';
        } else {
          startQrCamera();
        }
      });

      scanPlaceholder.addEventListener('click', () => {
        if (!qrCamStream) startQrCamera();
      });

      document.getElementById('btn-load-manual-token').addEventListener('click', () => {
        const parsed = extractTokenFromScan(manualTokInput.value);
        if (!parsed) {
          showAlert('Please paste a valid gate QR link or token.', 'err');
          return;
        }
        stopQrCamera();
        manualTokInput.value = '';
        applyScannedToken(parsed);
      });

      document.getElementById('btn-rescan-top').addEventListener('click', () => resetToScanner(true));
      document.getElementById('btn-scan-another').addEventListener('click', () => resetToScanner(true));

      async function loadInfo() {
        if (!token) {
          statusBadge.textContent = 'Ready';
          statusBadge.className = 'vchk-pill';
          showStage('scan');
          return;
        }
        statusBadge.textContent = 'Checking…';
        statusBadge.className = 'vchk-pill';
        try {
          const res = await fetch('api.php?action=get_venue_checkin_info&c=' + encodeURIComponent(token));
          const data = await res.json();
          if (data.csrf_token) csrfToken = data.csrf_token;
          if (!res.ok || !data.ok) {
            statusBadge.textContent = 'Invalid QR';
            statusBadge.className = 'vchk-pill err';
            showStage('scan');
            showAlert(data.error || 'Gate QR is invalid or expired. Scan the live QR on the gate screen.', 'err');
            return;
          }

          checkpointHasGeofence = Boolean(data.has_geofence);
          document.getElementById('meta-cp-name').textContent = data.checkpoint_name || 'Facility Gate';
          document.getElementById('meta-geo-radius').textContent = data.has_geofence
            ? ('Within ' + data.geofence_radius_m + 'm')
            : 'Gate QR verified';

          if (data.session_user) {
            applySessionUserUI(data.session_user);
          }

          if (data.expired) {
            statusBadge.textContent = 'Expired';
            statusBadge.className = 'vchk-pill err';
            showStage('scan');
            showAlert('This Gate QR has expired. Scan the new live QR displayed on the gate screen.', 'warn');
            return;
          }

          showStage('confirm');
          statusBadge.textContent = 'Live QR';
          statusBadge.className = 'vchk-pill ok';
          submitBtn.disabled = false;
          updateSubmitButtonLabel();
          startTimer(data.seconds_left || 0);
          syncGpsHelper();
        } catch (err) {
          showStage('scan');
          statusBadge.textContent = 'Offline';
          statusBadge.className = 'vchk-pill err';
          showAlert('Could not reach the server to verify the QR. Check your Wi-Fi / network.', 'err');
        }
      }

      document.getElementById('vchk-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        showAlert('');
        submitBtn.disabled = true;
        submitBtn.textContent = 'Verifying…';
        try {
          const payload = {
            action: 'redeem_venue_checkin_qr',
            token,
            device_token: deviceToken,
            device_label: deviceLabel,
            username: (document.getElementById('vchk-username').value || '').trim(),
            password: document.getElementById('vchk-password').value || '',
            lat: currentCoords ? currentCoords.lat : '',
            lng: currentCoords ? currentCoords.lng : '',
            totp_code: (document.getElementById('vchk-totp').value || '').trim(),
            rebind_with_totp: document.getElementById('vchk-rebind-chk').checked ? 1 : 0,
            supervisor_pin: (document.getElementById('vchk-sup-pin').value || '').trim(),
            scan_mode: scanMode,
            csrf_token: csrfToken,
          };
          const res = await fetch('api.php?action=redeem_venue_checkin_qr', {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(payload),
          });
          const data = await res.json();
          if (data.device_mismatch) {
            document.getElementById('totp-box').style.display = 'block';
            if (data.totp_enabled) {
              document.getElementById('rebind-row').style.display = 'flex';
            }
          }
          if (data.totp_required) {
            document.getElementById('totp-box').style.display = 'block';
          }
          if (!res.ok || !data.ok || data.allowed === false) {
            showAlert(data.error || data.reason || 'Verification failed.', data.not_registered ? 'warn' : 'err');
            submitBtn.disabled = false;
            updateSubmitButtonLabel();
            return;
          }

          if (timerHandle) { clearInterval(timerHandle); timerHandle = null; }
          const isOut = data.action === 'check_out';
          statusBadge.textContent = isOut ? 'Checked Out' : 'Checked In';
          statusBadge.className = 'vchk-pill ok';
          document.getElementById('success-title').textContent = isOut ? 'Checked Out' : 'Checked In';

          const parts = [data.checkpoint_name || 'Facility Gate'];
          if (data.distance_m !== null && data.distance_m !== undefined) {
            parts.push(data.distance_m + 'm from gate');
          }
          if (data.newly_bound_device) {
            parts.push('Phone linked to your profile');
          }
          document.getElementById('success-detail').textContent = parts.join(' · ');
          showAlert('');
          showStage('success');
        } catch (err) {
          showAlert('Network error while submitting check-in. Please try again.', 'err');
          submitBtn.disabled = false;
          updateSubmitButtonLabel();
        }
      });

      if (sessionUser) {
        applySessionUserUI(sessionUser);
      }
      requestGps();
      loadInfo();
    })();
  </script>
</body>
</html>
