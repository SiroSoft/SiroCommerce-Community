<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Contracts\CodPaymentGateway;
use App\Models\Customer;
use App\Models\LoyaltyLedger;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Order\Application\OrderManager;
use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Platform\Infrastructure\CodPaymentProvider;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Platform\Infrastructure\OrderAdminAdapter;
use App\Modules\Platform\Infrastructure\OrderCommandAdapter;
use App\Modules\Platform\Infrastructure\V2SideEffectRepository;
use App\Repositories\OrderRepository;
use App\Support\Arr;
use Siro\Core\Event;
use Tests\TestCase;

/**
 * PLATFORM-BUG-2 (C1 REPORT §8 BLOCKED-1): member-placed orders are
 * stamped with the auth user id, but the loyalty ledger is keyed on the
 * customer profile id. These tests prove `CustomerEngagementService`
 * resolves a user id to its profile (via `users.email` ->
 * `customers.email`) and credits the canonical profile id — so the live
 * member COD order path earns points, exactly once per order.
 */
final class LoyaltyIdentityTest extends TestCase
{
    public function testEarnForMemberOrderStampedWithUserIdCreditsProfileId(): void
    {
        $member = $this->member('earn-user-id');
        $service = new CustomerEngagementService();
        // Live shape: ₫100,000 member order, customer_id is the user id.
        $this->settledOrder($member['user'], 'ident-earn-order-1', 100000, 'paid');

        $row = $service->earn($member['user'], 'ident-earn-order-1', 'loyalty-earn:ident-earn-order-1');
        self::assertSame($member['profile'], Arr::str($row, 'customer_id'));
        self::assertSame(1000, Arr::int($row, 'points'));
        self::assertSame('earn', Arr::str($row, 'operation'));

        // The balance the account endpoints read (profile id) matches.
        self::assertSame(1000, $service->loyalty($member['profile'])['balance_points']);
        // …and the same balance is visible when read via the user id.
        self::assertSame(1000, $service->loyalty($member['user'])['balance_points']);
        $history = $service->history($member['user']);
        self::assertCount(1, $history);
        self::assertSame('earn', $history[0]['operation']);
        self::assertSame(1000, $history[0]['points']);
    }

    public function testEarnViaProfileIdForUserStampedOrder(): void
    {
        $member = $this->member('earn-profile-id');
        $service = new CustomerEngagementService();
        $this->settledOrder($member['user'], 'ident-earn-order-2', 10000, 'paid');

        // The account endpoint passes the profile id; the order is still
        // stamped with the user id. Both directions must earn.
        $row = $service->earn($member['profile'], 'ident-earn-order-2', 'loyalty-earn:ident-earn-order-2');
        self::assertSame($member['profile'], Arr::str($row, 'customer_id'));
        self::assertSame(100, $service->loyalty($member['profile'])['balance_points']);
    }

    public function testEarnIsIdempotentAcrossIdentitiesAndReEmittedCapture(): void
    {
        $member = $this->member('earn-idempotent');
        $service = new CustomerEngagementService();
        $this->settledOrder($member['user'], 'ident-earn-order-3', 10000, 'paid');

        $first = $service->earn($member['user'], 'ident-earn-order-3', 'loyalty-earn:ident-earn-order-3');
        // Replay with the profile id and the same key: same row, no credit.
        self::assertSame($first['id'], $service->earn($member['profile'], 'ident-earn-order-3', 'loyalty-earn:ident-earn-order-3')['id']);
        // Replay with the user id again: same row, no credit.
        self::assertSame($first['id'], $service->earn($member['user'], 'ident-earn-order-3', 'loyalty-earn:ident-earn-order-3')['id']);
        self::assertCount(1, LoyaltyLedger::query()->where('customer_id', $member['profile'])->where('operation', 'earn')->get());
        self::assertSame(100, $service->loyalty($member['profile'])['balance_points']);
    }

    public function testEarnRejectsAnotherCustomersOrder(): void
    {
        $member = $this->member('earn-owner-a');
        $other = $this->member('earn-owner-b');
        $service = new CustomerEngagementService();
        $this->settledOrder($member['user'], 'ident-earn-order-4', 10000, 'paid');

        foreach ([$other['user'], $other['profile']] as $callerId) {
            try {
                $service->earn($callerId, 'ident-earn-order-4', 'loyalty-earn:ident-earn-order-4');
                self::fail('earn() must reject another customer\'s order');
            } catch (\RuntimeException $e) {
                self::assertSame('Order not found', $e->getMessage());
            }
        }
        self::assertSame(0, $service->loyalty($member['profile'])['balance_points']);
        self::assertSame(0, $service->loyalty($other['profile'])['balance_points']);
        self::assertCount(0, LoyaltyLedger::query()->where('operation', 'earn')->get());
    }

