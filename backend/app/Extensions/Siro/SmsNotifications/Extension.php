<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SmsNotifications;

use App\Contracts\ExtensionInterface;
use App\Support\Arr;
use Siro\Core\Event;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/SmsTemplates.php';
require_once __DIR__ . '/src/SmsNotificationsService.php';
require_once __DIR__ . '/src/SmsNotificationsController.php';

/**
 * Free Siro extension: SMS notifications for order events + OTP.
 *
 * Listens to core commerce events (order.placed, payment.captured,
 * fulfillment.shipped/delivered, order.transitioned, order.refunded)
 * and texts opted-in customers through the merchant's Twilio/Vonage
 * account — or the deterministic fake/sandbox provider, which records
 * messages locally without any network call. Live providers are NOT
 * live-verified; merchant keys are required for real delivery.
 */
final class Extension implements ExtensionInterface
{
    public const EXTENSION_ID = 'siro/sms-notifications';
    public const VERSION = '1.0.0';

    /** @var array<string, int|string|bool> */
    private const CONFIG = [
        'default_enabled' => false,
        'default_provider' => 'fake',
        'default_otp_enabled' => false,
        'default_rate_limit_per_hour' => 10,
        'default_daily_cap' => 1000,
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
            'capabilities' => ['sms-notifications:read', 'sms-notifications:manage'],
            'permissions' => ['sms-notifications:manage'],
            'migrations' => ['migrations/20261207150001_create_ext_sms_notifications.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'SMS notifications', 'section' => 'Commerce'],
                'storefront' => ['checkout', 'my-account'],
            ],
            'admin' => [
                'label' => 'SMS notifications',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'SMS settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'sms-notifications:manage'],
                    ['key' => 'messages', 'title' => 'SMS delivery log', 'type' => 'table', 'endpoint' => 'admin/messages', 'permission' => 'sms-notifications:manage'],
                    ['key' => 'status', 'title' => 'SMS status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'sms-notifications:manage'],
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
        $this->shutdown();
        $service = new SmsNotificationsService();
        $listeners = [
            'order.placed' => 'onOrderPlaced',
            'payment.captured' => 'onPaymentCaptured',
            'fulfillment.shipped' => 'onFulfillmentShipped',
            'fulfillment.delivered' => 'onFulfillmentDelivered',
            'order.transitioned' => 'onOrderTransitioned',
            'order.refunded' => 'onOrderRefunded',
        ];
        foreach ($listeners as $event => $method) {
            self::$eventHandles[] = [
                'event' => $event,
                'handle' => Event::on($event, static function (mixed $payload) use ($service, $method): void {
                    if (!is_array($payload)) {
                        return;
                    }
                    $service->{$method}(Arr::row($payload));
                }),
            ];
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
