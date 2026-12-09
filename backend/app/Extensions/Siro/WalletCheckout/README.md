# Wallet Checkout — `siro/wallet-checkout`

**Apple Pay** and **Google Pay** through Stripe PaymentIntents, as the
`wallet_stripe` core payment gateway. This complements
`siro/stripe-checkout` (hosted Checkout redirects, env-key based) with the
wallet payment-request flow: per store/channel settings, payment-request
eligibility, PaymentIntent creation for an order, confirm, the Apple Pay
domain-association file and signed Stripe webhooks. Storefront surface
mounts on the `checkout` slot.

> **Not live-verified.** Sandbox mode runs a deterministic fake transport
> (`pi_fake_*` intents, no network) and is fully testable without keys.
> Live mode calls the Stripe API, but it has **not** been verified against
> a real merchant account: going live requires a Stripe merchant account
> with Apple Pay / Google Pay enabled, publishable + secret keys, a webhook
> endpoint secret, and Apple Pay domain verification (below). The
> storefront still needs Stripe.js / the payment request sheet to confirm
> the returned `client_secret` in the browser.

## Settings (per store/channel, `ext_wallet_settings`)

| Key | Notes |
|---|---|
| `enabled`, `apple_pay_enabled`, `google_pay_enabled` | wallet toggles |
| `mode` | `sandbox` (fake transport) or `live` |
| `publishable_key` | `pk_test_…` / `pk_live_…`, public by design (env fallback `STRIPE_PUBLISHABLE_KEY`) |
| `secret_key`, `webhook_secret` | encrypted at rest with the core Encrypter (`APP_KEY` required), only ever returned masked. Empty string clears, a masked value keeps the stored secret. Env fallbacks: `STRIPE_SECRET_KEY` / `PAYMENT_STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET` |
| `merchant_name`, `merchant_country` | payment-request sheet identity (ISO country) |
| `min_amount_minor` / `max_amount_minor` | eligibility bounds, `0` = no limit |
| `countries` / `currencies` | ISO allowlists (empty countries = unrestricted; currencies default USD/EUR) |
| `apple_pay_domain`, `domain_association_content` | Apple Pay domain verification (below) |
| `show_on_checkout` | storefront surface toggle |

Admin UI: Extensions → Wallet Checkout panels (settings + sessions tables,
secret keys masked). Settings are written through
`PUT /api/ext/siro/wallet-checkout/admin/settings`
(`wallet-checkout:manage`, owner/admin).

## Routes (`/api/ext/siro/wallet-checkout/`)

| Route | Auth | Purpose |
|---|---|---|
| `GET admin/settings` | `wallet-checkout:manage` | settings, masked secrets, admin table |
| `PUT admin/settings` | `wallet-checkout:manage` | upsert settings |
| `GET admin/sessions` | `wallet-checkout:manage` | recent wallet sessions for the scope |
| `GET public` | public | storefront config (publishable key only when enabled) |
| `POST public/eligibility` | public | `{amount_minor, currency, country?, wallet?}` → per-wallet `eligible` + reason codes (`disabled`, `wallet_disabled`, `not_configured`, `domain_not_verified`, `currency_not_supported`, `country_not_supported`, `below_minimum`, `above_maximum`) |
| `POST public/sessions` | public | guest-safe PaymentIntent: `{wallet, order_number, email, country?}`; amount/currency from the order; returns `client_secret` + `publishable_key` |
| `POST public/confirm` | public | `{order_number, email}` re-reads the intent status and maps it onto payment/order |
| `GET public/domain-association` | public | Apple Pay domain-association file content (`text/plain`, 404 until configured) |
| `POST webhook` | public, signed | Stripe webhook, see below |

Core checkout can also select `payment_provider=wallet_stripe` (aliases
`apple_pay`, `google_pay`, `wallet`); authorize creates the PaymentIntent
and returns `requires_action` with the `client_secret`.

## Apple Pay domain verification

1. In the Stripe dashboard, register the storefront domain for Apple Pay
   and download the domain-association file Stripe issues.
2. Save the domain in `apple_pay_domain` and paste the file content into
   `domain_association_content`.
3. Expose the content at
   `https://<storefront-domain>/.well-known/apple-developer-merchantid-domain-association`
   (reverse-proxy that path to
   `GET /api/ext/siro/wallet-checkout/public/domain-association` with the
   store/channel scope headers, or serve the same content statically).
   Apple fetches it from the storefront domain itself — the plugin endpoint
   alone does not complete verification.
4. Live Apple Pay eligibility reports `domain_not_verified` until the
   association content is saved.

## Webhook contract

`POST /api/ext/siro/wallet-checkout/webhook` with Stripe's
`Stripe-Signature: t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">`
header, verified against the configured webhook secret with a 300s
tolerance. Events: `payment_intent.succeeded → captured` (order → `paid`,
`payment.captured` emitted), `payment_intent.amount_capturable_updated →
authorized`, `payment_intent.payment_failed → failed`,
`payment_intent.canceled → cancelled`, `charge.refunded → refunded`.
Replays are idempotent (`ext_wallet_events` unique per Stripe event id).
Point the Stripe webhook endpoint at this URL with those events enabled.

## Env / deploy notes for Team 1

- Migration `20261206131702_create_ext_wallet_checkout.php`
  (settings/sessions/events).
- `APP_KEY` must be set before saving secret keys (encryption at rest).
- Optional env fallbacks: `STRIPE_PUBLISHABLE_KEY`, `STRIPE_SECRET_KEY`,
  `STRIPE_WEBHOOK_SECRET`, `STRIPE_API_BASE_URL`, `PAYMENT_HTTP_TIMEOUT`.
- Enable the extension, verify the sandbox fake flow end to end, then
  switch to `live` only after the Stripe account, keys, webhook endpoint
  and Apple Pay domain verification are in place.
