# 07 — Extension SDK

## 1. Contracts (định sớm, V1 không hard-code provider)
```php
interface PaymentGatewayInterface {
  public function authorize(array $order, array $ctx): array;
  public function capture(string $paymentId, array $ctx): array;
  public function refund(string $paymentId, int $amountMinor, array $ctx): array;
  public function cancel(string $paymentId, array $ctx): array;
  public function verifyWebhook(string $rawBody, array $headers): bool;
}
interface ShippingProviderInterface {
  public function getRates(array $shipment, array $ctx): array;
  public function createShipment(array $shipment, array $ctx): array;
  public function cancelShipment(string $shipmentId, array $ctx): array;
  public function track(string $shipmentId, array $ctx): array;
}
// + Tax, Promotion, Inventory, Search, Storage, Notification, Analytics, AI extension points
```

## 2. Lifecycle
Register services, events/listeners, admin pages (slot cho phép), CLI commands, migrations, config.
Khai báo `sirocommerce` + `siro-core` version constraint. Admin surface tuân thủ nav/UX rules.

## 3. Compat tests (bắt buộc cho published extension)
Install/uninstall sạch, upgrade, webhook verify, idempotency, failure (provider timeout) không vỡ core flow, không thêm menu top-level.

## 4. Wave 1 manifest contract
An extension may expose `manifest(): array` with `id`, semantic `version`, `requires` (`core` and
`commerce` constraints), and lists of `capabilities`, `permissions`, `migrations`, `routes`, and
`slots` (`slots.storefront` names must be in `SLOT_NAMES`; unknown names fail install with 422).
`requires_extensions` (list of extension ids, e.g. `["siro/abandoned-cart"]`) declares that this
extension can only be enabled while every listed extension is enabled (dependency guard, §5).
The lifecycle service validates these values before discovery, install, enable, or upgrade. Migrations
and routes are metadata only in Wave 1; the host does not execute extension SQL or arbitrary route code.
Unknown runtime requirements, incompatible versions, absolute/traversal paths, and malformed permission
or capability names are rejected. `extension:check` emits deterministic JSON and uses the lifecycle service,
not direct database access.

## 5. Batch 1 platform contracts (Wave 0 — Platform implements, Ecosystem uses)

### Coupon creation for extensions
- Capability `coupon:create`: declare it in the manifest `permissions`; enforce it with the
  `cap:coupon:create` route middleware. Owner/admin hold every permission an enabled extension
  declares (RULE-E7); other roles never do.
- Public contract: `App\Modules\Coupon\Application\CouponService::create(array $data)`, resolved
  via the container. Validation (same as `CouponController::store()`): code 3–64 characters
  `[A-Za-z0-9_-]` (uppercased on store), `rules` a JSON object (string or array). Violations
  throw `InvalidArgumentException` — map it to 422 in the extension controller.
- Each plugin declares its own route in `routes.php`, e.g.
  `['POST', 'coupons', [CouponsController::class, 'store'], ['cap:coupon:create', 'throttle:20,1']]`
  mounted as `POST /api/ext/<id>/coupons`. Never call the admin API with an admin token.

### Mail templates for extensions
- `App\Modules\Mail\Application\MailTemplateRegistry::register(string $event, string $templateKey, array $variables)`
  in the extension `boot()`; send with `MailTemplateRegistry::send($event, $to, $variables)` (text-only).
  Built-in templates: `abandoned_cart` (variables: `customer_name`, `cart_url`, `lines`, `coupon_code`;
  bound by default to `cart.abandoned`) and `welcome` (variables: `customer_name`, `coupon_code`).
  Only built-in template keys can be registered in batch 1. Never hardcode a template into
  `OrderNotificationListener` (core).

### Marketing consent for extensions
- `ConsentService::hasMarketingConsent(?string $customerId = null, ?string $sessionHash = null): bool`
  reads `CustomerNotificationPreference.marketing_email` for customers (the single source for
  marketing email). Opt-in endpoint: `POST /api/consent/marketing` (logged-in customer or
  `X-Session-Id` header). Send marketing mail only when it returns true.

### Review media
- `ReviewController::store()` accepts `images` (max 5 URLs already uploaded via the media library);
  stored as `images_json` on `product_reviews`. Never accept raw file uploads at the review endpoint.

