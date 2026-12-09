# Fashion (`siro/fashion`)

Neutral editorial fashion starter: lookbook banners, new-season collections,
size and returns FAQ.

- **Tier:** Free
- **Vertical:** `fashion`
- **Version:** 1.1.0 (`siro.theme/1`)

## What it is for

The reference editorial fashion storefront: a lookbook-led home page with
banner pairs, a collection directory, new-season products, a USP strip and
an FAQ. Use it for apparel and accessory stores that want a quiet,
print-like layout.

## Tokens

- Accent `#9B2C2C` (rust), accent dark `#742020`; paper `#F7F6F3`, surface `#FFFFFF`
- Display: `"Bodoni 72", "Didot", "Times New Roman", serif` (editorial; the
  self-hosted stand-in is Bodoni Moda via `next/font`)
- Body: `"Inter", -apple-system, "Segoe UI", Roboto, Arial, sans-serif`
- Radius: `sharp` (`--theme-radius-lg: 8px`); card: `flat`
- Density: `comfortable`; base size: 16px

## Layout

- Header: `centered`, sticky, with announcement bar
- Footer: `mega` (3 columns)
- Product card: `editorial`; product detail: `page-gallery-left`;
  product list: `list-editorial`; purchase: `compact`

## Sections (homepage, in order)

`campaign_hero`, `banner_grid`, `collection_directory`,
`product_collection`, `usp_strip`, `faq`

## Files

- `theme.json` — the package manifest (single source of truth for tokens,
  sections, brand, navigation).
- `assets/` — `logo.png`, `hero.jpg`, `banner-1.jpg`, `banner-2.jpg`.
- `README.md`, `CHANGELOG.md` — this documentation. These files are NOT
  packed into the theme artifact: `scripts/ecosystem-catalog/package-themes.php`
  packs only `theme.json` + `assets/`, so adding docs here never changes an
  artifact checksum or signature.

## Preview / apply / import

- Preview: `/preview/start?theme=fashion` (sets the preview cookie for 1 hour).
- Apply: Admin → Storefront → Theme → Preset gallery → pick Fashion.
  Applying replaces the draft; publishing serves it.
- Import: Admin → Storefront → Theme → Import Siro theme (`theme.json`).

## Preset mirror

The backend preset `fashion` in `StorefrontVerticalPresetCatalog` mirrors
this package (tokens, sections, brand, navigation). Its banner images are
byte-identical copies of `assets/banner-1.jpg` / `assets/banner-2.jpg`,
served from `apps/storefront/public/media/storefront/`; its gallery preview
is `apps/storefront/public/media/storefront/previews/fashion.svg`.
