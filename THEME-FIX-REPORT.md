# Theme-fix round — C1, C2, H1-theme, H2, H4

Branch: `fix/theme-audit-c1-c2-h1-h2-h4`
Base: origin/main `12886242` (PR #15 merged 1 Dec 2026 ~19:36 ICT)
Worktree: `~/workspace/siro-commerce/worktrees/theme-fix`
Audit report fixed: `~/workspace/siro-commerce/theme-audit-2026-11-30/THEME-AUDIT.md`
Screenshots + measurements: `~/workspace/siro-commerce/ui-audit-shots/theme-fix/`
(22 PNGs: all 5 themes × home/PDP × 1440/390, plus preview gallery + published fashion home; `measurements.json`)

Status: **all 5 findings fixed and proven in a real browser. No push, no PR — parent handles that with the user.**

## C1 — Preview lies (Critical) — FIXED + PROVEN

Only `layout.tsx` passed `previewTheme`; every page called
`getConfiguredStorefrontConfig()` with no args, so pages always rendered the
published config. The preview merge also never overrode `navigation`.

Fix:
- New shared helper `apps/storefront/src/services/preview-theme.ts`
  (`getPreviewTheme()`, reads the `siro_theme_preview` cookie, safe outside a
  request context). `layout.tsx` now uses it (local wrapper removed).
- All 6 pages now pass `{ previewTheme: await getPreviewTheme() }`:
  `app/page.tsx` (home + `generateMetadata`), `app/product/[slug]/page.tsx`,
  `app/account/page.tsx`, `app/cart/page.tsx`, `app/checkout/page.tsx`,
  `app/quote/page.tsx`. Zero bare `getConfiguredStorefrontConfig()` calls
  remain in app code.
- `storefront-config.ts`: the preview merge now overrides `navigation` when
  the preset carries it (vertical presets carry none, so published nav stays).

Proof (real Chromium, preview mode, desktop 1440 + mobile 390): the audit's
own case — preview **pharmacy** shows pharmacy content, not fashion:
nav `Medicines / Health / Advice / Refills`, hero `Everyday health, clearly
explained`, accent `#0F7C8A`, USP strip `Licensed pharmacists / Genuine
products / Discreet delivery / Refill reminders`, FAQ `Can I ask a pharmacist
a question?`. Screenshot: `pharmacy-home-desktop.png` (viewed).

## C2 — Pro themes unpreviewable (Critical) — FIXED + PROVEN

The preset catalog had 18 items, no atelier-noir / apothecary-calm.

Fix:
- `StorefrontVerticalPresetCatalog.php`: two full preset literals appended
  (tokens via `self::theme()`, brand with new `/brand/<key>.svg` logos,
  header/footer/policies/purchase/presentation copied from theme.json,
  `preferred_sections`, sections copied from theme.json with banner images
  pointing at NEW dedicated `/media/storefront/<key>-*.jpg` files, not
  recycled fashion/pharmacy files). Archetypes added: `atelier-noir =>
  luxury`, `apothecary-calm => clinical`; `packageRecipes` for both.
  Catalog is now 20 presets.
- `StorefrontConfigController.php`: `publicPresets` emits `navigation` when
  the preset carries it.
- `navigation` added to the fashion, pharmacy, fnb presets too (copied from
  their theme.json).
- **Licensing:** preview of a Pro theme is fine; free use is not.
  Publish/import/install stay gated by `ThemeLicenseGate::assertEntitled`;
  `applyPreset` has no license gate (draft-only; publish still gates).
  No `examples/themes/*` file was changed — **no re-signing needed**.
- **Extra bug found by the tests (shared layer):** `applyPreset` for the new
  keys threw `Invalid storefront configuration` because
  `StorefrontConfigValidator::writeConfig` allowlisted 24 vertical keys and
  neither Pro key was in it — a Pro preset could not even be APPLIED, not
  just previewed. Fix: added `'atelier-noir'`, `'apothecary-calm'` to
  `$allowedVerticals` in
  `app/Modules/StorefrontConfig/Validation/StorefrontConfigValidator.php`.
  After the fix the debug loop applies all 20 presets (apothecary-calm → v21).

Proof: real backend `publicPresets` emits 20 presets; both Pro presets carry
4 nav items, 7–8 sections, 3 product images. Preview renders their own
themes — atelier-noir: dark hero `The noir collection`, gold accent
`#B8894A`, nav `New in / Ready to wear / Atelier / Editorial`
(`atelier-noir-home-desktop.png`, viewed); apothecary-calm: sage hero `Calm
care, clearly explained`, accent `#557A63`, nav `Medicines / Health /
Pharmacist advice / Refills` (`apothecary-calm-home-desktop.png`, viewed).
Preview gallery lists **20 cards**, including both Pro themes
(`preview-gallery-desktop.png`, 22/22 gallery images OK).

## H1-theme — campaign_hero ignores all props (High) — FIXED + PROVEN

`page.tsx:52` rendered `CampaignHero` without props; every hero showed
`Useful things, beautifully considered.`

Fix:
- `homepage/resolve-homepage.ts`: `sanitizeProps` now preserves single-object
  props (e.g. hero `cta {label, href}`) via `sanitizeItemValue` (string
  children only) — previously the `cta` object was stripped before it could
  ever render.
- `components/merchandising/CampaignHero.tsx`: accepts optional
  `hero?: Record<string, unknown>`, renders props title/eyebrow/CTA with
  fallback to the campaign-product copy. `props.image` is used ONLY when it
  starts with `/` or `http(s)` — a relative `assets/hero.jpg` never becomes
  an `<img src>`. (One real bug caught by a new test and fixed in the
  component: props alt text was applied even when the props image was
  rejected.)
- `app/page.tsx`: the `campaign_hero` renderer now passes `props`.

Proof (preview, all 5 themes, desktop + mobile): heroes are distinct —
fashion `The new season edit`, pharmacy `Everyday health, clearly
explained`, fnb `Made for slow mornings`, atelier-noir `The noir
collection`, apothecary-calm `Calm care, clearly explained`, each with its
own eyebrow + CTA label. Published fashion home also renders its own hero
(`The new season edit`, accent `#9B2C2C`, nav `New in / Clothing /
Accessories / Collections`) — verified in a focused check after the rig's
scope env was set (see Limits).

## H2 — minimal header/footer drop nav/links (High) — FIXED + PROVEN

`MinimalHeader` rendered no `PrimaryNav`; `MinimalFooter` rendered only
brand + copyright.

Fix:
- `components/chrome/header-layouts.tsx`: `MinimalHeader` now renders
  `PrimaryNav` with the same parts as Standard. Minimal still means no
  announcement bar + tighter padding.
- `components/chrome/footer-layouts.tsx`: `MinimalFooter` now renders
  `CustomColumns` + `HelpNav` (if showHelp) + `PoliciesNav` (if
  showPolicies) inside `.footer-links.footer-minimal-links`, then the
  existing `FooterBottom`. Deliberately does NOT render `ShopNav` (theme
  columns + help + policies are the links the audit says were lost; ShopNav
  would duplicate shop links). CSS added in `app/globals.css` for the
  minimal footer links block.

Proof: pharmacy (minimal header) shows 4 nav items on home + PDP, desktop
and mobile. Atelier-noir (minimal footer) shows footer columns `Shop /
Client care (Size guide, Shipping, Returns) / House / Help / Policies`
— visible in `atelier-noir-home-desktop.png` (viewed). Apothecary-calm
(mega footer) shows `Shop / Health services / Orders / Help / Policies`.

## H4 — Pro preview images -2/-3 missing (High) — FIXED + PROVEN

Only `atelier-noir.jpg` + `apothecary-calm.jpg` existed; `publicPresets`
always emits the triple.

Decision: **generate the missing images** (not emit-only-what-exists). The
`-2`/`-3` files are clean product stills with no baked text, matching the
established pattern.

New files (all 900×900, viewed, 0 md5 duplicates against the existing set):
- `public/media/theme-previews/atelier-noir-2.jpg` — black tailored blazer,
  gold buttons, wooden hanger.
- `public/media/theme-previews/atelier-noir-3.jpg` — black leather heeled
  boots + small black structured handbag, gold clasp.
- `public/media/theme-previews/apothecary-calm-2.jpg` — amber dropper bottle
  + white ceramic jar + eucalyptus, pale sage stone.
- `public/media/theme-previews/apothecary-calm-3.jpg` — white supplement jar
  + herbal tea cup + dried chamomile, pale sage linen.
- Banner images for the new presets (dedicated, not recycled):
  `public/media/storefront/atelier-noir-tailoring.jpg`,
  `atelier-noir-evening.jpg`, `apothecary-calm-wellbeing.jpg`,
  `apothecary-calm-refill.jpg` (all 900×900, viewed; the two noir banners
  and both apothecary banners render in the live previews).
- New brand SVGs following the `care-pharmacy.svg` pattern:
  `public/brand/atelier-noir.svg` (`AN`, gold dot),
  `public/brand/apothecary-calm.svg` (`AC`, sage dot).

Proof: zero image 404s in any failed-request list across all 22 probe runs
(the 70–85 "failed" requests per preview render are stub 404s for
out-of-scope API routes — products, consent, extension public endpoints —
the stub only implements config + theme-presets). Scroll-through check
after the fix: atelier-noir PDP 6/6 images loaded, apothecary-calm PDP 7/7,
fashion home 14/14, pharmacy home 13/13 (banner
`/media/storefront/pharmacy-refills.jpg` OK) — 0 broken after scroll.
(The pre-scroll "broken" flags were lazy images below the fold not yet
loaded at measure time, not missing files — every flagged file exists on
disk and decodes.)

## No regressions — PROVEN

- T1 cascade holds: accents per theme in preview — fashion `#9B2C2C`,
  pharmacy `#0F7C8A`, fnb `#C4551F`, atelier-noir `#B8894A`,
  apothecary-calm `#557A63`; published fashion `#9B2C2C`.
- T2 webfonts hold: **0 Google Fonts requests** in any probe run
  (`googleFonts: []` everywhere); production build emits **23 woff2**,
  0 `fonts.googleapis`/`fonts.gstatic` references in served output.
- Raise-8 theme images: new images are md5-distinct (0 duplicates); no
  existing image file was touched.
- Admin RULE-2 untouched (no admin files changed).

## Gates (all on this branch)

| Gate | Result |
|---|---|
| Storefront `tsc --noEmit` | exit 0 (after fixing a duplicate `getPreviewTheme` import in `layout.tsx` found by tsc) |
| Storefront vitest, full suite | **116 files / 877 tests, 0 failed** (222.87s, quiet re-run). First run under heavy parallel load was 876/877 with DISC-001 failing; DISC-001 passes in isolation (21/21) and in the quiet re-run — recorded as a load flake, not a code failure. |
| Storefront vitest, 6 related files | 53/53 pass (theme-config 13, campaign-hero 6, chrome-layout-variants, homepage-sections, design-system-css 5, theme-admin 7) |
| Storefront `npm run build` | exit 0, compiled in 22.5s, 23 woff2, 0 Google Fonts refs |
| Backend `StorefrontConfigTest` + `StorefrontVerticalPresetsTest` | **OK, 18 tests / 1051 assertions** (5m42s). Includes the apply-each-preset loop over all 20 presets. |
| Backend PHPStan level max (3 changed PHP files) | 0 errors |
| `php siro extension:check` | **30/30 OK** |
| MySQL migration gate | not run — no migration added |
| OpenAPI regen | not needed — the theme-presets endpoint uses a generic Success envelope; no response schema enumerates preset fields |

## Verification rig (read this before trusting the screenshots)

Stub API on port 3200 + storefront `next dev` on port 3102, real Chromium,
fixture catalog (`STOREFRONT_CATALOG_SOURCE=fixture`). **Presets served by
the stub came from the REAL backend** (`publicPresets` output dumped via a
throwaway PHP CLI script, since deleted) — not from theme.json. The
published config was built from the matching real backend preset. Rig
scripts (outside the repo, never committed):
`~/workspace/siro-commerce/theme-fix-rig/` (`stub-api.cjs`, `probe.mjs`,
`verify2.mjs`, `verify3.mjs`, `diag.mjs`).

Rig limits, stated plainly:
- The stub 404s every non-config API route, so product/extension/consent
  calls fail in the browser (70–85 failed requests per preview render).
  The storefront degrades gracefully; no theme finding depends on those
  routes. Money amounts were NOT checked against the real API (fixture
  catalog only).
- The first probe run used no scope env vars, so the published home fell
  back to the storefront's built-in defaults (accent `#883C29`, generic
  hero). The focused re-check with scope env vars set proved the published
  config loads for real.
