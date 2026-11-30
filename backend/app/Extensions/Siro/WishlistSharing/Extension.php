<?php

declare(strict_types=1);

namespace App\Extensions\Siro\WishlistSharing;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/WishlistSharingService.php';
require_once __DIR__ . '/src/WishlistSharingController.php';

/**
 * Free wishlist sharing: one revocable public link per signed-in owner's
 * wishlist (gift-registry loop). Package code lives under src/ (namespace
 * App\Extensions\Siro\WishlistSharing) per EXTENSION_ECOSYSTEM_SPEC; no
 * core files are required or edited.
 *
 * Item truth stays in core `wishlists` (read through WishlistService);
 * this plugin owns only the share layer (`ext_wishlist_sharing_settings`
 * + `ext_wishlist_sharing_shares`, migrations 20261129000031–32). No
 * mail is sent by this plugin — the owner shares by copying a link
 * (SPEC §7, "share by email" excluded from v1).
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/wishlist-sharing';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool|null> */
    private const CONFIG = [
        'enabled' => true,
        'default_visibility' => 'private',
        'default_expiry_days' => null,
        'message_max_length' => 280,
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
            'capabilities' => ['wishlist-sharing:read', 'wishlist-sharing:manage'],
            'permissions' => ['wishlist-sharing:manage'],
            'migrations' => [
                'migrations/20261129000031_create_ext_wishlist_sharing_settings.php',
                'migrations/20261129000032_create_ext_wishlist_sharing_shares.php',
            ],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Wishlist sharing',
                    'section' => 'Growth',
                ],
                'storefront' => ['my-account', 'footer'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Wishlist sharing',
                'section' => 'Growth',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'wishlist-sharing:manage'],
                    ['key' => 'shares', 'title' => 'Shared wishlists', 'type' => 'table', 'endpoint' => 'admin/shares', 'permission' => 'wishlist-sharing:manage'],
                    ['key' => 'settings', 'title' => 'Settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'wishlist-sharing:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-wishlist-sharing', 'features' => ['wishlist-sharing']],
        ];
    }

    /** @return array<string, int|string|bool|null> */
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
