<?php
/**
 * aBility Manager — Split-Screen Login & Staff Registration Page
 * Role-Based Access: Standard crew sign in directly.
 * Administrators can access Create Account (Staff Registration & Badge Issuing)
 * via active admin session or Supervisor PIN verification.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Prevent browser caching of login shell so persona updates reflect immediately
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// Handle explicit ?logout=1 first
if (isset($_GET['logout'])) {
    $_SESSION = [];
    if (session_id()) {
        session_destroy();
    }
}

// Detect if current session or request belongs to an authenticated user / Administrator
$isAdmin = false;
$callerName = null;
$callerRole = null;
$callerBadge = null;
$brandingHtml = '';
$defaultBrandingTheme = null;
$csrfToken = '';
$loginTheme = [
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
];

try {
    require_once __DIR__ . '/db.php';
    $activeDb = '';
    $pdo = getDbConnection($activeDb);
    $csrfToken = getSessionCsrfToken();
    $brandingHtml = renderBrandingHeadHtml($pdo);
    $bCfg = getBrandingConfig($pdo);
    if (function_exists('getActiveLoginPageTheme')) {
        $loginTheme = getActiveLoginPageTheme($pdo);
    }
    if (!empty($bCfg['default_theme']) && in_array($bCfg['default_theme'], ['dark', 'light'], true)) {
        $defaultBrandingTheme = $bCfg['default_theme'];
    }
    if (!empty($_SESSION['auth_user_id'])) {
        $stmt = $pdo->prepare("
            SELECT u.id, u.full_name, u.username, u.role, b.badge_code
            FROM `users` u
            LEFT JOIN `user_badges` b ON b.user_id = u.id
            WHERE u.id = ?
        ");
        $stmt->execute([(int)$_SESSION['auth_user_id']]);
        $callerRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($callerRow) {
            $callerName = $callerRow['full_name'] ?: $callerRow['username'];
            $callerRole = strtolower((string)$callerRow['role']);
            $callerBadge = (string)($callerRow['badge_code'] ?? '');
            if (in_array($callerRole, ['admin', 'manager', 'administrator'], true)) {
                $isAdmin = true;
            }
        }
    }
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

$ltBgPath = htmlspecialchars((string) ($loginTheme['bg_image_path'] ?? 'assets/login-bg.jpg'), ENT_QUOTES, 'UTF-8');
$ltBgPos = htmlspecialchars((string) ($loginTheme['bg_position'] ?? 'center center'), ENT_QUOTES, 'UTF-8');
$ltOvHex = (string) ($loginTheme['overlay_color'] ?? '#0a1218');
$ltOvOp = round(max(0.0, min(0.85, (float) ($loginTheme['overlay_opacity'] ?? 0.18))), 2);
$ltOvRgb = function_exists('hexToRgbTuple') ? hexToRgbTuple($ltOvHex) : [10, 18, 24];
$ltOvRgba = sprintf('rgba(%d, %d, %d, %.2f)', $ltOvRgb[0], $ltOvRgb[1], $ltOvRgb[2], $ltOvOp);
$ltOvRgbaStrong = sprintf('rgba(%d, %d, %d, %.2f)', $ltOvRgb[0], $ltOvRgb[1], $ltOvRgb[2], min(0.92, $ltOvOp + 0.12));

$ltPanelBg = htmlspecialchars((string) ($loginTheme['panel_bg_color'] ?? '#edf3f1'), ENT_QUOTES, 'UTF-8');
$ltCardBg = htmlspecialchars((string) ($loginTheme['card_bg_color'] ?? '#ffffff'), ENT_QUOTES, 'UTF-8');
$ltPrimary = htmlspecialchars((string) ($loginTheme['primary_btn_color'] ?? '#24695c'), ENT_QUOTES, 'UTF-8');
$ltPrimaryHover = htmlspecialchars((string) ($loginTheme['primary_btn_hover'] ?? '#1b5247'), ENT_QUOTES, 'UTF-8');
$ltBtnText = htmlspecialchars((string) ($loginTheme['primary_btn_text'] ?? '#ffffff'), ENT_QUOTES, 'UTF-8');
$ltLink = htmlspecialchars((string) ($loginTheme['link_color'] ?? '#24695c'), ENT_QUOTES, 'UTF-8');
$ltAddonBg = htmlspecialchars((string) ($loginTheme['addon_bg_color'] ?? '#edf4f2'), ENT_QUOTES, 'UTF-8');
$ltHeading = htmlspecialchars((string) ($loginTheme['heading_text'] ?? 'Login'), ENT_QUOTES, 'UTF-8');
$ltSubtitle = htmlspecialchars((string) ($loginTheme['subtitle_text'] ?? 'Welcome back! Log in to your account.'), ENT_QUOTES, 'UTF-8');
$ltBtnLabel = htmlspecialchars((string) ($loginTheme['btn_label'] ?? 'SIGN IN'), ENT_QUOTES, 'UTF-8');
$ltBtnLabelJs = json_encode((string) ($loginTheme['btn_label'] ?? 'SIGN IN'));
$ltPriRgb = function_exists('hexToRgbTuple') ? hexToRgbTuple((string) ($loginTheme['primary_btn_color'] ?? '#24695c')) : [36, 105, 92];
$ltPriRing = sprintf('rgba(%d, %d, %d, 0.18)', $ltPriRgb[0], $ltPriRgb[1], $ltPriRgb[2]);
$ltPriSoft = sprintf('rgba(%d, %d, %d, 0.10)', $ltPriRgb[0], $ltPriRgb[1], $ltPriRgb[2]);
$ltPriShadow = sprintf('rgba(%d, %d, %d, 0.28)', $ltPriRgb[0], $ltPriRgb[1], $ltPriRgb[2]);
?>
<!DOCTYPE html>
<html lang="en" data-theme="<?php echo htmlspecialchars($initialTheme, ENT_QUOTES, 'UTF-8'); ?>">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <meta name="csrf-token" content="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
  <meta name="apple-mobile-web-app-title" content="aBility Manager" />
  <link rel="manifest" href="manifest.webmanifest" />
  <link rel="apple-touch-icon" href="assets/icons/apple-touch-icon-180.png" />
  <link rel="icon" type="image/png" href="assets/icons/favicon-64.png" />
  <?php echo $brandingHtml . "\n"; ?>
  <title>Login — aBility Manager</title>
  <script>
    (function () {
      try {
        var saved = localStorage.getItem('ability_theme');
        var theme = saved || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        document.documentElement.setAttribute('data-theme', theme);
      } catch (e) {}
    })();
  </script>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    *, *::before, *::after {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
    }

    :root {
      --login-bg-right: <?php echo $ltPanelBg; ?>;
      --login-card-bg: <?php echo $ltCardBg; ?>;
      --login-card-border: #e5eeeb;
      --login-card-shadow: 0 10px 30px rgba(36, 105, 92, 0.06);
      --login-primary: <?php echo $ltPrimary; ?>;
      --login-primary-hover: <?php echo $ltPrimaryHover; ?>;
      --login-btn-text: <?php echo $ltBtnText; ?>;
      --login-link: <?php echo $ltLink; ?>;
      --login-primary-soft: <?php echo $ltPriSoft; ?>;
      --login-primary-ring: <?php echo $ltPriRing; ?>;
      --login-primary-shadow: <?php echo $ltPriShadow; ?>;
      --login-addon-bg: <?php echo $ltAddonBg; ?>;
      --login-addon-border: #e4eeea;
      --login-input-bg: #ffffff;
      --login-input-border: #e6edef;
      --login-text-main: #2c323f;
      --login-text-sub: #7a869a;
      --login-text-muted: #99a3b2;
      --login-divider: #e6edef;
      --login-social-bg: <?php echo $ltAddonBg; ?>;
      --login-social-border: #e2ede9;
      --login-social-hover-bg: <?php echo $ltPrimary; ?>;
      --login-social-hover-color: <?php echo $ltBtnText; ?>;
      --login-banner-bg: <?php echo $ltPriSoft; ?>;
      --login-banner-border: <?php echo $ltPriRing; ?>;
      --modal-card-bg: #ffffff;
      --modal-backdrop-bg: rgba(15, 23, 32, 0.6);
      --cancel-btn-bg: #edf2f4;
      --cancel-btn-color: #4a5568;
    }

    [data-theme="dark"] {
      --login-bg-right: #0d1419;
      --login-card-bg: #141e26;
      --login-card-border: #22323e;
      --login-card-shadow: 0 16px 40px rgba(0, 0, 0, 0.45);
      --login-primary: <?php echo $ltPrimary; ?>;
      --login-primary-hover: <?php echo $ltPrimaryHover; ?>;
      --login-btn-text: <?php echo $ltBtnText; ?>;
      --login-link: <?php echo $ltLink; ?>;
      --login-primary-soft: <?php echo $ltPriSoft; ?>;
      --login-primary-ring: <?php echo $ltPriRing; ?>;
      --login-primary-shadow: <?php echo $ltPriShadow; ?>;
      --login-addon-bg: #1b2833;
      --login-addon-border: #263846;
      --login-input-bg: #101921;
      --login-input-border: #263846;
      --login-text-main: #eef4f7;
      --login-text-sub: #9fb1bd;
      --login-text-muted: #6c808f;
      --login-divider: #233340;
      --login-social-bg: #1a2832;
      --login-social-border: #263946;
      --login-social-hover-bg: <?php echo $ltPrimary; ?>;
      --login-social-hover-color: <?php echo $ltBtnText; ?>;
      --login-banner-bg: <?php echo $ltPriSoft; ?>;
      --login-banner-border: <?php echo $ltPriRing; ?>;
      --modal-card-bg: #141e26;
      --modal-backdrop-bg: rgba(0, 0, 0, 0.78);
      --cancel-btn-bg: #1b2833;
      --cancel-btn-color: #9fb1bd;
    }

    html.theme-transitioning,
    html.theme-transitioning *,
    html.theme-transitioning *::before,
    html.theme-transitioning *::after {
      transition: background-color 0.25s ease, border-color 0.25s ease, color 0.15s ease, box-shadow 0.2s ease !important;
      transition-delay: 0s !important;
    }

    [data-theme="dark"] input,
    [data-theme="dark"] select {
      color-scheme: dark;
    }

    html, body {
      min-height: 100vh;
      width: 100%;
    }

    body {
      background: var(--login-bg-right);
      color: var(--login-text-main);
      font-family: var(--brand-font-family, 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif);
      -webkit-font-smoothing: antialiased;
      margin: 0;
    }

    /* Toast Notification (Top Right) */
    .toast-alert {
      position: fixed;
      top: 20px;
      right: 20px;
      background-color: #24695c;
      color: #ffffff;
      padding: 12px 22px;
      border-radius: 6px;
      font-size: 13px;
      font-weight: 600;
      letter-spacing: 0.2px;
      box-shadow: 0 10px 26px rgba(0, 0, 0, 0.18);
      z-index: 10500;
      display: flex;
      align-items: center;
      gap: 10px;
      opacity: 0;
      transform: translateY(-12px);
      transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
      pointer-events: none;
    }

    .toast-alert.show {
      opacity: 1;
      transform: translateY(0);
      pointer-events: auto;
    }

    .toast-alert.error {
      background-color: #d93848;
    }

    .toast-alert.info {
      background-color: #2563eb;
    }

    /* Full-Viewport Split-Screen Wrapper */
    .login-split-layout {
      display: grid;
      grid-template-columns: minmax(0, 7fr) minmax(420px, 5fr);
      min-height: 100vh;
      width: 100%;
    }

    /* Left Column — loginWithImage */
    #loginWithImage,
    .login-with-image {
      position: relative;
      min-height: 100vh;
      background-color: <?php echo htmlspecialchars($ltOvHex, ENT_QUOTES, 'UTF-8'); ?>;
      background-image: url('<?php echo $ltBgPath; ?>');
      background-size: cover;
      background-position: <?php echo $ltBgPos; ?>;
      background-repeat: no-repeat;
      overflow: hidden;
    }

    .login-with-image::after {
      content: "";
      position: absolute;
      inset: 0;
      background: linear-gradient(
        135deg,
        <?php echo $ltOvRgba; ?> 0%,
        <?php echo $ltOvRgba; ?> 55%,
        <?php echo $ltOvRgbaStrong; ?> 100%
      );
      pointer-events: none;
    }

    /* Right Column — Form Panel */
    .login-form-panel {
      position: relative;
      background-color: var(--login-bg-right);
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 68px 32px 36px;
      min-height: 100vh;
    }

    /* Subtle Top Navigation & Theme Toggle pinned inside right panel */
    .panel-top-bar {
      position: absolute;
      top: 18px;
      left: 24px;
      right: 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
    }

    .top-back-link {
      font-size: 12px;
      font-weight: 500;
      color: var(--login-text-sub);
      text-decoration: none;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: color 0.15s ease;
    }

    .top-back-link:hover {
      color: var(--login-primary);
    }

    .theme-toggle-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 6px 12px;
      border-radius: 20px;
      border: 1px solid var(--login-card-border);
      background-color: var(--login-card-bg);
      color: var(--login-text-sub);
      font-size: 12px;
      font-weight: 600;
      cursor: pointer;
      transition: all 0.15s ease;
      font-family: inherit;
    }

    .theme-toggle-pill:hover {
      color: var(--login-text-main);
      border-color: var(--login-primary);
    }

    .theme-toggle-pill .theme-sun-icon {
      color: #fbbf24;
    }

    .theme-toggle-pill .theme-moon-icon {
      color: var(--login-text-sub);
    }

    [data-theme="dark"] .theme-toggle-pill .theme-sun-icon {
      display: block !important;
    }
    [data-theme="dark"] .theme-toggle-pill .theme-moon-icon {
      display: none !important;
    }
    :root:not([data-theme="dark"]) .theme-toggle-pill .theme-sun-icon,
    [data-theme="light"] .theme-toggle-pill .theme-sun-icon {
      display: none !important;
    }
    :root:not([data-theme="dark"]) .theme-toggle-pill .theme-moon-icon,
    [data-theme="light"] .theme-toggle-pill .theme-moon-icon {
      display: block !important;
    }

    /* Active Session Banner (only shown if already signed in) */
    .session-banner {
      background: var(--login-banner-bg);
      border: 1px solid var(--login-banner-border);
      border-radius: 6px;
      padding: 12px 16px;
      margin-bottom: 18px;
      width: 100%;
      max-width: 440px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      font-size: 12px;
      flex-wrap: wrap;
    }

    .session-banner-info {
      display: flex;
      flex-direction: column;
      gap: 2px;
      min-width: 0;
    }

    .session-banner-title {
      font-weight: 700;
      color: var(--login-text-main);
    }

    .session-banner-meta {
      font-size: 11px;
      color: var(--login-text-sub);
    }

    .session-banner-actions {
      display: flex;
      gap: 6px;
      flex-shrink: 0;
    }

    .session-btn-dash {
      padding: 6px 11px;
      background: var(--login-primary);
      color: #ffffff;
      text-decoration: none;
      border-radius: 4px;
      font-weight: 600;
      font-size: 11.5px;
    }

    .session-btn-dash:hover {
      background: var(--login-primary-hover);
    }

    .session-btn-out {
      padding: 6px 10px;
      background: rgba(217, 56, 72, 0.12);
      color: #d93848;
      text-decoration: none;
      border-radius: 4px;
      font-weight: 600;
      font-size: 11.5px;
    }

    /* Centered White Login Card (Matches Reference) */
    .login-card {
      width: 100%;
      max-width: 440px;
      background-color: var(--login-card-bg);
      border: 1px solid var(--login-card-border);
      border-radius: 4px;
      box-shadow: var(--login-card-shadow);
      padding: 38px 38px 34px;
    }

    .card-brand-row {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 14px;
    }

    .card-brand-row img {
      width: 24px;
      height: 24px;
      border-radius: 5px;
      object-fit: contain;
    }

    .card-brand-row .brand-name {
      font-size: 13px;
      font-weight: 700;
      color: var(--login-primary);
      letter-spacing: 0.2px;
    }

    .login-title {
      font-size: 24px;
      font-weight: 700;
      color: var(--login-text-main);
      line-height: 1.25;
      margin-bottom: 4px;
      text-align: left;
    }

    .login-subtitle {
      font-size: 13.5px;
      font-weight: 400;
      color: var(--login-text-sub);
      margin-bottom: 24px;
      text-align: left;
    }

    /* Form Groups */
    .form-group {
      margin-bottom: 16px;
      text-align: left;
    }

    .form-label {
      display: block;
      font-size: 13px;
      font-weight: 600;
      color: var(--login-text-main);
      margin-bottom: 7px;
    }

    /* Input Group with Left Soft-Mint Icon Addon */
    .input-group {
      display: flex;
      align-items: stretch;
      width: 100%;
      border: 1px solid var(--login-input-border);
      border-radius: 4px;
      background-color: var(--login-input-bg);
      overflow: hidden;
      transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .input-group:focus-within {
      border-color: var(--login-primary);
      box-shadow: 0 0 0 3px var(--login-primary-ring);
    }

    .input-group-addon {
      width: 42px;
      flex-shrink: 0;
      background-color: var(--login-addon-bg);
      border-right: 1px solid var(--login-addon-border);
      color: var(--login-primary);
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .form-control {
      flex: 1;
      min-width: 0;
      border: none;
      background: transparent;
      color: var(--login-text-main);
      font-size: 13.5px;
      font-family: inherit;
      padding: 11px 14px;
      outline: none;
    }

    .form-control::placeholder {
      color: var(--login-text-muted);
    }

    .show-hide-btn {
      flex-shrink: 0;
      background: transparent;
      border: none;
      color: var(--login-link);
      font-size: 12.5px;
      font-weight: 600;
      font-family: inherit;
      padding: 0 14px;
      cursor: pointer;
      user-select: none;
      transition: color 0.15s ease;
    }

    .show-hide-btn:hover {
      color: var(--login-primary-hover);
    }

    /* Remember + Forgot Row */
    .form-options-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin: 16px 0 22px;
    }

    .remember-check {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-size: 13px;
      color: var(--login-text-sub);
      cursor: pointer;
      user-select: none;
    }

    .remember-check input[type="checkbox"] {
      width: 15px;
      height: 15px;
      accent-color: var(--login-primary);
      cursor: pointer;
      border-radius: 3px;
    }

    .link-teal {
      font-size: 13px;
      font-weight: 500;
      color: var(--login-link);
      text-decoration: none;
      cursor: pointer;
      transition: color 0.15s ease;
    }

    .link-teal:hover {
      color: var(--login-primary-hover);
      text-decoration: underline;
    }

    /* Right-Aligned SIGN IN Button (Matches Reference) */
    .submit-row {
      display: flex;
      justify-content: flex-end;
      margin-bottom: 24px;
    }

    .btn-login-primary {
      background-color: var(--login-primary);
      color: var(--login-btn-text);
      border: none;
      border-radius: 4px;
      padding: 10px 28px;
      font-size: 13px;
      font-weight: 700;
      letter-spacing: 0.6px;
      text-transform: uppercase;
      font-family: inherit;
      cursor: pointer;
      transition: background-color 0.15s ease, transform 0.1s ease, box-shadow 0.15s ease;
    }

    .btn-login-primary:hover {
      background-color: var(--login-primary-hover);
      box-shadow: 0 4px 12px var(--login-primary-shadow);
      transform: translateY(-1px);
    }

    .btn-login-primary:active {
      transform: translateY(0);
    }

    .btn-login-primary:disabled {
      opacity: 0.65;
      cursor: not-allowed;
      transform: none;
      box-shadow: none;
    }

    /* Sign in with Divider */
    .login-divider {
      position: relative;
      text-align: center;
      margin: 0 0 18px;
    }

    .login-divider::before {
      content: "";
      position: absolute;
      left: 0;
      right: 0;
      top: 50%;
      height: 1px;
      background-color: var(--login-divider);
    }

    .login-divider span {
      position: relative;
      z-index: 1;
      background-color: var(--login-card-bg);
      padding: 0 14px;
      font-size: 13px;
      color: var(--login-text-sub);
    }

    /* Social Icon Tiles (Matches Reference 4-tile row) */
    .social-row {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 10px;
      margin-bottom: 22px;
    }

    .social-tile {
      width: 36px;
      height: 36px;
      border-radius: 6px;
      background-color: var(--login-social-bg);
      border: 1px solid var(--login-social-border);
      color: var(--login-primary);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      text-decoration: none;
      transition: all 0.15s ease;
      cursor: pointer;
    }

    .social-tile:hover {
      background-color: var(--login-social-hover-bg);
      border-color: var(--login-social-hover-bg);
      color: var(--login-social-hover-color);
      transform: translateY(-1px);
    }

    /* Bottom Create Account Prompt */
    .card-bottom-prompt {
      text-align: center;
      font-size: 13px;
      color: var(--login-text-main);
    }

    .card-bottom-prompt a {
      color: var(--login-link);
      font-weight: 600;
      text-decoration: none;
      margin-left: 4px;
    }

    .card-bottom-prompt a:hover {
      color: var(--login-primary-hover);
      text-decoration: underline;
    }

    /* Secondary On-Site Utility Footer below card */
    .panel-footer-link {
      margin-top: 18px;
      font-size: 12px;
      color: var(--login-text-sub);
      text-align: center;
    }

    .panel-footer-link a {
      color: var(--login-link);
      font-weight: 600;
      text-decoration: none;
      margin-left: 4px;
    }

    .panel-footer-link a:hover {
      text-decoration: underline;
    }

    /* Staff Registration View (Admin Only) */
    .auth-view {
      display: block;
    }

    .auth-view.is-hidden {
      display: none;
    }

    .grid-2col {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px;
      margin-bottom: 14px;
    }

    .input-plain,
    .input-select {
      width: 100%;
      border: 1px solid var(--login-input-border);
      border-radius: 4px;
      background-color: var(--login-input-bg);
      color: var(--login-text-main);
      font-size: 13px;
      font-family: inherit;
      padding: 10px 12px;
      outline: none;
      transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .input-plain:focus,
    .input-select:focus {
      border-color: var(--login-primary);
      box-shadow: 0 0 0 3px var(--login-primary-ring);
    }

    .admin-badge-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 11px;
      font-weight: 600;
      color: var(--login-primary);
      background: var(--login-primary-soft);
      border: 1px solid var(--login-addon-border);
      padding: 4px 10px;
      border-radius: 999px;
      margin-bottom: 14px;
    }

    /* Modals (Admin PIN Verification & Mandatory Password Update) */
    .admin-pin-modal-backdrop {
      position: fixed;
      inset: 0;
      background: var(--modal-backdrop-bg);
      display: flex;
      align-items: center;
      justify-content: center;
      z-index: 10000;
      padding: 16px;
      animation: pinFadeIn 0.15s ease-out;
    }

    @keyframes pinFadeIn {
      from { opacity: 0; }
      to { opacity: 1; }
    }

    .admin-pin-modal-card {
      background: var(--modal-card-bg);
      border: 1px solid var(--login-card-border);
      border-radius: 8px;
      width: 380px;
      max-width: 100%;
      padding: 24px;
      box-shadow: 0 20px 44px rgba(0, 0, 0, 0.35);
    }

    .modal-header-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 8px;
    }

    .modal-title {
      font-size: 15px;
      font-weight: 700;
      color: var(--login-text-main);
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .modal-close-btn {
      background: none;
      border: none;
      font-size: 18px;
      cursor: pointer;
      color: var(--login-text-sub);
      line-height: 1;
      padding: 2px 4px;
    }

    .modal-close-btn:hover {
      color: var(--login-text-main);
    }

    .modal-desc {
      font-size: 12px;
      color: var(--login-text-sub);
      line-height: 1.5;
      margin-bottom: 14px;
    }

    .modal-actions-row {
      display: flex;
      justify-content: flex-end;
      gap: 8px;
      margin-top: 12px;
    }

    .btn-cancel-sm {
      background: var(--cancel-btn-bg);
      border: 1px solid var(--login-card-border);
      color: var(--cancel-btn-color);
      padding: 8px 16px;
      border-radius: 4px;
      font-size: 12.5px;
      font-weight: 600;
      cursor: pointer;
      font-family: inherit;
      transition: all 0.12s;
    }

    .btn-cancel-sm:hover {
      color: var(--login-text-main);
    }

    .btn-submit-sm {
      background: var(--login-primary);
      border: none;
      color: #ffffff;
      padding: 8px 18px;
      border-radius: 4px;
      font-size: 12.5px;
      font-weight: 600;
      cursor: pointer;
      font-family: inherit;
      transition: background-color 0.12s;
    }

    .btn-submit-sm:hover {
      background: var(--login-primary-hover);
    }

    /* Pre-registration notice & Gate Scanner shortcut */
    .prereg-notice {
      display: flex;
      align-items: flex-start;
      gap: 8px;
      padding: 10px 12px;
      border-radius: 8px;
      background: var(--login-input-bg);
      border: 1px solid var(--login-card-border);
      font-size: 12px;
      color: var(--login-text-sub);
      line-height: 1.45;
      margin-bottom: 16px;
    }
    .prereg-notice svg { flex-shrink: 0; margin-top: 1px; color: var(--login-primary); }
    .prereg-notice strong { color: var(--login-text-main); }

    .unregistered-alert {
      display: none;
      padding: 12px 13px;
      border-radius: 9px;
      background: rgba(245, 158, 11, 0.12);
      border: 1px solid rgba(245, 158, 11, 0.45);
      color: var(--login-text-main);
      font-size: 12.5px;
      line-height: 1.45;
      margin-bottom: 14px;
    }
    .unregistered-alert.show { display: block; }
    .unregistered-alert-title {
      font-weight: 700;
      color: #d97706;
      margin-bottom: 4px;
      display: flex;
      align-items: center;
      gap: 6px;
    }
    [data-theme="dark"] .unregistered-alert-title { color: #fbbf24; }
    .unregistered-alert-action {
      display: inline-block;
      margin-top: 6px;
      font-weight: 700;
      color: var(--login-primary);
      text-decoration: none;
    }
    .unregistered-alert-action:hover { text-decoration: underline; }

    .scanner-shortcut-btn {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      width: 100%;
      padding: 10px 14px;
      margin-top: 12px;
      border-radius: 8px;
      border: 1px solid var(--login-card-border);
      background: var(--login-input-bg);
      color: var(--login-text-main);
      font-size: 13px;
      font-weight: 600;
      text-decoration: none;
      transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
    }
    .scanner-shortcut-btn:hover {
      border-color: var(--login-primary);
      color: var(--login-primary);
    }

    /* Responsive Breakpoints */
    @media (max-width: 992px) {
      .login-split-layout {
        grid-template-columns: 1fr;
        grid-template-rows: 220px 1fr;
      }

      #loginWithImage,
      .login-with-image {
        min-height: 220px;
      }

      .login-form-panel {
        min-height: calc(100vh - 220px);
        padding: 60px 20px 32px;
      }
    }

    @media (max-width: 768px) {
      .login-split-layout {
        grid-template-columns: 1fr;
        grid-template-rows: 1fr;
      }

      #loginWithImage,
      .login-with-image {
        display: none;
      }

      .login-form-panel {
        min-height: 100dvh;
        align-items: flex-start;
        padding: 62px 14px 28px;
      }

      .login-card {
        border-radius: 14px;
        padding: 24px 18px 22px;
      }

      .form-control {
        font-size: 16px;
      }

      .submit-row {
        justify-content: stretch;
      }

      .btn-login-primary {
        width: 100%;
        min-height: 46px;
        font-size: 14px;
        border-radius: 9px;
      }
    }

    @media (max-width: 520px) {
      .grid-2col {
        grid-template-columns: 1fr;
      }

      .panel-top-bar {
        left: 14px;
        right: 14px;
      }
    }
  </style>
</head>
<body>

  <!-- Floating Toast Notification (Top Right) -->
  <div class="toast-alert" id="toast-alert" role="status" aria-live="polite">
    <span id="toast-text">Welcome back!</span>
  </div>

  <!-- Split-Screen Login Shell -->
  <div class="login-split-layout">

    <!-- Left Panel: loginWithImage (uses image_2 as background image) -->
    <section class="login-with-image" id="loginWithImage" aria-label="Workspace visual banner"></section>

    <!-- Right Panel: Mint/Sage Backdrop + Centered White Login Card -->
    <main class="login-form-panel">

      <!-- Subtle Top Bar: Dashboard Back Link & Theme Switcher -->
      <div class="panel-top-bar">
        <a href="index.php" class="top-back-link">
          &larr; Return to Dashboard
        </a>
        <button type="button" class="theme-toggle-pill" id="login-theme-toggle-btn" title="Toggle Light / Dark Mode">
          <svg class="theme-sun-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="5"></circle>
            <line x1="12" y1="1" x2="12" y2="3"></line>
            <line x1="12" y1="21" x2="12" y2="23"></line>
            <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
            <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
            <line x1="1" y1="12" x2="3" y2="12"></line>
            <line x1="21" y1="12" x2="23" y2="12"></line>
            <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
            <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
          </svg>
          <svg class="theme-moon-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
          </svg>
          <span id="login-theme-text">Dark Mode</span>
        </button>
      </div>

      <!-- Active Operator Session Banner (if already signed in) -->
      <?php if (!empty($callerName)): ?>
      <div class="session-banner">
        <div class="session-banner-info">
          <div class="session-banner-title">Active Session: <?php echo htmlspecialchars($callerName, ENT_QUOTES, 'UTF-8'); ?></div>
          <div class="session-banner-meta">
            Role: <code><?php echo htmlspecialchars($callerRole ?? 'staff', ENT_QUOTES, 'UTF-8'); ?></code><?php if ($callerBadge): ?> &bull; Badge: <code><?php echo htmlspecialchars($callerBadge, ENT_QUOTES, 'UTF-8'); ?></code><?php endif; ?>
          </div>
        </div>
        <div class="session-banner-actions">
          <a href="index.php" class="session-btn-dash">Dashboard &rarr;</a>
          <a href="login.php?logout=1" class="session-btn-out">Sign Out</a>
        </div>
      </div>
      <?php endif; ?>

      <!-- Centered Login / Create Account Card -->
      <div class="login-card">

        <!-- Sign In View -->
        <div id="signin-view" class="auth-view">
          <div class="card-brand-row">
            <img class="js-brand-logo-img" data-brand-logo="1" src="assets/rwanda-events-logo.png" alt="aBility" />
            <span class="brand-name">aBility</span>
          </div>

          <h1 class="login-title"><?php echo $ltHeading; ?></h1>
          <p class="login-subtitle"><?php echo $ltSubtitle; ?></p>

          <div class="prereg-notice" role="note">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <circle cx="12" cy="12" r="10"></circle>
              <line x1="12" y1="16" x2="12" y2="12"></line>
              <line x1="12" y1="8" x2="12.01" y2="8"></line>
            </svg>
            <span><strong>Registered staff only:</strong> Your account must be added to the system by an Administrator before signing in or scanning a Gate QR.</span>
          </div>

          <div class="unregistered-alert" id="signin-unregistered-alert" role="alert">
            <div class="unregistered-alert-title">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
              <span>Account Not Added Yet</span>
            </div>
            <div id="signin-unregistered-text">This account is not yet registered in the system. Ask your Administrator or Site Manager to add you before scanning or signing in.</div>
            <a href="javascript:void(0)" class="unregistered-alert-action" id="unregistered-admin-add-link">Admin? Add this user &rarr;</a>
          </div>

          <form id="signin-form" novalidate>
            <div class="form-group">
              <label class="form-label" for="signin-username">Email Address</label>
              <div class="input-group">
                <span class="input-group-addon" aria-hidden="true">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="2" y="4" width="20" height="16" rx="2"></rect>
                    <path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"></path>
                  </svg>
                </span>
                <input
                  type="text"
                  id="signin-username"
                  class="form-control"
                  placeholder="admin@ability.com"
                  value=""
                  required
                  autocomplete="username"
                />
              </div>
            </div>

            <div class="form-group">
              <label class="form-label" for="signin-password">Password</label>
              <div class="input-group">
                <span class="input-group-addon" aria-hidden="true">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                  </svg>
                </span>
                <input
                  type="password"
                  id="signin-password"
                  class="form-control"
                  placeholder="*********"
                  value=""
                  required
                  autocomplete="current-password"
                />
                <button type="button" class="show-hide-btn js-toggle-pwd" data-target="signin-password" aria-label="Show password">Show</button>
              </div>
            </div>

            <div class="form-options-row">
              <label class="remember-check">
                <input type="checkbox" id="remember-me" checked />
                <span>Remember Password</span>
              </label>
              <a href="javascript:void(0)" class="link-teal" id="forgot-password-link">Forgot password?</a>
            </div>

            <div class="submit-row">
              <button type="submit" class="btn-login-primary" id="signin-submit-btn"><?php echo $ltBtnLabel; ?></button>
            </div>

            <a href="venue-checkin.php" class="scanner-shortcut-btn" id="login-gate-scanner-link">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M3 7V5a2 2 0 0 1 2-2h2"></path>
                <path d="M17 3h2a2 2 0 0 1 2 2v2"></path>
                <path d="M21 17v2a2 2 0 0 1-2 2h-2"></path>
                <path d="M7 21H5a2 2 0 0 1-2-2v-2"></path>
                <rect x="7" y="7" width="4" height="4" rx="0.5"></rect>
                <rect x="13" y="7" width="4" height="4" rx="0.5"></rect>
                <rect x="7" y="13" width="4" height="4" rx="0.5"></rect>
                <path d="M13 13h4v4h-4"></path>
              </svg>
              <span>Open Gate Check-In Scanner</span>
            </a>

            <div class="card-bottom-prompt">
              Not in the system yet? Ask an Admin or <a href="javascript:void(0)" id="create-account-trigger">Register Staff</a>
            </div>
          </form>
        </div>

        <!-- Create Account View (Administrator Staff & Badge Provisioning) -->
        <div id="signup-view" class="auth-view is-hidden">
          <div class="admin-badge-pill">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
            </svg>
            <span>Administrator Provisioning</span>
          </div>

          <h1 class="login-title">Create Account</h1>
          <p class="login-subtitle">Register staff credentials and issue an ID badge.</p>

          <form id="signup-form" novalidate>
            <div class="form-group">
              <label class="form-label" for="reg-name">Full Name</label>
              <input type="text" id="reg-name" class="input-plain" placeholder="Full Name (e.g. Alice Mutoni)" required />
            </div>

            <div class="grid-2col">
              <div>
                <label class="form-label" for="reg-username">Username</label>
                <input type="text" id="reg-username" class="input-plain" placeholder="e.g. alice" required />
              </div>
              <div>
                <label class="form-label" for="reg-email">Email Address</label>
                <input type="email" id="reg-email" class="input-plain" placeholder="alice@ability.com" required />
              </div>
            </div>

            <div class="grid-2col">
              <div>
                <label class="form-label" for="reg-role">Role</label>
                <select id="reg-role" class="input-select">
                  <option value="technician">Technician (Tier L2)</option>
                  <option value="user">Venue Crew (Tier L1)</option>
                  <option value="driver">Logistics Driver (Tier L1)</option>
                  <option value="stock_controller">Stock Controller (Tier L3)</option>
                  <option value="stock_manager">Stock Manager (Tier L4)</option>
                  <option value="security">Security Officer (Tier L1)</option>
                  <option value="tech_lead">Tech Lead (Tier L4)</option>
                  <option value="admin">Administrator (Tier L4)</option>
                </select>
              </div>
              <div>
                <label class="form-label" for="reg-dept">Department</label>
                <select id="reg-dept" class="input-select">
                  <option value="Audio">Audio</option>
                  <option value="Video">Video</option>
                  <option value="Lighting">Lighting</option>
                  <option value="Rigging">Rigging</option>
                  <option value="Warehouse">Warehouse</option>
                  <option value="Security">Security</option>
                  <option value="Executive">Executive</option>
                </select>
              </div>
            </div>

            <div class="form-group">
              <label class="form-label" for="reg-password">Password</label>
              <div class="input-group">
                <span class="input-group-addon" aria-hidden="true">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                  </svg>
                </span>
                <input type="password" id="reg-password" class="form-control" placeholder="Min. 4 characters" required />
                <button type="button" class="show-hide-btn js-toggle-pwd" data-target="reg-password" aria-label="Show password">Show</button>
              </div>
            </div>

            <div class="submit-row" style="margin-top: 20px; margin-bottom: 18px;">
              <button type="submit" class="btn-login-primary" id="reg-submit-btn">CREATE ACCOUNT</button>
            </div>

            <div class="card-bottom-prompt">
              Already have an account?<a href="javascript:void(0)" id="back-to-signin-trigger">Sign In</a>
            </div>
          </form>
        </div>

      </div>

      <div class="panel-footer-link">
        Need to check who's on site?
        <a href="onsite.php">Open Technician On-Site Link &rarr;</a>
      </div>

    </main>
  </div>

  <!-- Administrator PIN Verification Modal (to unlock Create Account view) -->
  <div class="admin-pin-modal-backdrop" id="admin-pin-modal" style="display: none;">
    <div class="admin-pin-modal-card">
      <div class="modal-header-row">
        <h3 class="modal-title">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="5.5"/><path d="m21 2-9.6 9.6"/><path d="m15.5 7.5 3 3L22 7l-3-3"/></svg>
          <span>Administrator Verification</span>
        </h3>
        <button type="button" id="closeAdminPinModal" class="modal-close-btn" aria-label="Close">&times;</button>
      </div>
      <p class="modal-desc">
        Staff accounts &amp; badges are provisioned by System Administrators. Enter Supervisor PIN or Admin password to unlock account creation. (PIN: <strong>1234</strong> or <strong>admin123</strong>)
      </p>
      <form id="admin-pin-form">
        <div class="form-group" style="margin-bottom: 6px;">
          <input
            type="password"
            id="admin-pin-input"
            class="input-plain"
            placeholder="Enter Supervisor PIN (1234)"
            required
            autocomplete="off"
          />
        </div>
        <div class="modal-actions-row">
          <button type="button" class="btn-cancel-sm" id="cancelAdminPinBtn">Cancel</button>
          <button type="submit" class="btn-submit-sm" id="confirmAdminPinBtn">Unlock Registration</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Mandatory Password Update Modal (enforced when must_change_password = 1) -->
  <div class="admin-pin-modal-backdrop" id="force-pwd-modal" style="display: none;">
    <div class="admin-pin-modal-card">
      <div class="modal-header-row">
        <h3 class="modal-title"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg><span>Password Update Required</span></h3>
      </div>
      <p class="modal-desc">
        Your account requires a personal password update before entering the operations console. Minimum 8 characters.
      </p>
      <form id="force-pwd-form">
        <div class="form-group" style="margin-bottom: 10px;">
          <input type="password" id="force-new-pwd" class="input-plain" placeholder="New password (min 8 chars)" required minlength="8" autocomplete="new-password" />
        </div>
        <div class="form-group" style="margin-bottom: 6px;">
          <input type="password" id="force-confirm-pwd" class="input-plain" placeholder="Confirm new password" required minlength="8" autocomplete="new-password" />
        </div>
        <div class="modal-actions-row">
          <button type="submit" class="btn-submit-sm" id="force-pwd-submit">Update &amp; Continue</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    (function () {
      'use strict';

      const signinView = document.getElementById('signin-view');
      const signupView = document.getElementById('signup-view');
      const createAccountTrigger = document.getElementById('create-account-trigger');
      const backToSigninTrigger = document.getElementById('back-to-signin-trigger');
      const toastEl = document.getElementById('toast-alert');
      const toastText = document.getElementById('toast-text');
      const adminPinModal = document.getElementById('admin-pin-modal');
      const closeAdminPinModal = document.getElementById('closeAdminPinModal');
      const cancelAdminPinBtn = document.getElementById('cancelAdminPinBtn');
      const adminPinForm = document.getElementById('admin-pin-form');
      const adminPinInput = document.getElementById('admin-pin-input');
      let toastTimer = null;

      // Initial admin state from server
      let isAdminActive = <?php echo $isAdmin ? 'true' : 'false'; ?>;
      const defaultSigninBtnLabel = <?php echo $ltBtnLabelJs; ?>;

      function showToast(message, type = 'success', duration = 3200) {
        if (!toastEl) return;
        toastText.textContent = message;
        toastEl.className = 'toast-alert show' + (type === 'error' ? ' error' : (type === 'info' ? ' info' : ''));
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
          toastEl.classList.remove('show');
        }, duration);
      }

      function showSignInView() {
        if (signupView) signupView.classList.add('is-hidden');
        if (signinView) signinView.classList.remove('is-hidden');
      }

      function showSignUpView() {
        if (signinView) signinView.classList.add('is-hidden');
        if (signupView) signupView.classList.remove('is-hidden');
      }

      function openPinDialog() {
        if (!adminPinModal) return;
        adminPinModal.style.display = 'flex';
        if (adminPinInput) {
          adminPinInput.value = '';
          adminPinInput.focus();
        }
      }

      function closePinDialog() {
        if (adminPinModal) adminPinModal.style.display = 'none';
      }

      // Check URL parameters (?mode=signup or ?logout=1)
      const urlParams = new URLSearchParams(window.location.search);
      if (urlParams.get('mode') === 'signup' && isAdminActive) {
        showSignUpView();
      } else if (urlParams.get('mode') === 'signup' && !isAdminActive) {
        showToast('Staff registration is restricted to system administrators.', 'info', 3200);
      }

      if (urlParams.get('logout') === '1') {
        showToast('You have been signed out successfully.', 'info', 3000);
      }

      // Toggle between Login and Create Account (Admin-gated)
      if (createAccountTrigger) {
        createAccountTrigger.addEventListener('click', (e) => {
          e.preventDefault();
          if (isAdminActive) {
            showSignUpView();
          } else {
            openPinDialog();
          }
        });
      }

      if (backToSigninTrigger) {
        backToSigninTrigger.addEventListener('click', (e) => {
          e.preventDefault();
          showSignInView();
        });
      }

      if (closeAdminPinModal) closeAdminPinModal.addEventListener('click', closePinDialog);
      if (cancelAdminPinBtn) cancelAdminPinBtn.addEventListener('click', closePinDialog);
      if (adminPinModal) {
        adminPinModal.addEventListener('click', (e) => {
          if (e.target === adminPinModal) closePinDialog();
        });
      }

      if (adminPinForm) {
        adminPinForm.addEventListener('submit', (e) => {
          e.preventDefault();
          const pin = adminPinInput ? adminPinInput.value.trim() : '';
          if (pin === '1234' || pin === 'admin123') {
            isAdminActive = true;
            closePinDialog();
            showSignUpView();
            showToast('Administrator privileges verified. Registration unlocked!', 'success', 2800);
          } else {
            showToast('Incorrect supervisor PIN or password.', 'error');
          }
        });
      }

      // Password Show / Hide toggle
      document.querySelectorAll('.js-toggle-pwd').forEach((btn) => {
        btn.addEventListener('click', () => {
          const targetId = btn.getAttribute('data-target');
          const input = document.getElementById(targetId);
          if (input) {
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            btn.textContent = isPassword ? 'Hide' : 'Show';
            btn.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
          }
        });
      });

      // Social icon helper
      document.querySelectorAll('.js-social').forEach((btn) => {
        btn.addEventListener('click', (e) => {
          e.preventDefault();
          const prov = btn.getAttribute('data-provider');
          showToast(`Connecting ${prov} SSO token with aBility matrix...`, 'info', 2200);
        });
      });

      // Forgot password hint
      const forgotLink = document.getElementById('forgot-password-link');
      if (forgotLink) {
        forgotLink.addEventListener('click', (e) => {
          e.preventDefault();
          showToast('Default terminal passwords: password123 (staff) or admin123 (executives).', 'info', 4000);
        });
      }

      // Sign In Form Submission
      const signinForm = document.getElementById('signin-form');
      const unregAlert = document.getElementById('signin-unregistered-alert');
      const unregText = document.getElementById('signin-unregistered-text');
      document.getElementById('unregistered-admin-add-link')?.addEventListener('click', (ev) => {
        ev.preventDefault();
        document.getElementById('create-account-trigger')?.click();
      });
      if (signinForm) {
        signinForm.addEventListener('submit', async (e) => {
          e.preventDefault();
          const username = document.getElementById('signin-username').value.trim();
          const password = document.getElementById('signin-password').value;
          const submitBtn = document.getElementById('signin-submit-btn');

          if (unregAlert) unregAlert.classList.remove('show');

          if (!username || !password) {
            showToast('Please enter your email/username and password.', 'error');
            return;
          }

          submitBtn.disabled = true;
          submitBtn.textContent = 'SIGNING IN...';

          try {
            const res = await fetch('api.php?action=login', {
              method: 'POST',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
              body: new URLSearchParams({ username, password }),
            });
            const data = await res.json();

            if (data && data.ok) {
              const name = (data.user && (data.user.full_name || data.user.username)) || 'User';
              const role = (data.user && data.user.role) ? data.user.role.toLowerCase() : '';
              const isGateOnly = (role === 'stock_controller' || role === 'technician');
              const targetUrl = isGateOnly ? 'index.php#pane-kiosk' : 'index.php';
              const metaCsrf = document.querySelector('meta[name="csrf-token"]');
              if (metaCsrf && data.csrfToken) {
                metaCsrf.setAttribute('content', data.csrfToken);
              }

              if (data.requires_password_change) {
                const pwdModal = document.getElementById('force-pwd-modal');
                const pwdForm = document.getElementById('force-pwd-form');
                const newPwdInput = document.getElementById('force-new-pwd');
                const confirmPwdInput = document.getElementById('force-confirm-pwd');
                if (pwdModal && pwdForm) {
                  pwdModal.style.display = 'flex';
                  showToast('Please set your personal password to continue.', 'info', 4000);
                  pwdForm.onsubmit = async (ev2) => {
                    ev2.preventDefault();
                    const np = newPwdInput ? newPwdInput.value : '';
                    const cp = confirmPwdInput ? confirmPwdInput.value : '';
                    if (np.length < 8) {
                      showToast('New password must be at least 8 characters.', 'error');
                      return;
                    }
                    if (np !== cp) {
                      showToast('Passwords do not match.', 'error');
                      return;
                    }
                    const btn2 = document.getElementById('force-pwd-submit');
                    if (btn2) { btn2.disabled = true; btn2.textContent = 'Saving...'; }
                    try {
                      const csrfVal = (data.csrfToken || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '');
                      const r2 = await fetch('api.php?action=change_own_password', {
                        method: 'POST',
                        headers: {
                          'Content-Type': 'application/json',
                          'X-CSRF-Token': csrfVal
                        },
                        body: JSON.stringify({
                          current_password: password,
                          new_password: np,
                          confirm_password: cp,
                          csrf_token: csrfVal
                        })
                      });
                      const d2 = await r2.json();
                      if (r2.ok && d2 && d2.ok) {
                        showToast('Password updated! Entering workspace...', 'success', 2000);
                        setTimeout(() => { window.location.href = targetUrl; }, 500);
                      } else {
                        showToast((d2 && d2.error) || 'Could not update password.', 'error');
                        if (btn2) { btn2.disabled = false; btn2.textContent = 'Update & Continue'; }
                      }
                    } catch (err2) {
                      showToast('Network error updating password.', 'error');
                      if (btn2) { btn2.disabled = false; btn2.textContent = 'Update & Continue'; }
                    }
                  };
                  return;
                }
              }

              if (isGateOnly) {
                showToast(`Welcome back, ${name}! Redirecting to Gate Terminal...`, 'success', 3500);
              } else {
                showToast(`Welcome back, ${name}!`, 'success', 3500);
              }
              setTimeout(() => {
                window.location.href = targetUrl;
              }, 600);
            } else {
              if (data && data.not_registered && unregAlert) {
                if (unregText) {
                  unregText.textContent = data.error || `Account '${username}' is not yet added to the system. Ask your Administrator or Site Manager to register your account before signing in or scanning.`;
                }
                unregAlert.classList.add('show');
                unregAlert.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
              } else {
                showToast((data && data.error) || 'Invalid username or password.', 'error', 4200);
              }
              submitBtn.disabled = false;
              submitBtn.textContent = defaultSigninBtnLabel;
            }
          } catch (err) {
            showToast('Unable to verify credentials. Check server or database connection.', 'error');
            submitBtn.disabled = false;
            submitBtn.textContent = defaultSigninBtnLabel;
          }
        });
      }

      // Sign Up Form Submission (Admin Authorized)
      const signupForm = document.getElementById('signup-form');
      if (signupForm) {
        signupForm.addEventListener('submit', async (e) => {
          e.preventDefault();
          const fullName = document.getElementById('reg-name').value.trim();
          const username = document.getElementById('reg-username').value.trim();
          const email = document.getElementById('reg-email').value.trim();
          const role = document.getElementById('reg-role').value;
          const department = document.getElementById('reg-dept').value;
          const password = document.getElementById('reg-password').value;
          const submitBtn = document.getElementById('reg-submit-btn');

          if (!fullName || !username || !password) {
            showToast('Please fill in all required fields.', 'error');
            return;
          }

          submitBtn.disabled = true;
          submitBtn.textContent = 'CREATING...';

          try {
            const csrfHeader = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch('api.php?action=register', {
              method: 'POST',
              headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-Token': csrfHeader
              },
              body: new URLSearchParams({
                full_name: fullName,
                username,
                email,
                role,
                department,
                password,
                csrf_token: csrfHeader,
              }),
            });
            const data = await res.json();

            if (data && data.ok) {
              showToast(`Welcome, ${fullName}! Badge ${data.badgeCode || ''} issued.`, 'success', 3500);
              setTimeout(() => {
                window.location.href = 'index.php';
              }, 700);
            } else {
              showToast(data.error || 'Registration failed.', 'error');
              submitBtn.disabled = false;
              submitBtn.textContent = 'CREATE ACCOUNT';
            }
          } catch (err) {
            showToast('Unable to register account. Please verify your connection and Admin session.', 'error');
            submitBtn.disabled = false;
            submitBtn.textContent = 'CREATE ACCOUNT';
          }
        });
      }

      // Theme Toggle Logic
      function updateLoginThemeUI(theme) {
        const isDark = theme === 'dark';
        const label = document.getElementById('login-theme-text');
        if (label) {
          label.textContent = isDark ? 'Light Mode' : 'Dark Mode';
        }
      }

      function applyLoginTheme(theme, animate = false, showFeedback = false) {
        const root = document.documentElement;
        const currentTheme = root.getAttribute('data-theme') || 'light';

        if (animate) {
          root.classList.add('theme-transitioning');
          setTimeout(() => {
            root.classList.remove('theme-transitioning');
          }, 350);
        }

        root.setAttribute('data-theme', theme);

        try {
          localStorage.setItem('ability_theme', theme);
          document.cookie = `ability_theme=${theme};path=/;max-age=31536000;SameSite=Lax`;
        } catch (e) {}

        updateLoginThemeUI(theme);

        if (showFeedback && currentTheme !== theme) {
          showToast(theme === 'dark' ? 'Dark Mode activated' : 'Light Mode activated', 'info', 2000);
        }
      }

      function toggleLoginTheme() {
        const current = document.documentElement.getAttribute('data-theme') || 'light';
        const next = current === 'dark' ? 'light' : 'dark';
        applyLoginTheme(next, true, true);
      }

      const loginThemeBtn = document.getElementById('login-theme-toggle-btn');
      if (loginThemeBtn) {
        loginThemeBtn.addEventListener('click', (e) => {
          e.preventDefault();
          toggleLoginTheme();
        });
      }

      // Keyboard shortcut: Alt+T or Ctrl+Shift+D / Cmd+Shift+D
      window.addEventListener('keydown', (e) => {
        const isAltT = e.altKey && !e.ctrlKey && !e.metaKey && (e.key === 't' || e.key === 'T');
        const isCtrlShiftD = (e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'D' || e.key === 'd');
        if (isAltT || isCtrlShiftD) {
          e.preventDefault();
          toggleLoginTheme();
        }
      });

      const currentInitialTheme = document.documentElement.getAttribute('data-theme') || 'light';
      updateLoginThemeUI(currentInitialTheme);

      window.addEventListener('storage', (e) => {
        if (e.key === 'ability_theme' && (e.newValue === 'light' || e.newValue === 'dark')) {
          applyLoginTheme(e.newValue, true, false);
        }
      });

      if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('sw.js').catch(() => {});
      }
    })();
  </script>
</body>
</html>
