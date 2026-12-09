<?php

declare(strict_types=1);

namespace App\Extensions\Siro\RazorpayPayments;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Modules\Payment\Contracts\PaymentCapabilities;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\Ids;

require_once __DIR__ . '/src/RazorpayService.php';
require_once __DIR__ . '/src/RazorpayController.php';

/**
 * Razorpay Payments. Registers the `razorpay` core gateway; authorize
 * creates a Razorpay order and returns the Checkout.js contract.
 * Test mode is a deterministic fake transport; live mode needs merchant
 * keys and is not live-verified (see README).
 */
final class Extension implements ExtensionInterface, PaymentProvider, PaymentGatewayInterface, PaymentCapabilities
{
    public const EXTENSION_ID = 'siro/razorpay-payments';
    public const VERSION = '1.0.0';

    /** @var array<string, string|bool> */
    private const CONFIG = [
        'default_mode' => 'test',
        'gateway' => 'razorpay',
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
            'capabilities' => ['payment.provider', 'razorpay:read', 'razorpay:manage'],
            'permissions' => ['razorpay:manage'],
            'migrations' => ['migrations/20261208130001_create_ext_razorpay_payments.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Razorpay Payments', 'section' => 'Commerce'],
                'storefront' => ['checkout'],
            ],
            'admin' => [
                'label' => 'Razorpay Payments',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Razorpay settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'razorpay:manage'],
                    ['key' => 'orders', 'title' => 'Razorpay orders', 'type' => 'table', 'endpoint' => 'admin/orders', 'permission' => 'razorpay:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-razorpay-payments', 'features' => ['payments', 'razorpay']],
        ];
    }

    /** @return array<string, string|bool> */
    public function config(): array
    {
        return self::CONFIG;
    }

    /** @return array<string, PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return ['razorpay' => $this];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(PaymentOperation $operation, array $context): array
    {
        $service = new RazorpayService();
        try {
            return match ($operation->type) {
                'authorize' => $service->authorize(
                    Arr::str($context, 'order_id'),
                    $operation->paymentId,
                    $operation->amount->amountMinor,
                    $operation->amount->currency
                ),
                'capture' => $service->capture($operation->paymentId),
                'refund' => $service->refund($operation->paymentId, $operation->amount->amountMinor),
                'cancel', 'void' => $service->cancel($operation->paymentId),
                default => ['state' => 'failed', 'provider' => 'razorpay', 'error' => 'Unsupported Razorpay operation: ' . $operation->type],
            };
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => 'razorpay', 'error' => $exception->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function authorize(array $order, array $ctx): array
    {
        unset($ctx);
        $operation = new PaymentOperation(
            Ids::new(),
            Arr::str($order, 'payment_id', Ids::new()),
            'authorize',
            new Money(max(0, Arr::int($order, 'grand_total_minor')), Arr::str($order, 'currency', 'INR')),
            Arr::str($order, 'idempotency_key', 'razorpay-' . Ids::new()),
        );
        return $this->execute($operation, ['order_id' => Arr::str($order, 'id')]);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function capture(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new RazorpayService())->capture($paymentId);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        unset($ctx);
        return (new RazorpayService())->refund($paymentId, $amountMinor);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function cancel(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new RazorpayService())->cancel($paymentId);
    }

    /** @param array<string, string> $headers */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return (new RazorpayService())->verifyWebhook($rawBody, $headers);
    }

    /** @return array<int, string> */
    public function capabilities(): array
    {
        return ['authorize', 'capture', 'refund', 'cancel', 'webhook'];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return [];
    }

    public function boot(): void
    {
    }

    public function shutdown(): void
    {
    }
}
