# Post-Purchase Review Requests (`siro/review-requests`)

Emails buyers one review request per delivered order line, N days after
delivery (default 7). Consent-gated and deduped. Feeds the product photo
review gallery (`siro/product-photo-reviews`) — batch 1 shipped the gallery
and core ships review submission + moderation, but nothing asked for reviews.

## How it works

- **Dual trigger.** Listens to `fulfillment.delivered` (primary — the real
  delivery event) and the `order.delivered` typed hook (secondary — manual
  transitions and pickup orders). Enqueue is keyed by
  `(store_id, channel_id, order_id, order_line_id)` with a unique
  constraint, so both signals firing for one order still yields one row
  per line.
- **Due queue.** `due_at = delivered_at + delay_days`. The platform
  `commerce:scheduled` tick emits `review-requests.due`; this plugin
  processes due rows (limit 100/tick), re-validating at send time: order
  `delivered`/`picked_up` (or a fulfillment `delivered`), no review yet
  for the line, marketing consent still true, mailer configured. Failures
  are recorded with `last_error` and retried up to 3 attempts; the admin
  can resend failed rows.
- **Consent.** Sends only when `ConsentService::hasMarketingConsent()` is
  true at send time (re-checked, not just at enqueue). Guest orders get
  no email in v1 (no consent record can be checked days after delivery).
- **Dedupe.** A `review.submitted` listener cancels still-pending rows for
  the line; a review found at send time marks the row `superseded`.
- **No storefront surface.** The email links to the existing my-account
  review form with `review_product` / `review_order` / `review_line`
  query params prefilled.

## Config

Settings live in `ext_review_requests_settings` (per store/channel):

- `delay_days` (1–30, default 7) — days after delivery before the ask.
- `enabled` (default true) — when false, due rows stay pending and no
  email is sent; they resume on re-enable.

Manifest `config` does NOT seed into `configuration_values` (batch-1 D1);
the settings table is the source of truth.

## Admin

- Overview stats: queued / sent / failed / superseded / cancelled, sends
  in last 7/30 days, attributed reviews, oldest pending due date.
- Requests table: order, product, customer, delivered/due/sent dates,
  status, attempts; row action **Resend** (failed rows only, idempotent).
- Settings: delay + enabled toggle (`PUT admin/settings`).

## Install / enable / disable / uninstall

- Install runs the two migrations via `ExtensionMigrationRunner::migrate`.
- Enable registers the listeners + the `review-requests.due` →
  `review_request` mail binding, and seeds default settings. No backfill:
  orders delivered before enablement are never enqueued.
- Disable deregisters the listeners (the `order.delivered` hook handler
  additionally gates on the lifecycle state — HookBus has no unregister
  API, see `Extension::isHookEnabled()`); pending rows stay pending and
  resume on re-enable. No email is ever sent while disabled.
- Uninstall (keep data) keeps the tables; reinstall reuses the queue.
- Uninstall (remove data) drops `ext_review_requests_*`; core tables are
  untouched. Blocked while `siro/review-requests-pro` is enabled (guard).

## Tables

- `ext_review_requests_settings` — per-scope settings.
- `ext_review_requests_queue` — one row per ask per order line.

No second review system: submission, verified-purchase check, per-line
uniqueness and moderation stay in core `ReviewService`.
