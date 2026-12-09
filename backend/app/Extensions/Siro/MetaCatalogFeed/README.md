# siro/meta-catalog-feed

Free module: scheduled RSS 2.0 XML catalog feed for **Meta Commerce
Manager** — Facebook/Instagram Shops and Advantage+ catalog ads — per
store/channel scope. Shares the catalog feed pipeline in
`App\Modules\Catalog\Application\ProductFeed` with
`siro/google-merchant-feed`; only the Meta formatter and its settings
table are plugin-owned.

## What it does

- One settings row per scope in `ext_meta_catalog_feed_settings`
  (`UNIQUE (store_id, channel_id)`): `enabled`, `storefront_base_url`,
  `external_account_id` (Meta catalog id, informational in v1),
  `target_country`, `additional_targets` (up to 10
  `{country, locale, currency}` feeds), `default_brand`,
  `default_channel_category`, `condition`, `include_out_of_stock`,
  `include_variants`, `max_items` (default 10000, hard max 50000),
  optional flat shipping fields (kept for parity; Meta shipping is
  configured in Commerce Manager).
- Feed items are the scoped active catalog (store + channel + locale +
  currency): one item per active variant grouped by `g:item_group_id`
  (Meta variant grouping), title/description/link
  (`{base}/product/{slug}`), images, availability in Meta vocabulary
  (`in stock` / `out of stock` / `preorder` / `available for order`
  for backorder) from inventory (`on_hand - reserved`),
  `g:quantity_to_sell_on_facebook`, `g:price` = regular price and
  `g:sale_price` when `compare_price_minor` is higher, condition,
  brand, GTIN/MPN, category, `g:product_type` breadcrumb,
  color/size/material/pattern/gender/age_group from variant options,
  and shipping weight.
- GTIN/MPN/condition are merchant mappings (core has no GTIN column)
  stored in the shared `ext_product_feed_identifiers` table; a valid
  POS barcode (`ext_pos_barcodes`, when that plugin's table exists) is
  used as GTIN fallback. Category mapping lives in the shared
  `ext_product_feed_category_map` (`feed_channel=meta`). Both shared
  tables are created by whichever feed plugin installs first and
  survive uninstall-remove-data of one channel.
- A variant priced in another currency is converted only when core has
  an active `pricing_currency_rates` row; otherwise it is excluded and
  counted in diagnostics — prices are never invented.
- Every feed fetch is logged in `ext_product_feed_runs` (pruned after
  90 days) so admin can see when Meta last fetched the scheduled feed.

## Routes

Mounted under `/api/ext/siro/meta-catalog-feed/`:

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `admin/settings` | `meta-catalog-feed:manage` | Settings + generated `feed_urls` |
| `PUT` | `admin/settings` | `meta-catalog-feed:manage` | Save settings (requires `Idempotency-Key`) |
| `GET` | `admin/diagnostics` | `meta-catalog-feed:manage` | Item stats, exclusions, pre-submission issues, last fetch |
| `GET` | `admin/mappings` | `meta-catalog-feed:manage` | Categories + variant identifiers |
| `PUT` | `admin/mappings` | `meta-catalog-feed:manage` | Bulk-save mappings (GTIN check digit validated) |
| `GET` | `feed` (alias `feed.xml`) | none, throttled 60/min | The scheduled catalog feed document |

`feed` (alias `feed.xml`) takes scope in query params because Meta's fetcher cannot
send headers, e.g.
`feed?store_id=default&channel_id=web&locale=en&currency=USD&country=US`.
Paste that URL into Commerce Manager as a scheduled feed. It answers
`404` while the feed is disabled for that scope. The document only
republishes data the storefront already shows.

## Honest limits (v1)

- **Scheduled feed URL only.** The Catalog API batch update (Meta app
  + system-user token + app review, live rejection sync) is **not
  implemented and not live-verified** — it needs a real Commerce
  Manager catalog and Meta app review. `admin/diagnostics` is a
  *pre-submission* check computed locally, not Meta's rejection
  report.
- Domain verification, catalog/shop setup and policy review happen in
  Commerce Manager and are the merchant's.

## Uninstall behavior

- **Disable**: feed routes unmount, settings and mappings kept.
- **Uninstall keep data**: settings table stays, reinstall reuses it.
- **Uninstall remove data**: drops `ext_meta_catalog_feed_settings`
  only; shared `ext_product_feed_*` mapping/run tables intentionally
  survive for the Google channel.
