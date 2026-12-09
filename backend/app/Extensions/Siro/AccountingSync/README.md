# Accounting Sync (`siro/accounting-sync`)

QuickBooks Online / Xero sync for customers, paid order invoices and
refund credit notes, scoped per store/channel.

## Why this exists (and what it does not replace)

Core owns orders, invoices, credit memos and payments. This plugin only
mirrors those financial records into the merchant's external accounting
system (QuickBooks Online or Xero) so bookkeeping does not re-key sales.
It never changes order state, never posts payments, and never writes
core financial evidence.

## Settings (admin, per store/channel)

`GET|PUT /api/ext/siro/accounting-sync/admin/settings`
(permission `accounting-sync:manage`)

- `enabled`, `provider` (`quickbooks` | `xero`), `mode`
  (`sandbox` | `live`, default `sandbox`)
- QuickBooks: `qb_realm_id` (company id), `qb_client_id`,
  `qb_client_secret`, `qb_access_token`, `qb_refresh_token`
- Xero: `xero_tenant_id`, `xero_client_id`, `xero_client_secret`,
  `xero_access_token`, `xero_refresh_token`
- `income_account_ref` — QuickBooks sales item ref / Xero account code
  used on invoice and credit-note lines (defaults `1` / `200`)
- `sync_customers`, `sync_orders`, `sync_refunds` toggles (default on)

OAuth credentials are stored encrypted at rest (sodium secretbox, key
derived from `APP_KEY`, `JWT_SECRET` fallback) and only returned masked
(`••••1234` + `has_*`). Sending the masked placeholder keeps the stored
value; empty string clears it. Rotating `APP_KEY` requires re-entering
credentials. The deployment must set a stable `APP_KEY` (or
`JWT_SECRET`) before credentials can be stored.

## Sync model

- One record per (scope, provider, entity): `customer` (registered
  customer id, or `guest:<email>` for guest orders), `invoice` (order
  id, syncable states `paid` → `delivered` plus refunded states),
  `credit_note` (credit memo id).
- Idempotent: re-syncing a `synced` record returns it with
  `already_synced: true` and makes **no** provider call. Each record
  carries a deterministic `idempotency_key` (also sent as the
  `Idempotency-Key` header) and an `attempts` counter. `force: true`
  re-pushes a synced record; `POST admin/retry` re-pushes failed ones.
- Invoice/credit-note sync first ensures the accounting customer
  (registered or guest contact) so the provider reference always exists.
- Provider failure is recorded as `status: failed` with `last_error`
  and a sync-log row — never hidden behind a fake success. Admin panels
  show settings, status counts, records and the sync log
  (`GET admin/status|records|log`).

## Endpoints (all admin, `accounting-sync:manage`)

- `POST admin/sync` `{limit?}` — batch-sync customers, paid orders and
  credit memos in scope; reports `synced/skipped/failed` per entity.
- `POST admin/sync-order` `{order_id, force?}`,
  `POST admin/sync-customer` `{customer_id, force?}`,
  `POST admin/sync-credit-note` `{credit_memo_id, force?}`
- `POST admin/retry` `{limit?}` — re-push failed records.
- `POST admin/refresh-token` — OAuth refresh-token exchange; stores the
  new access token (and rotated refresh token) encrypted.

Provider payload mapping lives in the service
(`quickbooksCustomerPayload`, `quickbooksInvoicePayload`,
`quickbooksCreditMemoPayload`, `xeroContactPayload`,
`xeroInvoicePayload`, `xeroCreditNotePayload`) and is covered by
fake-transport contract tests. Amounts are converted from integer minor
units using the currency exponent.

## Sandbox vs live

`sandbox` mode uses a deterministic fake transport: no network, stable
external ids, provider-shaped JSON responses, so the full flow
(settings → batch sync → idempotent re-sync → retry → token refresh)
runs and is testable without an account. It does **not** call the
Intuit/Xero sandbox APIs.

`live` mode speaks the documented provider HTTP contract (QuickBooks
`/v3/company/{realm}/customer|invoice|creditmemo`, Xero
`/api.xro/2.0/Contacts|Invoices|CreditNotes`, OAuth token endpoints).

## Verification status

**Not live-verified.** No QuickBooks/Xero merchant account or OAuth app
was available in this environment, so provider calls are covered by
fake-transport contract tests (payload mapping, headers, idempotency,
retry, token refresh) plus the sandbox fake only. Before production
use the merchant must create an OAuth app with each provider
(Intuit developer app / Xero app), connect the company/tenant, store
the tokens, then sync one test customer, invoice and credit note in
live mode and confirm account/item mapping (`income_account_ref`),
tax treatment and duplicate handling in the accounting UI.
