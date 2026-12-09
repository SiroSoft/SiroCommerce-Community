<?php

declare(strict_types=1);

namespace App\Extensions\Siro\DigitalDownloads;

use App\Contracts\ExtensionInterface;
use Siro\Core\Event;

require_once __DIR__ . '/src/DigitalDownloadsService.php';
require_once __DIR__ . '/src/DigitalDownloadsController.php';

/**
 * Free Siro extension: sell downloadable files (ebooks, software,
 * media) with per-buyer entitlements. Entitlements are granted by an
 * admin or automatically on `payment.captured` — the only proven
 * paid-order hook core emits (GiftCards precedent; `order.paid` is not
 * emitted by core checkout). Downloads run through HMAC-signed,
 * expiring, count-limited tokens; private files stream from storage
 * without exposing their path, external https files redirect only
 * after every check passes.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/digital-downloads';
    public const VERSION = '1.0.0';

    /** @var array<string, int|bool> */
    private const CONFIG = [
        'default_download_limit' => DigitalDownloadsService::DEFAULT_DOWNLOAD_LIMIT,
        'default_expiry_days' => DigitalDownloadsService::DEFAULT_EXPIRY_DAYS,
        'token_ttl_days' => DigitalDownloadsService::TOKEN_TTL_DAYS,
        'auto_grant_on_payment_captured' => true,
    ];

    /** @var list<array{event: string, handle: int}> Handles of the registered Event listeners. */
    private static array $eventHandles = [];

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
            'capabilities' => ['digital-downloads:read', 'digital-downloads:manage'],
            'permissions' => ['digital-downloads:manage'],
            'migrations' => ['migrations/20261206000003_create_ext_digital_downloads_tables.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Digital downloads', 'section' => 'Commerce'],
                'storefront' => ['my-account'],
            ],
            'admin' => [
                'label' => 'Digital downloads',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Downloads overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'digital-downloads:manage'],
                    ['key' => 'assets', 'title' => 'Downloadable assets', 'type' => 'table', 'endpoint' => 'admin/assets', 'permission' => 'digital-downloads:manage'],
                    ['key' => 'entitlements', 'title' => 'Entitlements', 'type' => 'table', 'endpoint' => 'admin/entitlements', 'permission' => 'digital-downloads:manage'],
                ],
            ],
            'license' => [
                'required' => false,
                'sku' => 'siro-digital-downloads',
                'features' => ['digital-downloads'],
            ],
        ];
    }

    /** @return array<string, int|bool> */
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
        $this->shutdown();
        $service = new DigitalDownloadsService();
        self::$eventHandles[] = ['event' => 'payment.captured', 'handle' => Event::on('payment.captured', static function (mixed $payload) use ($service): void {
            $service->onPaymentCaptured($payload);
        })];
    }

    public function shutdown(): void
    {
        foreach (self::$eventHandles as $entry) {
            Event::off($entry['event'], $entry['handle']);
        }
        self::$eventHandles = [];
    }
}
