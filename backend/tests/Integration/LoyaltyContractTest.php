<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Contracts\CodPaymentGateway;
use App\Models\Customer;
use App\Models\LoyaltyLedger;
use App\Models\Order;
use App\Models\Payment;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Order\Application\OrderManager;
use App\Modules\Payment\Application\PaymentCommandService;
use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Platform\Infrastructure\CodPaymentProvider;
use App\Modules\Platform\Infrastructure\CouponStoreAdapter;
use App\Modules\Platform\Infrastructure\OrderAdminAdapter;
use App\Modules\Platform\Infrastructure\OrderCommandAdapter;
use App\Modules\Platform\Infrastructure\PaymentStoreAdapter;
use App\Modules\Platform\Infrastructure\PromotionStoreAdapter;
use App\Modules\Platform\Infrastructure\V2SideEffectRepository;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Promotion\Application\PromotionService;
use App\Repositories\CouponRepository;
use App\Repositories\OrderRepository;
use App\Support\Ids;
use Siro\Core\Event;
use Tests\TestCase;

/**
 * Batch 2 Wave-0 W0-3a: the published loyalty integration contract, plus the
 * W0-3c/d/e confirmations. Every test here is a contract guarantee the C1
 * lane (siro/loyalty-points) builds on.
 */
final class LoyaltyContractTest extends TestCase
{
    // ---- W0-3a: history() ----

    public function testHistoryReturnsNewestFirstWithSpecFieldsAndPagination(): void
    {
        $customer = $this->customer('history-customer');
        $service = new CustomerEngagementService();
        $this->settledOrder($customer, 'history-order-1', 10000, 'delivered');
        $service->earn($customer, 'history-order-1', 'history-earn-1');
        $account = $service->loyalty($customer);
        self::assertSame(100, $account['balance_points']);

        // Rows with distinct timestamps prove the newest-first ordering.
        $this->ledgerRow((string) $account['id'], $customer, 'redeem', -30, '2026-11-20 10:00:00');
        $this->ledgerRow((string) $account['id'], $customer, 'earn', 50, '2026-11-22 10:00:00');

        $page1 = $service->history($customer, 2, 0);
        self::assertCount(2, $page1);
        // Newest first: the live earn row (created now) before the two
        // back-dated manual rows.
        self::assertSame('earn', $page1[0]['operation']);
        self::assertSame(100, $page1[0]['points']);
        self::assertSame('earn', $page1[1]['operation']);
        self::assertSame(50, $page1[1]['points']);
        self::assertSame('2026-11-22 10:00:00', $page1[1]['created_at']);
        foreach (['id', 'operation', 'points', 'order_id', 'expires_at', 'expired_at', 'created_at'] as $field) {
            self::assertArrayHasKey($field, $page1[0]);
        }
        self::assertArrayNotHasKey('idempotency_key', $page1[0]);
        self::assertArrayNotHasKey('request_fingerprint', $page1[0]);

        $page2 = $service->history($customer, 2, 2);
        self::assertCount(1, $page2);
        self::assertSame('redeem', $page2[0]['operation']);
        self::assertSame(-30, $page2[0]['points']);

        // Limit clamps to 100 but still returns every row when fewer exist.
        self::assertCount(3, $service->history($customer, 500, 0));
        self::assertSame([], $service->history($customer, 50, 99));
    }

    public function testHistoryIsScopedToTheCustomerAndRejectsUnknownCustomers(): void
    {
        $customer = $this->customer('history-scope');
        $other = $this->customer('history-scope-other');
        $service = new CustomerEngagementService();
        $this->settledOrder($customer, 'history-scope-order', 5000, 'delivered');
        $service->earn($customer, 'history-scope-order', 'history-scope-earn');

        self::assertSame([], $service->history($other));
        // Limit/offset clamp (0 -> 1, -5 -> 0) and still return the scoped row.
        self::assertCount(1, $service->history($customer, 0, -5));

        try {
            $service->history('no-such-customer');
            self::fail('history() must reject an unknown customer');
        } catch (\RuntimeException $e) {
            self::assertSame('Customer not found', $e->getMessage());
        }
    }

