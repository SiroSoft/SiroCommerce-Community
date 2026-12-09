# Adyen Payments — `siro/adyen-payments`

Adyen as a core payment gateway (`adyen`): per store/channel settings,
hosted-checkout sessions with redirect (`POST /sessions`), HMAC-signed
standard webhooks with notification idempotency, and capture / refund /
void (cancel) modifications. Storefront messaging mounts on the
`checkout` slot. Payment methods (cards and local payment methods) are
whatever the merchant's Adyen account has enabled — Adyen's hosted page
presents them.

> **Not live-verified.** Sandbox mode runs a deterministic fake transport
> (no network, `CS_fake_*` session ids, `psp_fake_*` references) and is
> fully testable without credentials — it does **not** call Adyen's test
> API, so a real test API key is not exercised in sandbox mode. Live mode
> posts the documented Adyen Checkout API contract below to
> `https://{live_prefix}-checkout-live.adyenpayments.com/checkout/v71`,
> but it has **not** been verified against a real merchant account:
> going live requires an Adyen merchant account, live API key + merchant
> account + live URL prefix + client key, a configured standard webhook
> with its HMAC key, and an end-to-end verification pass (session →
> hosted checkout → webhook → capture → refund → void) before taking
> real payments.

## Settings (per store/channel, `ext_adyen_settings`)

| Key | Notes |
|---|---|
| `enabled` | gateway on/off for the scope |
| `mode` | `sandbox` (fake transport) or `live` |
| `api_key`, `merchant_account`, `hmac_key`, `client_key` | credentials; all four encrypted at rest with the core Encrypter (`APP_KEY` required), only ever returned masked (`••••1234`) to admin. Empty string clears, a masked value keeps the stored secret. The client key alone is public by design and is exposed in the public payload while enabled. `hmac_key` must be the hex HMAC key from the Adyen Customer Area |
| `live_prefix` | live URL prefix from the Customer Area (not a secret); required for live mode |
| `return_url` | where Adyen returns the shopper after hosted checkout (https URL or storefront path) |
| `currencies` | ISO allowlist (defaults in code: major 2-decimal currencies, merchant-editable). Zero-decimal (JPY, VND…) and three-decimal (KWD…) currencies are excluded by default because amounts are passed in minor units as-is — review before adding |
| `countries` | shopper-country allowlist for eligibility (ISO 3166-1 alpha-2) |
| `min_amount_minor` / `max_amount_minor` | eligibility bounds in minor units, `0` = no limit |
| `auto_capture` | on = `captureDelayHours: 0` (immediate capture); off = `captureDelayHours: -1` (manual capture via the gateway) |
| `show_on_checkout` | storefront messaging surface |

Admin UI: **Adyen payments** page (settings form with masked credentials
+ recent sessions) and Extensions → Adyen Payments panels. Settings are
written through `PUT /api/ext/siro/adyen-payments/admin/settings`
(`adyen:manage`, owner/admin).

## Routes (`/api/ext/siro/adyen-payments/`)

| Route | Auth | Purpose |
|---|---|---|
| `GET admin/settings` | `adyen:manage` | settings, masked credentials, admin table |
| `PUT admin/settings` | `adyen:manage` | upsert settings |
| `GET admin/sessions` | `adyen:manage` | recent Adyen sessions for the scope |
| `GET public` | public | enabled/mode/client_key/currencies/countries for storefront messaging (no secrets) |
| `POST public/eligibility` | public | `{amount_minor, currency, country?}` → `eligible` + reason codes (`disabled`, `not_configured`, `currency_not_supported`, `country_not_supported`, `below_minimum`, `above_maximum`) |
| `POST public/sessions` | public | guest-safe session creation: `{order_number, email, country?}`; amount/currency come from the order; returns `session_id` + `redirect_url` |
| `POST public/status` | public | guest-safe status for the return page: `{order_number, email}` → payment state only |
| `POST webhook` | public, signed | Adyen standard notification, see contract below |