- FullPage screenshots have blank bands mid-page (lazy sections not yet
  painted at capture time) and the cookie banner covers part of the hero in
  some shots — capture artifacts, not page defects. DOM measurements +
  scroll-through checks are the real evidence.
- No real-backend smoke was run (no staging backend exists). A post-merge
  check against the real API is still owed, like every round before this.

## Files changed (23 modified + 11 new)

Backend (4 files):
- `backend/app/Modules/StorefrontConfig/Domain/StorefrontVerticalPresetCatalog.php`
  — navigation for fashion/pharmacy/fnb; 2 Pro preset literals; archetypes +
  packageRecipes for both; docblock `navigation?`.
- `backend/app/Controllers/StorefrontConfigController.php` — `publicPresets`
  emits `navigation` when present.
- `backend/app/Modules/StorefrontConfig/Validation/StorefrontConfigValidator.php`
  — Pro keys added to `$allowedVerticals` (apply-preset fix, see C2).
- Tests: `backend/tests/Integration/StorefrontVerticalPresetsTest.php`
  (18→20 presets), `backend/tests/Unit/StorefrontConfigTest.php`
  (18→20 + assertions: Pro presets present with theme key + 4 nav items +
  every emitted product image exists on disk; fashion/pharmacy/fnb have 4
  nav items; beauty has NO navigation key).

