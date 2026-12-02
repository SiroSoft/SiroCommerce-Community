<?php

declare(strict_types=1);

namespace App\Extensions\Siro\StripeCheckout;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Modules\Payment\Contracts\PaymentCapabilities;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Arr;
use App\Support\Ids;

require_once __DIR__ . '/src/StripeClient.php';
require_once __DIR__ . '/src/StripeCheckoutService.php';
require_once __DIR__ . '/src/StripeCheckoutController.php';

/** Free hosted Stripe Checkout payment provider. */
final class Extension implements ExtensionInterface, PaymentProvider, PaymentGatewayInterface, PaymentCapabilities
{
    public const EXTENSION_ID = 'siro/stripe-checkout';
    public const VERSION = '1.0.0';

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
            'capabilities' => ['payment.provider'],
            'permissions' => ['stripe-checkout:manage'],
            'migrations' => [],
            'routes' => ['routes.php'],
            'slots' => ['admin' => ['label' => 'Stripe Checkout', 'section' => 'Commerce'], 'storefront' => []],
            'config' => ['mode' => 'hosted_checkout', 'capture' => 'success_confirm'],
            'license' => ['required' => false, 'sku' => 'siro-stripe-checkout', 'features' => ['payments']],
        ];
    }

    /** @return array<string, string> */
    public function config(): array
    {
        return ['mode' => 'hosted_checkout', 'capture' => 'success_confirm'];
    }

    /** @return array<string, PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return ['stripe_checkout' => $this];
    }

    /** @return array<string, mixed> */
    public function execute(PaymentOperation $operation, array $context): array
    {
        if ($operation->type !== 'authorize') {
            return ['state' => 'failed', 'provider' => 'stripe_checkout', 'error' => 'Only checkout authorization is supported'];
        }
        try {
            return (new StripeCheckoutService())->authorize($operation, $context);
        } catch (\Throwable $exception) {
            return ['state' => 'failed', 'provider' => 'stripe_checkout', 'error' => $exception->getMessage()];
        }
    }

    public function authorize(array $order, array $ctx): array
    {
        $operation = new PaymentOperation(
            Ids::new(),
            Arr::str($order, 'payment_id', Ids::new()),
            'authorize',
            new Money(max(0, Arr::int($order, 'grand_total_minor')), Arr::str($order, 'currency', 'USD')),
            Arr::str($order, 'idempotency_key', 'stripe-checkout-' . Ids::new()),
        );

        return $this->execute($operation, ['order_id' => Arr::str($order, 'id')]);
    }

    public function capture(string $paymentId, array $ctx): array
    {
        unset($paymentId, $ctx);
        return ['state' => 'failed', 'provider' => 'stripe_checkout', 'error' => 'Capture is handled by the Stripe success callback'];
    }

    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        unset($paymentId, $amountMinor, $ctx);
        return ['state' => 'failed', 'provider' => 'stripe_checkout', 'error' => 'Refund is not implemented in the free plugin'];
    }

    public function cancel(string $paymentId, array $ctx): array
    {
        unset($paymentId, $ctx);
        return ['state' => 'failed', 'provider' => 'stripe_checkout', 'error' => 'Cancel is not implemented in the free plugin'];
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        unset($rawBody, $headers);
        return false;
    }

    /** @return array<int, string> */
    public function capabilities(): array
    {
        return ['authorize'];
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
