import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const STUDIO_ROOT = path.resolve(__dirname, '..');
const APP_ROOT = path.resolve(STUDIO_ROOT, '..');

const BASE_URL = 'http://localhost/attendance_app';
const STORYBOARD_PATH = path.join(STUDIO_ROOT, 'config', 'storyboard.json');
const DEMO_META_PATH = path.join(STUDIO_ROOT, 'config', 'demo_state.json');
const CLIPS_MANIFEST_PATH = path.join(STUDIO_ROOT, 'config', 'clips_manifest.json');
const RAW_DIR = path.join(STUDIO_ROOT, 'public', 'clips', 'raw');
const CLIPS_DIR = path.join(STUDIO_ROOT, 'public', 'clips');
const clipDurations = {};
const FFMPEG_EXE = path.join(
  STUDIO_ROOT,
  'node_modules',
  '@remotion',
  'compositor-win32-x64-msvc',
  'ffmpeg.exe'
);
const FFPROBE_EXE = path.join(
  STUDIO_ROOT,
  'node_modules',
  '@remotion',
  'compositor-win32-x64-msvc',
  'ffprobe.exe'
);

const CHROME_CANDIDATES = [
  'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
  'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
];

function findBrowserExecutable() {
  for (const p of CHROME_CANDIDATES) {
    if (fs.existsSync(p)) return p;
  }
  return undefined;
}

const PRESENTER_INIT_SCRIPT = `
(() => {
  try {
    localStorage.setItem('ability_theme', 'light');
    document.cookie = 'ability_theme=light; path=/; max-age=31536000';
  } catch (e) {}

  // Enforce clean RE_locate brand wordmark during video recording without touching DB
  function applyVideoBrandName() {
    document.querySelectorAll('.brand-name, #breadcrumb-workspace').forEach((el) => {
      const txt = (el.textContent || '').trim();
      if (!txt || /^re_locate$/i.test(txt) || /^ability/i.test(txt)) {
        if (el.textContent !== 'RE_locate') el.textContent = 'RE_locate';
      }
    });
    document.documentElement.setAttribute('data-theme', 'light');
  }

  function installVirtualCursor() {
    if (document.getElementById('vs-cursor-root')) return;
    const style = document.createElement('style');
    style.id = 'vs-cursor-style';
    style.textContent = \`
      #vs-cursor-root {
        position: fixed;
        top: 0; left: 0;
        width: 0; height: 0;
        z-index: 2147483647;
        pointer-events: none;
      }
      #vs-cursor-pointer {
        position: fixed;
        top: 0; left: 0;
        width: 28px; height: 28px;
        transform: translate3d(-100px, -100px, 0);
        filter: drop-shadow(0 4px 10px rgba(15, 23, 42, 0.35));
        transition: opacity 0.2s ease;
        will-change: transform;
      }
      .vs-click-ripple {
        position: fixed;
        width: 44px; height: 44px;
        margin-left: -22px; margin-top: -22px;
        border-radius: 999px;
        border: 3px solid #6366f1;
        background: rgba(99, 102, 241, 0.16);
        pointer-events: none;
        animation: vsRippleOut 0.55s cubic-bezier(0.22, 1, 0.36, 1) forwards;
      }
      @keyframes vsRippleOut {
        0%   { transform: scale(0.35); opacity: 0.95; }
        100% { transform: scale(1.65); opacity: 0; }
      }
    \`;
    document.head.appendChild(style);

    const root = document.createElement('div');
    root.id = 'vs-cursor-root';
    root.innerHTML = \`
      <svg id="vs-cursor-pointer" viewBox="0 0 28 28" fill="none" xmlns="http://www.w3.org/2000/svg">
        <path d="M4.5 3.5L11.5 23.5L15 15.5L23 12L4.5 3.5Z" fill="#0f172a" stroke="#ffffff" stroke-width="2.2" stroke-linejoin="round"/>
      </svg>
    \`;
    document.body.appendChild(root);

    window.__vsCursor = {
      x: 960,
      y: 540,
      setPos(x, y) {
        this.x = x;
        this.y = y;
        const ptr = document.getElementById('vs-cursor-pointer');
        if (ptr) ptr.style.transform = \`translate3d(\${x}px, \${y}px, 0)\`;
      },
      ripple(x, y) {
        const el = document.createElement('div');
        el.className = 'vs-click-ripple';
        el.style.left = x + 'px';
        el.style.top = y + 'px';
        root.appendChild(el);
        setTimeout(() => el.remove(), 620);
      },
    };
  }

  document.addEventListener('DOMContentLoaded', () => {
    applyVideoBrandName();
    installVirtualCursor();
    const mo = new MutationObserver(() => {
      applyVideoBrandName();
      if (!document.getElementById('vs-cursor-root')) installVirtualCursor();
    });
    mo.observe(document.documentElement, { childList: true, subtree: true });
  });
})();
`;

