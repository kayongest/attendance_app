import React from 'react';
import {
  Img,
  OffthreadVideo,
  interpolate,
  spring,
  staticFile,
  useCurrentFrame,
  useVideoConfig,
} from 'remotion';

export type RoleTone = 'brand' | 'purple' | 'blue' | 'amber' | 'emerald' | 'indigo';

const TONE_MAP: Record<RoleTone, { bg: string; border: string; text: string; dot: string; glow: string }> = {
  brand: {
    bg: 'rgba(99, 102, 241, 0.16)',
    border: 'rgba(129, 140, 248, 0.45)',
    text: '#e0e7ff',
    dot: '#818cf8',
    glow: 'rgba(99, 102, 241, 0.25)',
  },
  purple: {
    bg: 'rgba(139, 92, 246, 0.18)',
    border: 'rgba(167, 139, 250, 0.48)',
    text: '#ede9fe',
    dot: '#a78bfa',
    glow: 'rgba(139, 92, 246, 0.25)',
  },
  blue: {
    bg: 'rgba(37, 99, 235, 0.20)',
    border: 'rgba(96, 165, 250, 0.50)',
    text: '#dbeafe',
    dot: '#60a5fa',
    glow: 'rgba(59, 130, 246, 0.24)',
  },
  amber: {
    bg: 'rgba(217, 119, 6, 0.20)',
    border: 'rgba(251, 191, 36, 0.52)',
    text: '#fef3c7',
    dot: '#fbbf24',
    glow: 'rgba(245, 158, 11, 0.24)',
  },
  emerald: {
    bg: 'rgba(5, 150, 105, 0.20)',
    border: 'rgba(52, 211, 153, 0.52)',
    text: '#d1fae5',
    dot: '#34d399',
    glow: 'rgba(16, 185, 129, 0.24)',
  },
  indigo: {
    bg: 'rgba(79, 70, 229, 0.22)',
    border: 'rgba(129, 140, 248, 0.52)',
    text: '#e0e7ff',
    dot: '#818cf8',
    glow: 'rgba(99, 102, 241, 0.26)',
  },
};

export const FONT_STACK =
  '"Inter", "Segoe UI", -apple-system, BlinkMacSystemFont, Roboto, Helvetica, Arial, sans-serif';

export const AmbientBackdrop: React.FC<{ accent?: RoleTone }> = ({ accent = 'brand' }) => {
  const frame = useCurrentFrame();
  const tone = TONE_MAP[accent] || TONE_MAP.brand;
  const driftX = Math.sin(frame / 75) * 45;
  const driftY = Math.cos(frame / 90) * 30;

  return (
    <div
      style={{
        position: 'absolute',
        inset: 0,
        background: 'linear-gradient(145deg, #070b14 0%, #0d1424 52%, #0a1020 100%)',
        overflow: 'hidden',
      }}
    >
      <div
        style={{
          position: 'absolute',
          width: 980,
          height: 980,
          borderRadius: '50%',
          top: -360 + driftY,
          left: -180 + driftX,
          background: `radial-gradient(circle, ${tone.glow} 0%, rgba(15, 23, 42, 0) 70%)`,
          filter: 'blur(36px)',
        }}
      />
      <div
        style={{
          position: 'absolute',
          width: 820,
          height: 820,
          borderRadius: '50%',
          bottom: -340 - driftY,
          right: -120 - driftX,
          background: 'radial-gradient(circle, rgba(37, 99, 235, 0.20) 0%, rgba(15, 23, 42, 0) 70%)',
          filter: 'blur(40px)',
        }}
      />
      <div
        style={{
          position: 'absolute',
          inset: 0,
          backgroundImage:
            'radial-gradient(rgba(148, 163, 184, 0.08) 1px, transparent 1px)',
          backgroundSize: '36px 36px',
          opacity: 0.45,
        }}
      />
    </div>
  );
};

