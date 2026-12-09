# Razorpay Payments — `siro/razorpay-payments`

Razorpay as a core payment gateway (`razorpay`): per store/channel settings,
Razorpay order creation, the Checkout.js contract, checkout signature
verification, signed webhooks with event idempotency, capture and refunds.
Storefront messaging mounts on the `checkout` slot. Payment methods
(UPI, cards, netbanking, wallets, EMI…) are whatever the merchant's
Razorpay account has enabled — Razorpay Checkout presents them.

> **Not live-verified.** Test mode runs a deterministic fake transport
> (no network, `order_fake_*` / `pay_fake_*` / `rfnd_fake_*` refs) and is
> fully testable without keys — it does **not** call Razorpay's test API,
> so a real `rzp_test_…` key pair is not exercised in test mode. Live mode
> posts the documented Razorpay API contract below to
> `https://api.razorpay.com/v1`, but it has **not** been verified against
> a real merchant account: going live requires a Razorpay merchant
> account, live keys, a configured webhook endpoint, and an end-to-end
> verification pass (order → checkout → verify → webhook → capture →
> refund) before taking real payments.

## Settings (per store/channel, `ext_razorpay_settings`)

| Key | Notes |
|---|---|
| `enabled` | gateway on/off for the scope |
| `mode` | `test` (fake transport) or `live` |
| `key_id`, `key_secret`, `webhook_secret` | credentials; all three encrypted at rest with the core Encrypter (`APP_KEY` required), only ever returned masked (`••••1234`) to admin. Empty string clears, a masked value keeps the stored secret. The key id alone is public by design and is exposed in the public/checkout payload while enabled (Checkout.js needs it) |
| `currencies` | ISO allowlist (defaults in code: INR + major 2-decimal currencies, merchant-editable). Zero-decimal (JPY, VND…) and three-decimal (KWD…) currencies are excluded by default because amounts are passed in minor units as-is — review before adding |
| `min_amount_minor` / `max_amount_minor` | eligibility bounds in minor units, `0` = no limit. Razorpay's own INR floor (100 paise) always applies |
| `auto_capture` | `payment_capture=1` on the Razorpay order; off = authorize first, capture later via the gateway |
| `show_on_checkout` | storefront messaging surface |

`key_id` must look like `rzp_test_…` / `rzp_live_…` and its prefix must
match `mode` (a live key in test mode, or vice versa, is rejected 422).

Admin UI: Extensions → Razorpay Payments panels (settings + orders tables,
credentials masked). Settings are written through
`PUT /api/ext/siro/razorpay-payments/admin/settings` (`razorpay:manage`,
owner/admin).

## Routes (`/api/ext/siro/razorpay-payments/`)

| Route | Auth | Purpose |
|---|---|---|
| `GET admin/settings` | `razorpay:manage` | settings, masked credentials, admin table |
| `PUT admin/settings` | `razorpay:manage` | upsert settings |
| `GET admin/orders` | `razorpay:manage` | recent Razorpay orders for the scope |
| `GET public` | public | enabled/mode/key_id/currencies for storefront messaging (no secrets) |
| `POST public/eligibility` | public | `{amount_minor, currency}` → `eligible` + reason codes (`disabled`, `not_configured`, `currency_not_supported`, `below_minimum`, `above_maximum`) |
| `POST public/orders` | public | guest-safe order creation: `{order_number, email}`; amount/currency come from the order; returns the Checkout.js contract |
| `POST public/verify` | public, signed | `{razorpay_order_id, razorpay_payment_id, razorpay_signature}` from the Checkout.js handler; signature-verified server-side |
| `POST webhook` | public, signed | Razorpay callback, see contract below |

Core checkout can also select `payment_provider=razorpay`; authorize
creates the Razorpay order. Note: the core place-order response only
surfaces `payment_redirect_url`, and Razorpay Checkout is a JS modal, not
a redirect — the storefront should fetch the Checkout.js contract from
`POST public/orders` (order number + email) after placing the order, open
Checkout.js, then post the handler response to `POST public/verify`.
Order creation is idempotent per order + amount + currency.

