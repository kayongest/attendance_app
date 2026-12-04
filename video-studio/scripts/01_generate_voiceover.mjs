import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { KokoroTTS } from 'kokoro-js';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const STUDIO_ROOT = path.resolve(__dirname, '..');

const STORYBOARD_PATH = path.join(STUDIO_ROOT, 'config', 'storyboard.json');
const AUDIO_DIR = path.join(STUDIO_ROOT, 'public', 'audio');
const TIMING_PATH = path.join(STUDIO_ROOT, 'config', 'timing.json');
const OUT_DIR = path.join(STUDIO_ROOT, 'out');

function parseWav(buf) {
  let offset = 12;
  let audioFormat = 1;
  let numChannels = 1;
  let sampleRate = 24000;
  let bitsPerSample = 16;
  let dataStart = 44;
  let dataLength = buf.length - 44;

  while (offset + 8 <= buf.length) {
    const chunkId = buf.toString('ascii', offset, offset + 4);
    const chunkSize = buf.readUInt32LE(offset + 4);
    if (chunkId === 'fmt ') {
      audioFormat = buf.readUInt16LE(offset + 8);
      numChannels = buf.readUInt16LE(offset + 10);
      sampleRate = buf.readUInt32LE(offset + 12);
      bitsPerSample = buf.readUInt16LE(offset + 22);
    } else if (chunkId === 'data') {
      dataStart = offset + 8;
      dataLength = Math.min(chunkSize, buf.length - dataStart);
      break;
    }
    offset += 8 + chunkSize + (chunkSize % 2);
  }

  // Decode into Float32 mono samples
  const bytesPerSample = bitsPerSample / 8;
  const frameCount = Math.floor(dataLength / (bytesPerSample * numChannels));
  const samples = new Float32Array(frameCount);
  for (let i = 0; i < frameCount; i++) {
    const bytePos = dataStart + i * bytesPerSample * numChannels;
    if (audioFormat === 3 && bitsPerSample === 32) {
      samples[i] = buf.readFloatLE(bytePos);
    } else if (bitsPerSample === 16) {
      samples[i] = buf.readInt16LE(bytePos) / 32768;
    } else {
      samples[i] = 0;
    }
  }
  return { sampleRate, samples };
}

function encodeStereo16Wav(monoSamples, sampleRate) {
  // Trim leading/trailing silence (< -46 dB) leaving a natural 35ms cushion
  const thresh = 0.005;
  let first = 0;
  while (first < monoSamples.length && Math.abs(monoSamples[first]) < thresh) first++;
  let last = monoSamples.length - 1;
  while (last > first && Math.abs(monoSamples[last]) < thresh) last--;

  const padSamples = Math.round(sampleRate * 0.04);
  first = Math.max(0, first - padSamples);
  last = Math.min(monoSamples.length - 1, last + padSamples);
  const trimmed = monoSamples.subarray(first, last + 1);

  // Compute RMS & peak to normalize consistently across every scene
  let sumSq = 0;
  let peak = 0;
  for (let i = 0; i < trimmed.length; i++) {
    const v = trimmed[i];
    sumSq += v * v;
    const av = Math.abs(v);
    if (av > peak) peak = av;
  }
  const rms = Math.sqrt(sumSq / Math.max(1, trimmed.length));
  const targetRms = 0.16; // Warm, clear broadcast speech level
  let gain = rms > 0.0001 ? targetRms / rms : 1.0;
  if (peak * gain > 0.92) gain = 0.92 / peak;

  // Write crisp 16-bit Stereo PCM WAV (identical L/R for clean stereo voice presence)
  const numChannels = 2;
  const pcm = Buffer.alloc(trimmed.length * numChannels * 2);
  const fadeSamples = Math.min(Math.round(sampleRate * 0.015), Math.floor(trimmed.length / 4));

  for (let i = 0; i < trimmed.length; i++) {
    let env = 1.0;
    if (i < fadeSamples) env = i / fadeSamples;
    else if (i > trimmed.length - fadeSamples) env = (trimmed.length - i) / fadeSamples;

    const s = Math.max(-0.96, Math.min(0.96, trimmed[i] * gain * env));
    const int16 = Math.round(s * 32767);
    pcm.writeInt16LE(int16, i * 4);
    pcm.writeInt16LE(int16, i * 4 + 2);
  }

  const header = Buffer.alloc(44);
  header.write('RIFF', 0);
  header.writeUInt32LE(36 + pcm.length, 4);
  header.write('WAVE', 8);
  header.write('fmt ', 12);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(numChannels, 22);
  header.writeUInt32LE(sampleRate, 24);
  header.writeUInt32LE(sampleRate * numChannels * 2, 28);
  header.writeUInt16LE(numChannels * 2, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36);
  header.writeUInt32LE(pcm.length, 40);

  return {
    buffer: Buffer.concat([header, pcm]),
    durationSec: trimmed.length / sampleRate,
  };
}

