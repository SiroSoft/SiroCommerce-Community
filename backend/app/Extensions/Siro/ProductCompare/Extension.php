<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ProductCompare;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/ProductCompareService.php';
require_once __DIR__ . '/src/ProductCompareController.php';

/**
 * Free store/channel scoped Product Compare settings.
 * Package code lives under src/ (namespace App\Extensions\Siro\ProductCompare)
 * per EXTENSION_ECOSYSTEM_SPEC; no core files are required or edited.
 *
 * Settings persist in one scoped row of `ext_compare_settings`
 * (migration 20261129000003, the number the batch-3 spec-freeze reserved
 * for this plugin — verified by filename against origin/main before writing:
 * the only 20261129* migration in backend/ is the core
 * 20261129000001_add_auto_update_to_extensions.php). Manifest `config`
 * carries the defaults only: no code in the repo seeds manifest config into
 * `configuration_values`, so a table is required for admin settings to
 * persist across requests.
 *
 * The plugin stores no shopper compare list server-side: the list lives
 * only in each shopper's browser localStorage (key
 * `sirocommerce:product-compare`, cap from `max_items`, no TTL) and is
 * rendered by the storefront footer-slot tray + modal, which rehydrate
 * product attributes from the public product API when the modal opens.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/product-compare';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => true,
        'default_max_items' => 4,
        'default_highlight_differences' => true,
        'default_show_on_cards' => true,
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
            'capabilities' => ['product-compare:read', 'product-compare:manage'],
            'permissions' => ['product-compare:manage'],
            'migrations' => ['migrations/20261129000003_create_ext_compare_settings.php'],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Product Compare',
                    'section' => 'Commerce',
                ],
                'storefront' => ['footer', 'product-card.actions', 'pdp.below-atc'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Product Compare',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/stats', 'permission' => 'product-compare:manage'],
                    ['key' => 'settings', 'title' => 'Compare settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'product-compare:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-product-compare', 'features' => ['product-compare']],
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
