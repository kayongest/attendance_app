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
$brandName = trim((string) ($branding['brand_name'] ?? 'aBility'));
$brandLogo = trim((string) ($branding['logo_url'] ?? 'assets/ability-logo.png'));
$brandPrimary = trim((string) ($branding['primary_color'] ?? '#4f46e5'));

$token = trim((string) ($_POST['t'] ?? $_GET['t'] ?? ''));
$isJsonReq = (
    str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
    || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
);

$stateError = '';
$stateErrorTitle = 'Link Invalid or Expired';
$flashSuccess = '';
$eventRow = null;
$userRow = null;
$asgRow = null;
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

            $flashSuccess = $decision === 'confirmed'
                ? 'Deployment confirmed! Your Tech Lead & Gate Controllers have been updated.'
                : 'Your decline has been recorded and your lead has been notified.';

            if ($isJsonReq) {
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => true,
                    'event_id' => $eventId,
                    'user_id' => $userId,
                    'confirmation_status' => $decision,
                    'dispatch_status' => $newDispatchStatus,
                    'message' => $flashSuccess,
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
$startDate = trim((string) ($eventRow['start_date'] ?: ($eventRow['date'] ?? '')));
$endDate = trim((string) ($eventRow['end_date'] ?: $startDate));
$dateRangeLabel = ($startDate && $endDate && $endDate !== $startDate) ? "{$startDate} → {$endDate}" : ($startDate ?: 'TBD');
$callTime = substr(trim((string) ($eventRow['call_time'] ?? '08:00')), 0, 5);
$branchDept = trim((string) ($asgRow['branch_dept'] ?? 'Technical'));
$isSupport = (strcasecmp($branchDept, 'Support Staff') === 0);
$leadLabel = $isSupport ? 'Security Manager' : 'Technical Lead';
$leadName = trim((string) ($isSupport ? ($eventRow['security_manager'] ?? 'Security Manager') : ($eventRow['tech_lead'] ?? 'Technical Lead')));
$crewName = trim((string) (($userRow['full_name'] ?? '') ?: ($userRow['username'] ?? 'Crew Member')));
$currentStatus = strtolower(trim((string) ($asgRow['confirmation_status'] ?? 'pending')));
$declineReasonVal = trim((string) ($asgRow['decline_reason'] ?? ''));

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
  <title>Confirm Deployment · <?= $h($brandName) ?></title>
  <?php if (function_exists('renderBrandingHeadHtml')) { echo renderBrandingHeadHtml($pdo); } ?>
  <style>
    :root {
      --cf-bg: #f1f5f9;
      --cf-card: #ffffff;
      --cf-text: #0f172a;
      --cf-muted: #64748b;
      --cf-border: #e2e8f0;
      --cf-subtle: #f8fafc;
      --cf-primary: <?= $h($brandPrimary ?: '#4f46e5') ?>;
      --cf-green: #2A835F;
      --cf-amber: #BE6C11;
      --cf-red: #b91c1c;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --cf-bg: #0b1120;
        --cf-card: #111827;
        --cf-text: #f8fafc;
        --cf-muted: #94a3b8;
        --cf-border: #1e293b;
        --cf-subtle: #1e293b;
      }
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: var(--brand-font-family, system-ui, -apple-system, Segoe UI, Roboto, sans-serif);
      background: var(--cf-bg);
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
      border-radius: 18px;
      box-shadow: 0 18px 40px rgba(15, 23, 42, 0.12);
      overflow: hidden;
    }
    .cf-header {
      padding: 18px 20px;
      background: linear-gradient(135deg, #2A835F 0%, #1e5b43 100%);
      color: #ffffff;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
    }
    .cf-header.is-error {
      background: linear-gradient(135deg, #830000 0%, #581c1c 100%);
    }
    .cf-header.is-declined {
      background: linear-gradient(135deg, #BE6C11 0%, #92400e 100%);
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
      border-radius: 8px;
      background: rgba(255, 255, 255, 0.95);
      padding: 3px;
    }
    .cf-brand-title {
      font-size: 14px;
      font-weight: 800;
      letter-spacing: 0.01em;
    }
    .cf-brand-sub {
      font-size: 11px;
      opacity: 0.88;
    }
    .cf-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 4px 10px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 800;
      background: rgba(255, 255, 255, 0.2);
      color: #ffffff;
      white-space: nowrap;
    }
    .cf-body {
      padding: 20px;
    }
    .cf-greeting {
      font-size: 13px;
      color: var(--cf-muted);
      margin: 0 0 4px 0;
    }
    .cf-event-title {
      font-size: 21px;
      font-weight: 800;
      margin: 0 0 14px 0;
      line-height: 1.25;
    }
    .cf-flash {
      padding: 12px 14px;
      border-radius: 12px;
      margin-bottom: 14px;
      font-size: 13px;
      font-weight: 600;
      line-height: 1.45;
    }
    .cf-flash.is-ok {
      background: rgba(42, 131, 95, 0.14);
      border: 1px solid rgba(42, 131, 95, 0.35);
      color: #166534;
    }
    .cf-flash.is-warn {
      background: rgba(190, 108, 17, 0.14);
      border: 1px solid rgba(190, 108, 17, 0.35);
      color: #92400e;
    }
    @media (prefers-color-scheme: dark) {
      .cf-flash.is-ok { color: #86efac; }
      .cf-flash.is-warn { color: #fcd34d; }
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
      border-radius: 11px;
      padding: 10px 12px;
    }
    .cf-detail.is-full {
      grid-column: 1 / -1;
    }
    .cf-detail-label {
      font-size: 10.5px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: var(--cf-muted);
      margin-bottom: 3px;
    }
    .cf-detail-val {
      font-size: 13.5px;
      font-weight: 700;
      color: var(--cf-text);
      word-break: break-word;
    }
    .cf-brief {
      background: rgba(79, 70, 229, 0.07);
      border: 1px solid rgba(79, 70, 229, 0.22);
      border-radius: 11px;
      padding: 11px 13px;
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
      min-height: 46px;
      border-radius: 12px;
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
    .cf-btn-confirm {
      background: var(--cf-green);
      color: #ffffff;
      box-shadow: 0 6px 16px rgba(42, 131, 95, 0.28);
    }
    .cf-btn-confirm:hover { filter: brightness(1.06); }
    .cf-btn-pass {
      background: var(--cf-primary);
      color: #ffffff;
      box-shadow: 0 6px 16px rgba(79, 70, 229, 0.24);
    }
    .cf-btn-decline {
      background: transparent;
      border-color: var(--cf-border);
      color: var(--cf-red);
      font-size: 13px;
      min-height: 40px;
    }
    .cf-btn-decline:hover {
      background: rgba(185, 28, 28, 0.08);
      border-color: rgba(185, 28, 28, 0.35);
    }
    .cf-decline-box {
      display: none;
      margin-top: 8px;
      padding: 12px;
      border-radius: 12px;
      border: 1px solid rgba(185, 28, 28, 0.3);
      background: rgba(185, 28, 28, 0.05);
    }
    .cf-decline-box.is-open { display: block; }
    .cf-textarea {
      width: 100%;
      min-height: 70px;
      padding: 10px;
      border-radius: 9px;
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
    }
  </style>
</head>
<body>
  <main class="cf-shell">
    <?php if ($stateError !== ''): ?>
      <header class="cf-header is-error">
        <div class="cf-brand">
          <img src="<?= $h($brandLogo) ?>" alt="" onerror="this.style.display='none'" />
          <div>
            <div class="cf-brand-title"><?= $h($brandName) ?></div>
            <div class="cf-brand-sub">Crew Deployment Dispatch</div>
          </div>
        </div>
        <span class="cf-pill">Unavailable</span>
      </header>
      <section class="cf-body">
        <h1 class="cf-event-title" style="font-size:19px;"><?= $h($stateErrorTitle) ?></h1>
        <p style="font-size:13.5px;color:var(--cf-muted);line-height:1.55;margin:0 0 18px 0;"><?= $h($stateError) ?></p>
        <a href="index.php#pane-kiosk" class="cf-btn cf-btn-pass">Open Staff Portal &rarr;</a>
      </section>
    <?php else: ?>
      <header class="cf-header<?= $currentStatus === 'declined' ? ' is-declined' : '' ?>">
        <div class="cf-brand">
          <img src="<?= $h($brandLogo) ?>" alt="" onerror="this.style.display='none'" />
          <div>
            <div class="cf-brand-title"><?= $h($brandName) ?></div>
            <div class="cf-brand-sub">1-Tap Crew Dispatch Confirmation</div>
          </div>
        </div>
        <span class="cf-pill">
          <?php if ($currentStatus === 'confirmed'): ?>
            &#10003; Confirmed
          <?php elseif ($currentStatus === 'declined'): ?>
            &#10005; Declined
          <?php else: ?>
            &#9203; Pending
          <?php endif; ?>
        </span>
      </header>

      <section class="cf-body">
        <p class="cf-greeting">Hello <strong><?= $h($crewName) ?></strong>,</p>
        <h1 class="cf-event-title"><?= $h($evTitle) ?></h1>

        <?php if ($flashSuccess !== ''): ?>
          <div class="cf-flash <?= $currentStatus === 'confirmed' ? 'is-ok' : 'is-warn' ?>">
            <?= $h($flashSuccess) ?>
          </div>
        <?php elseif ($currentStatus === 'confirmed'): ?>
          <div class="cf-flash is-ok">
            &#10003; Your deployment slot is confirmed. Present your Staff ID / QR Pass at the venue gate on arrival.
          </div>
        <?php elseif ($currentStatus === 'declined'): ?>
          <div class="cf-flash is-warn">
            You previously declined this slot<?= $declineReasonVal !== '' ? ' ("' . $h($declineReasonVal) . '")' : '' ?>. If your availability changed, you can still confirm below.
          </div>
        <?php endif; ?>

        <div class="cf-grid">
          <div class="cf-detail is-full">
            <div class="cf-detail-label">Venue / Location</div>
            <div class="cf-detail-val"><?= $h($evLocation ?: 'Kigali Event Venue') ?></div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">Event Date(s)</div>
            <div class="cf-detail-val"><?= $h($dateRangeLabel) ?></div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">Call Time</div>
            <div class="cf-detail-val"><?= $h($callTime) ?> CAT</div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label">Assigned Department</div>
            <div class="cf-detail-val"><?= $h($branchDept) ?></div>
          </div>
          <div class="cf-detail">
            <div class="cf-detail-label"><?= $h($leadLabel) ?></div>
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
              <button type="submit" class="cf-btn cf-btn-confirm">&#10003; Confirm My Deployment</button>
            </form>
          <?php else: ?>
            <a href="index.php#pane-kiosk" class="cf-btn cf-btn-pass">Open My Pass QR &amp; Workspace &rarr;</a>
          <?php endif; ?>

          <?php if ($currentStatus !== 'declined'): ?>
            <button type="button" class="cf-btn cf-btn-decline" id="cf-toggle-decline-btn">
              &#10005; Unable to Attend (Decline)
            </button>
            <div class="cf-decline-box" id="cf-decline-box">
              <form method="post" action="confirm.php" style="margin:0;">
                <input type="hidden" name="t" value="<?= $h($token) ?>" />
                <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>" />
                <input type="hidden" name="decision" value="declined" />
                <label for="cf-decline-reason" style="display:block;font-size:12px;font-weight:700;margin-bottom:6px;">Reason for declining (helps your lead assign cover):</label>
                <textarea id="cf-decline-reason" name="decline_reason" class="cf-textarea" maxlength="240" placeholder="e.g. Scheduling conflict, medical leave, assigned to another venue..." required></textarea>
                <button type="submit" class="cf-btn cf-btn-decline" style="background:#b91c1c;color:#fff;border-color:#b91c1c;">Submit Decline</button>
              </form>
            </div>
          <?php endif; ?>
        </div>
      </section>
    <?php endif; ?>

    <footer class="cf-footer">
      Secured signed dispatch link · <?= $h($brandName) ?> Gate &amp; Crew Operations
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
    })();
  </script>
</body>
</html>
