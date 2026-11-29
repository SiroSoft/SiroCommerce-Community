<?php

declare(strict_types=1);

namespace App\Extensions\Siro\RecentlyViewed;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/RecentlyViewedService.php';
require_once __DIR__ . '/src/RecentlyViewedController.php';

/**
 * Free store/channel scoped Recently Viewed strip for the footer slot.
 * Package code lives under src/ (namespace App\Extensions\Siro\RecentlyViewed)
 * per EXTENSION_ECOSYSTEM_SPEC; no core files are required or edited.
 *
 * Settings persist in one scoped row of `ext_recently_viewed_settings`
 * (migration 20261127000021, the number the batch-2 spec-freeze reserved
 * for this plugin). Manifest `config` carries the defaults only: no code
 * in the repo seeds manifest config into `configuration_values`, so a
 * table is required for admin settings to persist across requests.
 *
 * The plugin stores no shopper history: history lives only in each
 * shopper's browser localStorage (core key
 * `sirocommerce:recently-viewed-products`, 30-day TTL, cap 8) and is
 * rendered by the storefront footer strip, which reads it through core's
 * `readRecentlyViewedProducts()` helper.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/recently-viewed';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_active' => false,
        'default_max_items' => 8,
        'default_placement_scope' => 'non_product',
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
            'capabilities' => ['recently-viewed:read', 'recently-viewed:manage'],
            'permissions' => ['recently-viewed:manage'],
            'migrations' => ['migrations/20261127000021_create_ext_recently_viewed_settings.php'],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Recently Viewed Products',
                    'section' => 'Commerce',
                ],
                'storefront' => ['footer'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Recently Viewed Products',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/stats', 'permission' => 'recently-viewed:manage'],
                    ['key' => 'settings', 'title' => 'Strip settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'recently-viewed:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-recently-viewed', 'features' => ['recently-viewed']],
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
    }

    public function shutdown(): void
    {
    }
}
