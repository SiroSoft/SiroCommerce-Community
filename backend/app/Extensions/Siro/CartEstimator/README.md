# Cart Estimator (`siro/cart-estimator`)

Free-only, estimate-only. Shipping-method quotes plus estimated tax and totals
directly on the cart page, via two core endpoints that already exist. The
plugin is display-only: it never changes a price, a quote, a snapshot, a cart
line, or an address.

## How it works

- The storefront slot component renders a destination form (country → region
  → optional postcode) below the purchase flow on the cart page.
- On submit it calls, in parallel:
  - `POST /api/storefront/shipping-estimate` once per distinct cart variant
    (cap 5) for the method list, ETAs, and per-method amounts; and
  - `GET /api/carts/{id}/quote?destination_country=…&destination_region=…`
    for the cart-wide totals.
- Shipping shown always comes from the estimate endpoint (the selected
  method's amount, else the cheapest method's amount). Tax shown is the
  quote's `tax_minor` when the D-1 live proof shows it moves with the
  destination; otherwise the tax line reads "Tax calculated at checkout."
  The quote's `shipping_minor` is never displayed (destination-blind, flat 0
  under the default rate provider) and never enters the total. Per-variant
  estimate amounts are never summed.
- Every result carries the estimate-is-not-a-quote disclosure and the
  `estimated` / `live` badge. Checkout re-quotes at place time and always
  wins.

## The coupon half is cut (G14)

The original C4 also had a coupon field on the cart page. It is cut from this
package: the voucher lives only in the purchase flow's client state, there is
no server-side coupon persistence on the cart, the `cart` slot is a sibling
after the flow with no state bridge, and the checkout hook discards its
return value so it cannot inject a coupon at place time. The full coupon +
estimate C4 re-enters only when platform lands G14 (a cart-level coupon
persistence contract or a slot→flow state bridge), decided in writing by the
coordinator followed by a spec refresh. Until then: no coupon field, preview,
storage, or application anywhere in this package, and the quote request
builder never emits a `coupon` query parameter (enforced by test).

## Config keys (admin settings, per store/channel)

| Key | Type | Default | Notes |
|---|---|---|---|
| `enabled` | bool | `true` | Off → the slot renders nothing, no estimate call is ever made |
| `default_country` | string(2) | `VN` | Prefill country for guests |
| `cache_ttl_seconds` | int 60–3600 | `300` | Client-side `sessionStorage` cache TTL per destination + variant fingerprint |
| `show_tax_line` | bool | `true` | Off → tax line always reads "calculated at checkout" |

## Data

- One table only: `ext_cart_estimator_settings` (`store_id` + `channel_id`
  NOT NULL, unique per scope, leading index). No shopper data is stored
  server-side: no destination, postcode, email, customer id, or cart id.
- No guest-mutation route exists. Admin routes require
  `cap:cart-estimator:manage`; the public settings GET is throttled.
- Audit-log gap (G6): no audit-log contract exists for extension routes yet;
  settings mutations are written to the structured error log with scope.

## Install / enable / disable / uninstall

- Install runs migration `20261129000041`; settings row is seeded with
  defaults on first enable.
- Disable: the slot renders nothing (public settings return
  `enabled: false`). Settings row kept.
- Uninstall (keep data): table kept; reinstall reuses the settings row.
- Uninstall (remove data): drops `ext_cart_estimator_settings`; core tables
  untouched. No other extension depends on this plugin.
