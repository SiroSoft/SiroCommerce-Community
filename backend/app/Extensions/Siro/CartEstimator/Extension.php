<?php

declare(strict_types=1);

namespace App\Extensions\Siro\CartEstimator;

use App\Contracts\ExtensionInterface;
use App\Support\CommerceScope;

require_once __DIR__ . '/src/CartEstimatorService.php';
require_once __DIR__ . '/src/CartEstimatorController.php';

/**
 * Free store/channel scoped Cart Estimator control plane.
 * Package code lives under src/ (namespace App\Extensions\Siro\CartEstimator)
 * per EXTENSION_ECOSYSTEM_SPEC; no core files are required or edited.
 *
 * The plugin owns NO shopper data and NO pricing data: estimates are
 * computed client-side against core's shipping-estimate endpoint
 * (POST /api/storefront/shipping-estimate) and cart-quote endpoint
 * (GET /api/carts/{id}/quote). Settings persist in one scoped row of
 * `ext_cart_estimator_settings` (migration 20261129000041, the number the
 * batch-3 spec reserved for this plugin at spec-freeze, filename-verified
 * free on the day-series). Manifest `config` carries the defaults only: no
 * code in the repo seeds manifest config into `configuration_values`, so a
 * table is required for admin settings to persist across requests
 * (batch-1 PLAN §3.2 D1).
 *
 * ESTIMATE-ONLY: the coupon half of the original C4 is CUT (G14 — no
 * cart-level coupon persistence / no slot→flow state bridge). This package
 * contains no coupon field, preview, storage, or application, and never
 * sends a `coupon` parameter to the quote endpoint.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/cart-estimator';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'enabled' => true,
        'default_country' => 'VN',
        'cache_ttl_seconds' => 300,
        'show_tax_line' => true,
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
            'capabilities' => ['cart-estimator:read', 'cart-estimator:manage'],
            'permissions' => ['cart-estimator:manage'],
            'migrations' => ['migrations/20261129000041_create_ext_cart_estimator_settings.php'],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Cart estimator',
                    'section' => 'Commerce',
                ],
                'storefront' => ['cart'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Cart estimator',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Estimator settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'cart-estimator:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-cart-estimator', 'features' => ['cart-estimator']],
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
        // Seed the defaults settings row for the default scope so the admin
        // panel shows the defaults without a first save (spec §9; Preorder
        // Sales precedent — same best-effort shape).
        try {
            (new CartEstimatorService())->seedSettings(new CommerceScope('default', 'web', 'en', 'VND'));
        } catch (\Throwable) {
            // Settings seeding is best effort; reads fall back to defaults.
        }
    }

    public function shutdown(): void
    {
    }
}
