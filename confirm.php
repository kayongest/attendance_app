<?php
declare(strict_types=1);

session_start();
require_once __DIR__ . '/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

$conn = getDbConnection();
$pdo = is_array($conn) ? ($conn['pdo'] ?? $conn[0] ?? null) : $conn;

if (!($pdo instanceof PDO)) {
    http_response_code(503);
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Service Unavailable</title></head><body style="font-family:sans-serif;padding:32px;text-align:center;"><h2>Service Temporarily Unavailable</h2><p>Unable to connect to the dispatch database. Please retry shortly.</p></body></html>';
    exit;
}

if (empty($_SESSION['confirm_csrf_token'])) {
    $_SESSION['confirm_csrf_token'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['confirm_csrf_token'];

$branding = function_exists('getBrandingConfig') ? getBrandingConfig($pdo) : [];
$brandName = trim((string) ($branding['brand_name'] ?? 'REAV'));
$brandLogo = trim((string) ($branding['logo_url'] ?? 'assets/rwanda-events-logo.png'));
$brandPrimary = trim((string) ($branding['primary_color'] ?? '#2A835F'));

$token = trim((string) ($_POST['t'] ?? $_GET['t'] ?? ''));
$isJsonReq = (
    str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
    || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
);

$stateError = '';
$stateErrorTitle = 'Link Invalid or Expired';
$justSubmittedDecision = '';
$eventRow = null;
$userRow = null;
$asgRow = null;
$leadPhoneWa = '';
$verified = verifyDispatchConfirmToken($pdo, $token);

if (!$verified['ok']) {
    $stateError = (string) ($verified['error'] ?? 'This confirmation link is invalid or expired.');
    $stateErrorTitle = ($verified['reason'] ?? '') === 'expired' ? 'Confirmation Link Expired' : 'Invalid Confirmation Link';
} else {
    $eventId = (string) $verified['event_id'];
    $userId = (int) $verified['user_id'];

    $stEv = $pdo->prepare("SELECT * FROM `events` WHERE `id` = ? LIMIT 1");
    $stEv->execute([$eventId]);
    $eventRow = $stEv->fetch(PDO::FETCH_ASSOC) ?: null;

    $stUsr = $pdo->prepare("SELECT id, username, full_name, email, phone, role, department, is_active FROM `users` WHERE `id` = ? LIMIT 1");
    $stUsr->execute([$userId]);
    $userRow = $stUsr->fetch(PDO::FETCH_ASSOC) ?: null;

    $stAsg = $pdo->prepare("SELECT * FROM `event_crew_assignments` WHERE `event_id` = ? AND `user_id` = ? LIMIT 1");
    $stAsg->execute([$eventId, $userId]);
    $asgRow = $stAsg->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$eventRow) {
        $stateErrorTitle = 'Event Not Found';
        $stateError = 'This event record could not be located. Please contact your Technical Lead or Operations Manager.';
    } elseif ((int) ($eventRow['is_active'] ?? 1) === 0) {
        $stateErrorTitle = 'Event Currently Paused';
        $stateError = 'This event has been disabled by an Administrator and is not accepting confirmations right now.';
    } elseif (!$userRow) {
        $stateErrorTitle = 'Crew Profile Not Found';
        $stateError = 'Your crew profile could not be matched. Please contact Operations.';
    } elseif (!$asgRow) {
        $stateErrorTitle = 'Assignment No Longer Active';
        $stateError = 'Your slot on this event roster has been removed or reassigned. Contact your lead for updated dispatch instructions.';
    }
}

// Handle 1-Tap POST Confirmation / Decline
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $stateError === '' && $eventRow && $userRow && $asgRow) {
    $postedCsrf = trim((string) ($_POST['csrf_token'] ?? ''));
    if (!$isJsonReq && !hash_equals($csrfToken, $postedCsrf)) {
        $stateErrorTitle = 'Session Expired';
        $stateError = 'Security token expired. Please tap the confirmation link from WhatsApp again.';
    } else {
        $decision = strtolower(trim((string) ($_POST['decision'] ?? '')));
        $reason = trim(substr((string) ($_POST['decline_reason'] ?? ''), 0, 240));
        if (!in_array($decision, ['confirmed', 'declined'], true)) {
            $stateErrorTitle = 'Invalid Action';
            $stateError = 'Please choose Confirm or Decline.';
        } else {
            $eventId = (string) $eventRow['id'];
            $userId = (int) $userRow['id'];
            $branchDept = trim((string) ($asgRow['branch_dept'] ?? 'Technical'));
            $fullName = trim((string) ($userRow['full_name'] ?: $userRow['username'] ?: "Crew #{$userId}"));
            $userRole = trim((string) ($userRow['role'] ?? 'technician'));

            $upd = $pdo->prepare("
                UPDATE `event_crew_assignments`
                SET `confirmation_status` = ?,
                    `decline_reason` = ?,
                    `responded_at` = NOW()
                WHERE `event_id` = ? AND `user_id` = ?
            ");
            $upd->execute([
                $decision,
                $decision === 'declined' ? ($reason !== '' ? $reason : 'Declined via WhatsApp 1-tap') : null,
                $eventId,
                $userId,
            ]);

            $newDispatchStatus = recalculateEventDispatchStatus($pdo, $eventId);

            if (function_exists('logEventDispatchAction')) {
                $actionType = $decision === 'confirmed' ? 'crew_confirmed' : 'crew_declined';
                $summary = $decision === 'confirmed'
                    ? "{$fullName} confirmed deployment via WhatsApp 1-tap ({$branchDept})"
                    : "{$fullName} declined deployment via WhatsApp 1-tap ({$branchDept})" . ($reason !== '' ? ": {$reason}" : '');
                logEventDispatchAction($pdo, $eventId, $userId, $userRole, $actionType, $summary, [
                    'via' => 'whatsapp_1tap',
                    'branch_dept' => $branchDept,
                    'decision' => $decision,
                    'decline_reason' => $decision === 'declined' ? $reason : null,
                    'dispatch_status' => $newDispatchStatus,
                ]);
            }

            // Refresh assignment row
            $stAsg = $pdo->prepare("SELECT * FROM `event_crew_assignments` WHERE `event_id` = ? AND `user_id` = ? LIMIT 1");
            $stAsg->execute([$eventId, $userId]);
            $asgRow = $stAsg->fetch(PDO::FETCH_ASSOC) ?: $asgRow;
            $justSubmittedDecision = $decision;

            if ($isJsonReq) {
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => true,
                    'event_id' => $eventId,
                    'user_id' => $userId,
                    'confirmation_status' => $decision,
                    'dispatch_status' => $newDispatchStatus,
                    'message' => $decision === 'confirmed'
                        ? 'Attendance confirmed! Thank you for using REAV app.'
                        : 'Your decline has been recorded. Thank you for using REAV app.',
                ]);
                exit;
            }
        }
    }
}