Storefront (19 modified + 11 new):
- `src/services/preview-theme.ts` (new), `src/services/storefront-config.ts`
  (preview merge overrides navigation), `src/app/layout.tsx` (shared
  helper), `src/app/page.tsx`, `src/app/product/[slug]/page.tsx`,
  `src/app/account/page.tsx`, `src/app/cart/page.tsx`,
  `src/app/checkout/page.tsx`, `src/app/quote/page.tsx` (all thread
  previewTheme).
- `src/homepage/resolve-homepage.ts` (preserve single-object section props),
  `src/components/merchandising/CampaignHero.tsx` (render hero props),
  `src/components/chrome/header-layouts.tsx` (MinimalHeader renders nav),
  `src/components/chrome/footer-layouts.tsx` (MinimalFooter renders links),
  `src/app/globals.css` (minimal footer links spacing).
- Tests: `__tests__/theme-config.test.ts` (preview navigation override),
  `__tests__/campaign-hero.test.tsx` (4 new: props render, fallback,
  relative `assets/hero.jpg` never rendered, servable image used),
  `__tests__/chrome-layout-variants.test.tsx` (minimal header/footer),
  `__tests__/homepage-sections.test.tsx` (hero `cta` object kept).
- New assets: 4 preview stills, 4 banner images, 2 brand SVGs (see H4).