function generateAmbientMusicBed(outWavPath, durationSec) {
  // Warm minimalist executive ambient chord pad (Fmaj7 -> G6 -> Em7 -> Am9)
  const sampleRate = 44100;
  const numChannels = 2;
  const totalSamples = Math.ceil((durationSec + 2) * sampleRate);
  const pcm = Buffer.alloc(totalSamples * numChannels * 2);

  const chords = [
    [174.61, 220.0, 261.63, 329.63],
    [196.0, 246.94, 293.66, 329.63],
    [164.81, 196.0, 246.94, 293.66],
    [220.0, 261.63, 329.63, 392.0],
  ];
  const chordLen = 4.0;
  const fadeInSec = 1.6;
  const fadeOutSec = 2.8;

  for (let i = 0; i < totalSamples; i++) {
    const t = i / sampleRate;
    const chordFloat = t / chordLen;
    const chordIdx = Math.floor(chordFloat) % chords.length;
    const nextIdx = (chordIdx + 1) % chords.length;
    const frac = chordFloat - Math.floor(chordFloat);
    const blend = frac > 0.85 ? (frac - 0.85) / 0.15 : 0;

    const cA = chords[chordIdx];
    const cB = chords[nextIdx];

    let left = 0;
    let right = 0;
    const pulse = 0.88 + 0.12 * Math.sin(2 * Math.PI * 0.5 * t);

    for (let n = 0; n < 4; n++) {
      const fA = cA[n];
      const fB = cB[n];
      const wA = 1 - blend;
      const wB = blend;
      const detuneL = 1 - 0.0014 * (n % 2 === 0 ? 1 : -1);
      const detuneR = 1 + 0.0014 * (n % 2 === 0 ? 1 : -1);
      const gain = n === 0 ? 0.34 : 0.21;

      const sL =
        wA * (Math.sin(2 * Math.PI * fA * detuneL * t) + 0.18 * Math.sin(2 * Math.PI * fA * 2 * t)) +
        wB * (Math.sin(2 * Math.PI * fB * detuneL * t) + 0.18 * Math.sin(2 * Math.PI * fB * 2 * t));
      const sR =
        wA * (Math.sin(2 * Math.PI * fA * detuneR * t) + 0.18 * Math.sin(2 * Math.PI * fA * 2 * t)) +
        wB * (Math.sin(2 * Math.PI * fB * detuneR * t) + 0.18 * Math.sin(2 * Math.PI * fB * 2 * t));

      left += gain * sL;
      right += gain * sR;
    }

    const bassFreq = cA[0] * 0.5;
    const bass = 0.24 * Math.sin(2 * Math.PI * bassFreq * t);
    left = (left + bass) * pulse;
    right = (right + bass) * pulse;

    let env = 1.0;
    if (t < fadeInSec) env *= t / fadeInSec;
    if (t > durationSec - fadeOutSec) env *= Math.max(0, (durationSec - t) / fadeOutSec);

    const master = 0.18 * env;
    const valL = Math.max(-32767, Math.min(32767, Math.round(left * master * 32767)));
    const valR = Math.max(-32767, Math.min(32767, Math.round(right * master * 32767)));
    pcm.writeInt16LE(valL, i * 4);
    pcm.writeInt16LE(valR, i * 4 + 2);
  }

  const header = Buffer.alloc(44);
  header.write('RIFF', 0);
  header.writeUInt32LE(36 + pcm.length, 4);
  header.write('WAVE', 8);
  header.write('fmt ', 12);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(numChannels, 22);
  header.writeUInt32LE(sampleRate, 24);
  header.writeUInt32LE(sampleRate * numChannels * 2, 28);
  header.writeUInt16LE(numChannels * 2, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36);
  header.writeUInt32LE(pcm.length, 40);

  fs.writeFileSync(outWavPath, Buffer.concat([header, pcm]));
}

function formatSrtTime(sec) {
  const msTotal = Math.max(0, Math.round(sec * 1000));
  const hrs = Math.floor(msTotal / 3600000);
  const mins = Math.floor((msTotal % 3600000) / 60000);
  const secs = Math.floor((msTotal % 60000) / 1000);
  const ms = msTotal % 1000;
  return (
    String(hrs).padStart(2, '0') + ':' +
    String(mins).padStart(2, '0') + ':' +
    String(secs).padStart(2, '0') + ',' +
    String(ms).padStart(3, '0')
  );
}

