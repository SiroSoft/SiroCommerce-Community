<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Platform\Application\ParityService;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * ParityService: idempotent job enqueue, job state changes, audit redaction,
 * vendor reads, and inventory transfer projection.
 */
final class ParityServiceTest extends TestCase
{
    private ParityService $service;

    private CommerceScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ParityService();
        $this->scope = new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function enqueue(string $key = 'key-1', string $name = 'sync-products', array $payload = ['a' => 1]): array
    {
        return $this->service->enqueue(['name' => $name, 'payload' => $payload], $this->scope, $key, 'admin-1');
    }

    public function testEnqueueCreatesQueuedJobAndIsIdempotentForSamePayload(): void
    {
        $first = $this->enqueue();
        self::assertSame('queued', $first['state']);
        self::assertSame('sync-products', $first['name']);
        self::assertNotSame('', $first['id']);

        $again = $this->enqueue();
        self::assertSame($first['id'], $again['id']);
        self::assertSame('queued', $again['state']);
        self::assertSame(1, $this->countRows("SELECT COUNT(*) FROM commerce_jobs WHERE idempotency_key LIKE '%key-1'"));
    }

    public function testEnqueueRejectsConflictingPayloadForSameKey(): void
    {
        $this->enqueue();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Idempotency key conflicts');
        $this->enqueue('key-1', 'sync-products', ['a' => 2]);
    }