    public function testRedeemAndHistoryResolveUserIdToProfile(): void
    {
        $member = $this->member('redeem-user-id');
        $service = new CustomerEngagementService();
        $this->settledOrder($member['user'], 'ident-redeem-order', 10000, 'paid');
        $service->earn($member['user'], 'ident-redeem-order', 'loyalty-earn:ident-redeem-order');

        $redeemed = $service->redeem($member['user'], 40, 'loyalty-redeem:ident-redeem');
        self::assertSame($member['profile'], Arr::str($redeemed, 'customer_id'));
        self::assertSame(-40, Arr::int($redeemed, 'points'));
        self::assertSame(60, $service->loyalty($member['profile'])['balance_points']);
        self::assertSame(60, $service->loyalty($member['user'])['balance_points']);

        $viaUser = $service->history($member['user']);
        $viaProfile = $service->history($member['profile']);
        self::assertCount(2, $viaUser);
        self::assertSame($viaProfile, $viaUser);
    }

    public function testUserWithoutProfileAndUnknownIdsAreRejected(): void
    {
        $service = new CustomerEngagementService();
        $orphan = User::create(['name' => 'No Profile', 'email' => 'orphan-user@example.test', 'password' => 'secret-password', 'role' => 'customer', 'status' => 'active']);
        $orphanId = (string) Arr::int(Arr::row($orphan), 'id');
        self::assertNotSame('', $orphanId);

        foreach ([$orphanId, 'no-such-customer'] as $unknownId) {
            try {
                $service->loyalty($unknownId);
                self::fail('loyalty() must reject an id with no customer profile');
            } catch (\RuntimeException $e) {
                self::assertSame('Customer not found', $e->getMessage());
            }
            try {
                $service->earn($unknownId, 'ident-earn-order-1', 'loyalty-earn:ident-earn-order-1');
                self::fail('earn() must reject an id with no customer profile');
            } catch (\RuntimeException $e) {
                self::assertSame('Customer not found', $e->getMessage());
            }
            try {
                $service->history($unknownId);
                self::fail('history() must reject an id with no customer profile');
            } catch (\RuntimeException $e) {
                self::assertSame('Customer not found', $e->getMessage());
            }
        }
    }

    public function testResolveCustomerIdIsPublicAndResolvesBothIdentities(): void
    {
        $member = $this->member('resolve-public');
        $service = new CustomerEngagementService();

        // A profile id passes through unchanged; a user id maps to its
        // profile (the resolution extensions reuse for their own lookups).
        self::assertSame($member['profile'], $service->resolveCustomerId($member['profile']));
        self::assertSame($member['profile'], $service->resolveCustomerId($member['user']));

        // Unknown ids still throw, exactly as the private resolver did.
        $orphan = User::create(['name' => 'No Profile', 'email' => 'resolve-orphan@example.test', 'password' => 'secret-password', 'role' => 'customer', 'status' => 'active']);
        $orphanId = (string) Arr::int(Arr::row($orphan), 'id');
        foreach ([$orphanId, 'no-such-customer'] as $unknownId) {
            try {
                $service->resolveCustomerId($unknownId);
                self::fail('resolveCustomerId() must reject an id with no customer profile');
            } catch (\RuntimeException $e) {
                self::assertSame('Customer not found', $e->getMessage());
            }
        }
    }