## Checkout contract

`POST public/orders` (and gateway authorize) returns:

```json
{
  "razorpay_order_id": "order_…",
  "state": "pending",
  "amount_minor": 12000,
  "currency": "INR",
  "mode": "test",
  "key_id": "rzp_test_…",
  "checkout": {
    "key_id": "rzp_test_…",
    "amount": 12000,
    "currency": "INR",
    "order_id": "order_…",
    "name": "Razorpay",
    "description": "Order SC-…"
  }
}
```

The storefront loads `https://checkout.razorpay.com/v1/checkout.js`, opens
it with `checkout` (`key` = `key_id`), and on success posts
`razorpay_order_id`, `razorpay_payment_id`, `razorpay_signature` to
`POST public/verify`. Verification is HMAC-SHA256 of
`razorpay_order_id + "|" + razorpay_payment_id` keyed by the key secret,
compared with `hash_equals`. A configured key secret is required for
verification even in test mode. With `auto_capture` on, a verified payment
is recorded `captured` (order → `paid`, `payment.captured` emitted);
otherwise `authorized` until captured through the gateway.

## Capture / refund / cancel

Through the core gateway (`capture`, `refund`, `cancel` operations):
capture posts `/payments/{razorpay_payment_id}/capture` with amount +
currency; refund posts `/payments/{razorpay_payment_id}/refund` and tracks
cumulative refunded amounts (partial refunds supported, over-refund
rejected). Cancel before capture is a local state change only — Razorpay
has no void in this contract, the authorization expires on Razorpay's
side.

## Webhook contract

`POST /api/ext/siro/razorpay-payments/webhook` with header
`X-Razorpay-Signature: <hex HMAC-SHA256 of the raw body>` keyed by the
configured webhook secret. The event id is taken from
`X-Razorpay-Event-Id` when present, else a hash of the body; replays are
idempotent (`ext_razorpay_events` unique per scope + event). Payment
amount/currency must match the stored order or the webhook is rejected.
State mapping: `payment.authorized → authorized`,
`payment.captured` / `order.paid → captured` (order → `paid`,
`payment.captured` emitted once), `payment.failed → failed`,
`refund.processed → refunded / partially_refunded` by cumulative amount.
Unmapped events — and correctly signed events for orders this store never
recorded — are acknowledged with `ignored: true` after signature
verification so Razorpay stops retrying them; unsigned webhooks are
rejected 401 without revealing whether the order exists. Out-of-order
events never regress a settled payment (e.g. `payment.authorized` after
capture/refund is ignored), a replayed checkout signature is a duplicate,
and a `refund.processed` webhook for a refund already recorded through
the gateway is deduplicated by provider refund id.

## Known limitations

- Core commerce scope currencies are currently VND/USD/EUR/JPY/CNY, so an
  INR storefront scope cannot be expressed yet. Razorpay eligibility and
  order currency are independent of the scope currency: an order whose
  currency is INR (or another allowlisted currency) can be paid through
  Razorpay while the storefront scope currency stays a core-supported one.
- Test mode is a fake transport, not Razorpay's test API (see above).
- No Razorpay Payment Links, subscriptions, route/split payments, or
  dispute handling; unmapped webhook events are acknowledged as ignored.

## Env / deploy notes for Team 1

- Migration `20261208130001_create_ext_razorpay_payments.php`
  (settings/orders/events).
- `APP_KEY` must be set before saving credentials (encryption at rest).
- Optional: `RAZORPAY_API_BASE_URL` (default `https://api.razorpay.com/v1`),
  `PAYMENT_HTTP_TIMEOUT`.
- Enable the extension, configure in test mode first, verify the fake
  order + signed verify/webhook flow, then switch to `live` with live keys
  and point the Razorpay dashboard webhook at
  `/api/ext/siro/razorpay-payments/webhook` (events: `payment.authorized`,
  `payment.captured`, `payment.failed`, `order.paid`, `refund.processed`)
  only after the merchant account is verified.
