import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const STUDIO_ROOT = path.resolve(__dirname, '..');

const BASE_URL = 'http://localhost/attendance_app';
const DEMO_META_PATH = path.join(STUDIO_ROOT, 'config', 'demo_state.json');
const CLIPS_MANIFEST_PATH = path.join(STUDIO_ROOT, 'config', 'clips_manifest.json');
const RAW_DIR = path.join(STUDIO_ROOT, 'public', 'clips', 'raw');
const CLIPS_DIR = path.join(STUDIO_ROOT, 'public', 'clips');
const FFMPEG_EXE = path.join(STUDIO_ROOT, 'node_modules', '@remotion', 'compositor-win32-x64-msvc', 'ffmpeg.exe');
const FFPROBE_EXE = path.join(STUDIO_ROOT, 'node_modules', '@remotion', 'compositor-win32-x64-msvc', 'ffprobe.exe');

const CHROME = fs.existsSync('C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe')
  ? 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe'
  : 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';

const PRESENTER_INIT_SCRIPT = `
(() => {
  try {
    localStorage.setItem('ability_theme', 'light');
    document.cookie = 'ability_theme=light; path=/; max-age=31536000';
  } catch (e) {}
  function applyBrand() {
    document.querySelectorAll('.brand-name, #breadcrumb-workspace').forEach((el) => {
      const txt = (el.textContent || '').trim();
      if (!txt || /^re_locate$/i.test(txt) || /^ability/i.test(txt)) {
        if (el.textContent !== 'RE_locate') el.textContent = 'RE_locate';
      }
    });
    document.documentElement.setAttribute('data-theme', 'light');
  }
  function installCursor() {
    if (document.getElementById('vs-cursor-root')) return;
    const style = document.createElement('style');
    style.textContent = \`
      #vs-cursor-root{position:fixed;top:0;left:0;width:0;height:0;z-index:2147483647;pointer-events:none}
      #vs-cursor-pointer{position:fixed;top:0;left:0;width:28px;height:28px;transform:translate3d(960px,540px,0);filter:drop-shadow(0 4px 10px rgba(15,23,42,.35))}
      .vs-click-ripple{position:fixed;width:44px;height:44px;margin-left:-22px;margin-top:-22px;border-radius:999px;border:3px solid #6366f1;background:rgba(99,102,241,.16);animation:vsR .55s cubic-bezier(.22,1,.36,1) forwards}
      @keyframes vsR{0%{transform:scale(.35);opacity:.95}100%{transform:scale(1.65);opacity:0}}
    \`;
    document.head.appendChild(style);
    const root = document.createElement('div');
    root.id = 'vs-cursor-root';
    root.innerHTML = '<svg id="vs-cursor-pointer" viewBox="0 0 28 28" fill="none"><path d="M4.5 3.5L11.5 23.5L15 15.5L23 12L4.5 3.5Z" fill="#0f172a" stroke="#fff" stroke-width="2.2" stroke-linejoin="round"/></svg>';
    document.body.appendChild(root);
    window.__vsCursor = {
      x: 960, y: 540,
      setPos(x, y) { this.x = x; this.y = y; const p = document.getElementById('vs-cursor-pointer'); if (p) p.style.transform = \`translate3d(\${x}px,\${y}px,0)\`; },
      ripple(x, y) { const d = document.createElement('div'); d.className = 'vs-click-ripple'; d.style.left = x + 'px'; d.style.top = y + 'px'; root.appendChild(d); setTimeout(() => d.remove(), 620); }
    };
  }
  document.addEventListener('DOMContentLoaded', () => {
    applyBrand(); installCursor();
    new MutationObserver(() => { applyBrand(); if (!document.getElementById('vs-cursor-root')) installCursor(); }).observe(document.documentElement, { childList: true, subtree: true });
  });
})();
`;

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function moveCursor(page, tx, ty, dur = 420) {
  await page.evaluate(async ({ tx, ty, dur }) => {
    if (!window.__vsCursor) return;
    const sx = window.__vsCursor.x, sy = window.__vsCursor.y;
    const steps = Math.max(12, Math.round(dur / 16));
    for (let i = 1; i <= steps; i++) {
      const t = i / steps;
      const e = t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2;
      window.__vsCursor.setPos(sx + (tx - sx) * e, sy + (ty - sy) * e);
      await new Promise((r) => requestAnimationFrame(r));
    }
  }, { tx, ty, dur });
}

