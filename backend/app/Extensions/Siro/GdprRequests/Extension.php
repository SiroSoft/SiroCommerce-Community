<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GdprRequests;

use App\Contracts\ExtensionInterface;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Event;

require_once __DIR__ . '/src/DuplicateRequestException.php';
require_once __DIR__ . '/src/GdprRequestsService.php';
require_once __DIR__ . '/src/GdprRequestsController.php';

/**
 * Free GDPR Data Requests (siro/gdpr-requests).
 *
 * The request workflow + admin review + extended entity coverage around
 * core's synchronous privacy primitives (CustomerPrivacyService). Binds
 * the four `gdpr-requests.*` mail events in boot() — the platform
 * deliberately leaves these bindings to the plugin (null by default) —
 * and consumes the `gdpr-requests.due` scheduler tick for SLA expiry,
 * auto-close, export-file deletion and retention purge.
 *
 * Free-only by design (SPEC §2.2): compliance must not be paywalled —
 * there is no Pro package, no SKU-gated behaviour, no requires_extensions.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/gdpr-requests';
    public const VERSION = '1.0.0';

    /** @var array<string, mixed> */
    private const CONFIG = [
        'sla_days' => GdprRequestsService::DEFAULT_SLA_DAYS,
        'verify_expiry_days' => GdprRequestsService::DEFAULT_VERIFY_EXPIRY_DAYS,
        'export_download_days' => GdprRequestsService::DEFAULT_EXPORT_DOWNLOAD_DAYS,
        'request_retention_months' => GdprRequestsService::DEFAULT_REQUEST_RETENTION_MONTHS,
        'enabled' => true,
    ];

    /** @var list<int> Handles of the registered Event listeners. */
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
            'capabilities' => ['gdpr-requests:read', 'gdpr-requests:manage'],
            'permissions' => ['gdpr-requests:manage'],
            'migrations' => [
                'migrations/20261129000021_create_ext_gdpr_requests.php',
                'migrations/20261129000022_create_ext_gdpr_settings.php',
            ],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'GDPR requests',
                    'section' => 'Commerce',
                ],
                'storefront' => ['my-account', 'footer'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'GDPR requests',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'gdpr-requests:manage'],
                    ['key' => 'queue', 'title' => 'Request queue', 'type' => 'table', 'endpoint' => 'admin/requests', 'permission' => 'gdpr-requests:manage'],
                    ['key' => 'settings', 'title' => 'Settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'gdpr-requests:manage'],
                ],
            ],
            'license' => [
                'required' => false,
                'sku' => 'siro-gdpr-requests',
                'features' => ['gdpr-requests'],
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
        $this->shutdown();
        // The mail bindings: the platform templates exist, but the event →
        // template binding is the plugin's (null by default — a platform
        // test asserts that). Registering twice is a harmless overwrite.
        MailTemplateRegistry::register(
            GdprRequestsService::EVENT_RECEIVED,
            'gdpr_request_received',
            ['customer_name', 'request_type', 'request_id', 'due_date', 'manage_url']
        );
        MailTemplateRegistry::register(
            GdprRequestsService::EVENT_VERIFY,
            'gdpr_identity_verify',
            ['customer_name', 'verify_url', 'expires_at']
        );
        MailTemplateRegistry::register(
            GdprRequestsService::EVENT_EXPORT_READY,
            'gdpr_export_ready',
            ['customer_name', 'download_url', 'expires_at', 'request_id']
        );
        MailTemplateRegistry::register(
            GdprRequestsService::EVENT_CLOSED,
            'gdpr_request_closed',
            ['customer_name', 'request_type', 'outcome', 'reason', 'request_id']
        );
        $service = new GdprRequestsService();
        self::$eventHandles[] = Event::on(GdprRequestsService::EVENT_DUE, static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onDueTick(Arr::row($payload));
        });
        // Seed the defaults settings row for the default scope so the admin
        // panel shows sla 30 / verify 7 / download 7 / retention 24 without
        // a first save.
        try {
            $service->seedSettings(new CommerceScope('default', 'web', 'en', 'VND'));
        } catch (\Throwable) {
            // Settings seeding is best effort; reads fall back to defaults.
        }
    }

    public function shutdown(): void
    {
        foreach (self::$eventHandles as $handle) {
            Event::off(GdprRequestsService::EVENT_DUE, $handle);
        }
        self::$eventHandles = [];
    }
}
