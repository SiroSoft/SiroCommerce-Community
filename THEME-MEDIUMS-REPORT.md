# Theme audit — MEDIUM findings M1 / M2 / M3 / M5 / M6 — fix report

Branch `fix/theme-audit-mediums`, base `origin/main` `2e64c469`
(`chore(release): v0.3.10.10`), 1 Dec 2026. Worktree
`~/workspace/siro-commerce/worktrees/theme-mediums`.
All 5 MEDIUM findings from `theme-audit-2026-11-30/THEME-AUDIT.md` are fixed,
proven in a real browser (Chromium, 1440px + 390px) and gated. H3 was NOT
touched (not ordered).

Evidence: shots + `measurements.json` in
`~/workspace/siro-commerce/ui-audit-shots/theme-mediums/` (20 PNGs: 5 themes ×
home/PDP × desktop/mobile). Rig (stub API + probe, not committed):
`~/workspace/siro-commerce/theme-mediums-rig/`. BEFORE visuals are the
theme-fix round's shots in `~/workspace/siro-commerce/ui-audit-shots/theme-fix/`.

## M1 — Preset banner images ≠ package banner images — FIXED

What the audit assumed was wrong for the free themes. md5 comparison showed
the 3 free themes' preset banners were ALREADY byte-identical to the package
assets (fashion-tailoring = banner-1, fashion-denim = banner-2,
pharmacy-refills = banner-1, fnb-coffee = banner-1, fnb-pantry = banner-2).
Only the 2 Pro themes diverged (the theme-fix round had generated dedicated
banners for them).

Fix: copied the 4 Pro package banner bytes over the preset files (same paths,
same filenames), md5 verified identical after copy:

- `examples/themes/atelier-noir/assets/banner-1.jpg` →
  `apps/storefront/public/media/storefront/atelier-noir-tailoring.jpg`
- `examples/themes/atelier-noir/assets/banner-2.jpg` →
  `apps/storefront/public/media/storefront/atelier-noir-evening.jpg`
- `examples/themes/apothecary-calm/assets/banner-1.jpg` →
  `apps/storefront/public/media/storefront/apothecary-calm-wellbeing.jpg`
- `examples/themes/apothecary-calm/assets/banner-2.jpg` →
  `apps/storefront/public/media/storefront/apothecary-calm-refill.jpg`

The 4 Pro package photos were viewed and are on-theme (noir: black tailored
blazer with gold button; black silk evening gown on mannequin, warm gold
light; apothecary: jars/amber bottles/eucalyptus on sage stone; amber bottles
+ white jar).

Regression test: `testPresetPreviewSvgsExistAndPackagedBannersMatchPackageAssets`
in `backend/tests/Unit/StorefrontConfigTest.php` — per packaged theme, preset
banner files md5-match the package assets in the same order.

Deliberately left: package `assets/` are still not servable by the storefront
— `BannerGrid.tsx` renders `<img src={item.image}>` with NO guard (unlike
`CampaignHero.tsx`, which rejects relative `assets/` paths), so an imported
package's `assets/banner-1.jpg` would 404. M1 fixes photo identity, not the
import serving path; that is the H1 follow-up asset-serving gap.

## M2 — All preset `preview` SVGs missing — FIXED (generated, 20/20)

Decision: GENERATE the SVGs, preserving the field's contract, rather than
pointing the field at the JPG. No in-repo UI renders the raw `preview` field
(the preview gallery and admin catalog use `preview_url` from the ecosystem
catalog; the admin preset gallery renders swatches only;
`publicPresets` already rewrites `preview` to the JPG), but the raw field is
API surface via the admin `presets()` endpoint, so it must resolve.

Generated 20 SVGs in
`apps/storefront/public/media/storefront/previews/<key>.svg` (80K total) from
the real preset dump (name + token colours): 800×500, paper background,
accent top band, theme name in the theme's display stack, key caption, three
product-card mockups, "SIRO THEME PREVIEW" footer. All 20 parse as XML
(first generation had an unescaped `"` in a `font-family` attribute — fixed
and regenerated).

