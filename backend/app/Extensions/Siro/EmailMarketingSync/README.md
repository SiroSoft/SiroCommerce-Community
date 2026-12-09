# Email Marketing Sync (`siro/email-marketing-sync`)

Klaviyo / Mailchimp subscriber + commerce-event sync, scoped per
store/channel.

## Why this exists (and what it does not replace)

Core marketing automation and the Email Capture Popup plugin own
capture, consent recording, and on-platform campaigns. This plugin only
mirrors **marketing-consented** subscribers and their commerce events to
the merchant's external email platform (Klaviyo or Mailchimp). It never
sends email itself and never writes core consent.

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/email-marketing-sync/admin/settings`
(permission `email-marketing-sync:manage`)

- `enabled`, `provider` (`klaviyo` | `mailchimp`), `double_opt_in`
  (default on)
- Klaviyo: `klaviyo_api_key`, `klaviyo_list_id`
- Mailchimp: `mailchimp_api_key`, `mailchimp_audience_id`,
  `mailchimp_server_prefix` (e.g. `us1`, `eu12`)
- `webhook_secret` — shared secret for the unsubscribe webhook

Keys/secrets are stored encrypted at rest (sodium secretbox, key
derived from `APP_KEY`, `JWT_SECRET` fallback) and only returned masked
(`••••1234` + `has_*`). Sending the masked placeholder keeps the stored
value; empty string clears it. Rotating `APP_KEY` requires re-entering
keys.

## Consent / GDPR rules

- A subscriber syncs **only** with marketing consent, proven one of
  three ways: core `ConsentService::hasMarketingConsent()` (customer
  preference or session ledger, when `customer_id`/`session_id` are
  supplied), an email-capture row with `consented_at`, or an explicit
  `marketing_consent: true` opt-in on the subscribe call (recorded with
  a timestamp). No consent → `422`, nothing stored, no provider call.
- Events sync only for subscribers already consented in this scope.
- Double opt-in: Mailchimp members are created as `pending`; Klaviyo
  double opt-in is a list-level Klaviyo setting (enable it there) and
  the local row records `pending` until confirmation.
- Unsubscribe webhook: `POST webhook/unsubscribe` with header
  `X-Webhook-Secret: <webhook_secret>` and body `{email}` marks/creates
  a local tombstone; later syncs skip that email until a fresh explicit
  opt-in. Point your provider's unsubscribe/suppression webhook (via a
  small relay that adds the secret header) at this endpoint.
- Admin unsubscribe (`POST admin/unsubscribe`) tells the provider first
  (Mailchimp member `status=unsubscribed`, Klaviyo suppression job),
  then marks the local row.

## Endpoints

- `POST subscribe` (public, throttled) `{email, source?,
  marketing_consent?, customer_id?, session_id?}` — idempotent per
  scope+email+provider.
- `POST admin/sync-subscribers` `{limit?}` — bulk-sync consented
  email-capture subscribers (`consented_at IS NOT NULL` only); reports
  `synced/skipped/failed` and `capture_available`.
- `POST admin/events` `{email, event_type: placed_order|viewed_product,
  properties?, value_minor?, currency?}` — Klaviyo metric
  `Placed Order`/`Viewed Product` (value in major units, properties
  keep `value_minor`), Mailchimp member event `placed_order`/
  `viewed_product`. Every attempt is logged (`sent`/`failed`).
- `GET admin/status` — configured flag, subscriber counts by status,
  events synced. Also the admin "Sync status" panel.

Provider payload mapping lives in the service
(`klaviyoSubscribePayload`, `mailchimpMemberPayload`,
`klaviyoEventPayload`, `mailchimpEventPayload`) and is covered by
fake-transport contract tests.

## Verification status

**Not live-verified.** No Klaviyo/Mailchimp account keys were available
in this environment, so provider calls are covered by fake-transport
contract tests (payload mapping, headers, consent gating, webhook)
only. Before production use, sync one test subscriber + event against
a sandbox Klaviyo list and Mailchimp audience, confirm double opt-in
behavior, and wire the unsubscribe webhook relay.
