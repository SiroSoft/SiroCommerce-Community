<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\ShippingController;
use App\Modules\Shipping\Application\ShippingService;
use App\Modules\Shipping\Contracts\Carrier;
use App\Modules\Shipping\Contracts\RateProvider;
use App\Modules\Shipping\Contracts\ShippingEvidenceStore;
use App\Modules\Shipping\Contracts\ShippingProviderRegistry;
use App\Modules\Shipping\Contracts\ShippingShipmentStore;
use PHPUnit\Framework\TestCase;
use Siro\Core\Queue;
use Siro\Core\Request;

final class ShippingControllerTest extends TestCase
{
    private ControllerShipmentStore $shipments;

    private ControllerEvidenceStore $evidence;

    private ShippingController $controller;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->shipments = new ControllerShipmentStore();
        $this->evidence = new ControllerEvidenceStore();
        $service = new ShippingService(new ControllerShippingRegistry(), $this->evidence, $this->shipments);
        $this->controller = new ShippingController($service);
        $this->envBackup = ['DHL_WEBHOOK_SECRET' => $_ENV['DHL_WEBHOOK_SECRET'] ?? false];
        Request::resetCache();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        Request::resetCache();
        // Queue::fake() is process-global: reset it so later tests in the
        // same run push real jobs again.
        Queue::reset();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private static function data(\Siro\Core\Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);
        return $payload['data'];
    }

    public function testCreateAlways422BecauseValidatedWrapperIsPassedAsShipment(): void
    {
        // PRODUCTION BUG (pinned, not fixed — tests-only lane): create()
        // passes the validated wrapper ['shipment' => [...]] straight into
        // enqueueCreate(), which expects the shipment fields at the top
        // level, so validateShipment() never sees 'destination' and every
        // create fails with 422 — even with a valid shipment + key. The
        // enqueue/replay path itself is covered at the service level.
        $request = new Request('POST', '/shipping/create', [], ['Idempotency-Key' => 'key-1'], ['shipment' => ['destination' => ['country' => 'DE']]]);
        $response = $this->controller->create($request);
        self::assertSame(422, $response->statusCode());
        self::assertSame('Shipment destination is required', $response->payload()['message']);
        self::assertCount(0, $this->shipments->rows());
    }

    public function testCreateRequiresIdempotencyKey(): void
    {
        $response = $this->controller->create(new Request('POST', '/shipping/create', [], [], ['shipment' => ['destination' => ['country' => 'DE']]]));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Idempotency-Key is required', $response->payload()['message']);
    }

    public function testTrackHappyAndMissingId(): void
    {
        $request = new Request('GET', '/shipping/track', [], [], []);
        $request->setParams(['id' => 'DHL-1']);
        $ok = $this->controller->track($request);
        self::assertSame(200, $ok->statusCode());
        self::assertSame('in_transit', self::data($ok)['status']);
        self::assertSame('TRK-1', self::data($ok)['tracking_number']);
        self::assertCount(1, $this->evidence->rows());

        $missing = $this->controller->track(new Request('GET', '/shipping/track', [], [], []));
        self::assertSame(422, $missing->statusCode());
    }

    public function testCancelHappyAndReplay(): void
    {
        $request = new Request('POST', '/shipping/cancel', [], ['Idempotency-Key' => 'cancel-1'], []);
        $request->setParams(['id' => 'DHL-1']);
        $first = $this->controller->cancel($request);
        self::assertSame(200, $first->statusCode());
        self::assertSame('cancelled', self::data($first)['status']);

        $replay = $this->controller->cancel($request);
        self::assertSame(200, $replay->statusCode());
        self::assertSame('cancelled', self::data($replay)['status']);
        self::assertCount(1, $this->evidence->rows());
    }

    public function testCancelRequiresShipmentIdAndKey(): void
    {
        $noId = new Request('POST', '/shipping/cancel', [], ['Idempotency-Key' => 'cancel-1'], []);
        self::assertSame(422, $this->controller->cancel($noId)->statusCode());

        $noKey = new Request('POST', '/shipping/cancel', [], [], []);
        $noKey->setParams(['id' => 'DHL-1']);
        self::assertSame(422, $this->controller->cancel($noKey)->statusCode());
    }

    public function testWebhookRejectsBadSignature(): void
    {
        unset($_ENV['DHL_WEBHOOK_SECRET']);
        $response = $this->controller->webhook($this->webhookRequest(['event_id' => 'evt-1', 'status' => 'delivered']));
        self::assertSame(401, $response->statusCode());
        self::assertSame('Invalid shipping webhook signature', $response->payload()['message']);
    }

    public function testWebhookHappyAdvancesShipmentAndReplays(): void
    {
        $_ENV['DHL_WEBHOOK_SECRET'] = 'secret';
        $this->shipments->create([
            'provider' => 'dhl', 'provider_reference' => 'DHL-1', 'tracking_number' => 'TRK-1',
            'order_id' => null, 'fulfillment_id' => null, 'state' => 'label_created',
            'idempotency_key' => 'seed-1', 'payload_json' => '{}',
        ]);
        $body = ['event_id' => 'evt-1', 'status' => 'delivered', 'tracking_number' => 'TRK-1'];

        $ok = $this->controller->webhook($this->webhookRequest($body));
        self::assertSame(200, $ok->statusCode(), (string) json_encode($ok->payload()));
        self::assertSame('delivered', self::data($ok)['status']);
        self::assertSame('delivered', $this->shipments->rows()[0]['state']);
        self::assertCount(1, $this->shipments->events());

        // Identical replay returns the stored response without re-advancing.
        $replay = $this->controller->webhook($this->webhookRequest($body));
        self::assertSame(200, $replay->statusCode());
        self::assertSame('delivered', self::data($replay)['status']);
        self::assertCount(1, $this->shipments->events());
    }

    public function testWebhookReplayWithDifferentPayloadIsRejected(): void
    {
        $_ENV['DHL_WEBHOOK_SECRET'] = 'secret';
        $first = $this->controller->webhook($this->webhookRequest(['event_id' => 'evt-1', 'status' => 'delivered']));
        self::assertSame(200, $first->statusCode());

        $changed = $this->controller->webhook($this->webhookRequest(['event_id' => 'evt-1', 'status' => 'in_transit']));
        self::assertSame(422, $changed->statusCode());
        // PublicErrorMessage masks the internal 'webhook ... mismatch'
        // message (it contains 'webhook') to the generic fallback.
        self::assertSame('Shipping webhook could not be processed', $changed->payload()['message']);
    }

    /** @param array<string, mixed> $body */
    private function webhookRequest(array $body): Request
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        $signature = 'sha256=' . hash_hmac('sha256', $raw, 'secret');
        $request = new Request('POST', '/webhooks/shipping/dhl', [], ['x-dhl-signature' => $signature], $body);
        $request->setParams(['provider' => 'dhl']);
        return $request;
    }
}

