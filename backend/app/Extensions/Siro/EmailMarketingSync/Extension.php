<?php

declare(strict_types=1);

namespace App\Extensions\Siro\EmailMarketingSync;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/EmailMarketingSyncService.php';
require_once __DIR__ . '/src/EmailMarketingSyncController.php';

/**
 * Free Siro extension: subscriber/event sync to Klaviyo or Mailchimp.
 * Complements core marketing automation and Email Capture: only
 * marketing-consented subscribers and their events are mirrored.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/email-marketing-sync';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_provider' => 'klaviyo',
        'default_double_opt_in' => true,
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
            'capabilities' => ['email-marketing-sync:read', 'email-marketing-sync:manage'],
            'permissions' => ['email-marketing-sync:manage'],
            'migrations' => ['migrations/20261206000102_create_ext_email_marketing_sync.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Email marketing sync', 'section' => 'Growth'],
                'storefront' => [],
            ],
            'admin' => [
                'label' => 'Email marketing sync',
                'section' => 'Growth',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Email marketing settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'email-marketing-sync:manage'],
                    ['key' => 'status', 'title' => 'Sync status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'email-marketing-sync:manage'],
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
        // No listeners: sync runs from admin/storefront actions per request.
    }

    public function shutdown(): void
    {
    }
}
