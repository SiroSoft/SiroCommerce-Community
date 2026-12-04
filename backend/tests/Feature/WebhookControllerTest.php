<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\WebhookController;
use App\Modules\Payment\Contracts\PaymentTransport;
use App\Modules\Payment\Contracts\PaymentTransportResponse;
use App\Modules\Payment\Infrastructure\PaymentProviderRegistry;
use App\Modules\Queue\Contracts\Job;
use App\Modules\Queue\Contracts\JobStore;
use App\Modules\Webhook\Application\WebhookReceiver;
use App\Modules\Webhook\Contracts\WebhookEventStore;
use Siro\Core\Request;
use Tests\TestCase;

/** WebhookController — provider webhook HMAC gate + event-id resolution + receive. */
final class WebhookControllerTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    private WebhookReceiver $receiver;

    /** @var object */
    private object $events;

    private WebhookController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['STRIPE_SECRET_KEY', 'STRIPE_WEBHOOK_SECRET', 'PAYMENT_MODE'] as $key) {
            $this->envBackup[$key] = $_ENV[$key] ?? getenv($key);
            $_ENV[$key] = $key === 'STRIPE_SECRET_KEY' ? 'sk_test' : ($key === 'STRIPE_WEBHOOK_SECRET' ? 'whsec_test' : 'sandbox');
            putenv($key . '=' . $_ENV[$key]);
        }
        $this->events = new class implements WebhookEventStore {
            /** @var array<string, array<string, mixed>> */
            public array $rows = [];
            public function find(string $provider, string $eventId): ?array { return $this->rows[$provider . ':' . $eventId] ?? null; }
            public function receive(string $provider, string $eventId, string $payloadHash, bool $signatureOk, ?string $payload = null): void { $this->rows[$provider . ':' . $eventId] = ['state' => 'received', 'payload_hash' => $payloadHash, 'payload_json' => $payload]; }
            public function markQueued(string $provider, string $eventId): void { $this->rows[$provider . ':' . $eventId]['state'] = 'queued'; }
            public function claimWebhook(string $provider, string $eventId): bool { return false; }
            public function markProcessed(string $provider, string $eventId, string $result): void {}
        };
        $jobs = new class implements JobStore {
            /** @var list<Job> */
            public array $jobs = [];
            public function enqueue(Job $job, string $availableAt): void { $this->jobs[] = $job; }
            public function claim(string $queue, string $workerId, string $leaseUntil): ?array { return null; }
            public function completeJob(string $jobId): void {}
            public function fail(string $jobId, string $error, string $retryAt): void {}
            public function deadLetter(string $jobId, string $reason): void {}
        };
        $this->receiver = new WebhookReceiver($this->events, $jobs);
        $transport = new class implements PaymentTransport {
            public function request(string $method, string $url, array $headers, string $body): PaymentTransportResponse
            {
                return new PaymentTransportResponse(200, '{}');
            }
        };
        $this->controller = new WebhookController($this->receiver, new PaymentProviderRegistry($transport));
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function req(string $provider, array $body, ?string $eventHeader = null, ?string $signature = null): Request
    {
        $headers = [];
        if ($eventHeader !== null) {
            $headers['x-event-id'] = $eventHeader;
        }
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        $headers['x-payment-signature'] = $signature ?? hash_hmac('sha256', $raw, 'whsec_test');
        $request = new Request('POST', '/webhooks/' . $provider, [], $headers, $body);
        $request->setParams(['provider' => $provider]);

        return $request;
    }

    public function testAcceptsSignedWebhookWithHeaderEventId(): void
    {
        $response = $this->controller->handle($this->req('stripe', ['event_id' => 'evt-body', 'type' => 'payment.succeeded'], 'evt-header'));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame(['accepted' => true, 'duplicate' => false, 'event_id' => 'evt-header'], $data);
    }

    public function testFallsBackToBodyEventId(): void
    {
        $response = $this->controller->handle($this->req('stripe', ['event_id' => 'evt-body']));
        self::assertSame(200, $response->statusCode());
        self::assertSame('evt-body', $response->payload()['data']['event_id']);
    }

    public function testDuplicateEventIsAcceptedAsDuplicate(): void
    {
        $request = $this->req('stripe', ['event_id' => 'evt-dup']);
        self::assertFalse($this->controller->handle($request)->payload()['data']['duplicate']);
        self::assertTrue($this->controller->handle($this->req('stripe', ['event_id' => 'evt-dup']))->payload()['data']['duplicate']);
    }

    public function testMissingEventIdReturns422(): void
    {
        $response = $this->controller->handle($this->req('stripe', ['type' => 'payment.succeeded']));
        self::assertSame(422, $response->statusCode());
    }

    public function testBadSignatureReturns401(): void
    {
        $response = $this->controller->handle($this->req('stripe', ['event_id' => 'evt-1'], 'evt-1', 'deadbeef'));
        self::assertSame(401, $response->statusCode());
    }

    public function testMissingSignatureReturns401(): void
    {
        $request = $this->req('stripe', ['event_id' => 'evt-1'], 'evt-1', '');
        $response = $this->controller->handle($request);
        self::assertSame(401, $response->statusCode());
    }

    public function testReplayWithChangedPayloadReturns401(): void
    {
        $this->controller->handle($this->req('stripe', ['event_id' => 'evt-replay', 'token' => 'original']));
        $response = $this->controller->handle($this->req('stripe', ['event_id' => 'evt-replay', 'token' => 'changed']));
        self::assertSame(401, $response->statusCode());
    }

    public function testCodProviderReturns404(): void
    {
        $response = $this->controller->handle($this->req('cod', ['event_id' => 'evt-1'], 'evt-1'));
        self::assertSame(404, $response->statusCode());
    }

    public function testUnknownProviderReturns404(): void
    {
        $response = $this->controller->handle($this->req('nope', ['event_id' => 'evt-1'], 'evt-1'));
        self::assertSame(404, $response->statusCode());
    }

    public function testMissingProviderParamThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->controller->handle(new Request('POST', '/webhooks', [], [], ['event_id' => 'evt-1']));
    }
}
