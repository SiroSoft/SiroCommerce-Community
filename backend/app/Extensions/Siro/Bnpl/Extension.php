<?php

declare(strict_types=1);

namespace App\Extensions\Siro\Bnpl;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Modules\Payment\Contracts\PaymentCapabilities;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\Ids;

require_once __DIR__ . '/src/BnplService.php';
require_once __DIR__ . '/src/BnplController.php';

/**
 * Free BNPL payment providers (Klarna, Afterpay, Affirm). Registers one
 * core gateway per provider (bnpl_klarna, bnpl_afterpay, bnpl_affirm);
 * authorize creates a hosted session and returns the redirect URL.
 * Sandbox mode is a deterministic fake transport; live mode needs a
 * merchant contract and keys and is not live-verified (see README).
 */
final class Extension implements ExtensionInterface, PaymentProvider, PaymentGatewayInterface, PaymentCapabilities
{
    public const EXTENSION_ID = 'siro/bnpl';
    public const VERSION = '1.0.0';

    /** @var array<string, string|bool> */
    private const CONFIG = [
        'default_mode' => 'sandbox',
        'providers' => 'klarna,afterpay,affirm',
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
            'capabilities' => ['payment.provider', 'bnpl:read', 'bnpl:manage'],
            'permissions' => ['bnpl:manage'],
            'migrations' => ['migrations/20261206131701_create_ext_bnpl.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'BNPL (Klarna / Afterpay / Affirm)', 'section' => 'Commerce'],
                'storefront' => ['checkout', 'pdp.below-atc'],
            ],
            'admin' => [
                'label' => 'BNPL (Klarna / Afterpay / Affirm)',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'BNPL provider settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'bnpl:manage'],
                    ['key' => 'sessions', 'title' => 'BNPL sessions', 'type' => 'table', 'endpoint' => 'admin/sessions', 'permission' => 'bnpl:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-bnpl', 'features' => ['payments', 'bnpl']],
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
        return [
            'bnpl_klarna' => $this,
            'bnpl_afterpay' => $this,
            'bnpl_affirm' => $this,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(PaymentOperation $operation, array $context): array
    {
        $provider = BnplService::providerFromGateway(Arr::str($context, 'provider'));
        if ($provider === null) {
            return ['state' => 'failed', 'provider' => 'bnpl', 'error' => 'Unknown BNPL provider'];
        }
        $service = new BnplService();
        try {
            return match ($operation->type) {
                'authorize' => $service->authorize(
                    $provider,
                    Arr::str($context, 'order_id'),
                    $operation->paymentId,
                    $operation->amount->amountMinor,
                    $operation->amount->currency
                ),
                'capture' => $service->capture($operation->paymentId),
                'refund' => $service->refund($operation->paymentId, $operation->amount->amountMinor),
                'cancel', 'void' => $service->cancel($operation->paymentId),
                default => ['state' => 'failed', 'provider' => BnplService::gatewayId($provider), 'error' => 'Unsupported BNPL operation: ' . $operation->type],
            };
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => BnplService::gatewayId($provider), 'error' => $exception->getMessage()];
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
            Arr::str($order, 'idempotency_key', 'bnpl-' . Ids::new()),
        );
        return $this->execute($operation, [
            'order_id' => Arr::str($order, 'id'),
            'provider' => Arr::str($ctx, 'provider', 'bnpl_klarna'),
        ]);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function capture(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new BnplService())->capture($paymentId);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        unset($ctx);
        return (new BnplService())->refund($paymentId, $amountMinor);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function cancel(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new BnplService())->cancel($paymentId);
    }

    /** @param array<string, string> $headers */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return (new BnplService())->verifyWebhook($rawBody, $headers);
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
