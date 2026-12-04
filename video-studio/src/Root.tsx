import React from 'react';
import { Composition } from 'remotion';
import storyboard from '../config/storyboard.json';
import timing from '../config/timing.json';
import { SystemOverviewVideo } from './SystemOverviewVideo';

export const RemotionRoot: React.FC = () => {
  const fps = timing.fps || storyboard.fps || 30;
  const totalFrames = timing.totalFrames || 2700;

  return (
    <Composition
      id="SystemOverview"
      component={SystemOverviewVideo}
      durationInFrames={totalFrames}
      fps={fps}
      width={storyboard.width || 1920}
      height={storyboard.height || 1080}
    />
  );
};