async function sleep(ms) {
  return new Promise((r) => setTimeout(r, ms));
}

async function moveCursorTo(page, targetX, targetY, durationMs = 420) {
  await page.evaluate(
    async ({ tx, ty, dur }) => {
      if (!window.__vsCursor) return;
      const sx = window.__vsCursor.x;
      const sy = window.__vsCursor.y;
      const steps = Math.max(12, Math.round(dur / 16));
      for (let i = 1; i <= steps; i++) {
        const t = i / steps;
        const ease = t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
        const nx = sx + (tx - sx) * ease;
        const ny = sy + (ty - sy) * ease;
        window.__vsCursor.setPos(nx, ny);
        await new Promise((r) => requestAnimationFrame(r));
      }
    },
    { tx: targetX, ty: targetY, dur: durationMs }
  );
}

async function smoothClick(page, selector, { durationMs = 420, pauseBefore = 120, pauseAfter = 260, force = false } = {}) {
  const loc = typeof selector === 'string' ? page.locator(selector).first() : selector;
  await loc.waitFor({ state: 'visible', timeout: 12000 });
  await loc.scrollIntoViewIfNeeded();
  await sleep(100);
  const box = await loc.boundingBox();
  if (box) {
    const cx = box.x + box.width / 2;
    const cy = box.y + box.height / 2;
    await moveCursorTo(page, cx, cy, durationMs);
    await sleep(pauseBefore);
    await page.evaluate(({ x, y }) => window.__vsCursor?.ripple(x, y), { x: cx, y: cy });
  }
  await loc.click({ force });
  await sleep(pauseAfter);
}

async function smoothType(page, selector, text, { delay = 28, durationMs = 360 } = {}) {
  await smoothClick(page, selector, { durationMs, pauseBefore: 80, pauseAfter: 100 });
  const loc = typeof selector === 'string' ? page.locator(selector).first() : selector;
  await loc.fill('');
  await loc.type(text, { delay });
  await sleep(160);
}

async function smoothSelect(page, selector, valueOrLabel, { byLabel = false, durationMs = 360 } = {}) {
  const loc = page.locator(selector).first();
  await loc.waitFor({ state: 'visible', timeout: 12000 });
  await loc.scrollIntoViewIfNeeded();
  const box = await loc.boundingBox();
  if (box) {
    await moveCursorTo(page, box.x + box.width / 2, box.y + box.height / 2, durationMs);
    await page.evaluate(({ x, y }) => window.__vsCursor?.ripple(x, y), {
      x: box.x + box.width / 2,
      y: box.y + box.height / 2,
    });
  }
  if (byLabel) {
    await loc.selectOption({ label: valueOrLabel });
  } else {
    await loc.selectOption(valueOrLabel);
  }
  await sleep(240);
}

async function createAuthedStorageState(browser, targetUserId = null) {
  const ctx = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
  const page = await ctx.newPage();
  await page.goto(`${BASE_URL}/login.php`, { waitUntil: 'domcontentloaded' });

  const csrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
  const loginRes = await page.evaluate(
    async ({ csrfToken }) => {
      const r = await fetch('api.php?action=login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ username: 'sys_admin', password: 'admin123' }),
      });
      return r.json();
    },
    { csrfToken: csrf }
  );
  if (!loginRes?.ok) {
    throw new Error(`Admin login failed: ${JSON.stringify(loginRes)}`);
  }

  // Load index.php briefly to get refreshed post-login CSRF token
  await page.goto(`${BASE_URL}/index.php`, { waitUntil: 'domcontentloaded' });
  const appCsrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');

  if (targetUserId && Number(targetUserId) !== 1) {
    const swRes = await page.evaluate(
      async ({ uid, csrfToken }) => {
        const r = await fetch('api.php?action=switch_user', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
          body: JSON.stringify({ action: 'switch_user', user_id: Number(uid) }),
        });
        return r.json();
      },
      { uid: targetUserId, csrfToken: appCsrf }
    );
    if (!swRes?.ok) {
      throw new Error(`switch_user(${targetUserId}) failed: ${JSON.stringify(swRes)}`);
    }
  }

  await page.evaluate(() => {
    localStorage.setItem('ability_theme', 'light');
    document.cookie = 'ability_theme=light; path=/; max-age=31536000';
  });

  const storageState = await ctx.storageState();
  await ctx.close();
  return storageState;
}

