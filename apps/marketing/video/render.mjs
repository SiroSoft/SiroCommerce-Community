// Renders the marketing intro from real demo screenshots.
// Outputs: ../public/media/intro.mp4, intro.webm, intro-poster.webp
import { bundle } from "@remotion/bundler";
import { renderMedia, renderStill, selectComposition } from "@remotion/renderer";
import { execFileSync } from "node:child_process";
import { existsSync, mkdirSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const here = path.dirname(fileURLToPath(import.meta.url));
const outDir = path.join(here, "..", "public", "media");
mkdirSync(outDir, { recursive: true });

// Prefer a system/Playwright Chromium so render does not download one.
const candidates = [
  process.env.REMOTION_BROWSER_EXECUTABLE,
  path.join(process.env.HOME ?? "", ".cache/ms-playwright/chromium-1243/chrome-linux64/chrome"),
  "/usr/bin/chromium",
  "/usr/bin/chromium-browser",
  "/usr/bin/google-chrome",
].filter(Boolean);
const browserExecutable = candidates.find((p) => existsSync(p));
console.log("browser:", browserExecutable ?? "(remotion default)");

const serveUrl = await bundle({ entryPoint: path.join(here, "src/index.ts") });
const composition = await selectComposition({ serveUrl, id: "Intro", browserExecutable });

for (const [codec, file] of [["h264", "intro.mp4"], ["vp9", "intro.webm"]]) {
  const outputLocation = path.join(outDir, file);
  await renderMedia({
    composition,
    serveUrl,
    codec,
    outputLocation,
    browserExecutable,
    crf: codec === "h264" ? 26 : 34,
    pixelFormat: "yuv420p",
    muted: true,
    concurrency: 2,
    jpegQuality: 80,
    onProgress: ({ progress }) => { if (Math.round(progress*100) % 10 === 0) console.log(codec, Math.round(progress*100)+"%"); },
  });
  console.log("wrote", outputLocation);
}

const posterPng = path.join(outDir, "intro-poster.png");
await renderStill({ composition, serveUrl, output: posterPng, frame: 90, browserExecutable });
execFileSync("ffmpeg", ["-y", "-i", posterPng, "-vf", "scale=1280:-2", "-quality", "80", path.join(outDir, "intro-poster.webp")], { stdio: "inherit" });
execFileSync("rm", [posterPng]);
console.log("wrote poster");
