<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Platform\Application\ParityService;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * N12: admin notification events carry persisted read-state. The bell lists
 * unread-only; dismissing an event (or Mark all as read) marks it read, and
 * it stays dismissed across reloads.
 */
final class NotificationMarkReadTest extends TestCase
{
    private ParityService $parity;

    private CommerceScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parity = new ParityService();
        $this->scope = new CommerceScope('default', 'web', 'en', 'VND');
        $this->seed('evt-1', 'order.placed', 'ord-1', '2026-12-03 10:00:00');
        $this->seed('evt-2', 'order.shipped', 'ord-2', '2026-12-03 11:00:00');
        $this->seed('evt-3', 'stock.low', null, '2026-12-03 12:00:00');
    }

    public function testListIncludesReadStateAndUnreadOnlyFilters(): void
    {
        $all = $this->parity->notifications($this->scope, 50, 0);
        self::assertCount(3, $all);
        self::assertSame(['evt-3', 'evt-2', 'evt-1'], array_column($all, 'id'));
        foreach ($all as $row) self::assertFalse($row['is_read']);

        $unread = $this->parity->notifications($this->scope, 50, 0, true);
        self::assertCount(3, $unread);
    }

    public function testMarkOneReadPersistsAndIsIdempotent(): void
    {
        $row = $this->parity->markNotificationRead($this->scope, 'evt-2', 'admin@shop.test');
        self::assertSame('evt-2', $row['id']);
        self::assertTrue($row['is_read']);
        self::assertNotSame('', (string) $row['read_at']);
        self::assertSame('admin@shop.test', $row['read_by']);

        // Still listed in the full list, excluded from unread-only.
        $all = $this->parity->notifications($this->scope, 50, 0);
        self::assertCount(3, $all);
        $unread = $this->parity->notifications($this->scope, 50, 0, true);
        self::assertSame(['evt-3', 'evt-1'], array_column($unread, 'id'));

        // Re-marking is a no-op, not an error, and keeps the first read_at.
        $again = $this->parity->markNotificationRead($this->scope, 'evt-2', 'other@shop.test');
        self::assertTrue($again['is_read']);
        self::assertSame($row['read_at'], $again['read_at']);
    }

    public function testMarkAllReadMarksOnlyUnreadInScope(): void
    {
        $this->parity->markNotificationRead($this->scope, 'evt-1', 'admin@shop.test');
        $marked = $this->parity->markAllNotificationsRead($this->scope, 'admin@shop.test');
        self::assertSame(2, $marked);
        self::assertCount(0, $this->parity->notifications($this->scope, 50, 0, true));
        self::assertSame(0, $this->parity->markAllNotificationsRead($this->scope, 'admin@shop.test'));
    }

    public function testMarkUnknownEventIsNotFound(): void
    {
        try {
            $this->parity->markNotificationRead($this->scope, 'evt-nope', 'admin@shop.test');
            self::fail('An unknown event must be not found');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not found', strtolower($exception->getMessage()));
        }
    }

    public function testMarkReadDoesNotCrossScopes(): void
    {
        $this->seed('evt-other-store', 'order.placed', 'ord-9', '2026-12-03 12:30:00', 'other-store');
        $other = new CommerceScope('other-store', 'web', 'en', 'VND');
        self::assertCount(1, $this->parity->notifications($other, 50, 0));

        try {
            $this->parity->markNotificationRead($this->scope, 'evt-other-store', 'admin@shop.test');
            self::fail('An event from another store must be not found in this scope');
        } catch (\RuntimeException) {
            // Expected.
        }
        self::assertCount(1, $this->parity->notifications($other, 50, 0, true));
        self::assertCount(3, $this->parity->notifications($this->scope, 50, 0, true));
    }

    private function seed(string $id, string $event, ?string $orderId, string $createdAt, string $storeId = 'default'): void
    {
        Database::connection()->prepare(
            'INSERT INTO commerce_notification_events (id, event_name, customer_id, order_id, state, payload_json, tenant_id, seller_id, site_id, store_id, channel_id, created_at) VALUES (?, ?, NULL, ?, ?, ?, NULL, NULL, NULL, ?, ?, ?)',
        )->execute([$id, $event, $orderId, 'queued', '{}', $storeId, 'web', $createdAt]);
    }
}
