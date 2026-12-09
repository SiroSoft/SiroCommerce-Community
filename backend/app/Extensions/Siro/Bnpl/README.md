# BNPL — `siro/bnpl`

Buy-now-pay-later providers **Klarna**, **Afterpay** and **Affirm** as core
payment gateways (`bnpl_klarna`, `bnpl_afterpay`, `bnpl_affirm`), with
per store/channel settings, eligibility checks, hosted session/redirect
creation and signed webhook state mapping. Storefront messaging mounts on
the `checkout` and `pdp.below-atc` slots.

> **Not live-verified.** Sandbox mode runs a deterministic fake transport
> (no network, `sandbox.<provider>.example` redirects) and is fully
> testable without keys. Live mode posts the session contract below to the
> provider base URL, but it has **not** been verified against a real
> merchant account: going live requires a partner/merchant contract with
> each provider, merchant credentials, and per-provider payload mapping
> review during onboarding (Klarna/Afterpay/Affirm APIs differ in session,
> authorization and capture semantics).

## Settings (per store/channel + provider, `ext_bnpl_settings`)

| Key | Notes |
|---|---|
| `enabled` | provider on/off for the scope |
| `mode` | `sandbox` (fake transport) or `live` |
| `merchant_id`, `api_key`, `webhook_secret` | credentials; secrets encrypted at rest with the core Encrypter (`APP_KEY` required), only ever returned masked (`••••1234`). Empty string clears, a masked value keeps the stored secret |
| `min_amount_minor` / `max_amount_minor` | eligibility bounds in minor units, `0` = no limit |
| `installments` | messaging installment count (defaults: Klarna 4, Afterpay 4, Affirm 12) |
| `countries` / `currencies` | ISO allowlists (provider defaults seeded in code, merchant-editable) |
| `show_on_pdp` / `show_on_checkout` | storefront messaging surfaces |

Admin UI: Extensions → BNPL panels (provider settings + sessions tables,
credentials masked). Settings are written through
`PUT /api/ext/siro/bnpl/admin/settings` (`bnpl:manage`, owner/admin).

## Routes (`/api/ext/siro/bnpl/`)

| Route | Auth | Purpose |
|---|---|---|
| `GET admin/settings` | `bnpl:manage` | all providers, masked credentials, admin table |
| `PUT admin/settings` | `bnpl:manage` | upsert one provider (`provider` field required) |
| `GET admin/sessions` | `bnpl:manage` | recent sessions for the scope |
| `GET public` | public | enabled providers for storefront messaging (no credentials) |
| `POST public/eligibility` | public | `{amount_minor, currency, country?, provider?}` → per-provider `eligible` + reason codes (`disabled`, `not_configured`, `currency_not_supported`, `country_not_supported`, `below_minimum`, `above_maximum`) + installment amount |
| `POST public/sessions` | public | guest-safe hosted session: `{provider, order_number, email, country?}`; amount/currency come from the order; returns `provider_ref` + `redirect_url` |
| `POST webhook/{provider}` | public, signed | provider callback, see contract below |

Core checkout can also select `payment_provider=bnpl_klarna|bnpl_afterpay|bnpl_affirm`
(aliases `klarna`, `afterpay`, `affirm`); authorize creates the hosted
session and the place-order response carries `payment_redirect_url`.

## Session / redirect contract

`create_session` payload: `order_id`, `payment_id`, `amount_minor`,
`currency`, `country`, `installments`, `idempotency_key`, `success_url`,
`cancel_url`. Expected response: a session reference (`provider_ref` /
`session_id` / `id`) and a redirect (`redirect_url` / `url` /
`checkout_url`). Capture/refund/cancel post to
`/sessions/{ref}/capture|refund|cancel` on the provider base URL
(`BNPL_<PROVIDER>_API_BASE_URL` env override) with HTTP Basic merchant
credentials. Sessions are idempotent per order + provider + amount.

## Webhook contract

`POST /api/ext/siro/bnpl/webhook/{provider}` with header
`X-Bnpl-Signature: <hex HMAC-SHA256 of the raw body>` (optional `sha256=`
prefix) keyed by the provider's configured webhook secret. Payload:
`{event_id, type|status, provider_ref|session_id}`. Replays are idempotent
(`ext_bnpl_events` unique per provider + event). State mapping:
`approved/authorized → authorized`, `paid/captured/completed/settled →
captured` (order → `paid`, `payment.captured` emitted),
`declined/failed → failed`, `cancelled/voided → cancelled`,
`refunded → refunded`, `partially_refunded → partially_refunded`.

## Env / deploy notes for Team 1

- Migration `20261206131701_create_ext_bnpl.php` (settings/sessions/events).
- `APP_KEY` must be set before saving credentials (encryption at rest).
- Optional: `BNPL_KLARNA_API_BASE_URL`, `BNPL_AFTERPAY_API_BASE_URL`,
  `BNPL_AFFIRM_API_BASE_URL`, `STOREFRONT_PUBLIC_URL`, `PAYMENT_HTTP_TIMEOUT`.
- Enable the extension, configure each provider in sandbox first, verify
  the fake redirect + signed webhook flow, then switch to `live` only
  after the merchant contract and keys are in place.