async function main() {
  fs.mkdirSync(AUDIO_DIR, { recursive: true });
  fs.mkdirSync(OUT_DIR, { recursive: true });

  const storyboard = JSON.parse(fs.readFileSync(STORYBOARD_PATH, 'utf8'));
  const fps = storyboard.fps || 30;
  const voice = 'am_michael'; // Warm US English male studio narrator

  console.log(`Loading Kokoro-82M neural TTS model (voice=${voice}, dtype=q8)...`);
  let tts;
  try {
    tts = await KokoroTTS.from_pretrained('onnx-community/Kokoro-82M-v1.0-ONNX', {
      dtype: 'q8',
      device: 'cpu',
    });
  } catch (cpuErr) {
    console.warn('CPU runtime unavailable, falling back to WASM:', cpuErr.message);
    tts = await KokoroTTS.from_pretrained('onnx-community/Kokoro-82M-v1.0-ONNX', {
      dtype: 'q8',
      device: 'wasm',
    });
  }

  let cursorFrame = 0;
  const timingScenes = [];
  const srtLines = [];
  let srtIdx = 1;

  for (const scene of storyboard.scenes) {
    const rawWavPath = path.join(AUDIO_DIR, `${scene.id}_raw.wav`);
    const outWavPath = path.join(AUDIO_DIR, `${scene.id}.wav`);

    // Reuse raw WAV if already synthesized in previous step
    if (!fs.existsSync(rawWavPath)) {
      console.log(`  -> Synthesizing ${scene.id}...`);
      const audio = await tts.generate(scene.spoken, {
        voice,
        speed: 1.03,
      });
      await audio.save(rawWavPath);
    } else {
      console.log(`  -> Reusing cached synthesis for ${scene.id}...`);
    }

    const rawBuf = fs.readFileSync(rawWavPath);
    const parsed = parseWav(rawBuf);
    const processed = encodeStereo16Wav(parsed.samples, parsed.sampleRate);
    fs.writeFileSync(outWavPath, processed.buffer);
    fs.unlinkSync(rawWavPath);

    const audioDurationSec = processed.durationSec;
    const padStartSec = scene.padStartSec ?? 0.35;
    const padEndSec = scene.padEndSec ?? 0.55;
    const totalDurationSec = padStartSec + audioDurationSec + padEndSec;
    const durationInFrames = Math.ceil(totalDurationSec * fps);
    const padStartFrames = Math.round(padStartSec * fps);

    const startSec = cursorFrame / fps;
    const audioStartSec = startSec + padStartSec;
    const audioEndSec = audioStartSec + audioDurationSec;

    const sentences = scene.captions.match(/[^.!?]+[.!?]+/g) || [scene.captions];
    const totalChars = sentences.reduce((acc, s) => acc + s.trim().length, 0) || 1;
    let subCursor = audioStartSec;
    for (const sentence of sentences) {
      const clean = sentence.trim();
      if (!clean) continue;
      const share = (clean.length / totalChars) * audioDurationSec;
      const subEnd = Math.min(audioEndSec, subCursor + share);
      srtLines.push(`${srtIdx++}\n${formatSrtTime(subCursor)} --> ${formatSrtTime(subEnd)}\n${clean}\n`);
      subCursor = subEnd;
    }

    timingScenes.push({
      id: scene.id,
      audioFile: `audio/${scene.id}.wav`,
      audioDurationSec: Number(audioDurationSec.toFixed(3)),
      padStartSec,
      padEndSec,
      totalDurationSec: Number(totalDurationSec.toFixed(3)),
      startFrame: cursorFrame,
      padStartFrames,
      durationInFrames,
    });

    console.log(
      `     OK: speech=${audioDurationSec.toFixed(2)}s, total=${totalDurationSec.toFixed(2)}s (${durationInFrames} frames)`
    );
    cursorFrame += durationInFrames;
  }

  const totalDurationSec = cursorFrame / fps;
  console.log(`\nTotal runtime: ${totalDurationSec.toFixed(2)}s (${cursorFrame} frames @ ${fps}fps)`);

  const ambientWavPath = path.join(AUDIO_DIR, 'ambient_bed.wav');
  generateAmbientMusicBed(ambientWavPath, totalDurationSec);
  console.log('Generated ambient corporate music bed: public/audio/ambient_bed.wav');

  const timing = {
    fps,
    totalFrames: cursorFrame,
    totalDurationSec: Number(totalDurationSec.toFixed(3)),
    voice,
    ambientFile: 'audio/ambient_bed.wav',
    scenes: timingScenes,
  };
  fs.writeFileSync(TIMING_PATH, JSON.stringify(timing, null, 2));
  fs.writeFileSync(path.join(OUT_DIR, 'RE_locate_System_Overview_90s.srt'), srtLines.join('\n'), 'utf8');
  console.log(`Wrote ${TIMING_PATH} and out/RE_locate_System_Overview_90s.srt`);
}

main().catch((err) => {
  console.error('Voiceover generation failed:', err);
  process.exit(1);
});
