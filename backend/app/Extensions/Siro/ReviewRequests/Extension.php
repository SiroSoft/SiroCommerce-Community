<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ReviewRequests;

use App\Contracts\ExtensionInterface;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Shared\Hooks\HookBus;
use App\Modules\Shared\Hooks\HookDecision;
use App\Modules\Shared\Hooks\HookHandler;
use App\Modules\Shared\Hooks\HookName;
use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Event;

require_once __DIR__ . '/src/ReviewRequestsService.php';
require_once __DIR__ . '/src/ReviewRequestsController.php';

/**
 * Free Post-Purchase Review Requests (siro/review-requests).
 *
 * Dual trigger (SPEC §1.1): `fulfillment.delivered` (primary) and the
 * `order.delivered` typed hook (secondary, priority 100+, never rejects).
 * Binds `review-requests.due` → `review_request` in boot() — the platform
 * deliberately leaves this binding to the plugin (it is null by default).
 * Also cancels pending rows on `review.submitted` so a fast reviewer is
 * never asked after submitting.
 *
 * No Pro code lives here: multi-step sequences, coupon-for-review and
 * reporting are in siro/review-requests-pro.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/review-requests';
    public const VERSION = '1.0.0';

    /** @var array<string, mixed> */
    private const CONFIG = [
        'delay_days' => ReviewRequestsService::DEFAULT_DELAY_DAYS,
        'enabled' => true,
    ];

    /** @var list<int> Handles of the registered Event listeners. */
    private static array $eventHandles = [];

    private static ?HookHandler $hookHandler = null;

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
            'capabilities' => ['review-requests:read', 'review-requests:manage'],
            'permissions' => ['review-requests:manage'],
            'migrations' => [
                'migrations/20261127000101_create_ext_review_requests_settings.php',
                'migrations/20261127000102_create_ext_review_requests_queue.php',
            ],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Review requests',
                    'section' => 'Growth',
                ],
                'storefront' => [],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Review requests',
                'section' => 'Growth',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'review-requests:manage'],
                    ['key' => 'requests', 'title' => 'Review requests', 'type' => 'table', 'endpoint' => 'admin/requests', 'permission' => 'review-requests:manage'],
                ],
            ],
            'license' => [
                'required' => false,
                'sku' => 'siro-review-requests',
                'features' => ['review-requests'],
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
        // The mail binding: the platform template exists, but the event →
        // template binding is the plugin's (null by default — a platform
        // test asserts that). Registering twice is a harmless overwrite.
        MailTemplateRegistry::register(
            ReviewRequestsService::MAIL_EVENT,
            'review_request',
            ['customer_name', 'product_name', 'review_url', 'coupon_note']
        );
        $service = new ReviewRequestsService();
        self::$eventHandles[] = Event::on('fulfillment.delivered', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onFulfillmentDelivered(Arr::row($payload));
        });
        self::$eventHandles[] = Event::on(ReviewRequestsService::EVENT_DUE, static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onDueTick(Arr::row($payload));
        });
        self::$eventHandles[] = Event::on('review.submitted', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onReviewSubmitted(Arr::row($payload));
        });
        self::$hookHandler = new class implements HookHandler {
            public function id(): string { return 'review-requests.order-delivered'; }
            public function priority(): int { return 100; }
            /** @param array<string, mixed> $payload */
            public function handle(string $hook, array &$payload): HookDecision
            {
                // HookBus has no unregister API, so shutdown() cannot remove
                // this handler: the handler itself gates on the lifecycle
                // state (a missing row means the extension was booted
                // directly, e.g. in a test — treat as enabled). Dedupe in
                // the service makes a duplicate registration harmless.
                if (!Extension::isHookEnabled()) return HookDecision::continue();
                (new ReviewRequestsService())->onOrderDelivered($payload);
                // Never reject: this is a notify hook (post-commit); a
                // reject would be swallowed + logged anyway, and must never
                // block a delivery transition.
                return HookDecision::continue();
            }
        };
        HookBus::shared()->register(HookName::OrderDelivered, self::$hookHandler);
        // Seed the defaults settings row for the default scope so the admin
        // panel shows delay 7 / enabled without a first save.
        try {
            $service->seedSettings(new CommerceScope('default', 'web', 'en', 'VND'));
        } catch (\Throwable) {
            // Settings seeding is best effort; reads fall back to defaults.
        }
    }

    public function shutdown(): void
    {
        foreach (self::$eventHandles as $handle) {
            Event::off('fulfillment.delivered', $handle);
            Event::off(ReviewRequestsService::EVENT_DUE, $handle);
            Event::off('review.submitted', $handle);
        }
        self::$eventHandles = [];
        self::$hookHandler = null;
        // HookBus has no unregister-by-handler API, so the `order.delivered`
        // handler stays registered after shutdown; it gates on the lifecycle
        // state via isHookEnabled() (see boot()) and is a no-op while the
        // extension is disabled. A HookBus unregister is a platform
        // follow-up, not a lane change.
    }

    /**
     * Whether the `order.delivered` hook handler may enqueue. Read-only on
     * the core `extensions` row: enabled (or unmanaged) → yes; any other
     * lifecycle state → no.
     */
    public static function isHookEnabled(): bool
    {
        try {
            $row = \App\Models\Extension::find(self::EXTENSION_ID);
            if ($row === null) return true;
            return ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }
}