if ($isJsonReq && $stateError !== '') {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => $stateError]);
    exit;
}

// Compute display fields when valid
$evTitle = trim((string) ($eventRow['title'] ?? ''));
$evLocation = trim((string) ($eventRow['location'] ?? ''));
$evCover = trim((string) ($eventRow['image'] ?? ''));
$startDate = trim((string) ($eventRow['start_date'] ?: ($eventRow['date'] ?? '')));
$endDate = trim((string) ($eventRow['end_date'] ?: $startDate));
$fmtDate = static function (string $d): string {
    $ts = strtotime($d);
    return $ts ? date('d M Y', $ts) : $d;
};
$dateRangeLabel = ($startDate && $endDate && $endDate !== $startDate)
    ? ($fmtDate($startDate) . ' -> ' . $fmtDate($endDate))
    : ($startDate ? $fmtDate($startDate) : 'TBD');
$callTime = substr(trim((string) ($eventRow['call_time'] ?? '08:00')), 0, 5);
$branchDept = trim((string) ($asgRow['branch_dept'] ?? 'Technical'));
$isSupport = (strcasecmp($branchDept, 'Support Staff') === 0);
$leadLabel = $isSupport ? 'Security Manager' : 'Technical Lead';
$leadName = trim((string) ($isSupport ? ($eventRow['security_manager'] ?? 'Security Manager') : ($eventRow['tech_lead'] ?? 'Technical Lead')));
$crewName = trim((string) (($userRow['full_name'] ?? '') ?: ($userRow['username'] ?? 'Crew Member')));
$currentStatus = strtolower(trim((string) ($asgRow['confirmation_status'] ?? 'pending')));
$declineReasonVal = trim((string) ($asgRow['decline_reason'] ?? ''));
$respondedAtRaw = trim((string) ($asgRow['responded_at'] ?? ''));
$respondedAtLabel = $respondedAtRaw ? date('d M Y · H:i', strtotime($respondedAtRaw)) . ' CAT' : date('d M Y · H:i') . ' CAT';

