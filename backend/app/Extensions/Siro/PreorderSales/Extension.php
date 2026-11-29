<?php

declare(strict_types=1);

namespace App\Extensions\Siro\PreorderSales;

use App\Contracts\ExtensionInterface;
use App\Modules\Shared\Hooks\HookBus;
use App\Modules\Shared\Hooks\HookDecision;
use App\Modules\Shared\Hooks\HookHandler;
use App\Modules\Shared\Hooks\HookName;
use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Event;

require_once __DIR__ . '/src/PreorderSalesService.php';
require_once __DIR__ . '/src/PreorderSalesController.php';

/**
 * Free Pre-order Sales (siro/preorder-sales).
 *
 * Preorder-only (backorder already ships in core): full-price purchase
 * of future stock with a merchant-stated expected date and a strict
 * FIFO allocation queue on restock. No Pro package in this batch
 * (deposits are blocked on G10; priority allocation waits until Free
 * FIFO is proven — SPEC §3.2).
 *
 * Wiring (SPEC §5): `checkout.before_place` validates intents at place
 * time (veto-capable); `order.placed` creates the queue claim;
 * `order.delivered` marks allocated rows fulfilled;
 * `catalog.product.saved` invalidates the per-request window cache.
 * No `inventory.before_reserve` handler (it cannot help — SPEC §2.1).
 * Mail goes through the four platform `preorder.*` templates (W0-5d);
 * the plugin never hardcodes template bodies.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/preorder-sales';
    public const VERSION = '1.0.0';

    /** @var array<string, mixed> */
    private const CONFIG = [
        'allow_mixed_cart' => true,
        'notify_on_date_change' => true,
    ];

    /** @var list<int> Handles of the registered Event listeners. */
    private static array $eventHandles = [];

    private static ?HookHandler $beforePlaceHandler = null;
    private static ?HookHandler $deliveredHandler = null;
    private static ?HookHandler $productSavedHandler = null;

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
            'capabilities' => ['preorder-sales:read', 'preorder-sales:manage'],
            'permissions' => ['preorder-sales:manage'],
            'migrations' => [
                'migrations/20261127000071_create_ext_preorder_windows.php',
                'migrations/20261127000072_create_ext_preorder_cart_intents.php',
                'migrations/20261127000073_create_ext_preorder_queue.php',
                'migrations/20261127000074_create_ext_preorder_date_history.php',
                'migrations/20261127000075_create_ext_preorder_allocation_log.php',
                'migrations/20261127000076_create_ext_preorder_settings.php',
            ],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Pre-order sales',
                    'section' => 'Commerce',
                ],
                'storefront' => ['pdp.below-atc', 'cart', 'my-account', 'order-status'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Pre-order sales',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Preorder overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'preorder-sales:manage'],
                    ['key' => 'queue', 'title' => 'Preorder queue', 'type' => 'table', 'endpoint' => 'admin/queue', 'permission' => 'preorder-sales:manage'],
                    ['key' => 'windows', 'title' => 'Preorder windows', 'type' => 'table', 'endpoint' => 'admin/windows', 'permission' => 'preorder-sales:manage'],
                    ['key' => 'date_history', 'title' => 'Date history', 'type' => 'table', 'endpoint' => 'admin/date-history', 'permission' => 'preorder-sales:manage'],
                    ['key' => 'allocation_log', 'title' => 'Allocation log', 'type' => 'table', 'endpoint' => 'admin/allocation-log', 'permission' => 'preorder-sales:manage'],
                ],
            ],
            'license' => [
                'required' => false,
                'sku' => 'siro-preorder-sales',
                'features' => ['preorder-sales'],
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
        $service = new PreorderSalesService();
        self::$eventHandles[] = Event::on('order.placed', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onOrderPlaced(Arr::row($payload));
        });
        self::$beforePlaceHandler = new class implements HookHandler {
            public function id(): string { return 'preorder-sales.checkout-before-place'; }
            public function priority(): int { return 100; }
            /** @param array<string, mixed> $payload */
            public function handle(string $hook, array &$payload): HookDecision
            {
                // HookBus has no unregister API, so shutdown() cannot
                // remove this handler: the service itself gates on the
                // lifecycle state (a missing row means the extension was
                // booted directly, e.g. in a test — treat as enabled).
                // A disabled plugin vetoes any intent still present (§8).
                return (new PreorderSalesService())->beforePlace($payload);
            }
        };
        HookBus::shared()->register(HookName::CheckoutBeforePlace, self::$beforePlaceHandler);
        self::$deliveredHandler = new class implements HookHandler {
            public function id(): string { return 'preorder-sales.order-delivered'; }
            public function priority(): int { return 100; }
            /** @param array<string, mixed> $payload */
            public function handle(string $hook, array &$payload): HookDecision
            {
                (new PreorderSalesService())->onOrderDelivered($payload);
                // Never reject: this is a notify hook (post-commit); a
                // reject would be swallowed + logged anyway, and must never
                // block a delivery transition.
                return HookDecision::continue();
            }
        };
        HookBus::shared()->register(HookName::OrderDelivered, self::$deliveredHandler);
        self::$productSavedHandler = new class implements HookHandler {
            public function id(): string { return 'preorder-sales.catalog-product-saved'; }
            public function priority(): int { return 100; }
            /** @param array<string, mixed> $payload */
            public function handle(string $hook, array &$payload): HookDecision
            {
                // The window cache is per-request; a saved product may
                // have flipped is_preorder / allow_backorder, so drop it.
                PreorderSalesService::clearWindowCache();
                return HookDecision::continue();
            }
        };
        HookBus::shared()->register(HookName::CatalogProductSaved, self::$productSavedHandler);
        // Seed the defaults settings row for the default scope so the
        // admin panel shows the defaults without a first save.
        try {
            $service->seedSettings(new CommerceScope('default', 'web', 'en', 'VND'));
        } catch (\Throwable) {
            // Settings seeding is best effort; reads fall back to defaults.
        }
    }

    public function shutdown(): void
    {
        foreach (self::$eventHandles as $handle) {
            Event::off('order.placed', $handle);
        }
        self::$eventHandles = [];
        self::$beforePlaceHandler = null;
        self::$deliveredHandler = null;
        self::$productSavedHandler = null;
        // HookBus has no unregister-by-handler API, so the hook handlers
        // stay registered after shutdown; they gate on the lifecycle state
        // via PreorderSalesService::isLifecycleEnabled() (see boot()) and
        // veto/no-op while the extension is disabled. A HookBus unregister
        // is a platform follow-up, not a lane change (C6 precedent).
    }
}