export const TopHudBar: React.FC<{
  brandName: string;
  chapter: string;
  headline: string;
  roleBadge: string;
  roleTone: RoleTone;
  extraPill?: string;
}> = ({ brandName, chapter, headline, roleBadge, roleTone, extraPill }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const enter = spring({ frame, fps, config: { damping: 18, stiffness: 150 } });
  const tone = TONE_MAP[roleTone] || TONE_MAP.brand;

  return (
    <div
      style={{
        position: 'absolute',
        top: 0,
        left: 0,
        right: 0,
        height: 76,
        padding: '0 44px',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'space-between',
        zIndex: 30,
        opacity: enter,
        transform: `translateY(${interpolate(enter, [0, 1], [-14, 0])}px)`,
      }}
    >
      {/* Left: Brand + Chapter + Headline */}
      <div style={{ display: 'flex', alignItems: 'center', gap: 16, minWidth: 0 }}>
        <div
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: 10,
            padding: '6px 14px 6px 8px',
            borderRadius: 12,
            background: 'rgba(15, 23, 42, 0.78)',
            border: '1px solid rgba(148, 163, 184, 0.22)',
          }}
        >
          <Img
            src={staticFile('logo.png')}
            style={{ width: 26, height: 26, objectFit: 'contain', borderRadius: 6 }}
          />
          <span
            style={{
              fontFamily: FONT_STACK,
              fontWeight: 800,
              fontSize: 17,
              letterSpacing: '-0.02em',
              color: '#f8fafc',
            }}
          >
            {brandName}
          </span>
        </div>

        <span
          style={{
            fontFamily: FONT_STACK,
            fontSize: 12.5,
            fontWeight: 800,
            letterSpacing: '0.08em',
            color: tone.dot,
            background: tone.bg,
            border: `1px solid ${tone.border}`,
            borderRadius: 999,
            padding: '5px 12px',
            whiteSpace: 'nowrap',
          }}
        >
          {chapter}
        </span>

        <span
          style={{
            fontFamily: FONT_STACK,
            fontSize: 17,
            fontWeight: 600,
            color: '#e2e8f0',
            letterSpacing: '-0.01em',
            whiteSpace: 'nowrap',
            overflow: 'hidden',
            textOverflow: 'ellipsis',
          }}
        >
          {headline}
        </span>
      </div>

      {/* Right: Role Pill (+ optional simultaneous pill) */}
      <div style={{ display: 'flex', alignItems: 'center', gap: 10, flexShrink: 0 }}>
        {extraPill ? (
          <div
            style={{
              display: 'inline-flex',
              alignItems: 'center',
              gap: 7,
              padding: '7px 14px',
              borderRadius: 999,
              background: 'rgba(16, 185, 129, 0.16)',
              border: '1px solid rgba(52, 211, 153, 0.5)',
              color: '#a7f3d0',
              fontFamily: FONT_STACK,
              fontSize: 13.5,
              fontWeight: 700,
              letterSpacing: '0.02em',
            }}
          >
            <span>⚡</span>
            <span>{extraPill}</span>
          </div>
        ) : null}

        <div
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: 9,
            padding: '7px 16px',
            borderRadius: 999,
            background: tone.bg,
            border: `1px solid ${tone.border}`,
            color: tone.text,
            fontFamily: FONT_STACK,
            fontSize: 14,
            fontWeight: 700,
            boxShadow: `0 6px 20px ${tone.glow}`,
          }}
        >
          <span
            style={{
              width: 9,
              height: 9,
              borderRadius: '50%',
              background: tone.dot,
              boxShadow: `0 0 10px ${tone.dot}`,
            }}
          />
          <span>{roleBadge}</span>
        </div>
      </div>
    </div>
  );
};

export interface ZoomKeyframe {
  frame: number;
  scale: number;
  originX: number; // percentage 0..100
  originY: number; // percentage 0..100
}

