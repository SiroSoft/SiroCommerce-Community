# Shopify Connector (`siro/shopify-connector`)

Multichannel sync between SiroCommerce and a merchant's Shopify store,
built on the **reusable channel-sync core** (`src/ChannelSync/`) that
later channel connectors (WooCommerce, eBay, …) share: scoped channel
accounts, entity mappings, idempotent job queue with per-account rate
budget + circuit breaker (bulkhead), sync log/health, webhook and
order-import dedupe, oversell inventory policy and float-free money
conversion. The Shopify adapter (`src/Shopify/` + service) contains
only Shopify Admin GraphQL shapes.

## What it does

- **Accounts**: connect N Shopify stores per Siro store/channel scope.
  Merchant creates a **Custom App** in their Shopify admin (Settings →
  Apps → Develop apps) with scopes `read_products, write_products,
  read_inventory, write_inventory, read_orders, write_fulfillments`
  and pastes the Admin API access token + the app's webhook secret.
  No Shopify app review is needed for a custom app. Credentials are
  encrypted at rest (sodium secretbox under `APP_KEY`), shown masked,
  never logged.
- **Product push**: Siro product + variants → Shopify via
  `productSet`, as **draft** unless the account enables publishing.
  Products whose Siro category is not mapped to a Shopify product type
  are held with a visible error — never auto-published unmapped.
  Unchanged payloads (hash match) are skipped.
- **Price + inventory push**: Siro is the source of truth.
  Advertised quantity = `on_hand − reserved − inventory_buffer`
  (per-account buffer absorbs webhook/polling lag).
- **Order import**: Shopify orders (webhook fast path + polling
  reconcile) become Siro orders with **totals preserved verbatim**
  (subtotal/discount/shipping/tax/grand total, original currency),
  duplicate guard on the Shopify order id, and atomic stock
  reservation through core `InventoryManager`. If stock cannot be
  reserved the order still imports, flagged **oversell hold** with
  nothing reserved, so the merchant can refund/fulfil manually.
  Cancellation/refund status is mirrored; refund execution stays on
  Shopify.
- **Fulfillment push-back**: tracking number/carrier/URL →
  `fulfillmentCreate` on the open fulfillment order.
- **Webhooks**: `orders/create|updated|cancelled`, `refunds/create`,
  `products/update`, `inventory_levels/update`. HMAC-SHA256 (base64)
  over the raw body is verified before any state change; replays are
  deduped on `X-Shopify-Webhook-Id`. `inventory_levels/update`
  re-asserts Siro sellable quantities (drift correction).
- **Queue**: product/inventory/price/order/reconcile jobs are
  idempotent, retry with exponential backoff (dead after 5 attempts,
  admin-retryable), and bulkheaded per account — one store's 429
  storm or expired token pauses only that account. HTTP 429 /
  GraphQL `THROTTLED` honours `Retry-After` without burning an
  attempt; 401/403 marks the account `error` until reconnected.
- **Admin**: accounts, connection test, webhook registration,
  category mapping, entity mappings, imported orders, job queue,
  sync log and health (desktop + mobile, 5 locales).

## Providers and honest limits

- `fake` — deterministic sandbox transport, no network. Connect a
  `*.myshopify.com` domain, push products, simulate an order, push
  fulfillment: the whole flow dogfoods without a Shopify store.
  Order simulation is sandbox-only and labelled as such.
- `shopify` — real Admin GraphQL transport. **NOT live-verified**: no
  Shopify merchant/dev store was available in the build environment.
  Request/response shapes follow Shopify's public Admin GraphQL docs
  and are covered by fake-transport contract tests. Before relying on
  it, connect a real (dev) store, run the connection test, push one
  draft product, place a test order and confirm webhook delivery.
- One Shopify location per account (first active location, or the
  configured `remote_location_id`); multi-location inventory split is
  not supported yet.
- Product images, metafields, collections and Shopify Markets pricing
  are not synced in v1. Variants are matched by SKU.
- Order pull reads the first 50 updated orders per run; the queue +
  reconcile cadence drains larger backlogs over successive runs.
- Imported orders land in `paid` / `awaiting_payment` / `cancelled` /
  `refunded` mirroring Shopify financial status; fulfilment workflow
  after import is the normal Siro order flow.
- A queue worker (or the admin "process queue" action) must run for
  queued jobs; webhooks need a public HTTPS endpoint
  (`POST /api/ext/siro/shopify-connector/webhook`) and a stable
  `APP_KEY` before tokens are stored.

## Config

Manifest defaults: `default_provider=fake`,
`default_api_version=2025-10`, `default_inventory_buffer=0`,
`default_rate_budget_per_min=60`. Per-account settings (buffer,
budget, sync toggles, publish mode) live in `ext_channel_accounts`.

## Uninstall

Disable keeps data. Uninstall with data removal drops the
`ext_channel_*` tables; imported Siro orders and stock reservations
are core records and are kept.
