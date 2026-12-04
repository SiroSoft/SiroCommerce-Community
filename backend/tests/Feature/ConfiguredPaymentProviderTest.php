<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Payment\Contracts\PaymentTransport;
use App\Modules\Payment\Contracts\PaymentTransportResponse;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Payment\Domain\PaymentProviderConfig;
use App\Modules\Payment\Infrastructure\StripePaymentProvider;
use App\Modules\Shared\Domain\Money;
use Tests\TestCase;

/**
 * ConfiguredPaymentProvider (via StripePaymentProvider) — the shared
 * execute()/reconcile()/verifyWebhook() base used by Stripe, PayPal, Adyen,
 * Authorize.Net and Square.
 */
final class ConfiguredPaymentProviderTest extends TestCase
{
    private function provider(?PaymentTransport $transport = null, array $credentials = []): StripePaymentProvider
    {
        return new StripePaymentProvider(
            new PaymentProviderConfig('stripe', 'sandbox', 'https://api.stripe.com', array_merge([
                'secret_key' => 'sk_test',
                'webhook_secret' => 'whsec_test',
            ], $credentials)),
            $transport ?? new ConfiguredScriptedTransport(new PaymentTransportResponse(200, '{"state":"authorized"}')),
        );
    }

    private function operation(string $type = 'authorize', int $amountMinor = 1250, string $currency = 'USD'): PaymentOperation
    {
        return new PaymentOperation('op-1', 'pay-1', $type, new Money($amountMinor, $currency), 'key-1');
    }

    public function testCapabilities(): void
    {
        self::assertSame(['authorize', 'capture', 'refund', 'void', 'dispute'], $this->provider()->capabilities());
    }

