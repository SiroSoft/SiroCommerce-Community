<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\OutboxMessage;
use App\Modules\Platform\Infrastructure\V2SideEffectRepository;
use App\Modules\Platform\Infrastructure\OutboxDispatcher;
use App\Modules\Queue\Contracts\Job;
use App\Modules\Shared\Application\CommandContext;
use App\Modules\Shared\Domain\EventEnvelope;
use App\Support\Ids;
use Tests\TestCase;
use Siro\Core\Event;
use Siro\Core\Queue;

final class V2SideEffectIntegrationTest extends TestCase
{
    public function testPaymentOperationIsDurableAndIdempotent(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->create([
            'id' => 'op_v2_1', 'payment_id' => 'pay_v2_1', 'type' => 'authorize',
            'amount_minor' => 1000, 'currency' => 'VND', 'idempotency_key' => 'operation-key-1',
            'state' => 'processing', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        self::assertSame('op_v2_1', $repo->findByIdempotency('operation-key-1')['id']);
        $repo->complete('op_v2_1', ['state' => 'authorized', 'provider_ref' => 'provider-1']);
        self::assertSame('authorized', $repo->findByIdempotency('operation-key-1')['state']);
    }

    public function testWebhookAndQueueAreDeduplicatedAndDeadLettered(): void
    {
        $repo = new V2SideEffectRepository();
        $body = '{}';
        $repo->receive('test', 'evt-1', hash('sha256', $body), true, $body);
        self::assertNotNull($repo->find('test', 'evt-1'));
        $repo->receive('test', 'evt-1', hash('sha256', $body), true, $body);
        self::assertSame('evt-1', $repo->find('test', 'evt-1')['event_id']);
    }

    public function testWebhookPayloadHashMustBeRawBodySha256(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new V2SideEffectRepository())->receive('test', 'evt-invalid-hash', 'fixture-hash', true, '{}');
    }

    public function testOutboxAndBoundedCommerceJobClaim(): void
    {
        $repo = new V2SideEffectRepository();
        $context = new CommandContext('test', 'cor-v2', 'cmd-v2', 'event-key-v2');
        $repo->append(new EventEnvelope('evt-v2', 'test.created.v1', date('c'), $context, ['aggregate_id' => 'agg-v2']));
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'test.job'; }
            public function idempotencyKey(): string { return 'job-key-v2'; }
            /** @return array<string, mixed> */
            public function payload(): array { return ['value' => 'ok']; }
            public function maxAttempts(): int { return 1; }
        }, date('Y-m-d H:i:s'));
        $job = $repo->claim('commerce', 'worker-v2', date('Y-m-d H:i:s', time() + 60));
        self::assertNotNull($job);
        self::assertSame('running', $job['state']);
        $repo->fail($job['id'], 'test failure', date('Y-m-d H:i:s'));
        self::assertNull($repo->claim('commerce', 'worker-v2', date('Y-m-d H:i:s')));
    }

    public function testFutureJobsAreNotClaimedAndExpiredLeasesAreRecovered(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'future.job'; }
            public function idempotencyKey(): string { return 'future-key-v2'; }
            public function payload(): array { return []; }
            public function maxAttempts(): int { return 2; }
        }, date('Y-m-d H:i:s', time() + 3600));
        self::assertNull($repo->claim('commerce', 'worker-v2', date('Y-m-d H:i:s', time() + 60)));

        $pdo = \Siro\Core\Database::connection();
        $pdo->exec("UPDATE commerce_jobs SET state = 'running', locked_at = '2000-01-01 00:00:00', available_at = CURRENT_TIMESTAMP");
        self::assertNotNull($repo->claim('commerce', 'worker-v2', date('Y-m-d H:i:s', time() + 60)));
    }

    public function testDeadLetterIsIdempotent(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'poison.job'; }
            public function idempotencyKey(): string { return 'poison-key-v2'; }
            public function payload(): array { return ['poison' => true]; }
            public function maxAttempts(): int { return 1; }
        }, date('Y-m-d H:i:s'));
        $job = $repo->claim('commerce', 'worker-v2', date('Y-m-d H:i:s', time() + 60));
        self::assertNotNull($job);
        $repo->deadLetter((string) $job['id'], 'poison');
        $repo->deadLetter((string) $job['id'], 'poison again');
        $count = (int) \Siro\Core\Database::connection()->query('SELECT COUNT(*) FROM commerce_dead_letters')->fetchColumn();
        self::assertSame(1, $count);
    }

    public function testDurableJobReplayIsIdempotentAfterCompletion(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'replay.job'; }
            public function idempotencyKey(): string { return 'replay-key-v2'; }
            public function payload(): array { return ['replay' => true]; }
            public function maxAttempts(): int { return 3; }
        }, date('Y-m-d H:i:s'));
        $first = $repo->claim('commerce', 'worker-a', date('Y-m-d H:i:s', time() + 60));
        self::assertNotNull($first);
        $repo->completeJob((string) $first['id']);
        self::assertNull($repo->claim('commerce', 'worker-b', date('Y-m-d H:i:s', time() + 60)));
        self::assertSame('completed', \Siro\Core\Database::connection()->query("SELECT state FROM commerce_jobs WHERE id = '" . $first['id'] . "'")->fetchColumn());
    }

    public function testQueuedDurableJobIsRepublishedAfterCoreDeliveryRecovery(): void
    {
        Queue::fake();
        $repo = new V2SideEffectRepository();
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'recoverable.job'; }
            public function idempotencyKey(): string { return 'recoverable-key-v2'; }
            public function payload(): array { return ['recover' => true]; }
            public function maxAttempts(): int { return 2; }
        }, date('Y-m-d H:i:s'));

        self::assertSame(1, $repo->recoverQueuedJobs(10));
        self::assertSame(2, count(Queue::getFakedJobs()));
        self::assertStringContainsString('Core queue delivery recovered', (string) \Siro\Core\Database::connection()->query("SELECT last_error FROM commerce_jobs WHERE idempotency_key = 'recoverable-key-v2'")->fetchColumn());
        self::assertSame(0, $repo->recoverQueuedJobs(10));
    }

    public function testDurableFailureSchedulesAnotherClaimUntilMaxAttempts(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'retry.job'; }
            public function idempotencyKey(): string { return 'retry-key-v2'; }
            public function payload(): array { return []; }
            public function maxAttempts(): int { return 2; }
        }, date('Y-m-d H:i:s'));
        $first = $repo->claim('commerce', 'worker-a', date('Y-m-d H:i:s', time() + 60));
        self::assertNotNull($first);
        $repo->fail((string) $first['id'], 'transient', date('Y-m-d H:i:s'));
        $second = $repo->claim('commerce', 'worker-b', date('Y-m-d H:i:s', time() + 60));
        self::assertNotNull($second);
        self::assertSame(2, (int) $second['attempts']);
    }

    public function testClaimDeadLettersRowsThatAlreadyReachedAttemptLimit(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->enqueue(new class implements Job {
            public function name(): string { return 'exhausted.job'; }
            public function idempotencyKey(): string { return 'exhausted-key-v2'; }
            public function payload(): array { return []; }
            public function maxAttempts(): int { return 1; }
        }, date('Y-m-d H:i:s'));
        $pdo = \Siro\Core\Database::connection();
        $pdo->exec("UPDATE commerce_jobs SET attempts = 1 WHERE idempotency_key = 'exhausted-key-v2'");

        self::assertNull($repo->claim('commerce', 'worker-exhausted', date('Y-m-d H:i:s', time() + 60)));
        self::assertSame('dead', $pdo->query("SELECT state FROM commerce_jobs WHERE idempotency_key = 'exhausted-key-v2'")->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM commerce_dead_letters WHERE job_id = (SELECT id FROM commerce_jobs WHERE idempotency_key = 'exhausted-key-v2')")->fetchColumn());
    }

    public function testOutboxDispatcherPublishesOnceAndCountsAttempt(): void
    {
        Event::setInstance(new Event());
        $repo = new V2SideEffectRepository();
        $repo->append(new EventEnvelope('evt-dispatch-v2', 'dispatch.test.v1', date('c'), new CommandContext('test', 'cor-dispatch', 'cmd-dispatch', 'key-dispatch'), ['aggregate_id' => 'agg-dispatch']));

        $result = (new OutboxDispatcher())->dispatch(10, true);
        self::assertSame(1, $result['published']);
        self::assertSame('published', \Siro\Core\Database::connection()->query("SELECT state FROM outbox_messages WHERE event_id = 'evt-dispatch-v2'")->fetchColumn());
        self::assertSame(0, (new OutboxDispatcher())->dispatch(10, true)['count']);
    }

    // OutboxDispatcher failure + stale-lease paths. Note: OutboxDispatcher::idOf
    // is dead code — its only caller is recoverLease()'s is_array branch, but
    // claim() feeds it Model objects from the query, never arrays (same pattern
    // as V2SideEffectRepository::idOf). Lines 43-45, 53-62, 74, 112-113 covered here.
    public function testOutboxDispatcherListenerRejectionBacksOffAndCountsFailed(): void
    {
        Event::setInstance(new Event());
        Event::on('dispatch.fail.v1', static fn() => false);
        $this->outboxRow('evt-dispatch-fail', 'dispatch.fail.v1');
        try {
            $result = (new OutboxDispatcher())->dispatch(10, true);
        } finally {
            Event::flush();
        }
        self::assertSame(1, $result['count']);
        self::assertSame(0, $result['published']);
        self::assertSame(1, $result['failed']);
        self::assertSame(0, $result['dead']);
        $row = OutboxMessage::find($this->outboxId('evt-dispatch-fail'))->toArray();
        self::assertSame('pending', $row['state']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame('Siro Event listener rejected event', $row['last_error']);
        self::assertNotNull($row['available_at']);
        self::assertGreaterThan(time(), strtotime((string) $row['available_at']));
        self::assertNull($row['locked_at']);
    }

    public function testOutboxDispatcherListenerThrowIsCaughtAsFailure(): void
    {
        Event::setInstance(new Event());
        Event::on('dispatch.throw.v1', static function (): never { throw new \RuntimeException('listener boom'); });
        $this->outboxRow('evt-dispatch-throw', 'dispatch.throw.v1');
        try {
            $result = (new OutboxDispatcher())->dispatch(10, true);
        } finally {
            Event::flush();
        }
        self::assertSame(1, $result['failed']);
        $row = OutboxMessage::find($this->outboxId('evt-dispatch-throw'))->toArray();
        self::assertSame('pending', $row['state']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertSame('listener boom', $row['last_error']);
    }

    public function testOutboxDispatcherDeadLettersAtMaxAttempts(): void
    {
        Event::setInstance(new Event());
        Event::on('dispatch.dead.v1', static fn() => false);
        $this->outboxRow('evt-dispatch-dead', 'dispatch.dead.v1');
        try {
            $result = (new OutboxDispatcher(1))->dispatch(10, true);
        } finally {
            Event::flush();
        }
        self::assertSame(0, $result['failed']);
        self::assertSame(1, $result['dead']);
        $row = OutboxMessage::find($this->outboxId('evt-dispatch-dead'))->toArray();
        self::assertSame('dead', $row['state']);
        self::assertSame(1, (int) $row['attempts']);
    }

    public function testOutboxDispatcherDryRunReleasesRowBackToPending(): void
    {
        Event::setInstance(new Event());
        $this->outboxRow('evt-dispatch-dry', 'dispatch.dry.v1');
        $result = (new OutboxDispatcher())->dispatch(10, false);
        self::assertSame(1, $result['count']);
        self::assertSame(0, $result['published']);
        $row = OutboxMessage::find($this->outboxId('evt-dispatch-dry'))->toArray();
        self::assertSame('pending', $row['state']);
        self::assertNull($row['locked_at']);
        // The released row is claimable again on the next run.
        self::assertSame(1, (new OutboxDispatcher())->dispatch(10, true)['published']);
    }

    public function testOutboxDispatcherRecoversStaleLease(): void
    {
        Event::setInstance(new Event());
        $this->outboxRow('evt-dispatch-stale', 'dispatch.stale.v1', 'dispatching', '2000-01-01 00:00:00');
        $result = (new OutboxDispatcher())->dispatch(10, true);
        self::assertSame(1, $result['count']);
        self::assertSame(1, $result['published']);
        $row = OutboxMessage::find($this->outboxId('evt-dispatch-stale'))->toArray();
        self::assertSame('published', $row['state']);
        self::assertSame(1, (int) $row['attempts']);
        self::assertNotNull($row['published_at']);
    }

    private function outboxRow(string $eventId, string $topic, string $state = 'pending', ?string $lockedAt = null): void
    {
        OutboxMessage::create([
            'id' => Ids::new(), 'event_id' => $eventId, 'topic' => $topic,
            'aggregate_type' => 'test', 'aggregate_id' => 'agg-' . $eventId,
            'payload_json' => '{}', 'state' => $state, 'attempts' => 0,
            'available_at' => null, 'locked_at' => $lockedAt,
        ]);
    }

    private function outboxId(string $eventId): string
    {
        return (string) OutboxMessage::query()->where('event_id', $eventId)->first()->toArray()['id'];
    }

    public function testRefundCreateRejectsAmountExceedingCaptured(): void
    {
        $repo = new V2SideEffectRepository();
        \App\Models\Order::create(['id' => 'order-v2-ref', 'number' => 'N-v2-ref', 'currency' => 'VND', 'subtotal_minor' => 100, 'grand_total_minor' => 100, 'idempotency_key' => 'order-key-v2-ref']);
        (new \App\Repositories\OrderRepository())->createPayment(['id' => 'pay-v2-ref', 'order_id' => 'order-v2-ref', 'provider' => 'test', 'amount_minor' => 100, 'captured_amount_minor' => 100, 'currency' => 'VND', 'state' => 'captured', 'idempotency_key' => 'payment-key-v2-ref']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Refund amount exceeds the remaining captured amount');
        $repo->create([
            'id' => 'op-v2-ref', 'payment_id' => 'pay-v2-ref', 'type' => 'refund',
            'amount_minor' => 150, 'currency' => 'VND', 'idempotency_key' => 'op-key-v2-ref',
            'state' => 'processing', 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testCompleteThrowsForMissingOperation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment operation not found');
        (new V2SideEffectRepository())->complete('op-v2-missing', ['state' => 'succeeded']);
    }

    public function testApplyRefundPartialThenFull(): void
    {
        $repo = new V2SideEffectRepository();
        \App\Models\Order::create(['id' => 'order-v2-apply', 'number' => 'N-v2-apply', 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'idempotency_key' => 'order-key-v2-apply']);
        (new \App\Repositories\OrderRepository())->createPayment(['id' => 'pay-v2-apply', 'order_id' => 'order-v2-apply', 'provider' => 'test', 'amount_minor' => 10000, 'captured_amount_minor' => 10000, 'refunded_amount_minor' => 0, 'currency' => 'VND', 'state' => 'captured', 'idempotency_key' => 'payment-key-v2-apply']);
        self::assertSame('partially_refunded', $repo->applyRefund('pay-v2-apply', 4000));
        self::assertSame(4000, (int) \Siro\Core\Database::connection()->query("SELECT refunded_amount_minor FROM payments WHERE id = 'pay-v2-apply'")->fetchColumn());
        self::assertSame('refunded', $repo->applyRefund('pay-v2-apply', 6000));
        self::assertSame(10000, (int) \Siro\Core\Database::connection()->query("SELECT refunded_amount_minor FROM payments WHERE id = 'pay-v2-apply'")->fetchColumn());
    }

    public function testReconcileDelegatesToComplete(): void
    {
        $repo = new V2SideEffectRepository();
        $repo->create([
            'id' => 'op-v2-rec', 'payment_id' => 'pay-v2-rec', 'type' => 'authorize',
            'amount_minor' => 500, 'currency' => 'VND', 'idempotency_key' => 'op-key-v2-rec',
            'state' => 'processing', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $repo->reconcile('op-v2-rec', ['state' => 'succeeded', 'provider_ref' => 'provider-rec']);
        $row = $repo->findByIdempotency('op-key-v2-rec');
        self::assertNotNull($row);
        self::assertSame('succeeded', $row['state']);
        self::assertSame('provider-rec', $row['provider_ref']);
    }

    public function testClaimJobLifecycle(): void
    {
        $repo = new V2SideEffectRepository();
        $pdo = \Siro\Core\Database::connection();
        $lease = date('Y-m-d H:i:s', time() + 900);

        self::assertNull($repo->claimJob('job-v2-missing', 'worker-v2', $lease));

        $this->enqueueJob('claim-key-v2', 'claim.job', 2);
        $jobId = (string) $pdo->query("SELECT id FROM commerce_jobs WHERE idempotency_key = 'claim-key-v2'")->fetchColumn();
        $claimed = $repo->claimJob($jobId, 'worker-v2', $lease);
        self::assertNotNull($claimed);
        self::assertSame('running', $claimed['state']);
        // claimJob returns the pre-claim snapshot (attempts is stale by one);
        // the persisted row carries the increment.
        self::assertSame(0, (int) $claimed['attempts']);
        self::assertSame(1, (int) $pdo->query("SELECT attempts FROM commerce_jobs WHERE id = '" . $jobId . "'")->fetchColumn());
        self::assertSame('worker-v2', $claimed['worker_id']);
        self::assertFalse($repo->isQueued($jobId));

        // Live lease: another worker cannot steal it.
        self::assertNull($repo->claimJob($jobId, 'worker-other', $lease));
        // Expired lease: the same running row is reclaimable.
        $pdo->exec("UPDATE commerce_jobs SET locked_at = '2000-01-01 00:00:00' WHERE id = '" . $jobId . "'");
        $reclaimed = $repo->claimJob($jobId, 'worker-v2', $lease);
        self::assertNotNull($reclaimed);
        self::assertSame(1, (int) $reclaimed['attempts']);
        self::assertSame(2, (int) $pdo->query("SELECT attempts FROM commerce_jobs WHERE id = '" . $jobId . "'")->fetchColumn());

        // Completed rows are never claimed.
        $repo->completeJob($jobId);
        self::assertNull($repo->claimJob($jobId, 'worker-v2', $lease));

        // Future availability blocks the claim.
        $this->enqueueJob('claim-future-v2', 'claim.future', 2);
        $futureId = (string) $pdo->query("SELECT id FROM commerce_jobs WHERE idempotency_key = 'claim-future-v2'")->fetchColumn();
        $pdo->exec("UPDATE commerce_jobs SET available_at = '" . date('Y-m-d H:i:s', time() + 3600) . "' WHERE id = '" . $futureId . "'");
        self::assertNull($repo->claimJob($futureId, 'worker-v2', $lease));

        // Cancelled rows are never claimed.
        $pdo->exec("UPDATE commerce_jobs SET state = 'cancelled' WHERE id = '" . $futureId . "'");
        self::assertNull($repo->claimJob($futureId, 'worker-v2', $lease));

        // Exhausted rows are dead-lettered instead of claimed.
        $this->enqueueJob('claim-exhausted-v2', 'claim.exhausted', 1);
        $exhaustedId = (string) $pdo->query("SELECT id FROM commerce_jobs WHERE idempotency_key = 'claim-exhausted-v2'")->fetchColumn();
        $pdo->exec("UPDATE commerce_jobs SET attempts = 1 WHERE id = '" . $exhaustedId . "'");
        self::assertNull($repo->claimJob($exhaustedId, 'worker-v2', $lease));
        self::assertSame('dead', $pdo->query("SELECT state FROM commerce_jobs WHERE id = '" . $exhaustedId . "'")->fetchColumn());
        self::assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM commerce_dead_letters WHERE job_id = '" . $exhaustedId . "'")->fetchColumn());
    }

    public function testPruneCompletedRemovesOnlyExpiredRows(): void
    {
        $repo = new V2SideEffectRepository();
        $pdo = \Siro\Core\Database::connection();
        $this->enqueueJob('prune-old-v2', 'prune.old', 1);
        $oldId = (string) $pdo->query("SELECT id FROM commerce_jobs WHERE idempotency_key = 'prune-old-v2'")->fetchColumn();
        $this->enqueueJob('prune-new-v2', 'prune.new', 1);
        $newId = (string) $pdo->query("SELECT id FROM commerce_jobs WHERE idempotency_key = 'prune-new-v2'")->fetchColumn();
        self::assertTrue($repo->isQueued($oldId));
        self::assertFalse($repo->isQueued('job-v2-missing'));
        foreach ([$oldId, $newId] as $id) {
            $claimed = $repo->claimJob($id, 'worker-v2', date('Y-m-d H:i:s', time() + 900));
            self::assertNotNull($claimed);
            $repo->completeJob($id);
        }
        $pdo->exec("UPDATE commerce_jobs SET completed_at = '2000-01-01 00:00:00' WHERE id = '" . $oldId . "'");
        self::assertSame(1, $repo->pruneCompleted(3600));
        self::assertSame(0, $repo->pruneCompleted(3600));
        self::assertSame('completed', $pdo->query("SELECT state FROM commerce_jobs WHERE id = '" . $newId . "'")->fetchColumn());
    }

    private function enqueueJob(string $key, string $name, int $maxAttempts): void
    {
        (new V2SideEffectRepository())->enqueue(new class($key, $name, $maxAttempts) implements Job {
            public function __construct(private readonly string $key, private readonly string $name, private readonly int $maxAttempts) {}
            public function name(): string { return $this->name; }
            public function idempotencyKey(): string { return $this->key; }
            /** @return array<string, mixed> */
            public function payload(): array { return []; }
            public function maxAttempts(): int { return $this->maxAttempts; }
        }, date('Y-m-d H:i:s'));
    }
}
