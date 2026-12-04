<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Extension\ExtensionRegistry;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Contracts\PaymentTransport;
use App\Modules\Payment\Contracts\PaymentTransportResponse;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Payment\Infrastructure\PaymentProviderRegistry;
use App\Modules\Shared\Domain\Money;
use PHPUnit\Framework\TestCase;

/** PaymentProviderRegistry gap arms: extension gateway, verifyWebhook, reconcile. */
final class PaymentProviderRegistryGapTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_ENV', 'PAYMENT_MODE', 'STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
        }
        $_ENV['APP_ENV'] = 'local';
        $_ENV['PAYMENT_MODE'] = 'sandbox';
        $_ENV['STRIPE_SECRET_KEY'] = 'sk_test';
        $_ENV['STRIPE_WEBHOOK_SECRET'] = 'whsec_test';
        putenv('APP_ENV=local');
        putenv('PAYMENT_MODE=sandbox');
        putenv('STRIPE_SECRET_KEY=sk_test');
        putenv('STRIPE_WEBHOOK_SECRET=whsec_test');
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    private function registry(): PaymentProviderRegistry
    {
        return new PaymentProviderRegistry(new class implements PaymentTransport {
            public function request(string $method, string $url, array $headers, string $body): PaymentTransportResponse
            {
                return new PaymentTransportResponse(200, '{}');
            }
        });
    }

    private function injectExtensionGateway(PaymentProvider $gateway, string $id = 'stripe'): void
    {
        $property = new \ReflectionProperty(ExtensionRegistry::class, 'payments');
        $property->setAccessible(true);
        $property->setValue(null, [$id => $gateway]);
    }

    private function extensionOnlyGateway(): PaymentProvider
    {
        // Implements PaymentProvider but NOT PaymentReconciliationProvider,
        // which is the only way the registry's reconcile() throw arm fires:
        // every built-in provider implements the reconciliation contract.
        // It must also satisfy ExtensionRegistry::payment()'s
        // ?PaymentGatewayInterface return type.
        return new class implements PaymentProvider, \App\Contracts\PaymentGatewayInterface {
            /** @param array<string, mixed> $context @return array<string, mixed> */
            public function execute(PaymentOperation $operation, array $context): array { return ['state' => 'authorized']; }
            /** @param array<string, string> $headers */
            public function verifyWebhook(string $rawBody, array $headers): bool { return true; }
            /** @param array<string, mixed> $order @param array<string, mixed> $ctx @return array<string, mixed> */
            public function authorize(array $order, array $ctx): array { return ['state' => 'authorized']; }
            /** @param array<string, mixed> $ctx @return array<string, mixed> */
            public function capture(string $paymentId, array $ctx): array { return ['state' => 'captured']; }
            /** @param array<string, mixed> $ctx @return array<string, mixed> */
            public function refund(string $paymentId, int $amountMinor, array $ctx): array { return ['state' => 'refunded']; }
            /** @param array<string, mixed> $ctx @return array<string, mixed> */
            public function cancel(string $paymentId, array $ctx): array { return ['state' => 'voided']; }
        };
    }

    public function testExtensionRegisteredGatewayIsUsed(): void
    {
        $gateway = $this->extensionOnlyGateway();
        $this->injectExtensionGateway($gateway);
        self::assertSame($gateway, $this->registry()->provider('stripe'));
    }

    public function testReconcileThrowsForNonReconciliationProvider(): void
    {
        $this->injectExtensionGateway($this->extensionOnlyGateway());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment provider cannot reconcile');
        $this->registry()->reconcile(['provider' => 'stripe']);
    }

    public function testVerifyWebhookDelegatesToProvider(): void
    {
        $registry = $this->registry();
        $raw = '{"type":"payment.captured"}';
        $signature = hash_hmac('sha256', $raw, 'whsec_test');
        self::assertTrue($registry->verifyWebhook($raw, ['x-payment-provider' => 'stripe', 'x-payment-signature' => $signature]));
        self::assertFalse($registry->verifyWebhook($raw, ['x-payment-provider' => 'stripe', 'x-payment-signature' => 'deadbeef']));
    }

    public function testVerifyWebhookWithoutProviderHeaderReturnsFalse(): void
    {
        $raw = '{"type":"payment.captured"}';
        self::assertFalse($this->registry()->verifyWebhook($raw, ['x-payment-signature' => hash_hmac('sha256', $raw, 'whsec_test')]));
    }

    public function testReconcileDelegatesForStripe(): void
    {
        $result = $this->registry()->reconcile(['provider' => 'stripe']);
        self::assertSame('manual_review', $result['state']);
        self::assertSame('provider.reference_missing', $result['error_code']);
    }

    public function testReconcileDefaultsToCod(): void
    {
        $result = $this->registry()->reconcile([]);
        self::assertSame('unknown', $result['state']);
    }

    public function testExecuteDelegatesToCodByDefault(): void
    {
        $result = $this->registry()->execute(
            new PaymentOperation('op-1', 'pay-1', 'authorize', new Money(100, 'VND'), 'k-1'),
            [],
        );
        self::assertSame('authorized', $result['state']);
    }
}