Evidence: probe reports all 20 preview SVG URLs return **200 over HTTP**
(beauty, pharmacy, fashion, fnb, electronics, b2b, grocery, cosmetics,
footwear, jewelry, furniture, sports, pets, baby, books, flowers,
supplements, auto, atelier-noir, apothecary-calm). Same backend test as M1
asserts every preset's raw `preview` file exists on disk.

## M3 — No per-theme manifest / README / CHANGELOG — FIXED (10 files)

Wrote `README.md` + `CHANGELOG.md` in each of
`examples/themes/{fashion,pharmacy,fnb,atelier-noir,apothecary-calm}/`,
content drawn from the real `theme.json` facts (description, tier, vertical,
tokens, header/footer layout, presentation variants, section order). Pro
READMEs include the license SKU + signing/re-pack procedure. CHANGELOG 1.0.0
entries dated from git history; "Unreleased" sections record this round's
changes. The fashion + fnb CHANGELOGs were corrected during writing: their
preset banners "were already byte-identical — no change needed" (md5-proven),
not "are now byte-identical".

Signature safety (verified, not assumed): `scripts/ecosystem-catalog/package-themes.php`
packs ONLY `theme.json` + `assets/**` (+ generated `checksums.json` /
`signature.json`) — README/CHANGELOG never enter the zip. The signature
covers `sha256(theme.json)` + `sha256(checksums.json)`. No Pro theme was left
unverifiable by these docs.

## M5 — Weakest distinctness pairs — FIXED

Token facts (from real `theme.json` + preset dump): apothecary-calm vs
pharmacy shared display stack (Source Sans 3), radius `soft`, card
`bordered`, density `comfortable`, base 16 — differing only in accent (sage
`#557A63` vs teal `#0F7C8A`), paper, card/detail variants. Atelier-noir vs
fashion shared display stack (Bodoni/Didot), radius `sharp`, card `flat` —
differing only in accent (gold `#B8894A` vs rust `#9B2C2C`), density, base,
header/footer/detail variants.

Critical finding: `theme.tokens.shape.card` is validated and resolved in
`resolve-theme.ts` but NEVER consumed by any CSS (`themeCss()` emits
radius/colors/fonts/base_size only), and the `.sf-card-spotlight` class had
ZERO CSS rules. A token-only card change for noir would have been visually
vacuous — the fix needed a rendered treatment too.

Changes (both `theme.json` AND the preset catalog, keeping the audit's
"reconciliation EXACT" invariant):

- Apothecary-calm: `shape.radius` `soft` → `round` (audit-blessed option).
  Measured in browser: `--theme-radius-lg` 16px → **28px** on banner cards,
  hero, trust band, detail images (pharmacy stays 16px). Visible in
  `apothecary-calm-home-desktop.png` vs the theme-fix BEFORE shot.
- Atelier-noir: `shape.card` `flat` → `bordered` (token-level distinctness).
- Visible treatment in `apps/storefront/src/app/globals.css`:
  `.product-card.sf-card-spotlight { border-color: var(--line-strong); }` and
  `.product-card.sf-card-spotlight .product-image { border-bottom: 2px solid
  var(--accent); }`. Measured in browser: noir cards show a **2px gold
  `rgb(184, 137, 74)`** rule under every product image; apothecary cards a
  **2px sage `rgb(85, 122, 99)`** rule. Fashion/pharmacy have no spotlight
  class at all.
- Version NOT bumped (stays 1.0.0): `ExampleThemesTest` asserts version
  `1.0.0` for all themes.

Regression tests: `testPremiumThemesDifferFromFreeTwinsInShapeTokens` in
`backend/tests/Unit/ExampleThemesTest.php` (package side) and in
`backend/tests/Integration/StorefrontVerticalPresetsTest.php` (catalog side);
spotlight CSS assertions in
`apps/storefront/src/__tests__/design-system-css.test.ts`.

