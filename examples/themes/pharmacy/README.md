# Pharmacy (`siro/pharmacy`)

Trust-first pharmacy starter: pharmacist proof, health-need categories,
refill guidance and clear FAQ.

- **Tier:** Free
- **Vertical:** `pharmacy`
- **Version:** 1.1.0 (`siro.theme/1`)

## What it is for

A calm, trust-led pharmacy storefront: a trust strip, health categories,
essential products, pharmacist advice, FAQ, proof and a refill banner. Use
it for pharmacies and health stores where credibility matters more than
visual noise.

## Tokens

- Accent `#0F7C8A` (teal), accent dark `#0A5A65`; paper `#F2F7F8`, surface `#FFFFFF`
- Display: `"Source Sans 3", "Segoe UI", Roboto, Arial, sans-serif` (clean;
  self-hosted via `next/font`)
- Body: `"Inter", -apple-system, "Segoe UI", Roboto, Arial, sans-serif`
- Radius: `soft` (`--theme-radius-lg: 16px`); card: `bordered`
- Density: `comfortable`; base size: 16px

## Layout

- Header: `minimal`, sticky, with announcement bar (navigation renders in
  the minimal header since the H2 fix)
- Footer: `standard`
- Product card: `minimal`; product detail: `focused` (deliberately stripped
  down: no assistant, no recommendations); product list: `list-grid-wide`;
  purchase: `standard`

## Sections (homepage, in order)

`campaign_hero`, `usp_strip`, `category_links`, `product_collection`,
`editorial_story`, `faq`, `service_proof`, `banner_grid`

## Files

- `theme.json` — the package manifest (single source of truth for tokens,
  sections, brand, navigation).
- `assets/` — `logo.png`, `hero.jpg`, `banner-1.jpg` (one banner: the refill
  banner).
- `README.md`, `CHANGELOG.md` — this documentation. These files are NOT
  packed into the theme artifact: `scripts/ecosystem-catalog/package-themes.php`
  packs only `theme.json` + `assets/`, so adding docs here never changes an
  artifact checksum or signature.

## Preview / apply / import

- Preview: `/preview/start?theme=pharmacy` (sets the preview cookie for 1 hour).
- Apply: Admin → Storefront → Theme → Preset gallery → pick Pharmacy.
  Applying replaces the draft; publishing serves it.
- Import: Admin → Storefront → Theme → Import Siro theme (`theme.json`).

## Preset mirror

The backend preset `pharmacy` in `StorefrontVerticalPresetCatalog` mirrors
this package (tokens, sections, brand, navigation). Its banner image is a
byte-identical copy of `assets/banner-1.jpg`, served from
`apps/storefront/public/media/storefront/`; its gallery preview is
`apps/storefront/public/media/storefront/previews/pharmacy.svg`.
