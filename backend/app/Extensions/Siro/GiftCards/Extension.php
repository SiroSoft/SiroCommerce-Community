<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GiftCards;

use App\Contracts\ExtensionInterface;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Event;

require_once __DIR__ . '/src/GiftCardsService.php';
require_once __DIR__ . '/src/GiftCardsRateLimited.php';
require_once __DIR__ . '/src/GiftCardsController.php';

/**
 * Free Gift Card Purchase (siro/gift-cards).
 *
 * The buy half of the shipped gift-credit engine: a shopper picks a
 * denomination (variant), names a recipient on the PDP, pays normally,
 * and the recipient gets a bearer gift-credit code by email. Issue
 * happens on `payment.captured` ONLY — never on `order.placed` or the
 * unproven `order.paid` — exactly once per unit via the ledger
 * idempotency key `gift-issue:<order>:<line>:<unit>`. No second ledger:
 * balances live in core `gift_credits`.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/gift-cards';
    public const VERSION = '1.0.0';

    /** @var array<string, mixed> */
    private const CONFIG = [
        'enabled' => true,
        'min_amount_minor' => GiftCardsService::DEFAULT_MIN_AMOUNT_MINOR,
        'max_amount_minor' => GiftCardsService::DEFAULT_MAX_AMOUNT_MINOR,
        'max_units_per_line' => GiftCardsService::DEFAULT_MAX_UNITS_PER_LINE,
        'default_expiry_months' => GiftCardsService::DEFAULT_EXPIRY_MONTHS,
        'max_purchases_per_buyer_per_day' => GiftCardsService::DEFAULT_MAX_PURCHASES_PER_BUYER_PER_DAY,
        'max_purchases_per_session_per_hour' => GiftCardsService::DEFAULT_MAX_PURCHASES_PER_SESSION_PER_HOUR,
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
            'capabilities' => ['gift-cards:read', 'gift-cards:manage'],
            'permissions' => ['gift-cards:manage'],
            'migrations' => [
                'migrations/20261129000011_create_ext_gift_cards_settings_intents.php',
                'migrations/20261129000012_create_ext_gift_cards_orders_deliveries.php',
            ],
            'routes' => ['routes.php'],
            'slots' => [
                'admin' => [
                    'label' => 'Gift cards',
                    'section' => 'Commerce',
                ],
                // §5 adds the checkout summary slot to the §2.1 list.
                'storefront' => ['pdp.below-atc', 'cart', 'checkout', 'my-account', 'order-status'],
            ],
            'config' => self::CONFIG,
            'admin' => [
                'label' => 'Gift cards',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'gift-cards:manage'],
                    ['key' => 'cards', 'title' => 'Gift cards', 'type' => 'table', 'endpoint' => 'admin/cards', 'permission' => 'gift-cards:manage'],
                    ['key' => 'deliveries', 'title' => 'Deliveries', 'type' => 'table', 'endpoint' => 'admin/deliveries', 'permission' => 'gift-cards:manage'],
                    ['key' => 'settings', 'title' => 'Settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'gift-cards:manage'],
                ],
            ],
            'license' => [
                'required' => false,
                'sku' => 'siro-gift-cards',
                'features' => ['gift-cards'],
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
        // The mail bindings: the platform template exists, but the event
        // → template binding is the plugin's (null by default — a
        // platform test asserts that). Registering twice is a harmless
        // overwrite.
        MailTemplateRegistry::register(
            GiftCardsService::MAIL_EVENT_ISSUED,
            'gift_card_delivery',
            ['recipient_name', 'sender_name', 'code', 'amount_minor', 'currency', 'message', 'redeem_url', 'expires_at']
        );
        MailTemplateRegistry::register(
            GiftCardsService::MAIL_EVENT_RESENT,
            'gift_card_delivery',
            ['recipient_name', 'sender_name', 'code', 'amount_minor', 'currency', 'message', 'redeem_url', 'expires_at']
        );
        $service = new GiftCardsService();
        self::$eventHandles[] = ['event' => 'payment.captured', 'handle' => Event::on('payment.captured', static function (mixed $payload) use ($service): void {
            $service->onPaymentCaptured($payload);
        })];
        self::$eventHandles[] = ['event' => 'order.placed', 'handle' => Event::on('order.placed', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onOrderPlaced(Arr::row($payload));
        })];
        self::$eventHandles[] = ['event' => 'order.refunded', 'handle' => Event::on('order.refunded', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onOrderRefunded(Arr::row($payload));
        })];
        self::$eventHandles[] = ['event' => 'order.transitioned', 'handle' => Event::on('order.transitioned', static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onOrderTransitioned(Arr::row($payload));
        })];
        self::$eventHandles[] = ['event' => GiftCardsService::EVENT_DUE, 'handle' => Event::on(GiftCardsService::EVENT_DUE, static function (mixed $payload) use ($service): void {
            if (!is_array($payload)) return;
            $service->onDueTick(Arr::row($payload));
        })];
        // Seed the defaults settings row for the default scope so the
        // admin panel shows the defaults without a first save.
        try {
            $service->seedSettings(new CommerceScope('default', 'web', 'en', 'VND'));
        } catch (\Throwable) {
            // Settings seeding is best effort; reads fall back to defaults.
        }
        // Enable-time sweep (§9.1): a capture that fired while the
        // extension was disabled issues here. Idempotent via the §1.1
        // claim; a no-op when no pending_issue rows exist. Forced: the
        // lifecycle service boots before flipping the state row to
        // `enabled`, so the unforced sweep would never run here.
        try {
            $service->sweepPendingIssues(true);
        } catch (\Throwable) {
            // Best effort; the due tick retries the sweep.
        }
    }

    public function shutdown(): void
    {
        foreach (self::$eventHandles as $entry) {
            Event::off($entry['event'], $entry['handle']);
        }
        self::$eventHandles = [];
    }
}
