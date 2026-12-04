<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Customer\Application\CustomerCommerceService;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

final class CustomerCommerceServiceTest extends TestCase
{
    private CustomerCommerceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->service = Container::getInstance()->make(CustomerCommerceService::class);
    }

    private function seedCustomer(string $email = 'owner@example.com'): string
    {
        $id = Ids::new();
        Database::table('customers')->insert([
            'id' => $id, 'email' => $email, 'name' => 'Owner',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedOrder(string $customerId, string $storeId = 'default', string $channelId = 'default'): string
    {
        $id = 'ord-' . uniqid();
        Database::table('orders')->insert([
            'id' => $id, 'number' => 'ORD-' . uniqid(), 'customer_id' => $customerId,
            'subtotal_minor' => 100000, 'grand_total_minor' => 100000,
            'idempotency_key' => 'idem-' . uniqid(),
            'store_id' => $storeId, 'channel_id' => $channelId,
        ]);
        return $id;
    }

    private function seedFulfillment(string $orderId): string
    {
        $id = Ids::new();
        Database::table('fulfillment_orders')->insert([
            'id' => $id, 'order_id' => $orderId, 'state' => 'allocated',
            'idempotency_key' => 'ful-' . uniqid(), 'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedReturn(string $orderId, string $fulfillmentId): string
    {
        $id = Ids::new();
        Database::table('return_requests')->insert([
            'id' => $id, 'order_id' => $orderId, 'fulfillment_id' => $fulfillmentId,
            'state' => 'requested', 'idempotency_key' => 'ret-' . uniqid(),
            'reason' => 'changed mind', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedDelivery(string $aggregateId, string $event, string $state, int $attempts = 0, ?string $sentAt = null): void
    {
        Database::table('order_notification_deliveries')->insert([
            'id' => Ids::new(), 'delivery_key' => 'dlv-' . uniqid(),
            'event_name' => $event, 'aggregate_id' => $aggregateId, 'template' => 'order',
            'state' => $state, 'attempts' => $attempts,
            'sent_at' => $sentAt, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testOrderReturnsListsReturnsForOrder(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $fulfillmentId = $this->seedFulfillment($orderId);
        $returnId = $this->seedReturn($orderId, $fulfillmentId);
        $result = $this->service->orderReturns($orderId, 1, 20);
        self::assertSame(1, $result['meta']['total']);
        self::assertSame($returnId, $result['data'][0]['id']);
        self::assertSame([], $this->service->orderReturns('ord-nope', 1, 20)['data']);
    }

    public function testReturnFindsReturnForOrder(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $fulfillmentId = $this->seedFulfillment($orderId);
        $returnId = $this->seedReturn($orderId, $fulfillmentId);
        $found = $this->service->return($orderId, $returnId);
        self::assertNotNull($found);
        self::assertSame('requested', $found['state']);
        self::assertNull($this->service->return('ord-nope', $returnId));
        self::assertNull($this->service->return($orderId, 'ret-nope'));
    }

    public function testNotificationsForOrderMapsEventsAndStates(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $fulfillmentId = $this->seedFulfillment($orderId);
        $returnId = $this->seedReturn($orderId, $fulfillmentId);
        $this->seedDelivery($orderId, 'order.placed', 'sent', 1, '2026-12-03 10:00:00');
        $this->seedDelivery($orderId, 'payment.failed', 'failed', 3);
        $this->seedDelivery($fulfillmentId, 'fulfillment.shipped', 'sending', 1);
        $this->seedDelivery($fulfillmentId, 'fulfillment.delivered', 'delivered', 1, '2026-12-03 11:00:00');
        $this->seedDelivery($returnId, 'refund.completed', 'sent', 1);
        $this->seedDelivery($returnId, 'something.else', 'queued', 0);

        $rows = $this->service->notificationsForOrder($customerId, $orderId);
        self::assertCount(6, $rows);
        $byEvent = [];
        foreach ($rows as $row) $byEvent[$row['event']] = $row;
        self::assertSame('sent', $byEvent['order_placed']['state']);
        self::assertSame(1, $byEvent['order_placed']['attempts']);
        self::assertSame('2026-12-03 10:00:00', $byEvent['order_placed']['sent_at']);
        self::assertNull($byEvent['order_placed']['issue']);
        self::assertSame('delivery_attention_required', $byEvent['payment_failed']['issue']);
        self::assertSame('delivery_attention_required', $byEvent['fulfillment_shipped']['issue']);
        self::assertSame('delivered', $byEvent['fulfillment_delivered']['state']);
        self::assertSame('sent', $byEvent['refund_completed']['state']);
        self::assertSame('unknown', $byEvent['unknown']['event']);
        self::assertNull($byEvent['unknown']['issue']);
    }

    public function testNotificationsForOrderMapsRemainingEvents(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $this->seedDelivery($orderId, 'payment.captured', 'sent');
        $this->seedDelivery($orderId, 'fulfillment.ready_for_pickup', 'sent');
        $this->seedDelivery($orderId, 'fulfillment.picked_up', 'sent');
        $this->seedDelivery($orderId, 'order.refunded', 'sent');
        $rows = $this->service->notificationsForOrder($customerId, $orderId);
        $events = array_column($rows, 'event');
        self::assertContains('payment_captured', $events);
        self::assertContains('pickup_ready', $events);
        self::assertContains('pickup_collected', $events);
        self::assertContains('refund_completed', $events);
    }

    public function testNotificationsForOrderEmptyForForeignOrder(): void
    {
        $customerId = $this->seedCustomer();
        $otherId = $this->seedCustomer('other@example.com');
        $orderId = $this->seedOrder($otherId);
        $this->seedDelivery($orderId, 'order.placed', 'sent');
        self::assertSame([], $this->service->notificationsForOrder($customerId, $orderId));
        self::assertSame([], $this->service->notificationsForOrder($customerId, 'ord-nope'));
    }

    public function testNotificationHistoryMapsStatuses(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $this->seedDelivery($orderId, 'order.placed', 'sent', 0, '2026-12-03 10:00:00');
        $this->seedDelivery($orderId, 'payment.captured', 'delivered');
        $this->seedDelivery($orderId, 'payment.failed', 'failed');
        $this->seedDelivery($orderId, 'fulfillment.shipped', 'queued');
        $this->seedDelivery($orderId, 'fulfillment.delivered', 'sending');
        $this->seedDelivery($orderId, 'something.else', 'failed');

        $result = $this->service->notificationHistory($customerId, new CommerceScope('default', 'default', 'en', 'USD'), 1, 20);
        self::assertSame(6, $result['meta']['total']);
        self::assertSame(1, $result['meta']['last_page']);
        $byEvent = [];
        foreach ($result['data'] as $row) $byEvent[$row['event']] = $row;
        self::assertSame('sent', $byEvent['order_placed']['status']);
        self::assertSame('2026-12-03 10:00:00', $byEvent['order_placed']['sent_at']);
        self::assertSame('sent', $byEvent['payment_captured']['status']);
        self::assertSame('not_delivered', $byEvent['payment_failed']['status']);
        self::assertSame('processing', $byEvent['fulfillment_shipped']['status']);
        self::assertSame('processing', $byEvent['fulfillment_delivered']['status']);
        self::assertSame('not_delivered', $byEvent['unknown']['status']);
    }

    public function testNotificationHistoryMapsRemainingEvents(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $this->seedDelivery($orderId, 'fulfillment.ready_for_pickup', 'sent');
        $this->seedDelivery($orderId, 'fulfillment.picked_up', 'sent');
        $this->seedDelivery($orderId, 'order.refunded', 'sent');
        $result = $this->service->notificationHistory($customerId, new CommerceScope('default', 'default', 'en', 'USD'), 1, 20);
        $events = array_column($result['data'], 'event');
        self::assertContains('pickup_ready', $events);
        self::assertContains('pickup_collected', $events);
        self::assertContains('refund_completed', $events);
    }

    public function testNotificationHistoryIsScopedToStoreAndChannel(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId, 'other-store', 'default');
        $this->seedDelivery($orderId, 'order.placed', 'sent');
        $result = $this->service->notificationHistory($customerId, new CommerceScope('default', 'default', 'en', 'USD'), 1, 20);
        self::assertSame(0, $result['meta']['total']);
        self::assertSame([], $result['data']);
    }

    public function testNotificationHistoryClampsPageAndPerPage(): void
    {
        $customerId = $this->seedCustomer();
        $orderId = $this->seedOrder($customerId);
        $this->seedDelivery($orderId, 'order.placed', 'sent');
        $result = $this->service->notificationHistory($customerId, new CommerceScope('default', 'default', 'en', 'USD'), 0, 100);
        self::assertSame(1, $result['meta']['page']);
        self::assertSame(50, $result['meta']['per_page']);
        self::assertSame(1, $result['meta']['total']);
        self::assertSame(1, $result['meta']['last_page']);
    }

    public function testNotificationHistoryEmpty(): void
    {
        $customerId = $this->seedCustomer();
        $result = $this->service->notificationHistory($customerId, new CommerceScope('default', 'default', 'en', 'USD'), 1, 20);
        self::assertSame(0, $result['meta']['total']);
        self::assertSame([], $result['data']);
        self::assertSame(1, $result['meta']['last_page']);
    }
}
