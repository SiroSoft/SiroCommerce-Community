# F&B (`siro/fnb`)

Appetite-led food and beverage starter: menu shortcuts, subscription
banners, freshness proof and delivery FAQ.

- **Tier:** Free
- **Vertical:** `fnb`
- **Version:** 1.1.0 (`siro.theme/1`)

## What it is for

A warm, appetite-led food storefront: coffee subscription and pantry
banners, menu browsing, weekly products, kitchen stories, USP and delivery
FAQ. The most visually distinct free theme (Nunito, round corners,
elevated cards, warm paper).

## Tokens

- Accent `#C4551F` (orange), accent dark `#9C3F14`; paper `#FFF8EE`,
  surface `#FFFCF6`
- Display: `"Nunito", "Segoe UI", Roboto, Arial, sans-serif` (friendly;
  self-hosted via `next/font`)
- Body: `"Inter", -apple-system, "Segoe UI", Roboto, Arial, sans-serif`
- Radius: `round` (`--theme-radius-lg: 28px`); card: `elevated`
- Density: `comfortable`; base size: 16px

## Layout

- Header: `standard`, not sticky, with announcement bar
- Footer: `minimal`
- Product card: `editorial`; product detail: `focused`; product list:
  `list-grid-wide`; purchase: `compact`

## Sections (homepage, in order)

`campaign_hero`, `banner_grid`, `category_links`, `product_collection`,
`usp_strip`, `editorial_story`, `faq`, `service_proof`

## Files

- `theme.json` — the package manifest (single source of truth for tokens,
  sections, brand, navigation).
- `assets/` — `logo.png`, `hero.jpg`, `banner-1.jpg`, `banner-2.jpg`.
- `README.md`, `CHANGELOG.md` — this documentation. These files are NOT
  packed into the theme artifact: `scripts/ecosystem-catalog/package-themes.php`
  packs only `theme.json` + `assets/`, so adding docs here never changes an
  artifact checksum or signature.

## Preview / apply / import

- Preview: `/preview/start?theme=fnb` (sets the preview cookie for 1 hour).
- Apply: Admin → Storefront → Theme → Preset gallery → pick F&B.
  Applying replaces the draft; publishing serves it.
- Import: Admin → Storefront → Theme → Import Siro theme (`theme.json`).

## Preset mirror

The backend preset `fnb` in `StorefrontVerticalPresetCatalog` mirrors this
package (tokens, sections, brand, navigation). Its banner images are
byte-identical copies of `assets/banner-1.jpg` / `assets/banner-2.jpg`,
served from `apps/storefront/public/media/storefront/`; its gallery preview
is `apps/storefront/public/media/storefront/previews/fnb.svg`.
