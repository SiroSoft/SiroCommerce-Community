<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShopifyConnector;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/ChannelSync/ChannelStore.php';
require_once __DIR__ . '/src/ChannelSync/InventoryPolicy.php';
require_once __DIR__ . '/src/ChannelSync/Money.php';
require_once __DIR__ . '/src/Shopify/ShopifyApiException.php';
require_once __DIR__ . '/src/Shopify/ShopifyTransport.php';
require_once __DIR__ . '/src/Shopify/FakeShopifyTransport.php';
require_once __DIR__ . '/src/Shopify/HttpShopifyTransport.php';
require_once __DIR__ . '/src/ShopifyConnectorService.php';
require_once __DIR__ . '/src/ShopifyConnectorController.php';

/**
 * Shopify Connector: multichannel sync between SiroCommerce and a
 * merchant's Shopify store, built on the reusable channel-sync core
 * (src/ChannelSync) that later channel connectors share.
 *
 * Product/price/inventory push (Siro is source of truth, per-account
 * inventory buffer), order import with verbatim totals + duplicate
 * guard + atomic stock reservation, fulfillment/tracking push-back,
 * HMAC-verified webhooks with replay dedupe, polling reconcile,
 * idempotent job queue with per-account rate budget + circuit breaker
 * (bulkhead), category mapping and sync log/health admin.
 *
 * Auth: merchant creates a Custom App in their Shopify admin and
 * pastes its access token + webhook secret (stored encrypted, shown
 * masked). The `fake` provider is a deterministic sandbox; the live
 * Admin GraphQL transport is NOT live-verified (no Shopify store was
 * available) — see README.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/shopify-connector';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_provider' => 'fake',
        'default_api_version' => '2025-10',
        'default_inventory_buffer' => 0,
        'default_rate_budget_per_min' => 60,
    ];

    public static function id(): string
    {
        return self::EXTENSION_ID;
    }

    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return [
            'id' => self::id(),
            'version' => self::VERSION,
            'requires' => ['core' => self::compatibleCore(), 'commerce' => self::compatibleCommerce()],
            'capabilities' => ['shopify-connector:read', 'shopify-connector:manage'],
            'permissions' => ['shopify-connector:manage'],
            'migrations' => ['migrations/20261208160001_create_ext_channel_sync.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Shopify connector', 'section' => 'Commerce'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Shopify connector',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'accounts', 'title' => 'Shopify accounts', 'type' => 'table', 'endpoint' => 'admin/accounts', 'permission' => 'shopify-connector:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, int|string|bool> */
    public function config(): array
    {
        return self::CONFIG;
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return [];
    }

    public function boot(): void
    {
        // No core event listeners: sync is queue/webhook driven so a
        // disabled connector can never block checkout or order flow.
    }

    public function shutdown(): void
    {
    }
}
