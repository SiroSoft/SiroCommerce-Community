import { Composition, registerRoot } from "remotion";
import React from "react";
import { Intro } from "./Intro";

const Root: React.FC = () =>
  React.createElement(Composition, {
    id: "Intro",
    component: Intro,
    durationInFrames: 660,
    fps: 30,
    width: 1280,
    height: 720,
  });

registerRoot(Root);