if ($leadName !== '' && $stateError === '') {
    try {
        $stLead = $pdo->prepare("SELECT phone FROM `users` WHERE LOWER(TRIM(full_name)) = LOWER(?) OR LOWER(TRIM(username)) = LOWER(?) LIMIT 1");
        $stLead->execute([$leadName, $leadName]);
        $rawLeadPhone = trim((string) ($stLead->fetchColumn() ?: ''));
        if ($rawLeadPhone !== '') {
            $leadPhoneWa = normalizeRwandaWhatsAppPhone($rawLeadPhone);
        }
    } catch (Throwable $e) {
        $leadPhoneWa = '';
    }
}

$receiptText = implode("\n", [
    "*REAV · ATTENDANCE CONFIRMED*",
    "Hello {$leadName},",
    "*{$crewName}* ({$branchDept}) has confirmed attendance for *{$evTitle}* ({$dateRangeLabel}, Call Time {$callTime} CAT).",
    "",
    "Thank you for using REAV app.",
]);
$waReceiptUrl = $leadPhoneWa !== ''
    ? ('https://wa.me/' . $leadPhoneWa . '?text=' . rawurlencode($receiptText))
    : ('https://wa.me/?text=' . rawurlencode($receiptText));

$briefNotes = '';
if (!empty($eventRow['requirements_json'])) {
    $reqDec = json_decode((string) $eventRow['requirements_json'], true);
    if (is_array($reqDec)) {
        $briefNotes = trim((string) ($isSupport ? ($reqDec['support_notes'] ?? '') : ($reqDec['notes'] ?? '')));
    }
}