**Follow-up (not done here): Pro artifact re-pack/re-sign.** The Pro
`theme.json` changes make the pinned 1.0.0 artifact `sha256`/`signature` in
`backend/resources/ecosystem/catalog.json` stale until the next release
re-packs and re-signs (`php scripts/ecosystem-catalog/package-themes.php`,
needs `EXTENSION_SIGNING_PRIVATE_KEY` — absent from this environment, so
re-signing was impossible here) and refreshes the catalog entries.
`catalog.json` was deliberately left untouched; the current entries still
correctly describe the previous artifacts. Documented in both Pro CHANGELOGs
+ READMEs.

## M6 — Mobile recommendation cards squeezed at 390px — FIXED

Root cause (confirmed in code): `pharmacy`/`fnb`/`atelier-noir`/
`apothecary-calm` use `product_list_variant: list-grid-wide` →
`.product-grid[data-list-layout="list-grid-wide"] { grid-template-columns:
repeat(3, ...) }` with NO mobile override → 3 columns at 390px (~110px
cards). The QUICK ADD pill collapsed because the base
`.sf-quick-add { white-space: nowrap; }` was undone by a
`white-space: normal` override inside the `@media (max-width: 700px)` block.

Changes in `apps/storefront/src/app/globals.css`:

- Base rule → `.sf-quick-add { flex-shrink: 0; white-space: nowrap; }`;
  the `white-space: normal` override removed from the ≤700px block.
- Added to the existing `@media (max-width: 480px)` block: 1-column
  collapse scoped to `.recommendation-surface .product-grid`,
  `.editorial-collection .product-grid`, plus the
  `[data-list-layout="list-grid-wide"]` attribute variants. The catalog/PLP
  grid keeps its 2-column mobile layout — deliberately scoped, not global.

Evidence (probe, final run; BEFORE = theme-fix round's
`pharmacy-home-mobile.png`):

| Theme (390px, home + PDP) | BEFORE | AFTER |
|---|---|---|
| fashion | 4-col / ~110px cards | **1 col / 334px** |
| pharmacy | 3 col / ~110px, titles 3 lines, QA circle | **1 col / 334px, titles 1 line, QA 123×39 nowrap** |
| fnb | 3 col / ~110px | **1 col / 334px, QA 123×39 nowrap** |
| atelier-noir | 3 col / ~110px | **1 col / 334px, QA 123×39 nowrap** |
| apothecary-calm | 3 col / ~110px | **1 col / 334px, QA 123×39 nowrap** |

No horizontal overflow on any page (`overflowX: false` everywhere).
Regression tests in `design-system-css.test.ts` (grid collapse + QUICK ADD
pill assertions).

### M6-adjacent: `page-gallery-left` PDP never collapsed on mobile — FIXED

Found while verifying M6 at 390px on all 5 themes: the fashion PDP buybox
was unusable — gallery **2px** wide, buybox **~105px** wide, ADD TO CART a
red circle, "THE FULL PICTURE" cards 3-across at 98px. Pre-existing: the
theme-fix round's `fashion-pdp-mobile.png` shows the identical breakage.

Root cause: the `[data-detail-variant="page-gallery-left"]` rules
(`.detail-main` 2-col with a 300px-min buybox column;
`.detail-supporting` 3-col) have specificity 0,3,0 and sit after the
`@media (max-width: 1100px)` collapse (0,1,0), so the collapse never
applied to this variant. The variant is used by 4 of 20 presets: fashion,
jewelry, furniture, flowers. My first fix attempt (variant selectors inside
the 1100px block) did NOT work — same specificity, earlier source order, so
the variant base rules still won; measured `2px 300px` again. The working
fix is a second `@media (max-width: 1100px)` block placed AFTER the variant
rules, with a comment stating it must stay there.

After the fix (measured geometry, 390px, fashion PDP):
`.detail-main` 1 col / 334px, gallery 334px, purchase column 334px,
`.detail-info` 334px, `.detail-supporting` 1 col with 3× 334px cards,
`scrollWidth == clientWidth`. Screenshot `fashion-pdp-mobile.png` confirms
visually (full-width gallery + thumbnails, full-width ADD TO CART / BUY NOW
pills, stacked supporting cards, full-width "You may also like" card with a
proper QUICK ADD pill). Pharmacy/fnb PDPs also measured: main + supporting
1 col / 334px.

