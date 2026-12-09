# Square Payments — `siro/square-payments`

Square card payments as the core `square` payment gateway, with per
store/channel settings, country/currency eligibility, guest-safe payment
creation, capture (complete), void (cancel), refund and signed webhook
state mapping. The storefront card form mounts on the `checkout` slot.
While enabled, this plugin overrides the env-configured core Square
provider with its per-scope settings.

> **Not live-verified.** Sandbox mode runs a deterministic fake transport
> (no network, `sq_fake_*` refs) and is fully testable without keys.
> Production mode posts the documented Square Payments API contract
> (`POST /v2/payments`, `/v2/payments/{id}/complete`,
> `/v2/payments/{id}/cancel`, `POST /v2/refunds` on
> `https://connect.squareup.com` with a Bearer access token and pinned
> `Square-Version`), but it has **not** been verified against a real
> Square merchant account: going live requires a Square seller account in
> a supported country, production credentials, a webhook subscription,
> and an end-to-end sandbox-then-production verification by the merchant.
> The Web Payments SDK card element likewise needs real sandbox
> application/location IDs before it can tokenize a test card.

## Settings (per store/channel, `ext_square_settings`)

| Key | Notes |
|---|---|
| `enabled` | Square on/off for the scope |
| `mode` | `sandbox` (fake transport) or `production` (`live` accepted as alias) |
| `capture_mode` | `automatic` (Square `autocomplete=true`, captured at creation) or `manual` (authorized first, capture later; Square authorizations expire, capture promptly) |
| `access_token`, `application_id`, `location_id`, `webhook_signature_key` | all four encrypted at rest with the core Encrypter (`APP_KEY` required), only ever returned masked (`••••1234`) from admin endpoints. Empty string clears, a masked value keeps the stored secret. Application ID + location ID are public Square identifiers and are exposed to the storefront for the Web Payments SDK; the access token and signature key never leave the backend |
| `webhook_notification_url` | must be byte-identical to the webhook subscription URL configured in Square; it is part of the signed payload |
| `min_amount_minor` / `max_amount_minor` | eligibility bounds in minor units, `0` = no limit |
| `countries` / `currencies` | ISO allowlists seeded from Square seller countries (US, CA, AU, JP, GB, IE, FR, ES) and their location currencies; merchant-editable |
| `show_on_checkout` | storefront checkout slot surface |

Admin UI: Commerce → Square Payments (settings form + payments table with
capture/refund/void actions, credentials masked), plus the generic
Extensions panels. Settings are written through
`PUT /api/ext/siro/square-payments/admin/settings`
(`square-payments:manage`, owner/admin).

## Routes (`/api/ext/siro/square-payments/`)

| Route | Auth | Purpose |
|---|---|---|
| `GET admin/settings` | `square-payments:manage` | settings, masked credentials, admin table |
| `PUT admin/settings` | `square-payments:manage` | upsert scope settings |
| `GET admin/payments` | `square-payments:manage` | recent payments for the scope |
| `POST admin/payments/{id}/capture` | `square-payments:manage` | complete an authorized payment |
| `POST admin/payments/{id}/refund` | `square-payments:manage` | refund `{amount_minor?}` (default: remaining captured balance) |
| `POST admin/payments/{id}/void` | `square-payments:manage` | cancel an authorized payment |
| `GET public` | public | storefront config (application/location IDs, mode, allowlists; never secrets) |
| `POST public/eligibility` | public | `{amount_minor, currency, country?}` → `eligible` + reason codes (`disabled`, `not_configured`, `currency_not_supported`, `country_not_supported`, `currency_country_mismatch`, `below_minimum`, `above_maximum`) |
| `POST public/payments` | public | guest-safe payment: `{order_number, email, source_id, country?}`; amount/currency come from the order; replaying a paid order returns the existing payment instead of charging again |
| `POST webhook` | public, signed | Square event callback, see contract below |

Core checkout can select `payment_provider=square`. Core place-order does
not carry a card token, so authorize records a pending intent and returns
`requires_action`; the shopper then completes payment with the checkout
slot card form (order number + email + Web Payments SDK `source_id`)
through `POST public/payments`. When a `source_id` is supplied in the
gateway context, authorize creates the payment immediately.

## Payment state mapping

Square `APPROVED → authorized`, `COMPLETED → captured` (order → `paid`,
`payment.captured` emitted once), `CANCELED → cancelled`,
`FAILED → failed`, refund `COMPLETED → refunded` / `partially_refunded`
by refunded balance. Capture/void/refund are state-guarded and
idempotent in their target state; refund amounts cannot exceed the
captured balance. Square idempotency keys are derived per attempt
(order + amount + currency + source token, ≤45 chars).

## Webhook contract

Subscribe in Square to `payment.created`, `payment.updated`,
`refund.created`, `refund.updated` pointing at
`POST /api/ext/siro/square-payments/webhook`, and store that exact URL in
`webhook_notification_url` plus the subscription's signature key.
Square sends `x-square-hmacsha256-signature: base64(HMAC-SHA256(
notification_url + raw_body, signature_key))`; verification is
constant-time and happens before any payment data is revealed. Replays
are idempotent (`ext_square_events` unique per `event_id`).

## Env / deploy notes for Team 1

- Migration `20261208124501_create_ext_square_payments.php`
  (settings/payments/events). Uninstall remove-data drops `ext_square_*`.
- `APP_KEY` must be set before saving credentials (encryption at rest).
- Optional: `SQUARE_API_BASE_URL` (point it at
  `https://connect.squareupsandbox.com` with sandbox credentials and
  `production` mode to verify against Square's real sandbox before
  going live), `SQUARE_API_VERSION`,
  `SQUARE_WEBHOOK_NOTIFICATION_URL` (fallback when the admin setting is
  empty), `PAYMENT_HTTP_TIMEOUT`.
- Enable the extension, configure sandbox first (fake transport + test
  source `cnon:card-nonce-ok`; a source containing `declined` simulates a
  decline), verify the guest payment + signed webhook flow, then switch
  to `production` only after merchant onboarding and live verification.
- Limits: card payments only (no Square gift cards, ACH, Cash App Pay,
  Afterpay-via-Square, subscriptions, or in-person Terminal); no 3-D
  Secure / SCA challenge handling beyond what the Web Payments SDK
  tokenization returns; partial capture is not supported (Square
  complete captures the full authorized amount).
