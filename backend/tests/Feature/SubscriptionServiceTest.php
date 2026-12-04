<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Queue\Contracts\Job;
use App\Modules\Queue\Contracts\JobStore;
use App\Modules\Subscriptions\Application\SubscriptionService;
use App\Modules\Subscriptions\Contracts\SubscriptionStore;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * SubscriptionService gap coverage: start/transition/renew idempotency
 * replays and key reuse, renew + scheduleRenewals enqueue failures,
 * processRenewal cancellation/success paths, webhook reconcile arms,
 * and the weekly/yearly/daily billing intervals.
 */
final class SubscriptionServiceTest extends TestCase
{
    private SubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->service = Container::getInstance()->make(SubscriptionService::class);
    }

    // ------------------------------------------------------------------ seeds

    private function seedPlan(string $id, string $interval = 'month', int $count = 1, int $amountMinor = 100000): void
    {
        Database::table('subscription_plans')->insert([
            'id' => $id, 'name' => 'Plan ' . $id, 'amount_minor' => $amountMinor,
            'currency' => 'VND', 'interval' => $interval, 'interval_count' => $count,
            'state' => 'active', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, mixed> */
    private function startSub(string $customerId, string $planId, string $key): array
    {
        return $this->service->start($customerId, $planId, $key, $customerId);
    }

    /** @param array<string, mixed> $changes */
    private function updateSubscription(string $id, array $changes): void
    {
        Database::table('subscriptions')->where('id', $id)->update($changes);
        // Raw updates bypass the model identity map; the service reads
        // through Subscription::find(), so clear the cached row.
        \App\Models\Subscription::clearIdentityMap();
    }

    /** @return array<string, mixed> */
    private function subscriptionRow(string $id): array
    {
        $rows = Database::select('SELECT * FROM subscriptions WHERE id = ?', [$id]);
        self::assertCount(1, $rows);
        return $rows[0];
    }

    private function seedPendingAttempt(string $subscriptionId, string $key, int $amountMinor = 100000): string
    {
        $id = Ids::new();
        Database::table('subscription_renewal_attempts')->insert([
            'id' => $id, 'subscription_id' => $subscriptionId, 'idempotency_key' => $key,
            'state' => 'pending', 'amount_minor' => $amountMinor, 'currency' => 'VND',
            'provider' => 'cod', 'evidence_json' => '{}', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function serviceWithFailingJobs(): SubscriptionService
    {
        $c = Container::getInstance();
        $jobs = new class implements JobStore {
            public function enqueue(Job $job, string $availableAt): void { throw new \RuntimeException('queue down'); }
            /** @return array<string, mixed>|null */
            public function claim(string $queue, string $workerId, string $leaseUntil): ?array { return null; }
            public function completeJob(string $jobId): void {}
            public function fail(string $jobId, string $error, string $retryAt): void {}
            public function deadLetter(string $jobId, string $reason): void {}
        };
        return new SubscriptionService(
            $c->make(SubscriptionStore::class),
            $jobs,
            $c->make(PaymentOperationService::class),
            $c->make(PaymentProvider::class),
        );
    }

    // ------------------------------------------------------------------ tests

    public function testStartReplayReturnsAttemptResult(): void
    {
        $this->seedPlan('plan-replay-1');
        $first = $this->startSub('cust-replay-1', 'plan-replay-1', 'start-key-1');
        $second = $this->startSub('cust-replay-1', 'plan-replay-1', 'start-key-1');
        self::assertSame($first['id'], $second['id']);
        self::assertSame('active', $second['state']);
        self::assertSame($first['next_billing_at'], $second['next_billing_at']);
        self::assertSame(1, count(Database::select('SELECT id FROM subscriptions WHERE customer_id = ?', ['cust-replay-1'])));
    }

    public function testStartKeyReuseAcrossCustomersRejected(): void
    {
        $this->seedPlan('plan-reuse-1');
        $this->startSub('cust-reuse-a', 'plan-reuse-1', 'start-key-shared');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency key already used');
        $this->startSub('cust-reuse-b', 'plan-reuse-1', 'start-key-shared');
    }

    public function testFindForCustomerReturnsOwnSubscription(): void
    {
        $this->seedPlan('plan-find-2');
        $started = $this->startSub('cust-find-2', 'plan-find-2', 'start-key-find-2');
        $found = $this->service->findForCustomer((string) $started['id'], 'cust-find-2', '');
        self::assertNotNull($found);
        self::assertSame((string) $started['id'], (string) ($found['id'] ?? ''));
        self::assertNull($this->service->findForCustomer('no-such-subscription', 'cust-find-2', ''));
    }

    public function testStartRejectsInvalidInterval(): void
    {
        $this->seedPlan('plan-interval-bad', 'fortnightly');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid billing interval');
        $this->startSub('cust-interval-bad', 'plan-interval-bad', 'start-key-bad-interval');
    }

    public function testFindForCustomerForbiddenForOtherCustomer(): void
    {
        $this->seedPlan('plan-find-1');
        $started = $this->startSub('cust-find-1', 'plan-find-1', 'start-key-find');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Forbidden');
        $this->service->findForCustomer((string) $started['id'], 'cust-other', '');
    }

    public function testTransitionReplayAndActionMismatch(): void
    {
        $this->seedPlan('plan-trans-1');
        $started = $this->startSub('cust-trans-1', 'plan-trans-1', 'start-key-trans');
        $id = (string) $started['id'];

        $first = $this->service->transition($id, 'pause', 'trans-key-1', 'cust-trans-1');
        self::assertSame('paused', $first['state']);
        $replay = $this->service->transition($id, 'pause', 'trans-key-1', 'cust-trans-1');
        self::assertSame('paused', $replay['state']);
        self::assertSame($id, $replay['subscription_id']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency key was reused for a different action');
        $this->service->transition($id, 'cancel', 'trans-key-1', 'cust-trans-1');
    }

    public function testTransitionKeyUsedByAnotherSubscription(): void
    {
        $this->seedPlan('plan-trans-2');
        $first = $this->startSub('cust-trans-2', 'plan-trans-2', 'start-key-trans-2a');
        $second = $this->startSub('cust-trans-2', 'plan-trans-2', 'start-key-trans-2b');
        $this->service->transition((string) $first['id'], 'pause', 'trans-key-shared', 'cust-trans-2');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency key already used');
        $this->service->transition((string) $second['id'], 'pause', 'trans-key-shared', 'cust-trans-2');
    }

    public function testRenewLifecycleAndReplay(): void
    {
        $this->seedPlan('plan-renew-1');
        $started = $this->startSub('cust-renew-1', 'plan-renew-1', 'start-key-renew');
        $id = (string) $started['id'];

        $result = $this->service->renew($id, 'renew-key-1', 'cust-renew-1');
        self::assertSame('pending', $result['state']);
        self::assertSame($id, $result['subscription_id']);
        $attempts = Database::select("SELECT * FROM subscription_renewal_attempts WHERE idempotency_key = ?", ['renew-key-1']);
        self::assertCount(1, $attempts);
        self::assertSame('pending', $attempts[0]['state']);
        $jobs = Database::select("SELECT * FROM commerce_jobs WHERE name = ?", ['subscription.renewal']);
        self::assertNotEmpty($jobs);

        $replay = $this->service->renew($id, 'renew-key-1', 'cust-renew-1');
        self::assertSame('pending', $replay['state']);

        $other = $this->startSub('cust-renew-1', 'plan-renew-1', 'start-key-renew-2');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency key already used');
        $this->service->renew((string) $other['id'], 'renew-key-1', 'cust-renew-1');
    }

    public function testRenewGuards(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Subscription not found');
        $this->service->renew('no-such-sub', 'renew-key-x', 'cust-x');
    }

    public function testRenewRejectsNonBillableAndEmptyKey(): void
    {
        $this->seedPlan('plan-renew-2');
        $started = $this->startSub('cust-renew-2', 'plan-renew-2', 'start-key-renew-2');
        $id = (string) $started['id'];
        $this->service->transition($id, 'pause', 'trans-key-renew-2', 'cust-renew-2');

        try {
            $this->service->renew($id, 'renew-key-2', 'cust-renew-2');
            self::fail('renew() should reject a paused subscription');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Subscription is not billable', $e->getMessage());
        }

        $this->service->transition($id, 'resume', 'trans-key-renew-2b', 'cust-renew-2');
        try {
            $this->service->renew($id, '', 'cust-renew-2');
            self::fail('renew() should reject an empty key');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Idempotency key is required', $e->getMessage());
        }
    }

    public function testRenewEnqueueFailureMarksRetryable(): void
    {
        $this->seedPlan('plan-renew-3');
        $started = $this->startSub('cust-renew-3', 'plan-renew-3', 'start-key-renew-3');
        $service = $this->serviceWithFailingJobs();
        try {
            $service->renew((string) $started['id'], 'renew-key-3', 'cust-renew-3');
            self::fail('renew() should rethrow the queue failure');
        } catch (\RuntimeException $e) {
            self::assertSame('queue down', $e->getMessage());
        }
        $attempts = Database::select("SELECT * FROM subscription_renewal_attempts WHERE idempotency_key = ?", ['renew-key-3']);
        self::assertCount(1, $attempts);
        self::assertSame('retryable', $attempts[0]['state']);
        self::assertSame('queue down', $attempts[0]['last_error']);
    }

    public function testScheduleRenewalsEnqueueFailureMarksRetryable(): void
    {
        $this->seedPlan('plan-sched-1');
        $started = $this->startSub('cust-sched-1', 'plan-sched-1', 'start-key-sched');
        $this->updateSubscription((string) $started['id'], ['next_billing_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $service = $this->serviceWithFailingJobs();
        $result = $service->scheduleRenewals(date('Y-m-d H:i:s'), 10);
        self::assertSame(['queued' => 0, 'skipped' => 1], $result);
        $key = 'renewal:' . $started['id'] . ':' . $this->subscriptionRow((string) $started['id'])['next_billing_at'];
        $attempts = Database::select('SELECT * FROM subscription_renewal_attempts WHERE idempotency_key = ?', [$key]);
        self::assertCount(1, $attempts);
        self::assertSame('retryable', $attempts[0]['state']);
    }

    public function testProcessRenewalCancelledBeforeEffective(): void
    {
        $this->seedPlan('plan-proc-1');
        $started = $this->startSub('cust-proc-1', 'plan-proc-1', 'start-key-proc-1');
        $id = (string) $started['id'];
        $this->service->transition($id, 'cancel', 'trans-key-proc-1', 'cust-proc-1');
        $this->updateSubscription($id, ['cancellation_effective_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $this->seedPendingAttempt($id, 'renewal-key-proc-1');

        try {
            $this->service->processRenewal($id, 'renewal-key-proc-1');
            self::fail('processRenewal() should reject a cancelled subscription');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Subscription is cancelled', $e->getMessage());
        }
        self::assertSame('cancelled', $this->subscriptionRow($id)['state']);
        $attempts = Database::select('SELECT * FROM subscription_renewal_attempts WHERE idempotency_key = ?', ['renewal-key-proc-1']);
        self::assertSame('failed', $attempts[0]['state']);
    }

    public function testProcessRenewalSuccessReactivatesPastDue(): void
    {
        $this->seedPlan('plan-proc-2');
        $started = $this->startSub('cust-proc-2', 'plan-proc-2', 'start-key-proc-2');
        $id = (string) $started['id'];
        $before = $this->subscriptionRow($id);
        $this->updateSubscription($id, ['state' => 'past_due']);
        $this->seedPendingAttempt($id, 'renewal-key-proc-2');

        $result = $this->service->processRenewal($id, 'renewal-key-proc-2');
        self::assertSame('succeeded', $result['state']);
        $after = $this->subscriptionRow($id);
        self::assertSame('active', $after['state']);
        self::assertGreaterThan(strtotime((string) $before['next_billing_at']), strtotime((string) $after['next_billing_at']));
    }

    public function testReconcileWebhook(): void
    {
        $this->seedPlan('plan-webhook-1');
        $started = $this->startSub('cust-webhook-1', 'plan-webhook-1', 'start-key-webhook');
        $id = (string) $started['id'];
        $this->updateSubscription($id, ['state' => 'past_due']);
        $this->service->reconcileWebhook($id, 'authorized', 'evt-1');
        self::assertSame('active', $this->subscriptionRow($id)['state']);

        $this->updateSubscription($id, ['state' => 'past_due']);
        $this->service->reconcileWebhook($id, 'weird-state', 'evt-2');
        self::assertSame('past_due', $this->subscriptionRow($id)['state']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('intervalProvider')]
    public function testStartBillingIntervals(string $interval, string $expectedUnit): void
    {
        $planId = 'plan-interval-' . $interval;
        $this->seedPlan($planId, $interval);
        $before = time();
        $started = $this->startSub('cust-interval-1', $planId, 'start-key-' . $interval);
        $next = strtotime((string) $started['next_billing_at']);
        self::assertNotFalse($next);
        $expected = strtotime('+1 ' . $expectedUnit, $before);
        self::assertNotFalse($expected);
        self::assertLessThanOrEqual(5, abs($next - $expected));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function intervalProvider(): array
    {
        return [
            'weekly' => ['weekly', 'week'],
            'yearly' => ['yearly', 'year'],
            'daily' => ['daily', 'day'],
        ];
    }
}
