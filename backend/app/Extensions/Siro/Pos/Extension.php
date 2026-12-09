<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Pos;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/PosService.php';
require_once __DIR__ . '/src/PosController.php';

/**
 * Free Siro extension: point of sale (in-store till) inside the admin.
 *
 * A POS sale creates a real core order through the core order and
 * inventory ports (stock is reserved then committed, so on-hand drops
 * exactly like a storefront checkout), records the tender as cash or
 * card, and stores the till transaction for receipts, history and
 * per-operator shift totals. Card is recorded only — this plugin never
 * processes, authorizes or stores card payments; the merchant runs the
 * card on their own terminal and records the result here.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/pos';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'enabled' => true,
        'max_discount_percent' => 100,
        'receipt_header' => '',
        'receipt_footer' => '',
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
            'capabilities' => ['pos:read', 'pos:manage'],
            'permissions' => ['pos:manage'],
            'migrations' => ['migrations/20261206210001_create_ext_pos.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Point of sale', 'section' => 'Commerce'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Point of sale',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'transactions', 'title' => 'POS transactions', 'type' => 'table', 'endpoint' => 'admin/transactions', 'permission' => 'pos:manage'],
                    ['key' => 'summary', 'title' => 'Shift summary (today)', 'type' => 'table', 'endpoint' => 'admin/summary', 'permission' => 'pos:manage'],
                    ['key' => 'barcodes', 'title' => 'Barcodes', 'type' => 'table', 'endpoint' => 'admin/barcodes', 'permission' => 'pos:manage'],
                    ['key' => 'settings', 'title' => 'POS settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'pos:manage'],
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
        // No listeners: sales are created synchronously by the till.
    }

    public function shutdown(): void
    {
    }
}
