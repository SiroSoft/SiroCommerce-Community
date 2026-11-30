# Changelog — siro/sticky-add-to-cart

All notable changes to this extension are documented here. Dates are UTC.

## [1.0.0] — 2026-11-26

### Added
- Sticky Add to Cart bar in the storefront `pdp.below-atc` slot (directly
  below the main Add to Cart button on the PDP). The bar pins to the bottom
  of the viewport once the shopper scrolls past the main button
  (desktop only — hidden on viewports ≤ 700px, where the core `.mobile-add`
  bar already provides a fixed bottom Add to Cart).
- The bar shows the product name, the price (when `show_price` is on) and
  an Add to Cart button. The button is a plain form POST to `/cart/add`,
  exactly like the core PDP button, so cart creation stays core-owned. The
  plugin adds the product's **default variant** (quantity 1); variant
  selection stays in the main Add to Cart flow.
- Scoped settings table `ext_sticky_atc_settings` (`UNIQUE (store_id,
  channel_id)`), with admin settings + stats (`GET admin/settings`,
  `GET admin/stats`). New scopes start inactive — the bar renders nothing
  until enabled.
- The bar never computes prices, totals, tax or shipping; it only displays
  the price the core product API returns.
