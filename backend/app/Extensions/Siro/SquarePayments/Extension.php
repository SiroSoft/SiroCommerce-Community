<?php

declare(strict_types=1);

namespace App\Extensions\Siro\SquarePayments;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Modules\Payment\Contracts\PaymentCapabilities;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\Ids;

require_once __DIR__ . '/src/SquarePaymentsService.php';
require_once __DIR__ . '/src/SquarePaymentsController.php';

/**
 * Square Payments payment provider (gateway id `square`, overriding the
 * env-configured core Square provider while enabled). Per store/channel
 * credentials, guest-safe card payment creation, capture/void/refund and
 * signed webhooks. Sandbox mode is a deterministic fake transport;
 * production mode needs a Square merchant account and keys and is not
 * live-verified (see README).
 */
final class Extension implements ExtensionInterface, PaymentProvider, PaymentGatewayInterface, PaymentCapabilities
{
    public const EXTENSION_ID = 'siro/square-payments';
    public const VERSION = '1.0.0';

    /** @var array<string, string|bool> */
    private const CONFIG = [
        'default_mode' => 'sandbox',
        'gateway' => 'square',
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
            'capabilities' => ['payment.provider', 'square-payments:read', 'square-payments:manage'],
            'permissions' => ['square-payments:manage'],
            'migrations' => ['migrations/20261208124501_create_ext_square_payments.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Square Payments', 'section' => 'Commerce'],
                'storefront' => ['checkout'],
            ],
            'admin' => [
                'label' => 'Square Payments',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Square settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'square-payments:manage'],
                    ['key' => 'payments', 'title' => 'Square payments', 'type' => 'table', 'endpoint' => 'admin/payments', 'permission' => 'square-payments:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-square-payments', 'features' => ['payments', 'square']],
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
        return [SquarePaymentsService::GATEWAY => $this];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(PaymentOperation $operation, array $context): array
    {
        $service = new SquarePaymentsService();
        try {
            return match ($operation->type) {
                'authorize' => $service->authorize(
                    Arr::str($context, 'order_id'),
                    $operation->paymentId,
                    $operation->amount->amountMinor,
                    $operation->amount->currency,
                    Arr::str($context, 'source_id'),
                    Arr::str($context, 'country')
                ),
                'capture' => $service->capture($operation->paymentId),
                'refund' => $service->refund($operation->paymentId, $operation->amount->amountMinor),
                'cancel', 'void' => $service->void($operation->paymentId),
                default => ['state' => 'failed', 'provider' => SquarePaymentsService::GATEWAY, 'error' => 'Unsupported Square operation: ' . $operation->type],
            };
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => SquarePaymentsService::GATEWAY, 'error' => $exception->getMessage()];
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function authorize(array $order, array $ctx): array
    {
        $operation = new PaymentOperation(
            Ids::new(),
            Arr::str($order, 'payment_id', Ids::new()),
            'authorize',
            new Money(max(0, Arr::int($order, 'grand_total_minor')), Arr::str($order, 'currency', 'USD')),
            Arr::str($order, 'idempotency_key', 'square-' . Ids::new()),
        );
        return $this->execute($operation, [
            'order_id' => Arr::str($order, 'id'),
            'source_id' => Arr::str($ctx, 'source_id'),
            'country' => Arr::str($ctx, 'country'),
        ]);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function capture(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new SquarePaymentsService())->capture($paymentId);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        unset($ctx);
        return (new SquarePaymentsService())->refund($paymentId, $amountMinor);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function cancel(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new SquarePaymentsService())->void($paymentId);
    }

    /** @param array<string, string> $headers */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return (new SquarePaymentsService())->verifyWebhook($rawBody, $headers);
    }

    /** @return array<int, string> */
    public function capabilities(): array
    {
        return ['authorize', 'capture', 'refund', 'cancel', 'void', 'webhook'];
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