Measurement notes (honest limits of the probe):

- The PDP recommendation surface is lazy-loaded; in the probe's measure
  window it usually resolves after measurement, so most PDP `.product-grid`
  readings captured the 2-skeleton loading state (2-col, no cards). The
  LOADED state was verified directly: fashion PDP `1 col / 334px card /
  QA 123×39 nowrap`; apothecary PDP loaded in-probe (`list-grid-wide`
  1 col / 334px).
- The probe's `broken=N` image flags are lazy-load timing artifacts, not
  404s: all 10 flagged URLs (banners, theme-previews, brand SVGs, one
  catalog image) return **200** over HTTP when curled.
- The pharmacy PDP renders byte-identical to the theme-fix round's BEFORE
  shot (same sha256) — no regression there; its recommendation surface does
  not render in this stub rig in either round (the stub 404s the
  recommendations source), which is a rig limitation, not a code change.
- The dark "APOTHECARY CALM" band across some product images is baked into
  the fixture banner image itself (visible in the theme-fix BEFORE hero
  too) — pre-existing fixture content, related to H3's baked-wordmark theme
  but out of this round's scope.

## Gates (all green, exact numbers)

| Gate | Result |
|---|---|
| Storefront `tsc --noEmit` | exit 0 |
| Full storefront vitest | **116 files / 881 tests, all passed** (baseline 877 → +4 new tests; run took 1183s on the shared 1.5-CPU cell) |
| Targeted vitest `design-system-css.test.ts` | **9/9 passed** (5 pre-existing + 4 new) |
| `next build` | exit 0 |
| Backend targeted: `StorefrontConfigTest` + `ExampleThemesTest` + `StorefrontVerticalPresetsTest` | **OK, 27 tests / 1692 assertions** (sqlite, no `backend/.env`, `REDIS_PORT=6399`) |
| PHPStan level max on the 4 changed PHP files | **OK, no errors** |
| `php siro extension:check` | **30/30 OK** |
| Real-browser probe (Chromium 1440 + 390, 5 themes × home/PDP) | M2 20/20 SVG 200s; M5 radii + spotlight rules measured; M6 1-col/334px/QA pill on all 5 themes; no horizontal overflow |

No migration was added, so no MySQL migration gate applies.

## Deliberately left out

- **H3** (baked wordmark on preview images) — explicitly not ordered.
- M1 import-path serving gap (package `assets/` 404 on import) — H1
  follow-up, documented under M1.
- `shape.card` token has no CSS consumer (found during M5) — documented in
  the catalog comment; wiring it to real card CSS is a separate design
  decision, not part of this round.
- Pro artifact re-pack/re-sign (M5 consequence) — needs the signing key +
  release procedure; `catalog.json` deliberately untouched.
- `next-env.d.ts` is rewritten by `next dev`/`next build` (dev vs build type
  paths) — reverted, not committed.

## Files changed (43 files, 1 commit)

Modified (12): `apps/storefront/public/media/storefront/{atelier-noir-tailoring,
atelier-noir-evening, apothecary-calm-wellbeing, apothecary-calm-refill}.jpg`
(bytes replaced); `apps/storefront/src/app/globals.css`;
`apps/storefront/src/__tests__/design-system-css.test.ts`;
`backend/app/Modules/StorefrontConfig/Domain/StorefrontVerticalPresetCatalog.php`;
`backend/tests/Unit/StorefrontConfigTest.php`;
`backend/tests/Unit/ExampleThemesTest.php`;
`backend/tests/Integration/StorefrontVerticalPresetsTest.php`;
`examples/themes/{atelier-noir, apothecary-calm}/theme.json`.

New (31): 20 preview SVGs in
`apps/storefront/public/media/storefront/previews/`; 10 README/CHANGELOG
files under `examples/themes/*/`.

Branch: `fix/theme-audit-mediums` · Base: `origin/main` `2e64c469`.

No push, no PR (yours to handle with the user).
