# Point of Sale (`siro/pos`)

In-store till inside the admin: search products by name, SKU or barcode,
build a cart, apply a percentage discount, attach a registered customer
or sell to a walk-in, record cash or card tender, print a receipt, and
review transaction history with per-operator shift totals.

## What a sale actually does

A POS sale is a **real core order**, not a shadow record:

- Stock is reserved and committed through the core inventory port
  (`default` source, the same pool storefront checkout uses), so
  on-hand drops exactly like an online order. Insufficient stock fails
  the whole sale and creates no order.
- The order, lines and payment rows are written through the core order
  port, then transitioned `pending → awaiting_payment → paid` through
  the core order admin service, which marks the payment captured and
  emits `payment.captured`; `order.placed` is emitted too, so loyalty,
  affiliate and analytics listeners see POS orders like any other.
- Prices are re-read server-side from the scoped catalog at sale time;
  the client only sends variant ids and quantities. The currency is the
  request scope currency and only active products in the scope
  store/channel/currency are sellable.
- Sales are idempotent on the `Idempotency-Key` header: a replay with
  the same body returns the original receipt, the same key with a
  different body is a 422 conflict.
- The till transaction (operator, customer label, tender, totals) is
  stored in `ext_pos_transactions` for receipts, history and shift
  totals. Receipt lines are read back from the core order lines, so a
  reprint always matches the order of record.

## Payment: recorded, never processed

- **Cash** records `tendered_minor` and computes `change_minor`;
  tendering less than the grand total is rejected.
- **Card is recorded only.** This plugin never processes, authorizes,
  captures or stores card payments, and it collects no card details.
  The merchant runs the card on their own terminal and records the
  result at the till. The core payment row provider is `pos_cash` /
  `pos_card` so finance can tell till tenders apart from gateway
  payments; both are offline records, not gateway charges.

## Totals and tax (read this)

Grand total = subtotal − percentage discount (rounded half-up to the
minor unit). There is **no shipping and no separate tax computation**
at the till: `shipping_minor = 0`, `tax_minor = 0`. Catalog prices are
assumed to already carry whatever tax the merchant baked into them. If
your jurisdiction needs itemized tax on the receipt, that is not
supported in v1. Online promotions, coupons, member pricing and gift
credit do not apply to POS sales; the till discount (capped by
`max_discount_percent`) is the only discount.

## Barcodes

Core has no barcode column, so mappings live in `ext_pos_barcodes`
(one barcode → one variant per store/channel). Assign them via
`PUT /api/ext/siro/pos/admin/barcodes` or the POS screen; search then
matches the exact barcode first (scanner input), then exact SKU, then
name/SKU substring. A SKU itself also works as a scannable code.

## API (admin only, permission `pos:manage`)

All routes are under `/api/ext/siro/pos/` and require the
`pos:manage` permission (owner/admin via RULE-E7). There is no public
or storefront surface. Mutations require an `Idempotency-Key` header.

| Route | Purpose |
|---|---|
| `GET\|PUT admin/settings` | `enabled`, `max_discount_percent` (0–100), `receipt_header`, `receipt_footer` per store/channel |
| `GET admin/products?q=&limit=` | Till search (name/SKU/barcode), price + available stock |
| `GET admin/customers?q=&limit=` | Customer picker search |
| `POST admin/sales` | Complete a sale, returns the receipt |
| `GET admin/transactions?date=&operator_id=` | History for one day (default today) |
| `GET admin/transactions/{id}` | Receipt reprint payload |
| `GET admin/summary?date=` | Shift totals by tender and by operator |
| `GET admin/barcodes` | Barcode mappings |
| `PUT admin/barcodes` | Assign/move a barcode |
| `POST admin/barcodes/delete` | Remove a mapping |

Sale body:

```json
{
  "items": [{ "variant_id": "…", "qty": 2 }],
  "discount_percent": 10,
  "customer_id": null,
  "payment_method": "cash",
  "tendered_minor": 200000
}
```

`customer_id: null` is a walk-in sale. `payment_method` is `cash` or
`card`; `tendered_minor` applies to cash only.

Shift summary totals are in the scope currency; transactions recorded
in another currency in the same store/channel are excluded and reported
as `other_currency_count` instead of being summed across currencies.

## Admin UI

The till screen lives at `/pos` in the admin (Orders group, owner/admin
only): product search, cart, discount %, walk-in/customer picker,
cash/card tender with change, printable receipt, today's history and
shift summary, and barcode assignment. The extension detail page also
shows transactions / summary / barcodes / settings panels.

## Limitations (v1, honest list)

- No card processing, no card details, no split tender, no partial
  payment, no layaway.
- No itemized tax, no shipping, no online promotions/coupons/member
  pricing at the till.
- Inventory always draws from the `default` source; no multi-source
  allocation or per-till stock location.
- No offline mode: the till needs the API. No held/parked carts, no
  returns or refunds at the till (use core order refunds / Returns &
  RMA), no cash-drawer or receipt-printer hardware integration —
  receipts print through the browser.
- One discount percentage per sale (no per-line discounts, no fixed
  amount discount).
- Only `simple` and `configurable` products are sellable at the till.
  Bundle/grouped (component selection), booking (slot), voucher and
  virtual/downloadable products keep their own flows and never appear
  in till search.
- Walk-in orders carry no guest access token, so they are not
  trackable through the storefront guest order lookup.

## Uninstall

Disable stops the routes; uninstall with data removal drops
`ext_pos_settings`, `ext_pos_transactions` and `ext_pos_barcodes`.
Core orders created by the till are untouched.
