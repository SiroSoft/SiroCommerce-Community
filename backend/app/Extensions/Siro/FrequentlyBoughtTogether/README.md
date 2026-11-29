# Frequently Bought Together — `siro/frequently-bought-together` (Free, v1.0.0)

Frequently bought together on the product page and affinity cross-sell in the
cart, powered by the core Smart affinities engine (hourly co-purchase rollup).
No affinity data is stored by this plugin.

## What it does

- **PDP block (upgraded in place):** the core `ProductFbt` block gains
  per-item Add to Cart, an "Add all" button, a settings gate, and
  `recommendation_impression` tracking (`source: "co-purchase"`).
- **Cart block (new):** a `cart`-slot component that fetches affinities for
  the cart's line variants, merges + dedupes + excludes in-cart items, and
  caps at `max_items`. It renders above core's generic "You may also like"
  cross-sell; the two sections coexist (same as the PDP, where the FBT block
  sits above `RecommendationSurface`).
- **Admin control plane:** per-placement enable/disable (PDP, cart),
  `max_items` (1–4, default 4), cart fallback (`hide` default |
  `bestsellers`).

## Settings

| Key | Type | Default | Notes |
|---|---|---|---|
| `pdp_enabled` | bool | `true` | PDP block on/off. |
| `cart_enabled` | bool | `true` | Cart block on/off. |
| `max_items` | int 1–4 | `4` | Caps items shown on both placements (4 is the core API cap). |
| `cart_fallback` | `hide` \| `bestsellers` | `hide` | What an empty cart block does. |

Settings are scoped per store + channel (one row per scope in
`ext_fbt_settings`). The admin endpoints are `GET/PUT admin/settings` and
`GET admin/stats` under `/api/ext/siro/frequently-bought-together/` (capability
`fbt:manage`); the storefront reads `GET public` (throttled, no auth).

## Cold start / fallback

The block **hides** whenever the affinities API returns no items or fails, on
both placements, by default. The heading "Frequently bought together" appears
only above genuine affinity items — never above bestsellers or catalog order.

- **PDP:** no block at all on a cold-start store. The PDP already shows
  `RecommendationSurface` ("Also like") below, so shoppers still see
  recommendations.
- **Cart, `cart_fallback = hide` (default):** no FBT block; the generic
  `CartCrossSell` ("You may also like") still renders.
- **Cart, `cart_fallback = bestsellers` (admin opt-in):** the FBT block is
  still hidden when there are no affinities; the generic cross-sell already
  IS the bestsellers/catalog-order list, so nothing extra renders. The setting
  is retained so a future server-side merge can honour it without a settings
  migration. It never relabels the generic block as "Frequently bought
  together".

The block appears automatically once customers buy products together; it stays
hidden until then. New co-purchases appear after the next hourly rollup (up to
~1h17m delay). There is no manual "recompute now" button — the rollup is
core-owned (`smart:aggregate`, hourly at :17).

## Uninstall behavior

- **Disable:** PDP block hidden (gate), cart block absent. No data deleted.
- **Uninstall (keep data):** settings row kept; reinstall reuses it.
- **Uninstall (remove data):** the `ext_fbt_settings` row is deleted. The core
  affinity tables are untouched (core data, never plugin data).
- **Known behavior (uninstall trap, accepted):** uninstalling the plugin
  removes the admin control plane, the cart block, and Add-to-Cart — but the
  PDP reverts to the v0.3.1 link-only `ProductFbt` block, which is core UI
  that shipped before this plugin. Uninstall does not remove the block from
  the PDP. To hide it as well would be a core change, not plugin work.

## No secrets

This plugin stores no credentials and reads no secrets. The public settings
endpoint exposes only the four settings keys above.
