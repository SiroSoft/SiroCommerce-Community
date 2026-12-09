# Delivery Slots (`siro/delivery-slots`)

Delivery time slots scoped per store/channel: weekday delivery
windows with per-slot capacity, a lead-time cutoff, blackout dates
and an optional slot fee. Shoppers pick a date + window at checkout;
the pick is held against their cart, attached to the order when it
is placed, and released if the order is cancelled, fails, or is fully refunded.

## How it works

1. **Configure** (admin, permission `delivery-slots:manage`):
   settings, weekday windows, blackout dates.
2. **Pick** (storefront checkout slot): `GET public/availability`
   lists the next booking-window days with remaining capacity;
   `POST public/select` holds one seat for the cart (cart-token
   gated, like gift-card intents). Capacity is claimed with a single
   conditional UPDATE on an occupancy counter
   (`booked_count < capacity`), so concurrent checkouts cannot
   overbook the last seat. Holds expire after `hold_minutes` and are
   swept lazily on the next availability/select for that slot.
3. **Order**: `order.placed` converts the cart hold into a booking
   attached to the order. A hold that expired before the order landed
   re-claims its seat atomically; if the seat is gone the booking is
   marked `conflict` for the merchant instead of overbooking.
4. **Cancel**: an order transition to `cancelled`/`failed`/`refunded`
   (full refund) releases the seat exactly once.
5. **Fee**: the optional window fee rides the core shipping-fee
   adjuster registry, so it is included in the quote snapshot the
   order total is charged from. It is only charged while the hold is
   live and only when the fee currency matches the cart currency —
   never silently converted.

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/delivery-slots/admin/settings`

- `enabled`
- `timezone` — IANA name, or empty to inherit the store timezone
  (core `settings.timezone`, else the configuration default
  `Asia/Ho_Chi_Minh`). Every payload carries the resolved timezone
  and the storefront displays it next to the slots.
- `cutoff_hours` — lead time: a slot must start at least this many
  hours from now (store timezone) to be bookable.
- `booking_window_days` — how many days ahead shoppers can pick.
- `hold_minutes` — how long a checkout hold keeps its seat.
- `require_slot` — hard requirement: `checkout.before_place` vetoes
  placing an order without a held slot in this scope (pickup exempt;
  no enabled window = no veto, there is nothing to pick).

## Windows / blackouts / bookings (admin)

- `GET|PUT /api/ext/siro/delivery-slots/admin/windows`,
  `POST .../admin/windows/delete` — `weekday` (ISO 1=Mon..7=Sun),
  `start_time`/`end_time` (`HH:MM`, store timezone), `capacity`,
  `fee_minor` + `currency`, `label`, `enabled`, `sort`. Upsert by
  `id`, else by (weekday, start, end).
- `GET|PUT /api/ext/siro/delivery-slots/admin/blackouts`,
  `POST .../admin/blackouts/delete` — `blackout_date` + `reason`.
- `GET /api/ext/siro/delivery-slots/admin/bookings?date=&state=` —
  bookings/holds with the joined order number/state/email, so the
  merchant can see orders by slot/day.
- `GET /api/ext/siro/delivery-slots/admin/status`

The admin UI is the standard manifest-panel surface (Extensions →
Delivery slots): settings, windows, blackouts, bookings and status
tables. Writes go through the endpoints above.

## Storefront contract (public)

- `GET /api/ext/siro/delivery-slots/public/availability?days=` —
  `{enabled, timezone, cutoff_hours, booking_window_days,
  hold_minutes, require_slot, days: [{date, weekday, blackout,
  slots: [{window_id, start_time, end_time, capacity, booked,
  remaining, fee_minor, currency, available,
  unavailable_reason: blackout|cutoff|full|null}]}]}`.
- `POST /api/ext/siro/delivery-slots/public/select`
  `{cart_id, cart_token, date, window_id}` — hold a seat (409 when
  full, 422 when blackout/cutoff/outside the booking window).
- `POST /api/ext/siro/delivery-slots/public/release`
  `{cart_id, cart_token}` — drop the hold.
- `GET /api/ext/siro/delivery-slots/public/selection?cart_id=&cart_token=`

The checkout slot picker (`apps/storefront/src/plugins/delivery-slots`)
renders only when the plugin is enabled with windows, shows the
store timezone explicitly, disables full/cutoff/blackout slots, and
shows the optional fee. Copy lives in the 5 storefront locales
(en/vi/ja/de/zh) under `deliverySlots`.

## Limitations

- **Fee needs a fresh quote**: the fee enters the total via the
  shipping quote snapshot. The picker dispatches
  `siro:checkout-quote-refresh` after select/release so the displayed
  total re-quotes immediately, and the storefront re-quotes before
  placing; an API client that places against a stale snapshot will
  not include the fee (the booking still records it).
- **Pickup orders** do not pay the slot fee (core skips shipping-fee
  adjusters for pickup); do not offer slots for pickup-only stores.
- Holds are swept lazily (on availability/select for that slot), not
  by a cron; an expired hold on a slot nobody views keeps its counter
  seat until the next read — availability always sweeps first, so
  shoppers never see a phantom-full slot.
- One slot per order; no per-zone/per-carrier windows, no slot
  rescheduling after placement (cancel + rebook), no customer email
  for the chosen slot.
- Uninstall with data removal drops the `ext_delivery_slot*` tables;
  disable keeps data and unplugs routes/listeners/fee adjuster.
