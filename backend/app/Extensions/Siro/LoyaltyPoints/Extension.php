<?php

declare(strict_types=1);

namespace App\Extensions\Siro\LoyaltyPoints;

use App\Contracts\ExtensionInterface;
use Siro\Core\Event;

require_once __DIR__ . '/src/LoyaltyPointsService.php';
require_once __DIR__ . '/src/LoyaltyPointsController.php';

/**
 * Free Loyalty Points (siro/loyalty-points).
 *
 * Integration + UI over the core loyalty engine: automatic accrual on
 * settled orders (listener on `payment.captured` -> core `earn()`),
 * my-account balance/history, PDP earn line, cart/checkout burn via a
 * points coupon, and admin settings/overview. Owns no ledger, no balance,
 * no tiers — points live in core.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/loyalty-points';
    public const VERSION = '1.0.0';

    /** @var array<string, int> */
    private const CONFIG = [
        'points_value_minor' => LoyaltyPointsService::DEFAULT_POINTS_VALUE_MINOR,
        'min_burn_points' => LoyaltyPointsService::DEFAULT_MIN_BURN_POINTS,
        'max_burn_points_per_order' => LoyaltyPointsService::DEFAULT_MAX_BURN_POINTS_PER_ORDER,
        'burn_coupon_valid_days' => LoyaltyPointsService::DEFAULT_BURN_COUPON_VALID_DAYS,
        'auto_accrual_enabled' => 1,
        'burn_enabled' => 1,
    ];

    /** @var int|null Handle of the registered payment.captured listener. */
    private static ?int $captureHandle = null;

    /** @var int|null Handle of the registered order.placed listener. */
    private static ?int $placedHandle = null;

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
            'capabilities' => ['loyalty-points:read', 'loyalty-points:manage', 'coupon:create'],
            'permissions' => ['loyalty-points:manage', 'coupon:create'],
            'migrations' => [
                'migrations/20261127000001_create_ext_loyalty_settings.php',
                'migrations/20261127000002_create_ext_loyalty_redemptions.php',
            ],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Loyalty points',
                    'section' => 'Growth',
                ],
                'storefront' => ['my-account', 'pdp.below-atc', 'cart', 'checkout', 'order-status'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Loyalty points',
                'section' => 'Growth',
                'panels' => [
                    // Overview is owner-only at its route (auth:owner): the
                    // core ledger/account totals it shows are global — the
                    // core loyalty tables carry no store/channel column.
                    // The permission string stays loyalty-points:manage
                    // (manifest validation requires a declared permission;
                    // no owner-only capability exists in the system).
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'loyalty-points:manage'],
                    ['key' => 'redemptions', 'title' => 'Burn redemptions', 'type' => 'table', 'endpoint' => 'admin/redemptions', 'permission' => 'loyalty-points:manage'],
                    ['key' => 'settings', 'title' => 'Settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'loyalty-points:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, int> */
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
        // boot() can run on every request in long-lived runtimes: off-then-on
        // by handle keeps exactly one listener per event (Event::off with a
        // handle removes only this listener, never core listeners) and
        // survives Event::flush() in tests, which would strand a static
        // $booted flag (Abandoned Cart pattern).
        if (self::$captureHandle !== null) {
            Event::off('payment.captured', self::$captureHandle);
        }
        self::$captureHandle = Event::on('payment.captured', static function (mixed $payload): void {
            (new LoyaltyPointsService())->onPaymentCaptured($payload);
        });
        if (self::$placedHandle !== null) {
            Event::off('order.placed', self::$placedHandle);
        }
        self::$placedHandle = Event::on('order.placed', static function (mixed $payload): void {
            (new LoyaltyPointsService())->onOrderPlaced($payload);
        });
    }

    public function shutdown(): void
    {
        if (self::$captureHandle !== null) {
            Event::off('payment.captured', self::$captureHandle);
            self::$captureHandle = null;
        }
        if (self::$placedHandle !== null) {
            Event::off('order.placed', self::$placedHandle);
            self::$placedHandle = null;
        }
        // Disable/uninstall (§13): void open burn reservations and disable
        // their coupons, so no points coupon can be used while the consume
        // listener is off. Core points are untouched. Best-effort.
        try {
            (new LoyaltyPointsService())->voidAllReserved();
        } catch (\Throwable $exception) {
            error_log('[loyalty-points] shutdown void failed: ' . $exception->getMessage());
        }
    }
}
