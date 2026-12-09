<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ReturnsRma;

use App\Contracts\ExtensionInterface;
use App\Support\CommerceScope;

require_once __DIR__ . '/src/ReturnsRmaService.php';
require_once __DIR__ . '/src/ReturnsRmaController.php';

/**
 * Returns & RMA (siro/returns-rma).
 *
 * Guest-safe return/exchange requests tied to an order number + email
 * (verified against the scoped core order, GDPR guest-flow precedent),
 * an admin review queue and a requested -> approved/rejected ->
 * received -> refunded/closed state machine. Settings (enabled,
 * return window, instructions) are per store/channel.
 *
 * No mail bindings: the platform has no returns templates yet, so the
 * shopper tracks progress with the RMA code + email status lookup.
 * The refund itself stays with core/admin finance flows — this plugin
 * records the decision, it never moves money.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/returns-rma';
    public const VERSION = '1.0.0';

    /** @var array<string, mixed> */
    private const CONFIG = [
        'enabled' => true,
        'return_window_days' => ReturnsRmaService::DEFAULT_RETURN_WINDOW_DAYS,
        'instructions' => '',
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
            'capabilities' => ['returns-rma:read', 'returns-rma:manage'],
            'permissions' => ['returns-rma:manage'],
            'migrations' => ['migrations/20261206000001_create_ext_returns_rma.php'],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Returns & RMA',
                    'section' => 'Commerce',
                ],
                'storefront' => ['my-account', 'footer'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Returns & RMA',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'returns-rma:manage'],
                    ['key' => 'queue', 'title' => 'Return requests', 'type' => 'table', 'endpoint' => 'admin/requests', 'permission' => 'returns-rma:manage'],
                    ['key' => 'settings', 'title' => 'Settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'returns-rma:manage'],
                ],
            ],
            'license' => [
                'required' => false,
                'sku' => 'siro-returns-rma',
                'features' => ['returns-rma'],
            ],
        ];
    }

    /** @return array<string, mixed> */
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
        // Seed the defaults settings row for the default scope so the
        // admin panel shows enabled / 30 days without a first save.
        try {
            (new ReturnsRmaService())->seedSettings(new CommerceScope('default', 'web', 'en', 'VND'));
        } catch (\Throwable) {
            // Settings seeding is best effort; reads fall back to defaults.
        }
    }

    public function shutdown(): void
    {
    }
}