$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
  <title>REAV · Crew Deployment Confirmation</title>
  <?php if (function_exists('renderBrandingHeadHtml')) { echo renderBrandingHeadHtml($pdo); } ?>
  <style>
    :root {
      --cf-bg: #eef2f6;
      --cf-bg-accent: radial-gradient(circle at top right, rgba(42, 131, 95, 0.14), transparent 52%), radial-gradient(circle at bottom left, rgba(80, 0, 113, 0.10), transparent 52%);
      --cf-card: #ffffff;
      --cf-text: #0f172a;
      --cf-muted: #64748b;
      --cf-border: #e2e8f0;
      --cf-subtle: #f8fafc;
      --cf-primary: <?= $h($brandPrimary ?: '#2A835F') ?>;
      --cf-green: #2A835F;
      --cf-purple: #500071;
      --cf-amber: #BE6C11;
      --cf-red: #830000;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --cf-bg: #070d19;
        --cf-bg-accent: radial-gradient(circle at top right, rgba(42, 131, 95, 0.22), transparent 50%), radial-gradient(circle at bottom left, rgba(80, 0, 113, 0.22), transparent 50%);
        --cf-card: #111827;
        --cf-text: #f8fafc;
        --cf-muted: #94a3b8;
        --cf-border: #1f2937;
        --cf-subtle: #182234;
      }
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: var(--brand-font-family, system-ui, -apple-system, Segoe UI, Roboto, sans-serif);
      background-color: var(--cf-bg);
      background-image: var(--cf-bg-accent);
      color: var(--cf-text);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 18px 14px 32px;
    }
    .cf-shell {
      width: 100%;
      max-width: 460px;
      background: var(--cf-card);
      border: 1px solid var(--cf-border);
      border-radius: 22px;
      box-shadow: 0 24px 54px rgba(15, 23, 42, 0.16);
      overflow: hidden;
      animation: cfSlideUp 0.32s ease-out;
    }
    @keyframes cfSlideUp {
      from { opacity: 0; transform: translateY(12px); }
      to { opacity: 1; transform: translateY(0); }
    }
    @keyframes cfPopIn {
      0% { opacity: 0; transform: scale(0.75); }
      70% { transform: scale(1.06); }
      100% { opacity: 1; transform: scale(1); }
    }
    .cf-hero {
      position: relative;
      padding: 20px 20px 22px;
      background: linear-gradient(135deg, #2A835F 0%, #164e39 60%, #103227 100%);
      color: #ffffff;
      overflow: hidden;
    }
    .cf-hero.is-error {
      background: linear-gradient(135deg, #830000 0%, #4c0b0b 100%);
    }
    .cf-hero.is-declined {
      background: linear-gradient(135deg, #BE6C11 0%, #7c3f09 100%);
    }
    .cf-hero.is-pending {
      background: linear-gradient(135deg, #500071 0%, #2d1148 55%, #19132e 100%);
    }
    .cf-hero-bg {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      object-fit: cover;
      opacity: 0.22;
      filter: blur(2px) saturate(1.1);
      pointer-events: none;
    }
    .cf-hero-inner {
      position: relative;
      z-index: 1;
    }
    .cf-hero-top {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      margin-bottom: 14px;
    }
    .cf-brand {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .cf-brand img {
      width: 34px;
      height: 34px;
      object-fit: contain;
      border-radius: 10px;
      background: rgba(255, 255, 255, 0.96);
      padding: 3px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.18);
    }
    .cf-brand-title {
      font-size: 14px;
      font-weight: 800;
      letter-spacing: 0.02em;
    }
    .cf-brand-sub {
      font-size: 11px;
      opacity: 0.86;
    }
    .cf-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 5px 11px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      background: rgba(255, 255, 255, 0.18);
      backdrop-filter: blur(8px);
      -webkit-backdrop-filter: blur(8px);
      border: 1px solid rgba(255, 255, 255, 0.25);
      color: #ffffff;
      white-space: nowrap;
    }
    .cf-hero-greeting {
      font-size: 12.5px;
      opacity: 0.88;
      margin: 0 0 3px 0;
    }
    .cf-hero-title {
      font-size: 22px;
      font-weight: 800;
      margin: 0;
      line-height: 1.22;
      letter-spacing: -0.01em;
    }
    .cf-body {
      padding: 20px;
    }
    /* Celebratory Device Response Card after Confirmation */
    .cf-response-card {
      text-align: center;
      padding: 22px 16px 18px;
      border-radius: 16px;
      background: linear-gradient(180deg, rgba(42, 131, 95, 0.10) 0%, rgba(42, 131, 95, 0.03) 100%);
      border: 1px solid rgba(42, 131, 95, 0.30);
      margin-bottom: 16px;
    }
    .cf-response-card.is-declined {
      background: linear-gradient(180deg, rgba(190, 108, 17, 0.11) 0%, rgba(190, 108, 17, 0.03) 100%);
      border-color: rgba(190, 108, 17, 0.32);
    }
    .cf-check-circle {
      width: 56px;
      height: 56px;
      margin: 0 auto 12px;
      border-radius: 50%;
      background: linear-gradient(135deg, #2A835F 0%, #15803d 100%);
      color: #ffffff;
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 10px 24px rgba(42, 131, 95, 0.35);
      animation: cfPopIn 0.42s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .cf-check-circle.is-declined {
      background: linear-gradient(135deg, #BE6C11 0%, #92400e 100%);
      box-shadow: 0 10px 24px rgba(190, 108, 17, 0.30);
    }
    .cf-response-heading {
      font-size: 18px;
      font-weight: 800;
      margin: 0 0 6px 0;
      color: var(--cf-text);
    }
    .cf-reav-thankyou {
      display: inline-block;
      margin: 4px 0 10px;
      padding: 6px 14px;
      border-radius: 999px;
      background: rgba(42, 131, 95, 0.14);
      color: #166534;
      font-size: 13.5px;
      font-weight: 800;
      letter-spacing: 0.01em;
    }
    .cf-response-card.is-declined .cf-reav-thankyou {
      background: rgba(190, 108, 17, 0.15);
      color: #92400e;
    }
    @media (prefers-color-scheme: dark) {
      .cf-reav-thankyou { color: #86efac; }
      .cf-response-card.is-declined .cf-reav-thankyou { color: #fcd34d; }
    }
    .cf-response-sub {
      font-size: 12.5px;
      color: var(--cf-muted);
      line-height: 1.5;
      margin: 0;
    }
    .cf-receipt-stamp {
      margin-top: 10px;
      font-size: 11px;
      font-weight: 700;
      color: var(--cf-muted);
    }
    .cf-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px;
      margin-bottom: 14px;
    }
    .cf-detail {
      background: var(--cf-subtle);
      border: 1px solid var(--cf-border);
      border-radius: 13px;
      padding: 11px 12px;
    }
    .cf-detail.is-full {
      grid-column: 1 / -1;
    }
    .cf-detail-label {
      display: flex;
      align-items: center;
      gap: 5px;
      font-size: 10.5px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: var(--cf-muted);
      margin-bottom: 4px;
    }
    .cf-detail-label img {
      width: 13px;
      height: 13px;
      opacity: 0.85;
    }
    .cf-detail-val {
      font-size: 13.5px;
      font-weight: 700;
      color: var(--cf-text);
      word-break: break-word;
    }
    .cf-brief {
      background: rgba(80, 0, 113, 0.06);
      border: 1px solid rgba(80, 0, 113, 0.20);
      border-radius: 13px;
      padding: 12px 14px;
      font-size: 12.5px;
      line-height: 1.5;
      margin-bottom: 16px;
    }
    .cf-actions {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 6px;
    }
    .cf-btn {
      width: 100%;
      min-height: 48px;
      border-radius: 13px;
      border: 1px solid transparent;
      font-size: 14.5px;
      font-weight: 800;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      text-decoration: none;
      transition: transform 0.1s ease, filter 0.15s ease;
    }
    .cf-btn:active { transform: scale(0.985); }
    .cf-btn img {
      width: 16px;
      height: 16px;
    }
    .cf-btn-confirm {
      background: linear-gradient(135deg, #2A835F 0%, #1e6b4c 100%);
      color: #ffffff;
      box-shadow: 0 8px 20px rgba(42, 131, 95, 0.30);
    }
    .cf-btn-confirm:hover { filter: brightness(1.06); }
    .cf-btn-pass {
      background: linear-gradient(135deg, #500071 0%, #3b0764 100%);
      color: #ffffff;
      box-shadow: 0 8px 20px rgba(80, 0, 113, 0.25);
    }
    .cf-btn-wa {
      background: rgba(37, 211, 102, 0.12);
      border-color: rgba(37, 211, 102, 0.40);
      color: #15803d;
      font-size: 13.5px;
      min-height: 44px;
    }
    @media (prefers-color-scheme: dark) {
      .cf-btn-wa { color: #4ade80; }
    }
    .cf-btn-decline {
      background: transparent;
      border-color: var(--cf-border);
      color: var(--cf-red);
      font-size: 13px;
      min-height: 40px;
    }
    .cf-btn-decline:hover {
      background: rgba(131, 0, 0, 0.08);
      border-color: rgba(131, 0, 0, 0.35);
    }
    .cf-decline-box {
      display: none;
      margin-top: 6px;
      padding: 13px;
      border-radius: 13px;
      border: 1px solid rgba(131, 0, 0, 0.28);
      background: rgba(131, 0, 0, 0.04);
    }
    .cf-decline-box.is-open { display: block; }
    .cf-textarea {
      width: 100%;
      min-height: 74px;
      padding: 10px 12px;
      border-radius: 10px;
      border: 1px solid var(--cf-border);
      background: var(--cf-card);
      color: var(--cf-text);
      font-family: inherit;
      font-size: 13px;
      margin-bottom: 10px;
      resize: vertical;
    }
    .cf-footer {
      padding: 12px 20px 16px;
      border-top: 1px solid var(--cf-border);
      font-size: 11px;
      color: var(--cf-muted);
      text-align: center;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
    }
    .cf-footer img {
      width: 12px;
      height: 12px;
      opacity: 0.75;
    }
  </style>
</head>
<body>
  <main class="cf-shell">
    <?php if ($stateError !== ''): ?>
      <header class="cf-hero is-error">
        <div class="cf-hero-inner">
          <div class="cf-hero-top">
            <div class="cf-brand">
              <img src="<?= $h($brandLogo) ?>" alt="" onerror="this.style.display='none'" />
              <div>
                <div class="cf-brand-title">REAV · <?= $h($brandName) ?></div>
                <div class="cf-brand-sub">Crew Deployment Dispatch</div>
              </div>
            </div>
            <span class="cf-pill">Unavailable</span>
          </div>
          <h1 class="cf-hero-title"><?= $h($stateErrorTitle) ?></h1>
        </div>
      </header>
      <section class="cf-body">
        <p style="font-size:13.5px;color:var(--cf-muted);line-height:1.58;margin:0 0 18px 0;"><?= $h($stateError) ?></p>
        <a href="index.php#pane-kiosk" class="cf-btn cf-btn-pass">
          <span>Open Staff Portal &rarr;</span>
        </a>
      </section>
    <?php else: ?>
      <?php
        $heroClass = $currentStatus === 'confirmed' ? '' : ($currentStatus === 'declined' ? ' is-declined' : ' is-pending');
      ?>
      <header class="cf-hero<?= $heroClass ?>">
        <?php if ($evCover !== ''): ?>
          <img src="<?= $h($evCover) ?>" alt="" class="cf-hero-bg" onerror="this.style.display='none'" />
        <?php endif; ?>
        <div class="cf-hero-inner">
          <div class="cf-hero-top">
            <div class="cf-brand">
              <img src="<?= $h($brandLogo) ?>" alt="" onerror="this.style.display='none'" />
              <div>
                <div class="cf-brand-title">REAV Dispatch</div>
                <div class="cf-brand-sub">Rwanda Events Operations</div>
              </div>
            </div>
            <span class="cf-pill">
              <?php if ($currentStatus === 'confirmed'): ?>
                Confirmed
              <?php elseif ($currentStatus === 'declined'): ?>
                Declined
              <?php else: ?>
                Awaiting Reply
              <?php endif; ?>
            </span>
          </div>
          <p class="cf-hero-greeting">Hello <strong><?= $h($crewName) ?></strong>,</p>
          <h1 class="cf-hero-title"><?= $h($evTitle) ?></h1>
        </div>
      </header>

      <section class="cf-body">
        <?php if ($currentStatus === 'confirmed'): ?>
          <div class="cf-response-card" id="cf-confirmed-response-card">
            <div class="cf-check-circle" aria-hidden="true">
              <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
            </div>
            <h2 class="cf-response-heading">Attendance Confirmed</h2>
            <div class="cf-reav-thankyou">Thank you for using REAV app.</div>
            <p class="cf-response-sub">
              Your deployment slot is locked in and synced live with <strong><?= $h($leadName) ?></strong> &amp; the Venue Gate Terminal.
            </p>
            <div class="cf-receipt-stamp">Verified <?= $h($respondedAtLabel) ?></div>
          </div>
        <?php elseif ($currentStatus === 'declined'): ?>
          <div class="cf-response-card is-declined">
            <div class="cf-check-circle is-declined" aria-hidden="true">
              <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
            </div>
            <h2 class="cf-response-heading">Response Recorded</h2>
            <div class="cf-reav-thankyou">Thank you for using REAV app.</div>
            <p class="cf-response-sub">
              <?= $h($leadName) ?> has been notified<?= $declineReasonVal !== '' ? ' ("' . $h($declineReasonVal) . '")' : '' ?>. If your availability changes, you can confirm below anytime.
            </p>
          </div>
        <?php endif; ?>

        <div class="cf-grid">
          <div class="cf-detail is-full">
            <div class="cf-detail-label">
              <img src="assets/map-pin-13.svg" alt="" />
              <span>Venue / Location</span>
            </div>
            <div class="cf-detail-val"><?= $h($evLocation ?: 'Kigali Event Venue') ?></div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">
              <img src="assets/calendar-days-15.svg" alt="" />
              <span>Event Date(s)</span>
            </div>
            <div class="cf-detail-val"><?= $h($dateRangeLabel) ?></div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">
              <img src="assets/metric-clock-3.svg" alt="" />
              <span>Call Time</span>
            </div>
            <div class="cf-detail-val"><?= $h($callTime) ?> CAT</div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">
              <img src="assets/sliders-horizontal-13.svg" alt="" />
              <span>Department</span>
            </div>
            <div class="cf-detail-val"><?= $h($branchDept) ?></div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">
              <img src="assets/metric-users.svg" alt="" />
              <span><?= $h($leadLabel) ?></span>
            </div>
            <div class="cf-detail-val"><?= $h($leadName) ?></div>
          </div>
        </div>

        <?php if ($briefNotes !== ''): ?>
          <div class="cf-brief">
            <strong>Production Brief:</strong> <?= $h($briefNotes) ?>
          </div>
        <?php endif; ?>

        <div class="cf-actions">
          <?php if ($currentStatus !== 'confirmed'): ?>
            <form method="post" action="confirm.php" style="margin:0;">
              <input type="hidden" name="t" value="<?= $h($token) ?>" />
              <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>" />
              <input type="hidden" name="decision" value="confirmed" />
              <button type="submit" class="cf-btn cf-btn-confirm">
                <img src="assets/circle-check-13.svg" alt="" style="filter:brightness(0) invert(1);" />
                <span>Confirm My Attendance</span>
              </button>
            </form>
          <?php else: ?>
            <a href="index.php#pane-kiosk" class="cf-btn cf-btn-pass">
              <img src="assets/id-card.svg" alt="" style="filter:brightness(0) invert(1);" />
              <span>Open My Pass QR &amp; Workspace &rarr;</span>
            </a>
            <a href="<?= $h($waReceiptUrl) ?>" target="_blank" rel="noopener" class="cf-btn cf-btn-wa">
              <img src="assets/message-circle.svg" alt="" />
              <span>Send WhatsApp Confirmation to <?= $h($leadName) ?></span>
            </a>
          <?php endif; ?>

          <?php if ($currentStatus !== 'declined'): ?>
            <button type="button" class="cf-btn cf-btn-decline" id="cf-toggle-decline-btn">
              <span>Unable to Attend (Decline)</span>
            </button>
            <div class="cf-decline-box" id="cf-decline-box">
              <form method="post" action="confirm.php" style="margin:0;">
                <input type="hidden" name="t" value="<?= $h($token) ?>" />
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>" />
                <input type="hidden" name="decision" value="declined" />
                <label for="cf-decline-reason" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px;">Reason for declining (helps your lead assign cover):</label>
                <textarea id="cf-decline-reason" name="decline_reason" class="cf-textarea" maxlength="240" placeholder="e.g. Scheduling conflict, medical leave, assigned to another venue..." required></textarea>
                <button type="submit" class="cf-btn cf-btn-decline" style="background:#830000;color:#fff;border-color:#830000;">Submit Decline</button>
              </form>
            </div>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>

    <footer class="cf-footer">
      <img src="assets/lock.svg" alt="" />
      <span>Secured REAV Dispatch Link · Rwanda Events Operations</span>
    </footer>
  </main>

  <script>
    (function () {
      var btn = document.getElementById('cf-toggle-decline-btn');
      var box = document.getElementById('cf-decline-box');
      if (btn && box) {
        btn.addEventListener('click', function () {
          var open = box.classList.toggle('is-open');
          if (open) {
            var ta = document.getElementById('cf-decline-reason');
            if (ta) ta.focus();
          }
        });
      }
      <?php if ($justSubmittedDecision === 'confirmed'): ?>
      try {
        if (navigator.vibrate) navigator.vibrate([40, 30, 70]);
      } catch (e) {}
      <?php endif; ?>
    })();
  </script>
</body>
</html>
