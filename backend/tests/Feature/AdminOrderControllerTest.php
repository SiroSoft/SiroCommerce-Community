<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminOrderController;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Tests\TestCase;

/**
 * AdminOrderController — merchant order admin through OrderAdminService.
 *
 * The container cannot build the real COD provider (no class implements
 * CodPaymentGateway), so the PaymentProvider binding is replaced with a
 * stub whose refund always succeeds; everything else is real.
 */
final class AdminOrderControllerTest extends TestCase
{
    private AdminOrderController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $container = Container::getInstance();
        $container->instance(PaymentProvider::class, new StubRefundPaymentProvider());
        $this->controller = $container->make(AdminOrderController::class);
    }

    private function req(array $body = [], array $headers = [], ?array $user = null, array $params = [], array $query = []): Request
    {
        $request = new Request('POST', '/admin/orders', $query, $headers, $body);
        if ($user !== null) {
            $request->setUser($user);
        }
        if ($params !== []) {
            $request->setParams($params);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);

        return $payload['data'];
    }

    private static function scopeHeaders(): array
    {
        return ['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    /** @return array{0: string, 1: string} order id + number */
    private function seedOrder(string $state = 'pending', ?string $customerId = null): array
    {
        $id = 'ord-' . uniqid();
        $number = 'ORD-' . strtoupper(substr(uniqid(), -8));
        Database::table('orders')->insert([
            'id' => $id, 'number' => $number, 'customer_id' => $customerId,
            'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000,
            'state' => $state, 'store_id' => 'default', 'channel_id' => 'default',
            'idempotency_key' => 'idem-' . uniqid(), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return [$id, $number];
    }

    /** @return array{0: string, 1: string} line id + order id */
    private function seedOrderWithLine(string $state = 'pending'): array
    {
        [$orderId] = $this->seedOrder($state);
        $lineId = Ids::new();
        Database::table('order_lines')->insert([
            'id' => $lineId, 'order_id' => $orderId, 'variant_id' => 'var-1',
            'sku' => 'SKU-1', 'name' => 'Widget', 'qty' => 2, 'unit_price_minor' => 5000,
        ]);

        return [$lineId, $orderId];
    }

    private function seedPayment(string $orderId, string $state = 'captured'): string
    {
        $id = 'pay-' . uniqid();
        Database::table('payments')->insert([
            'id' => $id, 'order_id' => $orderId, 'provider' => 'cod',
            'amount_minor' => 10000, 'state' => $state, 'currency' => 'VND',
            'captured_amount_minor' => 10000, 'idempotency_key' => 'payidem-' . uniqid(),
        ]);

        return $id;
    }

    private function seedTimeline(string $orderId): void
    {
        Database::table('order_timeline_events')->insert([
            'id' => Ids::new(), 'order_id' => $orderId, 'event_type' => 'order.placed',
            'state' => 'pending', 'actor' => 'system', 'store_id' => 'default',
            'channel_id' => 'default', 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------------ index

    public function testIndexListsAndFilters(): void
    {
        [$pendingId] = $this->seedOrder('pending', 'cust-1');
        [$paidId] = $this->seedOrder('paid', 'cust-2');

        $all = $this->controller->index($this->req([], self::scopeHeaders()));
        self::assertSame(200, $all->statusCode());
        self::assertSame(2, (int) ($all->payload()['meta']['total'] ?? 0));

        $paid = $this->controller->index($this->req([], self::scopeHeaders(), null, [], ['status' => 'paid']));
        self::assertSame(1, (int) ($paid->payload()['meta']['total'] ?? 0));
        self::assertSame($paidId, self::data($paid)[0]['id']);

        $byCustomer = $this->controller->index($this->req([], self::scopeHeaders(), null, [], ['customer_id' => 'cust-1']));
        self::assertSame(1, (int) ($byCustomer->payload()['meta']['total'] ?? 0));
        self::assertSame($pendingId, self::data($byCustomer)[0]['id']);
    }

    public function testIndexResolvesMemberCustomerIdentity(): void
    {
        Database::table('users')->insert([
            'id' => 4242, 'name' => 'Member Buyer', 'email' => 'member@example.test',
            'password' => 'x', 'role' => 'customer', 'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        [$orderId] = $this->seedOrder('paid', '4242');

        $response = $this->controller->index($this->req([], self::scopeHeaders()));
        self::assertSame(200, $response->statusCode());
        $row = self::data($response)[0];
        self::assertSame($orderId, $row['id']);
        self::assertSame('Member Buyer', $row['user_name']);
        self::assertSame('member@example.test', $row['customer_email']);
    }

    public function testIndexInvalidDateIs422AndMissingScopeIs400(): void
    {
        // The date guard is a format regex only, so the invalid value must
        // fail the YYYY-MM-DD shape, not just be an impossible date.
        $bad = $this->controller->index($this->req([], self::scopeHeaders(), null, [], ['from' => 'not-a-date']));
        self::assertSame(422, $bad->statusCode());
        self::assertStringContainsString('Invalid from date', (string) $bad->payload()['message']);

        $noScope = $this->controller->index($this->req());
        self::assertSame(400, $noScope->statusCode());
    }

    // ------------------------------------------------------------------- show

    public function testShowHappyUnknown404AndMissingScope400(): void
    {
        [$orderId] = $this->seedOrder();
        $ok = $this->controller->show($this->req([], self::scopeHeaders(), null, ['id' => $orderId]));
        self::assertSame(200, $ok->statusCode());
        self::assertSame($orderId, self::data($ok)['id']);

        $missing = $this->controller->show($this->req([], self::scopeHeaders(), null, ['id' => 'ord-nope']));
        self::assertSame(404, $missing->statusCode());

        $noScope = $this->controller->show($this->req([], [], null, ['id' => $orderId]));
        self::assertSame(400, $noScope->statusCode());
    }

    // --------------------------------------------------------------- timeline

    public function testTimelineHappyUnknown404AndPartialScope403(): void
    {
        [$orderId] = $this->seedOrder();
        $this->seedTimeline($orderId);
        $ok = $this->controller->timeline($this->req([], self::scopeHeaders(), null, ['id' => $orderId]));
        self::assertSame(200, $ok->statusCode());
        self::assertCount(1, self::data($ok));
        self::assertSame('order.placed', self::data($ok)[0]['event_type']);

        $missing = $this->controller->timeline($this->req([], self::scopeHeaders(), null, ['id' => 'ord-nope']));
        self::assertSame(404, $missing->statusCode());

        $partial = $this->controller->timeline($this->req([], ['X-Store-Id' => 'default'], null, ['id' => $orderId]));
        self::assertSame(403, $partial->statusCode());
    }

    // ----------------------------------------------------------------- update

    public function testUpdateLineQtyRecomputesTotals(): void
    {
        [$lineId, $orderId] = $this->seedOrderWithLine();
        $response = $this->controller->update($this->req(
            ['lines' => [['id' => $lineId, 'qty' => 1]], 'shipping_minor' => 1000, 'reason' => 'Customer asked'],
            self::scopeHeaders(),
            ['id' => 1, 'email' => 'admin@example.com'],
            ['id' => $orderId],
        ));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        $data = self::data($response);
        self::assertSame(5000, (int) $data['subtotal_minor']);
        self::assertSame(6000, (int) $data['grand_total_minor']);
        $row = Database::select('SELECT qty FROM order_lines WHERE id = ?', [$lineId]);
        self::assertSame(1, (int) $row[0]['qty']);
        $events = Database::select("SELECT event_type FROM order_timeline_events WHERE order_id = ? AND event_type = 'order.edited'", [$orderId]);
        self::assertCount(1, $events);
    }

    public function testUpdateGuards(): void
    {
        [$lineId, $orderId] = $this->seedOrderWithLine();

        $unknownLine = $this->controller->update($this->req(
            ['lines' => [['id' => 'line-nope', 'qty' => 1]]],
            self::scopeHeaders(),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $unknownLine->statusCode());
        self::assertStringContainsString('Unknown order line', (string) $unknownLine->payload()['message']);

        $unknownOrder = $this->controller->update($this->req(
            ['lines' => [['id' => $lineId, 'qty' => 1]]],
            self::scopeHeaders(),
            null,
            ['id' => 'ord-nope'],
        ));
        self::assertSame(404, $unknownOrder->statusCode());

        [$paidLineId, $paidOrderId] = $this->seedOrderWithLine('paid');
        $notPending = $this->controller->update($this->req(
            ['lines' => [['id' => $paidLineId, 'qty' => 1]]],
            self::scopeHeaders(),
            null,
            ['id' => $paidOrderId],
        ));
        self::assertSame(422, $notPending->statusCode());
        self::assertStringContainsString('Only pending orders can be edited', (string) $notPending->payload()['message']);
    }

    // ------------------------------------------------------------- transition

    public function testTransitionHappyAndIllegalIs422(): void
    {
        // pending -> paid is illegal (pending allows awaiting_payment,
        // cancelled, failed); check it on a fresh pending order first.
        [$illegalOrderId] = $this->seedOrder();
        $illegal = $this->controller->transition($this->req(
            ['to' => 'paid'],
            self::scopeHeaders(),
            null,
            ['id' => $illegalOrderId],
        ));
        self::assertSame(422, $illegal->statusCode());
        self::assertStringContainsString('Illegal transition', (string) $illegal->payload()['message']);

        [$orderId] = $this->seedOrder();
        $response = $this->controller->transition($this->req(
            ['to' => 'awaiting_payment', 'reason' => 'Sent invoice'],
            self::scopeHeaders(),
            ['id' => 1, 'email' => 'admin@example.com'],
            ['id' => $orderId],
        ));
        self::assertSame(200, $response->statusCode());
        self::assertSame('awaiting_payment', self::data($response)['state']);
        $events = Database::select("SELECT event_type FROM order_timeline_events WHERE order_id = ? AND event_type = 'order.transitioned'", [$orderId]);
        self::assertCount(1, $events);

        $missing = $this->controller->transition($this->req(['to' => 'cancelled'], self::scopeHeaders(), null, ['id' => 'ord-nope']));
        self::assertSame(404, $missing->statusCode());
    }

    // ----------------------------------------------------------------- cancel

    public function testCancelHappyMissingKey422AndDoubleCancel409(): void
    {
        [$orderId] = $this->seedOrder();
        $ok = $this->controller->cancel($this->req(
            ['reason' => 'Customer asked'],
            array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'cancel-1']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(200, $ok->statusCode());
        self::assertSame('cancelled', self::data($ok)['state']);

        $noKey = $this->controller->cancel($this->req(['reason' => 'x'], self::scopeHeaders(), null, ['id' => $orderId]));
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('valid Idempotency-Key is required', (string) $noKey->payload()['message']);

        $again = $this->controller->cancel($this->req(
            ['reason' => 'again'],
            array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'cancel-2']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(409, $again->statusCode());
        self::assertStringContainsString('Illegal transition', (string) $again->payload()['message']);

        $missing = $this->controller->cancel($this->req(
            [],
            array_merge(self::scopeHeaders(), ['Idempotency-Key' => 'cancel-3']),
            null,
            ['id' => 'ord-nope'],
        ));
        self::assertSame(404, $missing->statusCode());
    }

    // ------------------------------------------------------------------ refund

    public function testRefundPartialAndFull(): void
    {
        [$orderId] = $this->seedOrder('paid');
        $this->seedPayment($orderId);

        $partial = $this->controller->refund($this->req(
            ['amount_minor' => 4000, 'reason' => 'Damaged'],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-1']),
            ['id' => 1, 'email' => 'admin@example.com'],
            ['id' => $orderId],
        ));
        self::assertSame(200, $partial->statusCode(), (string) json_encode($partial->payload()));
        self::assertSame('partially_refunded', self::data($partial)['state']);

        $full = $this->controller->refund($this->req(
            ['amount_minor' => 6000, 'reason' => 'Rest'],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-2']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(200, $full->statusCode());
        self::assertSame('refunded', self::data($full)['state']);
    }

    public function testRefundGuards(): void
    {
        [$orderId] = $this->seedOrder('paid');
        $this->seedPayment($orderId);
        $headers = array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-g1']);
        $this->controller->refund($this->req(['amount_minor' => 1000], $headers, null, ['id' => $orderId]));

        // Same key, different amount → 409 conflict.
        $conflict = $this->controller->refund($this->req(
            ['amount_minor' => 2000],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-g1']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(409, $conflict->statusCode());
        self::assertStringContainsString('Idempotency key conflicts', (string) $conflict->payload()['message']);

        // Over the remaining balance → 422.
        $over = $this->controller->refund($this->req(
            ['amount_minor' => 99999],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-g2']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $over->statusCode());
        self::assertStringContainsString('Invalid refund amount', (string) $over->payload()['message']);

        $missing = $this->controller->refund($this->req(
            ['amount_minor' => 1000],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-g3']),
            null,
            ['id' => 'ord-nope'],
        ));
        self::assertSame(404, $missing->statusCode());

        $noScope = $this->controller->refund($this->req(
            ['amount_minor' => 1000],
            ['idempotency-key' => 'ref-g4'],
            null,
            ['id' => $orderId],
        ));
        self::assertSame(400, $noScope->statusCode());
    }

    public function testRefundRemainingHappyAndNothingLeft422(): void
    {
        [$orderId] = $this->seedOrder('paid');
        $this->seedPayment($orderId);

        $ok = $this->controller->refundRemaining($this->req(
            ['reason' => 'Full return'],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-rem-1']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(200, $ok->statusCode());
        self::assertSame('refunded', self::data($ok)['state']);

        $again = $this->controller->refundRemaining($this->req(
            [],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-rem-2']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $again->statusCode());
        self::assertStringContainsString('Nothing left to refund', (string) $again->payload()['message']);
    }

    // ------------------------------------------------------------ gap top-up (clover-11)

    public function testRefundWithoutPaymentReturns422(): void
    {
        [$orderId] = $this->seedOrder('paid');
        // No payment row seeded: the service throws 'No payment to refund'.
        $response = $this->controller->refund($this->req(
            ['amount_minor' => 4000, 'reason' => 'Damaged'],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-nopay-1']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('No payment to refund', (string) $response->payload()['message']);
    }

    public function testRefundRemainingWithoutPaymentReturns422(): void
    {
        [$orderId] = $this->seedOrder('paid');
        $response = $this->controller->refundRemaining($this->req(
            ['reason' => 'Full return'],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-rem-nopay-1']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('No payment to refund', (string) $response->payload()['message']);
    }

    // ------------------------------------------------------------- refundLines

    public function testRefundLinesHappyAndGuards(): void
    {
        [$lineId, $orderId] = $this->seedOrderWithLine('paid');
        $this->seedPayment($orderId);

        $ok = $this->controller->refundLines($this->req(
            ['lines' => [['order_line_id' => $lineId, 'qty' => 1]], 'reason' => 'One damaged'],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-ln-1']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame('partially_refunded', self::data($ok)['state']);

        $noKey = $this->controller->refundLines($this->req(
            ['lines' => [['order_line_id' => $lineId, 'qty' => 1]]],
            self::scopeHeaders(),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $noKey->statusCode());
        self::assertStringContainsString('valid Idempotency-Key is required', (string) $noKey->payload()['message']);

        $badQty = $this->controller->refundLines($this->req(
            ['lines' => [['order_line_id' => $lineId, 'qty' => 99]]],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-ln-2']),
            null,
            ['id' => $orderId],
        ));
        self::assertSame(422, $badQty->statusCode());
        self::assertStringContainsString('Invalid refund line quantity', (string) $badQty->payload()['message']);

        // An order with a line but no payment: the service RuntimeException
        // maps to 409.
        [$nopayLineId, $nopayOrderId] = $this->seedOrderWithLine('paid');
        $noPayment = $this->controller->refundLines($this->req(
            ['lines' => [['order_line_id' => $nopayLineId, 'qty' => 1]]],
            array_merge(self::scopeHeaders(), ['idempotency-key' => 'ref-ln-3']),
            null,
            ['id' => $nopayOrderId],
        ));
        self::assertSame(409, $noPayment->statusCode());
        self::assertStringContainsString('No payment to refund', (string) $noPayment->payload()['message']);
    }
}

/** Test double: every provider operation succeeds as a refund. */
final class StubRefundPaymentProvider implements PaymentProvider
{
    /** @param array<string, mixed> $context @return array<string, mixed> */
    public function execute(PaymentOperation $operation, array $context): array
    {
        return ['state' => 'refunded', 'provider_ref' => 'stub-ref-' . $operation->paymentId];
    }

    /** @param array<string, string> $headers */
    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return false;
    }
}