    public function testExecuteHappyPath(): void
    {
        $transport = new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'state' => 'authorized', 'amount_minor' => 1250, 'currency' => 'USD',
            'provider_payment_id' => 'pi_1',
        ])));
        $result = $this->provider($transport)->execute($this->operation(), []);
        self::assertSame('authorized', $result['state']);
        self::assertSame('authorized', $result['provider_status']);
        self::assertSame('pi_1', $result['provider_ref']);
        self::assertSame('stripe', $result['provider']);
        self::assertSame('authorize', $result['operation']);
        self::assertSame('https://api.stripe.com/payments/authorize', $transport->lastUrl);
        self::assertSame('Bearer sk_test', $transport->lastHeaders['Authorization']);
    }

    public function testExecuteTransportThrowMapsToUnknown(): void
    {
        $timeout = $this->provider(new ConfiguredScriptedTransport(null, 'connection timed out'));
        $result = $timeout->execute($this->operation(), []);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.timeout', $result['error_code']);

        $refused = $this->provider(new ConfiguredScriptedTransport(null, 'connection refused'));
        self::assertSame('provider.transport_error', $refused->execute($this->operation(), [])['error_code']);
    }

    public function testExecuteHttpStatusMapping(): void
    {
        $retryable = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(429, '')));
        $result = $retryable->execute($this->operation(), []);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.unknown', $result['error_code']);

        $server = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(500, '')));
        self::assertSame('provider.unknown', $server->execute($this->operation(), [])['error_code']);

        $rejected = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(400, '')));
        $result = $rejected->execute($this->operation(), []);
        self::assertSame('failed', $result['state']);
        self::assertSame('provider.rejected', $result['error_code']);

        $auth = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(401, '')));
        self::assertSame('provider.authentication_failed', $auth->execute($this->operation(), [])['error_code']);
    }

    public function testExecuteInvalidJsonAndUnknownState(): void
    {
        $raw = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, 'not-json')));
        self::assertSame('provider.invalid_response', $raw->execute($this->operation(), [])['error_code']);

        $weird = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, '{"state":"weird"}')));
        self::assertSame('provider.invalid_state', $weird->execute($this->operation(), [])['error_code']);

        $empty = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, '{}')));
        self::assertSame('provider.invalid_state', $empty->execute($this->operation(), [])['error_code']);
    }

    public function testExecuteAmountAndCurrencyMismatch(): void
    {
        $amount = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'state' => 'authorized', 'amount_minor' => 999, 'currency' => 'USD',
        ]))));
        $result = $amount->execute($this->operation(), []);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.amount_mismatch', $result['error_code']);

        $currency = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'state' => 'authorized', 'amount_minor' => 1250, 'currency' => 'EUR',
        ]))));
        self::assertSame('provider.currency_mismatch', $currency->execute($this->operation(), [])['error_code']);
    }

    public function testExecuteNestedProviderState(): void
    {
        $nested = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'payment' => ['status' => 'captured'], 'amount_minor' => 1250, 'currency' => 'USD',
        ]))));
        $result = $nested->execute($this->operation(), []);
        self::assertSame('captured', $result['state']);
        self::assertSame('captured', $result['provider_status']);

        $deep = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'data' => ['transactionResponse' => ['status' => 'refunded']],
        ]))));
        self::assertSame('refunded', $deep->execute($this->operation(), [])['state']);
    }

    public function testVerifyWebhook(): void
    {
        $provider = $this->provider();
        self::assertFalse($provider->verifyWebhook('{"a":1}', []));
        self::assertFalse($provider->verifyWebhook('{"a":1}', ['X-Payment-Signature' => 'sha256=deadbeef']));
        $body = '{"event":"payment.succeeded"}';
        $good = 'sha256=' . hash_hmac('sha256', $body, 'whsec_test');
        self::assertTrue($provider->verifyWebhook($body, ['x-payment-signature' => $good]));
        self::assertTrue($provider->verifyWebhook($body, ['X-Payment-Signature' => hash_hmac('sha256', $body, 'whsec_test')]));
    }

    public function testReconcileMissingReference(): void
    {
        $result = $this->provider()->reconcile(['amount_minor' => 1250, 'currency' => 'USD']);
        self::assertSame('manual_review', $result['state']);
        self::assertSame('provider.reference_missing', $result['error_code']);
    }

    public function testReconcileHappyAndMismatches(): void
    {
        $transport = new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'state' => 'captured', 'amount_minor' => 1250, 'currency' => 'USD',
        ])));
        $result = $this->provider($transport)->reconcile(['provider_ref' => 'pi_1', 'amount_minor' => 1250, 'currency' => 'USD']);
        self::assertSame('captured', $result['state']);
        self::assertSame('captured', $result['provider_status']);
        self::assertArrayHasKey('reconciled_at', $result);
        self::assertSame('https://api.stripe.com/payments/pi_1', $transport->lastUrl);
        self::assertSame('Bearer sk_test', $transport->lastHeaders['Authorization']);

        $amount = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'state' => 'captured', 'amount_minor' => 1250, 'currency' => 'USD',
        ]))));
        $result = $amount->reconcile(['provider_ref' => 'pi_1', 'amount_minor' => 999, 'currency' => 'USD']);
        self::assertSame('mismatch', $result['state']);
        self::assertSame('provider.amount_mismatch', $result['error_code']);

        $currency = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, json_encode([
            'state' => 'captured', 'amount_minor' => 1250, 'currency' => 'USD',
        ]))));
        $result = $currency->reconcile(['provider_ref' => 'pi_1', 'amount_minor' => 1250, 'currency' => 'EUR']);
        self::assertSame('mismatch', $result['state']);
        self::assertSame('provider.currency_mismatch', $result['error_code']);
    }

    public function testReconcileTransportAndHttpFailures(): void
    {
        $throwing = $this->provider(new ConfiguredScriptedTransport(null, 'connection refused'));
        $result = $throwing->reconcile(['provider_ref' => 'pi_1']);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.transport_error', $result['error_code']);
        self::assertTrue((bool) $result['reconciliation_required']);

        $http = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(403, '')));
        $result = $http->reconcile(['provider_ref' => 'pi_1']);
        self::assertSame('provider.authentication_failed', $result['error_code']);

        $raw = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, 'not-json')));
        self::assertSame('provider.invalid_response', $raw->reconcile(['provider_ref' => 'pi_1'])['error_code']);

        $weird = $this->provider(new ConfiguredScriptedTransport(new PaymentTransportResponse(200, '{"state":"weird"}')));
        self::assertSame('provider.invalid_state', $weird->reconcile(['provider_ref' => 'pi_1'])['error_code']);
    }

    public function testReconcileWithoutCredentialsMapsThrowToTransportError(): void
    {
        // reconciliationCredential() throws inside the try, so the catch
        // maps it to a transport error rather than letting it bubble.
        $provider = $this->provider(null, ['secret_key' => '', 'webhook_secret' => 'whsec_test']);
        $result = $provider->reconcile(['provider_ref' => 'pi_1']);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.transport_error', $result['error_code']);
    }
}

final class ConfiguredScriptedTransport implements PaymentTransport
{
    public ?string $lastUrl = null;
    public ?string $lastBody = null;
    /** @var array<string, string> */
    public array $lastHeaders = [];

    public function __construct(private readonly ?PaymentTransportResponse $response, private readonly ?string $throwMessage = null)
    {
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers, string $body): PaymentTransportResponse
    {
        $this->lastUrl = $url;
        $this->lastBody = $body;
        $this->lastHeaders = $headers;
        if ($this->throwMessage !== null) {
            throw new \RuntimeException($this->throwMessage);
        }

        return $this->response ?? new PaymentTransportResponse(500, '');
    }
}
