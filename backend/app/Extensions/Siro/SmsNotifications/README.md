# SMS Notifications (`siro/sms-notifications`)

Order-event SMS (placed / paid / shipped / delivered / cancelled /
refunded) plus OTP verification, scoped per store/channel. Original
implementation; the provider contract follows the public Twilio /
Vonage SMS API shapes.

## Verification status — read this first

**Not live-verified.** No Twilio/Vonage merchant keys were available
in the build environment, so the live HTTP adapters are covered by
fake-transport contract tests only (payload mapping, auth headers,
failure recording, webhook signature). The built-in `fake` provider
is a deterministic sandbox: it records messages in the delivery log
with stable `fake_…` ids and never touches the network, so the full
flow (consent → order → log → webhook → retry) can be dogfooded
without keys. **Real delivery requires merchant keys** for Twilio or
Vonage, a sender ID/number the provider has approved, and a test-send
to a real phone before relying on it.

## How it works

Core events drive everything; no core code is modified:

| Core event | SMS event | Notes |
| --- | --- | --- |
| `order.placed` | `placed` | Consent resolved by cart (guest) or customer |
| `payment.captured` | `paid` | |
| `fulfillment.shipped` | `shipped` | `{tracking}` from the package row |
| `fulfillment.delivered` | `delivered` | |
| `order.transitioned` → `cancelled` | `cancelled` | Other transitions ignored |
| `order.refunded` | `refunded` | `{amount}` from the refund payload |

Listeners never throw into core: a disabled/unconfigured plugin, a
missing consent, or a provider failure is recorded/returned, never
allowed to break checkout, payment, or fulfillment.

## Consent / opt-out (hard gate)

- **No consent, no SMS.** Order and OTP messages require an opted-in
  consent row for the phone in the scope. Opt-in is explicit
  (`consent: true`) from the checkout slot (linked by cart for
  guests, by account for members — customer linkage is derived
  server-side from the signed-in user, never trusted from the body)
  or the my-account slot. Consent is timestamped with source+locale.
- **Opt-out always works**: storefront endpoint, admin action, or an
  inbound `STOP` webhook. It applies even when settings are disabled
  and creates a tombstone for unknown phones. Re-opt-in requires a
  fresh explicit consent.
- Phone numbers are validated as E.164 (`+84901234567`). A national
  number starting with `0` is accepted when the merchant sets
  `default_country_code` (e.g. `+84`). Admin surfaces only ever show
  masked numbers (`+84•••••567`).

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/sms-notifications/admin/settings`
(permission `sms-notifications:manage`)

- `enabled`, `provider` (`fake` sandbox | `twilio` | `vonage`),
  `sender_id` (alphanumeric ≤11 chars or E.164), `store_name`
  (`{store_name}` placeholder), `default_country_code`
- Twilio: `twilio_account_sid`, `twilio_auth_token`
- Vonage: `vonage_api_key`, `vonage_api_secret`
- `webhook_secret` — HMAC/shared-secret for the status webhook
- `events` — per-event on/off (`placed`, `paid`, `shipped`,
  `delivered`, `cancelled`, `refunded`)
- `templates` — per event × locale (`en`, `vi`, `ja`, `de`, `zh`)
  overrides; empty restores the built-in default. Placeholders:
  `{store_name}`, `{order_number}`, `{total}`, `{amount}`,
  `{tracking}`, `{code}` (OTP template only, and required there).
  Unknown placeholders are rejected at save time.
- `otp_enabled`, `rate_limit_per_hour` (per phone, default 10),
  `daily_cap` (per scope, default 1000)

Credentials are stored encrypted at rest (sodium secretbox, key
derived from `APP_KEY`, `JWT_SECRET` fallback) and only returned
masked (`••••1234` + `has_*`). Sending the masked placeholder keeps
the stored value; empty string clears it. Rotating `APP_KEY`
requires re-entering credentials.

## Delivery, idempotency, retry, rate limits

- One delivery-log row per scope+order+event+phone (unique dedupe
  key): replayed core events never re-send. Test/OTP sends are not
  deduped.
- Per-phone hourly rate limit + per-scope daily cap. Over-limit
  messages are logged as `rate_limited` with a retry time instead of
  being sent (anti SMS-pumping/spam).
- Provider failures are logged `failed` with a sanitized error
  (status code only — never the provider body, credentials, or full
  phone) and exponential backoff: 60s, 120s, 240s, 480s, max 5
  attempts. `POST admin/messages/{id}/retry` retries one message
  (consent and rate limit re-checked); `POST admin/process-retries`
  processes due retries. **v1 limitation:** retry processing is
  admin-triggered — wire `process-retries` to cron for unattended
  operation.
- Admin delivery log: `GET admin/messages` (filter `status`,
  `event_type`), consents at `GET admin/consents`, counts at
  `GET admin/status`. `POST admin/test-send {phone, locale}` sends
  the localized test template (merchant verification; bypasses
  consent, still rate-limited and logged).

## OTP

`POST otp/send {phone, locale}` + `POST otp/verify {phone, code}`
(public, throttled). Requires `otp_enabled` **and** an opted-in
consent for the phone — OTP here verifies known customers, it is
not an anonymous signup channel, which bounds SMS-pumping abuse.
Codes are 6 digits, HMAC-hashed at rest (never stored or logged in
plaintext; the OTP message body is never persisted), expire in
5 minutes, allow 5 verify attempts, max 3 sends/hour/phone, and are
single-use. OTP messages cannot be retried — request a new code.
There is no core auth hookup in v1: the storefront/your flow calls
send/verify and decides what a valid code unlocks.

## Status webhook

`POST webhook/status` (public, throttled). Authenticate with either:

- `X-Sms-Signature: sha256=<hex HMAC-SHA256 of the raw body with the
  webhook secret>`, or
- `X-Webhook-Secret: <secret>`

A bad signature is rejected (401) before any state change. Body:

```json
{"provider_message_id": "SM…", "status": "delivered"}
{"type": "inbound", "from": "+84901234567", "text": "STOP"}
```

Statuses: `sent`, `delivered`, `failed`, `undelivered`. Replays are
idempotent and `delivered` is terminal. Point your provider's
delivery-status/inbound webhook (via a small relay that adds the
signature) at this endpoint — Twilio/Vonage native webhook formats
differ, so a relay mapping to the contract above is required.

## Storefront

Checkout slot: phone + explicit consent checkbox (renders only when
the backend reports the plugin enabled). My-account slot: current
consent status, opt-in form, opt-out. All copy is localized
(en/vi/ja/de/zh); the backend remains the source of truth for
consent, templates, and sending.

## Uninstall

Disable unplugs routes and listeners (data kept). Uninstall with
remove-data drops `ext_sms_settings`, `ext_sms_consents`,
`ext_sms_messages`, `ext_sms_otp`; core tables are untouched.
