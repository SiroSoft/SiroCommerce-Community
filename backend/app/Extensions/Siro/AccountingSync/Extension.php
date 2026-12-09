<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AccountingSync;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/AccountingSyncService.php';
require_once __DIR__ . '/src/AccountingSyncController.php';

/**
 * Free Siro extension: QuickBooks Online / Xero accounting sync for
 * customers, order invoices and refund credit notes. Sandbox mode uses a
 * deterministic fake transport; live mode speaks the provider HTTP
 * contract but is NOT live-verified (needs a merchant accounting account
 * plus an OAuth app per provider — see README).
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/accounting-sync';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_provider' => 'quickbooks',
        'default_mode' => 'sandbox',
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
            'capabilities' => ['accounting-sync:read', 'accounting-sync:manage'],
            'permissions' => ['accounting-sync:manage'],
            'migrations' => ['migrations/20261206180001_create_ext_accounting_sync.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Accounting sync', 'section' => 'Finance'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Accounting sync',
                'section' => 'Finance',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Accounting settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'accounting-sync:manage'],
                    ['key' => 'status', 'title' => 'Sync status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'accounting-sync:manage'],
                    ['key' => 'records', 'title' => 'Synced records', 'type' => 'table', 'endpoint' => 'admin/records', 'permission' => 'accounting-sync:manage'],
                    ['key' => 'log', 'title' => 'Sync log', 'type' => 'table', 'endpoint' => 'admin/log', 'permission' => 'accounting-sync:manage'],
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
        // No listeners: sync runs from admin actions (batch / single / retry).
    }

    public function shutdown(): void
    {
    }
}
