import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const STUDIO_ROOT = path.resolve(__dirname, '..');

const OUT_DIR = path.join(STUDIO_ROOT, 'out');
const MP4_PATH = path.join(OUT_DIR, 'RE_locate_System_Overview_90s.mp4');
const TIMING_PATH = path.join(STUDIO_ROOT, 'config', 'timing.json');
const QA_DIR = path.join(OUT_DIR, 'qa_frames');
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

function main() {
  if (!fs.existsSync(MP4_PATH)) {
    throw new Error(`Rendered MP4 not found: ${MP4_PATH}`);
  }
  fs.mkdirSync(QA_DIR, { recursive: true });

  const probeJson = JSON.parse(
    execFileSync(
      FFPROBE_EXE,
      ['-v', 'error', '-show_format', '-show_streams', '-of', 'json', MP4_PATH],
      { encoding: 'utf8' }
    )
  );
  const vStream = probeJson.streams.find((s) => s.codec_type === 'video');
  const aStream = probeJson.streams.find((s) => s.codec_type === 'audio');
  const dur = Number.parseFloat(probeJson.format.duration || '0');
  const sizeMb = (Number.parseInt(probeJson.format.size || '0', 10) / (1024 * 1024)).toFixed(2);

  console.log('=== RENDERED MP4 SPECIFICATION ===');
  console.log(`File:       ${MP4_PATH} (${sizeMb} MB)`);
  console.log(`Duration:   ${dur.toFixed(2)}s`);
  console.log(`Video:      ${vStream?.codec_name} ${vStream?.width}x${vStream?.height} @ ${vStream?.avg_frame_rate} (${vStream?.pix_fmt})`);
  console.log(`Audio:      ${aStream?.codec_name} ${aStream?.sample_rate}Hz ${aStream?.channels}ch`);

  // Extract key QA frames across all 7 scenes
  const timing = JSON.parse(fs.readFileSync(TIMING_PATH, 'utf8'));
  const fps = timing.fps || 30;
  const timestamps = [
    { name: '01_intro_hook', sec: 2.0 },
    { name: '02_dashboard_reveal', sec: 9.0 },
    { name: '03_tier1_create_event', sec: timing.scenes[1].startFrame / fps + 4.5 },
    { name: '04_tier1_fork_join', sec: timing.scenes[1].startFrame / fps + 14.0 },
    { name: '05_tier2_tech_lead', sec: timing.scenes[2].startFrame / fps + 7.5 },
    { name: '06_tier4_security_parallel', sec: timing.scenes[3].startFrame / fps + 8.5 },
    { name: '07_tier3_pass_qr', sec: timing.scenes[4].startFrame / fps + 6.5 },
    { name: '08_tier5_gate_ready', sec: timing.scenes[4].startFrame / fps + 12.2 },
    { name: '09_gate_face_match', sec: timing.scenes[5].startFrame / fps + 7.2 },
    { name: '10_live_rollcall', sec: timing.scenes[5].startFrame / fps + 14.5 },
    { name: '11_outro_cta', sec: timing.scenes[6].startFrame / fps + 4.5 },
  ];

  for (const item of timestamps) {
    const outPng = path.join(QA_DIR, `${item.name}.png`);
    execFileSync(
      FFMPEG_EXE,
      ['-y', '-ss', String(Math.min(dur - 0.5, item.sec).toFixed(2)), '-i', MP4_PATH, '-frames:v', '1', '-q:v', '2', outPng],
      { stdio: 'ignore' }
    );
  }

  // Export crisp 1920x1080 thumbnail from the Fork-Join / Outro hero frame
  const thumbOut = path.join(OUT_DIR, 'RE_locate_Thumbnail.png');
  fs.copyFileSync(path.join(QA_DIR, '11_outro_cta.png'), thumbOut);
  console.log(`Extracted ${timestamps.length} QA frames into ${QA_DIR} and thumbnail ${thumbOut}`);
}

main();
