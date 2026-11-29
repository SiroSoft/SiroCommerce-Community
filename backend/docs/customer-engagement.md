# Customer Engagement

Customer notification preferences default to transactional email enabled and marketing email disabled. Account updates preserve omitted values and accept an optional `Idempotency-Key`; a reused key must have the same request and customer. Preference resources never expose customer contact fields.

The loyalty account is customer-owned. Points can be earned only once for a delivered order belonging to that customer, at one point per 100 minor currency units. Redeem and expiry operations are atomic, customer-scoped, and idempotent. Earned lots expire after one year; expiry consumes only points still available after earlier redemption or expiry ledger entries.

The published extension contract (Batch 2 Wave-0 W0-3a, `docs/contracts/07_EXTENSION_SDK.md` §6) adds two reads on the same service: `history(customerId, limit = 50, offset = 0)` returns the customer's ledger rows newest-first (`operation, points, order_id, expires_at, expired_at, created_at`), and `loyaltyTotals()` returns the admin aggregate (`issued, redeemed, expired, refunded` sums as stored, plus `outstanding_balance` and `accounts`). `payment.captured` fires on the API capture path and, via the paid-transition safety net in `OrderAdminService`, on admin-mark-paid — so accrual listeners fire exactly when the order is settled and its payment captured, including COD orders marked paid by staff.

Order notification jobs resolve preferences at execution time and skip transactional delivery when the customer has opted out. Guest orders remain outside the account loyalty boundary.

Authenticated customers can read `GET /api/account/subscriptions` and `GET /api/account/subscriptions/{id}`. Both routes enforce ownership before returning data, paginate the collection, and omit provider and payment-attempt fields. Subscription start, transition, and renewal remain idempotent local lifecycle operations; no live provider is called.