    // ---- W0-3a / RV-12: loyaltyTotals() ----

    public function testLoyaltyTotalsIsZeroOnAnEmptyLedgerAndSumsAfterActivity(): void
    {
        $service = new CustomerEngagementService();
        self::assertSame(
            ['issued' => 0, 'redeemed' => 0, 'expired' => 0, 'refunded' => 0, 'outstanding_balance' => 0, 'accounts' => 0],
            $service->loyaltyTotals()
        );

        $customer = $this->customer('totals-customer');
        $this->settledOrder($customer, 'totals-order-1', 10000, 'delivered');
        $service->earn($customer, 'totals-order-1', 'totals-earn-1'); // +100
        $service->redeem($customer, 40, 'totals-redeem-1'); // -40
        $service->reverseForRefund($customer, 'totals-order-1', 2500, 10000, 'totals-refund-1'); // -25
        $this->settledOrder($customer, 'totals-order-2', 5000, 'delivered');
        $service->earn($customer, 'totals-order-2', 'totals-earn-2'); // +50
        $service->expire($customer, date('c', time() + 31600000), 'totals-expire-1'); // expires the remaining 85

        $totals = $service->loyaltyTotals();
        self::assertSame(150, $totals['issued']);
        self::assertSame(-40, $totals['redeemed']);
        self::assertSame(-25, $totals['refunded']);
        self::assertSame(-85, $totals['expired']);
        self::assertSame(0, $totals['outstanding_balance']);
        self::assertSame(1, $totals['accounts']);
    }

    // ---- W0-3a: idempotency + exception mapping ----

    public function testEarnAndRedeemIdempotencyAndExceptionMapping(): void
    {
        $customer = $this->customer('contract-customer');
        $other = $this->customer('contract-other');
        $service = new CustomerEngagementService();
        $this->settledOrder($customer, 'contract-order-1', 10000, 'delivered');
        $this->settledOrder($customer, 'contract-order-2', 2000, 'delivered');

        $first = $service->earn($customer, 'contract-order-1', 'contract-earn');
        self::assertSame($first['id'], $service->earn($customer, 'contract-order-1', 'contract-earn')['id']);

        foreach (['', '   ', str_repeat('k', 129)] as $badKey) {
            try {
                $service->earn($customer, 'contract-order-2', $badKey);
                self::fail('earn() must require a non-empty key of max 128 chars');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Idempotency-Key', $e->getMessage());
            }
        }
        try {
            $service->earn($customer, 'contract-order-2', 'contract-earn');
            self::fail('A key must not be reused for a different order');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Idempotency key was reused for a different request', $e->getMessage());
        }
        try {
            $service->earn($other, 'contract-order-1', 'contract-earn');
            self::fail('A key must not be replayed by another customer');
        } catch (\RuntimeException $e) {
            self::assertSame('Idempotency key belongs to another customer', $e->getMessage());
        }
        try {
            $service->redeem($customer, 101, 'contract-redeem-too-much');
            self::fail('redeem() must not overdraw the balance');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Insufficient points', $e->getMessage());
        }
        $redeemed = $service->redeem($customer, 25, 'contract-redeem');
        self::assertSame($redeemed['id'], $service->redeem($customer, 25, 'contract-redeem')['id']);
        self::assertSame(75, $service->loyalty($customer)['balance_points']);
    }

