<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderLine;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Order\Application\OrderManager;
use App\Modules\Order\Contracts\OrderAdminPort;
use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Tax\Contracts\TaxProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Tests\TestCase;

/** OrderAdminService gap coverage: list, transition idempotency replay, tax recompute arms. */
final class OrderAdminServiceGapTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
    }

    private function admin(): OrderAdminService
    {
        /** @var OrderAdminService $service */
        $service = Container::getInstance()->make(OrderAdminService::class);
        return $service;
    }

    /** @param array<int, array<string, mixed>> $evidence */
    private function orderWithLines(array $evidence, string $suffix): array
    {
        $orderId = Ids::new();
        Order::create([
            'id' => $orderId, 'number' => 'ORD-ADMIN-' . $suffix, 'guest_email' => 'buyer@example.com',
            'currency' => 'VND', 'subtotal_minor' => 20000, 'grand_total_minor' => 20000,
            'tax_minor' => 0, 'state' => 'pending', 'idempotency_key' => 'admin-key-' . $suffix,
            'store_id' => 'default', 'channel_id' => 'web',
            'tax_evidence_json' => json_encode($evidence, JSON_THROW_ON_ERROR),
        ]);
        $lineId = Ids::new();
        OrderLine::create([
            'id' => $lineId, 'order_id' => $orderId, 'variant_id' => 'v-admin-1',
            'sku' => 'ADMIN-001', 'name' => 'Admin Widget', 'qty' => 1,
            'unit_price_minor' => 20000, 'is_preorder' => 0,
        ]);
        return ['order_id' => $orderId, 'line_id' => $lineId];
    }

    private function adminWithTax(TaxProvider $tax): OrderAdminService
    {
        $c = Container::getInstance();
        return new OrderAdminService(
            $c->make(OrderAdminPort::class),
            $c->make(OrderManager::class),
            $c->make(PaymentOperationService::class),
            $c->make(PaymentProvider::class),
            $c->make(CustomerEngagementService::class),
            null,
            $tax,
        );
    }

    private function fakeTax(string $mode): TaxProvider
    {
        return new class($mode) implements TaxProvider {
            public function __construct(private readonly string $mode) {}
            /** @param array<string, mixed> $context @param array<int, array<string, mixed>> $lines @return array{total_minor: int, lines: array<int, array<string, mixed>>, rules: array<int, array<string, mixed>>} */
            public function calculate(array $context, array $lines): array
            {
                if ($this->mode === 'throw') throw new \RuntimeException('provider down');
                if ($this->mode === 'invalid') return ['total_minor' => -1, 'lines' => [], 'rules' => []];
                return ['total_minor' => 100, 'lines' => [], 'rules' => []];
            }
        };
    }

    public function testListDelegatesToLatest(): void
    {
        $ids = $this->orderWithLines([], 'list');
        $result = $this->admin()->list(1, 10);
        self::assertGreaterThanOrEqual(1, $result['meta']['total']);
        $found = array_filter($result['data'], static fn(array $row): bool => ($row['id'] ?? '') === $ids['order_id']);
        self::assertCount(1, $found);
    }

    public function testTransitionIdempotencyReplayReturnsOrder(): void
    {
        $ids = $this->orderWithLines([], 'replay');
        $service = $this->admin();
        $first = $service->transition($ids['order_id'], 'cancelled', 'test-admin', 'buyer asked', 'replay-key-1');
        self::assertSame('cancelled', $first['state']);
        $replayed = $service->transition($ids['order_id'], 'cancelled', 'test-admin', 'buyer asked', 'replay-key-1');
        self::assertSame('cancelled', $replayed['state']);
        self::assertSame($ids['order_id'], $replayed['id']);
    }

    public function testTransitionIdempotencyConflictThrows(): void
    {
        $ids = $this->orderWithLines([], 'conflict');
        $service = $this->admin();
        $service->transition($ids['order_id'], 'cancelled', 'test-admin', 'buyer asked', 'conflict-key-1');
        try {
            $service->transition($ids['order_id'], 'failed', 'test-admin', 'buyer asked', 'conflict-key-1');
            self::fail('Expected idempotency conflict for a different target state');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Idempotency key conflicts with the transition request', $e->getMessage());
        }
    }

    public function testUpdateWithThrowingTaxProviderWrapsError(): void
    {
        $ids = $this->orderWithLines([
            ['variant_id' => 'v-admin-1', 'tax_class' => 'standard', 'destination' => ['country' => 'VN']],
        ], 'tax-throw');
        try {
            $this->adminWithTax($this->fakeTax('throw'))->update(
                $ids['order_id'],
                ['lines' => [['id' => $ids['line_id'], 'qty' => 1]]],
                'test-admin',
            );
            self::fail('Expected tax recompute failure to be wrapped');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Tax could not be recomputed: provider down', $e->getMessage());
        }
    }

    public function testUpdateWithInvalidTaxTotalThrows(): void
    {
        $ids = $this->orderWithLines([
            ['variant_id' => 'v-admin-1', 'tax_class' => 'standard', 'destination' => ['country' => 'VN']],
        ], 'tax-invalid');
        try {
            $this->adminWithTax($this->fakeTax('invalid'))->update(
                $ids['order_id'],
                ['lines' => [['id' => $ids['line_id'], 'qty' => 1]]],
                'test-admin',
            );
            self::fail('Expected an invalid tax total to fail');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Tax provider returned an invalid total', $e->getMessage());
        }
    }

    public function testUpdateResolvesDestinationFromEvidenceRulesAndFallback(): void
    {
        // Entry 1 has neither evidence nor destination (fallback arm, 374,
        // returns [] so the walk continues); entry 2 carries the destination
        // on its first compound rule (367-370).
        $ids = $this->orderWithLines([
            ['variant_id' => 'v-admin-1', 'tax_class' => 'standard'],
            ['variant_id' => 'v-admin-2', 'tax_class' => 'standard', 'evidence' => ['rules' => [['destination' => ['country' => 'VN']]]]],
        ], 'tax-dest');
        $updated = $this->adminWithTax($this->fakeTax('ok'))->update(
            $ids['order_id'],
            ['lines' => [['id' => $ids['line_id'], 'qty' => 1]]],
            'test-admin',
        );
        self::assertSame(100, (int) ($updated['tax_minor'] ?? -1));
    }
}