export const BrowserStage: React.FC<{
  clipSrc: string;
  playbackRate?: number;
  startFromFrames?: number;
  zoomKeyframes?: ZoomKeyframe[];
  urlLabel: string;
  sceneDurationFrames: number;
}> = ({
  clipSrc,
  playbackRate = 1,
  startFromFrames = 0,
  zoomKeyframes,
  urlLabel,
  sceneDurationFrames,
}) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();

  const enter = spring({ frame, fps, config: { damping: 20, stiffness: 130 } });
  const exitOpacity = interpolate(
    frame,
    [Math.max(0, sceneDurationFrames - 10), sceneDurationFrames],
    [1, 0],
    { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' }
  );

  // Smooth zoom & focal-point interpolation
  let scale = 1;
  let originX = 50;
  let originY = 50;
  if (zoomKeyframes && zoomKeyframes.length >= 2) {
    const framesArr = zoomKeyframes.map((k) => k.frame);
    scale = interpolate(
      frame,
      framesArr,
      zoomKeyframes.map((k) => k.scale),
      { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' }
    );
    originX = interpolate(
      frame,
      framesArr,
      zoomKeyframes.map((k) => k.originX),
      { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' }
    );
    originY = interpolate(
      frame,
      framesArr,
      zoomKeyframes.map((k) => k.originY),
      { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' }
    );
  }

  // Browser card sits cleanly between Top HUD (76px) and Bottom Caption Strip (102px)
  // Available height = 1080 - 76 - 102 = 902px; 16:9 viewport inside chrome = 1528 x 860 + 34px chrome = 894px
  const frameWidth = 1536;
  const videoHeight = 864;

  return (
    <div
      style={{
        position: 'absolute',
        top: 78,
        left: 0,
        right: 0,
        display: 'flex',
        justifyContent: 'center',
        alignItems: 'flex-start',
        opacity: enter * exitOpacity,
        transform: `translateY(${interpolate(enter, [0, 1], [18, 0])}px) scale(${interpolate(enter, [0, 1], [0.985, 1])})`,
        zIndex: 20,
      }}
    >
      <div
        style={{
          width: frameWidth,
          borderRadius: 16,
          overflow: 'hidden',
          background: '#0f172a',
          border: '1px solid rgba(148, 163, 184, 0.26)',
          boxShadow:
            '0 28px 80px rgba(0, 0, 0, 0.62), 0 0 0 1px rgba(255, 255, 255, 0.06) inset',
        }}
      >
        {/* Minimal Browser Top Chrome */}
        <div
          style={{
            height: 34,
            background: '#111827',
            borderBottom: '1px solid rgba(148, 163, 184, 0.16)',
            padding: '0 14px',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'space-between',
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: 7 }}>
            <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#ef4444', opacity: 0.85 }} />
            <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#f59e0b', opacity: 0.85 }} />
            <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#10b981', opacity: 0.85 }} />
          </div>
          <div
            style={{
              fontFamily: FONT_STACK,
              fontSize: 12,
              fontWeight: 600,
              color: '#94a3b8',
              background: 'rgba(255, 255, 255, 0.05)',
              border: '1px solid rgba(148, 163, 184, 0.14)',
              borderRadius: 6,
              padding: '2px 14px',
              letterSpacing: '0.01em',
            }}
          >
            {urlLabel}
          </div>
          <div style={{ width: 52, textAlign: 'right', fontFamily: FONT_STACK, fontSize: 11, fontWeight: 700, color: '#34d399' }}>
            ● LIVE
          </div>
        </div>

        {/* Video Viewport with Smooth Focus Zoom */}
        <div
          style={{
            width: frameWidth,
            height: videoHeight,
            overflow: 'hidden',
            position: 'relative',
            background: '#f8fafc',
          }}
        >
          <OffthreadVideo
            src={staticFile(clipSrc)}
            startFrom={startFromFrames}
            playbackRate={playbackRate}
            muted
            style={{
              width: '100%',
              height: '100%',
              objectFit: 'cover',
              transform: `scale(${scale})`,
              transformOrigin: `${originX}% ${originY}%`,
            }}
          />
        </div>
      </div>
    </div>
  );
};

export const CaptionBar: React.FC<{
  captionText: string;
  audioDurationFrames: number;
  padStartFrames: number;
  globalFrame: number;
  totalFrames: number;
}> = ({ captionText, audioDurationFrames, padStartFrames, globalFrame, totalFrames }) => {
  const frame = useCurrentFrame();

  // Split into sentence chunks weighted by character length so captions stay crisp & 1-2 lines max
  const sentences = captionText.match(/[^.!?]+[.!?]+/g)?.map((s) => s.trim()).filter(Boolean) || [captionText];
  const totalChars = sentences.reduce((acc, s) => acc + s.length, 0) || 1;

  const speechFrame = Math.max(0, frame - padStartFrames);
  let activeSentence = sentences[0] || captionText;
  let cursor = 0;
  for (let i = 0; i < sentences.length; i++) {
    const shareFrames = (sentences[i].length / totalChars) * Math.max(1, audioDurationFrames);
    if (speechFrame >= cursor && (speechFrame < cursor + shareFrames || i === sentences.length - 1)) {
      activeSentence = sentences[i];
      break;
    }
    cursor += shareFrames;
  }

  const fadeIn = interpolate(frame, [Math.max(0, padStartFrames - 4), padStartFrames + 6], [0, 1], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
  });
  const progressPct = Math.min(100, Math.max(0, (globalFrame / Math.max(1, totalFrames)) * 100));

  return (
    <>
      <div
        style={{
          position: 'absolute',
          bottom: 14,
          left: 0,
          right: 0,
          height: 76,
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          padding: '0 80px',
          zIndex: 40,
          opacity: fadeIn,
        }}
      >
        <div
          style={{
            maxWidth: 1380,
            padding: '11px 28px',
            borderRadius: 12,
            background: 'rgba(9, 14, 26, 0.86)',
            border: '1px solid rgba(148, 163, 184, 0.22)',
            boxShadow: '0 10px 30px rgba(0, 0, 0, 0.45)',
            fontFamily: FONT_STACK,
            fontSize: 22,
            fontWeight: 500,
            lineHeight: 1.38,
            color: '#f8fafc',
            textAlign: 'center',
            letterSpacing: '-0.005em',
          }}
        >
          {activeSentence}
        </div>
      </div>

      {/* Bottom 4px Executive Progress Bar */}
      <div
        style={{
          position: 'absolute',
          bottom: 0,
          left: 0,
          right: 0,
          height: 4,
          background: 'rgba(148, 163, 184, 0.16)',
          zIndex: 50,
        }}
      >
        <div
          style={{
            width: `${progressPct}%`,
            height: '100%',
            background: 'linear-gradient(90deg, #6366f1 0%, #3b82f6 55%, #10b981 100%)',
          }}
        />
      </div>
    </>
  );
};

export const IntroHookSlate: React.FC<{
  brandName: string;
  tagline: string;
  durationInFrames: number;
}> = ({ brandName, tagline, durationInFrames }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();

  const logoIn = spring({ frame, fps, config: { damping: 16, stiffness: 130 } });
  const cardsIn = spring({ frame: Math.max(0, frame - 18), fps, config: { damping: 18, stiffness: 120 } });
  const strikeProgress = interpolate(frame, [62, 84], [0, 1], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
  });
  const fadeOut = interpolate(frame, [durationInFrames - 14, durationInFrames], [1, 0], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
  });

  const painPoints = [
    { icon: '📋', title: 'Paper Sign-In Sheets', issue: 'Buddy-punching & zero real-time headcount' },
    { icon: '💬', title: 'Scattered Group Chats', issue: 'Unclear crew confirmations & handoff delays' },
    { icon: '⏱️', title: 'Missed Call Times', issue: 'Late riggers & techs stalling live show load-in' },
  ];

  return (
    <div
      style={{
        position: 'absolute',
        inset: 0,
        display: 'flex',
        flexDirection: 'column',
        alignItems: 'center',
        justifyContent: 'center',
        padding: '0 110px 70px 110px',
        zIndex: 25,
        opacity: fadeOut,
      }}
    >
      {/* Brand Lockup */}
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          gap: 18,
          marginBottom: 24,
          opacity: logoIn,
          transform: `translateY(${interpolate(logoIn, [0, 1], [24, 0])}px)`,
        }}
      >
        <div
          style={{
            width: 68,
            height: 68,
            borderRadius: 18,
            background: 'rgba(15, 23, 42, 0.9)',
            border: '1px solid rgba(129, 140, 248, 0.45)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            boxShadow: '0 16px 40px rgba(99, 102, 241, 0.35)',
          }}
        >
          <Img src={staticFile('logo.png')} style={{ width: 46, height: 46, objectFit: 'contain' }} />
        </div>
        <div>
          <div
            style={{
              fontFamily: FONT_STACK,
              fontSize: 54,
              fontWeight: 900,
              letterSpacing: '-0.03em',
              color: '#ffffff',
              lineHeight: 1.05,
            }}
          >
            {brandName}
          </div>
          <div
            style={{
              fontFamily: FONT_STACK,
              fontSize: 18,
              fontWeight: 600,
              color: '#93c5fd',
              marginTop: 4,
              letterSpacing: '0.02em',
            }}
          >
            {tagline}
          </div>
        </div>
      </div>

      {/* Main Executive Hook Title */}
      <div
        style={{
          fontFamily: FONT_STACK,
          fontSize: 44,
          fontWeight: 800,
          color: '#f8fafc',
          textAlign: 'center',
          maxWidth: 1220,
          lineHeight: 1.18,
          letterSpacing: '-0.025em',
          marginBottom: 42,
          opacity: logoIn,
        }}
      >
        Live Event Operations Demand More Than Spreadsheets &amp; Chat Threads.
      </div>

      {/* 3 Pain Point Cards that softly dim/strike as RE_locate takes over */}
      <div
        style={{
          display: 'grid',
          gridTemplateColumns: 'repeat(3, 1fr)',
          gap: 24,
          width: '100%',
          maxWidth: 1320,
          opacity: cardsIn,
          transform: `translateY(${interpolate(cardsIn, [0, 1], [28, 0])}px)`,
        }}
      >
        {painPoints.map((p, idx) => (
          <div
            key={p.title}
            style={{
              position: 'relative',
              background: 'rgba(15, 23, 42, 0.78)',
              border: '1px solid rgba(248, 113, 113, 0.32)',
              borderRadius: 18,
              padding: '26px 26px',
              boxShadow: '0 20px 44px rgba(0, 0, 0, 0.36)',
              opacity: interpolate(strikeProgress, [0, 1], [1, 0.58]),
            }}
          >
            <div style={{ fontSize: 30, marginBottom: 12 }}>{p.icon}</div>
            <div
              style={{
                fontFamily: FONT_STACK,
                fontSize: 22,
                fontWeight: 800,
                color: '#fecaca',
                marginBottom: 8,
                textDecoration: strikeProgress > 0.45 ? 'line-through' : 'none',
              }}
            >
              {p.title}
            </div>
            <div style={{ fontFamily: FONT_STACK, fontSize: 16, color: '#94a3b8', lineHeight: 1.45 }}>
              {p.issue}
            </div>
            <div
              style={{
                position: 'absolute',
                top: 18,
                right: 18,
                fontFamily: FONT_STACK,
                fontSize: 12,
                fontWeight: 800,
                color: '#fca5a5',
                background: 'rgba(239, 68, 68, 0.16)',
                border: '1px solid rgba(248, 113, 113, 0.35)',
                borderRadius: 999,
                padding: '3px 10px',
              }}
            >
              0{idx + 1} · RISK
            </div>
          </div>
        ))}
      </div>
    </div>
  );
};

