<?php

declare(strict_types=1);

namespace App\Extensions\Siro\DeliverySlots;

use App\Contracts\ExtensionInterface;
use App\Modules\Shared\Hooks\HookBus;
use App\Modules\Shared\Hooks\HookDecision;
use App\Modules\Shared\Hooks\HookHandler;
use App\Modules\Shared\Hooks\HookName;
use App\Modules\Shipping\Application\ShippingFeeAdjusterRegistry;
use App\Modules\Shipping\Contracts\ShippingFeeAdjuster;
use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Event;

require_once __DIR__ . '/src/DeliverySlotsService.php';
require_once __DIR__ . '/src/DeliverySlotsController.php';

/**
 * Free Siro extension: delivery time slots.
 *
 * Merchants define weekday delivery windows with per-slot capacity, a
 * lead-time cutoff, blackout dates and an optional slot fee. At
 * checkout the shopper picks a date + window; the pick is held against
 * the cart (atomic capacity claim, expiring hold), converted to a
 * booking on `order.placed`, and released when the order is cancelled
 * or fails. The optional fee rides the core shipping-fee adjuster
 * registry, so it lands in the quote snapshot the order is charged
 * from — the backend stays the source of truth for money.
 */
final class Extension implements ExtensionInterface, ShippingFeeAdjuster
{
    public const EXTENSION_ID = 'siro/delivery-slots';
    public const VERSION = '1.0.0';

    /** @var array<string, int|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_cutoff_hours' => 2,
        'default_booking_window_days' => 7,
        'default_hold_minutes' => 30,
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
            'capabilities' => ['delivery-slots:read', 'delivery-slots:manage'],
            'permissions' => ['delivery-slots:manage'],
            'migrations' => ['migrations/20261206220001_create_ext_delivery_slots.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Delivery slots', 'section' => 'Commerce'],
                'storefront' => ['checkout'],
            ],
            'admin' => [
                'label' => 'Delivery slots',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Delivery slot settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'delivery-slots:manage'],
                    ['key' => 'windows', 'title' => 'Delivery windows', 'type' => 'table', 'endpoint' => 'admin/windows', 'permission' => 'delivery-slots:manage'],
                    ['key' => 'blackouts', 'title' => 'Blackout dates', 'type' => 'table', 'endpoint' => 'admin/blackouts', 'permission' => 'delivery-slots:manage'],
                    ['key' => 'bookings', 'title' => 'Slot bookings', 'type' => 'table', 'endpoint' => 'admin/bookings', 'permission' => 'delivery-slots:manage'],
                    ['key' => 'status', 'title' => 'Delivery slots status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'delivery-slots:manage'],
                ],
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
        ShippingFeeAdjusterRegistry::register(self::EXTENSION_ID, $this);
        $service = new DeliverySlotsService();
        self::$eventHandles[] = ['event' => 'order.placed', 'handle' => Event::on('order.placed', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) {
                return;
            }
            $service->onOrderPlaced(Arr::row($payload));
        })];
        self::$eventHandles[] = ['event' => 'order.transitioned', 'handle' => Event::on('order.transitioned', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) {
                return;
            }
            $service->onOrderTransitioned(Arr::row($payload));
        })];
        // `require_slot` is a hard requirement, enforced at place time
        // through the veto-capable checkout hook (preorder pattern).
        // HookBus has no unregister API, so the service itself gates on
        // the lifecycle state when the plugin is disabled.
        HookBus::shared()->register(HookName::CheckoutBeforePlace, new class implements HookHandler {
            public function id(): string
            {
                return 'delivery-slots.checkout-before-place';
            }

            public function priority(): int
            {
                return 100;
            }

            /** @param array<string, mixed> $payload */
            public function handle(string $hook, array &$payload): HookDecision
            {
                return (new DeliverySlotsService())->beforePlace($payload);
            }
        });
    }

    public function shutdown(): void
    {
        ShippingFeeAdjusterRegistry::unregister(self::EXTENSION_ID);
        foreach (self::$eventHandles as $entry) {
            Event::off($entry['event'], $entry['handle']);
        }
        self::$eventHandles = [];
    }

    /**
     * Optional slot fee for the cart being quoted. The scope carries
     * `cart_id` (core passes it through the shipping scope); without a
     * held slot for that cart the fee is 0. Currency must match the
     * quote currency — a mismatched fee is never silently converted.
     *
     * @param array<string, mixed> $scope
     */
    public function fee(array $scope, int $subtotalMinor, string $method): int
    {
        $cartId = Arr::str($scope, 'cart_id');
        if ($cartId === '') {
            return 0;
        }
        $currency = strtoupper(Arr::str($scope, 'currency', 'VND'));
        $commerceScope = new CommerceScope(
            Arr::str($scope, 'store_id', CommerceScope::DEFAULT_STORE_ID),
            Arr::str($scope, 'channel_id', CommerceScope::DEFAULT_CHANNEL_ID),
            Arr::str($scope, 'locale', 'en'),
            $currency !== '' ? $currency : 'VND'
        );
        return (new DeliverySlotsService())->heldFeeForCart(
            $cartId,
            $currency !== '' ? $currency : 'VND',
            $commerceScope
        );
    }
}