    public function testEarnRejectsUnsettledOrdersAndOrdersWithoutCapturedPayment(): void
    {
        $customer = $this->customer('gate-customer');
        $service = new CustomerEngagementService();
        // Settled state but no payment row at all.
        Order::create(['id' => 'gate-no-payment', 'number' => 'GATE-1', 'customer_id' => $customer, 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'delivered', 'idempotency_key' => 'gate-no-payment-key']);
        try {
            $service->earn($customer, 'gate-no-payment', 'gate-earn-1');
            self::fail('earn() must require a captured payment');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Points are earned only after payment settlement', $e->getMessage());
        }
        // Captured payment but the order is not in a settled state.
        Order::create(['id' => 'gate-unsettled', 'number' => 'GATE-2', 'customer_id' => $customer, 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'awaiting_payment', 'idempotency_key' => 'gate-unsettled-key']);
        $this->payment('gate-unsettled', 'captured');
        try {
            $service->earn($customer, 'gate-unsettled', 'gate-earn-2');
            self::fail('earn() must require a settled order state');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Points are earned only for settled orders', $e->getMessage());
        }
    }

    // ---- W0-3c(i): points-coupon burn ----

    public function testPointsCouponBurnViaCouponService(): void
    {
        $coupons = new CouponService(new CouponStoreAdapter(new CouponRepository()));
        $promotions = new PromotionService(new PromotionStoreAdapter(), new PromotionStoreAdapter());
        $code = 'PTS-' . strtoupper(bin2hex(random_bytes(5)));
        $endsAt = date('Y-m-d H:i:s', time() + 7 * 86400);
        $row = $coupons->create([
            'code' => $code,
            'rules' => ['type' => 'fixed', 'value' => 10000, 'scope' => 'cart', 'currency' => 'VND', 'min_spend_minor' => 0, 'usage_limit' => 1, 'ends_at' => $endsAt],
        ]);
        self::assertSame($code, $row['code']);
        self::assertSame('active', $row['state']);

        $preview = $promotions->preview($code, 50000, 'VND', [], []);
        self::assertSame(10000, $preview['discount_minor'] ?? null);

        // Global usage_limit: 1 — after one reservation the coupon is spent.
        $promotions->reserveUsage((string) $row['id'], 'burn-order-1', 10000);
        self::assertSame('Promotion usage limit reached', $promotions->preview($code, 50000, 'VND', [], [])['error'] ?? null);

        // ends_at is enforced: an expired points coupon evaluates to an error.
        $expiredCode = 'PTS-' . strtoupper(bin2hex(random_bytes(5)));
        $coupons->create([
            'code' => $expiredCode,
            'rules' => ['type' => 'fixed', 'value' => 1000, 'usage_limit' => 1, 'ends_at' => date('Y-m-d H:i:s', time() - 3600)],
        ]);
        self::assertSame('Promotion is outside its date window', $promotions->preview($expiredCode, 50000, 'VND', [], [])['error'] ?? null);
    }

    // ---- W0-3c(ii): usageCountForCustomer ----

    public function testUsageCountForCustomerEnforcesPerCustomerLimit(): void
    {
        $reader = new PromotionStoreAdapter();
        $customerA = $this->customer('coupon-customer-a');
        $customerB = $this->customer('coupon-customer-b');
        Order::create(['id' => 'coupon-order-a', 'number' => 'COUPON-A', 'customer_id' => $customerA, 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'paid', 'idempotency_key' => 'coupon-order-a-key']);
        Order::create(['id' => 'coupon-order-b', 'number' => 'COUPON-B', 'customer_id' => $customerB, 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'paid', 'idempotency_key' => 'coupon-order-b-key']);

        $coupons = new CouponService(new CouponStoreAdapter(new CouponRepository()));
        $code = 'PTS-' . strtoupper(bin2hex(random_bytes(5)));
        $row = $coupons->create([
            'code' => $code,
            'rules' => ['type' => 'fixed', 'value' => 5000, 'per_customer_limit' => 1, 'ends_at' => date('Y-m-d H:i:s', time() + 86400)],
        ]);
        $couponId = (string) $row['id'];

        self::assertSame(0, $reader->usageCountForCustomer($couponId, $customerA));
        $promotions = new PromotionService($reader, $reader);
        self::assertSame(5000, $promotions->preview($code, 50000, 'VND', [], ['customer_id' => $customerA])['discount_minor'] ?? null);

        $promotions->reserveUsage($couponId, 'coupon-order-a', 5000);
        self::assertSame(1, $reader->usageCountForCustomer($couponId, $customerA));
        self::assertSame(0, $reader->usageCountForCustomer($couponId, $customerB));
        self::assertSame('Promotion per-customer limit reached', $promotions->preview($code, 50000, 'VND', [], ['customer_id' => $customerA])['error'] ?? null);
        self::assertSame(5000, $promotions->preview($code, 50000, 'VND', [], ['customer_id' => $customerB])['discount_minor'] ?? null);
    }

