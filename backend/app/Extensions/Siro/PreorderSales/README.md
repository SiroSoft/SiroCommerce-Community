# Pre-order Sales (`siro/preorder-sales`)

Let shoppers pay **full price today** for a future-stock product, with a
merchant-stated expected date and a strict FIFO allocation queue on
restock. **Preorder only** — backorder already ships in core.

- Version: 1.0.0 · Free, public, MIT · `min_commerce: ^0.3`, `min_core: ^1.0`
- No Pro package in this batch: deposits are blocked on G10 (no stored
  payment instruments), and priority allocation waits until Free FIFO is
  proven (SPEC §3.2).

## Commercial terms (read first)

- **Full price at order time.** The buyer pays 100% months before
  fulfilment, through the one core payment path. There is no deposit,
  no split charge, no "pay later" in v1.
- **Ship-when-whole.** A mixed cart (preorder + in-stock lines) places
  as one order and ships only when every line is ready. No split
  shipment in v1.
- **The expected date is a merchant commitment.** Changing it emails
  every affected buyer (unless notifications are switched off) and is
  recorded in the date history. A date may be left as "to be confirmed"
  instead of inventing one.
- **Allocation is intent + worklist, not a hard stock hold.** When stock
  arrives, the scan allocates queue rows and tells the merchant the
  order is ready to fulfil; allocated stock is not held against
  in-stock sale until the merchant fulfils through the normal flow.

## How it works

1. The merchant flags a product for pre-order (existing product edit,
   `is_preorder`) and opens a **window** for a variant: expected date
   (or TBC), note, max quantity (optional). Both must hold — a flagged
   product with no window cannot be bought as a preorder.
2. The shopper sees the preorder block below Add to Cart (only when the
   variant is out of stock, not backorderable, and the window is open)
   and adds it. The cart line is a normal line flagged preorder
   (`CartService::addLine(..., $isPreorder = true)` — the W0-5
   sanctioned path); a row in `ext_preorder_cart_intents` is the
   cart-stage flag.
3. At place time `checkout.before_place` validates the intent (window
   open, cap not reached, date not withdrawn) and vetoes with 422
   otherwise. If stock arrived while the line sat in the cart, the line
   converts to a normal in-stock line (D7). Preorder lines skip the
   inventory `reserve()` call (W0-5c) — there is never a core
   `reservations` row for a preorder line.
4. `order.placed` creates one `ext_preorder_queue` row per preorder
   line (`queue_seq` assigned by `PreorderQueueSequence::next()` —
   `MAX(queue_seq)+1` under a window-row lock) and sends
   `preorder_confirmed`. If the listener ever misses, the scheduled
   scan heals the row from the flagged order line.
5. On restock, the `commerce:scheduled` scan (`preorders` result key,
   every 5 min) allocates in strict FIFO order — whole-line only, no
   skipping — writes the allocation log and sends `preorder_ready`.
   The merchant can also allocate or cancel manually (actor + reason
   required, both logged).
6. `order.delivered` marks the order's open claims `fulfilled`.

## Settings (`ext_preorder_settings`, per store/channel)

| Key | Default | Meaning |
|---|---|---|
| `enabled` | 1 | Master switch. Off stops new preorders (PDP hidden, cart endpoint 422, place vetoes intents) but **keeps open preorders** — the merchant's obligation survives disable; allocation pauses until re-enable. |
| `allow_mixed_cart` | 1 | Allow preorder + in-stock lines in one cart/order. |
| `notify_on_date_change` | 1 | Email buyers on an expected-date change. Turning it off still writes history — a silent slip is the support-cost failure mode, so the admin UI warns when it is off. |

## Admin panels (section "Commerce")

Preorder overview, Preorder queue (allocate / cancel), Preorder
windows (create / edit note & max qty / close / reopen / change
date with buyer-count preview), Date history, Allocation log.

## Storefront slots

`pdp.below-atc` (priority 100), `cart` (100), `my-account` (100),
`order-status` (100). The PDP block renders only for a
preorder-purchasable variant; the cart notice shows the live expected
date per line plus the ship-when-whole line; my-account lists the
buyer's preorders; order-status shows the preorder panel for the
just-placed order (guest-visible via the order's guest token).

## Mail (transactional — no marketing-consent gate)

`preorder_confirmed`, `preorder_date_changed` (new date may be
"to be confirmed"), `preorder_ready` (never promises a delivery
date), `preorder_cancelled` (states the refund follows via the
store's normal refund process). Sent to the order's buyer (customer
email or `guest_email`). No buyer email is ever added to a marketing
list. No SMS.

## Lifecycle

- **Install:** six `ext_preorder_*` tables; no seed data.
- **Disable:** new preorders stop; queue, windows, history and log are
  kept; the admin queue is read-only until re-enable.
- **Uninstall (keep data):** same preservation; reinstall reuses it.
- **Uninstall (remove data):** **refused while any queue row is
  `queued` or `allocated`** — cancel and refund those preorders first.
  This is a deliberate deviation from the generic "remove data → clean"
  rule: deleting the claim table while buyers have paid would destroy
  evidence of a debt.

## No second system

No `reservations` row for preorder lines, no second ledger, no second
refund or fulfilment path, no `inventory.before_reserve` handler, no
SMS. Refunds and cancellations go through the existing core order
refund flow; cancelling a preorder never moves money — the admin UI
links to the core order screen for the refund.
