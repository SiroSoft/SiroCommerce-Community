<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Payment\Contracts\PaymentTransport;
use App\Modules\Payment\Contracts\PaymentTransportResponse;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Payment\Domain\PaymentProviderConfig;
use App\Modules\Payment\Infrastructure\MomoPaymentProvider;
use App\Modules\Shared\Domain\Money;
use Tests\TestCase;

/** MomoPaymentProvider — authorize initiation + webhook verification. */
final class MomoPaymentProviderTest extends TestCase
{
    private function provider(?PaymentTransport $transport = null, string $baseUrl = 'https://test-payment.momo.vn/v2/gateway/api/create'): MomoPaymentProvider
    {
        return new MomoPaymentProvider(
            new PaymentProviderConfig('momo', 'sandbox', $baseUrl, [
                'partner_code' => 'MOMO123',
                'access_key' => 'access-key',
                'secret_key' => 'secret-key',
            ]),
            $transport ?? new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0,"orderId":"pay-1","payUrl":"https://momo.vn/pay/abc"}')),
        );
    }

    private function operation(string $type = 'authorize'): PaymentOperation
    {
        return new PaymentOperation('op-1', 'pay-1', $type, new Money(100000, 'VND'), 'key-1');
    }

    public function testNonAuthorizeOperationsAreUnsupported(): void
    {
        foreach (['capture', 'refund', 'void'] as $type) {
            $result = $this->provider()->execute($this->operation($type), []);
            self::assertSame('failed', $result['state']);
            self::assertSame('provider.unsupported_operation', $result['error_code']);
            self::assertSame('MoMo supports payment initiation only', $result['error']);
        }
    }

    public function testAuthorizeHappyPathAndSignature(): void
    {
        $transport = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0,"orderId":"pay-1","payUrl":"https://momo.vn/pay/abc"}'));
        $result = $this->provider($transport)->execute($this->operation(), [
            'redirect_url' => 'https://shop.example.com/return',
            'ipn_url' => 'https://shop.example.com/ipn',
        ]);
        self::assertSame('pending', $result['status']);
        self::assertSame('unknown', $result['state']);
        self::assertSame('pay-1', $result['provider_ref']);
        self::assertSame('0', $result['provider_status']);
        self::assertSame('https://momo.vn/pay/abc', $result['redirect_url']);
        self::assertSame('https://test-payment.momo.vn/v2/gateway/api/create', $transport->lastUrl);

        // The request signature is HMAC-SHA256 over the sorted k=v fields.
        $body = json_decode((string) $transport->lastBody, true);
        self::assertIsArray($body);
        self::assertSame('MOMO123', $body['partnerCode']);
        self::assertSame('100000', $body['amount']);
        self::assertSame('captureWallet', $body['requestType']);
        $signature = (string) $body['signature'];
        unset($body['signature']);
        ksort($body);
        $parts = [];
        foreach ($body as $key => $value) {
            $parts[] = $key . '=' . $value;
        }
        self::assertSame(hash_hmac('sha256', implode('&', $parts), 'secret-key'), $signature);
    }

    public function testEndpointVariants(): void
    {
        $api = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0}'));
        $this->provider($api, 'https://test-payment.momo.vn/v2/gateway/api')->execute($this->operation(), []);
        self::assertSame('https://test-payment.momo.vn/v2/gateway/api/create', $api->lastUrl);

        $other = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0}'));
        $this->provider($other, 'https://test-payment.momo.vn')->execute($this->operation(), []);
        self::assertSame('https://test-payment.momo.vn/v2/gateway/api/create', $other->lastUrl);
    }

    public function testAuthorizeRedirectUrlFallbacks(): void
    {
        $deeplink = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0,"deeplink":"momo://pay/abc"}'));
        $result = $this->provider($deeplink)->execute($this->operation(), []);
        self::assertSame('momo://pay/abc', $result['redirect_url']);

        $qr = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":"0","qrCodeUrl":"https://momo.vn/qr/abc"}'));
        $result = $this->provider($qr)->execute($this->operation(), []);
        self::assertSame('pending', $result['status']);
        self::assertSame('https://momo.vn/qr/abc', $result['redirect_url']);

        $none = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0}'));
        $result = $this->provider($none)->execute($this->operation(), []);
        self::assertArrayNotHasKey('redirect_url', $result);
    }

    public function testAuthorizeRejection(): void
    {
        $rejected = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":1000,"message":"Insufficient balance"}'));
        $result = $this->provider($rejected)->execute($this->operation(), []);
        self::assertSame('failed', $result['state']);
        self::assertSame('provider.rejected', $result['error_code']);
        self::assertSame('Insufficient balance', $result['error']);

        $silent = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":1000}'));
        $result = $this->provider($silent)->execute($this->operation(), []);
        self::assertSame('MoMo rejected the payment request', $result['error']);
    }

    public function testAuthorizeTransportAndHttpFailures(): void
    {
        $throwing = new ScriptedPaymentTransport(null, true);
        $result = $this->provider($throwing)->execute($this->operation(), []);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.transport_error', $result['error_code']);

        $badRequest = new ScriptedPaymentTransport(new PaymentTransportResponse(400, 'bad request'));
        $result = $this->provider($badRequest)->execute($this->operation(), []);
        self::assertSame('failed', $result['state']);
        self::assertSame('provider.rejected', $result['error_code']);

        foreach ([408, 429, 500] as $status) {
            $retryable = new ScriptedPaymentTransport(new PaymentTransportResponse($status, ''));
            $result = $this->provider($retryable)->execute($this->operation(), []);
            self::assertSame('unknown', $result['state']);
            self::assertSame('provider.unknown', $result['error_code']);
        }
    }

    public function testAuthorizeInvalidResponses(): void
    {
        $notJson = new ScriptedPaymentTransport(new PaymentTransportResponse(200, 'not json'));
        $result = $this->provider($notJson)->execute($this->operation(), []);
        self::assertSame('unknown', $result['state']);
        self::assertSame('provider.invalid_response', $result['error_code']);

        $noCode = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"orderId":"pay-1"}'));
        $result = $this->provider($noCode)->execute($this->operation(), []);
        self::assertSame('provider.invalid_state', $result['error_code']);

        $weirdCode = new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":"abc"}'));
        $result = $this->provider($weirdCode)->execute($this->operation(), []);
        self::assertSame('provider.invalid_state', $result['error_code']);
    }

    public function testMissingCredentialThrows(): void
    {
        $provider = new MomoPaymentProvider(
            new PaymentProviderConfig('momo', 'sandbox', 'https://test-payment.momo.vn/v2/gateway/api/create', [
                'partner_code' => 'MOMO123', 'access_key' => 'access-key',
            ]),
            new ScriptedPaymentTransport(new PaymentTransportResponse(200, '{"resultCode":0}')),
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment provider is not configured: momo.secret_key');
        $provider->execute($this->operation(), []);
    }

    // ------------------------------------------------------------ webhooks

    /** @param array<string, string> $fields */
    private function sign(array $fields): string
    {
        ksort($fields);
        $parts = [];
        foreach ($fields as $key => $value) {
            $parts[] = $key . '=' . $value;
        }

        return hash_hmac('sha256', implode('&', $parts), 'secret-key');
    }

    public function testVerifyWebhookJsonBody(): void
    {
        $fields = ['partnerCode' => 'MOMO123', 'orderId' => 'pay-1', 'amount' => '100000', 'resultCode' => '0'];
        $body = json_encode($fields + ['signature' => $this->sign($fields)], JSON_THROW_ON_ERROR);
        self::assertTrue($this->provider()->verifyWebhook($body, []));
    }

    public function testVerifyWebhookSignatureFromHeader(): void
    {
        $fields = ['partnerCode' => 'MOMO123', 'orderId' => 'pay-1', 'resultCode' => '0'];
        $body = json_encode($fields, JSON_THROW_ON_ERROR);
        self::assertTrue($this->provider()->verifyWebhook($body, ['X-Momo-Signature' => $this->sign($fields)]));
        self::assertTrue($this->provider()->verifyWebhook($body, ['x-momo-signature' => $this->sign($fields)]));
    }

    public function testVerifyWebhookRejectsBadAndMissingSignatures(): void
    {
        $fields = ['partnerCode' => 'MOMO123', 'orderId' => 'pay-1'];
        $body = json_encode($fields + ['signature' => 'deadbeef'], JSON_THROW_ON_ERROR);
        self::assertFalse($this->provider()->verifyWebhook($body, []));

        $unsigned = json_encode($fields, JSON_THROW_ON_ERROR);
        self::assertFalse($this->provider()->verifyWebhook($unsigned, []));
        self::assertFalse($this->provider()->verifyWebhook($unsigned, ['X-Momo-Signature' => '']));
    }

    public function testVerifyWebhookFormEncodedBody(): void
    {
        $fields = ['partnerCode' => 'MOMO123', 'orderId' => 'pay-1', 'resultCode' => '0'];
        $body = http_build_query($fields + ['signature' => $this->sign($fields)]);
        self::assertTrue($this->provider()->verifyWebhook($body, []));
    }

    // ------------------------------------------------------------ gap top-up (clover-11)

    public function testAuthorizeInvalidUtf8ContextFailsEncoding(): void
    {
        // Non-UTF8 bytes in a context string make json_encode fail, so the
        // provider returns its invalid_request failure without calling out.
        $result = $this->provider()->execute($this->operation(), ['redirect_url' => "\xFF\xFE invalid"]);
        self::assertSame('failed', $result['state']);
        self::assertSame('provider.invalid_request', $result['error_code']);
        self::assertSame('Payment request could not be encoded', $result['error']);
    }
}

/** Scripted payment transport capturing the last request. */
final class ScriptedPaymentTransport implements PaymentTransport
{
    public ?string $lastUrl = null;
    public ?string $lastBody = null;

    public function __construct(private readonly ?PaymentTransportResponse $response, private readonly bool $throw = false)
    {
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $url, array $headers, string $body): PaymentTransportResponse
    {
        $this->lastUrl = $url;
        $this->lastBody = $body;
        if ($this->throw) {
            throw new \RuntimeException('connection refused');
        }

        return $this->response ?? new PaymentTransportResponse(500, '');
    }
}
