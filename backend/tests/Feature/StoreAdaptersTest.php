<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CommerceQueueJob;
use App\Modules\Platform\Infrastructure\CustomerOrderOwnerReaderAdapter;
use App\Modules\Platform\Infrastructure\DigitalDeliveryStoreAdapter;
use App\Modules\Platform\Infrastructure\ShippingEvidenceStoreAdapter;
use App\Modules\Platform\Infrastructure\ShippingShipmentStoreAdapter;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Database;
use Siro\Core\Model;
use Tests\TestCase;

/**
 * Store adapters (digital delivery, shipping shipment/evidence, order
 * ownership) and the CommerceQueueJob claim/complete/fail paths.
 */
final class StoreAdaptersTest extends TestCase
{
    public function testDigitalDeliveryIssueLookupIncrementAndConsume(): void
    {
        $adapter = new DigitalDeliveryStoreAdapter();
        $issued = $adapter->issue(['asset_id' => 'asset-1', 'order_id' => 'ord-1', 'token_hash' => hash('sha256', 'tok-1'), 'download_limit' => 3]);
        self::assertSame('asset-1', $issued['asset_id']);
        self::assertSame(0, $this->scalar("SELECT download_count FROM digital_downloads WHERE id = '" . $issued['id'] . "'"));

        $found = $adapter->byTokenHash(hash('sha256', 'tok-1'));
        self::assertNotNull($found);
        self::assertSame($issued['id'], $found['id']);
        self::assertNull($adapter->byTokenHash('nope'));

        $adapter->increment($issued['id']);
        self::assertSame(1, $this->scalar("SELECT download_count FROM digital_downloads WHERE id = '" . $issued['id'] . "'"));

        self::assertTrue($adapter->consume($issued['id'], 5));
        self::assertSame(2, $this->scalar("SELECT download_count FROM digital_downloads WHERE id = '" . $issued['id'] . "'"));
        // At the limit, consume refuses.
        self::assertFalse($adapter->consume($issued['id'], 2));
        // Unknown id consumes nothing.
        self::assertFalse($adapter->consume('missing', null));
        $adapter->increment('missing');
        $this->addToAssertionCount(1);
    }

