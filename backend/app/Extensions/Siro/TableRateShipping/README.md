# Table Rate Shipping (`siro/table-rate-shipping`)

Merchant-defined shipping price tables: zones (country/region) ×
condition tiers (total weight in grams, cart subtotal in minor units,
or item count). Built original for SiroCommerce; no third-party code
or copy.

## How pricing works

- A **zone** matches a destination when its country list contains the
  destination country (or `*` for every country) and its region list
  is empty (every region) or contains the destination region
  (case-insensitive). Region matching uses the address form's
  city/province field.
- A **rate** is one tier inside a zone: an inclusive `[min, max]`
  band on its condition (`max` empty = open-ended top tier), a fixed
  price in minor units, an optional per-unit surcharge charged for
  every started `per_unit_step` above the band minimum, and an
  optional `free_over_minor` subtotal threshold at/above which the
  rate ships free. Each rate carries one currency and only quotes in
  that currency.
- Applicable rates are ordered by zone priority, then rate priority,
  then amount (lower priority numbers win). The shopper's selected
  rate, when still applicable, is charged. Amounts are always
  recomputed from the rate rows at quote time — a stored cart
  selection only remembers which rate was picked, never a trusted
  price. If a picked rate stops applying (destination or cart
  changed, rate disabled), the quote falls back to the
  highest-priority applicable rate.
- Overlap guard: two enabled tiers with the same zone, label,
  condition and currency may not overlap (one method's table must be
  unambiguous). Different labels (Standard vs Express) may overlap.

## Enabling

1. Install + enable the extension (admin → Extensions, or the
   lifecycle API). Migrations create `ext_table_rate_zones`,
   `ext_table_rate_rates`, `ext_table_rate_selections`.
2. Set `SHIPPING_PROVIDER=table` in the backend environment. This
   routes the checkout/cart quote (`ConfiguredRateProvider`) and the
   PDP estimate (`ShippingEstimateService`) through this table,
   mirroring the flat-rate wiring. Without it, zones/rates can be
   managed and previewed but checkout keeps the previous provider.
3. Define at least one zone + rate per currency you sell in. A
   `*`-country zone is the catch-all; without an applicable rate the
   quote fails with "No shipping rate available for the destination"
   rather than silently charging free shipping. The PDP estimate
   fails the same way — it never falls back to a native amount that
   checkout would refuse to charge. Zone countries are required:
   an empty country list is rejected, never silently widened to
   `*`; type `*` explicitly only for a zone that really ships
   worldwide.

Weight comes from `product_variants.weight_g × qty`; variants with
zero/unknown weight contribute 0 g (set real weights, or price by
subtotal/item count).

## Surfaces

- Admin: **Table rate shipping** page (zones + rates CRUD, quote
  preview, CSV import/export) plus extension panels
  (`admin/status|zones|rates`). Requires `table-rate:manage`.
- Storefront: cart + checkout slot — destination country/region,
  live rate list from the backend, radio selection bound to the cart;
  selecting re-quotes so the displayed total is the charged total.
- API: `admin/status|zones|rates|preview|export|import`,
  `public/rates` (cart-token bound), `public/select` (idempotent).
- CSV columns: `zone_name,countries,regions,zone_priority,zone_enabled,label,condition_type,min_value,max_value,price_minor,per_unit_minor,per_unit_step,free_over_minor,currency,priority,enabled`.
  Import upserts zones by name and tiers by
  zone+label+condition+min+currency, so re-importing never duplicates.
  Invalid rows are reported by line; valid rows apply, and a bad row
  never creates or modifies a zone (the whole row is validated
  first). Boolean columns accept `1/0`, `true/false`, `yes/no`,
  `on/off`; anything else is a row error. Zones without rates export
  as zone-only rows (rate columns blank) and re-import as zones.
  Export prefixes formula-like text (`=`, `+`, `-`, `@`) with an
  apostrophe for spreadsheet safety; import strips that prefix, so
  such names round-trip unchanged.

## Honest limits

- Subtotal conditions and `free_over_minor` thresholds use the
  **pre-discount** merchandise subtotal (unit price x quantity).
  Coupon, member and gift discounts, tax and shipping itself are not
  deducted first: a discount that drops the payable total below a
  free-over threshold does not revoke free shipping, and a subtotal
  tier is chosen by the gross subtotal, not the discounted one. The
  PDP estimate likewise uses variant price x quantity before any
  discount.
- No carrier integration: no labels, shipments or live tracking (the
  carrier lifecycle methods throw "not supported"). ETA shown on the
  PDP estimate is the core configured estimate window, not per-rate.
- One condition per rate (weight OR subtotal OR item count); combined
  conditions (weight AND subtotal) are not supported.
- Region matching is exact-name against the city/province field; no
  postal-code ranges.
- No per-product shipping classes, handling fees, or tax-on-shipping
  rules beyond core tax handling.
- The admin nav label follows the existing admin shell pattern
  (hard-coded English nav labels app-wide); page copy itself is fully
  localized (en/vi/de/ja/zh).

## Uninstall

Disable keeps data. Uninstall with data removal drops the three
`ext_table_rate_*` tables; core tables are untouched. Remember to
move `SHIPPING_PROVIDER` off `table` before disabling, or quotes
fail loud by design.
