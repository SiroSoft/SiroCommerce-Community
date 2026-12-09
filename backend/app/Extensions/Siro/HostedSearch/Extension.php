<?php

declare(strict_types=1);

namespace App\Extensions\Siro\HostedSearch;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/HostedSearchService.php';
require_once __DIR__ . '/src/HostedSearchController.php';

/**
 * Free Siro extension: hosted catalog search via Algolia or Typesense.
 * Complements core Meilisearch/native search; the public search contract
 * falls back to native SQL search whenever the provider is off or down.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/hosted-search';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_provider' => 'algolia',
        'slot' => 'header',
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
            'capabilities' => ['hosted-search:read', 'hosted-search:manage'],
            'permissions' => ['hosted-search:manage'],
            'migrations' => ['migrations/20261206000101_create_ext_hosted_search.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Hosted search', 'section' => 'Growth'],
                'storefront' => ['header'],
            ],
            'admin' => [
                'label' => 'Hosted search',
                'section' => 'Growth',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Hosted search settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'hosted-search:manage'],
                    ['key' => 'status', 'title' => 'Index sync status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'hosted-search:manage'],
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
        // No listeners: sync runs from admin actions; search reads settings per request.
    }

    public function shutdown(): void
    {
    }
}
