# GDPR Data Requests — `siro/gdpr-requests` (Free)

"Download my data / delete my account" as a real request workflow:
shoppers submit export, erasure and rectification requests from
my-account (signed-in) or by verified email (guest buyers); an admin
reviews, approves and fulfils them with an audit trail and 30-day SLA
timers. Export is a portable JSON file; erasure anonymises per entity
and never deletes financial records.

Free-only by design (SPEC §2.2): compliance must not be paywalled —
there is no Pro package, no SKU-gated behaviour.

## What core already does (and this plugin does NOT rebuild)

Core ships synchronous export + anonymise under the `privacy` name
(`CustomerPrivacyService::export/anonymize`, `PrivacyController`,
`privacy_requests` receipt table). This plugin builds the request
workflow, the admin review and the extended entity coverage around
those services, calling them — never re-implementing them.

## Request types

| Type | Who | What happens |
|---|---|---|
| `export` | Signed-in + verified guest | JSON file assembled (core export + order lines, invoices, reviews, wishlist, loyalty, gift credit, affiliate, subscriptions, extension data) and emailed as a 7-day download link |
| `erasure` | Signed-in + verified guest | After admin approval + a **mandatory dry-run preview**, core `anonymize()` first, then the per-entity rules (§4 of the spec); prior export payloads in `privacy_requests.result_json` are scrubbed |
| `rectification` | Signed-in only | Shopper states the wrong field + the correct value; admin applies the correction to the core record |

## States + SLA

`received → identity_pending` (guests only, SLA clock **paused**) `→
under_review → approved → fulfilling → fulfilled → closed`, plus
`rejected`, `cancelled`, `blocked`, `expired`. SLA is 30 days by
default (`due_at = received_at + sla_days`, plus paused time for
guests). One open request per type per requester (a second one → 422
with the existing request id).

Erasure is **blocked**, not silently executed, when the customer has a
legal hold or an active gift-credit balance > 0. The block reason is
shown in the admin queue and emailed to the requester; fulfilment
re-runs when the block clears.

## Erasure rules (per entity)

Orders, invoices, payments, credit memos and financial evidence are
**retained in full** — never deleted, never rewritten. Addresses are
deleted; notification preferences zeroed; consent audit events
retained (GDPR Art. 7(1) proof); reviews retained with the author
resolving to `Deleted customer`; wishlists deleted; loyalty balance
forfeited and the account closed (ledger retained); affiliate referrer
link severed and the code deactivated, unpaid commission forfeited
(`pending`/`approved` → `forfeited`, paid commission retained);
subscriptions cancelled; review-request queue pending rows deleted,
sent/failed rows anonymised; preorder rows anonymised
(`customer_id`/`guest_email` → null); email-capture rows deleted;
ProductQ&A asker names anonymised (matched by name); outbox payloads
containing the email or customer id scrubbed; the plugin's own request
history retained as compliance proof.

## Guest verification

A guest submits with an order number + the email on that order and
receives a single-use verification link (token derived per request,
stored only as a SHA-256 hash, expires in 7 days). Until the click the
request sits in `identity_pending` with the SLA clock paused. "Didn't
get the email?" resends the **same** link: max 3 resends, at least 60s
apart (4th → 429). The plaintext guest email is held only while
`identity_pending` (column `guest_email_pending`) and is cleared on
verification, expiry or cancellation.

## Config keys (per store/channel, `ext_gdpr_settings`)

| Key | Range | Default |
|---|---|---|
| `sla_days` | 15–30 | 30 |
| `verify_expiry_days` | 1–14 | 7 |
| `export_download_days` | 1–14 | 7 |
| `request_retention_months` | 12–36 | 24 |
| `enabled` | bool | true |

## Mail

Four platform templates (Wave-0), bound in `boot()`:

| Event | Template |
|---|---|
| `gdpr-requests.received` | `gdpr_request_received` |
| `gdpr-requests.verify` | `gdpr_identity_verify` |
| `gdpr-requests.export-ready` | `gdpr_export_ready` |
| `gdpr-requests.closed` | `gdpr_request_closed` |

Request mail is transactional, never marketing-gated: it is sent
regardless of `marketing_email`, and the request path never consults
`ConsentService::hasMarketingConsent()`. A failed send is audit-logged
and never fails or rolls back the state change.

## Scheduler

The `gdpr-requests.due` tick (platform `commerce:scheduled`,
`gdpr_requests` result key) runs four sweeps: expire unverified guest
requests, auto-close fulfilled requests after 7 days, delete expired
export files, purge request records past retention.

## Export files

Export files live outside the webroot at
`backend/storage/app/gdpr-exports/<sha256(download-token)>.json` and
are streamed through the download route (never redirected to). The
payload is never stored in any DB column.

## Install / enable / disable / uninstall

- **Install:** migrations run via `ExtensionMigrationRunner::migrate`
  (batch-1 workaround); manifest validates (schema v2).
- **Enable:** registers the mail bindings + the due-tick listener +
  the slot components (`my-account`, `footer`). No backfill: past core
  instant actions appear read-only in the "Direct (core)" panel.
- **Disable:** slot components unrender; routes are not mounted (the
  loader only mounts enabled extensions); the due consumer processes
  nothing. Open requests keep their state and SLA clock (wall-time).
- **Uninstall (keep data):** tables kept; reinstall reuses open
  requests (their SLA clocks kept running).
- **Uninstall (remove data):** drops `ext_gdpr_requests`,
  `ext_gdpr_request_events`, `ext_gdpr_settings`; deletes any
  undownloaded export files. Core tables untouched.

> **Warning:** removing the plugin's tables deletes the merchant's
> GDPR audit trail. The uninstall confirmation must say so in plain
> language; "remove data" is never the silent default.

## Admin

Panels under Extensions → GDPR requests (section Commerce): Overview
(stats), Request queue (table, overdue first; guest requesters show
as their email domain only — never the full address), Settings
(table). Row actions (approve / reject / block / dry-run / fulfil /
close) are API calls under `/api/ext/siro/gdpr-requests/admin/…`
(`cap:gdpr-requests:manage`). The "Direct (core)" list shows core's
instant export/anonymise executions read-only.

## Storefront

- `my-account` slot (priority 100, signed-in only): request form
  (export / erasure / rectification) with the plain-language erasure
  summary before submit, plus the "My requests" status list with SLA
  due dates and download links.
- `footer` slot (priority 105): "Your data" link opening the guest
  modal (order number + email + type); the modal fetches nothing on
  page load — only when opened.

## Tests

`backend/tests/Feature/ExtensionGdprRequestsTest.php` — state machine,
SLA pause, dedupe, guest verify/resend, dry-run gate, blocked
erasure, export assembly, consent non-gating, due-scan sweeps,
lifecycle, pack/verify/QIT.
