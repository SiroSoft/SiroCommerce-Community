<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector;

use App\Extensions\Siro\ShopifyConnector\ChannelSync\ChannelStore;
use App\Extensions\Siro\ShopifyConnector\ChannelSync\InventoryPolicy;
use App\Extensions\Siro\ShopifyConnector\ChannelSync\Money;
use App\Extensions\Siro\ShopifyConnector\Shopify\FakeShopifyTransport;
use App\Extensions\Siro\ShopifyConnector\Shopify\HttpShopifyTransport;
use App\Extensions\Siro\ShopifyConnector\Shopify\ShopifyApiException;
use App\Extensions\Siro\ShopifyConnector\Shopify\ShopifyTransport;
use App\Modules\Inventory\Application\InventoryManager;
use App\Modules\Platform\Infrastructure\InventoryStoreAdapter;
use App\Repositories\InventoryRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Shopify Connector (siro/shopify-connector) on the reusable
 * channel-sync core (ChannelStore).
 *
 * Merchant connects a Shopify store with a Custom App access token
 * (no Shopify app review) + the app's webhook secret. Siro is the
 * source of truth for stock/price: product/price/inventory push out,
 * orders import in with totals preserved verbatim, fulfillment and
 * tracking push back. Webhooks (HMAC-verified, replay-deduped) plus
 * polling reconcile protect against missed events and oversell:
 * advertised quantity = on_hand - reserved - per-account buffer, and
 * order import reserves atomically through core InventoryManager.
 *
 * Providers: `fake` (deterministic sandbox, no network) and `shopify`
 * (real Admin GraphQL). The live transport is NOT live-verified — no
 * Shopify store was available in this environment; see README.
 */
final class ShopifyConnectorService
{
    public const CHANNEL = 'shopify';
    public const PROVIDER_FAKE = 'fake';
    public const PROVIDER_SHOPIFY = 'shopify';

    /** @var list<string> */
    public const WEBHOOK_TOPICS = [
        'ORDERS_CREATE', 'ORDERS_UPDATED', 'ORDERS_CANCELLED',
        'REFUNDS_CREATE', 'PRODUCTS_UPDATE', 'INVENTORY_LEVELS_UPDATE',
    ];

    private readonly ChannelStore $store;

    /** @var \Closure(array<string, mixed>): ShopifyTransport|null */
    private readonly ?\Closure $transportFactory;

    /**
     * @param \Closure(array<string, mixed>): ShopifyTransport|null $transportFactory test seam
     */
    public function __construct(?ChannelStore $store = null, ?\Closure $transportFactory = null)
    {
        $this->store = $store ?? new ChannelStore();
        $this->transportFactory = $transportFactory;
    }

    public function store(): ChannelStore
    {
        return $this->store;
    }

    // -- accounts ---------------------------------------------------------------

