<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ProductAuctions;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/ProductAuctionsService.php';
require_once __DIR__ . '/src/ProductAuctionsController.php';

/**
 * Free Siro extension: Product Auctions. Merchants auction a product or
 * one of its variants with a start price, optional reserve, fixed bid
 * increment, scheduled window and anti-sniping extension. Signed-in
 * shoppers bid from the product page or the auction page; bids are
 * serialized per auction so concurrent bids cannot both win. When an
 * auction ends the winner (reserve met) gets a real core order at the
 * winning price with a payment deadline; an unpaid win is offered to
 * the next bidder or relisted, per the merchant's settings.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/product-auctions';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_anti_sniping_minutes' => 5,
        'default_extension_minutes' => 5,
        'payment_window_hours' => 48,
        'expiry_action' => 'offer_next',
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
            'capabilities' => ['product-auctions:read', 'product-auctions:manage'],
            'permissions' => ['product-auctions:manage'],
            'migrations' => [
                'migrations/20261207090001_create_ext_product_auctions.php',
                'migrations/20261207090002_widen_auction_notification_params.php',
            ],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Product auctions', 'section' => 'Commerce'],
                'storefront' => ['pdp', 'footer', 'my-account'],
            ],
            'admin' => [
                'label' => 'Product auctions',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'auctions', 'title' => 'Auctions', 'type' => 'table', 'endpoint' => 'admin/auctions', 'permission' => 'product-auctions:manage'],
                    ['key' => 'settings', 'title' => 'Auction settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'product-auctions:manage'],
                    ['key' => 'status', 'title' => 'Product auctions status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'product-auctions:manage'],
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
        // No listeners: auctions settle lazily on read/bid and via the
        // admin settle action (documented in the README).
    }

    public function shutdown(): void
    {
    }
}
