import React from 'react';
import { AbsoluteFill, Audio, Sequence, interpolate, staticFile, useCurrentFrame, useVideoConfig } from 'remotion';
import storyboard from '../config/storyboard.json';
import timing from '../config/timing.json';
import rawClipManifest from '../config/clips_manifest.json';
import {
  AmbientBackdrop,
  BrowserStage,
  CaptionBar,
  IntroHookSlate,
  OutroSlate,
  RoleTone,
  TopHudBar,
  ZoomKeyframe,
} from './components';

interface SceneTiming {
  id: string;
  audioFile: string;
  audioDurationSec: number;
  padStartSec: number;
  padEndSec: number;
  totalDurationSec: number;
  startFrame: number;
  padStartFrames: number;
  durationInFrames: number;
}

interface ClipManifestEntry {
  durationSec: number;
}

const clipManifest = rawClipManifest as Record<string, ClipManifestEntry>;

function fitPlaybackRate(
  clipId: string,
  targetSec: number,
  minRate = 0.88,
  maxRate = 2.45,
  skipStartSec = 0
): number {
  const rec = clipManifest[clipId];
  if (!rec || !rec.durationSec || targetSec <= 0) return 1.0;
  const usableSec = Math.max(1, rec.durationSec - skipStartSec);
  const raw = usableSec / targetSec;
  return Math.max(minRate, Math.min(maxRate, Number(raw.toFixed(3))));
}