Core checkout can also select `payment_provider=adyen`; authorize creates
the session and returns `requires_action` with `redirect_url`. Session
creation is idempotent per order + amount + currency. The browser return
(`return_url`) is **not** proof of payment — state changes only via
signed webhooks or modification calls; the return page should poll
`POST public/status`.

## Webhook contract

Configure a standard webhook in the Adyen Customer Area pointing at
`POST /api/ext/siro/adyen-payments/webhook` with HMAC signing enabled,
and store the hex HMAC key in settings. Every notification item must
carry a valid `additionalData.hmacSignature`: base64 HMAC-SHA256 over
`pspReference:originalReference:merchantAccountCode:merchantReference:amount.value:amount.currency:eventCode:success`
(colons/backslashes in values escaped), keyed by the hex-decoded HMAC
key. Invalid signatures are rejected 401 and change nothing. The
endpoint answers `[accepted]` on success, as Adyen expects.

Event mapping (`eventCode`, `success=true`): `AUTHORISATION` →
`authorized` (`success=false` → `failed`), `CAPTURE` → `captured`
(`success=false` after a local capture → back to `authorized`),
`REFUND` → `partially_refunded`/`refunded`, `CANCELLATION` /
`CANCEL_OR_REFUND` → `voided`, `CHARGEBACK` → `chargeback`. Unmapped
event codes are acknowledged and ignored after signature verification.
Replays are idempotent per scope + notification identity
(`ext_adyen_events` unique key); a replayed notification returns
`duplicate: true` internally and applies no second effect. Amount and
currency on `AUTHORISATION`/`CAPTURE` must match the session; `REFUND`
amount must be positive and never exceed the captured amount, its
currency must match, `originalReference` (when present) must be the
authorised payment's PSP reference, and `merchantAccountCode` must be
the merchant account configured for the scope.

## Capture / refund / void

Through the core gateway (`authorize` / `capture` / `refund` / `cancel`):
capture and void require an `authorized` payment with a PSP reference,
refunds require `captured`/`partially_refunded` and never exceed the
captured amount. Live calls use the documented modification endpoints
(`/payments/{pspReference}/captures|refunds|cancels`) with `X-API-Key`
and a stable `Idempotency-Key`. Adyen confirms modifications
asynchronously by webhook. Every accepted modification is written to
the `ext_adyen_modifications` ledger (kind, PSP reference, amount,
status) and recorded locally; the confirming webhook is matched to
that ledger row — by PSP reference, else the oldest pending row of the
same kind + amount — so it confirms the money movement instead of
counting it a second time (a refund issued outside this plugin, e.g.
in the Adyen Customer Area, is counted once as its own confirmed row).
The order moves to `paid` only on a successful `CAPTURE` webhook, never
on local capture acceptance. A failed confirmation webhook rolls the
local state back: capture failure returns session + payment to
`authorized` with captured amount cleared (and an order already marked
paid by older behaviour is moved to `failed`), refund failure restores
the refunded total, and cancellation failure restores `authorized`.

## Disable / uninstall

Disable: gateway, routes and storefront slot disappear; settings,
sessions and events are kept. Uninstall with data removal drops
`ext_adyen_settings`, `ext_adyen_sessions`, `ext_adyen_events` and
`ext_adyen_modifications`; core
orders/payments are untouched.

## Limits

- Hosted checkout (session + redirect) only — no Drop-in/Components
  embedded card fields, no tokenization/recurring, no split payments,
  no partial captures (capture is for the full authorized amount).
- Sandbox is a fake transport, not Adyen's test environment; live mode
  is implemented from Adyen's documented API contract and is **not
  live-verified** (see the note at the top).
- Zero/three-decimal currencies need a merchant review before being
  added to the allowlist (minor-unit amounts are passed as-is).
- Adyen does not send an `Idempotency-Key` header; the webhook route
  declares the `webhook` token so the core provider-webhook exemption
  applies (HMAC verification + `ext_adyen_events` replay dedupe guard
  it instead).
