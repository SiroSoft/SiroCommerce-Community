<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AnalyticsPixels;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/AnalyticsPixelsService.php';
require_once __DIR__ . '/src/AnalyticsPixelsController.php';

/**
 * Free Siro extension: store/channel scoped GA4, Meta, TikTok and Pinterest
 * pixel configuration. The storefront loader is consent-gated; this package
 * only stores the public pixel identifiers, never any secret or access token.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/analytics-pixels';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_consent_required' => true,
        'slot' => 'footer',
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
            'capabilities' => ['analytics-pixels:read', 'analytics-pixels:manage'],
            'permissions' => ['analytics-pixels:manage'],
            'migrations' => ['migrations/20261206000002_create_ext_analytics_pixels.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Analytics pixels', 'section' => 'Growth'],
                'storefront' => ['footer'],
            ],
            'admin' => [
                'label' => 'Analytics pixels',
                'section' => 'Growth',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Analytics pixel settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'analytics-pixels:manage'],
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
        // No listeners: the storefront reads its scoped row through public.
    }

    public function shutdown(): void
    {
    }
}
