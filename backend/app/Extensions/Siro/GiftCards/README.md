# Gift Card Purchase — `siro/gift-cards` (Free)

Let shoppers buy gift cards: pick a denomination, name a recipient, pay
normally, and the recipient gets a gift-credit code by email.

## How it works

- The merchant creates a **`virtual`** product with one variant per
  denomination and adds it to the plugin's allowlist in Settings. No
  product on the allowlist = nothing new is sold.
- The PDP block (`pdp.below-atc`) captures recipient name/email + an
  optional message into an intent row, then adds the variant to the cart
  via the core cart API.
- On `order.placed` the intent is re-keyed to one purchase row per unit
  (`ext_gift_cards_orders`, status `pending_issue`).
- On **`payment.captured` only** — never `order.paid`, never
  `order.placed` — each row issues a bearer code through the core
  gift-credit ledger (`GiftCreditService::issueCredit`, key
  `gift-issue:<order>:<line>:<unit>`), exactly once per unit. A partial
  capture issues nothing; the next capture re-evaluates. COD orders
  issue only when admin marks the order paid (the core re-emit).
- The code is emailed immediately via the `gift_card_delivery`
  template (transactional fulfilment, no marketing content); failures
  retry on the `gift-cards.due` tick (max 3 attempts).
- Refunds void unspent codes (full-line refund only); a partially
  spent code voids the remainder and records the spent part as
  unrecoverable. A refund before capture closes the pending rows so a
  late capture issues nothing.

## What this plugin does NOT own

- No balance, no second ledger: balances live in core `gift_credits`.
- No store credit: gift codes are type `gift` only.
- The full code is never rendered in my-account, admin, order-status,
  or logs — only the masked form (`GC-••••-••1234`). The buyer
  re-sends the delivery email instead of seeing the code.

## Config keys (Settings panel)

| Key | Default | Meaning |
|---|---|---|
| `enabled` | true | Master switch |
| `product_ids` | [] | Allowlisted gift-card product ids (must be `virtual`) |
| `min_amount_minor` / `max_amount_minor` | 50000 / 5000000 | Denomination range (variant price outside → intent rejected) |
| `max_units_per_line` | 5 | Max gift-card units issued per order line |
| `default_expiry_months` | 12 | 0 = no expiry, else 1–24 |
| `max_purchases_per_buyer_per_day` | 5 | Velocity cap per buyer email (rolling 24h) |
| `max_purchases_per_session_per_hour` | 10 | Velocity cap per session/IP (rolling 1h) |

## Uninstall behaviour

- **Keep data:** tables stay; reinstall reuses orders/deliveries
  (issued rows stay issued — no double-issue).
- **Remove data:** drops `ext_gift_cards_*` tables; core tables
  (`orders`, `order_lines`, `gift_credits`, `gift_credit_ledger`) are
  untouched — issued codes stay redeemable in core even after the
  plugin is gone. Removing data while Pro is enabled is blocked (422).

## No secrets

No credentials are stored. The delivery email carries the bearer code
by design (it is the gift); every other surface shows the masked code
only.