    // ---- W0-3d: payment.captured on the API capture path ----

    public function testApiCaptureEmitsPaymentCapturedWithoutOrderIdInContext(): void
    {
        $repo = new OrderRepository();
        $repo->createPayment(['id' => 'pay-cap-1', 'order_id' => 'order-cap-1', 'provider' => 'cod', 'amount_minor' => 10000, 'state' => 'authorized', 'provider_ref' => null, 'idempotency_key' => 'auth-cap-1']);
        $seen = [];
        $handle = Event::on('payment.captured', static function (mixed $payload) use (&$seen): void {
            if (is_array($payload)) $seen[] = $payload;
        });
        try {
            $service = new PaymentCommandService(new PaymentStoreAdapter(), new PaymentOperationService(new V2SideEffectRepository()), new CodPaymentProvider(new CodPaymentGateway()));
            // The payment API context carries no order_id (PaymentController::run).
            $result = $service->execute('pay-cap-1', 'capture', 10000, 'VND', 'capture-cap-1', ['actor' => 'admin@test', 'source' => 'api']);
            self::assertSame('captured', $result['state']);
        } finally {
            Event::off('payment.captured', $handle);
        }
        self::assertCount(1, $seen);
        self::assertSame('order-cap-1', $seen[0]['order_id'] ?? null);
        self::assertSame('pay-cap-1', $seen[0]['payment_id'] ?? null);
    }

    // ---- W0-3d safety net + W0-3e COD rule: admin-mark-paid ----

    public function testAdminMarkPaidEmitsPaymentCapturedAndCodOrderThenEarns(): void
    {
        $customer = $this->customer('cod-customer');
        $service = new CustomerEngagementService();
        // COD order: placed, payment pending, order awaiting payment.
        Order::create(['id' => 'cod-order-1', 'number' => 'COD-1', 'customer_id' => $customer, 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'awaiting_payment', 'idempotency_key' => 'cod-order-1-key']);
        $this->payment('cod-order-1', 'pending');

        // W0-3e: no accrual while the COD order is unsettled and its
        // payment uncaptured (the state gate fires first; the payment
        // gate is covered in testEarnRejectsUnsettledOrders...).
        try {
            $service->earn($customer, 'cod-order-1', 'cod-earn-early');
            self::fail('A COD order must not earn before its payment is captured');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Points are earned only for settled orders', $e->getMessage());
        }

        // A lane-style accrual listener on payment.captured (best-effort).
        $accrued = [];
        $handle = Event::on('payment.captured', static function (mixed $payload) use ($service, $customer, &$accrued): void {
            if (!is_array($payload) || !is_string($payload['order_id'] ?? null)) return;
            try {
                $accrued[] = $service->earn($customer, (string) $payload['order_id'], 'loyalty-earn:' . $payload['order_id']);
            } catch (\Throwable) {
                // Best-effort listener: never breaks the core flow.
            }
        });
        try {
            $admin = $this->orderAdminService();
            $result = $admin->transition('cod-order-1', 'paid', 'admin@test');
            self::assertSame('paid', $result['state']);
        } finally {
            Event::off('payment.captured', $handle);
        }

        $payments = (new OrderRepository())->payments('cod-order-1');
        self::assertSame('captured', $payments[0]['state'] ?? null);
        self::assertCount(1, $accrued, 'The safety net must fire the accrual listener exactly once');
        self::assertSame(100, $service->loyalty($customer)['balance_points']);
        self::assertSame(100, $service->history($customer)[0]['points']);
    }

