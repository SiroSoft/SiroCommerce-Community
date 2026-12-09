# siro/google-merchant-feed

Free module: scheduled RSS 2.0 XML product feed for **Google Merchant
Center** (free listings + Shopping ads), per store/channel scope.
Shares the catalog feed pipeline in
`App\Modules\Catalog\Application\ProductFeed` with
`siro/meta-catalog-feed`; only the Google formatter and its settings
table are plugin-owned.

## What it does

- One settings row per scope in `ext_google_merchant_feed_settings`
  (`UNIQUE (store_id, channel_id)`): `enabled`, `storefront_base_url`,
  `external_account_id` (Merchant Center id, informational in v1),
  `target_country`, `additional_targets` (up to 10
  `{country, locale, currency}` feeds), `default_brand`,
  `default_channel_category`, `condition`, `include_out_of_stock`,
  `include_variants`, `max_items` (default 10000, hard max 50000),
  optional flat `shipping_price_minor` + `shipping_country` (the amount is in the feed currency of each target).
- Feed items are the scoped active catalog (store + channel + locale +
  currency): one item per active variant with `g:item_group_id`,
  title/description/link (`{base}/product/{slug}`), images,
  availability from inventory (`on_hand - reserved`, backorder and
  preorder aware), `g:price` = regular price and `g:sale_price` when
  `compare_price_minor` is higher, condition, brand, GTIN/MPN,
  `g:google_product_category`, `g:product_type` breadcrumb,
  color/size/material/pattern/gender/age_group from variant options,
  and shipping weight.
- GTIN/MPN/condition are merchant mappings (core has no GTIN column)
  stored in the shared `ext_product_feed_identifiers` table; a valid
  POS barcode (`ext_pos_barcodes`, when that plugin's table exists) is
  used as GTIN fallback. Category → Google taxonomy mapping lives in
  the shared `ext_product_feed_category_map` (`feed_channel=google`).
  Both shared tables are created by whichever feed plugin installs
  first and survive uninstall-remove-data of one channel.
- A variant priced in another currency is converted only when core has
  an active `pricing_currency_rates` row; otherwise it is excluded and
  counted in diagnostics — prices are never invented.
- Every feed fetch is logged in `ext_product_feed_runs` (pruned after
  90 days) so admin can see when Merchant Center last fetched.

## Routes

Mounted under `/api/ext/siro/google-merchant-feed/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `google-merchant-feed:manage` | Settings + generated `feed_urls` |
| `PUT` | `admin/settings` | `google-merchant-feed:manage` | Save settings (requires `Idempotency-Key`) |
| `GET` | `admin/diagnostics` | `google-merchant-feed:manage` | Item stats, exclusions, pre-submission issues, last fetch |
| `GET` | `admin/mappings` | `google-merchant-feed:manage` | Categories + variant identifiers |
| `PUT` | `admin/mappings` | `google-merchant-feed:manage` | Bulk-save mappings (GTIN check digit validated) |
| `GET` | `feed` (alias `feed.xml`) | none, throttled 60/min | The Merchant Center feed document |

`feed` (alias `feed.xml`) takes scope in query params because Google's fetcher cannot
send headers, e.g.
`feed?store_id=default&channel_id=web&locale=en&currency=USD&country=US`.
It answers `404` while the feed is disabled for that scope. The
document only republishes data the storefront already shows.

## Honest limits (v1)

- **Feed URL only.** The Content API for Shopping (OAuth / service
  account, incremental updates, live disapproval sync) is **not
  implemented and not live-verified** — it needs a real Merchant
  Center account. `admin/diagnostics` is a *pre-submission* check
  computed locally (missing image/GTIN/brand/category, invalid GTIN,
  non-HTTPS links…), not Google's disapproval report.
- Website claim/verification, shipping/returns policy setup and
  account review happen in Merchant Center and are the merchant's.
- No tax/shipping rules beyond the optional flat shipping price;
  configure Merchant Center shipping settings for anything richer.

## Uninstall behavior

- **Disable**: feed routes unmount, settings and mappings kept.
- **Uninstall keep data**: settings table stays, reinstall reuses it.
- **Uninstall remove data**: drops `ext_google_merchant_feed_settings`
  only; shared `ext_product_feed_*` mapping/run tables intentionally
  survive for the Meta channel.