async function smoothClick(page, loc, dur = 400, pauseAfter = 850) {
  await loc.waitFor({ state: 'visible', timeout: 12000 });
  await loc.scrollIntoViewIfNeeded();
  await sleep(100);
  const box = await loc.boundingBox();
  if (box) {
    const cx = box.x + box.width / 2, cy = box.y + box.height / 2;
    await moveCursor(page, cx, cy, dur);
    await sleep(90);
    await page.evaluate(({ x, y }) => window.__vsCursor?.ripple(x, y), { x: cx, y: cy });
  }
  await loc.click();
  await sleep(pauseAfter);
}

async function authState(browser, uid) {
  const ctx = await browser.newContext({ viewport: { width: 1920, height: 1080 } });
  const p = await ctx.newPage();
  await p.goto(`${BASE_URL}/login.php`, { waitUntil: 'domcontentloaded' });
  const csrf = await p.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
  await p.evaluate(async (c) => {
    await fetch('api.php?action=login', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': c },
      body: JSON.stringify({ username: 'sys_admin', password: 'admin123' }),
    });
  }, csrf);
  await p.goto(`${BASE_URL}/index.php`, { waitUntil: 'domcontentloaded' });
  const appCsrf = await p.evaluate(() => document.querySelector('meta[name="csrf-token"]')?.content || '');
  if (uid && uid !== 1) {
    await p.evaluate(async ({ uid, c }) => {
      await fetch('api.php?action=switch_user', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': c },
        body: JSON.stringify({ action: 'switch_user', user_id: uid }),
      });
    }, { uid, c: appCsrf });
  }
  await p.evaluate(() => {
    localStorage.setItem('ability_theme', 'light');
    document.cookie = 'ability_theme=light; path=/; max-age=31536000';
  });
  const st = await ctx.storageState();
  await ctx.close();
  return st;
}

function transcode(raw, out, trim = 0.7) {
  execFileSync(FFMPEG_EXE, [
    '-y', '-ss', String(trim), '-i', raw, '-r', '30',
    '-c:v', 'libx264', '-preset', 'medium', '-crf', '16', '-pix_fmt', 'yuv420p', '-an', '-movflags', '+faststart', out,
  ], { stdio: 'ignore' });
}

