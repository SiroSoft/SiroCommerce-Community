# Customer Wallet — `siro/customer-wallet`

Stored-value wallet for signed-in customers: one balance per
(store, channel, customer, currency) over an **append-only ledger**.
Shoppers pay an order in full or in part from the wallet at checkout;
the remainder is paid with the chosen payment method (COD, card, …).
Refunds and cancellations return wallet money automatically.

This is an original Siro implementation. It is not a port of any
third-party marketplace package.

## Money rules

- **Integer minor units only.** No floats anywhere in the money path.
- **Immutable ledger.** Every balance change is a ledger entry
  (`ext_customer_wallet_entries`); entries are never updated or
  deleted. The cached balance always equals `SUM(entries.delta)` —
  the admin ledger view shows the reconciliation proof.
- **No overdraft, including races.** Debits are one conditional
  `UPDATE … WHERE balance_minor >= amount` in the same transaction
  that appends the entry. Two racing debits cannot both spend the
  same funds; the loser is refused.
- **Idempotency everywhere.** Every movement carries a unique
  idempotency key. Replaying the same movement returns the original
  entry; reusing a key for a different movement is a conflict.
  Staff credit/adjust endpoints require the `Idempotency-Key` header.
- **Checkout tender.** The shopper selects a wallet amount against
  their cart (nothing is debited yet, selection expires after 2
  hours). At place time the core checkout-tender registry debits
  `min(selected, balance, amount due)` **inside the order
  transaction**, so the debit and the order commit or roll back
  together. The applied amount is recorded in the order's promotion
  evidence and reduces the amount due (including shipping/tax).
  If payment authorization then fails, the tender is returned
  exactly once (`tender_rollback` entry).
- **Refund/cancel returns.** The wallet tender reduced the order
  grand total, so core refunds cover only the remaining amount due.
  Policy: the wallet portion returns in the same proportion as the
  refunded share of the amount due; a full refund, refund-to-credit
  completion, cancellation or failure returns everything still
  outstanding. Credit-memo refunds (`credit_memo.issued`) and RMA
  refunds (`refund.completed`, no core refunds row) return their
  proportional share too; only settled (`done`) refund rows count —
  pending/failed credit-memo rows never return wallet money.
  Returns are cumulative-targeted and idempotent, so duplicate
  refund signals cannot double-credit. A balance that dropped below
  the selected amount (or an expired selection) fails the place
  loudly instead of silently raising the remainder due.
- **Authz.** Customer routes resolve the wallet from the signed-in
  user only — no `customer_id` parameter is accepted. Admin routes
  require the `customer-wallet:manage` permission. Staff movements
  require a reason and record actor + reason on the entry and in the
  core audit log.
- **Scope.** Settings, wallets, entries and tenders are scoped by
  store + channel; balances are per currency and never converted.

## Settings (per store/channel)

| Key | Notes |
|---|---|
| `enabled` | Master switch for selection + tender in this scope. Existing balances remain readable in admin. |
| `allow_partial` | On: shopper chooses any amount up to the balance. Off: the full balance is applied (capped at the amount due). |

## Honest limits

- **Customer card top-up is not wired.** There is no generic
  payment-link flow to charge a card for stored value yet, so
  `POST /topup` refuses with a clear error instead of crediting
  unpaid money. Balances are funded by admin credit and refund
  returns today. `settings/public` exposes
  `customer_topup_available: false` so the storefront copy stays
  honest.
- **Balances do not expire** in this version
  (`balance_expires: false`). There is no lot/expiry accounting.
- **Tender, not a payment row.** Wallet money reduces the amount due
  like core gift tender; it does not create a separate core payment
  record. Invoices show the reduced grand total; the wallet portion
  is visible in order evidence and the wallet ledger.
- **Partial refund proportion** is computed against the amount due
  after tender (see policy above), not per order line.
- **No transfers** between customers, no cash-out, no multi-currency
  conversion.
- Disabling the extension unregisters the tender and listeners:
  new selections stop, orders place without wallet money, and
  existing balances/ledger are kept. Refunds/cancellations that
  settle while disabled return their wallet money via the
  enable-time sweep when the extension is re-enabled; while it
  stays disabled that money is not yet back in the wallet. Turning
  the per-scope `enabled` setting off stops spending but keeps
  balances visible to the customer and returns flowing. Uninstall
  with remove-data drops the four `ext_customer_wallet_*` tables;
  core data is untouched. Outstanding balances are a store
  liability — export or settle them before removing data.
- Staff credit must be positive (debits go through signed adjust)
  and must target an existing customer (id or email); a wallet
  balance can never exceed the core money ceiling
  (`Money::MAX_MINOR` minor units).
- The checkout wallet selector renders in the checkout slot below
  the order summary; the summary total itself does not yet net the
  selected wallet amount — the applied amount is shown in the slot
  and recorded on the order.

## Surfaces

- Admin: Extensions → Customer wallet page (`/customer-wallet`) —
  settings, outstanding-balance overview, wallet list, ledger
  drill-down with reconciliation, credit/adjust.
- Storefront: `my-account` slot (balance + history) and `checkout`
  slot (amount selection, remaining-balance preview). Copy in
  en/vi/de/ja/zh.
- API: `/api/ext/siro/customer-wallet/` — `GET wallet`,
  `GET settings/public`, `GET selection`, `POST select`,
  `POST release`, `POST topup` (refuses, see limits),
  `GET/PUT admin/settings`, `GET admin/overview`,
  `GET admin/wallets`, `GET admin/wallets/{id}`,
  `POST admin/credit`, `POST admin/adjust`.