### Slots
- `SLOT_NAMES` (storefront `apps/storefront/src/slots/types.ts`) is mirrored by
  `ExtensionManifest::SLOT_NAMES` (backend). Declare storefront slots in `manifest.json`
  `slots.storefront`; unknown names fail install (422). Storefront registry:
  `apps/storefront/src/plugins/registry.ts` (one entry per extension id) — never edit
  `SlotPluginBootstrap.tsx` to add a plugin. New slots in batch 1: `product-card`,
  `pdp.title`, `pdp.below-atc`, `pdp.below-gallery`.

### Extension dependencies (dependency guard)
- Declare dependencies in the manifest as `requires_extensions` (list of extension ids).
  The guard is generic — it applies to every extension that declares the field, never
  hardcoded to one plugin. First user: `siro/abandoned-cart-pro` requires `siro/abandoned-cart`.
- Enable: blocked with 422 when any listed extension is not installed or not enabled
  (`Extension <id> requires <dependency> to be enabled`).
- Disable / uninstall: blocked with 422 while any ENABLED extension requires this one
  (`Cannot disable or uninstall <id>: enabled extension(s) <list> require it`). A
  disabled dependent does not block; re-enabling it re-checks the dependency.
- Disable never deletes data: disabling a dependent (e.g. Pro) falls back to the base
  behaviour and keeps its own `ext_*` tables/rows, so re-enable resumes with data intact.
  Only uninstall with `remove_data` drops the extension's own tables.
- Invalid `requires_extensions` values (bad id format, self-reference, duplicates) fail
  manifest validation at install (`ExtensionManifest::fromArray` / `ExtensionPackageInstaller`).

## 6. Batch 2 platform contracts (Wave 0 — W0-3a, loyalty integration contract)

### Loyalty engine (`CustomerEngagementService`)

Core owns the only points balance (`loyalty_accounts`) and the only ledger
(`loyalty_ledger`). Extensions resolve
`App\Modules\Platform\Infrastructure\CustomerEngagementService` from the
container and use it — never SQL into those tables (Q&R greps for it).

```php
loyalty(string $customerId): array
// ['id', 'balance_points', 'state', 'created_at', 'updated_at'];
// no account yet reads as ['id' => null, 'balance_points' => 0, 'state' => 'active'].

earn(string $customerId, string $orderId, string $key): array
// Earns floor(grand_total_minor / 100) points (1 pt / 100 minor, fixed
// core rate — no rate parameter in v1, W0-3b deferred), expiring 1 year
// after earn. Requires the order to belong to the customer, be in
// paid|processing|fulfilled|completed|delivered, and have a payment in
// captured|settled. Conventional key: 'loyalty-earn:{order_id}'.

redeem(string $customerId, int $points, string $key): array
// Debits points; throws on insufficient balance. Conventional key for a
// burn: 'loyalty-redeem:{coupon_code}'. The redeem ledger row carries no
// order link — the caller records the order linkage itself.

history(string $customerId, int $limit = 50, int $offset = 0): array
// Ledger rows newest-first, scoped to the customer. Each row:
// ['id', 'operation', 'points', 'order_id', 'expires_at', 'expired_at',
// 'created_at']; operation is earn|redeem|expire|refund, points negative
// for redeem|expire|refund. Limit clamped to 1..100, offset to >= 0.

loyaltyTotals(): array
// Admin aggregate (RV-12): ['issued', 'redeemed', 'expired', 'refunded',
// 'outstanding_balance', 'accounts']. The four operation sums are sums of
// the ledger rows as stored (redeemed/expired/refunded <= 0);
// outstanding_balance is SUM(loyalty_accounts.balance_points). All zero
// on an empty ledger.
```

Related core operations (same service, already published by use, not new in
W0-3a): `reverseForRefund(customerId, orderId, refundMinor,
orderTotalMinor, key)` (proportional reversal, capped at the balance) and
`expire(customerId, before, key)`.

### Identity resolution (PLATFORM-BUG-2 fix, 28 Nov 2026)

Member-placed orders are stamped with the auth user id
(`PlaceOrderService` member attribution — `orders.customer_id` is the
`users.id`, e.g. `"2"`), while the loyalty balance the account endpoints
read is keyed on the customer profile id (`customers.id`, a UUID from
`CustomerService::register`; `AuthService::register` creates only a
`users` row). Before this fix those two checks were mutually
unsatisfiable — `earn()` required the id to exist in `customers` AND
required `order.customer_id === $customerId` — so a real member order
earned 0 points (`[loyalty-points] accrue skipped …: Customer not found`).