    public function testPaymentCapturedListenerAccruesMemberOrderOnMarkPaid(): void
    {
        $member = $this->member('listener-member');
        $service = new CustomerEngagementService();
        // The live C1 shape: COD order stamped with the user id, payment
        // pending, order awaiting payment.
        Order::create(['id' => 'ident-listener-order', 'number' => 'IDENT-LISTENER', 'customer_id' => $member['user'], 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'awaiting_payment', 'idempotency_key' => 'ident-listener-order-key']);
        $this->payment('ident-listener-order', 'pending');

        // A lane-style accrual listener: it only knows the order row, so
        // it passes the order's raw customer_id (the user id) to earn().
        $accrued = [];
        $handle = Event::on('payment.captured', static function (mixed $payload) use ($service, &$accrued): void {
            if (!is_array($payload) || !is_string($payload['order_id'] ?? null)) return;
            $order = Order::query()->where('id', $payload['order_id'])->first();
            if ($order === null) return;
            try {
                $accrued[] = $service->earn(Arr::str(Arr::row($order), 'customer_id'), (string) $payload['order_id'], 'loyalty-earn:' . $payload['order_id']);
            } catch (\Throwable) {
                // Best-effort listener: never breaks the core flow.
            }
        });
        try {
            $result = $this->orderAdminService()->transition('ident-listener-order', 'paid', 'admin@test');
            self::assertSame('paid', $result['state']);
            // A re-emitted payment.captured after the fix (API capture +
            // mark-paid safety net both fire) must not double-credit: the
            // listener runs again with the same key while still attached.
            Event::emit('payment.captured', ['order_id' => 'ident-listener-order', 'payment_id' => 'ident-listener-order-payment']);
        } finally {
            Event::off('payment.captured', $handle);
        }

        self::assertCount(2, $accrued, 'The listener runs on the safety net and on the re-emission');
        self::assertSame($accrued[0]['id'], $accrued[1]['id'], 'The re-emission replays the same earn row');
        self::assertSame(100, $service->loyalty($member['profile'])['balance_points']);
        self::assertSame($member['profile'], Arr::str($accrued[0], 'customer_id'));
        self::assertCount(1, LoyaltyLedger::query()->where('customer_id', $member['profile'])->where('operation', 'earn')->get());
    }

    public function testRefundReversalResolvesUserId(): void
    {
        $member = $this->member('refund-user-id');
        $service = new CustomerEngagementService();
        $this->settledOrder($member['user'], 'ident-refund-order', 10000, 'paid');
        $service->earn($member['user'], 'ident-refund-order', 'loyalty-earn:ident-refund-order');
        self::assertSame(100, $service->loyalty($member['profile'])['balance_points']);

        // OrderAdminService::refund() passes the order's raw customer_id
        // stamp (the user id) to reverseForRefund().
        $reversal = $service->reverseForRefund($member['user'], 'ident-refund-order', 5000, 10000, 'loyalty-refund:ident-refund-order');
        self::assertSame(-50, Arr::int($reversal, 'points'));
        self::assertSame(50, $service->loyalty($member['profile'])['balance_points']);
        // Idempotent replay with the same key.
        self::assertSame($reversal['id'], $service->reverseForRefund($member['user'], 'ident-refund-order', 5000, 10000, 'loyalty-refund:ident-refund-order')['id']);
        self::assertSame(50, $service->loyalty($member['profile'])['balance_points']);
    }

    // ---- helpers ----

    /** @return array{profile: string, user: string} */
    private function member(string $suffix): array
    {
        $profileId = 'ident-' . $suffix;
        $email = $suffix . '@example.test';
        Customer::create(['id' => $profileId, 'email' => $email, 'name' => 'Test Member', 'created_at' => date('Y-m-d H:i:s')]);
        $user = User::create(['name' => 'Test Member', 'email' => $email, 'password' => 'secret-password', 'role' => 'customer', 'status' => 'active']);
        $userId = (string) Arr::int(Arr::row($user), 'id');
        self::assertNotSame('', $userId, 'The member user row must have an id');
        self::assertNotSame($profileId, $userId, 'Profile and user ids must differ (the production split)');
        return ['profile' => $profileId, 'user' => $userId];
    }

    private function settledOrder(string $customerId, string $orderId, int $totalMinor, string $state): void
    {
        Order::create(['id' => $orderId, 'number' => strtoupper($orderId), 'customer_id' => $customerId, 'currency' => 'VND', 'subtotal_minor' => $totalMinor, 'grand_total_minor' => $totalMinor, 'state' => $state, 'idempotency_key' => $orderId . '-key']);
        $this->payment($orderId, 'captured');
    }

    private function payment(string $orderId, string $state): void
    {
        Payment::create(['id' => $orderId . '-payment', 'order_id' => $orderId, 'provider' => 'cod', 'amount_minor' => 10000, 'currency' => 'VND', 'state' => $state, 'captured_amount_minor' => $state === 'captured' ? 10000 : 0, 'idempotency_key' => $orderId . '-payment-key']);
    }

    private function orderAdminService(): OrderAdminService
    {
        return new OrderAdminService(
            new OrderAdminAdapter(new OrderRepository()),
            new OrderManager(new OrderCommandAdapter(new OrderRepository())),
            new PaymentOperationService(new V2SideEffectRepository()),
            new CodPaymentProvider(new CodPaymentGateway()),
            new CustomerEngagementService()
        );
    }
}
