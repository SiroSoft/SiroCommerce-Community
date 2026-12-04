<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReturnLabelJob;
use App\Jobs\ShippingOperationJob;
use App\Models\ReturnLine;
use App\Models\ReturnRequest;
use App\Modules\Fulfillment\Contracts\ReturnService;
use App\Modules\Shipping\Application\ShippingService;
use App\Modules\Shipping\Contracts\ShippingEvidenceStore;
use App\Modules\Shipping\Contracts\ShippingProviderRegistry;
use App\Modules\Shipping\Contracts\ShippingShipmentStore;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * ReturnLabelJob and ShippingOperationJob against the real provider-wired
 * services (DHL sandbox transport). Container instance overrides are used
 * only for the defensive invalid-binding branches and restored afterwards.
 */
final class JobsRealServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
    }

    protected function tearDown(): void
    {
        $this->restoreRealBindings();
        parent::tearDown();
    }

    public function testShippingOperationCreateViaRealService(): void
    {
        (new ShippingOperationJob())->handle([
            'operation' => 'create',
            'shipment' => [
                'provider' => 'dhl',
                'destination' => ['country' => 'VN', 'city' => 'Ho Chi Minh City'],
                'origin' => ['country' => 'VN'],
            ],
            'idempotency_key' => 'job-create-1',
        ]);
        $rows = Database::select("SELECT state FROM shipping_shipments WHERE provider = 'dhl' AND idempotency_key = 'job-create-1'");
        self::assertCount(1, $rows);
        self::assertSame('label_created', (string) (array_values($rows[0])[0] ?? ''));
    }

    public function testShippingOperationCancelViaRealService(): void
    {
        (new ShippingOperationJob())->handle([
            'operation' => 'cancel',
            'provider_shipment_id' => 'DHL-SANDBOX-abc',
            'idempotency_key' => 'job-cancel-1',
        ]);
        $rows = Database::select("SELECT COUNT(*) FROM shipping_provider_evidence WHERE provider = 'dhl' AND operation = 'cancel_shipment' AND idempotency_key = 'job-cancel-1'");
        self::assertSame(1, (int) (array_values($rows[0])[0] ?? 0));
    }

    public function testShippingOperationRejectsUnknownOperationWithRealBinding(): void
    {
        try {
            (new ShippingOperationJob())->handle(['operation' => 'teleport']);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Unsupported shipping operation', $e->getMessage());
        }
    }

    public function testShippingOperationCreateFailureMarksShipmentRetryable(): void
    {
        Database::execute(
            "INSERT INTO shipping_shipments (id, provider, state, idempotency_key, payload_json, created_at, updated_at) VALUES (?,?,?,?,?,?,?)",
            ['ship-retry-1', 'dhl', 'pending', 'job-retry-1', '{}', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')],
        );
        try {
            (new ShippingOperationJob())->handle([
                'operation' => 'create',
                'shipment' => ['provider' => 'dhl'],
                'idempotency_key' => 'job-retry-1',
            ]);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Shipment destination is required', $e->getMessage());
        }
        $rows = Database::select("SELECT state FROM shipping_shipments WHERE id = 'ship-retry-1'");
        self::assertSame('retryable', (string) (array_values($rows[0])[0] ?? ''));
    }

    public function testShippingOperationRejectsInvalidBinding(): void
    {
        $container = Container::getInstance();
        $container->instance(ShippingService::class, new \stdClass());
        try {
            (new ShippingOperationJob())->handle(['operation' => 'create', 'shipment' => [], 'idempotency_key' => 'k']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Shipping service binding is invalid', $e->getMessage());
        } finally {
            $this->restoreRealBindings();
        }
    }

    public function testReturnLabelJobCreatesLabelViaRealService(): void
    {
        ReturnRequest::create([
            'id' => 'ret-job-1', 'order_id' => 'ord-job-1', 'fulfillment_id' => 'ful-job-1',
            'state' => 'requested', 'idempotency_key' => 'ret-key-1', 'reason' => 'damaged',
        ]);
        ReturnLine::create(['id' => 'retline-1', 'return_id' => 'ret-job-1', 'order_line_id' => 'line-1', 'qty' => 1, 'reason' => 'damaged']);
        (new ReturnLabelJob())->handle([
            'return_id' => 'ret-job-1',
            'idempotency_key' => 'label-key-1',
            'shipping' => ['carrier' => 'dhl', 'service' => 'express'],
        ]);
        $row = ReturnRequest::find('ret-job-1');
        self::assertNotNull($row);
        self::assertSame('label_created', (string) $row->getAttribute('label_state'));
        self::assertNotSame('', (string) $row->getAttribute('label_provider_ref'));
    }

    public function testReturnLabelJobMissingReturnThrows(): void
    {
        try {
            (new ReturnLabelJob())->handle(['return_id' => 'ret-missing', 'idempotency_key' => 'label-key-2']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Return not found', $e->getMessage());
        }
    }

    public function testReturnLabelJobRejectsInvalidBinding(): void
    {
        $container = Container::getInstance();
        $container->instance(ReturnService::class, new \stdClass());
        try {
            (new ReturnLabelJob())->handle(['return_id' => 'ret-job-1', 'idempotency_key' => 'label-key-3']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Return service binding is invalid', $e->getMessage());
        } finally {
            $this->restoreRealBindings();
        }
    }

    private function restoreRealBindings(): void
    {
        $container = Container::getInstance();
        try {
            $container->instance(ShippingService::class, new ShippingService(
                $container->make(ShippingProviderRegistry::class),
                $container->make(ShippingEvidenceStore::class),
                $container->make(ShippingShipmentStore::class),
            ));
        } catch (\Throwable) {
            // Best effort: leave the container as-is if wiring is unavailable.
        }
        try {
            $container->instance(ReturnService::class, $container->make(\App\Modules\Fulfillment\Application\ReturnManager::class));
        } catch (\Throwable) {
            // Best effort.
        }
    }
}