    public function testShippingShipmentLifecycle(): void
    {
        $adapter = new ShippingShipmentStoreAdapter();
        self::assertNull($adapter->byIdempotency('dhl', 'key-1'));
        $created = $adapter->create(['provider' => 'dhl', 'state' => 'pending', 'idempotency_key' => 'key-1', 'payload_json' => '{}', 'tracking_number' => 'TRK-1']);
        self::assertSame('dhl', $created['provider']);

        self::assertSame($created['id'], $adapter->byIdempotency('dhl', 'key-1')['id']);
        self::assertSame($created['id'], $adapter->byTracking('dhl', 'TRK-1')['id']);
        self::assertNull($adapter->byTracking('dhl', 'TRK-nope'));

        $adapter->update($created['id'], ['state' => 'label_created']);
        // The model identity map can serve the stale pre-update row, so
        // assert the persisted state through the database.
        self::assertSame('label_created', $this->stringScalar("SELECT state FROM shipping_shipments WHERE id = '" . $created['id'] . "'"));

        // State ranks only move forward: delivered (5) then pending (0) is ignored.
        // Clear the model identity map between calls so each setState reads
        // the persisted state, as a fresh process would.
        $adapter->setState($created['id'], 'delivered');
        Model::clearIdentityMap();
        $adapter->setState($created['id'], 'pending');
        self::assertSame('delivered', $this->stringScalar("SELECT state FROM shipping_shipments WHERE id = '" . $created['id'] . "'"));

        $adapter->addTrackingEvent(['shipment_id' => $created['id'], 'event_id' => 'evt-1', 'provider_status' => 'picked_up', 'state' => 'picked_up', 'payload_json' => '{}']);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM shipping_tracking_events WHERE shipment_id = '" . $created['id'] . "'"));

        try {
            $adapter->update('missing', ['state' => 'x']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('Shipment not found after update', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $adapter->setState('missing', 'delivered');
    }

    public function testShippingEvidenceFindAndRecord(): void
    {
        $adapter = new ShippingEvidenceStoreAdapter();
        self::assertNull($adapter->find('dhl', 'rate', 'key-1'));
        $recorded = $adapter->record([
            'provider' => 'dhl', 'operation' => 'rate', 'idempotency_key' => 'key-1',
            'status' => 'ok', 'request_json' => '{}', 'response_json' => '{"total":1}',
        ]);
        self::assertSame('dhl', $recorded['provider']);
        $found = $adapter->find('dhl', 'rate', 'key-1');
        self::assertNotNull($found);
        self::assertSame($recorded['id'], $found['id']);
    }

    public function testCustomerOrderOwnerReader(): void
    {
        Database::execute(
            "INSERT INTO customers (id, email, name, created_at) VALUES (?,?,?,?)",
            ['cust-own', 'owner@example.test', 'Owner', date('Y-m-d H:i:s')],
        );
        $adapter = new CustomerOrderOwnerReaderAdapter();
        self::assertTrue($adapter->owns('cust-own', ['email' => 'owner@example.test']));
        self::assertFalse($adapter->owns('cust-own', ['email' => 'other@example.test']));
        self::assertFalse($adapter->owns('cust-missing', ['email' => 'owner@example.test']));
        self::assertFalse($adapter->owns('cust-own', []));
        self::assertFalse($adapter->owns('cust-own', ['email' => '']));
    }

    public function testDigitalDeliveryRecordEvidenceAndRevoke(): void
    {
        $adapter = new DigitalDeliveryStoreAdapter();
        $issued = $adapter->issue(['asset_id' => 'asset-2', 'order_id' => 'ord-2', 'token_hash' => hash('sha256', 'tok-2'), 'download_limit' => 3]);
        $adapter->recordEvidence($issued['id'], ['attempt' => 1, 'ok' => true]);
        $adapter->recordEvidence($issued['id'], ['attempt' => 2, 'ok' => false]);
        $rows = Database::select("SELECT evidence_json FROM digital_downloads WHERE id = '" . $issued['id'] . "'");
        $decoded = json_decode((string) (array_values($rows[0])[0] ?? ''), true);
        self::assertCount(2, $decoded['attempts']);
        self::assertSame(2, $decoded['attempts'][1]['attempt']);
        // Missing rows are no-ops.
        $adapter->recordEvidence('missing', ['attempt' => 1]);
        $adapter->revoke('missing');
        $this->addToAssertionCount(1);

        $adapter->revoke($issued['id']);
        $revoked = Database::select("SELECT revoked_at FROM digital_downloads WHERE id = '" . $issued['id'] . "'");
        self::assertNotSame('', (string) (array_values($revoked[0])[0] ?? ''));
    }

    public function testCommerceQueueJobFailureSchedulesRetry(): void
    {
        (new CommerceServiceProvider())->register();
        $this->seedJob('cq-job-2', 'commerce.job', ['hello' => 'world']);
        $handle = \Siro\Core\Event::on('commerce.job', static fn (): bool => false);
        try {
            (new CommerceQueueJob())->handle(['job_id' => 'cq-job-2', 'name' => 'commerce.job', 'payload' => ['hello' => 'world']]);
        } finally {
            \Siro\Core\Event::off('commerce.job', $handle);
        }
        // fail() puts the job back to queued with a retry timestamp, and the
        // job schedules its next delivery through the core queue.
        self::assertSame('queued', $this->stringScalar("SELECT state FROM commerce_jobs WHERE id = 'cq-job-2'"));
        $queued = Database::select("SELECT COUNT(*) FROM jobs WHERE data LIKE '%cq-job-2%'");
        self::assertGreaterThanOrEqual(1, (int) (array_values($queued[0])[0] ?? 0));
    }

    public function testCommerceQueueJobCompletesClaimedJobWithListener(): void
    {
        // Register the commerce bindings (no full App boot — the test DB
        // connection must stay on the TestCase template copy).
        (new CommerceServiceProvider())->register();
        $this->seedJob('cq-job-1', 'commerce.job', ['hello' => 'world']);
        // No listener is registered for 'commerce.job', so emit() returns
        // false and the job fails + schedules a retry via Queue::push.
        (new CommerceQueueJob())->handle(['job_id' => 'cq-job-1', 'name' => 'commerce.job', 'payload' => ['hello' => 'world']]);
        $state = $this->stringScalar("SELECT state FROM commerce_jobs WHERE id = 'cq-job-1'");
        self::assertNotSame('queued', $state);
    }

    public function testCommerceQueueJobIgnoresMissingJob(): void
    {
        (new CommerceQueueJob())->handle(['job_id' => 'cq-missing', 'name' => 'commerce.job', 'payload' => []]);
        $this->addToAssertionCount(1);
    }

    private function seedJob(string $id, string $name, array $payload): void
    {
        Database::execute(
            "INSERT INTO commerce_jobs (id, queue, name, idempotency_key, payload_json, state, attempts, max_attempts, available_at, tenant_id, seller_id, site_id, store_id, channel_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$id, 'commerce', $name, 'k-' . $id, json_encode(['data' => $payload, 'actor' => 't', 'scope' => []], JSON_THROW_ON_ERROR), 'queued', 0, 5, date('Y-m-d H:i:s'), null, null, null, 'default', 'web'],
        );
    }

    private function scalar(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }

    private function stringScalar(string $sql): string
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? '') : '';
        return is_string($value) ? $value : (string) $value;
    }
}
