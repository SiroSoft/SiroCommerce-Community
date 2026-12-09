<?php

declare(strict_types=1);

namespace App\Extensions\Siro\WalletCheckout;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Modules\Payment\Contracts\PaymentCapabilities;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\Ids;

require_once __DIR__ . '/src/WalletCheckoutService.php';
require_once __DIR__ . '/src/WalletCheckoutController.php';

/**
 * Free Apple Pay / Google Pay via Stripe PaymentIntents. Complements
 * siro/stripe-checkout (hosted Checkout redirects) with the wallet
 * payment-request flow; registers the wallet_stripe core gateway.
 * Sandbox mode is a deterministic fake transport; live mode needs a
 * Stripe merchant account plus Apple Pay domain verification and is not
 * live-verified (see README).
 */
final class Extension implements ExtensionInterface, PaymentProvider, PaymentGatewayInterface, PaymentCapabilities
{
    public const EXTENSION_ID = 'siro/wallet-checkout';
    public const VERSION = '1.0.0';

    /** @var array<string, string|bool> */
    private const CONFIG = [
        'default_mode' => 'sandbox',
        'provider' => 'stripe',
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
            'capabilities' => ['payment.provider', 'wallet-checkout:read', 'wallet-checkout:manage'],
            'permissions' => ['wallet-checkout:manage'],
            'migrations' => ['migrations/20261206131702_create_ext_wallet_checkout.php'],
            'routes' => ['routes.php'],
            'config' => self::CONFIG,
            'slots' => [
                'admin' => ['label' => 'Wallet Checkout (Apple Pay / Google Pay)', 'section' => 'Commerce'],
                'storefront' => ['checkout'],
            ],
            'admin' => [
                'label' => 'Wallet Checkout (Apple Pay / Google Pay)',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Wallet checkout settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'wallet-checkout:manage'],
                    ['key' => 'sessions', 'title' => 'Wallet sessions', 'type' => 'table', 'endpoint' => 'admin/sessions', 'permission' => 'wallet-checkout:manage'],
                ],
            ],
            'license' => ['required' => false, 'sku' => 'siro-wallet-checkout', 'features' => ['payments', 'wallets']],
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
        return ['wallet_stripe' => $this];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(PaymentOperation $operation, array $context): array
    {
        $service = new WalletCheckoutService();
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
                default => ['state' => 'failed', 'provider' => 'wallet_stripe', 'error' => 'Unsupported wallet operation: ' . $operation->type],
            };
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => 'wallet_stripe', 'error' => $exception->getMessage()];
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
            new Money(max(0, Arr::int($order, 'grand_total_minor')), Arr::str($order, 'currency', 'USD')),
            Arr::str($order, 'idempotency_key', 'wallet-' . Ids::new()),
        );
        return $this->execute($operation, ['order_id' => Arr::str($order, 'id')]);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function capture(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new WalletCheckoutService())->capture($paymentId);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        unset($ctx);
        return (new WalletCheckoutService())->refund($paymentId, $amountMinor);
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    public function cancel(string $paymentId, array $ctx): array
    {
        unset($ctx);
        return (new WalletCheckoutService())->cancel($paymentId);
    }

    /** @param array<string, string> $headers */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return (new WalletCheckoutService())->verifyWebhook($rawBody, $headers);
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
