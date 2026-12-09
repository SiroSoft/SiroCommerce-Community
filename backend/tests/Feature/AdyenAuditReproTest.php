<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AdyenPayments\Extension as AdyenExtension;
use App\Extensions\Siro\AdyenPayments\AdyenService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Payment\Infrastructure\PaymentProviderRegistry;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shared\Domain\Money;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Regression tests for the independent audit of PR #71 (FAIL 7.60):
 * F1 P0 REFUND webhook double-counted a locally-initiated partial refund;
 * F2 P1 failed CAPTURE confirmation left the order paid (same family:
 * REFUND/CANCELLATION failure kept local money state); F4 P2 REFUND
 * webhook amount/currency/originalReference/merchantAccount not asserted.
 * Adopted from the auditor's repro test and extended.
 */
final class AdyenAuditReproTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    private string|false $previousAppKey = false;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AdyenExtension::class);
        $this->previousAppKey = getenv('APP_KEY');
        putenv('APP_KEY=adyen-test-app-key-0123456789abcdef');
        $_ENV['APP_KEY'] = 'adyen-test-app-key-0123456789abcdef';
        Request::resetCache();
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        Request::resetCache();
        if ($this->previousAppKey === false) {
            putenv('APP_KEY');
            unset($_ENV['APP_KEY']);
        } else {
            putenv('APP_KEY=' . $this->previousAppKey);
            $_ENV['APP_KEY'] = $this->previousAppKey;
        }
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, raw: string}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        Request::resetCache();
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function token(string $role = 'viewer'): string
    {
        $email = 'adyen-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'adyen', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web'): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'adyen-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableAdyen(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AdyenExtension())->manifest()));
        $service->enable(AdyenExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @param array{store?: string, channel?: string, state?: string, currency?: string, total?: int} $opts */
    private function seedOrder(string $id, string $number, ?string $guestEmail, array $opts = []): void
    {
        Database::table('orders')->insert([
            'id' => $id,
            'number' => $number,
            'customer_id' => null,
            'guest_email' => $guestEmail,
            'state' => $opts['state'] ?? 'awaiting_payment',
            'store_id' => $opts['store'] ?? 'default',
            'channel_id' => $opts['channel'] ?? 'web',
            'currency' => $opts['currency'] ?? 'EUR',
            'subtotal_minor' => $opts['total'] ?? 12000,
            'grand_total_minor' => $opts['total'] ?? 12000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private const HMAC_KEY = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    /** @return array<string, mixed> */
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'mode' => 'sandbox',
            'api_key' => 'adyen-api-key-abcdef1234',
            'merchant_account' => 'SiroTestMerchant',
            'hmac_key' => self::HMAC_KEY,
            'client_key' => 'test_clientkey1234',
            'live_prefix' => '',
            'return_url' => 'https://shop.example/checkout/adyen-return',
            'currencies' => ['EUR', 'USD'],
            'countries' => ['NL', 'DE', 'US'],
            'min_amount_minor' => 0,
            'max_amount_minor' => 100000,
            'auto_capture' => true,
            'show_on_checkout' => true,
        ];
    }

    /** Signed Adyen standard-notification body for a session reference. */
    private function webhookBody(string $eventCode, string $reference, int $amount, string $currency = 'EUR', string $success = 'true', string $psp = 'psp_test_1234567890', ?string $hmacKey = null, array $extra = []): string
    {
        $item = array_merge([
            'eventCode' => $eventCode,
            'success' => $success,
            'pspReference' => $psp,
            'merchantReference' => $reference,
            'merchantAccountCode' => 'SiroTestMerchant',
            'amount' => ['value' => $amount, 'currency' => $currency],
        ], $extra);
        $item['additionalData'] = [
            'hmacSignature' => AdyenService::notificationSignature($item, $hmacKey ?? self::HMAC_KEY),
        ];
        return (string) json_encode(['notificationItems' => [['NotificationRequestItem' => $item]]]);
    }

    /** @return array{status: int, json: mixed, raw: string} */
    private function callWebhook(string $rawBody): array
    {
        Request::resetCache();
        $property = (new \ReflectionClass(Request::class))->getProperty('rawBodyCache');
        $property->setAccessible(true);
        $property->setValue(null, $rawBody);
        $request = new Request('POST', '/api/ext/siro/adyen-payments/webhook', [], $this->headers(), [], '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        Request::resetCache();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }


    public function testAuditRefundWebhookDoubleCounts(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', array_merge($this->settingsBody(), ['auto_capture' => false]), $this->headers($admin));
        $this->seedOrder('ord-repro', 'SC-REPRO', 'buyer@example.com', ['total' => 8000]);
        $created = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', ['order_number' => 'SC-REPRO', 'email' => 'buyer@example.com'], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        $paymentId = (string) $created['json']['data']['payment_id'];
        $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-REPRO', 8000, 'EUR', 'true', 'psp_repro_auth'));
        $ext = new AdyenExtension();
        self::assertSame('captured', $ext->capture($paymentId, [])['state']);
        $partial = $ext->refund($paymentId, 3000, []);
        self::assertSame(3000, $partial['refunded_amount_minor']);
        // Adyen confirms the same 3000 refund asynchronously:
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-REPRO', 3000, 'EUR', 'true', 'psp_repro_refund1'));
        self::assertSame(200, $wh['status'], $wh['raw']);
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-repro')->first();
        $pay = Database::table('payments')->where('id', $paymentId)->first();
        fwrite(STDERR, "\nREPRO refunded_amount_minor session=" . $row['refunded_amount_minor'] . " payment=" . ($pay['refunded_amount_minor'] ?? 'null') . " state=" . $row['state'] . " (expected 3000)\n");
        self::assertSame(3000, (int) $row['refunded_amount_minor'], 'REFUND webhook double-counted a locally-initiated partial refund');
        self::assertSame(3000, (int) $pay['refunded_amount_minor']);
        self::assertSame('partially_refunded', $row['state']);
        $ledger = Database::table('ext_adyen_modifications')->where('kind', 'refund')->get();
        self::assertCount(1, $ledger);
        self::assertSame('confirmed', $ledger[0]['status']);
        // Remaining legitimate partial refund still works after confirmation.
        $rest = $ext->refund($paymentId, 5000, []);
        self::assertSame('refunded', $rest['state']);
        self::assertSame(8000, $rest['refunded_amount_minor']);
    }

    public function testAuditCaptureFailureLeavesOrderPaid(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', array_merge($this->settingsBody(), ['auto_capture' => false]), $this->headers($admin));
        $this->seedOrder('ord-repro2', 'SC-REPRO2', 'buyer@example.com', ['total' => 8000]);
        $created = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', ['order_number' => 'SC-REPRO2', 'email' => 'buyer@example.com'], $this->headers());
        $paymentId = (string) $created['json']['data']['payment_id'];
        $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-REPRO2', 8000, 'EUR', 'true', 'psp_repro2_auth'));
        $ext = new AdyenExtension();
        self::assertSame('captured', $ext->capture($paymentId, [])['state']);
        $preOrder = Database::table('orders')->where('id', 'ord-repro2')->first();
        self::assertNotSame('paid', $preOrder['state'], 'order must not be paid before CAPTURE confirmation');
        $this->callWebhook($this->webhookBody('CAPTURE', 'SC-REPRO2', 8000, 'EUR', 'false', 'psp_repro2_cap'));
        $order = Database::table('orders')->where('id', 'ord-repro2')->first();
        $pay = Database::table('payments')->where('id', $paymentId)->first();
        fwrite(STDERR, "\nREPRO2 order_state=" . $order['state'] . " payment_state=" . $pay['state'] . " captured=" . $pay['captured_amount_minor'] . "\n");
        self::assertNotSame('paid', $order['state'], 'order stays paid after failed capture confirmation');
        self::assertSame('awaiting_payment', $order['state']);
        self::assertSame('authorized', $pay['state']);
        self::assertSame(0, (int) $pay['captured_amount_minor']);
    }
    /** @return array{payment_id: string, ext: AdyenExtension} */
    private function capturedPayment(string $suffix, int $total = 8000): array
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', array_merge($this->settingsBody(), ['auto_capture' => false]), $this->headers($admin));
        $this->seedOrder('ord-' . $suffix, 'SC-' . strtoupper($suffix), 'buyer@example.com', ['total' => $total]);
        $created = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', ['order_number' => 'SC-' . strtoupper($suffix), 'email' => 'buyer@example.com'], $this->headers());
        self::assertSame(200, $created['status'], $created['raw']);
        $paymentId = (string) $created['json']['data']['payment_id'];
        $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-' . strtoupper($suffix), $total, 'EUR', 'true', 'psp_' . $suffix . '_auth'));
        $ext = new AdyenExtension();
        self::assertSame('captured', $ext->capture($paymentId, [])['state']);
        return ['payment_id' => $paymentId, 'ext' => $ext];
    }

    public function testCaptureSuccessWebhookMovesOrderToPaid(): void
    {
        ['payment_id' => $paymentId] = $this->capturedPayment('capok');
        $order = Database::table('orders')->where('id', 'ord-capok')->first();
        self::assertSame('awaiting_payment', $order['state'], 'local capture acceptance alone must not pay the order');
        $wh = $this->callWebhook($this->webhookBody('CAPTURE', 'SC-CAPOK', 8000, 'EUR', 'true', 'psp_capok_cap', null, ['originalReference' => 'psp_capok_auth']));
        self::assertSame(200, $wh['status'], $wh['raw']);
        $order = Database::table('orders')->where('id', 'ord-capok')->first();
        self::assertSame('paid', $order['state']);
        $pay = Database::table('payments')->where('id', $paymentId)->first();
        self::assertSame(8000, (int) $pay['captured_amount_minor']);
    }

    public function testRefundFailureWebhookRollsBackLocalRefund(): void
    {
        ['payment_id' => $paymentId, 'ext' => $ext] = $this->capturedPayment('rffail');
        self::assertSame(3000, $ext->refund($paymentId, 3000, [])['refunded_amount_minor']);
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-RFFAIL', 3000, 'EUR', 'false', 'psp_rffail_refund'));
        self::assertSame(200, $wh['status'], $wh['raw']);
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-rffail')->first();
        $pay = Database::table('payments')->where('id', $paymentId)->first();
        self::assertSame(0, (int) $row['refunded_amount_minor']);
        self::assertSame(0, (int) $pay['refunded_amount_minor']);
        self::assertSame('captured', $row['state']);
        // The full amount is refundable again.
        self::assertSame('refunded', $ext->refund($paymentId, 8000, [])['state']);
    }

    public function testCancellationFailureWebhookRollsBackVoid(): void
    {
        $this->enableAdyen();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/adyen-payments/admin/settings', $this->settingsBody(), $this->headers($admin));
        $this->seedOrder('ord-cancfail', 'SC-CANCFAIL', 'buyer@example.com', ['total' => 5000]);
        $created = $this->call('POST', '/api/ext/siro/adyen-payments/public/sessions', ['order_number' => 'SC-CANCFAIL', 'email' => 'buyer@example.com'], $this->headers());
        $paymentId = (string) $created['json']['data']['payment_id'];
        $this->callWebhook($this->webhookBody('AUTHORISATION', 'SC-CANCFAIL', 5000, 'EUR', 'true', 'psp_cancfail_auth'));
        $ext = new AdyenExtension();
        self::assertSame('voided', $ext->cancel($paymentId, [])['state']);
        $wh = $this->callWebhook($this->webhookBody('CANCELLATION', 'SC-CANCFAIL', 5000, 'EUR', 'false', 'psp_cancfail_cancel'));
        self::assertSame(200, $wh['status'], $wh['raw']);
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-cancfail')->first();
        self::assertSame('authorized', $row['state'], 'failed cancellation must restore the authorised state');
        $pay = Database::table('payments')->where('id', $paymentId)->first();
        self::assertSame('authorized', $pay['state']);
    }

    public function testExternalRefundWebhookCountsOnce(): void
    {
        ['payment_id' => $paymentId] = $this->capturedPayment('extrf');
        // Refund issued in the Adyen Customer Area, never locally.
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-EXTRF', 2000, 'EUR', 'true', 'psp_extrf_refund', null, ['originalReference' => 'psp_extrf_auth']));
        self::assertSame(200, $wh['status'], $wh['raw']);
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-extrf')->first();
        self::assertSame(2000, (int) $row['refunded_amount_minor']);
        self::assertSame('partially_refunded', $row['state']);
    }

    public function testRefundWebhookAssertions(): void
    {
        $this->capturedPayment('assert');
        // Oversized refund.
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-ASSERT', 9000, 'EUR', 'true', 'psp_assert_big'));
        self::assertSame(422, $wh['status'], $wh['raw']);
        // Wrong currency.
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-ASSERT', 1000, 'USD', 'true', 'psp_assert_cur'));
        self::assertSame(422, $wh['status'], $wh['raw']);
        // Wrong merchant account (validly signed for that account code).
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-ASSERT', 1000, 'EUR', 'true', 'psp_assert_merch', null, ['merchantAccountCode' => 'OtherMerchant']));
        self::assertSame(422, $wh['status'], $wh['raw']);
        // originalReference of a different authorisation.
        $wh = $this->callWebhook($this->webhookBody('REFUND', 'SC-ASSERT', 1000, 'EUR', 'true', 'psp_assert_orig', null, ['originalReference' => 'psp_someone_else']));
        self::assertSame(422, $wh['status'], $wh['raw']);
        $row = Database::table('ext_adyen_sessions')->where('order_id', 'ord-assert')->first();
        self::assertSame(0, (int) $row['refunded_amount_minor'], 'rejected REFUND webhooks must not move money');
    }
}