/** Stub carrier/rate provider returning canned DHL responses. */
final class ControllerShippingProvider implements Carrier, RateProvider
{
    public function rates(array $context): array
    {
        return [['code' => 'dhl-express', 'amount_minor' => 1500, 'currency' => 'VND']];
    }

    public function quote(array $context): array
    {
        return $this->rates($context);
    }

    public function create(array $shipment, string $idempotencyKey): array
    {
        return ['provider_reference' => 'DHL-1', 'tracking_number' => 'TRK-1', 'status' => 'label_created'];
    }

    public function createReturnLabel(array $shipment, string $idempotencyKey): array
    {
        return ['provider_reference' => 'DHL-R1', 'tracking_number' => 'TRK-R1', 'status' => 'label_created'];
    }

    public function cancel(string $providerShipmentId, string $idempotencyKey): array
    {
        return ['cancelled' => true, 'provider_reference' => $providerShipmentId];
    }

    public function track(string $providerShipmentId): array
    {
        return ['status' => 'in_transit', 'tracking_number' => 'TRK-1', 'provider_reference' => $providerShipmentId];
    }
}

final class ControllerShippingRegistry implements ShippingProviderRegistry
{
    public function carrier(string $provider): Carrier
    {
        return new ControllerShippingProvider();
    }

    public function rates(string $provider): RateProvider
    {
        return new ControllerShippingProvider();
    }
}

final class ControllerEvidenceStore implements ShippingEvidenceStore
{
    /** @var array<string, array<string, mixed>> */
    private array $rows = [];

    /** @return array<int, array<string, mixed>> */
    public function rows(): array
    {
        return array_values($this->rows);
    }

    public function find(string $provider, string $operation, string $idempotencyKey): ?array
    {
        return $this->rows[$provider . ':' . $operation . ':' . $idempotencyKey] ?? null;
    }

    public function record(array $data): array
    {
        $this->rows[$data['provider'] . ':' . $data['operation'] . ':' . $data['idempotency_key']] = $data;
        return $data;
    }
}

final class ControllerShipmentStore implements ShippingShipmentStore
{
    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    /** @return array<int, array<string, mixed>> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return array<int, array<string, mixed>> */
    public function events(): array
    {
        return $this->events;
    }

    public function byIdempotency(string $provider, string $key): ?array
    {
        foreach ($this->rows as $row) {
            if (($row['provider'] ?? null) === $provider && ($row['idempotency_key'] ?? null) === $key) {
                return $row;
            }
        }
        return null;
    }

    public function create(array $data): array
    {
        $data['id'] = 'ship-' . (count($this->rows) + 1);
        $this->rows[] = $data;
        return $data;
    }

    public function byTracking(string $provider, string $tracking): ?array
    {
        foreach ($this->rows as $row) {
            if (($row['provider'] ?? null) === $provider && ($row['tracking_number'] ?? null) === $tracking) {
                return $row;
            }
        }
        return null;
    }

    public function setState(string $id, string $state): void
    {
        foreach ($this->rows as &$row) {
            if (($row['id'] ?? null) === $id) {
                $row['state'] = $state;
            }
        }
        unset($row);
    }

    public function addTrackingEvent(array $data): void
    {
        $this->events[] = $data;
    }
}
