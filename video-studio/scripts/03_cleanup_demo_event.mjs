import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const STUDIO_ROOT = path.resolve(__dirname, '..');

const BASE_URL = 'http://localhost/attendance_app';
const DEMO_META_PATH = path.join(STUDIO_ROOT, 'config', 'demo_state.json');
const STORYBOARD_PATH = path.join(STUDIO_ROOT, 'config', 'storyboard.json');

async function main() {
  const storyboard = JSON.parse(fs.readFileSync(STORYBOARD_PATH, 'utf8'));
  const demoTitle = storyboard.demoEvent.title;

  const loginPage = await fetch(`${BASE_URL}/login.php`);
  const html = await loginPage.text();
  let cookie = (loginPage.headers.getSetCookie?.() || []).map((c) => c.split(';')[0]).join('; ');
  const csrf = (html.match(/<meta name="csrf-token" content="([^"]+)"/) || [])[1] || '';

  const loginRes = await fetch(`${BASE_URL}/api.php?action=login`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Cookie: cookie, 'X-CSRF-Token': csrf },
    body: JSON.stringify({ username: 'sys_admin', password: 'admin123' }),
  });
  const newCookies = loginRes.headers.getSetCookie?.() || [];
  if (newCookies.length) cookie = newCookies.map((c) => c.split(';')[0]).join('; ');
  const loginJson = await loginRes.json();
  if (!loginJson?.ok) throw new Error('Admin login failed during cleanup');

  const idxPage = await fetch(`${BASE_URL}/index.php`, { headers: { Cookie: cookie } });
  const idxHtml = await idxPage.text();
  const appCsrf = (idxHtml.match(/<meta name="csrf-token" content="([^"]+)"/) || [])[1] || csrf;

  // Delete demo event + its attendance logs
  const boot = await (await fetch(`${BASE_URL}/api.php?action=bootstrap`, { headers: { Cookie: cookie } })).json();
  const events = boot?.checkpoints?.event_venues || boot?.events || [];
  const metaEventId = fs.existsSync(DEMO_META_PATH)
    ? JSON.parse(fs.readFileSync(DEMO_META_PATH, 'utf8')).eventId
    : '';

  let deletedEvents = 0;
  for (const ev of events) {
    const eid = String(ev.raw_id || ev.id || '');
    const title = String(ev.title || ev.name || '').trim();
    if ((metaEventId && eid === String(metaEventId)) || title === demoTitle) {
      const delRes = await fetch(`${BASE_URL}/api.php?action=delete_event`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Cookie: cookie, 'X-CSRF-Token': appCsrf },
        body: JSON.stringify({ action: 'delete_event', event_id: eid }),
      });
      const delJson = await delRes.json();
      console.log(`Deleted demo event ${eid} ("${title}"): ok=${delJson?.ok}`);
      deletedEvents++;
    }
  }

  // Delete attendance logs generated for the showcase event or demo scan
  const logs = boot?.attendanceLogs || boot?.logs || [];
  let deletedLogs = 0;
  for (const log of logs) {
    const cpName = String(log.checkpoint_name || log.location || '');
    const badge = String(log.badge_code || '');
    const ts = String(log.timestamp || log.created_at || '');
    const isDemoEventLog = cpName.includes(demoTitle) || (metaEventId && String(log.checkpoint_id) === String(metaEventId));
    const isDemoScanLog = ts.includes('2026-12-04') && badge.includes('0006');
    if (isDemoEventLog || isDemoScanLog) {
      await fetch(`${BASE_URL}/api.php?action=delete_attendance_log`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Cookie: cookie, 'X-CSRF-Token': appCsrf },
        body: JSON.stringify({ action: 'delete_attendance_log', log_id: log.id }),
      }).catch(() => {});
      deletedLogs++;
    }
  }

  if (fs.existsSync(DEMO_META_PATH)) fs.unlinkSync(DEMO_META_PATH);
  console.log(`Cleanup complete: ${deletedEvents} demo event(s) removed, ${deletedLogs} demo log(s) removed.`);
}

main().catch((err) => {
  console.error('Cleanup failed:', err);
  process.exit(1);
});
