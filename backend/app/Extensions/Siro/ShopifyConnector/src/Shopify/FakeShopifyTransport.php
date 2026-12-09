<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector\Shopify;

use App\Support\Arr;

/**
 * Deterministic Shopify sandbox transport: no network, stable remote
 * ids derived from SKU/shop domain, in-process state so a merchant can
 * dogfood the whole flow (connect -> push product/inventory -> pull or
 * simulate an order -> fulfillment push) without a Shopify store.
 *
 * This is a sandbox, not a Shopify simulator: it implements only the
 * operations this connector calls and always succeeds unless a test
 * arms a failure via failNext().
 */
final class FakeShopifyTransport implements ShopifyTransport
{
    /** @var array<string, array{products: array<string, mixed>, orders: list<array<string, mixed>>, inventory: array<string, int>}> */
    private static array $shops = [];

    /** @var list<ShopifyApiException> */
    private static array $failures = [];

    /** @var array<string, list<ShopifyApiException>> */
    private static array $domainFailures = [];

    /** Test seam: make the next GraphQL call(s) throw. */
    public static function failNext(ShopifyApiException $exception, int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            self::$failures[] = $exception;
        }
    }

    /** Test seam: fail only calls for one shop domain (bulkhead tests). */
    public static function failNextForDomain(string $shopDomain, ShopifyApiException $exception): void
    {
        self::$domainFailures[$shopDomain][] = $exception;
    }

    /** @param array<string, mixed> $order GraphQL-shaped order node */
    public static function seedOrder(string $shopDomain, array $order): void
    {
        self::shop($shopDomain);
        self::$shops[$shopDomain]['orders'][] = $order;
    }

    public static function reset(): void
    {
        self::$shops = [];
        self::$failures = [];
        self::$domainFailures = [];
    }

    /** @return array{products: array<string, mixed>, orders: list<array<string, mixed>>, inventory: array<string, int>} */
    private static function &shop(string $domain): array
    {
        if (!isset(self::$shops[$domain])) {
            self::$shops[$domain] = ['products' => [], 'orders' => [], 'inventory' => []];
        }
        return self::$shops[$domain];
    }

    public function graphql(array $account, string $query, array $variables = []): array
    {
        $domain = Arr::str($account, 'shop_domain', 'demo.myshopify.com');
        if ((self::$domainFailures[$domain] ?? []) !== []) {
            throw array_shift(self::$domainFailures[$domain]);
        }
        if (self::$failures !== []) {
            throw array_shift(self::$failures);
        }
        $shop = &self::shop($domain);

        if (str_contains($query, 'shop {')) {
            return [
                'shop' => [
                    'name' => 'Fake Shopify Store',
                    'myshopifyDomain' => $domain,
                    'currencyCode' => Arr::str($account, 'currency', 'USD'),
                ],
                'locations' => ['nodes' => [[
                    'id' => 'gid://shopify/Location/1001',
                    'name' => 'Fake warehouse',
                    'isActive' => true,
                ]]],
            ];
        }

        if (str_contains($query, 'productSet')) {
            $input = Arr::row($variables['input'] ?? null);
            $variantsIn = is_array($input['variants'] ?? null) ? $input['variants'] : [];
            $firstSku = '';
            $variantNodes = [];
            foreach ($variantsIn as $variantIn) {
                $variant = Arr::row($variantIn);
                $sku = Arr::str($variant, 'sku');
                if ($firstSku === '') {
                    $firstSku = $sku;
                }
                $variantId = 'gid://shopify/ProductVariant/' . self::stableId($domain . ':' . $sku);
                $variantNodes[] = [
                    'id' => $variantId,
                    'sku' => $sku,
                    'price' => Arr::str($variant, 'price', '0.00'),
                    'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/' . self::stableId($domain . ':inv:' . $sku)],
                ];
            }
            $productId = Arr::str($input, 'id');
            if ($productId === '') {
                $productId = 'gid://shopify/Product/' . self::stableId($domain . ':product:' . ($firstSku !== '' ? $firstSku : Arr::str($input, 'title')));
            }
            $shop['products'][$productId] = $input;
            return ['productSet' => [
                'product' => ['id' => $productId, 'title' => Arr::str($input, 'title'), 'variants' => ['nodes' => $variantNodes]],
                'userErrors' => [],
            ]];
        }

        if (str_contains($query, 'inventorySetQuantities')) {
            $input = Arr::row($variables['input'] ?? null);
            $quantities = is_array($input['quantities'] ?? null) ? $input['quantities'] : [];
            foreach ($quantities as $quantity) {
                $row = Arr::row($quantity);
                $shop['inventory'][Arr::str($row, 'inventoryItemId')] = Arr::int($row, 'quantity');
            }
            return ['inventorySetQuantities' => [
                'inventoryAdjustmentGroup' => ['id' => 'gid://shopify/InventoryAdjustmentGroup/' . self::stableId($domain . ':adj:' . count($shop['inventory']) . ':' . microtime(true))],
                'userErrors' => [],
            ]];
        }

        if (str_contains($query, 'productVariantsBulkUpdate')) {
            return ['productVariantsBulkUpdate' => [
                'productVariants' => is_array($variables['variants'] ?? null) ? $variables['variants'] : [],
                'userErrors' => [],
            ]];
        }

        if (str_contains($query, 'orders(') || str_contains($query, 'orders (')) {
            return ['orders' => ['nodes' => $shop['orders']]];
        }

        if (str_contains($query, 'fulfillmentOrders')) {
            $orderId = Arr::str($variables, 'id');
            return ['order' => [
                'id' => $orderId,
                'fulfillmentOrders' => ['nodes' => [[
                    'id' => 'gid://shopify/FulfillmentOrder/' . self::stableId($domain . ':fo:' . $orderId),
                    'status' => 'OPEN',
                ]]],
            ]];
        }

        if (str_contains($query, 'fulfillmentCreate')) {
            return ['fulfillmentCreate' => [
                'fulfillment' => ['id' => 'gid://shopify/Fulfillment/' . self::stableId($domain . ':ful:' . microtime(true)), 'status' => 'SUCCESS'],
                'userErrors' => [],
            ]];
        }

        if (str_contains($query, 'webhookSubscriptionCreate')) {
            $topic = Arr::str($variables, 'topic');
            return ['webhookSubscriptionCreate' => [
                'webhookSubscription' => ['id' => 'gid://shopify/WebhookSubscription/' . self::stableId($domain . ':hook:' . $topic), 'topic' => $topic],
                'userErrors' => [],
            ]];
        }

        throw new ShopifyApiException('Fake Shopify transport does not implement this operation');
    }

    private static function stableId(string $seed): string
    {
        return (string) (100000000 + (crc32($seed) & 0x7fffffff) % 900000000);
    }
}