No `examples/themes/*` file changed — **no Pro re-signing needed**.
No migration added. No admin files changed.

## Follow-ups (NOT fixed — out of scope)

- M1 preset banner ≠ package banner images (two sources of truth remain).
- M2 preset preview SVGs missing — now 20/20 presets point at
  non-existent `/media/storefront/previews/<key>.svg` files (was 18/18).
- M3 no manifest/README/CHANGELOG for any theme.
- M5 apothecary ≈ pharmacy, noir ≈ fashion (same font stack + radius +
  card variant, only accent differs). Note: the apothecary home and the
  pharmacy home do read differently on real frames (sage vs teal, different
  hero/FAQ/banners), but the underlying tokens are near-identical.
- M6 mobile 390px recommendation cards squeezed (3 cols ~110px).
- H1 follow-up: theme-package `assets/` are still not servable by the
  storefront — `props.image` is only rendered when absolute; serve package
  assets or rewrite `assets/` paths at import.
- Pre-existing, seen in the screenshots, not caused by this round:
  product cards in preview mode use the theme's preview images, so the
  baked-text main image (`atelier-noir.jpg` / `apothecary-calm.jpg`) renders
  behind the product name with its wordmark band overlapping the card text.
  (Related to audit H3, baked-in marketing text.)
- Pre-existing: footer's `aria-labelledby="footer-heading"` dangles in
  minimal mode (the h2 only exists in FooterIntro).
- After deploy, re-seed `storefront_vertical_presets` so the 2 new presets
  reach the admin store (the seeder iterates the catalog).
- Post-merge: real-backend smoke (config + presets + money amounts),
  like every round before this.
