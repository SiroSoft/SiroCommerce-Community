# Marketing intro video (Remotion)

Composition `Intro` (1280×720, 30fps, 22s) built from real screenshots of the
live demo storefront in `public/`. Text is English; numbers match the landing
proof section (52 plugins / 49 published / 18 presets / 879 OpenAPI operations).

Render (writes `../public/media/intro.mp4`, `intro.webm`, `intro-poster.webp`):

```bash
npm install
npm run render
```

Set `REMOTION_BROWSER_EXECUTABLE` to reuse an existing Chromium instead of
letting Remotion download one. This folder is intentionally not an npm
workspace member, so the monorepo root lockfile is untouched.