    public function testEnqueueValidatesKeyAndName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Valid Idempotency-Key is required');
        $this->service->enqueue(['name' => 'x'], $this->scope, 'bad key!', 'actor');
    }

    public function testEnqueueRequiresJobName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Job name is required');
        $this->service->enqueue(['payload' => []], $this->scope, 'key-2', 'actor');
    }

    public function testJobReturnsNullOutsideScopeAndRowInsideScope(): void
    {
        $created = $this->enqueue();
        $found = $this->service->job($created['id'], $this->scope);
        self::assertNotNull($found);
        self::assertSame('sync-products', $found['name']);
        self::assertNull($this->service->job($created['id'], new CommerceScope('other', 'web', 'en', 'VND')));
        self::assertNull($this->service->job('missing-id', $this->scope));
    }

    public function testChangeJobCancelsQueuedJobAndRejectsTerminalCancel(): void
    {
        $created = $this->enqueue();
        $changed = $this->service->changeJob($created['id'], 'cancel', $this->scope);
        self::assertSame('cancelled', $changed['state']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Job cannot be cancelled');
        $this->service->changeJob($created['id'], 'cancel', $this->scope);
    }

    public function testChangeJobRetriesCancelledJobAndRejectsQueuedRetry(): void
    {
        $created = $this->enqueue();
        $this->service->changeJob($created['id'], 'cancel', $this->scope);
        $retried = $this->service->changeJob($created['id'], 'retry', $this->scope);
        self::assertSame('queued', $retried['state']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Only failed jobs can be retried');
        $this->service->changeJob($created['id'], 'retry', $this->scope);
    }

    public function testChangeJobRejectsUnknownActionAndMissingJob(): void
    {
        $created = $this->enqueue();
        try {
            $this->service->changeJob($created['id'], 'explode', $this->scope);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Unsupported job action', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Job not found');
        $this->service->changeJob('missing-id', 'cancel', $this->scope);
    }

    public function testAuditRedactsPiiAndMasksActorEmail(): void
    {
        $this->enqueue();
        // enqueue() records job.enqueued with actor admin-1; add a PII-bearing audit row directly.
        Database::execute(
            "INSERT INTO commerce_audit_events (id, action, actor, payload_json, tenant_id, seller_id, site_id, store_id, channel_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)",
            ['audit-1', 'test.action', 'jane@example.test', json_encode(['email' => 'jane@example.test', 'phone' => '0901', 'nested' => ['token' => 't', 'ok' => 1]], JSON_THROW_ON_ERROR), null, null, null, 'default', 'web', date('Y-m-d H:i:s')],
        );
        $rows = $this->service->audit($this->scope, 10, 0);
        self::assertGreaterThanOrEqual(2, count($rows));
        $pii = null;
        foreach ($rows as $row) {
            if ($row['action'] === 'test.action') {
                $pii = $row;
            }
        }
        self::assertNotNull($pii);
        self::assertSame('j***@example.test', $pii['actor']);
        self::assertSame('[redacted]', $pii['payload']['email']);
        self::assertSame('[redacted]', $pii['payload']['phone']);
        self::assertSame('[redacted]', $pii['payload']['nested']['token']);
        self::assertSame(1, $pii['payload']['nested']['ok']);
    }

    public function testNotificationsAndVendorsReadScopedRows(): void
    {
        Database::execute(
            "INSERT INTO commerce_notification_events (id, event_name, state, payload_json, tenant_id, seller_id, site_id, store_id, channel_id, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)",
            ['notif-1', 'order.placed', 'queued', '{}', null, null, null, 'default', 'web', date('Y-m-d H:i:s')],
        );
        $notifications = $this->service->notifications($this->scope, 10, 0);
        self::assertCount(1, $notifications);
        self::assertSame('notif-1', $notifications[0]['id']);

        Database::execute(
            "INSERT INTO commerce_vendors (id, code, name, seller_id, tenant_id, store_id, state, status, profile_json, version, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
            ['vendor-1', 'V1', 'Vendor One', null, null, 'default', 'active', 'active', '{}', 1, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')],
        );
        $vendors = $this->service->vendors($this->scope, 10, 0);
        self::assertCount(1, $vendors);
        self::assertSame('V1', $vendors[0]['code']);
        self::assertSame('Vendor One', $this->service->vendor('vendor-1', $this->scope)['name']);
        self::assertNull($this->service->vendor('missing', $this->scope));
    }

    public function testTransferMovesStockBetweenSourcesAndRejectsUnknownSource(): void
    {
        $this->seedSources();
        Database::execute(
            "INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)",
            ['item-from', 'var-1', 'src-a', 10, 0],
        );
        Database::execute(
            "INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)",
            ['item-to', 'var-1', 'src-b', 0, 0],
        );

        $result = $this->service->transfer(
            ['from_source_id' => 'src-a', 'to_source_id' => 'src-b', 'variant_id' => 'var-1', 'qty' => 4],
            $this->scope,
            'transfer-key-1',
            'admin-1',
        );
        self::assertSame('completed', $result['state']);
        self::assertSame(6, $this->scalar("SELECT on_hand FROM inventory_items WHERE id = 'item-from'"));
        self::assertSame(4, $this->scalar("SELECT on_hand FROM inventory_items WHERE id = 'item-to'"));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Warehouse source is outside the commerce scope');
        $this->service->transfer(
            ['from_source_id' => 'src-a', 'to_source_id' => 'nope', 'variant_id' => 'var-1', 'qty' => 1],
            $this->scope,
            'transfer-key-2',
            'admin-1',
        );
    }

    public function testReserveHoldsStockAcrossSourcesThenReleaseFreesIt(): void
    {
        Database::execute(
            "INSERT INTO inventory_items (id, variant_id, source_id, on_hand, reserved) VALUES (?,?,?,?,?)",
            ['item-res', 'var-res', 'default', 10, 0],
        );
        $allocations = $this->service->reserve(
            ['variant_id' => 'var-res', 'qty' => 3, 'cart_id' => 'cart-1', 'ttl_seconds' => 900],
            $this->scope,
            'reserve-key-1',
        );
        self::assertNotSame([], $allocations);
        self::assertSame(3, $this->scalar("SELECT reserved FROM inventory_items WHERE id = 'item-res'"));

        $rows = Database::select("SELECT id FROM reservations WHERE variant_id = 'var-res' AND state = 'held'");
        self::assertCount(1, $rows);
        $reservationId = (string) ($rows[0]['id'] ?? '');
        $this->service->release($reservationId, $this->scope);
        $stateRows = Database::select("SELECT state FROM reservations WHERE id = '" . $reservationId . "'");
        self::assertSame('released', (string) ($stateRows[0]['state'] ?? ''));
        self::assertSame(0, $this->scalar("SELECT reserved FROM inventory_items WHERE id = 'item-res'"));
    }

    public function testReserveRejectsNonPositiveQty(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('qty must be > 0');
        $this->service->reserve(['variant_id' => 'var-res', 'qty' => 0], $this->scope, 'reserve-key-0');
    }

    public function testReleaseThrowsForMissingReservation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Reservation not found');
        $this->service->release('missing-reservation', $this->scope);
    }

    private function seedSources(): void
    {
        foreach (['src-a' => 'wh-a', 'src-b' => 'wh-b'] as $id => $warehouse) {
            Database::execute(
                "INSERT INTO inventory_sources (id, source_id, warehouse_id, store_id, site_id) VALUES (?,?,?,?,?)",
                ['inv-src-' . $id, $id, $warehouse, 'default', null],
            );
        }
    }

    private function countRows(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }

    private function scalar(string $sql): int
    {
        $rows = Database::select($sql);
        $first = $rows[0] ?? [];
        $value = is_array($first) ? (array_values($first)[0] ?? 0) : 0;
        return is_numeric($value) ? (int) $value : 0;
    }
}
