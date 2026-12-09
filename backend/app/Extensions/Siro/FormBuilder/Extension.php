<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FormBuilder;

use App\Contracts\ExtensionInterface;

require_once __DIR__ . '/src/FormBuilderRateLimitException.php';
require_once __DIR__ . '/src/FormBuilderService.php';
require_once __DIR__ . '/src/FormBuilderController.php';

/**
 * Free Siro extension: Form Builder. Merchants define forms with typed
 * fields and multilingual labels, publish them to the storefront at
 * /forms/<slug> (plus a footer embed linking published forms), and read
 * submissions in an admin inbox with status workflow and CSV export.
 * Spam is guarded by a honeypot field and a per-IP hourly rate limit.
 * Notification email is sent only when the form sets a notify address
 * and the core mailer is configured; the outcome is recorded honestly.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/form-builder';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_rate_limit_per_hour' => 10,
        'honeypot_field' => '_hp',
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
            'capabilities' => ['form-builder:read', 'form-builder:manage'],
            'permissions' => ['form-builder:manage'],
            'migrations' => ['migrations/20261206230001_create_ext_form_builder.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Form builder', 'section' => 'Storefront'],
                'storefront' => ['footer'],
            ],
            'admin' => [
                'label' => 'Form builder',
                'section' => 'Storefront',
                'panels' => [
                    ['key' => 'forms', 'title' => 'Forms', 'type' => 'table', 'endpoint' => 'admin/forms', 'permission' => 'form-builder:manage'],
                    ['key' => 'submissions', 'title' => 'Submissions', 'type' => 'table', 'endpoint' => 'admin/submissions', 'permission' => 'form-builder:manage'],
                    ['key' => 'status', 'title' => 'Form builder status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'form-builder:manage'],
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
        // No listeners: forms and submissions resolve per request.
    }

    public function shutdown(): void
    {
    }
}