async function apiAsUser(browser, targetUserId, action, payload = {}) {
  const storageState = await createAuthedStorageState(browser, targetUserId);
  const ctx = await browser.newContext({ storageState });
  const page = await ctx.newPage();
  await page.goto(`${BASE_URL}/index.php`, { waitUntil: 'domcontentloaded' });
  const csrf = await page.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
  const res = await page.evaluate(
    async ({ act, body, csrfToken }) => {
      const r = await fetch(`api.php?action=${encodeURIComponent(act)}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify({ action: act, ...body }),
      });
      return r.json();
    },
    { act: action, body: payload, csrfToken: csrf }
  );
  await ctx.close();
  return res;
}

function transcodeClip(rawWebmPath, outMp4Path, trimStartSec = 0.65) {
  execFileSync(
    FFMPEG_EXE,
    [
      '-y',
      '-ss', String(trimStartSec),
      '-i', rawWebmPath,
      '-r', '30',
      '-c:v', 'libx264',
      '-preset', 'medium',
      '-crf', '16',
      '-pix_fmt', 'yuv420p',
      '-an',
      '-movflags', '+faststart',
      outMp4Path,
    ],
    { stdio: 'ignore' }
  );
  const dur = execFileSync(
    FFPROBE_EXE,
    ['-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', outMp4Path],
    { encoding: 'utf8' }
  ).trim();
  return Number.parseFloat(dur);
}

async function recordScene(browser, sceneId, targetUserId, trimStartSec, runFn, { routeSetup } = {}) {
  console.log(`\n[Capture] Recording ${sceneId} (userId=${targetUserId || 1})...`);
  const storageState = await createAuthedStorageState(browser, targetUserId);
  const ctx = await browser.newContext({
    storageState,
    viewport: { width: 1920, height: 1080 },
    deviceScaleFactor: 1,
    recordVideo: {
      dir: RAW_DIR,
      size: { width: 1920, height: 1080 },
    },
  });
  await ctx.addInitScript(PRESENTER_INIT_SCRIPT);
  const page = await ctx.newPage();
  if (typeof routeSetup === 'function') {
    await routeSetup(page);
  }

  // Keep page crisp & silence alert/confirm dialogs if any
  page.on('dialog', (d) => d.accept().catch(() => {}));

  await page.goto(`${BASE_URL}/index.php`, { waitUntil: 'networkidle' });
  await sleep(600);

  let result;
  try {
    result = await runFn(page);
  } finally {
    await page.unrouteAll({ behavior: 'ignoreErrors' }).catch(() => {});
    const video = page.video();
    await ctx.close();
    if (video) {
      const rawPath = await video.path();
      const outPath = path.join(CLIPS_DIR, `${sceneId}.mp4`);
      const dur = transcodeClip(rawPath, outPath, trimStartSec);
      clipDurations[sceneId] = { durationSec: Number(dur.toFixed(3)), file: `clips/${sceneId}.mp4` };
      console.log(`  -> Saved public/clips/${sceneId}.mp4 (${dur.toFixed(2)}s)`);
    }
  }
  return result;
}

function getDynamicCallTime() {
  // Set call time 45 minutes ahead of local clock (capped at 23:30) so live gate scan scores ON TIME
  const d = new Date(Date.now() + 45 * 60 * 1000);
  const hh = Math.min(23, d.getHours());
  const mm = hh === 23 && d.getMinutes() > 30 ? 30 : d.getMinutes();
  return `${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}`;
}

function getTodayIso() {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

async function main() {
  fs.mkdirSync(RAW_DIR, { recursive: true });
  fs.mkdirSync(CLIPS_DIR, { recursive: true });

  const storyboard = JSON.parse(fs.readFileSync(STORYBOARD_PATH, 'utf8'));
  const demo = storyboard.demoEvent;
  const executablePath = findBrowserExecutable();
  console.log(`Launching Chromium via ${executablePath || 'Playwright bundled'}...`);

  const browser = await chromium.launch({
    headless: true,
    executablePath,
    args: ['--disable-gpu-sandbox', '--no-sandbox', '--disable-dev-shm-usage'],
  });

  // Key persona user IDs verified from live ability_db
  const USERS = {
    admin: 1,         // System Administrator
    pm: 125,          // Lookman Gatera (Project Manager)
    techLead: 17,     // Musirikare Leonce (Technical Lead)
    secMgr: 126,      // Emmanuel Musafiri (Security Manager)
    techVideo: 6,     // Patrick NYIRIMBIBI (REW-BADGE-0006, Video, has photo)
    techRigging: 9,   // Eric Havugimana (Rigging, has photo)
    techLighting: 11, // Solomon Gakiza (Lighting, has photo)
    techAudio: 19,    // Mugabo Hubert (Audio, has photo)
    support1: 18,     // Enock Niyokwizera (Support Staff, has photo)
    support2: 25,     // Faustin Ayishakiye (Support Staff, has photo)
    gateCtrl: 3,      // Niyonase Prince (Stock Controller, has photo)
  };

  const resumeArg = process.argv.find((a) => a.startsWith('--resume')) || '';
  const resumeFromScene3 = resumeArg === '--resume-scene3' && fs.existsSync(DEMO_META_PATH);
  const resumeFromScene4 = resumeArg === '--resume' && fs.existsSync(DEMO_META_PATH);
  const resumeFromScene5 = resumeArg === '--resume-scene5' && fs.existsSync(DEMO_META_PATH);
  let createdEventId = '';
  const todayIso = getTodayIso();
  const dynamicCallTime = getDynamicCallTime();
  console.log(`Showcase Event: "${demo.title}" | Date: ${todayIso} | Live Call-Time: ${dynamicCallTime} | Resume=${resumeArg || 'none'}`);

  try {
    const bootPre = await apiAsUser(browser, USERS.admin, 'bootstrap', {});
    const warehouses = bootPre?.checkpoints?.stock_warehouses || [];
    const firstWh = warehouses[0] || {};
    const activeWarehousePin = String(firstWh.terminal_pin || '1234').trim() || '1234';
    console.log(`Resolved active warehouse checkpoint: ${firstWh.name || 'default'} (PIN len=${activeWarehousePin.length})`);

    if (!resumeFromScene3 && !resumeFromScene4 && !resumeFromScene5) {
      // Pre-clean any leftover showcase event from an earlier capture run
      const existingDemoEvents = (bootPre?.checkpoints?.event_venues || bootPre?.events || []).filter(
        (ev) => String(ev.title || ev.name || '').trim() === demo.title
      );
      for (const oldEv of existingDemoEvents) {
        const oldId = String(oldEv.raw_id || oldEv.id || '');
        if (oldId) {
          console.log(`Cleaning prior demo event ${oldId}...`);
          await apiAsUser(browser, USERS.admin, 'delete_event', { event_id: oldId });
        }
      }

      // =========================================================================
      // SCENE 1: Executive Hook — Live Gate Dashboard Overview
      // =========================================================================
      await recordScene(browser, 'scene1_hook', USERS.admin, 0.7, async (page) => {
        await sleep(900);
        await moveCursorTo(page, 480, 240, 700);
        await sleep(1100);
        await moveCursorTo(page, 940, 240, 750);
        await sleep(1100);
        await moveCursorTo(page, 1460, 240, 750);
        await sleep(1100);
        await moveCursorTo(page, 1460, 560, 900);
        await sleep(1600);
        await moveCursorTo(page, 760, 560, 900);
        await sleep(1800);
      });

      // =========================================================================
      // SCENE 2: Tier 1 Command — Project Manager Creates Event & Launches Fork-Join
      // =========================================================================
      await recordScene(browser, 'scene2_tier1_brief', USERS.pm, 0.7, async (page) => {
        await smoothClick(page, '#nav-create-event-btn', { durationMs: 420, pauseAfter: 450 });
        await smoothType(page, '#ce-title', demo.title, { delay: 24, durationMs: 320 });
        await page.fill('#ce-start-date', todayIso);
        await page.fill('#ce-end-date', todayIso);
        await smoothType(page, '#ce-location', demo.location, { delay: 22, durationMs: 300 });

        const tlVal = await page.evaluate(() => {
          const sel = document.getElementById('ce-techlead');
          if (!sel) return '';
          const opt = Array.from(sel.options).find((o) => /leonce|musirikare/i.test(o.textContent || o.value));
          return opt ? opt.value : (sel.options[1]?.value || '');
        });
        if (tlVal) {
          await smoothSelect(page, '#ce-techlead', tlVal, { durationMs: 320 });
        }

        const smVal = await page.evaluate(() => {
          const sel = document.getElementById('ce-security-manager');
          if (!sel) return '';
          const opt = Array.from(sel.options).find((o) => /emmanuel|musafiri/i.test(o.textContent || o.value));
          return opt ? opt.value : (sel.options[1]?.value || '');
        });
        if (smVal) {
          await smoothSelect(page, '#ce-security-manager', smVal, { durationMs: 320 });
        }
        await smoothType(page, '#ce-support-count', String(demo.supportCount), { delay: 40, durationMs: 260 });
        await smoothType(page, '#ce-support-notes', demo.supportNotes, { delay: 14, durationMs: 260 });

        await page.fill('#ce-calltime', dynamicCallTime);
        const coverPath = path.join(APP_ROOT, 'assets', 'event-venue.png');
        if (fs.existsSync(coverPath)) {
          await page.setInputFiles('#ce-modal-image', coverPath);
          await sleep(350);
        }

        await smoothClick(page, '#ce-submit-btn', { durationMs: 360, pauseAfter: 1200 });
        await smoothClick(page, '#nav-dispatch-flow-btn', { durationMs: 420, pauseAfter: 700 });

        const evOptVal = await page.evaluate((title) => {
          const sel = document.getElementById('dispatch-page-event-select');
          if (!sel) return '';
          const opt = Array.from(sel.options).find((o) => (o.textContent || '').includes(title));
          return opt ? opt.value : '';
        }, demo.title);
        if (evOptVal) {
          createdEventId = evOptVal;
          await page.selectOption('#dispatch-page-event-select', evOptVal);
          await sleep(500);
        }

        const sendBtn = page.locator('#dispatch-flow-inspector .js-df-send-reqs-btn').first();
        if (await sendBtn.isVisible().catch(() => false)) {
          for (const [branch, count] of Object.entries(demo.branchRequirements)) {
            const inp = page.locator(`#dispatch-flow-inspector .js-df-req-branch[data-branch="${branch}"]`).first();
            if (await inp.isVisible().catch(() => false)) {
              await inp.fill(String(count));
            }
          }
          const notesInp = page.locator('#dispatch-flow-inspector .js-df-req-notes').first();
          if (await notesInp.isVisible().catch(() => false)) {
            await notesInp.fill('Main auditorium LED wall, line-array audio, stage lighting & rigging.');
          }
          await smoothClick(page, sendBtn, { durationMs: 360, pauseAfter: 1000 });
        }

        await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
        await moveCursorTo(page, 960, 340, 650);
        await sleep(2200);
      });

      if (!createdEventId) {
        const bootPost = await apiAsUser(browser, USERS.admin, 'bootstrap', {});
        const foundEv = (bootPost?.checkpoints?.event_venues || bootPost?.events || []).find(
          (ev) => String(ev.title || ev.name || '').trim() === demo.title
        );
        createdEventId = String(foundEv?.raw_id || foundEv?.id || '');
      }
      if (!createdEventId) {
        throw new Error('Could not resolve created showcase event ID!');
      }
      fs.writeFileSync(
        DEMO_META_PATH,
        JSON.stringify({ eventId: createdEventId, title: demo.title, createdAt: new Date().toISOString() }, null, 2)
      );
      console.log(`Created showcase event ID: ${createdEventId}`);
    } else {
      const savedMeta = JSON.parse(fs.readFileSync(DEMO_META_PATH, 'utf8'));
      createdEventId = String(savedMeta.eventId);
      console.log(`Resuming (${resumeArg}) using showcase event ID: ${createdEventId}`);
    }

    if (!resumeFromScene4 && !resumeFromScene5) {
      // =========================================================================
      // SCENE 3: Parallel Track A — Technical Lead Approves & Assigns Specialists
      // =========================================================================
      await recordScene(browser, 'scene3_tier2_techlead', USERS.techLead, 0.7, async (page) => {
        await smoothClick(page, '#nav-dispatch-flow-btn', { durationMs: 420, pauseAfter: 650 });
        await page.evaluate((evId) => {
          const sel = document.getElementById('dispatch-page-event-select');
          if (sel && Array.from(sel.options).some((o) => o.value === evId)) {
            sel.value = evId;
            sel.dispatchEvent(new Event('change', { bubbles: true }));
          }
        }, createdEventId);
        await sleep(600);
        await moveCursorTo(page, 780, 330, 500);
        await sleep(500);

        const approveTlBtn = page.locator('#dispatch-flow-inspector .js-df-approve-techlead-btn').first();
        if (await approveTlBtn.isVisible().catch(() => false)) {
          await smoothClick(page, approveTlBtn, { durationMs: 400, pauseAfter: 950 });
        }

        const tier2Node = page.locator('#dispatch-flow-diagram [data-dispatch-tier="tier2_tech_lead"]').first();
        if (await tier2Node.isVisible().catch(() => false)) {
          await smoothClick(page, tier2Node, { durationMs: 360, pauseAfter: 500 });
        }

        // Open Assign Dept Crew modal (#venue-crud-modal) right from Tier 2 Inspector
        const openCrewBtn = page.locator('#dispatch-flow-inspector .js-df-open-crew-modal-btn, #dispatch-page-open-roster-btn').first();
        await smoothClick(page, openCrewBtn, { durationMs: 400, pauseAfter: 750 });

        // Select specialists per department inside #venue-crud-modal
        const deptAssignments = [
          { deptPattern: /video/i, uid: USERS.techVideo },
          { deptPattern: /sound|audio/i, uid: USERS.techAudio },
          { deptPattern: /lighting/i, uid: USERS.techLighting },
          { deptPattern: /rigging/i, uid: USERS.techRigging },
        ];
        for (const step of deptAssignments) {
          const optVal = await page.evaluate((patSrc) => {
            const re = new RegExp(patSrc, 'i');
            const sel = document.getElementById('venue-crud-dept-select');
            if (!sel) return '';
            const opt = Array.from(sel.options).find((o) => re.test(o.value) || re.test(o.textContent || ''));
            return opt ? opt.value : '';
          }, step.deptPattern.source);
          if (optVal) {
            await smoothSelect(page, '#venue-crud-dept-select', optVal, { durationMs: 240 });
            await sleep(220);
          }
          const cb = page.locator(`#venue-crud-crew-list input.js-venue-crud-crew-cb[value="${step.uid}"]`).first();
          if (await cb.count()) {
            await cb.scrollIntoViewIfNeeded();
            await sleep(100);
            if (!(await cb.isChecked())) {
              await smoothClick(page, cb, { durationMs: 240, pauseBefore: 50, pauseAfter: 160 });
            }
          } else {
            // Fallback: pick first available crew member in that department
            const firstCb = page.locator('#venue-crud-crew-list input.js-venue-crud-crew-cb').first();
            if (await firstCb.count() && !(await firstCb.isChecked())) {
              await smoothClick(page, firstCb, { durationMs: 240, pauseBefore: 50, pauseAfter: 160 });
            }
          }
        }

        // Save Event Changes (#venue-crud-submit-btn)
        await smoothClick(page, '#venue-crud-submit-btn', { durationMs: 360, pauseAfter: 1200 });

        // Back on Dispatch Flow — reveal green Tier 2 & 4 department mini-cards filled!
        await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
        await moveCursorTo(page, 940, 330, 650);
        await sleep(2200);
      });
    }

    // Resolve live event PIN (if any) from bootstrap
    const bootMid = await apiAsUser(browser, USERS.admin, 'bootstrap', {});
    const liveEvObj = (bootMid?.checkpoints?.event_venues || bootMid?.events || []).find(
      (ev) => String(ev.raw_id || ev.id || '') === String(createdEventId)
    );
    const activeEventPin = String(liveEvObj?.terminal_pin || '1234').trim() || '1234';

    if (!resumeFromScene5) {
      // =========================================================================
      // SCENE 4: Parallel Track B — Security Manager Deploys Support Staff
      // =========================================================================
      await recordScene(
        browser,
        'scene4_tier4_security',
        USERS.secMgr,
        0.7,
        async (page) => {
          // Click live Bell Notification ("Support Dispatch Approval Needed: Kigali Global Summit 2026")
          const notifBtn = page.locator('#topbar-notif-btn').first();
          let openedDispatch = false;
          if (await notifBtn.isVisible().catch(() => false)) {
            await smoothClick(page, notifBtn, { durationMs: 420, pauseAfter: 750 });
            const smNotifItem = page
              .locator(`#topbar-notif-list .notif-item:has-text("${demo.title}"), #topbar-notif-list .notif-item:has-text("Support")`)
              .first();
            if (await smNotifItem.isVisible().catch(() => false)) {
              await smoothClick(page, smNotifItem, { durationMs: 400, pauseAfter: 900 });
              openedDispatch = await page.locator('#screen-dispatch-flow.active').isVisible().catch(() => false);
            }
          }

          if (!openedDispatch) {
            const navBtn = page.locator('#nav-dispatch-flow-btn').first();
            await smoothClick(page, navBtn, { durationMs: 380, pauseAfter: 750 });
          }

          await page.evaluate((evId) => {
            const sel = document.getElementById('dispatch-page-event-select');
            if (sel && Array.from(sel.options).some((o) => o.value === evId)) {
              sel.value = evId;
              sel.dispatchEvent(new Event('change', { bubbles: true }));
            }
          }, createdEventId);
          await sleep(750);

          const tier4Node = page.locator('#dispatch-flow-diagram [data-dispatch-tier="tier4_support"]').first();
          await tier4Node.waitFor({ state: 'visible', timeout: 10000 });
          await smoothClick(page, tier4Node, { durationMs: 420, pauseAfter: 700 });

          const approveSmBtn = page.locator('#dispatch-flow-inspector .js-df-approve-secmgr-btn').first();
          if (await approveSmBtn.isVisible().catch(() => false)) {
            await smoothClick(page, approveSmBtn, { durationMs: 400, pauseAfter: 1200 });
          }

          await page.locator('#dispatch-flow-inspector .df-support-checklist').first().waitFor({ state: 'visible', timeout: 8000 });
          await sleep(300);

          for (const sid of [USERS.support1, USERS.support2]) {
            const itemLabel = page
              .locator(`#dispatch-flow-inspector .df-support-check-item:has(input.js-df-sm-support-cb[value="${sid}"])`)
              .first();
            if (await itemLabel.isVisible().catch(() => false)) {
              const cb = itemLabel.locator('input.js-df-sm-support-cb');
              if (!(await cb.isChecked())) {
                await smoothClick(page, itemLabel, { durationMs: 320, pauseBefore: 70, pauseAfter: 220 });
              }
            }
          }

          const depNote = page.locator('#dispatch-flow-inspector .js-df-sm-deploy-note').first();
          if (await depNote.isVisible().catch(() => false)) {
            await smoothType(page, depNote, 'Main VIP Entrance & Auditorium Perimeter Gate', { delay: 18, durationMs: 300 });
          }

          const confirmSupBtn = page.locator('#dispatch-flow-inspector .js-df-confirm-support-roster-btn').first();
          await smoothClick(page, confirmSupBtn, { durationMs: 380, pauseAfter: 1400 });

          await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
          await moveCursorTo(page, 920, 420, 650);
          await sleep(2400);
        },
        {
          routeSetup: async (page) => {
            await page.route('**/api.php*', async (route) => {
              try {
                const resp = await route.fetch();
                const contentType = resp.headers()['content-type'] || '';
                if (!contentType.includes('json')) {
                  await route.fulfill({ response: resp });
                  return;
                }
                const json = await resp.json().catch(() => null);
                if (json?.navigationConfig?.items) {
                  for (const it of json.navigationConfig.items) {
                    if (it.nav_key === 'dispatch_flow' || it.nav_target === 'dispatch-flow') {
                      const roles = String(it.allowed_roles || '');
                      if (!roles.toLowerCase().includes('security_manager')) {
                        it.allowed_roles = roles ? `${roles},security_manager` : 'security_manager';
                      }
                    }
                  }
                }
                await route.fulfill({ response: resp, json });
              } catch {
                // Ignore disposed route during teardown
              }
            });
          },
        }
      );
    }

    // Behind-the-scenes: confirm the other 3 assigned technicians so Patrick's on-camera confirm completes Tier 3 -> Tier 5 Ready!
    for (const uid of [USERS.techRigging, USERS.techLighting, USERS.techAudio]) {
      await apiAsUser(browser, uid, 'respond_event_assignment', {
        event_id: createdEventId,
        decision: 'confirmed',
      });
    }

    // =========================================================================
    // SCENE 5A: Technician Confirms Shift & Opens 30s Rotating Pass QR
    // =========================================================================
    await recordScene(browser, 'scene5a_tech_qr', USERS.techVideo, 0.7, async (page) => {
      const asgCard = page.locator('#pane-kiosk-assignments-card').first();
      if (!(await asgCard.isVisible().catch(() => false))) {
        const termNav = page.locator('#nav-terminals-btn').first();
        if (await termNav.isVisible().catch(() => false)) {
          await smoothClick(page, termNav, { durationMs: 340, pauseAfter: 550 });
        }
      }
      await sleep(600);

      // Click ✓ Confirm on Kigali Global Summit 2026 assignment card
      const confirmBtn = page
        .locator(`#pane-kiosk-assignments-card .js-confirm-my-assignment[data-event-id="${createdEventId}"], #pane-kiosk-assignments-card .js-confirm-my-assignment`)
        .first();
      if (await confirmBtn.isVisible().catch(() => false)) {
        await smoothClick(page, confirmBtn, { durationMs: 420, pauseAfter: 950 });
      }

      // Click Show My Pass QR button to pop the upgraded 30s Rotating Pass QR Modal
      const qrBtn = page
        .locator(`#pane-kiosk-assignments-card .js-show-my-pass-qr[data-event-id="${createdEventId}"], #pane-kiosk-assignments-card .js-show-my-pass-qr, #pane-kiosk-assignments-card .js-header-show-my-pass-qr`)
        .first();
      if (await qrBtn.isVisible().catch(() => false)) {
        await smoothClick(page, qrBtn, { durationMs: 400, pauseAfter: 900 });
      }

      await moveCursorTo(page, 960, 520, 650);
      await sleep(3400);
    });

    // =========================================================================
    // SCENE 5B: Fork-Join Pipeline — Both Tracks Joined Green -> Tier 5 UNLOCKED!
    // =========================================================================
    await recordScene(browser, 'scene5b_tier5_ready', USERS.admin, 0.7, async (page) => {
      await smoothClick(page, '#nav-dispatch-flow-btn', { durationMs: 320, pauseAfter: 500 });
      await page.evaluate((evId) => {
        const sel = document.getElementById('dispatch-page-event-select');
        if (sel && Array.from(sel.options).some((o) => o.value === evId)) {
          sel.value = evId;
          sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }, createdEventId);
      await sleep(600);

      const tier5Node = page.locator('#dispatch-flow-diagram [data-dispatch-tier="site_ops"]').first();
      if ((await tier5Node.isVisible().catch(() => false)) && (await tier5Node.isEnabled().catch(() => false))) {
        await smoothClick(page, tier5Node, { durationMs: 420, pauseAfter: 900 });
      } else {
        console.warn('Warning: Tier 5 node still locked:', await tier5Node.getAttribute('title').catch(() => ''));
      }
      await moveCursorTo(page, 1320, 360, 650);
      await sleep(2400);
    });

    // =========================================================================
    // SCENE 6A: PIN-Locked Gate Terminal -> Unlock -> Scan Badge -> Face-Match Modal
    // =========================================================================
    await recordScene(browser, 'scene6a_gate_scan', USERS.admin, 0.7, async (page) => {
      await smoothClick(page, '#nav-terminals-btn', { durationMs: 360, pauseAfter: 700 });

      const pinInput = page.locator('#terminal-unlock-pin-input').first();
      if (await pinInput.isVisible().catch(() => false)) {
        await sleep(500);
        await smoothType(page, '#terminal-unlock-pin-input', activeWarehousePin, { delay: 75, durationMs: 360 });
        await smoothClick(page, '#terminal-unlock-submit-btn', { durationMs: 340, pauseAfter: 850 });
      }

      const evTypeBtn = page.locator('.js-cp-type-btn[data-cp-type="event_venue"]').first();
      if (await evTypeBtn.isVisible().catch(() => false)) {
        await smoothClick(page, evTypeBtn, { durationMs: 360, pauseAfter: 500 });
        await page.evaluate((title) => {
          const sel = document.querySelector('.js-checkpoint-select');
          if (!sel) return;
          const opt = Array.from(sel.options).find((o) => (o.textContent || '').includes(title));
          if (opt) {
            sel.value = opt.value;
            sel.dispatchEvent(new Event('change', { bubbles: true }));
          }
        }, demo.title);
        await sleep(500);
      }

      if (await pinInput.isVisible().catch(() => false)) {
        await pinInput.fill(activeEventPin);
        await page.locator('#terminal-unlock-submit-btn').click();
        await sleep(600);
      }

      await smoothType(page, '#kiosk-badge-input', 'REW-BADGE-0006', { delay: 36, durationMs: 360 });
      await page.keyboard.press('Enter');

      await page.locator('#kiosk-modal-backdrop').waitFor({ state: 'visible', timeout: 8000 }).catch(() => {});
      await moveCursorTo(page, 960, 520, 600);
      await sleep(3200);
    });

    await apiAsUser(browser, USERS.admin, 'process_gate_scan', {
      badge_code: 'REW-BADGE-0009',
      checkpoint_type: 'event_venue',
      checkpoint_id: createdEventId,
      scan_mode: 'check_in',
    }).catch(() => {});
    await apiAsUser(browser, USERS.admin, 'process_gate_scan', {
      badge_code: 'REW-BADGE-0018',
      checkpoint_type: 'event_venue',
      checkpoint_id: createdEventId,
      scan_mode: 'check_in',
    }).catch(() => {});

    // =========================================================================
    // SCENE 6B: Live Gate Dashboard — Updated On-Site KPI, Activity Log & Roll-Call
    // =========================================================================
    await recordScene(browser, 'scene6b_live_dashboard', USERS.admin, 0.7, async (page) => {
      await sleep(800);
      await moveCursorTo(page, 720, 240, 600);
      await sleep(1100);
      await moveCursorTo(page, 620, 540, 700);
      await sleep(1400);

      const rollcallBtn = page.locator('#sidebar-rollcall-btn').first();
      if (await rollcallBtn.isVisible().catch(() => false)) {
        await smoothClick(page, rollcallBtn, { durationMs: 420, pauseAfter: 1800 });
      }
      await moveCursorTo(page, 960, 480, 600);
      await sleep(2200);
    });

    // Rebuild complete clips manifest from every MP4 in public/clips/
    const fullManifest = {};
    for (const file of fs.readdirSync(CLIPS_DIR)) {
      if (!file.endsWith('.mp4')) continue;
      const cid = file.replace(/\.mp4$/, '');
      const fullPath = path.join(CLIPS_DIR, file);
      const durStr = execFileSync(
        FFPROBE_EXE,
        ['-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', fullPath],
        { encoding: 'utf8' }
      ).trim();
      fullManifest[cid] = { durationSec: Number(Number.parseFloat(durStr).toFixed(3)), file: `clips/${file}` };
    }
    fs.writeFileSync(CLIPS_MANIFEST_PATH, JSON.stringify(fullManifest, null, 2));
    console.log('\nAll real-app scenes captured successfully! Wrote config/clips_manifest.json:', Object.keys(fullManifest).join(', '));
  } finally {
    await browser.close();
  }
}

main().catch((err) => {
  console.error('Scene capture failed:', err);
  process.exit(1);
});
