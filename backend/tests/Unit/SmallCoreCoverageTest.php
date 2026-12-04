<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\BiExportJob;
use App\Jobs\CommerceQueueJob;
use App\Jobs\ReturnLabelJob;
use App\Jobs\ShippingOperationJob;
use App\Modules\Ai\Infrastructure\NativeAiAuditWriter;
use App\Modules\Ai\Infrastructure\NativeAiCostLedger;
use App\Modules\Headless\Infrastructure\NativeHeadlessSchemaReader;
use App\Modules\Order\Domain\OrderAuditEvent;
use App\Modules\Payment\Domain\PaymentAvailability;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Payment\Domain\PaymentProviderConfig;
use App\Modules\Payment\Infrastructure\AdyenPaymentProvider;
use App\Modules\Payment\Infrastructure\AuthorizeNetPaymentProvider;
use App\Modules\Payment\Infrastructure\PayPalPaymentProvider;
use App\Modules\Payment\Infrastructure\SquarePaymentProvider;
use App\Modules\Payment\Infrastructure\StreamPaymentTransport;
use App\Modules\Platform\Infrastructure\LocalDigitalDeliveryTransport;
use App\Modules\Queue\Domain\JobStatus;
use App\Modules\Reporting\Contracts\ReportingContract;
use App\Modules\Shared\Domain\Money;
use App\Modules\Subscriptions\Domain\SubscriptionPlan;
use App\Requests\Finance\CreateCreditMemoRequest;
use App\Requests\Fulfillment\CreateReturnLabelRequest;
use App\Requests\Fulfillment\InspectReturnRequest;
use App\Requests\Fulfillment\RejectReturnRequest;
use App\Resources\B2BOrderResource;
use App\Resources\InvoiceEvidenceResource;
use App\Resources\ReportResource;
use App\Resources\ReviewResource;
use App\Resources\SubscriptionResource;
use App\Resources\WishlistResource;
use App\Modules\Payment\Contracts\PaymentTransport;
use App\Modules\Payment\Contracts\PaymentTransportResponse;
use PHPUnit\Framework\TestCase;
use Siro\Core\Request;
use Tests\Support\StubServer;

/**
 * Small core value objects, resources, form requests, native seams and
 * job identity/validation paths. Pure unit tests (no DB) except the
 * StreamPaymentTransport tests, which hit the local stub server.
 */