Every `CustomerEngagementService` method that takes a `$customerId`
(`loyalty()`, `earn()`, `redeem()`, `history()`, `reverseForRefund()`,
`expire()`, `preferences()`, `updatePreferences()`) now accepts either
identity and resolves it to the canonical profile id before doing any
work:

- A profile id passes through unchanged.
- A user id maps to its profile via `users.email` → `customers.email`
  (both sides are stored lowercased/trimmed).
- An id that matches neither a profile nor a user with a profile still
  throws `RuntimeException('Customer not found')`.

`earn()`'s order-ownership check accepts any of the customer's
identities (profile id or user id), mirroring
`CustomerCommerceService::orderIdentities()`; all ledger and account
writes use the canonical profile id, so the balance the account
endpoints read matches the ledger. Idempotency is unaffected: replaying
`loyalty-earn:{order_id}` with either identity returns the same row, so
a re-emitted `payment.captured` (API capture + mark-paid safety net)
credits exactly once. Another customer's order is still rejected with
`RuntimeException('Order not found')`.

Checkout attribution is unchanged (Option B rejected — member pricing,
gift ownership and refund-to-credit key on the user id); no shadow
`customers` rows are created and `orders.customer_id` is not rewritten.

**Public resolver (C1 burn/consume fix, 28 Nov 2026):**
`resolveCustomerId()` is public so extensions can reuse the same
resolution for their own lookups — e.g. the loyalty-points extension
resolves an order's raw `customer_id` stamp (the user id for
member-placed orders) to the profile id before looking up a burn
reservation keyed to the profile. Pure lookup; no behaviour change to
any existing method.

**Idempotency-key rules (all mutating methods):** the caller supplies a
non-empty key (max 128 chars). Replaying a key returns the original ledger
row when the request fingerprint matches. A key reused for a different
request throws `InvalidArgumentException`; a key belonging to another
customer throws `RuntimeException`.

**Exception mapping for extension controllers:**
- `InvalidArgumentException` → 422 (bad key, gate not met — unsettled
  order, no captured payment, total too small, insufficient points,
  points overflow, key reused for a different request).
- `RuntimeException` with "not found" → 404 (unknown customer/order).
- Other `RuntimeException` → 422 (key belongs to another customer,
  loyalty account inactive).

**Accrual listeners** (e.g. the loyalty plugin's `payment.captured`
listener) must swallow every exception — best-effort, Affiliate pattern:
a failed accrual never breaks checkout, capture or refund.

### `payment.captured` — capture-path guarantee (W0-3d)

`payment.captured` (`['order_id', 'payment_id']`) fires on every capture
path an extension can observe:

- API capture (`PaymentCommandService::execute('capture')`) — the service
  resolves `order_id` from the payment row when the caller context does
  not carry it.
- Admin-mark-paid (`OrderAdminService::transition($id, 'paid')`) — safety
  net: after `markPaymentsCaptured()`, `payment.captured` is re-emitted
  for every payment of the order currently in `captured|settled`. This
  also covers payments captured earlier by a provider webhook or by
  reconciliation, once the order is marked paid. It must live here, after
  the payments are captured: `order.transitioned` fires before
  `markPaymentsCaptured()`, so a listener on that event alone would see
  the payment still pending.
- Provider webhook captures and reconciliation apply set the payment
  state without emitting; accrual for those orders happens at mark-paid
  via the safety net above.

Double emission is safe: every `payment.captured` listener is idempotent
per order/payment (loyalty earn key, affiliate per-order ledger,
notification delivery key, analytics `event_id` dedupe).

### Points-coupon burn (W0-3c)

- `CouponService::create()` supports extension-minted points coupons:
  `rules: {type: "fixed", value: <minor>, usage_limit: 1, ends_at:
  <datetime>}` (code `PTS-` + 10 chars, uppercased on store). `ends_at`
  is enforced at evaluate time; `usage_limit: 1` is the global single-use
  backstop.
- `PromotionStoreAdapter::usageCountForCustomer()` is implemented and is
  consulted by `PromotionService::evaluate()` when the coupon rules carry
  `per_customer_limit` / `per_user_limit > 0`. A points coupon that needs
  a per-customer single-use guard should set `per_customer_limit: 1`.

### COD rule (W0-3e)

COD orders earn nothing until a payment row reaches `captured|settled`
(`earn()` gate). In practice that happens at admin-mark-paid, which fires
the W0-3d safety net. Do not call `earn()` on delivery without a captured
payment — it throws, and working around it would mean a second ledger.
