<?php

declare(strict_types=1);

namespace App\Extensions\Siro\MarketPricing;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/MarketPricingService.php';
require_once __DIR__ . '/src/MarketPricingController.php';

/**
 * Free Siro extension: multi-currency market pricing. Merchants define
 * markets (currency, exchange rate, price adjustment, rounding rule)
 * and optional explicit per-variant market prices; the storefront reads
 * the resolved market price with a deterministic fallback to the base
 * variant price. Pure internal logic — no provider, no fake transport.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/market-pricing';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_base_currency' => 'USD',
        'default_rounding' => 'none',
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
            'capabilities' => ['market-pricing:read', 'market-pricing:manage'],
            'permissions' => ['market-pricing:manage'],
            'migrations' => ['migrations/20261206180002_create_ext_market_pricing.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Market pricing', 'section' => 'Catalog'],
                'storefront' => ['pdp.below-atc'],
            ],
            'admin' => [
                'label' => 'Market pricing',
                'section' => 'Catalog',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Market pricing settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'market-pricing:manage'],
                    ['key' => 'markets', 'title' => 'Markets', 'type' => 'table', 'endpoint' => 'admin/markets', 'permission' => 'market-pricing:manage'],
                    ['key' => 'prices', 'title' => 'Market prices', 'type' => 'table', 'endpoint' => 'admin/prices', 'permission' => 'market-pricing:manage'],
                    ['key' => 'status', 'title' => 'Market pricing status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'market-pricing:manage'],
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
        // No listeners: prices resolve per request from plugin tables.
    }

    public function shutdown(): void
    {
    }
}
