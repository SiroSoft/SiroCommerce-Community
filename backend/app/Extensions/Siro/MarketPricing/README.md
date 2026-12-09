# Market Pricing (`siro/market-pricing`)

Multi-currency market pricing scoped per store/channel: each market has
its own currency, exchange rate, price adjustment and rounding rule,
with optional explicit per-variant market prices and a deterministic
fallback to the base variant price.

## Why this exists (and what it does not replace)

Core pricing owns the base variant price (`product_variants.price_minor`
+ `currency`) and cart/checkout totals. This plugin adds **regional
display pricing**: a shopper in the EU market sees a EUR price derived
from the USD base (or an explicit EUR price the merchant pinned),
rounded the way that market expects (e.g. charm `…99`). It does not
change checkout totals or the order currency — the backend remains the
source of truth for money actually charged.

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/market-pricing/admin/settings`
(permission `market-pricing:manage`)

- `enabled`, `base_currency` (currency exchange rates are defined
  from), `default_rounding`, `fallback_to_base` (default on; when off,
  unresolved market prices report `source: unavailable` and the
  storefront hides them instead of showing a base-currency price)

## Markets (admin)

`GET|PUT /api/ext/siro/market-pricing/admin/markets`,
`POST /api/ext/siro/market-pricing/admin/markets/delete`

- `market_code` (e.g. `eu`, `us`, `jp`), `name`, `currency`
- `exchange_rate` (decimal, e.g. `0.92` EUR per USD, `25000` VND per
  USD) or `exchange_rate_micro` (integer micro-rate, rate × 1,000,000;
  stored form, so no float drift in the database)
- `price_adjustment_bps` — regional markup/markdown in basis points
  (`500` = +5%, `-1000` = −10%, range −9000…100000)
- `rounding_mode` — `inherit` (settings default) or one of the rules
  below; `enabled`, `sort`

## Explicit market prices (admin)

`GET|PUT /api/ext/siro/market-pricing/admin/prices`,
`POST /api/ext/siro/market-pricing/admin/prices/delete`

Pin `price_minor` (and optional `compare_price_minor`) for one variant
in one market. Currency is snapshotted from the market. Explicit prices
always win over conversion.

## Resolution order

For a variant in a market (`POST public/prices`
`{market_code, variant_ids[] | product_id}`):

1. explicit market price → `source: market_price`
2. converted base price (rate × adjustment × rounding) →
   `source: converted`
3. base variant price unchanged → `source: base_fallback` (plugin
   disabled, unknown/disabled market, or variant currency is not the
   configured base currency — conversion from a different currency is
   never silently attempted)

`GET public/markets` returns enabled markets only while the plugin is
enabled. The storefront renders the `pdp.below-atc` slot: market
selector + resolved price per variant, formatted with the market
currency. Every label comes from locale copy (EN/VI/DE/JA/ZH).

## Rounding rules

Applied to the converted minor amount (half-up first):

- `none` — exact converted minor amount
- `charm_99` / `charm_95` — round **up** to a price ending in `.99` /
  `.95` (zero-decimal currencies end in `99` / `95`, e.g. ¥1,299;
  three-decimal end in `.990` / `.950`)
- `nearest_whole` — nearest whole major unit (e.g. €92.00)
- `nearest_10` / `nearest_100` — nearest 10 / 100 major units
  (e.g. $96.60 → $100 at nearest_10, ¥15,550 → ¥15,600 at nearest_100)

A positive base price never converts to zero.

## Verification status

Pure internal logic — no provider, no fake transport. Covered by
backend Feature tests (conversion math incl. JPY/VND exponents,
adjustment, every rounding rule, explicit-price precedence, fallback
and `unavailable` semantics, scope isolation, auth matrix, packaging)
and storefront vitest (market selector, formatted market price,
fallback/unavailable hiding), plus a live rig check of the public
contract against the real backend.
