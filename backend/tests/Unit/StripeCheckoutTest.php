<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Extensions\Siro\StripeCheckout\Extension as StripeCheckoutExtension;
use App\Extensions\Siro\StripeCheckout\StripeCheckoutController;
use App\Extensions\Siro\StripeCheckout\StripeCheckoutService;
use App\Extensions\Siro\StripeCheckout\StripeClient;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Shared\Domain\Money;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\HttpResponse;
use Siro\Core\Request;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Lane B — StripeCheckout extension (was 0% covered on baseline):
 * StripeClient (mocked transport only, never live Stripe), the service
 * authorize/confirm paths, the Extension manifest + gateway surface,
 * and the public confirm controller.
 */
final class StripeCheckoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The extension src/ files are not PSR-4 autoloadable (they live
        // under src/ and are require_once'd by Extension.php/routes.php).
        $base = dirname(__DIR__, 2) . '/app/Extensions/Siro/StripeCheckout/src/';
        require_once $base . 'StripeClient.php';
        require_once $base . 'StripeCheckoutService.php';
        require_once $base . 'StripeCheckoutController.php';
        $_ENV['STRIPE_SECRET_KEY'] = 'sk_test_unit';
        $_ENV['PAYMENT_STRIPE_SECRET_KEY'] = '';
        $_ENV['STRIPE_API_BASE_URL'] = 'https://api.stripe.test';
        putenv('STRIPE_SECRET_KEY=sk_test_unit');
        putenv('PAYMENT_STRIPE_SECRET_KEY=');
        putenv('STRIPE_API_BASE_URL=https://api.stripe.test');
    }

    protected function tearDown(): void
    {
        unset($_ENV['STRIPE_SECRET_KEY'], $_ENV['PAYMENT_STRIPE_SECRET_KEY'], $_ENV['STRIPE_API_BASE_URL'], $_ENV['STOREFRONT_PUBLIC_URL'], $_ENV['PAYMENT_HTTP_TIMEOUT']);
        putenv('STRIPE_SECRET_KEY');
        putenv('PAYMENT_STRIPE_SECRET_KEY');
        putenv('STRIPE_API_BASE_URL');
        putenv('STOREFRONT_PUBLIC_URL');
        putenv('PAYMENT_HTTP_TIMEOUT');
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    /** @param array<string, mixed> $body */
    private function okResponse(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, json_encode($body, JSON_THROW_ON_ERROR), '');
    }

    private function clearStripeKeys(): void
    {
        unset($_ENV['STRIPE_SECRET_KEY'], $_ENV['PAYMENT_STRIPE_SECRET_KEY']);
        putenv('STRIPE_SECRET_KEY');
        putenv('PAYMENT_STRIPE_SECRET_KEY');
    }

    private function operation(int $amountMinor = 250000, string $currency = 'VND'): PaymentOperation
    {
        return new PaymentOperation(Ids::new(), 'pay-' . Ids::new(), 'authorize', new Money($amountMinor, $currency), 'idem-' . Ids::new());
    }

    /** @return array{status: int, json: mixed} */
    private function sendResponse(\Siro\Core\Response $response): array
    {
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function seedPayment(string $paymentId, string $orderId, int $amountMinor, string $currency, string $state): void
    {
        Database::table('payments')->insert([
            'id' => $paymentId, 'order_id' => $orderId, 'provider' => 'stripe_checkout',
            'amount_minor' => $amountMinor, 'currency' => $currency, 'state' => $state,
            'provider_ref' => null, 'idempotency_key' => 'idem-' . $paymentId, 'captured_amount_minor' => 0,
        ]);
    }

    /** @param array<string, mixed> $session */
    private function paidSessionClient(array $session): StripeClient
    {
        return new StripeClient(static fn(string $method, string $url, array $data, array $headers): HttpResponse
            => new HttpResponse(200, json_encode($session, JSON_THROW_ON_ERROR), ''));
    }

    // ------------------------------------------------------------ StripeClient

    public function testClientConfiguredReadsSecret(): void
    {
        self::assertTrue((new StripeClient())->configured());
        $_ENV['STRIPE_SECRET_KEY'] = '';
        putenv('STRIPE_SECRET_KEY=');
        self::assertFalse((new StripeClient())->configured());
    }

    public function testClientConfiguredFallsBackToPaymentStripeSecretKey(): void
    {
        // The fallback only applies when the primary key is ABSENT (Env
        // returns the default only then); a present-but-empty primary
        // key wins and means "not configured".
        unset($_ENV['STRIPE_SECRET_KEY']);
        putenv('STRIPE_SECRET_KEY');
        $_ENV['PAYMENT_STRIPE_SECRET_KEY'] = 'sk_test_fallback';
        putenv('PAYMENT_STRIPE_SECRET_KEY=sk_test_fallback');
        self::assertTrue((new StripeClient())->configured());
    }

    public function testClientPostReturnsDecodedStringKeyedBody(): void
    {
        $seen = [];
        $client = new StripeClient(static function (string $method, string $url, array $data, array $headers) use (&$seen): HttpResponse {
            $seen = ['method' => $method, 'url' => $url, 'data' => $data, 'headers' => $headers];
            return new HttpResponse(200, '{"id":"cs_test_1","url":"https://checkout.stripe.test/pay/cs_test_1","object":"checkout.session","n":7}', '');
        });
        $result = $client->post('/v1/checkout/sessions', ['mode' => 'payment']);
        self::assertSame('cs_test_1', $result['id']);
        self::assertSame('https://checkout.stripe.test/pay/cs_test_1', $result['url']);
        self::assertSame('POST', $seen['method']);
        self::assertSame('https://api.stripe.test/v1/checkout/sessions', $seen['url']);
        self::assertSame(['mode' => 'payment'], $seen['data']);
        self::assertSame('Bearer sk_test_unit', $seen['headers']['Authorization']);
        self::assertSame('application/x-www-form-urlencoded', $seen['headers']['Content-Type']);
        self::assertStringStartsWith('stripe-checkout-', $seen['headers']['Idempotency-Key']);
    }

    public function testClientGetAppendsQueryString(): void
    {
        $seenUrl = '';
        $client = new StripeClient(static function (string $method, string $url, array $data, array $headers) use (&$seenUrl): HttpResponse {
            $seenUrl = $url;
            return new HttpResponse(200, '{"id":"cs_test_2"}', '');
        });
        $result = $client->get('/v1/checkout/sessions/cs_test_2', ['expand' => 'payment_intent']);
        self::assertSame('cs_test_2', $result['id']);
        self::assertSame('https://api.stripe.test/v1/checkout/sessions/cs_test_2?expand=payment_intent', $seenUrl);
    }

    public function testClientGetWithoutQueryKeepsCleanUrl(): void
    {
        $seenUrl = '';
        $client = new StripeClient(static function (string $method, string $url, array $data, array $headers) use (&$seenUrl): HttpResponse {
            $seenUrl = $url;
            return new HttpResponse(200, '{"id":"cs_test_3"}', '');
        });
        $client->get('/v1/checkout/sessions/cs_test_3');
        self::assertSame('https://api.stripe.test/v1/checkout/sessions/cs_test_3', $seenUrl);
    }

    public function testClientThrowsWhenNotConfigured(): void
    {
        $_ENV['STRIPE_SECRET_KEY'] = '';
        $_ENV['PAYMENT_STRIPE_SECRET_KEY'] = '';
        putenv('STRIPE_SECRET_KEY=');
        putenv('PAYMENT_STRIPE_SECRET_KEY=');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe is not configured');
        (new StripeClient())->post('/v1/checkout/sessions', []);
    }

    public function testClientWrapsTransportThrow(): void
    {
        $client = new StripeClient(static function (): HttpResponse {
            throw new \RuntimeException('connection reset');
        });
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe request failed');
        $client->get('/v1/checkout/sessions/cs_x');
    }

    public function testClientSurfacesStripeErrorMessageOn4xx(): void
    {
        $client = new StripeClient(static fn(): HttpResponse => new HttpResponse(
            402,
            '{"error":{"message":"Your card was declined.","type":"card_error"}}',
            ''
        ));
        try {
            $client->post('/v1/checkout/sessions', []);
            self::fail('4xx must throw');
        } catch (\RuntimeException $exception) {
            self::assertSame('Stripe request failed: Your card was declined.', $exception->getMessage());
        }
    }

    public function testClientGenericMessageOn4xxWithoutErrorBody(): void
    {
        $client = new StripeClient(static fn(): HttpResponse => new HttpResponse(500, 'oops', ''));
        try {
            $client->post('/v1/checkout/sessions', []);
            self::fail('5xx must throw');
        } catch (\RuntimeException $exception) {
            self::assertSame('Stripe request failed', $exception->getMessage());
        }
    }

    public function testClientRejectsNonHttpResponse(): void
    {
        $client = new StripeClient(static fn() => null);
        try {
            $client->get('/v1/checkout/sessions/cs_x');
            self::fail('A non-HttpResponse must throw');
        } catch (\RuntimeException $exception) {
            self::assertSame('Stripe request failed', $exception->getMessage());
        }
    }

    public function testClientRejectsInvalidJsonBody(): void
    {
        $client = new StripeClient(static fn(): HttpResponse => new HttpResponse(200, 'not json', ''));
        try {
            $client->get('/v1/checkout/sessions/cs_x');
            self::fail('Invalid JSON must throw');
        } catch (\RuntimeException $exception) {
            self::assertSame('Stripe returned an invalid response', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ service: authorize

    public function testAuthorizeReturnsRequiresActionWithRedirect(): void
    {
        $_ENV['STOREFRONT_PUBLIC_URL'] = 'https://shop.test';
        putenv('STOREFRONT_PUBLIC_URL=https://shop.test');
        $client = new StripeClient(static fn(): HttpResponse => new HttpResponse(
            200,
            '{"id":"cs_test_9","url":"https://checkout.stripe.test/pay/cs_test_9"}',
            ''
        ));
        $operation = $this->operation(250000, 'VND');
        $result = (new StripeCheckoutService($client))->authorize($operation, ['order_id' => 'ord-1']);
        self::assertSame('requires_action', $result['state']);
        self::assertSame('stripe_checkout', $result['provider']);
        self::assertSame('cs_test_9', $result['provider_ref']);
        self::assertSame('https://checkout.stripe.test/pay/cs_test_9', $result['redirect_url']);
        self::assertSame(250000, $result['amount_minor']);
        self::assertSame('VND', $result['currency']);
    }

    public function testAuthorizeUsesConfiguredStorefrontBaseUrl(): void
    {
        $seen = [];
        $client = new StripeClient(static function (string $method, string $url, array $data, array $headers) use (&$seen): HttpResponse {
            $seen = $data;
            return new HttpResponse(200, '{"id":"cs_test_10","url":"https://checkout.stripe.test/pay/x"}', '');
        });
        $_ENV['STOREFRONT_PUBLIC_URL'] = 'https://shop.test/';
        putenv('STOREFRONT_PUBLIC_URL=https://shop.test/');
        (new StripeCheckoutService($client))->authorize($this->operation(), ['order_id' => 'ord-2']);
        self::assertSame('https://shop.test/checkout/stripe/success?session_id={CHECKOUT_SESSION_ID}', $seen['success_url']);
        self::assertSame('https://shop.test/cart?checkout=cancelled', $seen['cancel_url']);
        self::assertSame('ord-2', $seen['client_reference_id']);
        self::assertSame('ord-2', $seen['metadata[order_id]']);
        self::assertSame('payment', $seen['mode']);
        self::assertSame('false', $seen['managed_payments[enabled]']);
        self::assertSame('vnd', $seen['line_items[0][price_data][currency]']);
        self::assertSame(250000, $seen['line_items[0][price_data][unit_amount]']);
        self::assertSame('Order ord-2', $seen['line_items[0][price_data][product_data][name]']);
    }

    public function testAuthorizeThrowsWhenNotConfigured(): void
    {
        $_ENV['STRIPE_SECRET_KEY'] = '';
        $_ENV['PAYMENT_STRIPE_SECRET_KEY'] = '';
        putenv('STRIPE_SECRET_KEY=');
        putenv('PAYMENT_STRIPE_SECRET_KEY=');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe Checkout is not configured');
        (new StripeCheckoutService())->authorize($this->operation(), ['order_id' => 'ord-3']);
    }

    public function testAuthorizeThrowsWithoutOrderId(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe Checkout requires an order');
        (new StripeCheckoutService(new StripeClient()))->authorize($this->operation(), []);
    }

    public function testAuthorizeThrowsWhenSessionHasNoRedirect(): void
    {
        $client = new StripeClient(static fn(): HttpResponse => new HttpResponse(200, '{"id":"cs_test_11"}', ''));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe Checkout did not return a redirect');
        (new StripeCheckoutService($client))->authorize($this->operation(), ['order_id' => 'ord-4']);
    }

    public function testAuthorizeThrowsWhenSessionHasNoId(): void
    {
        $client = new StripeClient(static fn(): HttpResponse => new HttpResponse(200, '{"url":"https://checkout.stripe.test/pay/x"}', ''));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe Checkout did not return a redirect');
        (new StripeCheckoutService($client))->authorize($this->operation(), ['order_id' => 'ord-5']);
    }

    // ------------------------------------------------------------ service: confirm

    public function testConfirmCapturesPaymentAndReturnsCaptured(): void
    {
        $this->seedPayment('pay-conf-1', 'ord-conf-1', 250000, 'VND', 'authorized');
        Database::table('orders')->insert([
            'id' => 'ord-conf-1', 'number' => 'ORD-CONF-1', 'customer_id' => null, 'guest_email' => 'buyer@example.com',
            'currency' => 'VND', 'subtotal_minor' => 250000, 'discount_minor' => 0, 'shipping_minor' => 0,
            'tax_minor' => 0, 'grand_total_minor' => 250000, 'state' => 'awaiting_payment',
            'idempotency_key' => 'idem-ord-conf-1', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new \App\Providers\CommerceServiceProvider())->register();
        $session = [
            'id' => 'cs_conf_1', 'payment_status' => 'paid', 'amount_total' => 250000, 'currency' => 'vnd',
            'metadata' => ['order_id' => 'ord-conf-1', 'payment_id' => 'pay-conf-1'],
        ];
        $result = (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_1');
        self::assertSame('ord-conf-1', $result['order_id']);
        self::assertSame('ORD-CONF-1', $result['order_number']);
        $guestToken = $result['guest_access_token'];
        self::assertIsString($guestToken);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $guestToken);
        self::assertTrue((new \App\Repositories\OrderRepository())->guestTokenIsValid('ord-conf-1', $guestToken));
        self::assertSame('pay-conf-1', $result['payment_id']);
        self::assertSame('captured', $result['state']);
        $row = Database::table('payments')->where('id', 'pay-conf-1')->first();
        self::assertIsArray($row);
        self::assertSame('captured', $row['state']);
        self::assertSame(250000, (int) $row['captured_amount_minor']);
        self::assertSame('cs_conf_1', $row['provider_ref']);
        // The order itself advances to paid via the OrderManager call.
        $order = Database::table('orders')->where('id', 'ord-conf-1')->first();
        self::assertIsArray($order);
        self::assertSame('paid', $order['state']);
        $invoice = Database::table('invoices')->where('order_id', 'ord-conf-1')->first();
        self::assertIsArray($invoice);
        self::assertSame('issued', $invoice['state']);
        $replay = (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_1');
        self::assertSame($guestToken, $replay['guest_access_token']);
        self::assertSame(1, Database::table('guest_order_access')->where('order_id', 'ord-conf-1')->count());
    }

    public function testConfirmAlreadyCapturedIsIdempotent(): void
    {
        $this->seedPayment('pay-conf-2', 'ord-conf-2', 100000, 'VND', 'captured');
        $session = [
            'id' => 'cs_conf_2', 'payment_status' => 'paid', 'amount_total' => 100000, 'currency' => 'vnd',
            'metadata' => ['order_id' => 'ord-conf-2', 'payment_id' => 'pay-conf-2'],
        ];
        $result = (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_2');
        self::assertSame('captured', $result['state']);
        $row = Database::table('payments')->where('id', 'pay-conf-2')->first();
        self::assertIsArray($row);
        self::assertSame('captured', $row['state']);
    }

    public function testConfirmRejectsBlankAndOversizedSessionId(): void
    {
        $service = new StripeCheckoutService($this->paidSessionClient([]));
        foreach (['', '   ', str_repeat('x', 256)] as $bad) {
            try {
                $service->confirm($bad);
                self::fail('Session id must be rejected: ' . $bad);
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Stripe session is required', $exception->getMessage());
            }
        }
    }

    public function testConfirmRejectsUnpaidSession(): void
    {
        $session = ['id' => 'cs_conf_3', 'payment_status' => 'unpaid', 'metadata' => ['order_id' => 'o', 'payment_id' => 'p']];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe payment is not complete');
        (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_3');
    }

    public function testConfirmRejectsSessionWithoutMetadata(): void
    {
        $session = ['id' => 'cs_conf_4', 'payment_status' => 'paid', 'amount_total' => 100, 'currency' => 'vnd', 'metadata' => []];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe session is missing order metadata');
        (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_4');
    }

    public function testConfirmRejectsUnknownPayment(): void
    {
        $session = [
            'id' => 'cs_conf_5', 'payment_status' => 'paid', 'amount_total' => 100000, 'currency' => 'vnd',
            'metadata' => ['order_id' => 'ord-missing', 'payment_id' => 'pay-missing'],
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment was not found');
        (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_5');
    }

    public function testConfirmRejectsAmountMismatch(): void
    {
        $this->seedPayment('pay-conf-6', 'ord-conf-6', 250000, 'VND', 'authorized');
        $session = [
            'id' => 'cs_conf_6', 'payment_status' => 'paid', 'amount_total' => 99999, 'currency' => 'vnd',
            'metadata' => ['order_id' => 'ord-conf-6', 'payment_id' => 'pay-conf-6'],
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe amount or currency did not match the order');
        (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_6');
    }

    public function testConfirmRejectsCurrencyMismatch(): void
    {
        $this->seedPayment('pay-conf-7', 'ord-conf-7', 250000, 'VND', 'authorized');
        $session = [
            'id' => 'cs_conf_7', 'payment_status' => 'paid', 'amount_total' => 250000, 'currency' => 'usd',
            'metadata' => ['order_id' => 'ord-conf-7', 'payment_id' => 'pay-conf-7'],
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe amount or currency did not match the order');
        (new StripeCheckoutService($this->paidSessionClient($session)))->confirm('cs_conf_7');
    }

    // ------------------------------------------------------------ Extension surface

    public function testExtensionManifestAndConfig(): void
    {
        $ext = new StripeCheckoutExtension();
        self::assertSame('siro/stripe-checkout', StripeCheckoutExtension::id());
        self::assertSame('^1.0', StripeCheckoutExtension::compatibleCore());
        self::assertSame('^0.3', StripeCheckoutExtension::compatibleCommerce());
        $manifest = $ext->manifest();
        self::assertSame('siro/stripe-checkout', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertContains('payment.provider', $manifest['capabilities']);
        self::assertSame(['mode' => 'hosted_checkout', 'capture' => 'success_confirm'], $ext->config());
        self::assertSame(['authorize'], $ext->capabilities());
        self::assertSame([], $ext->shippingProviders());
        $gateways = $ext->paymentGateways();
        self::assertArrayHasKey('stripe_checkout', $gateways);
        self::assertSame($ext, $gateways['stripe_checkout']);
        $ext->boot();
        $ext->shutdown();
        self::assertTrue(true);
    }

    public function testExtensionExecuteRejectsNonAuthorizeOperations(): void
    {
        $this->clearStripeKeys();
        $ext = new StripeCheckoutExtension();
        $result = $ext->execute($this->operation(), ['order_id' => 'ord-x']);
        // authorize with no Stripe key configured fails closed.
        self::assertSame('failed', $result['state']);
        self::assertSame('stripe_checkout', $result['provider']);
        self::assertStringContainsString('not configured', (string) $result['error']);

        $captureOp = new PaymentOperation(Ids::new(), 'pay-x', 'capture', new Money(1000, 'VND'), 'idem-cap');
        $rejected = $ext->execute($captureOp, []);
        self::assertSame('failed', $rejected['state']);
        self::assertSame('Only checkout authorization is supported', $rejected['error']);
    }

    public function testExtensionAuthorizeBuildsOperationFromOrder(): void
    {
        $this->clearStripeKeys();
        $ext = new StripeCheckoutExtension();
        $result = $ext->authorize([
            'id' => 'ord-gw-1', 'payment_id' => 'pay-gw-1',
            'grand_total_minor' => 123000, 'currency' => 'VND', 'idempotency_key' => 'idem-gw-1',
        ], []);
        self::assertSame('failed', $result['state']);
        self::assertStringContainsString('not configured', (string) $result['error']);
    }

    public function testExtensionCaptureRefundCancelAndWebhookAreUnsupported(): void
    {
        $ext = new StripeCheckoutExtension();
        self::assertSame('Capture is handled by the Stripe success callback', $ext->capture('pay-1', [])['error']);
        self::assertSame('Refund is not implemented in the free plugin', $ext->refund('pay-1', 100, [])['error']);
        self::assertSame('Cancel is not implemented in the free plugin', $ext->cancel('pay-1', [])['error']);
        foreach ([$ext->capture('pay-1', []), $ext->refund('pay-1', 100, []), $ext->cancel('pay-1', [])] as $result) {
            self::assertSame('failed', $result['state']);
            self::assertSame('stripe_checkout', $result['provider']);
        }
        self::assertFalse($ext->verifyWebhook('{}', []));
    }

    public function testExtensionRoutesFileDeclaresPublicConfirmRoute(): void
    {
        /** @var mixed $rows */
        $rows = require dirname(__DIR__, 2) . '/app/Extensions/Siro/StripeCheckout/routes.php';
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertSame('POST', $rows[0][0]);
        self::assertSame('confirm', $rows[0][1]);
        self::assertSame([StripeCheckoutController::class, 'confirm'], $rows[0][2]);
        self::assertContains('public', $rows[0][3]);
    }

    // ------------------------------------------------------------ controller

    public function testControllerConfirmSuccess(): void
    {
        $this->seedPayment('pay-ctl-1', 'ord-ctl-1', 50000, 'VND', 'authorized');
        $session = [
            'id' => 'cs_ctl_1', 'payment_status' => 'paid', 'amount_total' => 50000, 'currency' => 'vnd',
            'metadata' => ['order_id' => 'ord-ctl-1', 'payment_id' => 'pay-ctl-1'],
        ];
        $controller = new StripeCheckoutController(new StripeCheckoutService($this->paidSessionClient($session)));
        $request = new Request('POST', '/api/ext/siro/stripe-checkout/confirm', [], [], ['session_id' => 'cs_ctl_1'], '127.0.0.1');
        $out = $this->sendResponse($controller->confirm($request));
        self::assertSame(200, $out['status']);
        self::assertSame('captured', $out['json']['data']['state'] ?? null);
        self::assertSame('ord-ctl-1', $out['json']['data']['order_id'] ?? null);
    }

    public function testControllerConfirmUnpaidReturns422(): void
    {
        $session = ['id' => 'cs_ctl_2', 'payment_status' => 'unpaid', 'metadata' => ['order_id' => 'o', 'payment_id' => 'p']];
        $controller = new StripeCheckoutController(new StripeCheckoutService($this->paidSessionClient($session)));
        $request = new Request('POST', '/api/ext/siro/stripe-checkout/confirm', [], [], ['session_id' => 'cs_ctl_2'], '127.0.0.1');
        $out = $this->sendResponse($controller->confirm($request));
        self::assertSame(422, $out['status']);
        self::assertStringContainsString('not complete', (string) json_encode($out['json']));
    }

    public function testControllerConfirmMissingSessionIdThrowsValidation(): void
    {
        $controller = new StripeCheckoutController(new StripeCheckoutService($this->paidSessionClient([])));
        $request = new Request('POST', '/api/ext/siro/stripe-checkout/confirm', [], [], [], '127.0.0.1');
        $this->expectException(ValidationException::class);
        $controller->confirm($request);
    }

    public function testControllerConfirmBlankSessionIdThrowsValidation(): void
    {
        // Whitespace-only fails `required` in Request::validate before
        // the service ever sees it (the service's own InvalidArgument
        // catch in the controller is defensive: validate enforces the
        // same blank/oversized constraints first).
        $controller = new StripeCheckoutController(new StripeCheckoutService($this->paidSessionClient([])));
        $request = new Request('POST', '/api/ext/siro/stripe-checkout/confirm', [], [], ['session_id' => '   '], '127.0.0.1');
        $this->expectException(ValidationException::class);
        $controller->confirm($request);
    }

    public function testClientRealTransportBranchFailsClosedWithoutLiveStripe(): void
    {
        // No injected closure: the client takes the real Http::post
        // branch — pointed at a closed localhost port, so the request
        // fails at connect time and is wrapped. Never a live Stripe call.
        $_ENV['STRIPE_API_BASE_URL'] = 'http://127.0.0.1:9';
        putenv('STRIPE_API_BASE_URL=http://127.0.0.1:9');
        $_ENV['PAYMENT_HTTP_TIMEOUT'] = '2';
        putenv('PAYMENT_HTTP_TIMEOUT=2');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stripe request failed');
        (new StripeClient())->post('/v1/checkout/sessions', ['mode' => 'payment']);
    }
}