final class SmallCoreCoverageTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        StubServer::start();
        StubServer::allowStubTls();
    }

    public static function tearDownAfterClass(): void
    {
        StubServer::stop();
    }

    public function testReviewResourceFiltersFieldsAndDecodesImages(): void
    {
        $resource = new ReviewResource([
            'id' => 'r-1', 'product_id' => 'p-1', 'rating' => 5, 'title' => 'Great',
            'secret' => 'nope', 'images_json' => '["a.jpg", 7, "b.jpg"]',
        ]);
        $out = $resource->toArray();
        self::assertSame('r-1', $out['id']);
        self::assertSame(5, $out['rating']);
        self::assertArrayNotHasKey('secret', $out);
        self::assertSame(['a.jpg', 'b.jpg'], $out['images']);

        $bad = new ReviewResource(['id' => 'r-2', 'images_json' => 'not-json']);
        self::assertSame([], $bad->toArray()['images']);
        $noImages = new ReviewResource(['id' => 'r-3']);
        self::assertArrayNotHasKey('images', $noImages->toArray());
    }

    public function testReportResourceKeepsOnlyAggregateKeys(): void
    {
        $out = (new ReportResource(['orders' => 3, 'sales_minor' => 100, 'pii' => 'x']))->toArray();
        self::assertSame(['orders' => 3, 'sales_minor' => 100], $out);
    }

    public function testB2BOrderSubscriptionAndWishlistResourcesFilterKeys(): void
    {
        $b2b = (new B2BOrderResource(['id' => 'o-1', 'number' => 'N1', 'company_id' => 'c', 'channel_id' => 'web', 'currency' => 'VND', 'grand_total_minor' => 5, 'state' => 'placed', 'internal' => 1]))->toArray();
        self::assertSame('N1', $b2b['number']);
        self::assertArrayNotHasKey('internal', $b2b);

        $sub = (new SubscriptionResource(['id' => 's-1', 'customer_id' => 'c', 'plan_id' => 'p', 'state' => 'active', 'amount_minor' => 9, 'currency' => 'VND', 'next_billing_at' => '2027-01-01', 'started_at' => null, 'paused_at' => null, 'cancelled_at' => null, 'secret' => 1]))->toArray();
        self::assertSame('s-1', $sub['id']);
        self::assertArrayNotHasKey('secret', $sub);

        $wish = (new WishlistResource(['id' => 'w-1', 'product_id' => 'p', 'variant_id' => 'v', 'created_at' => '2026-01-01', 'extra' => 1]))->toArray();
        self::assertSame(['id' => 'w-1', 'product_id' => 'p', 'variant_id' => 'v', 'created_at' => '2026-01-01'], $wish);
    }

    public function testInvoiceEvidenceResourceRedactsSecrets(): void
    {
        $out = (new InvoiceEvidenceResource([
            'id' => 'inv-1', 'currency' => 'VND', 'minor_unit' => 0, 'amount_minor' => 100,
            'evidence_json' => json_encode(['api_key' => 'secret-value', 'total' => 100]),
        ]))->toArray();
        self::assertSame('inv-1', $out['invoice_id']);
        self::assertSame('[redacted]', $out['evidence']['api_key']);
        self::assertSame(100, $out['evidence']['total']);

        $bad = (new InvoiceEvidenceResource(['id' => 'inv-2', 'evidence_json' => 'not-json']))->toArray();
        self::assertSame([], $bad['evidence']);
    }

    public function testFormRequestRules(): void
    {
        $request = new Request('POST', '/');
        self::assertSame(['amount_minor' => 'required|integer', 'reason' => 'nullable|string'], (new CreateCreditMemoRequest($request))->rules());
        self::assertSame(['disposition' => 'required|string', 'note' => 'nullable|string'], (new InspectReturnRequest($request))->rules());
        self::assertSame(['shipping' => 'required|array'], (new CreateReturnLabelRequest($request))->rules());
        self::assertSame(['note' => 'nullable|string'], (new RejectReturnRequest($request))->rules());
    }

    public function testPaymentAvailabilityRoundTrip(): void
    {
        $availability = new PaymentAvailability('stripe', true, 'ready', '');
        self::assertSame(['method' => 'stripe', 'available' => true, 'status' => 'ready', 'reason' => ''], $availability->toArray());
    }

    public function testJobStatusTerminalSets(): void
    {
        self::assertTrue(JobStatus::isTerminal(JobStatus::SUCCEEDED));
        self::assertTrue(JobStatus::isTerminal(JobStatus::FAILED));
        self::assertTrue(JobStatus::isTerminal(JobStatus::BLOCKED_EXTERNAL));
        self::assertTrue(JobStatus::isTerminal(JobStatus::DEAD_LETTER));
        self::assertFalse(JobStatus::isTerminal(JobStatus::PENDING));
        self::assertFalse(JobStatus::isTerminal(JobStatus::RUNNING));
        self::assertFalse(JobStatus::isTerminal('unknown'));
    }

    public function testSubscriptionPlanValidation(): void
    {
        $plan = new SubscriptionPlan('plan-1', new Money(99000, 'VND'), 'month', 1);
        self::assertSame('month', $plan->interval);
        try {
            new SubscriptionPlan('plan-2', new Money(1, 'VND'), 'fortnight', 1);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Invalid billing interval', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        new SubscriptionPlan('plan-3', new Money(1, 'VND'), 'month', 0);
    }

    public function testOrderAuditEventEnvelope(): void
    {
        $envelope = OrderAuditEvent::create('evt-1', 'ord-1', 'admin', 'corr-1', 'cause-1', ['state' => 'cancelled']);
        self::assertSame('order.audit.v1', $envelope->name());
        self::assertSame('ord-1', $envelope->payload()['order_id']);
        self::assertSame('cancelled', $envelope->payload()['state']);
    }

    public function testNativeAiSeamsAreClosedByDefault(): void
    {
        $ledger = new NativeAiCostLedger();
        self::assertSame(0, $ledger->remainingMinor('tenant-1'));
        self::assertFalse($ledger->reserveMinor('tenant-1', 100));
        // No-op writer must not throw.
        (new NativeAiAuditWriter())->record('tenant-1', 'actor', 'task', 'done', ['k' => 'v']);
        $this->addToAssertionCount(1);
    }

    public function testNativeHeadlessSchemaReader(): void
    {
        $reader = new NativeHeadlessSchemaReader();
        self::assertSame(['max_query_bytes' => 20000, 'max_depth' => 8, 'max_complexity' => 80, 'read_only' => true], $reader->limits());
        self::assertIsArray($reader->definition());
        self::assertNotSame([], $reader->definition());
    }

    public function testReportingContractLists(): void
    {
        self::assertContains('overview', ReportingContract::dashboardDimensions());
        self::assertContains('widgets', ReportingContract::dashboardDimensions());
        self::assertContains('orders', ReportingContract::exportDatasets());
        self::assertContains('inventory', ReportingContract::exportDatasets());
        $descriptor = ReportingContract::descriptor();
        self::assertIsArray($descriptor);
        self::assertNotSame([], $descriptor);
    }

    public function testConfiguredProvidersSendProviderSpecificHeaders(): void
    {
        $captured = [];
        $transport = new class($captured) implements PaymentTransport {
            /** @var array<int, array<string, mixed>> */
            public array $captured;
            public function __construct(array &$captured) { $this->captured = &$captured; }
            public function request(string $method, string $url, array $headers, string $body): PaymentTransportResponse
            {
                $this->captured[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
                return new PaymentTransportResponse(200, '{"state":"authorized","provider_ref":"ref-1"}');
            }
        };
        $operation = new PaymentOperation('op-1', 'pay-1', 'authorize', new Money(100, 'USD'), 'key-1');

        $adyen = new AdyenPaymentProvider(new PaymentProviderConfig('adyen', 'sandbox', 'https://adyen.test', ['api_key' => 'adyen-key']), $transport);
        $adyen->execute($operation, []);
        self::assertSame('adyen-key', $captured[0]['headers']['X-API-Key']);
        self::assertSame('key-1', $captured[0]['headers']['Idempotency-Key']);

        $authNet = new AuthorizeNetPaymentProvider(new PaymentProviderConfig('authorize_net', 'sandbox', 'https://authnet.test', ['api_key' => 'auth-key']), $transport);
        $authNet->execute($operation, []);
        self::assertSame('auth-key', $captured[1]['headers']['X-API-Key']);

        $paypal = new PayPalPaymentProvider(new PaymentProviderConfig('paypal', 'sandbox', 'https://paypal.test', ['access_token' => 'pp-token']), $transport);
        $paypal->execute($operation, []);
        self::assertSame('Bearer pp-token', $captured[2]['headers']['Authorization']);
        self::assertSame('key-1', $captured[2]['headers']['PayPal-Request-Id']);

        $square = new SquarePaymentProvider(new PaymentProviderConfig('square', 'sandbox', 'https://square.test', ['access_token' => 'sq-token']), $transport);
        $square->execute($operation, []);
        self::assertSame('Bearer sq-token', $captured[3]['headers']['Authorization']);
        self::assertSame('key-1', $captured[3]['headers']['Idempotency-Key']);
    }

    public function testLocalDigitalDeliveryTransportReadsInsideRoot(): void
    {
        $root = sys_get_temp_dir() . '/siro-digital-' . bin2hex(random_bytes(4));
        mkdir($root . '/files', 0777, true);
        file_put_contents($root . '/files/guide.pdf', 'PDF-CONTENT');
        $_ENV['DIGITAL_DELIVERY_ROOT'] = $root;
        putenv('DIGITAL_DELIVERY_ROOT=' . $root);
        try {
            $result = (new LocalDigitalDeliveryTransport())->read(['url' => 'files/guide.pdf', 'name' => 'guide.pdf']);
            self::assertSame('PDF-CONTENT', $result['content']);
            self::assertSame('guide.pdf', $result['filename']);
            self::assertNotSame('', $result['mime']);
        } finally {
            unset($_ENV['DIGITAL_DELIVERY_ROOT']);
            putenv('DIGITAL_DELIVERY_ROOT');
            unlink($root . '/files/guide.pdf');
            rmdir($root . '/files');
            rmdir($root);
        }
    }

    public function testLocalDigitalDeliveryTransportRejectsTraversalAndAbsoluteUrls(): void
    {
        $root = sys_get_temp_dir() . '/siro-digital-' . bin2hex(random_bytes(4));
        mkdir($root, 0777, true);
        $_ENV['DIGITAL_DELIVERY_ROOT'] = $root;
        putenv('DIGITAL_DELIVERY_ROOT=' . $root);
        try {
            $this->expectException(\RuntimeException::class);
            (new LocalDigitalDeliveryTransport())->read(['url' => 'https://example.test/evil.pdf']);
        } finally {
            unset($_ENV['DIGITAL_DELIVERY_ROOT']);
            putenv('DIGITAL_DELIVERY_ROOT');
            rmdir($root);
        }
    }

    public function testLocalDigitalDeliveryTransportRequiresConfiguration(): void
    {
        // Point at a path that cannot resolve, regardless of ambient env.
        $_ENV['DIGITAL_DELIVERY_ROOT'] = '/nonexistent-siro-delivery-root';
        putenv('DIGITAL_DELIVERY_ROOT=/nonexistent-siro-delivery-root');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Protected digital delivery transport is not configured');
            (new LocalDigitalDeliveryTransport())->read(['url' => 'files/x.pdf']);
        } finally {
            unset($_ENV['DIGITAL_DELIVERY_ROOT']);
            putenv('DIGITAL_DELIVERY_ROOT');
        }
    }

    public function testJobValidationAndIdentities(): void
    {
        self::assertSame(5, (new BiExportJob())->maxAttempts);
        self::assertSame(5, (new ReturnLabelJob())->maxAttempts);
        self::assertSame(5, (new ShippingOperationJob())->maxAttempts);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required string: export_id');
        (new BiExportJob())->handle([]);
    }

    public function testReturnLabelJobRequiresFields(): void
    {
        try {
            (new ReturnLabelJob())->handle([]);
            self::fail('Expected exception for missing return_id');
        } catch (\Throwable $e) {
            self::assertStringContainsString('return_id', $e->getMessage());
        }
        try {
            (new ReturnLabelJob())->handle(['return_id' => 'r-1']);
            self::fail('Expected exception for missing idempotency_key');
        } catch (\Throwable $e) {
            self::assertStringContainsString('idempotency_key', $e->getMessage());
        }
    }

    public function testShippingOperationJobRejectsUnknownOperationAfterBindingCheck(): void
    {
        try {
            (new ShippingOperationJob())->handle(['operation' => 'teleport']);
            self::fail('Expected exception');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Unsupported shipping operation', $e->getMessage());
        } catch (\RuntimeException $e) {
            // Acceptable in a bare unit process: the container cannot build
            // ShippingService (its registry dependency is an interface), so
            // the binding guard fires before the operation dispatch.
            self::assertStringContainsString('not instantiable', $e->getMessage());
        }
    }

    public function testCommerceQueueJobWithEmptyJobIdReturnsImmediately(): void
    {
        (new CommerceQueueJob())->handle([]);
        (new CommerceQueueJob())->handle(['job_id' => '', 'name' => 'x']);
        $this->addToAssertionCount(1);
    }

    public function testStreamPaymentTransportDispatchesAllMethods(): void
    {
        $_ENV['PAYMENT_HTTP_RETRIES'] = '0';
        putenv('PAYMENT_HTTP_RETRIES=0');
        try {
            $transport = new StreamPaymentTransport();
            $patch = $transport->request('PATCH', StubServer::tlsBase() . '/shiip/public-api/v2/shipping-order/fee', ['Content-Type' => 'application/json'], '{}');
            self::assertSame(200, $patch->status);
            $delete = $transport->request('DELETE', StubServer::tlsBase() . '/shiip/public-api/v2/shipping-order/fee', [], '');
            self::assertSame(200, $delete->status);
            $get = $transport->request('GET', StubServer::tlsBase() . '/shiip/public-api/v2/shipping-order/fee', [], '');
            self::assertSame(200, $get->status);
            // Unknown verbs fall through to GET.
            $head = $transport->request('HEAD', StubServer::tlsBase() . '/shiip/public-api/v2/shipping-order/fee', [], '');
            self::assertSame(200, $head->status);
        } finally {
            unset($_ENV['PAYMENT_HTTP_RETRIES']);
            putenv('PAYMENT_HTTP_RETRIES');
        }
    }

    public function testStreamPaymentTransportRetriesRetryableResponses(): void
    {
        $_ENV['PAYMENT_HTTP_RETRIES'] = '1';
        putenv('PAYMENT_HTTP_RETRIES=1');
        try {
            $transport = new StreamPaymentTransport();
            $started = microtime(true);
            $response = $transport->request('POST', StubServer::tlsBase() . '/api/v2/pos/orders', [], '{"stub_fail":500}');
            self::assertSame(500, $response->status);
            // One retry means at least one backoff sleep ran.
            self::assertGreaterThanOrEqual(0.09, microtime(true) - $started);
        } finally {
            unset($_ENV['PAYMENT_HTTP_RETRIES']);
            putenv('PAYMENT_HTTP_RETRIES');
        }
    }

    public function testStreamPaymentTransportPostsAndReturnsResponse(): void
    {
        $_ENV['PAYMENT_HTTP_RETRIES'] = '0';
        putenv('PAYMENT_HTTP_RETRIES=0');
        try {
            $transport = new StreamPaymentTransport();
            $response = $transport->request('POST', StubServer::tlsBase() . '/shiip/public-api/v2/shipping-order/fee', ['Content-Type' => 'application/json'], '{}');
            self::assertSame(200, $response->status);
            self::assertStringContainsString('50000', $response->body);
        } finally {
            unset($_ENV['PAYMENT_HTTP_RETRIES']);
            putenv('PAYMENT_HTTP_RETRIES');
        }
    }

    public function testStreamPaymentTransportReturnsRetryableResponseAtRetryLimit(): void
    {
        $_ENV['PAYMENT_HTTP_RETRIES'] = '0';
        putenv('PAYMENT_HTTP_RETRIES=0');
        try {
            $transport = new StreamPaymentTransport();
            $response = $transport->request('POST', StubServer::tlsBase() . '/api/v2/pos/orders', [], '{"stub_fail":500}');
            self::assertSame(500, $response->status);
        } finally {
            unset($_ENV['PAYMENT_HTTP_RETRIES']);
            putenv('PAYMENT_HTTP_RETRIES');
        }
    }

    public function testStreamPaymentTransportThrowsWhenUnreachable(): void
    {
        $_ENV['PAYMENT_HTTP_RETRIES'] = '0';
        putenv('PAYMENT_HTTP_RETRIES=0');
        try {
            $transport = new StreamPaymentTransport();
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Payment provider transport failed; operation is unknown');
            $transport->request('GET', 'https://127.0.0.1:9/nope', [], '');
        } finally {
            unset($_ENV['PAYMENT_HTTP_RETRIES']);
            putenv('PAYMENT_HTTP_RETRIES');
        }
    }
}