    /** @return array{accounts: list<array<string, mixed>>} */
    public function accounts(CommerceScope $scope): array
    {
        return ['accounts' => array_map(fn (array $row): array => $this->presentAccount($row), $this->store->accounts($scope, self::CHANNEL))];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createAccount(CommerceScope $scope, array $data): array
    {
        $values = $this->accountValues($data, null);
        try {
            $account = $this->store->insertAccount($scope, self::CHANNEL, $values);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('A Shopify account for this shop domain already exists in this scope', 0, $exception);
        }
        $this->store->log($account, 'push', 'account', Arr::str($account, 'id'), Arr::str($account, 'shop_domain'), 'account.created', 'success', 'Shopify account connected (' . Arr::str($account, 'provider') . ')');
        return $this->presentAccount($account);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateAccount(CommerceScope $scope, string $accountId, array $data): array
    {
        $account = $this->requireAccount($scope, $accountId);
        $values = $this->accountValues($data, $account);
        // Reconnecting with a fresh token clears the auth-error pause.
        if (Arr::str($account, 'status') === 'error') {
            $values['status'] = 'disconnected';
            $values['circuit_open_until'] = null;
            $values['consecutive_failures'] = 0;
            $values['last_error'] = '';
        }
        try {
            $this->store->updateAccount($accountId, $values);
        } catch (\Throwable $exception) {
            throw new \InvalidArgumentException('A Shopify account for this shop domain already exists in this scope', 0, $exception);
        }
        return $this->presentAccount($this->requireAccount($scope, $accountId));
    }

    /** @return array{deleted: bool} */
    public function deleteAccount(CommerceScope $scope, string $accountId): array
    {
        $this->requireAccount($scope, $accountId);
        $this->store->deleteAccount($accountId);
        return ['deleted' => true];
    }

    /**
     * Validate + normalize account input. Masked credential placeholders
     * keep the stored value; empty string clears explicitly.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function accountValues(array $data, ?array $current): array
    {
        $provider = $this->textField($data, 'provider', $current, self::PROVIDER_FAKE);
        if (!in_array($provider, [self::PROVIDER_FAKE, self::PROVIDER_SHOPIFY], true)) {
            throw new \InvalidArgumentException('provider must be fake or shopify');
        }
        $domain = strtolower($this->textField($data, 'shop_domain', $current, ''));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = rtrim(explode('/', $domain)[0], '.');
        if (preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $domain) !== 1) {
            throw new \InvalidArgumentException('shop_domain must look like your-store.myshopify.com');
        }
        $apiVersion = $this->textField($data, 'api_version', $current, '2025-10');
        if (preg_match('/^\d{4}-\d{2}$/', $apiVersion) !== 1) {
            throw new \InvalidArgumentException('api_version must look like 2025-10');
        }
        $currency = strtoupper($this->textField($data, 'currency', $current, 'USD'));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency must be a 3-letter ISO code');
        }
        $locale = strtolower($this->textField($data, 'locale', $current, 'en'));
        if (!in_array($locale, CommerceScope::ALLOWED_LOCALES, true)) {
            throw new \InvalidArgumentException('locale must be one of ' . implode(', ', CommerceScope::ALLOWED_LOCALES));
        }
        $buffer = $this->intField($data, 'inventory_buffer', $current, 0, 0, 100000);
        $budget = $this->intField($data, 'rate_budget_per_min', $current, 60, 1, 600);
        $tokenEnc = $this->secretField($data, 'access_token', $current, 'access_token_enc');
        $secretEnc = $this->secretField($data, 'webhook_secret', $current, 'webhook_secret_enc');
        if ($provider === self::PROVIDER_SHOPIFY && $tokenEnc === '') {
            throw new \InvalidArgumentException('A Shopify custom-app access token is required for the live provider');
        }
        return [
            'name' => substr($this->textField($data, 'name', $current, ''), 0, 128),
            'provider' => $provider,
            'shop_domain' => $domain,
            'access_token_enc' => $tokenEnc,
            'webhook_secret_enc' => $secretEnc,
            'api_version' => $apiVersion,
            'currency' => $currency,
            'locale' => $locale,
            'remote_location_id' => substr($this->textField($data, 'remote_location_id', $current, ''), 0, 128),
            'inventory_buffer' => $buffer,
            'enabled' => $this->boolField($data, 'enabled', $current, false) ? 1 : 0,
            'sync_products' => $this->boolField($data, 'sync_products', $current, true) ? 1 : 0,
            'sync_inventory' => $this->boolField($data, 'sync_inventory', $current, true) ? 1 : 0,
            'sync_orders' => $this->boolField($data, 'sync_orders', $current, true) ? 1 : 0,
            'publish_products' => $this->boolField($data, 'publish_products', $current, false) ? 1 : 0,
            'rate_budget_per_min' => $budget,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentAccount(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'channel' => Arr::str($row, 'channel'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'name' => Arr::str($row, 'name'),
            'provider' => Arr::str($row, 'provider'),
            'sandbox' => Arr::str($row, 'provider') === self::PROVIDER_FAKE,
            'shop_domain' => Arr::str($row, 'shop_domain'),
            'access_token' => SecretBox::mask(Arr::str($row, 'access_token_enc')),
            'has_access_token' => Arr::str($row, 'access_token_enc') !== '',
            'webhook_secret' => SecretBox::mask(Arr::str($row, 'webhook_secret_enc')),
            'has_webhook_secret' => Arr::str($row, 'webhook_secret_enc') !== '',
            'api_version' => Arr::str($row, 'api_version'),
            'currency' => Arr::str($row, 'currency'),
            'locale' => Arr::str($row, 'locale'),
            'remote_location_id' => Arr::str($row, 'remote_location_id'),
            'inventory_buffer' => Arr::int($row, 'inventory_buffer'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'sync_products' => $this->boolValue($row['sync_products'] ?? null),
            'sync_inventory' => $this->boolValue($row['sync_inventory'] ?? null),
            'sync_orders' => $this->boolValue($row['sync_orders'] ?? null),
            'publish_products' => $this->boolValue($row['publish_products'] ?? null),
            'status' => Arr::str($row, 'status'),
            'last_error' => Arr::str($row, 'last_error'),
            'consecutive_failures' => Arr::int($row, 'consecutive_failures'),
            'rate_budget_per_min' => Arr::int($row, 'rate_budget_per_min', 60),
            'circuit_open' => $this->store->circuitOpen($row),
            'circuit_open_until' => Arr::nullableStr($row, 'circuit_open_until'),
            'last_sync_at' => Arr::nullableStr($row, 'last_sync_at'),
            'last_order_pull_at' => Arr::nullableStr($row, 'last_order_pull_at'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ];
    }

    /** @return array<string, mixed> */
    private function requireAccount(CommerceScope $scope, string $accountId): array
    {
        $account = $this->store->account($scope, self::CHANNEL, $accountId);
        if ($account === null) {
            throw new \InvalidArgumentException('Shopify account not found in this scope');
        }
        return $account;
    }

    /** @param array<string, mixed> $account */
    private function transport(array $account): ShopifyTransport
    {
        if ($this->transportFactory !== null) {
            return ($this->transportFactory)($account);
        }
        return Arr::str($account, 'provider') === self::PROVIDER_FAKE
            ? new FakeShopifyTransport()
            : new HttpShopifyTransport();
    }

    // -- connection test + webhook registration -----------------------------------

    /** @return array<string, mixed> */
    public function testConnection(CommerceScope $scope, string $accountId): array
    {
        $account = $this->requireAccount($scope, $accountId);
        try {
            $data = $this->transport($account)->graphql($account, self::SHOP_QUERY);
        } catch (ShopifyApiException $exception) {
            $this->store->recordFailure($accountId, $exception->getMessage(), $exception->authFailure);
            $this->store->log($account, 'push', 'account', $accountId, Arr::str($account, 'shop_domain'), 'connection.test', 'error', $exception->getMessage());
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
        $shop = Arr::row($data['shop'] ?? null);
        $locations = Arr::row($data['locations'] ?? null);
        $nodes = is_array($locations['nodes'] ?? null) ? $locations['nodes'] : [];
        $locationId = Arr::str($account, 'remote_location_id');
        $locationName = '';
        foreach ($nodes as $node) {
            $row = Arr::row($node);
            if ($locationId === '' && $this->boolValue($row['isActive'] ?? null)) {
                $locationId = Arr::str($row, 'id');
                $locationName = Arr::str($row, 'name');
            } elseif (Arr::str($row, 'id') === $locationId) {
                $locationName = Arr::str($row, 'name');
            }
        }
        $currency = strtoupper(Arr::str($shop, 'currencyCode', Arr::str($account, 'currency')));
        $this->store->updateAccount($accountId, [
            'status' => 'connected',
            'remote_location_id' => $locationId,
            'currency' => preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : Arr::str($account, 'currency'),
            'name' => Arr::str($account, 'name') !== '' ? Arr::str($account, 'name') : substr(Arr::str($shop, 'name'), 0, 128),
        ]);
        $this->store->recordSuccess($accountId);
        $this->store->log($account, 'push', 'account', $accountId, Arr::str($account, 'shop_domain'), 'connection.test', 'success', 'Connected to ' . Arr::str($shop, 'name'));
        return [
            'connected' => true,
            'sandbox' => Arr::str($account, 'provider') === self::PROVIDER_FAKE,
            'shop_name' => Arr::str($shop, 'name'),
            'shop_domain' => Arr::str($shop, 'myshopifyDomain', Arr::str($account, 'shop_domain')),
            'currency' => $currency,
            'location_id' => $locationId,
            'location_name' => $locationName,
            'account' => $this->presentAccount($this->requireAccount($scope, $accountId)),
        ];
    }

    /**
     * Register the webhook subscriptions pointing at this connector's
     * public endpoint. Requires a public HTTPS callback URL.
     *
     * @return array<string, mixed>
     */
    public function registerWebhooks(CommerceScope $scope, string $accountId, string $callbackUrl): array
    {
        $account = $this->requireAccount($scope, $accountId);
        if (preg_match('#^https://[^\s]+$#', $callbackUrl) !== 1) {
            throw new \InvalidArgumentException('callback_url must be a public https:// URL');
        }
        $registered = [];
        foreach (self::WEBHOOK_TOPICS as $topic) {
            try {
                $data = $this->transport($account)->graphql($account, self::WEBHOOK_CREATE_MUTATION, [
                    'topic' => $topic,
                    'webhookSubscription' => ['callbackUrl' => $callbackUrl, 'format' => 'JSON'],
                ]);
            } catch (ShopifyApiException $exception) {
                $this->store->recordFailure($accountId, $exception->getMessage(), $exception->authFailure);
                throw new \RuntimeException($exception->getMessage(), 0, $exception);
            }
            $payload = Arr::row($data['webhookSubscriptionCreate'] ?? null);
            $subscription = Arr::row($payload['webhookSubscription'] ?? null);
            $registered[] = ['topic' => $topic, 'id' => Arr::str($subscription, 'id')];
        }
        $this->store->log($account, 'push', 'account', $accountId, '', 'webhooks.register', 'success', count($registered) . ' webhook subscriptions registered');
        return ['registered' => $registered, 'callback_url' => $callbackUrl];
    }

    // -- product / price / inventory push -------------------------------------------

    /**
     * Push one Siro product (with variants) to Shopify as draft unless
     * the account publishes. Unmapped category => held with a visible
     * error, never auto-published. No-op when the payload hash matches
     * the last successful push.
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public function pushProduct(array $account, string $productId): array
    {
        $accountId = Arr::str($account, 'id');
        $product = $this->store->row('SELECT * FROM products WHERE id = ? LIMIT 1', [$productId]);
        if ($product === null) {
            throw new \InvalidArgumentException('Product not found');
        }
        $this->assertProductScope($account, $product);
        $variants = $this->store->rows('SELECT * FROM product_variants WHERE product_id = ? ORDER BY sku ASC', [$productId]);
        if ($variants === []) {
            throw new \InvalidArgumentException('Product has no variants to sync');
        }
        $categoryId = Arr::str($product, 'category_id');
        $productType = '';
        if ($categoryId !== '') {
            $categoryMapping = $this->store->mapping($accountId, 'category', $categoryId);
            if ($categoryMapping === null || Arr::str($categoryMapping, 'state') !== 'linked' || Arr::str($categoryMapping, 'remote_id') === '') {
                $message = 'Category is not mapped for this Shopify account; map it before publishing';
                $this->store->upsertMapping($account, 'product', $productId, null, '', 'pending', '', $message);
                $this->store->log($account, 'push', 'product', $productId, '', 'product.push', 'skipped', $message);
                return ['status' => 'skipped', 'reason' => 'category_unmapped', 'product_id' => $productId];
            }
            $productType = Arr::str($categoryMapping, 'remote_id');
        }
        $currency = Arr::str($account, 'currency', 'USD');
        $variantInputs = [];
        foreach ($variants as $variant) {
            $variantInputs[] = [
                'sku' => Arr::str($variant, 'sku'),
                'price' => Money::toDecimal(Arr::int($variant, 'price_minor'), $currency),
                'inventoryItem' => ['tracked' => true],
            ];
        }
        $existing = $this->store->mapping($accountId, 'product', $productId);
        $input = [
            'title' => Arr::str($product, 'name'),
            'descriptionHtml' => Arr::str($product, 'description'),
            'status' => $this->boolValue($account['publish_products'] ?? null) ? 'ACTIVE' : 'DRAFT',
            'productType' => $productType,
            'variants' => $variantInputs,
        ];
        $hash = hash('sha256', (string) json_encode($input, JSON_UNESCAPED_SLASHES));
        if ($existing !== null && Arr::str($existing, 'remote_id') !== '') {
            $input['id'] = Arr::str($existing, 'remote_id');
        }
        if ($existing !== null && Arr::str($existing, 'state') === 'linked' && Arr::str($existing, 'last_hash') === $hash) {
            $this->store->log($account, 'push', 'product', $productId, Arr::str($existing, 'remote_id'), 'product.push', 'skipped', 'Unchanged since last push');
            return ['status' => 'skipped', 'reason' => 'unchanged', 'product_id' => $productId, 'remote_id' => Arr::str($existing, 'remote_id')];
        }
        try {
            $data = $this->transport($account)->graphql($account, self::PRODUCT_SET_MUTATION, ['input' => $input]);
        } catch (ShopifyApiException $exception) {
            $this->store->upsertMapping($account, 'product', $productId, $existing === null ? null : Arr::nullableStr($existing, 'remote_id'), '', 'error', '', $exception->getMessage());
            $this->store->log($account, 'push', 'product', $productId, '', 'product.push', 'error', $exception->getMessage());
            throw $exception;
        }
        $payload = Arr::row($data['productSet'] ?? null);
        $remoteProduct = Arr::row($payload['product'] ?? null);
        $remoteProductId = Arr::str($remoteProduct, 'id');
        if ($remoteProductId === '') {
            throw new ShopifyApiException('Shopify productSet returned no product id');
        }
        $this->store->upsertMapping($account, 'product', $productId, $remoteProductId, '', 'linked', $hash);
        $remoteVariants = Arr::row($remoteProduct['variants'] ?? null);
        $nodes = is_array($remoteVariants['nodes'] ?? null) ? $remoteVariants['nodes'] : [];
        $bySku = [];
        foreach ($nodes as $node) {
            $row = Arr::row($node);
            $bySku[Arr::str($row, 'sku')] = $row;
        }
        foreach ($variants as $variant) {
            $sku = Arr::str($variant, 'sku');
            $remote = $bySku[$sku] ?? null;
            if ($remote === null) {
                continue;
            }
            $inventoryItem = Arr::row($remote['inventoryItem'] ?? null);
            $this->store->upsertMapping($account, 'variant', Arr::str($variant, 'id'), Arr::str($remote, 'id'), $sku, 'linked', $hash, '', [
                'inventory_item_id' => Arr::str($inventoryItem, 'id'),
                'remote_product_id' => $remoteProductId,
            ]);
        }
        $this->store->log($account, 'push', 'product', $productId, $remoteProductId, 'product.push', 'success', 'Product pushed (' . count($variants) . ' variants, ' . $input['status'] . ')');
        return ['status' => 'linked', 'product_id' => $productId, 'remote_id' => $remoteProductId, 'variants' => count($variants)];
    }

    /**
     * Push sellable quantity for one variant. Siro stock is truth;
     * buffer is subtracted here and nowhere else.
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public function pushInventory(array $account, string $variantId): array
    {
        $accountId = Arr::str($account, 'id');
        $mapping = $this->store->mapping($accountId, 'variant', $variantId);
        if ($mapping === null || Arr::str($mapping, 'state') !== 'linked') {
            return ['status' => 'skipped', 'reason' => 'variant_unmapped', 'variant_id' => $variantId];
        }
        $meta = Arr::row(json_decode(Arr::str($mapping, 'meta_json', '{}'), true));
        $inventoryItemId = Arr::str($meta, 'inventory_item_id');
        $locationId = Arr::str($account, 'remote_location_id');
        if ($inventoryItemId === '' || $locationId === '') {
            $message = 'Missing Shopify inventory item or location; run the connection test and product push first';
            $this->store->log($account, 'push', 'variant', $variantId, Arr::str($mapping, 'remote_id'), 'inventory.push', 'skipped', $message);
            return ['status' => 'skipped', 'reason' => 'missing_location', 'variant_id' => $variantId];
        }
        $item = $this->store->row(
            "SELECT COALESCE(SUM(on_hand), 0) AS on_hand, COALESCE(SUM(reserved), 0) AS reserved FROM inventory_items WHERE variant_id = ?",
            [$variantId]
        );
        $sellable = InventoryPolicy::sellable(
            $item === null ? 0 : Arr::int($item, 'on_hand'),
            $item === null ? 0 : Arr::int($item, 'reserved'),
            Arr::int($account, 'inventory_buffer')
        );
        try {
            $this->transport($account)->graphql($account, self::INVENTORY_SET_MUTATION, [
                'input' => [
                    'name' => 'available',
                    'reason' => 'correction',
                    'quantities' => [[
                        'inventoryItemId' => $inventoryItemId,
                        'locationId' => $locationId,
                        'quantity' => $sellable,
                    ]],
                ],
            ]);
        } catch (ShopifyApiException $exception) {
            $this->store->log($account, 'push', 'variant', $variantId, Arr::str($mapping, 'remote_id'), 'inventory.push', 'error', $exception->getMessage());
            throw $exception;
        }
        $this->store->log($account, 'push', 'variant', $variantId, Arr::str($mapping, 'remote_id'), 'inventory.push', 'success', 'Sellable quantity set to ' . $sellable);
        return ['status' => 'success', 'variant_id' => $variantId, 'sellable' => $sellable];
    }

    /**
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public function pushPrice(array $account, string $variantId): array
    {
        $accountId = Arr::str($account, 'id');
        $mapping = $this->store->mapping($accountId, 'variant', $variantId);
        if ($mapping === null || Arr::str($mapping, 'state') !== 'linked') {
            return ['status' => 'skipped', 'reason' => 'variant_unmapped', 'variant_id' => $variantId];
        }
        $variant = $this->store->row('SELECT * FROM product_variants WHERE id = ? LIMIT 1', [$variantId]);
        if ($variant === null) {
            throw new \InvalidArgumentException('Variant not found');
        }
        $meta = Arr::row(json_decode(Arr::str($mapping, 'meta_json', '{}'), true));
        $price = Money::toDecimal(Arr::int($variant, 'price_minor'), Arr::str($account, 'currency', 'USD'));
        try {
            $this->transport($account)->graphql($account, self::VARIANTS_BULK_UPDATE_MUTATION, [
                'productId' => Arr::str($meta, 'remote_product_id'),
                'variants' => [['id' => Arr::str($mapping, 'remote_id'), 'price' => $price]],
            ]);
        } catch (ShopifyApiException $exception) {
            $this->store->log($account, 'push', 'variant', $variantId, Arr::str($mapping, 'remote_id'), 'price.push', 'error', $exception->getMessage());
            throw $exception;
        }
        $this->store->log($account, 'push', 'variant', $variantId, Arr::str($mapping, 'remote_id'), 'price.push', 'success', 'Price set to ' . $price . ' ' . Arr::str($account, 'currency'));
        return ['status' => 'success', 'variant_id' => $variantId, 'price' => $price];
    }

    /**
     * @param array<string, mixed> $account
     * @param array<string, mixed> $product
     */
    private function assertProductScope(array $account, array $product): void
    {
        $storeId = Arr::str($product, 'store_id');
        $channelId = Arr::str($product, 'channel_id');
        if ($storeId !== '' && $storeId !== Arr::str($account, 'store_id')) {
            throw new \InvalidArgumentException('Product belongs to another store scope');
        }
        if ($channelId !== '' && $channelId !== Arr::str($account, 'channel_id')) {
            throw new \InvalidArgumentException('Product belongs to another channel scope');
        }
    }

    // -- order import ---------------------------------------------------------------

    /**
     * Pull orders updated since the last pull (polling reconcile path;
     * webhooks are the fast path, this catches missed deliveries).
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public function pullOrders(array $account): array
    {
        $since = Arr::str($account, 'last_order_pull_at');
        $query = $since !== '' ? "updated_at:>='" . str_replace(' ', 'T', $since) . "'" : '';
        try {
            $data = $this->transport($account)->graphql($account, self::ORDERS_QUERY, ['query' => $query]);
        } catch (ShopifyApiException $exception) {
            $this->store->log($account, 'pull', 'order', '', '', 'orders.pull', 'error', $exception->getMessage());
            throw $exception;
        }
        $orders = Arr::row($data['orders'] ?? null);
        $nodes = is_array($orders['nodes'] ?? null) ? $orders['nodes'] : [];
        $results = ['imported' => 0, 'duplicate' => 0, 'oversell_hold' => 0, 'failed' => 0];
        foreach ($nodes as $node) {
            $result = $this->importOrder($account, self::normalizeGraphqlOrder(Arr::row($node)));
            $state = Arr::str($result, 'state');
            if (isset($results[$state])) {
                $results[$state]++;
            }
        }
        $this->store->updateAccount(Arr::str($account, 'id'), ['last_order_pull_at' => date('Y-m-d H:i:s')]);
        $this->store->log($account, 'pull', 'order', '', '', 'orders.pull', 'success', count($nodes) . ' orders seen, ' . $results['imported'] . ' imported');
        return $results + ['seen' => count($nodes)];
    }

    /**
     * Import one canonical remote order. Duplicate guard on
     * (account, remote_order_id); money totals preserved verbatim from
     * the channel; stock reserved atomically — if any line cannot be
     * reserved the order still imports (merchant must see it) flagged
     * oversell_hold with nothing reserved.
     *
     * @param array<string, mixed> $account
     * @param array<string, mixed> $remote canonical order (see normalize*)
     * @return array<string, mixed>
     */
    public function importOrder(array $account, array $remote): array
    {
        $accountId = Arr::str($account, 'id');
        $remoteId = Arr::str($remote, 'remote_id');
        if ($remoteId === '') {
            throw new \InvalidArgumentException('Remote order id is required');
        }
        $existing = $this->store->orderImport($accountId, $remoteId);
        if ($existing !== null) {
            $this->mirrorOrderState($account, $existing, $remote);
            $this->store->log($account, 'pull', 'order', Arr::str($existing, 'local_order_id'), $remoteId, 'order.import', 'duplicate', 'Order already imported; state mirrored');
            return ['state' => 'duplicate', 'local_order_id' => Arr::nullableStr($existing, 'local_order_id'), 'remote_id' => $remoteId];
        }

        $currency = strtoupper(Arr::str($remote, 'currency', Arr::str($account, 'currency', 'USD')));
        $lines = is_array($remote['lines'] ?? null) ? $remote['lines'] : [];
        $resolved = [];
        $unmapped = 0;
        foreach ($lines as $line) {
            $row = Arr::row($line);
            $sku = Arr::str($row, 'sku');
            $mapping = $this->store->mappingBySku($accountId, $sku);
            $variantId = $mapping === null ? '' : Arr::str($mapping, 'local_id');
            if ($variantId === '') {
                // Fall back to a unique local SKU match so a first order
                // can import before the product push created mappings.
                $variant = $sku === '' ? null : $this->store->row('SELECT id FROM product_variants WHERE sku = ? LIMIT 1', [$sku]);
                $variantId = $variant === null ? '' : Arr::str($variant, 'id');
            }
            if ($variantId === '') {
                $unmapped++;
            }
            $resolved[] = [
                'variant_id' => $variantId,
                'sku' => $sku,
                'name' => Arr::str($row, 'title', $sku),
                'qty' => max(1, Arr::int($row, 'quantity', 1)),
                'unit_price_minor' => Money::toMinor(Arr::str($row, 'unit_price', '0'), $currency),
            ];
        }

        // Reserve first (atomic per line via core InventoryManager);
        // roll every reservation back if any line is short.
        $inventory = new InventoryManager(new InventoryStoreAdapter(new InventoryRepository()));
        $reservations = [];
        $oversell = false;
        $oversellReason = '';
        foreach ($resolved as $line) {
            if ($line['variant_id'] === '') {
                continue;
            }
            try {
                $reservation = $inventory->reserve(
                    $line['variant_id'],
                    $line['qty'],
                    // reservations.cart_id is varchar(26) on MySQL.
                    'chan-' . substr(hash('sha256', $accountId . '|' . $remoteId), 0, 21),
                    86400,
                    'default',
                    'chan-' . substr(hash('sha256', $accountId . '|' . $remoteId . '|' . $line['variant_id']), 0, 48),
                    ['store_id' => Arr::str($account, 'store_id'), 'channel_id' => Arr::str($account, 'channel_id')]
                );
                $reservations[] = Arr::str(Arr::row($reservation), 'id');
            } catch (\RuntimeException $exception) {
                $oversell = true;
                $oversellReason = $exception->getMessage();
                break;
            }
        }
        if ($oversell) {
            foreach ($reservations as $reservationId) {
                $inventory->release($reservationId, 'channel_oversell_hold');
            }
            $reservations = [];
        }

        $state = $oversell ? 'oversell_hold' : 'imported';
        $financial = strtolower(Arr::str($remote, 'financial_status'));
        $orderState = match (true) {
            Arr::str($remote, 'cancelled_at') !== '' => 'cancelled',
            $financial === 'refunded' => 'refunded',
            $financial === 'paid' => 'paid',
            default => 'awaiting_payment',
        };
        $localOrderId = Ids::new();
        $now = date('Y-m-d H:i:s');
        try {
            Database::transaction(function () use ($account, $remote, $resolved, $currency, $orderState, $localOrderId, $now, $state, $unmapped, $oversellReason): void {
                Database::table('orders')->insert([
                    'id' => $localOrderId,
                    'number' => 'SHO-' . strtoupper(substr(hash('sha256', Arr::str($account, 'id') . '|' . Arr::str($remote, 'remote_id')), 0, 12)),
                    'customer_id' => null,
                    'guest_email' => Arr::str($remote, 'email') !== '' ? substr(Arr::str($remote, 'email'), 0, 255) : null,
                    'currency' => $currency,
                    'subtotal_minor' => Money::toMinor(Arr::str($remote, 'subtotal', '0'), $currency),
                    'discount_minor' => Money::toMinor(Arr::str($remote, 'discount', '0'), $currency),
                    'shipping_minor' => Money::toMinor(Arr::str($remote, 'shipping', '0'), $currency),
                    'tax_minor' => Money::toMinor(Arr::str($remote, 'tax', '0'), $currency),
                    'grand_total_minor' => Money::toMinor(Arr::str($remote, 'total', '0'), $currency),
                    'state' => $orderState,
                    'idempotency_key' => 'chan-' . substr(hash('sha256', Arr::str($account, 'id') . '|' . Arr::str($remote, 'remote_id')), 0, 56),
                    'created_at' => $now,
                    'store_id' => Arr::str($account, 'store_id'),
                    'channel_id' => Arr::str($account, 'channel_id'),
                    'admin_note' => 'Imported from Shopify order ' . Arr::str($remote, 'remote_number', Arr::str($remote, 'remote_id'))
                        . ($state === 'oversell_hold' ? ' — OVERSELL HOLD: stock could not be reserved' : '')
                        . ($unmapped > 0 ? ' — ' . $unmapped . ' unmapped line(s)' : ''),
                ]);
                foreach ($resolved as $line) {
                    Database::table('order_lines')->insert([
                        'id' => Ids::new(),
                        'order_id' => $localOrderId,
                        'variant_id' => $line['variant_id'] !== '' ? $line['variant_id'] : 'channel-unmapped',
                        'sku' => substr($line['sku'], 0, 64),
                        'name' => substr($line['name'], 0, 255),
                        'qty' => $line['qty'],
                        'unit_price_minor' => $line['unit_price_minor'],
                    ]);
                }
                Database::table('ext_channel_order_imports')->insert([
                    'id' => Ids::new(),
                    'account_id' => Arr::str($account, 'id'),
                    'channel' => self::CHANNEL,
                    'store_id' => Arr::str($account, 'store_id'),
                    'channel_id' => Arr::str($account, 'channel_id'),
                    'remote_order_id' => Arr::str($remote, 'remote_id'),
                    'remote_order_number' => substr(Arr::str($remote, 'remote_number'), 0, 64),
                    'local_order_id' => $localOrderId,
                    'state' => $state,
                    'currency' => $currency,
                    'grand_total_minor' => Money::toMinor(Arr::str($remote, 'total', '0'), $currency),
                    'payload_json' => json_encode($remote, JSON_UNESCAPED_SLASHES),
                    'last_error' => $state === 'oversell_hold' ? 'Stock could not be reserved (oversell hold): ' . $oversellReason : '',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (\Throwable $exception) {
            foreach ($reservations as $reservationId) {
                $inventory->release($reservationId, 'channel_import_failed');
            }
            // Lost a duplicate race: the other import wins.
            $raced = $this->store->orderImport($accountId, $remoteId);
            if ($raced !== null) {
                return ['state' => 'duplicate', 'local_order_id' => Arr::nullableStr($raced, 'local_order_id'), 'remote_id' => $remoteId];
            }
            throw $exception;
        }
        foreach ($reservations as $reservationId) {
            $inventory->commit($reservationId, $localOrderId);
        }
        $this->store->upsertMapping($account, 'order', $localOrderId, $remoteId, '', 'linked');
        $this->store->log(
            $account,
            'pull',
            'order',
            $localOrderId,
            $remoteId,
            'order.import',
            $oversell ? 'error' : 'success',
            $oversell
                ? 'Order imported on oversell hold: stock could not be reserved'
                : 'Order imported (' . count($resolved) . ' lines' . ($unmapped > 0 ? ', ' . $unmapped . ' unmapped' : '') . ')'
        );
        return ['state' => $state, 'local_order_id' => $localOrderId, 'remote_id' => $remoteId, 'unmapped_lines' => $unmapped];
    }

    /**
     * Mirror cancellation/refund status from the channel. Refund
     * execution stays on Shopify; Siro only reflects the state.
     *
     * @param array<string, mixed> $account
     * @param array<string, mixed> $import
     * @param array<string, mixed> $remote
     */
    private function mirrorOrderState(array $account, array $import, array $remote): void
    {
        $localOrderId = Arr::str($import, 'local_order_id');
        if ($localOrderId === '') {
            return;
        }
        $financial = strtolower(Arr::str($remote, 'financial_status'));
        $target = null;
        if (Arr::str($remote, 'cancelled_at') !== '') {
            $target = 'cancelled';
        } elseif ($financial === 'refunded') {
            $target = 'refunded';
        } elseif ($financial === 'partially_refunded') {
            $target = 'partially_refunded';
        } elseif ($financial === 'paid') {
            $target = 'paid';
        }
        if ($target === null) {
            return;
        }
        $order = $this->store->row('SELECT state FROM orders WHERE id = ? LIMIT 1', [$localOrderId]);
        if ($order === null || Arr::str($order, 'state') === $target) {
            return;
        }
        if ($target === 'paid' && !in_array(Arr::str($order, 'state'), ['pending', 'awaiting_payment'], true)) {
            return;
        }
        Database::execute('UPDATE orders SET state = ? WHERE id = ?', [$target, $localOrderId]);
        Database::execute(
            'UPDATE ext_channel_order_imports SET state = ?, updated_at = ? WHERE id = ?',
            [$target, date('Y-m-d H:i:s'), Arr::str($import, 'id')]
        );
        $this->store->log($account, 'pull', 'order', $localOrderId, Arr::str($import, 'remote_order_id'), 'order.mirror', 'success', 'Order state mirrored to ' . $target);
    }

    // -- fulfillment push -------------------------------------------------------------

    /**
     * Push tracking back to Shopify for an imported order.
     *
     * @return array<string, mixed>
     */
    public function pushFulfillment(CommerceScope $scope, string $accountId, string $localOrderId, string $trackingNumber, string $carrier, string $trackingUrl): array
    {
        $account = $this->requireAccount($scope, $accountId);
        $import = $this->store->row(
            'SELECT * FROM ext_channel_order_imports WHERE account_id = ? AND local_order_id = ? LIMIT 1',
            [$accountId, $localOrderId]
        );
        if ($import === null) {
            throw new \InvalidArgumentException('Order was not imported from this Shopify account');
        }
        if (trim($trackingNumber) === '') {
            throw new \InvalidArgumentException('tracking_number is required');
        }
        $remoteOrderId = Arr::str($import, 'remote_order_id');
        try {
            $data = $this->transport($account)->graphql($account, self::FULFILLMENT_ORDERS_QUERY, ['id' => $remoteOrderId]);
            $order = Arr::row($data['order'] ?? null);
            $fulfillmentOrders = Arr::row($order['fulfillmentOrders'] ?? null);
            $nodes = is_array($fulfillmentOrders['nodes'] ?? null) ? $fulfillmentOrders['nodes'] : [];
            $fulfillmentOrderId = '';
            foreach ($nodes as $node) {
                $row = Arr::row($node);
                if (strtoupper(Arr::str($row, 'status')) === 'OPEN') {
                    $fulfillmentOrderId = Arr::str($row, 'id');
                    break;
                }
            }
            if ($fulfillmentOrderId === '') {
                return ['status' => 'skipped', 'reason' => 'no_open_fulfillment_order', 'local_order_id' => $localOrderId];
            }
            $result = $this->transport($account)->graphql($account, self::FULFILLMENT_CREATE_MUTATION, [
                'fulfillment' => [
                    'lineItemsByFulfillmentOrder' => [['fulfillmentOrderId' => $fulfillmentOrderId]],
                    'trackingInfo' => [
                        'number' => trim($trackingNumber),
                        'company' => trim($carrier),
                        'url' => trim($trackingUrl),
                    ],
                    'notifyCustomer' => true,
                ],
            ]);
        } catch (ShopifyApiException $exception) {
            $this->store->log($account, 'push', 'order', $localOrderId, $remoteOrderId, 'fulfillment.push', 'error', $exception->getMessage());
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
        $payload = Arr::row($result['fulfillmentCreate'] ?? null);
        $fulfillment = Arr::row($payload['fulfillment'] ?? null);
        $this->store->log($account, 'push', 'order', $localOrderId, $remoteOrderId, 'fulfillment.push', 'success', 'Tracking ' . trim($trackingNumber) . ' pushed to Shopify');
        return ['status' => 'success', 'fulfillment_id' => Arr::str($fulfillment, 'id'), 'local_order_id' => $localOrderId];
    }

    // -- webhook intake -----------------------------------------------------------------

    /**
     * Shopify webhook: HMAC-SHA256 (base64) over the raw body with the
     * custom-app secret, verified before any state change; replay
     * dedupe on X-Shopify-Webhook-Id.
     *
     * @param array<string, string> $headers lower-cased header map
     * @return array<string, mixed>
     */
    public function handleWebhook(string $rawBody, array $headers): array
    {
        $shopDomain = strtolower(trim($headers['x-shopify-shop-domain'] ?? ''));
        $topic = strtolower(trim($headers['x-shopify-topic'] ?? ''));
        $webhookId = trim($headers['x-shopify-webhook-id'] ?? '');
        $hmac = trim($headers['x-shopify-hmac-sha256'] ?? '');
        if ($shopDomain === '' || $topic === '') {
            throw new \InvalidArgumentException('Missing Shopify webhook headers');
        }
        $account = $this->store->accountByShopDomain(self::CHANNEL, $shopDomain);
        if ($account === null) {
            throw new \InvalidArgumentException('No enabled Shopify account for this shop domain');
        }
        $secret = SecretBox::decrypt(Arr::str($account, 'webhook_secret_enc'));
        if ($secret === '') {
            throw new \RuntimeException('Webhook secret is not configured for this account');
        }
        $expected = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));
        if ($hmac === '' || !hash_equals($expected, $hmac)) {
            $this->store->log($account, 'pull', 'webhook', '', '', 'webhook.' . $topic, 'error', 'Rejected webhook with invalid HMAC signature');
            throw new \DomainException('Invalid Shopify webhook signature');
        }
        if ($webhookId === '') {
            $webhookId = 'hash-' . hash('sha256', $topic . '|' . $rawBody);
        }
        if (!$this->store->recordWebhook($account, $topic, $webhookId, hash('sha256', $rawBody))) {
            return ['status' => 'duplicate', 'topic' => $topic];
        }
        $payload = Arr::row(json_decode($rawBody, true));
        $result = ['status' => 'processed', 'topic' => $topic];
        switch ($topic) {
            case 'orders/create':
            case 'orders/updated':
            case 'orders/cancelled':
                if ($this->boolValue($account['sync_orders'] ?? null)) {
                    $result['order'] = $this->importOrder($account, self::normalizeRestOrder($payload));
                }
                break;
            case 'refunds/create':
                $remoteId = 'gid://shopify/Order/' . Arr::str($payload, 'order_id');
                $import = $this->store->orderImport(Arr::str($account, 'id'), $remoteId)
                    ?? $this->store->orderImport(Arr::str($account, 'id'), Arr::str($payload, 'order_id'));
                if ($import !== null) {
                    $this->mirrorOrderState($account, $import, ['financial_status' => 'refunded', 'cancelled_at' => '']);
                    $result['order'] = ['state' => 'refunded', 'local_order_id' => Arr::nullableStr($import, 'local_order_id')];
                }
                break;
            case 'inventory_levels/update':
                // Siro stock is truth: re-assert sellable quantities so a
                // channel-side change cannot drift the advertised stock.
                $result['queued'] = $this->enqueueInventoryForAllLinked($account);
                break;
            case 'products/update':
                $this->store->log($account, 'pull', 'product', '', Arr::str($payload, 'admin_graphql_api_id'), 'webhook.products/update', 'success', 'Remote product change noted; Siro remains source of truth');
                break;
            default:
                $result['status'] = 'ignored';
        }
        return $result;
    }

    // -- queue + reconcile ----------------------------------------------------------------

    /**
     * Enqueue a sync job (idempotent). Types: product_push,
     * inventory_push, price_push, orders_pull, reconcile.
     *
     * @return array<string, mixed>
     */
    public function enqueueSync(CommerceScope $scope, string $accountId, string $type, string $entityId): array
    {
        $account = $this->requireAccount($scope, $accountId);
        $allowed = ['product_push', 'inventory_push', 'price_push', 'orders_pull', 'reconcile'];
        if (!in_array($type, $allowed, true)) {
            throw new \InvalidArgumentException('Unknown sync type: ' . $type);
        }
        $entityType = match ($type) {
            'product_push' => 'product',
            'inventory_push', 'price_push' => 'variant',
            default => 'account',
        };
        $version = $entityId;
        if ($type === 'inventory_push') {
            $item = $this->store->row(
                'SELECT COALESCE(SUM(on_hand), 0) AS on_hand, COALESCE(SUM(reserved), 0) AS reserved FROM inventory_items WHERE variant_id = ?',
                [$entityId]
            );
            $version .= '|' . ($item === null ? '0|0' : Arr::int($item, 'on_hand') . '|' . Arr::int($item, 'reserved'));
        }
        if ($type === 'price_push') {
            $variant = $this->store->row('SELECT price_minor FROM product_variants WHERE id = ? LIMIT 1', [$entityId]);
            $version .= '|' . ($variant === null ? '' : Arr::int($variant, 'price_minor'));
        }
        if ($type === 'product_push') {
            $product = $this->store->row('SELECT updated_at, version FROM products WHERE id = ? LIMIT 1', [$entityId]);
            $version .= '|' . ($product === null ? '' : Arr::str($product, 'updated_at') . '|' . Arr::int($product, 'version'));
        }
        $key = 'shopify|' . $accountId . '|' . $type . '|' . hash('sha256', $version . '|' . date('Y-m-d-H'));
        $result = $this->store->enqueue($account, $type, $entityType, $entityId, $key);
        return ['queued' => $result['created'], 'job_id' => Arr::str($result['job'], 'id'), 'type' => $type, 'entity_id' => $entityId];
    }

    /** @param array<string, mixed> $account */
    private function enqueueInventoryForAllLinked(array $account): int
    {
        $queued = 0;
        foreach ($this->store->mappings(Arr::str($account, 'id'), 'variant', 500) as $mapping) {
            if (Arr::str($mapping, 'state') !== 'linked') {
                continue;
            }
            $variantId = Arr::str($mapping, 'local_id');
            $key = 'shopify|' . Arr::str($account, 'id') . '|inventory_push|' . hash('sha256', $variantId . '|' . date('Y-m-d-H-i'));
            if ($this->store->enqueue($account, 'inventory_push', 'variant', $variantId, $key)['created']) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * Process due jobs for every enabled account in scope, bulkheaded
     * per account: a throttled/auth-failed account backs off alone.
     * Per-account budget caps jobs per run (rate_budget_per_min).
     *
     * @return array<string, mixed>
     */
    public function processQueue(CommerceScope $scope, int $limit = 50): array
    {
        $summary = ['processed' => 0, 'done' => 0, 'retried' => 0, 'dead' => 0, 'skipped_accounts' => 0];
        foreach ($this->store->accounts($scope, self::CHANNEL) as $account) {
            if (!$this->boolValue($account['enabled'] ?? null) || $this->store->circuitOpen($account)) {
                $summary['skipped_accounts']++;
                continue;
            }
            $budget = max(1, min($limit, Arr::int($account, 'rate_budget_per_min', 60)));
            foreach ($this->store->dueJobs(Arr::str($account, 'id'), $budget) as $job) {
                if (!$this->store->claimJob(Arr::str($job, 'id'))) {
                    continue;
                }
                $summary['processed']++;
                try {
                    $this->runJob($account, $job);
                    $this->store->completeJob(Arr::str($job, 'id'));
                    $this->store->recordSuccess(Arr::str($account, 'id'));
                    $summary['done']++;
                } catch (ShopifyApiException $exception) {
                    if ($exception->throttled) {
                        $this->store->failJob($job, $exception->getMessage(), $exception->retryAfterSeconds);
                        $this->store->openCircuit(Arr::str($account, 'id'), $exception->retryAfterSeconds, $exception->getMessage());
                        $summary['retried']++;
                        break; // bulkhead: stop this account, others continue
                    }
                    $outcome = $this->store->failJob($job, $exception->getMessage());
                    $this->store->recordFailure(Arr::str($account, 'id'), $exception->getMessage(), $exception->authFailure);
                    $summary[$outcome === 'dead' ? 'dead' : 'retried']++;
                    if ($exception->authFailure) {
                        break;
                    }
                } catch (\Throwable $exception) {
                    $outcome = $this->store->failJob($job, $exception->getMessage());
                    $this->store->recordFailure(Arr::str($account, 'id'), $exception->getMessage());
                    $summary[$outcome === 'dead' ? 'dead' : 'retried']++;
                }
            }
        }
        return $summary;
    }

    /**
     * @param array<string, mixed> $account
     * @param array<string, mixed> $job
     */
    private function runJob(array $account, array $job): void
    {
        $type = Arr::str($job, 'type');
        $entityId = Arr::str($job, 'entity_id');
        match ($type) {
            'product_push' => $this->pushProduct($account, $entityId),
            'inventory_push' => $this->pushInventory($account, $entityId),
            'price_push' => $this->pushPrice($account, $entityId),
            'orders_pull' => $this->pullOrders($account),
            'reconcile' => $this->reconcile($account),
            default => throw new \InvalidArgumentException('Unknown sync job type: ' . $type),
        };
    }

    /**
     * Full reconcile: pull orders (missed webhooks) + re-assert
     * sellable inventory for every linked variant (oversell guard).
     *
     * @param array<string, mixed> $account
     * @return array<string, mixed>
     */
    public function reconcile(array $account): array
    {
        $orders = $this->boolValue($account['sync_orders'] ?? null) ? $this->pullOrders($account) : ['seen' => 0];
        $pushed = 0;
        $failed = 0;
        if ($this->boolValue($account['sync_inventory'] ?? null)) {
            foreach ($this->store->mappings(Arr::str($account, 'id'), 'variant', 500) as $mapping) {
                if (Arr::str($mapping, 'state') !== 'linked') {
                    continue;
                }
                try {
                    $result = $this->pushInventory($account, Arr::str($mapping, 'local_id'));
                    if (Arr::str($result, 'status') === 'success') {
                        $pushed++;
                    }
                } catch (ShopifyApiException $exception) {
                    $failed++;
                    if ($exception->throttled || $exception->authFailure) {
                        throw $exception;
                    }
                }
            }
        }
        $this->store->log($account, 'push', 'account', Arr::str($account, 'id'), '', 'reconcile', 'success', 'Reconcile: ' . Arr::int($orders, 'seen') . ' orders seen, ' . $pushed . ' inventory levels re-asserted, ' . $failed . ' failed');
        return ['orders' => $orders, 'inventory_pushed' => $pushed, 'inventory_failed' => $failed];
    }

    // -- mappings, categories, health, logs -------------------------------------------------

    /** @return array<string, mixed> */
    public function mappings(CommerceScope $scope, string $accountId, string $entityType, int $limit, int $offset): array
    {
        $this->requireAccount($scope, $accountId);
        $rows = array_map(static fn (array $row): array => [
            'id' => Arr::str($row, 'id'),
            'entity_type' => Arr::str($row, 'entity_type'),
            'local_id' => Arr::str($row, 'local_id'),
            'remote_id' => Arr::nullableStr($row, 'remote_id'),
            'sku' => Arr::str($row, 'sku'),
            'state' => Arr::str($row, 'state'),
            'last_error' => Arr::str($row, 'last_error'),
            'last_synced_at' => Arr::nullableStr($row, 'last_synced_at'),
            'updated_at' => Arr::nullableStr($row, 'updated_at'),
        ], $this->store->mappings($accountId, $entityType, $limit, $offset));
        return ['mappings' => $rows];
    }

    /**
     * Category mapping UI data: every Siro category with its current
     * Shopify product-type mapping for this account.
     *
     * @return array<string, mixed>
     */
    public function categoryMappings(CommerceScope $scope, string $accountId): array
    {
        $this->requireAccount($scope, $accountId);
        $categories = $this->store->rows('SELECT id, name, slug FROM categories ORDER BY name ASC LIMIT 500');
        $mapped = [];
        foreach ($this->store->mappings($accountId, 'category', 500) as $mapping) {
            $mapped[Arr::str($mapping, 'local_id')] = Arr::str($mapping, 'remote_id');
        }
        return ['categories' => array_map(static fn (array $row): array => [
            'id' => Arr::str($row, 'id'),
            'name' => Arr::str($row, 'name'),
            'slug' => Arr::str($row, 'slug'),
            'shopify_product_type' => $mapped[Arr::str($row, 'id')] ?? '',
        ], $categories)];
    }

    /** @return array<string, mixed> */
    public function saveCategoryMapping(CommerceScope $scope, string $accountId, string $categoryId, string $productType): array
    {
        $account = $this->requireAccount($scope, $accountId);
        $category = $this->store->row('SELECT id, name FROM categories WHERE id = ? LIMIT 1', [$categoryId]);
        if ($category === null) {
            throw new \InvalidArgumentException('Category not found');
        }
        $productType = substr(trim($productType), 0, 191);
        if ($productType === '') {
            $this->store->upsertMapping($account, 'category', $categoryId, null, '', 'unlinked');
            return ['category_id' => $categoryId, 'shopify_product_type' => '', 'state' => 'unlinked'];
        }
        $this->store->upsertMapping($account, 'category', $categoryId, $productType, '', 'linked');
        return ['category_id' => $categoryId, 'shopify_product_type' => $productType, 'state' => 'linked'];
    }

    /** @return array<string, mixed> */
    public function health(CommerceScope $scope, string $accountId): array
    {
        $account = $this->requireAccount($scope, $accountId);
        return [
            'account' => $this->presentAccount($account),
            'jobs' => $this->store->counts('ext_channel_jobs', $accountId, 'status'),
            'mappings' => $this->store->counts('ext_channel_mappings', $accountId, 'state'),
            'order_imports' => $this->store->counts('ext_channel_order_imports', $accountId, 'state'),
            'recent_errors' => array_map(static fn (array $row): array => [
                'action' => Arr::str($row, 'action'),
                'message' => Arr::str($row, 'message'),
                'created_at' => Arr::nullableStr($row, 'created_at'),
            ], $this->store->logs($accountId, 'error', 10)),
        ];
    }

    /** @return array<string, mixed> */
    public function syncLog(CommerceScope $scope, string $accountId, string $status, int $limit, int $offset): array
    {
        $this->requireAccount($scope, $accountId);
        return ['log' => array_map(static fn (array $row): array => [
            'id' => Arr::str($row, 'id'),
            'direction' => Arr::str($row, 'direction'),
            'entity_type' => Arr::str($row, 'entity_type'),
            'entity_id' => Arr::str($row, 'entity_id'),
            'remote_id' => Arr::str($row, 'remote_id'),
            'action' => Arr::str($row, 'action'),
            'status' => Arr::str($row, 'status'),
            'message' => Arr::str($row, 'message'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
        ], $this->store->logs($accountId, $status, $limit, $offset))];
    }

    /** @return array<string, mixed> */
    public function jobs(CommerceScope $scope, string $accountId, string $status, int $limit, int $offset): array
    {
        $this->requireAccount($scope, $accountId);
        return ['jobs' => array_map(static fn (array $row): array => [
            'id' => Arr::str($row, 'id'),
            'type' => Arr::str($row, 'type'),
            'entity_type' => Arr::str($row, 'entity_type'),
            'entity_id' => Arr::str($row, 'entity_id'),
            'status' => Arr::str($row, 'status'),
            'attempts' => Arr::int($row, 'attempts'),
            'last_error' => Arr::str($row, 'last_error'),
            'next_run_at' => Arr::nullableStr($row, 'next_run_at'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
        ], $this->store->jobs($accountId, $status, $limit, $offset))];
    }

    /** @return array<string, mixed> */
    public function retryJob(CommerceScope $scope, string $accountId, string $jobId): array
    {
        $this->requireAccount($scope, $accountId);
        if (!$this->store->retryJob($accountId, $jobId)) {
            throw new \InvalidArgumentException('Job not found or not retryable');
        }
        // A merchant-initiated retry re-opens the account immediately
        // instead of waiting out the failure circuit breaker.
        $this->store->updateAccount($accountId, ['circuit_open_until' => null, 'consecutive_failures' => 0]);
        return ['retried' => true, 'job_id' => $jobId];
    }

    /** @return array<string, mixed> */
    public function orderImports(CommerceScope $scope, string $accountId, int $limit, int $offset): array
    {
        $this->requireAccount($scope, $accountId);
        return ['orders' => array_map(static fn (array $row): array => [
            'id' => Arr::str($row, 'id'),
            'remote_order_id' => Arr::str($row, 'remote_order_id'),
            'remote_order_number' => Arr::str($row, 'remote_order_number'),
            'local_order_id' => Arr::nullableStr($row, 'local_order_id'),
            'state' => Arr::str($row, 'state'),
            'currency' => Arr::str($row, 'currency'),
            'grand_total_minor' => Arr::int($row, 'grand_total_minor'),
            'last_error' => Arr::str($row, 'last_error'),
            'created_at' => Arr::nullableStr($row, 'created_at'),
        ], $this->store->orderImports($accountId, $limit, $offset))];
    }

    /**
     * Sandbox-only: simulate a Shopify order for the first linked
     * variant so merchants can dogfood order import without a store.
     *
     * @return array<string, mixed>
     */
    public function simulateOrder(CommerceScope $scope, string $accountId): array
    {
        $account = $this->requireAccount($scope, $accountId);
        if (Arr::str($account, 'provider') !== self::PROVIDER_FAKE) {
            throw new \InvalidArgumentException('Order simulation is only available for the fake sandbox provider');
        }
        $mapping = null;
        foreach ($this->store->mappings($accountId, 'variant', 50) as $row) {
            if (Arr::str($row, 'state') === 'linked' && Arr::str($row, 'sku') !== '') {
                $mapping = $row;
                break;
            }
        }
        if ($mapping === null) {
            throw new \InvalidArgumentException('Push a product first so a variant is linked');
        }
        $variant = $this->store->row('SELECT * FROM product_variants WHERE id = ? LIMIT 1', [Arr::str($mapping, 'local_id')]);
        $currency = Arr::str($account, 'currency', 'USD');
        $price = Money::toDecimal($variant === null ? 0 : Arr::int($variant, 'price_minor'), $currency);
        $remoteId = 'gid://shopify/Order/fake-' . substr(hash('sha256', $accountId . '|' . microtime(true)), 0, 16);
        return $this->importOrder($account, [
            'remote_id' => $remoteId,
            'remote_number' => '#FAKE-' . strtoupper(substr($remoteId, -6)),
            'email' => 'sandbox-buyer@example.test',
            'currency' => $currency,
            'financial_status' => 'paid',
            'cancelled_at' => '',
            'subtotal' => $price,
            'discount' => '0',
            'shipping' => '0',
            'tax' => '0',
            'total' => $price,
            'lines' => [[
                'sku' => Arr::str($mapping, 'sku'),
                'title' => 'Sandbox order line',
                'quantity' => 1,
                'unit_price' => $price,
            ]],
        ]);
    }

    // -- canonical order normalization -------------------------------------------------------

    /**
     * @param array<string, mixed> $node GraphQL order node
     * @return array<string, mixed>
     */
    public static function normalizeGraphqlOrder(array $node): array
    {
        $money = static function (array $row, string $key): string {
            $set = Arr::row($row[$key] ?? null);
            $shopMoney = Arr::row($set['shopMoney'] ?? null);
            return Arr::str($shopMoney, 'amount', '0');
        };
        $lineItems = Arr::row($node['lineItems'] ?? null);
        $nodes = is_array($lineItems['nodes'] ?? null) ? $lineItems['nodes'] : [];
        $lines = [];
        foreach ($nodes as $lineNode) {
            $line = Arr::row($lineNode);
            $lines[] = [
                'sku' => Arr::str($line, 'sku'),
                'title' => Arr::str($line, 'title'),
                'quantity' => Arr::int($line, 'quantity', 1),
                'unit_price' => $money($line, 'originalUnitPriceSet'),
            ];
        }
        return [
            'remote_id' => Arr::str($node, 'id'),
            'remote_number' => Arr::str($node, 'name'),
            'email' => Arr::str($node, 'email'),
            'currency' => Arr::str($node, 'currencyCode', 'USD'),
            'financial_status' => strtolower(Arr::str($node, 'displayFinancialStatus')),
            'cancelled_at' => Arr::str($node, 'cancelledAt'),
            'subtotal' => $money($node, 'subtotalPriceSet'),
            'discount' => $money($node, 'totalDiscountsSet'),
            'shipping' => $money($node, 'totalShippingPriceSet'),
            'tax' => $money($node, 'totalTaxSet'),
            'total' => $money($node, 'totalPriceSet'),
            'lines' => $lines,
        ];
    }

    /**
     * @param array<string, mixed> $payload REST webhook order payload
     * @return array<string, mixed>
     */
    public static function normalizeRestOrder(array $payload): array
    {
        $amount = static function (mixed $value): string {
            return is_string($value) || is_numeric($value) ? (string) $value : '0';
        };
        $currency = Arr::str($payload, 'currency', 'USD');
        $shippingMinor = 0;
        $shippingLines = is_array($payload['shipping_lines'] ?? null) ? $payload['shipping_lines'] : [];
        foreach ($shippingLines as $shippingLine) {
            $row = Arr::row($shippingLine);
            $shippingMinor += Money::toMinor($amount($row['price'] ?? '0'), $currency);
        }
        $shipping = Money::toDecimal($shippingMinor, $currency);
        $lines = [];
        $lineItems = is_array($payload['line_items'] ?? null) ? $payload['line_items'] : [];
        foreach ($lineItems as $lineItem) {
            $line = Arr::row($lineItem);
            $lines[] = [
                'sku' => Arr::str($line, 'sku'),
                'title' => Arr::str($line, 'title'),
                'quantity' => Arr::int($line, 'quantity', 1),
                'unit_price' => $amount($line['price'] ?? '0'),
            ];
        }
        $remoteId = Arr::str($payload, 'admin_graphql_api_id');
        if ($remoteId === '') {
            $numeric = $payload['id'] ?? null;
            $remoteId = is_numeric($numeric) ? 'gid://shopify/Order/' . $numeric : '';
        }
        return [
            'remote_id' => $remoteId,
            'remote_number' => Arr::str($payload, 'name'),
            'email' => Arr::str($payload, 'email'),
            'currency' => Arr::str($payload, 'currency', 'USD'),
            'financial_status' => strtolower(Arr::str($payload, 'financial_status')),
            'cancelled_at' => Arr::str($payload, 'cancelled_at'),
            'subtotal' => $amount($payload['subtotal_price'] ?? '0'),
            'discount' => $amount($payload['total_discounts'] ?? '0'),
            'shipping' => $shipping,
            'tax' => $amount($payload['total_tax'] ?? '0'),
            'total' => $amount($payload['total_price'] ?? '0'),
            'lines' => $lines,
        ];
    }

    // -- field helpers ---------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function textField(array $data, string $key, ?array $current, string $default): string
    {
        if (array_key_exists($key, $data) && is_string($data[$key])) {
            return trim($data[$key]);
        }
        if ($current !== null) {
            return Arr::str($current, $key, $default);
        }
        return $default;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $key, ?array $current, bool $default): bool
    {
        if (array_key_exists($key, $data)) {
            return $this->boolValue($data[$key]);
        }
        if ($current !== null) {
            return $this->boolValue($current[$key] ?? null);
        }
        return $default;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function intField(array $data, string $key, ?array $current, int $default, int $min, int $max): int
    {
        $value = $default;
        if (array_key_exists($key, $data) && is_numeric($data[$key])) {
            $value = (int) $data[$key];
        } elseif ($current !== null) {
            $value = Arr::int($current, $key, $default);
        }
        if ($value < $min || $value > $max) {
            throw new \InvalidArgumentException($key . ' must be between ' . $min . ' and ' . $max);
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function secretField(array $data, string $key, ?array $current, string $column): string
    {
        if (!array_key_exists($key, $data) || !is_string($data[$key])) {
            return $current === null ? '' : Arr::str($current, $column);
        }
        $value = trim($data[$key]);
        if (SecretBox::isMaskedPlaceholder($value)) {
            return $current === null ? '' : Arr::str($current, $column);
        }
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 512) {
            throw new \InvalidArgumentException($key . ' is too long');
        }
        return SecretBox::encrypt($value);
    }

    private function boolValue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    // -- GraphQL documents ---------------------------------------------------------------------------

    private const SHOP_QUERY = 'query { shop { name myshopifyDomain currencyCode } locations(first: 10) { nodes { id name isActive } } }';

    private const PRODUCT_SET_MUTATION = 'mutation ProductSet($input: ProductSetInput!) { productSet(input: $input) { product { id title variants(first: 100) { nodes { id sku price inventoryItem { id } } } } userErrors { field message } } }';

    private const INVENTORY_SET_MUTATION = 'mutation InventorySet($input: InventorySetQuantitiesInput!) { inventorySetQuantities(input: $input) { inventoryAdjustmentGroup { id } userErrors { field message } } }';

    private const VARIANTS_BULK_UPDATE_MUTATION = 'mutation VariantsBulkUpdate($productId: ID!, $variants: [ProductVariantsBulkInput!]!) { productVariantsBulkUpdate(productId: $productId, variants: $variants) { productVariants { id price } userErrors { field message } } }';

    private const ORDERS_QUERY = 'query Orders($query: String) { orders(first: 50, query: $query, sortKey: UPDATED_AT) { nodes { id name email currencyCode createdAt updatedAt cancelledAt displayFinancialStatus displayFulfillmentStatus subtotalPriceSet { shopMoney { amount currencyCode } } totalDiscountsSet { shopMoney { amount currencyCode } } totalShippingPriceSet { shopMoney { amount currencyCode } } totalTaxSet { shopMoney { amount currencyCode } } totalPriceSet { shopMoney { amount currencyCode } } lineItems(first: 100) { nodes { id sku quantity title originalUnitPriceSet { shopMoney { amount currencyCode } } } } } } }';

    private const FULFILLMENT_ORDERS_QUERY = 'query FulfillmentOrders($id: ID!) { order(id: $id) { id fulfillmentOrders(first: 10) { nodes { id status } } } }';

    private const FULFILLMENT_CREATE_MUTATION = 'mutation FulfillmentCreate($fulfillment: FulfillmentV2Input!) { fulfillmentCreate(fulfillment: $fulfillment) { fulfillment { id status } userErrors { field message } } }';

    private const WEBHOOK_CREATE_MUTATION = 'mutation WebhookCreate($topic: WebhookSubscriptionTopic!, $webhookSubscription: WebhookSubscriptionInput!) { webhookSubscriptionCreate(topic: $topic, webhookSubscription: $webhookSubscription) { webhookSubscription { id topic } userErrors { field message } } }';
}
