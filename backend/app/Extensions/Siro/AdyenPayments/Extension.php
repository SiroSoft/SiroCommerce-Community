<?php

declare(strict_types=1);

namespace App\Extensions\Siro\AdyenPayments;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Modules\Payment\Contracts\PaymentCapabilities;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\Ids;

require_once __DIR__ . '/src/AdyenService.php';
require_once __DIR__ . '/src/AdyenController.php';

/**
 * Adyen Payments. Registers the `adyen` core gateway; authorize creates
 * a hosted-checkout session and returns the Adyen redirect URL.
 * Sandbox mode is a deterministic fake transport; live mode needs
 * merchant credentials and is not live-verified (see README).
 */
final class Extension implements ExtensionInterface, PaymentProvider, PaymentGatewayInterface, PaymentCapabilities
{
    public const EXTENSION_ID = 'siro/adyen-payments';
    public const VERSION = '1.0.0';

    /** @var array<string, string|bool> */
    private const CONFIG = [
        'default_mode' => 'sandbox',
        'gateway' => 'adyen',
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
            'capabilities' => ['payment.provider', 'adyen:read', 'adyen:manage'],
            'permissions' => ['adyen:manage'],
            'migrations' => [
                'migrations/20261208150001_create_ext_adyen_payments.php',
                'migrations/20261208170001_create_ext_adyen_modifications.php',
            ],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Adyen Payments', 'section' => 'Commerce'],
                'storefront' => ['checkout'],
            ],
            'admin' => [
                'label' => 'Adyen Payments',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Adyen settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'adyen:manage'],
                    ['key' => 'sessions', 'title' => 'Adyen sessions', 'type' => 'table', 'endpoint' => 'admin/sessions', 'permission' => 'adyen:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-adyen-payments', 'features' => ['payments', 'adyen']],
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
        return ['adyen' => $this];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(PaymentOperation $operation, array $context): array
    {
        $service = new AdyenService();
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
                default => ['state' => 'failed', 'provider' => 'adyen', 'error' => 'Unsupported Adyen operation: ' . $operation->type],
            };
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => 'adyen', 'error' => $exception->getMessage()];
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
            new Money(max(0, Arr::int($order, 'grand_total_minor')), Arr::str($order, 'currency', 'EUR')),
            Arr::str($order, 'idempotency_key', 'adyen-' . Ids::new()),
        );
        return $this->execute($operation, ['order_id' => Arr::str($order, 'id')]);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function capture(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new AdyenService())->capture($paymentId);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        unset($ctx);
        return (new AdyenService())->refund($paymentId, $amountMinor);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function cancel(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new AdyenService())->cancel($paymentId);
    }

    /** @param array<string, string> $headers */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return (new AdyenService())->verifyWebhook($rawBody, $headers);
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
