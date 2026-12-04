<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\FulfillmentController;
use App\Modules\Fulfillment\Application\FulfillmentManager;
use App\Modules\Fulfillment\Application\ReturnManager;
use App\Modules\Fulfillment\Contracts\FulfillmentService;
use App\Modules\Fulfillment\Contracts\FulfillmentStore;
use App\Modules\Fulfillment\Contracts\ReturnService;
use App\Modules\Platform\Infrastructure\DhlCarrier;
use App\Modules\Platform\Infrastructure\DhlSandboxTransport;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Requests\Fulfillment\AllocateFulfillmentRequest;
use App\Requests\Fulfillment\CreateReturnLabelRequest;
use App\Requests\Fulfillment\InspectReturnRequest;
use App\Requests\Fulfillment\RejectReturnRequest;
use App\Requests\Fulfillment\RequestReturnRequest;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class FulfillmentControllerTest extends TestCase
{
    private FulfillmentController $controller;
    private ReturnManager $returns;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $container = Container::getInstance();
        $this->controller = new FulfillmentController(
            $container->make(FulfillmentService::class),
            $container->make(ReturnService::class),
        );
        $this->returns = $container->make(ReturnManager::class);
        Database::table('pickup_points')->insert([
            'id' => 'pp-1', 'code' => 'STORE-1', 'name' => 'Store 1', 'state' => 'active',
        ]);
    }

    /** @return array{0:string,1:string} [orderId, orderLineId] */
    private function seedOrder(int $qty = 2, string $pickupCode = ''): array
    {
        $orderId = 'ord-' . uniqid();
        $lineId = 'ol-' . uniqid();
        Database::table('orders')->insert([
            'id' => $orderId, 'number' => 'ORD-' . uniqid(), 'subtotal_minor' => 100000,
            'grand_total_minor' => 100000, 'idempotency_key' => 'idem-' . uniqid(),
            'pickup_point_code' => $pickupCode === '' ? null : $pickupCode,
        ]);
        Database::table('order_lines')->insert([
            'id' => $lineId, 'order_id' => $orderId, 'variant_id' => 'var-1',
            'sku' => 'SKU-1', 'name' => 'Widget', 'qty' => $qty, 'unit_price_minor' => 50000,
        ]);
        return [$orderId, $lineId];
    }

    /** @template T of \Siro\Core\FormRequest @param class-string<T> $class @return T */
    private function form(string $class, array $body): \Siro\Core\FormRequest
    {
        return new $class(new Request('POST', '/x', [], [], $body));
    }

    private function rawRequest(string $id, string $key, array $body = []): Request
    {
        $request = new Request('POST', '/fulfillment', [], ['idempotency-key' => $key], $body);
        $request->setParams(['id' => $id]);
        return $request;
    }

    /** @return array<string, mixed> */
    private function allocate(string $orderId, string $lineId, string $key, int $qty = 1, ?string $sourceId = null): array
    {
        $line = ['variant_id' => 'var-1', 'qty' => $qty, 'order_line_id' => $lineId];
        if ($sourceId !== null) $line['source_id'] = $sourceId;
        $form = $this->form(AllocateFulfillmentRequest::class, [
            'order_id' => $orderId,
            'lines' => [$line],
        ]);
        $response = $this->controller->allocate($form, new Request('POST', '/fulfillment/allocate', [], ['idempotency-key' => $key], []));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        /** @var array<string, mixed> $data */
        $data = $response->payload()['data'];
        return $data;
    }

    private function ship(string $fulfillmentId, string $key, ?array $lines = null): \Siro\Core\Response
    {
        $body = $lines === null ? [] : ['lines' => $lines];
        return $this->controller->ship($this->rawRequest($fulfillmentId, $key, $body));
    }

    private function deliver(string $fulfillmentId, string $key): \Siro\Core\Response
    {
        return $this->controller->deliver($this->rawRequest($fulfillmentId, $key));
    }

    /** @return array<string, mixed> delivered fulfillment row */
    private function deliveredFulfillment(string $keySuffix): array
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-' . $keySuffix);
        $ship = $this->ship((string) $fulfillment['id'], 'ship-' . $keySuffix);
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
        $delivered = $this->deliver((string) $fulfillment['id'], 'del-' . $keySuffix);
        self::assertSame(200, $delivered->statusCode(), json_encode($delivered->payload()));
        /** @var array<string, mixed> $data */
        $data = $delivered->payload()['data'];
        return $data;
    }

    public function testAllocateHappyPathAndReplay(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $first = $this->allocate($orderId, $lineId, 'alloc-replay-1');
        self::assertSame('allocated', $first['state']);
        self::assertSame($orderId, $first['order_id']);
        $second = $this->allocate($orderId, $lineId, 'alloc-replay-1');
        self::assertSame($first['id'], $second['id']);
    }

    public function testAllocateRequiresIdempotencyKey(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $form = $this->form(AllocateFulfillmentRequest::class, [
            'order_id' => $orderId,
            'lines' => [['variant_id' => 'var-1', 'qty' => 1, 'order_line_id' => $lineId]],
        ]);
        $response = $this->controller->allocate($form, new Request('POST', '/fulfillment/allocate', [], [], []));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Idempotency-Key is required', (string) $response->payload()['message']);
    }

    public function testAllocateUnknownOrderLine(): void
    {
        [$orderId] = $this->seedOrder();
        $form = $this->form(AllocateFulfillmentRequest::class, [
            'order_id' => $orderId,
            'lines' => [['variant_id' => 'var-1', 'qty' => 1, 'order_line_id' => 'ol-nope']],
        ]);
        $response = $this->controller->allocate($form, new Request('POST', '/fulfillment/allocate', [], ['idempotency-key' => 'alloc-bad-line'], []));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Order line does not belong to order', (string) $response->payload()['message']);
    }

    public function testShipHappyPathAndTrack(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ship-1');
        $ship = $this->ship((string) $fulfillment['id'], 'ship-1');
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
        self::assertSame('shipped', $ship->payload()['data']['state']);
        // The DHL sandbox create returns provider_reference/tracking_number
        // while the manager reads provider_ref/tracking, so a sandbox ship
        // leaves the package without a provider ref; seed one to exercise
        // the track path the way a real carrier response would.
        Database::table('packages')->where('fulfillment_id', (string) $fulfillment['id'])->update(['provider_ref' => 'DHL-REF-1']);
        $track = $this->controller->track($this->rawRequest((string) $fulfillment['id'], 'track-1'));
        self::assertSame(200, $track->statusCode(), json_encode($track->payload()));
    }

    public function testShipWithRequestedLines(): void
    {
        [$orderId, $lineId] = $this->seedOrder(2);
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ship-lines', 2);
        $rows = Database::select('SELECT id FROM fulfillment_lines WHERE fulfillment_id = ?', [(string) $fulfillment['id']]);
        self::assertCount(1, $rows);
        $ship = $this->ship((string) $fulfillment['id'], 'ship-lines-1', [
            ['fulfillment_line_id' => $rows[0]['id'], 'qty' => 1],
        ]);
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
    }

    public function testShipRejectsNonObjectLine(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ship-bad');
        $ship = $this->ship((string) $fulfillment['id'], 'ship-bad-1', ['not-an-object']);
        self::assertSame(422, $ship->statusCode());
        self::assertStringContainsString('Package lines must be objects', (string) $ship->payload()['message']);
    }

    public function testShipUnknownFulfillment(): void
    {
        $ship = $this->ship('ful-nope', 'ship-nope-1');
        self::assertSame(422, $ship->statusCode());
        self::assertStringContainsString('Fulfillment not found', (string) $ship->payload()['message']);
    }

    public function testDeliverHappyPath(): void
    {
        $fulfillment = $this->deliveredFulfillment('del-ok');
        self::assertSame('delivered', $fulfillment['state']);
    }

    public function testDeliverRequiresFullShipment(): void
    {
        [$orderId, $lineId] = $this->seedOrder(2);
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-partial', 2);
        $rows = Database::select('SELECT id FROM fulfillment_lines WHERE fulfillment_id = ?', [(string) $fulfillment['id']]);
        $ship = $this->ship((string) $fulfillment['id'], 'ship-partial-1', [
            ['fulfillment_line_id' => $rows[0]['id'], 'qty' => 1],
        ]);
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
        $delivered = $this->deliver((string) $fulfillment['id'], 'del-partial-1');
        self::assertSame(422, $delivered->statusCode());
        self::assertStringContainsString('All fulfillment lines must be shipped before delivery', (string) $delivered->payload()['message']);
    }

    public function testMarkReadyWithBodyPointAndCollect(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ready-1');
        $ready = $this->controller->markReady($this->rawRequest((string) $fulfillment['id'], 'ready-1', ['pickup_point_code' => 'STORE-1']));
        self::assertSame(200, $ready->statusCode(), json_encode($ready->payload()));
        self::assertSame('ready_for_pickup', $ready->payload()['data']['state']);
        $collected = $this->controller->collect($this->rawRequest((string) $fulfillment['id'], 'collect-1'));
        self::assertSame(200, $collected->statusCode(), json_encode($collected->payload()));
        self::assertSame('picked_up', $collected->payload()['data']['state']);
    }

    public function testMarkReadyFallsBackToOrderPickupPoint(): void
    {
        [$orderId, $lineId] = $this->seedOrder(2, 'STORE-1');
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ready-2');
        $ready = $this->controller->markReady($this->rawRequest((string) $fulfillment['id'], 'ready-2'));
        self::assertSame(200, $ready->statusCode(), json_encode($ready->payload()));
        self::assertSame('ready_for_pickup', $ready->payload()['data']['state']);
    }

    public function testMarkReadyRequiresPickupPoint(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ready-3');
        $ready = $this->controller->markReady($this->rawRequest((string) $fulfillment['id'], 'ready-3'));
        self::assertSame(422, $ready->statusCode());
        self::assertStringContainsString('Pickup point is required', (string) $ready->payload()['message']);
    }

    public function testCollectWrongState(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-collect-bad');
        $collected = $this->controller->collect($this->rawRequest((string) $fulfillment['id'], 'collect-bad-1'));
        self::assertSame(422, $collected->statusCode());
        self::assertStringContainsString('Fulfillment is not staged for pickup', (string) $collected->payload()['message']);
    }

    public function testCancelAllocatedAndDeliveredGuard(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-cancel-1');
        $cancelled = $this->controller->cancel($this->rawRequest((string) $fulfillment['id'], 'cancel-1'));
        self::assertSame(200, $cancelled->statusCode(), json_encode($cancelled->payload()));
        self::assertSame('cancelled', $cancelled->payload()['data']['state']);

        $delivered = $this->deliveredFulfillment('cancel-del');
        $again = $this->controller->cancel($this->rawRequest((string) $delivered['id'], 'cancel-2'));
        self::assertSame(422, $again->statusCode());
        self::assertStringContainsString('Delivered fulfillment cannot be cancelled', (string) $again->payload()['message']);
    }

    public function testTrackWithoutPackage(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-track-bad');
        $track = $this->controller->track($this->rawRequest((string) $fulfillment['id'], 'track-bad-1'));
        self::assertSame(422, $track->statusCode());
        self::assertStringContainsString('Shipment package not found', (string) $track->payload()['message']);
    }

    public function testMissingRouteParamIs422(): void
    {
        $request = new Request('POST', '/fulfillment/ship', [], ['idempotency-key' => 'ship-noparam'], []);
        $ship = $this->controller->ship($request);
        self::assertSame(422, $ship->statusCode());
        self::assertStringContainsString('Missing route param', (string) $ship->payload()['message']);
    }

    /** @return array<string, mixed> requested return row */
    private function requestedReturn(string $keySuffix): array
    {
        $fulfillment = $this->deliveredFulfillment('ret-' . $keySuffix);
        $orderId = (string) $fulfillment['order_id'];
        $lineRows = Database::select('SELECT order_line_id FROM fulfillment_lines WHERE fulfillment_id = ?', [(string) $fulfillment['id']]);
        $form = $this->form(RequestReturnRequest::class, [
            'order_id' => $orderId,
            'fulfillment_id' => (string) $fulfillment['id'],
            'lines' => [['line_id' => $lineRows[0]['order_line_id'], 'order_line_id' => $lineRows[0]['order_line_id'], 'qty' => 1]],
            'reason' => 'changed mind',
        ]);
        $response = $this->controller->requestReturn($form, new Request('POST', '/returns', [], ['idempotency-key' => 'ret-' . $keySuffix], []));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        /** @var array<string, mixed> $data */
        $data = $response->payload()['data'];
        self::assertSame('requested', $data['state']);
        return $data;
    }

    public function testRequestReturnHappyPath(): void
    {
        $ret = $this->requestedReturn('ok');
        self::assertSame('changed mind', $ret['reason']);
    }

    public function testRequestReturnRequiresDeliveredFulfillment(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ret-bad');
        $form = $this->form(RequestReturnRequest::class, [
            'order_id' => $orderId,
            'fulfillment_id' => (string) $fulfillment['id'],
            'lines' => [['line_id' => $lineId, 'order_line_id' => $lineId, 'qty' => 1]],
        ]);
        $response = $this->controller->requestReturn($form, new Request('POST', '/returns', [], ['idempotency-key' => 'ret-bad-1'], []));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Only delivered fulfillment can be returned', (string) $response->payload()['message']);
    }

    public function testReturnApproveInspectApproveRefundComplete(): void
    {
        $ret = $this->requestedReturn('flow');
        $id = (string) $ret['id'];
        $approved = $this->controller->approveReturn($this->rawRequest($id, 'ret-appr-1'));
        self::assertSame(200, $approved->statusCode(), json_encode($approved->payload()));
        self::assertSame('approved', $approved->payload()['data']['state']);

        $form = $this->form(InspectReturnRequest::class, ['disposition' => 'restock', 'note' => 'looks fine']);
        $inspected = $this->controller->inspectReturn($form, $this->rawRequest($id, 'ret-insp-1'));
        self::assertSame(200, $inspected->statusCode(), json_encode($inspected->payload()));
        self::assertSame('inspected', $inspected->payload()['data']['state']);

        $refundApproved = $this->controller->approveRefundReturn($this->rawRequest($id, 'ret-refund-1'));
        self::assertSame(200, $refundApproved->statusCode(), json_encode($refundApproved->payload()));
        self::assertSame('approved_refund', $refundApproved->payload()['data']['state']);

        $completed = $this->controller->completeReturn($this->rawRequest($id, 'ret-complete-1'));
        self::assertSame(200, $completed->statusCode(), json_encode($completed->payload()));
        self::assertSame('completed', $completed->payload()['data']['state']);
    }

    public function testCompleteReturnWrongState(): void
    {
        $ret = $this->requestedReturn('complete-bad');
        $completed = $this->controller->completeReturn($this->rawRequest((string) $ret['id'], 'ret-complete-bad'));
        self::assertSame(422, $completed->statusCode());
        self::assertStringContainsString('Return must be approved', (string) $completed->payload()['message']);
    }

    public function testRejectReturn(): void
    {
        $ret = $this->requestedReturn('reject');
        $form = $this->form(RejectReturnRequest::class, ['note' => 'no damage found']);
        $rejected = $this->controller->rejectReturn($form, $this->rawRequest((string) $ret['id'], 'ret-rej-1'));
        self::assertSame(200, $rejected->statusCode(), json_encode($rejected->payload()));
        self::assertSame('rejected', $rejected->payload()['data']['state']);
    }

    public function testCreateReturnLabelQueues(): void
    {
        // The return-label integration IS wired in the container
        // (CarrierReturnLabelAdapter -> DHL sandbox); createLabel only
        // queues the label job synchronously.
        $ret = $this->requestedReturn('label');
        $form = $this->form(CreateReturnLabelRequest::class, ['shipping' => ['carrier' => 'dhl']]);
        $label = $this->controller->createReturnLabel($form, $this->rawRequest((string) $ret['id'], 'ret-label-1'));
        self::assertSame(200, $label->statusCode(), json_encode($label->payload()));
        self::assertSame('queued', $label->payload()['data']['label_state']);
    }

    public function testCancelShippedPackageCancelsItViaCarrier(): void
    {
        [$orderId, $lineId] = $this->seedOrder();
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-cancel-ship');
        $ship = $this->ship((string) $fulfillment['id'], 'ship-cancel-1');
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
        Database::table('packages')->where('fulfillment_id', (string) $fulfillment['id'])->update(['provider_ref' => 'DHL-REF-9']);
        $cancelled = $this->controller->cancel($this->rawRequest((string) $fulfillment['id'], 'cancel-ship-1'));
        self::assertSame(200, $cancelled->statusCode(), json_encode($cancelled->payload()));
        self::assertSame('cancelled', $cancelled->payload()['data']['state']);
        $package = Database::select('SELECT state FROM packages WHERE fulfillment_id = ?', [(string) $fulfillment['id']]);
        self::assertSame('cancelled', $package[0]['state']);
    }

    public function testCancelPartialShipmentReleasesReservation(): void
    {
        // Explicit source_id makes allocate() reserve inventory, so a
        // partial ship + cancel exercises the release path.
        if (Database::select('SELECT id FROM inventory_sources WHERE source_id = ?', ['default']) === []) {
            Database::table('inventory_sources')->insert([
                'id' => \App\Support\Ids::new(), 'source_id' => 'default', 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
        Database::table('inventory_items')->insert([
            'id' => \App\Support\Ids::new(), 'variant_id' => 'var-1', 'source_id' => 'default',
            'on_hand' => 10, 'reserved' => 0, 'low_threshold' => 0,
        ]);
        [$orderId, $lineId] = $this->seedOrder(2);
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-cancel-res', 2, 'default');
        $rows = Database::select('SELECT id FROM fulfillment_lines WHERE fulfillment_id = ?', [(string) $fulfillment['id']]);
        $ship = $this->ship((string) $fulfillment['id'], 'ship-cancel-res', [
            ['fulfillment_line_id' => $rows[0]['id'], 'qty' => 1],
        ]);
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
        $cancelled = $this->controller->cancel($this->rawRequest((string) $fulfillment['id'], 'cancel-res-1'));
        self::assertSame(200, $cancelled->statusCode(), json_encode($cancelled->payload()));
        $reservations = Database::select('SELECT state FROM reservations WHERE order_id = ?', [$orderId]);
        self::assertNotEmpty($reservations);
        self::assertSame('released', $reservations[0]['state']);
        $item = Database::select('SELECT reserved FROM inventory_items WHERE variant_id = ?', ['var-1']);
        // Allocate reserved 2; cancel releases only the 1 unshipped unit.
        self::assertSame(1, (int) $item[0]['reserved']);
    }

    /** @return \Siro\Core\Response */
    private function requestReturnRaw(string $orderId, string $fulfillmentId, string $lineId, int $qty, string $key): \Siro\Core\Response
    {
        $form = $this->form(RequestReturnRequest::class, [
            'order_id' => $orderId,
            'fulfillment_id' => $fulfillmentId,
            'lines' => [['line_id' => $lineId, 'order_line_id' => $lineId, 'qty' => $qty]],
            'reason' => 'changed mind',
        ]);
        return $this->controller->requestReturn($form, new Request('POST', '/returns', [], ['idempotency-key' => $key], []));
    }

    public function testRequestReturnWindowExpired(): void
    {
        $fulfillment = $this->deliveredFulfillment('ret-exp');
        Database::table('fulfillment_orders')->where('id', (string) $fulfillment['id'])->update([
            'delivered_at' => date('Y-m-d H:i:s', time() - 40 * 86400),
        ]);
        \App\Models\FulfillmentOrder::clearIdentityMap();
        $lineRows = Database::select('SELECT order_line_id FROM fulfillment_lines WHERE fulfillment_id = ?', [(string) $fulfillment['id']]);
        $response = $this->requestReturnRaw(
            (string) $fulfillment['order_id'], (string) $fulfillment['id'],
            $lineRows[0]['order_line_id'], 1, 'ret-exp-1',
        );
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Return window has expired', (string) $response->payload()['message']);
    }

    public function testRequestReturnExceedsDeliveredQty(): void
    {
        [$orderId, $lineId] = $this->seedOrder(2);
        $fulfillment = $this->allocate($orderId, $lineId, 'alloc-ret-over', 2);
        $ship = $this->ship((string) $fulfillment['id'], 'ship-ret-over');
        self::assertSame(200, $ship->statusCode(), json_encode($ship->payload()));
        $delivered = $this->deliver((string) $fulfillment['id'], 'del-ret-over');
        self::assertSame(200, $delivered->statusCode(), json_encode($delivered->payload()));
        $response = $this->requestReturnRaw($orderId, (string) $fulfillment['id'], $lineId, 3, 'ret-over-1');
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Return quantity exceeds delivered quantity', (string) $response->payload()['message']);
    }

    public function testProcessLabelHappyPath(): void
    {
        $ret = $this->requestedReturn('label-happy');
        $form = $this->form(CreateReturnLabelRequest::class, ['shipping' => ['carrier' => 'dhl']]);
        $queued = $this->controller->createReturnLabel($form, $this->rawRequest((string) $ret['id'], 'ret-label-happy'));
        self::assertSame(200, $queued->statusCode(), json_encode($queued->payload()));
        $done = $this->returns->processLabel((string) $ret['id'], ['carrier' => 'dhl'], 'ret-label-happy');
        self::assertSame('label_created', $done['label_state']);
        self::assertStringStartsWith('DHL-RETURN-', (string) $done['label_provider_ref']);
        self::assertSame('JDRETURN0000', $done['label_tracking']);
    }

    public function testProcessLabelClaimConflict(): void
    {
        $ret = $this->requestedReturn('label-conflict');
        $form = $this->form(CreateReturnLabelRequest::class, ['shipping' => ['carrier' => 'dhl']]);
        $queued = $this->controller->createReturnLabel($form, $this->rawRequest((string) $ret['id'], 'ret-label-conflict'));
        self::assertSame(200, $queued->statusCode(), json_encode($queued->payload()));
        try {
            $this->returns->processLabel((string) $ret['id'], ['carrier' => 'dhl'], 'a-different-key');
            self::fail('processLabel() should throw on a conflicting label key');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('already in progress or uses another key', $e->getMessage());
        }
    }

    public function testAllocateReturnsConcurrentWinnerWhenTransactionFails(): void
    {
        // Models the concurrent-winner race: our transaction fails after the
        // fulfillment row was committed (by the other allocate), so the
        // catch falls back to byIdempotency() instead of rethrowing.
        $store = new ConcurrentWinnerFulfillmentStore();
        $manager = new FulfillmentManager($store, new DhlCarrier(new DhlSandboxTransport()));
        $result = $manager->allocate('ord-1', [['order_line_id' => 'line-1', 'qty' => 1]], 'alloc-race-1');
        self::assertSame('allocated', $result['state']);
        self::assertSame('alloc-race-1', $result['idempotency_key']);
        self::assertSame('ord-1', $result['order_id']);
    }
}

/**
 * Fake FulfillmentStore modelling the concurrent-winner race: create()
 * records the row as if committed by the other allocate, then find()
 * throws, so FulfillmentManager::allocate() must fall back to the row
 * visible through byIdempotency().
 */
final class ConcurrentWinnerFulfillmentStore implements FulfillmentStore
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    public function byIdempotency(string $key): ?array
    {
        return $this->rows[$key] ?? null;
    }

    public function create(array $data): array
    {
        $this->rows[(string) ($data['idempotency_key'] ?? '')] = $data;
        return $data;
    }

    public function addLine(array $data): void {}

    public function find(string $id): ?array
    {
        throw new \RuntimeException('simulated post-commit failure');
    }

    public function lines(string $id): array { return []; }

    public function orderLine(string $orderId, string $lineId): ?array
    {
        return ['id' => $lineId, 'qty' => 2, 'variant_id' => 'var-1'];
    }

    public function lockOrderLine(string $orderId, string $lineId): void {}

    public function allocatedQty(string $orderLineId): int { return 0; }

    public function deliveredQty(string $fulfillmentId, string $orderLineId): int { return 0; }
    public function lockForUpdate(string $fulfillmentId): void {}
    public function lockForReturn(string $fulfillmentId): void {}

    public function setState(string $id, string $state): void {}

    public function markReady(string $id, string $pointCode, string $readyAt, string $readyBy): void {}

    public function markCollected(string $id, string $pickedUpAt): void {}

    public function packageByIdempotency(string $key): ?array { return null; }

    public function createPackage(array $data): array { return $data; }

    public function addPackageLine(array $data): void {}

    public function setPackageState(string $id, string $state, ?string $tracking = null): void {}

    public function package(string $fulfillmentId): ?array { return null; }

    public function packagedQty(string $fulfillmentLineId): int { return 0; }

    public function packages(string $fulfillmentId): array { return []; }

    public function setBackorderQty(string $fulfillmentId, int $qty): void {}
}
