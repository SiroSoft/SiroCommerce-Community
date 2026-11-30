# Changelog — siro/abandoned-cart

All notable changes to this extension are documented here. Dates are UTC.

## [1.0.0] — 2026-11-26

### Added
- Abandoned-cart capture via the platform `cart.abandoned` event (emitted
  by the `commerce:scheduled` scan): stores a totals snapshot in
  `ext_abandoned_cart_snapshots` (scoped by `store_id` + `channel_id`).
- One consent-gated reminder email per cart with a deterministic recovery
  coupon (`AC-RECOVER-<8 hex of cart id>`, 10% off, 1 use, valid 7 days),
  sent only while marketing consent still holds
  (`ConsentService::hasMarketingConsent()`). The send is recorded in
  `ext_abandoned_cart_deliveries` under the scoped idempotency key
  `abandoned_cart:<cart_id>:step-1`, so a re-emitted event for the same
  cart is a no-op — the reminder is sent at most once per cart.
- The listener never throws, so a failure here cannot break the core
  scheduler flow. No consent, no customer row, or no valid email →
  snapshot is still saved, but no mail is sent and no delivery row is
  written.
- Admin overview, snapshots table and deliveries table
  (`GET admin/overview`, `GET admin/snapshots`, `GET admin/deliveries`).
- Dependency guard with Abandoned Cart Pro: uninstall is blocked (422)
  while Pro is enabled; disabling Pro falls back to this single reminder.

### Known limitations
- Snapshots are recorded under the platform default scope (`default` /
  `web`): core `carts` rows carry no `store_id` / `channel_id`, so true
  multi-store scoping needs core cart scope columns (platform gap, not a
  plugin bug).