async function main() {
  const meta = JSON.parse(fs.readFileSync(DEMO_META_PATH, 'utf8'));
  const eventId = String(meta.eventId);
  console.log('Reshooting Scene 5A & 5B for event:', eventId);

  const browser = await chromium.launch({ headless: true, executablePath: CHROME, args: ['--no-sandbox'] });
  try {
    // SCENE 5A: Patrick (id=6) confirms assignment & pops 30s Rotating Pass QR
    {
      const st = await authState(browser, 6);
      const ctx = await browser.newContext({
        storageState: st,
        viewport: { width: 1920, height: 1080 },
        recordVideo: { dir: RAW_DIR, size: { width: 1920, height: 1080 } },
      });
      await ctx.addInitScript(PRESENTER_INIT_SCRIPT);
      const page = await ctx.newPage();
      await page.goto(`${BASE_URL}/index.php`, { waitUntil: 'domcontentloaded' });
      // Wait for Technician Workspace assignments card to populate after bootstrap
      await page.locator('#pane-kiosk-assignments-card .tech-asg-row').first().waitFor({ state: 'visible', timeout: 12000 });
      await sleep(700);

      const confirmBtn = page.locator(`#pane-kiosk-assignments-card .js-confirm-my-assignment[data-event-id="${eventId}"]`).first();
      if (await confirmBtn.isVisible().catch(() => false)) {
        console.log('Clicking Patrick Confirm button...');
        await smoothClick(page, confirmBtn, 420, 1200);
      } else {
        console.log('Confirm button not shown (may already be confirmed).');
      }

      const qrBtn = page
        .locator(`#pane-kiosk-assignments-card .js-show-my-pass-qr[data-event-id="${eventId}"], #pane-kiosk-assignments-card .js-header-show-my-pass-qr`)
        .first();
      if (await qrBtn.isVisible().catch(() => false)) {
        console.log('Clicking Show My Pass QR button...');
        await smoothClick(page, qrBtn, 400, 1000);
      }

      // Wait for modal & hold nicely on rotating 30s QR countdown
      await page.locator('#tech-pass-qr-modal').waitFor({ state: 'visible', timeout: 6000 }).catch(() => {});
      await moveCursor(page, 960, 520, 600);
      await sleep(3600);

      const vid = page.video();
      await ctx.close();
      if (vid) {
        transcode(await vid.path(), path.join(CLIPS_DIR, 'scene5a_tech_qr.mp4'), 0.8);
        console.log('Saved updated scene5a_tech_qr.mp4');
      }
    }

    // SCENE 5B: Admin Dispatch Flow showing ALL 5 TIERS UNLOCKED & GREEN ✓
    {
      const st = await authState(browser, 1);
      const ctx = await browser.newContext({
        storageState: st,
        viewport: { width: 1920, height: 1080 },
        recordVideo: { dir: RAW_DIR, size: { width: 1920, height: 1080 } },
      });
      await ctx.addInitScript(PRESENTER_INIT_SCRIPT);
      const page = await ctx.newPage();
      await page.goto(`${BASE_URL}/index.php`, { waitUntil: 'domcontentloaded' });
      await page.locator('#nav-dispatch-flow-btn').waitFor({ state: 'visible', timeout: 10000 });
      await smoothClick(page, page.locator('#nav-dispatch-flow-btn').first(), 360, 700);

      await page.evaluate((evId) => {
        const sel = document.getElementById('dispatch-page-event-select');
        if (sel && Array.from(sel.options).some((o) => o.value === evId)) {
          sel.value = evId;
          sel.dispatchEvent(new Event('change', { bubbles: true }));
        }
      }, eventId);
      await sleep(750);

      const tier5 = page.locator('#dispatch-flow-diagram [data-dispatch-tier="site_ops"]').first();
      const enabled = await tier5.isEnabled().catch(() => false);
      console.log('Tier 5 node enabled (UNLOCKED & GREEN):', enabled);
      if (enabled) {
        await smoothClick(page, tier5, 420, 1200);
      }
      await moveCursor(page, 1340, 360, 650);
      await sleep(2800);

      const vid = page.video();
      await ctx.close();
      if (vid) {
        transcode(await vid.path(), path.join(CLIPS_DIR, 'scene5b_tier5_ready.mp4'), 0.8);
        console.log('Saved updated scene5b_tier5_ready.mp4');
      }
    }

    // Refresh clips_manifest.json
    const manifest = {};
    for (const file of fs.readdirSync(CLIPS_DIR)) {
      if (!file.endsWith('.mp4')) continue;
      const dur = execFileSync(
        FFPROBE_EXE,
        ['-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', path.join(CLIPS_DIR, file)],
        { encoding: 'utf8' }
      ).trim();
      manifest[file.replace(/\.mp4$/, '')] = { durationSec: Number(Number.parseFloat(dur).toFixed(3)), file: `clips/${file}` };
    }
    fs.writeFileSync(CLIPS_MANIFEST_PATH, JSON.stringify(manifest, null, 2));
    console.log('Updated clips_manifest.json:', JSON.stringify(manifest));
  } finally {
    await browser.close();
  }
}

main().catch((e) => { console.error(e); process.exit(1); });
