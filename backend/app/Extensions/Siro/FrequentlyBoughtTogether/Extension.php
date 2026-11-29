<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FrequentlyBoughtTogether;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/FrequentlyBoughtTogetherService.php';
require_once __DIR__ . '/src/FrequentlyBoughtTogetherController.php';

/**
 * Free store/channel scoped Frequently Bought Together control plane.
 * Package code lives under src/ (namespace App\Extensions\Siro\FrequentlyBoughtTogether)
 * per EXTENSION_ECOSYSTEM_SPEC; no core files are required or edited.
 *
 * The plugin owns NO affinity data: co-purchase pairs live in the core
 * affinity tables (hourly `smart:aggregate` rollup) and are consumed
 * read-only via `GET /api/products/{variantId}/affinities`. Settings persist
 * in one scoped row of `ext_fbt_settings` (migration 20261127000011, the
 * number the batch-2 coordinator assigned to this plugin at spec-freeze).
 * Manifest `config` carries the defaults only: no code in the repo seeds
 * manifest config into `configuration_values`, so a table is required for
 * admin settings to persist across requests (batch-1 PLAN §3.2 D1).
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/frequently-bought-together';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_pdp_enabled' => true,
        'default_cart_enabled' => true,
        'default_max_items' => 4,
        'default_cart_fallback' => 'hide',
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
            'capabilities' => ['fbt:read', 'fbt:manage'],
            'permissions' => ['fbt:manage'],
            'migrations' => ['migrations/20261127000011_create_ext_fbt_settings.php'],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Frequently Bought Together',
                    'section' => 'Commerce',
                ],
                'storefront' => ['cart'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Frequently Bought Together',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/stats', 'permission' => 'fbt:manage'],
                    ['key' => 'settings', 'title' => 'Block settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'fbt:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-frequently-bought-together', 'features' => ['frequently-bought-together']],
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