    public function testSafetyNetReplaysSafelyAfterAnApiCapture(): void
    {
        $customer = $this->customer('replay-customer');
        $service = new CustomerEngagementService();
        Order::create(['id' => 'replay-order-1', 'number' => 'REPLAY-1', 'customer_id' => $customer, 'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'awaiting_payment', 'idempotency_key' => 'replay-order-1-key']);
        $repo = new OrderRepository();
        $repo->createPayment(['id' => 'pay-replay-1', 'order_id' => 'replay-order-1', 'provider' => 'cod', 'amount_minor' => 10000, 'state' => 'authorized', 'provider_ref' => null, 'idempotency_key' => 'auth-replay-1']);

        $emissions = 0;
        $handle = Event::on('payment.captured', static function (mixed $payload) use ($service, $customer, &$emissions): void {
            if (!is_array($payload) || !is_string($payload['order_id'] ?? null)) return;
            $emissions++;
            try {
                $service->earn($customer, (string) $payload['order_id'], 'loyalty-earn:' . $payload['order_id']);
            } catch (\Throwable) {
            }
        });
        try {
            // Capture via the API path first (emits once; the order is not
            // settled yet, so the listener's earn() throws and is swallowed).
            $payments = new PaymentCommandService(new PaymentStoreAdapter(), new PaymentOperationService(new V2SideEffectRepository()), new CodPaymentProvider(new CodPaymentGateway()));
            $payments->execute('pay-replay-1', 'capture', 10000, 'VND', 'capture-replay-1', ['actor' => 'admin@test']);
            self::assertSame(0, $service->loyalty($customer)['balance_points']);
            // Then admin-mark-paid: the safety net re-emits, and this time
            // earn() succeeds. The replay must not double-credit.
            $this->orderAdminService()->transition('replay-order-1', 'paid', 'admin@test');
        } finally {
            Event::off('payment.captured', $handle);
        }
        self::assertSame(2, $emissions);
        self::assertSame(100, $service->loyalty($customer)['balance_points']);
        self::assertCount(1, LoyaltyLedger::query()->where('customer_id', $customer)->where('operation', 'earn')->get());
    }

    // ---- helpers ----

    private function customer(string $id): string
    {
        Customer::create(['id' => $id, 'email' => $id . '@example.test', 'name' => 'Test Customer', 'created_at' => date('Y-m-d H:i:s')]);
        return $id;
    }

    private function settledOrder(string $customer, string $orderId, int $totalMinor, string $state): void
    {
        Order::create(['id' => $orderId, 'number' => strtoupper($orderId), 'customer_id' => $customer, 'currency' => 'VND', 'subtotal_minor' => $totalMinor, 'grand_total_minor' => $totalMinor, 'state' => $state, 'idempotency_key' => $orderId . '-key']);
        $this->payment($orderId, 'captured');
    }

    private function payment(string $orderId, string $state): void
    {
        Payment::create(['id' => $orderId . '-payment', 'order_id' => $orderId, 'provider' => 'cod', 'amount_minor' => 10000, 'currency' => 'VND', 'state' => $state, 'captured_amount_minor' => $state === 'captured' ? 10000 : 0, 'idempotency_key' => $orderId . '-payment-key']);
    }

    /** @param array<string, mixed> $extra */
    private function ledgerRow(string $accountId, string $customer, string $operation, int $points, string $createdAt): void
    {
        LoyaltyLedger::create([
            'id' => Ids::new(), 'account_id' => $accountId, 'customer_id' => $customer, 'operation' => $operation,
            'points' => $points, 'idempotency_key' => 'manual-' . $operation . '-' . $createdAt, 'request_fingerprint' => 'manual',
            'order_id' => null, 'expires_at' => null, 'expired_at' => null, 'created_at' => $createdAt,
        ]);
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
