# Product Catalog PDF (`siro/catalog-pdf`)

Generate a printable A4 product catalog PDF from live catalog data,
downloaded from admin. The admin picks a category (or all categories,
including subcategories), a locale and a currency, and toggles price /
SKU / short description / image. The PDF has a cover page, a table of
contents by category with page numbers, PDF outline bookmarks per
category, product cards grouped by category (each category starts on a
new page) and a footer with the catalog title and `Page X / Y`.

## How the PDF is generated (no dependency)

The repo ships **no PDF library** (no dompdf/mpdf/tcpdf in
`backend/composer.json`) and the production image has no GD, intl,
wkhtmltopdf or headless browser, so HTML-to-PDF via an external tool is
not available at runtime either. This plugin therefore writes PDF 1.4
itself (`src/PdfDocument.php` + `src/TrueTypeFont.php`, original code):

- text with an **embedded TrueType font** (CIDFontType2, Identity-H,
  ToUnicode map — text stays searchable/copyable, Vietnamese
  diacritics render correctly),
- **JPEG** images embedded as-is (DCTDecode), **PNG** images decoded in
  pure PHP (inflate + unfilter; alpha kept as an SMask),
- cover/TOC/category layout, outline bookmarks, info metadata.

The bundled font is **DejaVu Sans + Bold** (`assets/`, license in
`assets/LICENSE-DejaVu.txt`), covering Latin + Vietnamese + German.
The full font program is embedded in every catalog (≈370 KB per face
after compression, so ≈750 KB overhead with both faces); font
subsetting is not implemented in v1.

## Data rules (nothing fabricated)

- Products are the scoped rows core itself serves:
  `store_id + channel_id + locale + currency`, `status = active`, not
  archived. Category filtering includes descendants and
  `category_products` memberships, and the options endpoint counts
  categories with the same semantics (a parent counts its whole
  subtree, each product once). Grouping is by the product's primary
  `category_id` when that category is not archived (products without a
  visible primary category land in "Uncategorized").
- Price = active-variant price range in the requested currency
  (inactive/archived variants never print). Variants
  priced in another currency are converted only when core has an active
  `pricing_currency_rates` row (direct or inverse); otherwise the price
  is omitted ("Price on request") and counted in
  `prices_unavailable`. Compare-at price is shown struck through when
  the cheapest variant has one.
- Money formatting is locale-aware without ext-intl (en/vi/de/ja/zh ×
  VND/USD/EUR/JPY/CNY, correct minor-unit exponents).

## Admin API (permission `catalog-pdf:manage`, owner/admin via RULE-E7)

Base: `/api/ext/siro/catalog-pdf/`, commerce scope headers required
(`X-Store-Id`, `X-Channel-Id`, `X-Locale`, `X-Currency`).

- `GET admin/settings` / `PUT admin/settings` — per store/channel:
  `enabled` (default on), `title`, `subtitle`, `max_products`
  (default 500, hard cap 2000), `include_price`, `include_sku`,
  `include_description`, `include_image`, `font_regular_path`,
  `font_bold_path` (validated as a readable TrueType regular file
  ≤32 MiB at save time).
- `GET admin/options?locale=&currency=` — categories with live product
  counts for that locale/currency, totals, allowed locales/currencies
  and current settings (drives the admin generate form).
- `POST admin/generate` — body: `category_id?`, `locale?`,
  `currency?`, `title?`, `include_*?`, `max_products?` (capped by
  settings). Returns the PDF as an attachment; the summary travels in
  `X-Catalog-*` headers (products, pages, images embedded/failed,
  prices unavailable, missing glyphs, truncated). 422 when no product
  matches, 409 when disabled for the scope.
- `GET admin/status`, `GET admin/generations` — generation history
  (metadata only; the PDF bytes are not stored — regenerate to get a
  fresh copy of current data).

The admin UI adds a `catalog-pdf` panel type (generate form with
category/locale/currency selects and toggles, download + summary),
plus status/generations/settings panels. UI copy is localized in all
five admin locales.

## Limits (v1, explicit)

- **Images:** JPEG and PNG embed. WebP/AVIF/GIF/SVG, interlaced or
  16-bit PNGs, missing files and **remote http(s) image URLs** (never
  fetched server-side — SSRF) become a labelled placeholder and are
  counted in `images_failed`. The first three product images are tried
  in sort order. Local files resolve from `backend/public` assets,
  core media uploads (`/storage/uploads/...` ->
  `backend/storage/app/uploads/...`, uploads subtree only — private
  storage is never read), or `CATALOG_PDF_IMAGE_DIR` when set
  (traversal/symlink-safe); `data:image/jpeg|png;base64` URIs also work.
  Per-image cap 5 MiB, distinct embedded image streams cap 64 MiB per
  catalog, PNG inflation is capped at the exact expected size. Note the seeded demo catalog images are
  storefront `.webp` files, so demo catalogs show placeholders until
  products use JPEG/PNG media.
- **Fonts:** bundled DejaVu has no CJK glyphs. ja/zh catalogs render
  missing glyphs as `?` and count them in `missing_glyphs` — set
  `font_regular_path`/`font_bold_path` to a CJK TrueType font (single
  `.ttf`; `.otf`/`.ttc` are rejected) for those locales.
- **Synchronous generation** in the admin request, throttled to
  10/minute; product count is capped by settings (≤2000). Very large
  catalogs should lower `max_products` or generate per category.
- No storefront/public endpoint, no scheduling/email, no stored PDF
  files, one template (no theme/color customization beyond
  title/subtitle).

## Uninstall

Disable keeps data. Uninstall with remove-data drops
`ext_catalog_pdf_settings` and `ext_catalog_pdf_generations`; core
catalog tables are never written by this plugin.