export const SystemOverviewVideo: React.FC = () => {
  const globalFrame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const totalFrames = timing.totalFrames;
  const sceneTimings = timing.scenes as SceneTiming[];

  const getSceneMeta = (id: string) => storyboard.scenes.find((s) => s.id === id)!;
  const getSceneTiming = (id: string) => sceneTimings.find((t) => t.id === id)!;

  // Ambient music bed volume: gently lifts on intro/outro, ducks smoothly under speech
  const ambientVolume = (f: number) => {
    const fadeIn = interpolate(f, [0, fps * 1.5], [0, 1], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' });
    const fadeOut = interpolate(f, [totalFrames - fps * 2.5, totalFrames], [1, 0], {
      extrapolateLeft: 'clamp',
      extrapolateRight: 'clamp',
    });
    const isOutro = f >= (getSceneTiming('scene7_outro')?.startFrame ?? totalFrames);
    const baseGain = isOutro ? 0.24 : 0.14;
    return baseGain * fadeIn * fadeOut;
  };

  const s1 = getSceneTiming('scene1_hook');
  const s2 = getSceneTiming('scene2_tier1_brief');
  const s3 = getSceneTiming('scene3_tier2_techlead');
  const s4 = getSceneTiming('scene4_tier4_security');
  const s5 = getSceneTiming('scene5_tier3_qr_ready');
  const s6 = getSceneTiming('scene6_gate_dashboard');
  const s7 = getSceneTiming('scene7_outro');

  const m1 = getSceneMeta('scene1_hook');
  const m2 = getSceneMeta('scene2_tier1_brief');
  const m3 = getSceneMeta('scene3_tier2_techlead');
  const m4 = getSceneMeta('scene4_tier4_security');
  const m5 = getSceneMeta('scene5_tier3_qr_ready');
  const m6 = getSceneMeta('scene6_gate_dashboard');
  const m7 = getSceneMeta('scene7_outro');

  // Split Scene 1: ~4.2s Executive Hook Slate -> Live Dashboard reveal
  const s1HookFrames = Math.min(Math.round(4.4 * fps), Math.round(s1.durationInFrames * 0.46));
  const s1DashFrames = Math.max(30, s1.durationInFrames - s1HookFrames);

  // Split Scene 5: 62% Technician Confirm + Rotating Pass QR -> 38% Tier 5 Fork-Join Gate Ready
  const s5aFrames = Math.round(s5.durationInFrames * 0.62);
  const s5bFrames = Math.max(30, s5.durationInFrames - s5aFrames);

  // Split Scene 6: 56% PIN Unlock + Badge Scan + Face-Match Modal -> 44% Live Dashboard + Roll-Call
  const s6aFrames = Math.round(s6.durationInFrames * 0.56);
  const s6bFrames = Math.max(30, s6.durationInFrames - s6aFrames);

  const z2: ZoomKeyframe[] = [
    { frame: 0, scale: 1.0, originX: 46, originY: 45 },
    { frame: Math.round(s2.durationInFrames * 0.55), scale: 1.03, originX: 46, originY: 45 },
    { frame: Math.round(s2.durationInFrames * 0.72), scale: 1.13, originX: 56, originY: 34 },
    { frame: s2.durationInFrames, scale: 1.15, originX: 56, originY: 34 },
  ];

  const z3: ZoomKeyframe[] = [
    { frame: 0, scale: 1.0, originX: 54, originY: 40 },
    { frame: Math.round(s3.durationInFrames * 0.35), scale: 1.08, originX: 55, originY: 36 },
    { frame: Math.round(s3.durationInFrames * 0.75), scale: 1.05, originX: 52, originY: 48 },
    { frame: s3.durationInFrames, scale: 1.12, originX: 55, originY: 34 },
  ];

  const z4: ZoomKeyframe[] = [
    { frame: 0, scale: 1.0, originX: 56, originY: 44 },
    { frame: Math.round(s4.durationInFrames * 0.35), scale: 1.11, originX: 56, originY: 48 },
    { frame: Math.round(s4.durationInFrames * 0.78), scale: 1.12, originX: 56, originY: 46 },
    { frame: s4.durationInFrames, scale: 1.14, originX: 56, originY: 38 },
  ];

  const z5a: ZoomKeyframe[] = [
    { frame: 0, scale: 1.0, originX: 54, originY: 42 },
    { frame: Math.round(s5aFrames * 0.50), scale: 1.06, originX: 54, originY: 42 },
    { frame: Math.round(s5aFrames * 0.68), scale: 1.18, originX: 50, originY: 50 },
    { frame: s5aFrames, scale: 1.22, originX: 50, originY: 50 },
  ];

  const z5b: ZoomKeyframe[] = [
    { frame: 0, scale: 1.04, originX: 58, originY: 36 },
    { frame: s5bFrames, scale: 1.15, originX: 64, originY: 34 },
  ];

  const z6a: ZoomKeyframe[] = [
    { frame: 0, scale: 1.0, originX: 54, originY: 45 },
    { frame: Math.round(s6aFrames * 0.60), scale: 1.05, originX: 54, originY: 45 },
    { frame: Math.round(s6aFrames * 0.76), scale: 1.15, originX: 50, originY: 50 },
    { frame: s6aFrames, scale: 1.18, originX: 50, originY: 50 },
  ];

  const z6b: ZoomKeyframe[] = [
    { frame: 0, scale: 1.0, originX: 52, originY: 36 },
    { frame: Math.round(s6bFrames * 0.55), scale: 1.07, originX: 52, originY: 38 },
    { frame: s6bFrames, scale: 1.10, originX: 50, originY: 48 },
  ];

  return (
    <AbsoluteFill style={{ backgroundColor: '#070b14' }}>
      {/* Subtle Corporate Ambient Music Bed */}
      <Audio src={staticFile(timing.ambientFile)} volume={ambientVolume} />

      {/* Per-Scene Studio Voiceover Audio Tracks */}
      {sceneTimings.map((st) => (
        <Sequence key={`vo-${st.id}`} from={st.startFrame + st.padStartFrames} durationInFrames={st.durationInFrames}>
          <Audio src={staticFile(st.audioFile)} volume={1.0} />
        </Sequence>
      ))}

      {/* ===================================================================== */}
      {/* SCENE 1: Executive Hook Slate -> Live RE_locate Gate Dashboard        */}
      {/* ===================================================================== */}
      <Sequence from={s1.startFrame} durationInFrames={s1.durationInFrames}>
        <AmbientBackdrop accent="brand" />
        <Sequence from={0} durationInFrames={s1HookFrames}>
          <IntroHookSlate
            brandName={storyboard.brandName}
            tagline={storyboard.tagline}
            durationInFrames={s1HookFrames}
          />
        </Sequence>
        <Sequence from={s1HookFrames - 6} durationInFrames={s1DashFrames + 6}>
          <TopHudBar
            brandName={storyboard.brandName}
            chapter={m1.chapter}
            headline={m1.headline}
            roleBadge={m1.roleBadge}
            roleTone={m1.roleTone as RoleTone}
          />
          <BrowserStage
            clipSrc="clips/scene1_hook.mp4"
            urlLabel="RE_locate · Gate Operations Dashboard"
            playbackRate={fitPlaybackRate('scene1_hook', (s1DashFrames + 6) / fps, 0.85, 1.5)}
            sceneDurationFrames={s1DashFrames + 6}
            zoomKeyframes={[
              { frame: 0, scale: 1.0, originX: 54, originY: 32 },
              { frame: s1DashFrames + 6, scale: 1.06, originX: 56, originY: 34 },
            ]}
          />
        </Sequence>
        <CaptionBar
          captionText={m1.captions}
          audioDurationFrames={Math.round(s1.audioDurationSec * fps)}
          padStartFrames={s1.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>

      {/* ===================================================================== */}
      {/* SCENE 2: Tier 1 Command — Project Manager Creates Event & Fork-Join   */}
      {/* ===================================================================== */}
      <Sequence from={s2.startFrame} durationInFrames={s2.durationInFrames}>
        <AmbientBackdrop accent="purple" />
        <TopHudBar
          brandName={storyboard.brandName}
          chapter={m2.chapter}
          headline={m2.headline}
          roleBadge={m2.roleBadge}
          roleTone={m2.roleTone as RoleTone}
        />
        <BrowserStage
          clipSrc="clips/scene2_tier1_brief.mp4"
          urlLabel="RE_locate · Create Event & 5-Tier Dispatch Flow"
          playbackRate={fitPlaybackRate('scene2_tier1_brief', s2.totalDurationSec, 0.9, 2.0)}
          sceneDurationFrames={s2.durationInFrames}
          zoomKeyframes={z2}
        />
        <CaptionBar
          captionText={m2.captions}
          audioDurationFrames={Math.round(s2.audioDurationSec * fps)}
          padStartFrames={s2.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>

      {/* ===================================================================== */}
      {/* SCENE 3: Parallel Track A — Technical Lead Approves & Assigns Crew    */}
      {/* ===================================================================== */}
      <Sequence from={s3.startFrame} durationInFrames={s3.durationInFrames}>
        <AmbientBackdrop accent="blue" />
        <TopHudBar
          brandName={storyboard.brandName}
          chapter={m3.chapter}
          headline={m3.headline}
          roleBadge={m3.roleBadge}
          roleTone={m3.roleTone as RoleTone}
        />
        <BrowserStage
          clipSrc="clips/scene3_tier2_techlead.mp4"
          urlLabel="RE_locate · Technical Lead Dispatch Deck (Tier 2)"
          playbackRate={fitPlaybackRate('scene3_tier2_techlead', s3.totalDurationSec, 0.9, 2.0)}
          sceneDurationFrames={s3.durationInFrames}
          zoomKeyframes={z3}
        />
        <CaptionBar
          captionText={m3.captions}
          audioDurationFrames={Math.round(s3.audioDurationSec * fps)}
          padStartFrames={s3.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>

      {/* ===================================================================== */}
      {/* SCENE 4: Parallel Track B — Security Manager Deploys Support Staff    */}
      {/* ===================================================================== */}
      <Sequence from={s4.startFrame} durationInFrames={s4.durationInFrames}>
        <AmbientBackdrop accent="amber" />
        <TopHudBar
          brandName={storyboard.brandName}
          chapter={m4.chapter}
          headline={m4.headline}
          roleBadge={m4.roleBadge}
          roleTone={m4.roleTone as RoleTone}
          extraPill="RUNS IN PARALLEL"
        />
        <BrowserStage
          clipSrc="clips/scene4_tier4_security.mp4"
          urlLabel="RE_locate · Security Manager Support Track (Tier 4)"
          playbackRate={fitPlaybackRate('scene4_tier4_security', s4.totalDurationSec, 0.9, 2.0)}
          sceneDurationFrames={s4.durationInFrames}
          zoomKeyframes={z4}
        />
        <CaptionBar
          captionText={m4.captions}
          audioDurationFrames={Math.round(s4.audioDurationSec * fps)}
          padStartFrames={s4.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>

      {/* ===================================================================== */}
      {/* SCENE 5: Tier 3 Crew Confirm & 30s Rotating QR -> Tier 5 Gate Ready   */}
      {/* ===================================================================== */}
      <Sequence from={s5.startFrame} durationInFrames={s5.durationInFrames}>
        <AmbientBackdrop accent="emerald" />
        <Sequence from={0} durationInFrames={s5aFrames}>
          <TopHudBar
            brandName={storyboard.brandName}
            chapter={m5.chapter}
            headline="Tier 3 · Crew Shift Confirmation & 30s Anti-Shadowing Pass QR"
            roleBadge="Technician Workspace · Tier 3"
            roleTone="emerald"
            extraPill="ROTATES EVERY 30s"
          />
          <BrowserStage
            clipSrc="clips/scene5a_tech_qr.mp4"
            urlLabel="RE_locate · Technician Workspace & Rotating Pass QR"
            playbackRate={fitPlaybackRate('scene5a_tech_qr', s5aFrames / fps, 0.85, 1.85)}
            sceneDurationFrames={s5aFrames}
            zoomKeyframes={z5a}
          />
        </Sequence>
        <Sequence from={s5aFrames} durationInFrames={s5bFrames}>
          <TopHudBar
            brandName={storyboard.brandName}
            chapter="05 · BOTH TRACKS JOINED"
            headline="Tier 5 Unlocked · Event Fully Staffed & Gate Ready ✓"
            roleBadge="Tier 5 · Readiness & Gate Sync"
            roleTone="emerald"
            extraPill="GATE READY ✓"
          />
          <BrowserStage
            clipSrc="clips/scene5b_tier5_ready.mp4"
            urlLabel="RE_locate · Dispatch Flow — Tier 5 Unlocked"
            playbackRate={fitPlaybackRate('scene5b_tier5_ready', s5bFrames / fps, 0.85, 2.0)}
            sceneDurationFrames={s5bFrames}
            zoomKeyframes={z5b}
          />
        </Sequence>
        <CaptionBar
          captionText={m5.captions}
          audioDurationFrames={Math.round(s5.audioDurationSec * fps)}
          padStartFrames={s5.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>

      {/* ===================================================================== */}
      {/* SCENE 6: PIN-Locked Gate Scan + Face-Match -> Live Dashboard & Muster */}
      {/* ===================================================================== */}
      <Sequence from={s6.startFrame} durationInFrames={s6.durationInFrames}>
        <AmbientBackdrop accent="indigo" />
        <Sequence from={0} durationInFrames={s6aFrames}>
          <TopHudBar
            brandName={storyboard.brandName}
            chapter={m6.chapter}
            headline="PIN-Protected Terminal · 1-Second Face-Match & Punctuality"
            roleBadge="Gate Terminal · #pane-kiosk"
            roleTone="indigo"
            extraPill="ACCESS GRANTED · ON TIME"
          />
          <BrowserStage
            clipSrc="clips/scene6a_gate_scan.mp4"
            urlLabel="RE_locate · PIN-Protected Gate Verification Terminal"
            startFromFrames={24}
            playbackRate={fitPlaybackRate('scene6a_gate_scan', s6aFrames / fps, 0.85, 2.4, 0.8)}
            sceneDurationFrames={s6aFrames}
            zoomKeyframes={z6a}
          />
        </Sequence>
        <Sequence from={s6aFrames} durationInFrames={s6bFrames}>
          <TopHudBar
            brandName={storyboard.brandName}
            chapter="06 · EXECUTIVE VISIBILITY"
            headline="Live On-Site Headcount, Activity Audit & Instant Roll-Call"
            roleBadge="Executive Dashboard · Live"
            roleTone="blue"
            extraPill="AUDIT-READY CSV"
          />
          <BrowserStage
            clipSrc="clips/scene6b_live_dashboard.mp4"
            urlLabel="RE_locate · Live Gate Dashboard & On-Site Roll-Call"
            playbackRate={fitPlaybackRate('scene6b_live_dashboard', s6bFrames / fps, 0.85, 2.2)}
            sceneDurationFrames={s6bFrames}
            zoomKeyframes={z6b}
          />
        </Sequence>
        <CaptionBar
          captionText={m6.captions}
          audioDurationFrames={Math.round(s6.audioDurationSec * fps)}
          padStartFrames={s6.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>

      {/* ===================================================================== */}
      {/* SCENE 7: Executive Closing Slate & Call to Action                     */}
      {/* ===================================================================== */}
      <Sequence from={s7.startFrame} durationInFrames={s7.durationInFrames}>
        <AmbientBackdrop accent="brand" />
        <OutroSlate
          brandName={storyboard.brandName}
          tagline={storyboard.tagline}
          ctaPrimary={storyboard.ctaPrimary}
          ctaSecondary={storyboard.ctaSecondary}
        />
        <CaptionBar
          captionText={m7.captions}
          audioDurationFrames={Math.round(s7.audioDurationSec * fps)}
          padStartFrames={s7.padStartFrames}
          globalFrame={globalFrame}
          totalFrames={totalFrames}
        />
      </Sequence>
    </AbsoluteFill>
  );
};
