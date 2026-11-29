# Loyalty Points (`siro/loyalty-points`) — Free, v1.0.0

Automatic points accrual on settled orders, my-account balance and history,
and points burn at checkout — built as integration + UI over the **core
loyalty engine**. Points live in core; this plugin only wires accrual, burn,
and display.

## What core owns / what this plugin owns

| Concern | Owner |
|---|---|
| Points balance (`loyalty_accounts`) + ledger (`loyalty_ledger`) | Core (`CustomerEngagementService`) |
| Earn math: 1 point per 100 minor, settled orders only, 1-year expiry | Core (fixed; not configurable in v1) |
| Refund reversal | Core (already wired) |
| Tiers / member pricing | Core (`customer_loyalty_snapshot`) |
| Coupon issue / evaluation / usage accounting | Core (`CouponService`) |
| Accrual trigger wiring (`payment.captured` → core `earn()`) | This plugin |
| Burn UX + coupon minting + redemption-intent records | This plugin |
| Balance + history UI, PDP earn line, cart/checkout burn | This plugin |
| Earn/burn settings | This plugin (`ext_loyalty_settings`) |

**Hard rules:** no second ledger, no own balance, no own tiers, no direct SQL
into core tables. The plugin stores no points balance anywhere — if you find
a points-balance column in `ext_loyalty_*`, that is a bug.

## How burn works (coupon-mediated, v1)

1. The shopper picks how many points to burn in the cart/checkout. The
   plugin mints a single-use, fixed-amount coupon (`PTS-` + 10 chars,
   `usage_limit: 1`, valid 7 days by default) through `CouponService` and
   records a `reserved` redemption row. **The balance is untouched.**
2. The shopper applies the code in the core coupon field. The quote applies
   the fixed discount; place re-evaluates it.
3. When the order using the coupon is placed, the plugin debits the points
   exactly once via core `redeem()` (idempotency key
   `loyalty-redeem:{coupon_code}`). The `order.placed` listener is the
   primary path; the order-result page calls the `consume` endpoint as a
   fallback (e.g. the code was pasted into a different cart). Both paths
   verify the placed order actually used the coupon (order
   `promotion_evidence_json`) before debiting — an order placed without the
   code never debits points.

Points-as-tender ("pay with points" inside the checkout flow) is a named v2
and is **not** built here.

## Settings (admin, per store/channel)

| Key | Default | Validation |
|---|---|---|
| `points_value_minor` | 10 | 1–10,000 (1 point = ₫10 by default, ~10% back at the core earn rate) |
| `min_burn_points` | 100 | ≥ 0 (0 = no minimum) |
| `max_burn_points_per_order` | 0 | ≥ 0 (0 = no cap) |
| `burn_coupon_valid_days` | 7 | 1–30 |
| `auto_accrual_enabled` | 1 | 0/1 (accrual listener gate) |
| `burn_enabled` | 1 | 0/1 (burn endpoints + UI gate) |
| `active` | 1 | 0/1 (extension kill switch) |

The earn rate (1 point per 100 minor) is **read-only** — it is set by core
and shown in the admin with a note. It is not a writable setting.

## Lifecycle

- **Enable:** accrual starts on the next settled order; burn goes live.
  No backfill: orders settled while the plugin was disabled do not accrue
  retroactively.
- **Disable:** accrual stops, burn returns 422, reserved redemptions are
  voided and their coupons disabled (otherwise a shopper could use a points
  coupon while the consume listener is off and get a discount whose points
  are never debited). **Points are untouched — they live in core.**
- **Uninstall, keep data:** `ext_loyalty_*` tables kept; reinstall reuses
  settings + `consumed` rows. (Reserved rows are voided on shutdown, as on
  disable — fail-safe; see the lane report.)
- **Uninstall, remove data:** drops `ext_loyalty_settings` +
  `ext_loyalty_redemptions` only. Core `loyalty_accounts` /
  `loyalty_ledger` / `coupons` are never touched — a remove-data uninstall
  must not delete a single customer point.

## Guest orders

Guest orders have no `customer_id`: no accrual, no burn, no history. The PDP
earn line still renders ("Sign in to earn N points"). A guest who later
creates an account does not retroactively earn for past guest orders.

## Routes (under `/api/ext/siro/loyalty-points/`)

| Method + path | Auth | Purpose |
|---|---|---|
| `GET history` | `auth` | Own ledger history via the core contract |
| `GET settings/public` | `public` | `points_value_minor`, `min_burn_points`, `burn_enabled` for display |
| `POST burn` | `auth` | Reserve a burn (mint the points coupon) |
| `POST burn/void` | `auth` | Void a reservation + disable its coupon |
| `POST consume` | `auth` | Order-result fallback consume |
| `GET admin/overview` | `cap:loyalty-points:manage` | Stats (core ledger totals + redemption counts) |
| `GET admin/redemptions` | `cap:loyalty-points:manage` | Redemption table, filter by state |
| `GET/PUT admin/settings` | `cap:loyalty-points:manage` | Settings read/write |

No secrets are stored or logged by this plugin.
