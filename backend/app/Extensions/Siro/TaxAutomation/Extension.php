<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TaxAutomation;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/EuVatEngine.php';
require_once __DIR__ . '/src/TaxAutomationTransport.php';
require_once __DIR__ . '/src/FakeTaxTransport.php';
require_once __DIR__ . '/src/TaxAutomationService.php';
require_once __DIR__ . '/src/TaxAutomationController.php';

/**
 * Tax automation: Avalara / TaxJar provider contract (fake transport) or
 * the built-in EU VAT/OSS rules engine over a merchant-configured rate
 * table, with OSS threshold tracking.
 *
 * Honest scope: no default legal rates are shipped (merchant must verify
 * and configure), no provider API has been live-verified, and VAT ID
 * validation is format-only. Core native tax rules still drive checkout.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/tax-automation';
    public const VERSION = '1.0.0';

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
            'capabilities' => ['tax-automation:read', 'tax-automation:manage'],
            'permissions' => ['tax-automation:manage'],
            'migrations' => ['migrations/20261206000005_create_ext_tax_automation.php'],
            'routes' => ['routes.php'],
            'config' => ['providers' => ['eu_vat', 'avalara', 'taxjar'], 'transport' => 'fake', 'live_verified' => false],
            'slots' => [
                'admin' => ['label' => 'Tax automation', 'section' => 'Commerce'],
            ],
            'admin' => [
                'label' => 'Tax automation',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Tax automation settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'tax-automation:manage'],
                    ['key' => 'rates', 'title' => 'Configured tax rates', 'type' => 'table', 'endpoint' => 'admin/rates', 'permission' => 'tax-automation:manage'],
                    ['key' => 'oss', 'title' => 'OSS threshold', 'type' => 'table', 'endpoint' => 'admin/oss', 'permission' => 'tax-automation:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return ['providers' => ['eu_vat', 'avalara', 'taxjar'], 'transport' => 'fake', 'live_verified' => false];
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
        // No listeners: calculation is request-driven through the API.
    }

    public function shutdown(): void
    {
    }
}