export const OutroSlate: React.FC<{
  brandName: string;
  tagline: string;
  ctaPrimary: string;
  ctaSecondary: string;
}> = ({ brandName, tagline, ctaPrimary, ctaSecondary }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();

  const mainIn = spring({ frame, fps, config: { damping: 18, stiffness: 120 } });
  const pillarsIn = spring({ frame: Math.max(0, frame - 14), fps, config: { damping: 18, stiffness: 120 } });
  const ctaIn = spring({ frame: Math.max(0, frame - 28), fps, config: { damping: 16, stiffness: 130 } });

  const pillars = [
    {
      badge: 'DISPATCH',
      title: '5-Tier Fork-Join Workflow',
      desc: 'Parallel Technical & Security tracks with role-isolated approvals',
      color: '#a78bfa',
    },
    {
      badge: 'SECURITY',
      title: '30s Anti-Shadowing QR',
      desc: 'Rotating cryptographic pass + PIN-locked face-match gates',
      color: '#34d399',
    },
    {
      badge: 'VISIBILITY',
      title: 'Live Roll-Call & Audit CSV',
      desc: 'Real-time on-site headcount, On-Time/Late scoring & exports',
      color: '#60a5fa',
    },
  ];

  return (
    <div
      style={{
        position: 'absolute',
        inset: 0,
        display: 'flex',
        flexDirection: 'column',
        alignItems: 'center',
        justifyContent: 'center',
        padding: '0 110px 80px 110px',
        zIndex: 25,
      }}
    >
      {/* Brand Mark */}
      <div
        style={{
          display: 'flex',
          alignItems: 'center',
          gap: 18,
          marginBottom: 22,
          opacity: mainIn,
          transform: `scale(${interpolate(mainIn, [0, 1], [0.92, 1])})`,
        }}
      >
        <div
          style={{
            width: 74,
            height: 74,
            borderRadius: 20,
            background: 'rgba(15, 23, 42, 0.92)',
            border: '1px solid rgba(129, 140, 248, 0.5)',
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
            boxShadow: '0 20px 50px rgba(99, 102, 241, 0.38)',
          }}
        >
          <Img src={staticFile('logo.png')} style={{ width: 50, height: 50, objectFit: 'contain' }} />
        </div>
        <div
          style={{
            fontFamily: FONT_STACK,
            fontSize: 64,
            fontWeight: 900,
            letterSpacing: '-0.035em',
            color: '#ffffff',
          }}
        >
          {brandName}
        </div>
      </div>

      <div
        style={{
          fontFamily: FONT_STACK,
          fontSize: 42,
          fontWeight: 800,
          color: '#f8fafc',
          textAlign: 'center',
          letterSpacing: '-0.02em',
          marginBottom: 10,
          opacity: mainIn,
        }}
      >
        From Initial Brief to Final Check-Out.
      </div>
      <div
        style={{
          fontFamily: FONT_STACK,
          fontSize: 21,
          fontWeight: 500,
          color: '#94a3b8',
          textAlign: 'center',
          marginBottom: 42,
          opacity: mainIn,
        }}
      >
        {tagline}
      </div>

      {/* 3 Pillars */}
      <div
        style={{
          display: 'grid',
          gridTemplateColumns: 'repeat(3, 1fr)',
          gap: 22,
          width: '100%',
          maxWidth: 1320,
          marginBottom: 42,
          opacity: pillarsIn,
          transform: `translateY(${interpolate(pillarsIn, [0, 1], [24, 0])}px)`,
        }}
      >
        {pillars.map((p) => (
          <div
            key={p.title}
            style={{
              background: 'rgba(15, 23, 42, 0.80)',
              border: '1px solid rgba(148, 163, 184, 0.22)',
              borderRadius: 18,
              padding: '24px 26px',
              boxShadow: '0 18px 42px rgba(0, 0, 0, 0.34)',
            }}
          >
            <div
              style={{
                fontFamily: FONT_STACK,
                fontSize: 12,
                fontWeight: 800,
                letterSpacing: '0.1em',
                color: p.color,
                marginBottom: 8,
              }}
            >
              ● {p.badge}
            </div>
            <div
              style={{
                fontFamily: FONT_STACK,
                fontSize: 22,
                fontWeight: 800,
                color: '#f8fafc',
                marginBottom: 6,
              }}
            >
              {p.title}
            </div>
            <div
              style={{
                fontFamily: FONT_STACK,
                fontSize: 15.5,
                color: '#94a3b8',
                lineHeight: 1.45,
              }}
            >
              {p.desc}
            </div>
          </div>
        ))}
      </div>

      {/* Closing CTA Pill */}
      <div
        style={{
          display: 'inline-flex',
          alignItems: 'center',
          gap: 14,
          padding: '15px 34px',
          borderRadius: 999,
          background: 'linear-gradient(90deg, #4f46e5 0%, #2563eb 100%)',
          color: '#ffffff',
          fontFamily: FONT_STACK,
          fontSize: 22,
          fontWeight: 800,
          letterSpacing: '-0.01em',
          boxShadow: '0 18px 44px rgba(79, 70, 229, 0.48)',
          opacity: ctaIn,
          transform: `scale(${interpolate(ctaIn, [0, 1], [0.92, 1])})`,
        }}
      >
        <span>{ctaPrimary}</span>
        <span style={{ opacity: 0.7 }}>·</span>
        <span style={{ fontWeight: 600, fontSize: 17, opacity: 0.94 }}>{ctaSecondary}</span>
      </div>
    </div>
  );
};
