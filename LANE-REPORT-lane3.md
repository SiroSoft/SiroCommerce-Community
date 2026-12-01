# LANE REPORT — T2: webfonts via next/font (storefront)

- **Branch:** `fix/t2-webfonts` (worktree `~/workspace/siro-commerce/worktrees/beat-lane3-t2`)
- **Base:** `origin/main` `e7e1ed4` (PR #14 merge, re-verified with `git fetch origin` + `git log origin/main -1` before starting — main had not moved)
- **Date:** 1 Dec 2026, ~08:45–02:15 ICT
- **Scope:** `apps/storefront` only. No backend, no `deploy/**`, no other app touched.
- **Status:** DONE — all gates green (tsc 0, theme/font vitest 31/31,
  full storefront vitest 868/868, lint 0, build 0, live font probe
  10/10 PASS).

## 1. What changed

Theme audit finding M4: no webfont ever loaded — Bodoni/Didot fell back to
Times, Source Sans 3 / Nunito fell back to system sans. The storefront now
self-hosts all four families with `next/font/google` (downloaded at build
time, served from `/_next/static/media`, zero runtime requests to Google).

**New files**

- `apps/storefront/src/theme/fonts.ts` — the four `next/font/google`
  loaders (server-only import; root layout only). Each exposes a CSS
  variable; `storefrontFontVariables` joins all four classes.
- `apps/storefront/src/theme/webfont-stacks.ts` — pure string mapping
  (no `next/font` import, so it stays importable from the client-side
  `ThemeProvider` chain): rewrites a theme font stack so the webfont
  variable resolves first, e.g.
  `"Bodoni 72", "Didot", …` →
  `var(--font-bodoni-moda, "Bodoni Moda"), "Bodoni 72", "Didot", …`.
  Unknown families pass through untouched; the `var()` fallback keeps the
  pre-T2 behaviour if the variable class is ever missing.
- `apps/storefront/src/__tests__/webfont-stacks.test.ts` — 7 tests for the
  mapping + `themeCss` integration.

**Edited files**

- `apps/storefront/src/theme/theme-css.ts` — `themeCss()` now runs both
  stacks through `resolveWebfontStack()` before emitting
  `--theme-font-display` / `--theme-font-body`.
- `apps/storefront/src/app/layout.tsx` — `<html>` gains
  `className={storefrontFontVariables}`.

No `theme.json`, backend preset, or `globals.css` change: the mapping is
runtime, driven by the stack strings the config already carries, so the
preset ↔ `theme.json` reconciliation the audit verified stays exact.

## 2. Per-theme font mapping

| Theme | Display stack (theme.json) | Webfont loaded | Body stack | Webfont loaded |
|---|---|---|---|---|
| fashion | `"Bodoni 72", "Didot", …` | **Bodoni Moda** 400/500/600/700 | `"Inter", …` | **Inter** 400/500/600/700 |
| pharmacy | `"Source Sans 3", …` | **Source Sans 3** 400/600/700 | `"Inter", …` | **Inter** 400/500/600/700 |
| fnb | `"Nunito", …` | **Nunito** 400/600/700/800 | `"Inter", …` | **Inter** 400/500/600/700 |
| atelier-noir | `"Bodoni 72", "Didot", …` | **Bodoni Moda** 400/500/600/700 | `"Inter", …` | **Inter** 400/500/600/700 |
| apothecary-calm | `"Source Sans 3", …` | **Source Sans 3** 400/600/700 | `"Inter", …` | **Inter** 400/500/600/700 |

Substitutions: "Bodoni 72" and "Didot" are **not on Google Fonts** — Bodoni
Moda is the closest Google Didone and stands in for both. All other
families are the same family, self-hosted. Subsets: `latin` +
`vietnamese` for Inter / Nunito / Source Sans 3 (the storefront ships
`en/vi/ja/de/zh` locales — without the vietnamese subset, Vietnamese copy
would fall back to a system sans); Bodoni Moda has no vietnamese subset,
so it carries `latin` + `latin-ext`. No italics: the storefront CSS uses
no `font-style: italic`.

## 3. Verification (real Chromium, Playwright)

Rig: stub API (`beat-lane3-t2-rig/stub-api.cjs`, adapted from the theme
audit — serves `/api/storefront/config` + `/api/storefront/theme-presets`
from the 5 real `theme.json` packages) on 127.0.0.1:3220; storefront
`next dev --hostname 127.0.0.1 --port 3103` with
`NEXT_PUBLIC_STOREFRONT_TEST_MODE=true`,
`STOREFRONT_CATALOG_SOURCE=fixture`,
`NEXT_PUBLIC_STOREFRONT_API_BASE_URL=http://127.0.0.1:3220` and the scope
vars (`STORE_ID=store-a`, `CHANNEL_ID=web`, `LOCALE=en`, `CURRENCY=USD`).
Probe: `beat-lane3-t2-rig/probe-fonts.mjs`.

**Result: 10/10 PASS** — all 5 themes × desktop 1440 + mobile 390, in
published mode (the theme served as the published config):

- `document.fonts.check()` true for the display face (400) and the body
  face (400 + 600) on every theme/viewport; `h1` computed `font-family`
  starts with the webfont (e.g. fashion:
  `"Bodoni Moda", "Bodoni Moda Fallback", "Bodoni 72", Didot, …`);
  `--theme-font-display` / `--theme-font-body` computed values resolve to
  the webfont variables; all four `--font-*` variables are set on `<html>`.
- Every woff2 request (9 per page load) is a same-origin
  `/_next/static/media/*.woff2` URL returning 200.
- **Zero** browser requests to `fonts.googleapis.com` /
  `fonts.gstatic.com` on any page.
- No horizontal overflow on any theme/viewport (`scrollWidth ==
  viewportWidth`).

A second probe (`/tmp/t2-load700.mjs`, not kept) forced
`document.fonts.load()` for the 500/600/700 display weights and 700 Inter
on all 5 themes: all `check()` true afterwards — the bold weights are
served on demand, not missing. (The first probe's `displayCheckBold:
false` only meant the 700 face had not been fetched yet, because nothing
on the homepage renders the display face at 700.)

**Before state:** the theme audit's `measurements.json` (30 Nov) is the
before evidence — every theme rendered its display stack as a system
font. After shots below are directly comparable to the audit's
`published-<theme>-home-desktop.png` shots.

**Screenshots** (`~/workspace/siro-commerce/ui-audit-shots/beat-lane3-t2/`):
`after-theme-<key>-desktop.png`, `after-theme-<key>-mobile.png` (viewport)
and `after-theme-<key>-desktop-full.png` /
`after-theme-<key>-mobile-full.png` (full page) for all 5 themes, plus
`font-measurements.json` (per-theme computed families, loaded faces,
woff2/Google/failed request lists). Visually confirmed: fashion's H1
renders as a Didone (Bodoni Moda), fnb's wordmark/H1 as rounded Nunito,
distinct per theme; no clipped text or overlap introduced by the change
(the consent banner overlapping the hero bottom is pre-existing behaviour,
not font-related).

**Known pre-existing 404 (NOT introduced by this lane):**
`apothecary-calm-2.jpg` 404s on both viewports — audit finding H4 (Pro
theme preview images `-2`/`-3` missing on disk). Unrelated to fonts.

## 4. Build / self-hosting proof

- `npm run build` (`apps/storefront`): **exit 0**.
- Built output: 23 woff2 files under `.next/static/media/`; the emitted
  CSS chunk holds **89 `@font-face` rules** — Bodoni Moda 400/500/600/700,
  Source Sans 3 400/600/700, Inter 400/500/600/700, Nunito
  400/600/700/800, every `src: url()` a relative `../media/*.woff2`
  (the other 4 rules are next/font's metric-compatible `local(...)`
  fallback faces — expected, not external fetches).
- `grep -r "fonts.googleapis.com|fonts.gstatic.com" .next/` → **zero
  hits** anywhere in the built output.
- Google Fonts was reachable from this VM at build time
  (`fonts.googleapis.com/css2` → HTTP 200), so the build-time download
  is real, not faked.

## 5. Gates

| Gate | Command | Result |
|---|---|---|
| Typecheck | `npx tsc --noEmit` (apps/storefront) | **exit 0** |
| Theme/font vitest | `npx vitest run src/__tests__/theme-config.test.ts src/__tests__/webfont-stacks.test.ts src/__tests__/theme-admin.test.tsx src/__tests__/design-system-css.test.ts` | **31/31 passed** (7 new webfont tests included) |
| Lint | `npm run lint` (apps/storefront) | **exit 0** — source boundary check passed (391 files) |
| Build | `npm run build` (apps/storefront) | **exit 0** (see §4) |
| Full storefront vitest | `npm test` (apps/storefront) | **868/868 passed, 116/116 files** (see note below) |

**Full-suite failure found and fixed in-lane (real regression, mine):**
the first full runs failed `src/__tests__/structured-data.test.ts` at
collection with `TypeError: Bodoni_Moda is not a function` — that test
imports the root layout, which now imports `@/theme/fonts.ts`, and
`next/font/google` loaders cannot execute in jsdom (they need the Next
build-time loader). Fix: a `vi.mock("next/font/google", …)` stub in
`src/test-setup.ts` returning the real loader shape (`className` /
`variable` / `style`) for the four families used. After the fix the full
suite is **868/868 passed, 116/116 files** (the earlier 864 total did
not count structured-data's 4 tests, which errored at collection).
The other full-run failures (up to 6 tests timing out at 5000ms in
`buyer-assistant-component`, `catalog-controls`, `discovery-foundation`,
`recently-viewed-strip`, `register`, `shipping-estimate`) were
load-induced flakes on this shared VM, not assertion failures: the
failing set differed between runs (1 vs 6), and all of them pass in
isolation (verified: the 7 previously-failing files together, 44/45
passed with only the structured-data suite error + one remaining
`recently-viewed-strip` timeout; that test alone passes, 3.5s — close to
the 5s limit under load). None of those files touch fonts, theme-css,
or the layout.

Note: `npm run build` was run before the `test-setup.ts` mock was added;
`test-setup.ts` is vitest-only (loaded via `setupFiles`, never imported
by app code) and `tsc --noEmit` was re-run green after it, so no rebuild
was needed.

## 6. Honest limits / NOT_PROVEN

- **Real-backend rendering NOT_PROVEN:** verification ran against the
  fixture stub mirroring the real preset payloads field-for-field (same
  rig approach as the theme audit), not the production backend. A
  real-backend smoke (one publish + one preview per theme) is still owed
  before this is called fixed in production.
- **Preview mode NOT_PROVEN:** the probe rendered published mode only.
  The font variables live on `<html>` in the root layout, which serves
  both modes, and the theme stack flows through the same `themeCss()` in
  preview — but no preview-mode page load was measured in this lane.
- **PDP / non-home pages NOT_PROVEN for fonts:** the probe measured the
  homepage only. The same `--theme-font-display`/`--theme-font-body`
  variables drive every page (same layout + ThemeProvider), but no PDP /
  cart / checkout font measurement was taken.
- **Admin font unchanged:** `apps/admin` already self-hosts Inter via
  `next/font` (its own layout); untouched.
- **Bodoni Moda ≠ Bodoni 72 / Didot:** the substitution is a
  close-but-not-identical Didone. If the merchant-facing promise is the
  literal "Bodoni 72" face, that cannot be met from Google Fonts —
  it would need a licensed commercial font file shipped with the theme.
- Rig scaffolding (`beat-lane3-t2-rig/`, `ui-audit-shots/beat-lane3-t2/`,
  `/tmp/t2-*`) lives outside the repo and is not committed. The
  `apps/storefront/public/media/theme-audit/` asset copies used by the rig
  were deleted from the worktree before committing.
- A first probe run FAILED 10/10 with `dataTheme: "general"` — rig bug,
  not code: the dev server was started without the scope env vars, so
  `getConfiguredStorefrontConfig()` fell back to the default config.
  Fixed by restarting the dev server with the scope vars; the failing
  run's screenshots/measurements were overwritten by the passing re-run.
  (Kept as a note: the storefront silently renders the default theme
  when scope env is missing — worth a warning somewhere, out of scope
  for this lane.)
