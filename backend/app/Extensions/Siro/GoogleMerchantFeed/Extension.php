<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GoogleMerchantFeed;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/GoogleMerchantFeedService.php';
require_once __DIR__ . '/src/GoogleMerchantFeedController.php';

/**
 * Free Siro extension: Scheduled RSS/XML product feed for Google Merchant Center (free listings + Shopping) with GTIN/brand/category mapping, sale price, availability, multi-country/language targets and pre-submission diagnostics.
 * Shares the catalog feed pipeline in
 * App\Modules\Catalog\Application\ProductFeed with the other feed
 * channel; only the channel formatter and settings table are its own.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/google-merchant-feed';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'feed_format' => 'rss-xml',
        'api_v2' => 'not-implemented',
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
            'capabilities' => ['google-merchant-feed:read', 'google-merchant-feed:manage'],
            'permissions' => ['google-merchant-feed:manage'],
            'migrations' => ['migrations/20261208160001_create_ext_google_merchant_feed.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Google Merchant feed', 'section' => 'Growth'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Google Merchant feed',
                'section' => 'Growth',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Google Merchant feed settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'google-merchant-feed:manage'],
                    ['key' => 'diagnostics', 'title' => 'Google Merchant feed diagnostics', 'type' => 'table', 'endpoint' => 'admin/diagnostics', 'permission' => 'google-merchant-feed:manage'],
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
        // No listeners: the channel fetches feed.xml on its own schedule.
    }

    public function shutdown(): void
    {
    }
}
