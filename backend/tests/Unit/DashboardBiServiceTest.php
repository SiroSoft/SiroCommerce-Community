<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Dashboard\Application\DashboardBiService;
use App\Modules\Dashboard\Contracts\DashboardBiReader;
use App\Support\CommerceScope;
use Siro\Core\Cache;
use Tests\TestCase;

final class DashboardBiServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function testRangeWindowsUseInclusiveCalendarDays(): void
    {
        $now = (int) strtotime('2026-09-20 12:00:00');

        self::assertSame(['2026-09-14 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('7d', $now));
        self::assertSame(['2026-09-07 00:00:00', '2026-09-13 23:59:59'], DashboardBiService::previousWindowForRange('7d', $now));
        self::assertSame(['2026-08-22 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('30d', $now));
        self::assertSame(['2026-06-23 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('90d', $now));

        $this->expectException(\InvalidArgumentException::class);
        DashboardBiService::windowForRange('14d', $now);
    }

    public function testCalendarAnchoredAndCustomWindows(): void
    {
        $now = (int) strtotime('2026-09-20 12:00:00'); // a Sunday

        self::assertSame(['2026-09-20 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('today', $now));
        self::assertSame(['2026-09-19 00:00:00', '2026-09-19 23:59:59'], DashboardBiService::previousWindowForRange('today', $now));
        self::assertSame(['2026-09-14 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('week', $now));
        self::assertSame(['2026-09-01 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('month', $now));
        self::assertSame(['2026-01-01 00:00:00', '2026-09-20 23:59:59'], DashboardBiService::windowForRange('year', $now));
        self::assertSame(['2026-08-01 00:00:00', '2026-08-10 23:59:59'], DashboardBiService::windowForRange('custom', $now, '2026-08-01', '2026-08-10'));
        self::assertSame(['2026-07-22 00:00:00', '2026-07-31 23:59:59'], DashboardBiService::previousWindowForRange('custom', $now, 'previous_period', '2026-08-01', '2026-08-10'));
        self::assertSame(['2025-09-14 00:00:00', '2025-09-20 23:59:59'], DashboardBiService::previousWindowForRange('7d', $now, 'previous_year'));
        self::assertSame(['2025-08-01 00:00:00', '2025-08-10 23:59:59'], DashboardBiService::previousWindowForRange('custom', $now, 'previous_year', '2026-08-01', '2026-08-10'));

        $this->expectException(\InvalidArgumentException::class);
        DashboardBiService::windowForRange('custom', $now, '2026-08-10', '2026-08-01');
    }

    public function testCustomRangeValidation(): void
    {
        $now = (int) strtotime('2026-09-20 12:00:00');
        foreach ([
            [null, null],
            ['2026-08-01', null],
            ['08/01/2026', '2026-08-10'],
            ['2025-01-01', '2026-01-02'],
        ] as [$from, $to]) {
            try {
                DashboardBiService::windowForRange('custom', $now, $from, $to);
                self::fail('custom range ' . json_encode([$from, $to]) . ' must be rejected');
            } catch (\InvalidArgumentException) {
                // expected
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        DashboardBiService::previousWindowForRange('7d', $now, 'last_year');
    }

    public function testCacheIsKeyedByRangeAndScope(): void
    {
        $reader = $this->reader();
        $service = new DashboardBiService($reader);
        $scope = new CommerceScope('store-a', 'channel-a', 'en', 'VND');

        $service->bi('7d', $scope);
        self::assertSame(8, $reader->calls);

        $service->bi('7d', $scope);
        self::assertSame(8, $reader->calls, 'same range and scope must reuse the 60s cache entry');

        $service->bi('30d', $scope);
        self::assertSame(16, $reader->calls, 'range is part of the cache key');

        $service->bi('30d', new CommerceScope('store-b', 'channel-a', 'en', 'VND'));
        self::assertSame(24, $reader->calls, 'scope is part of the cache key');

        $service->bi('7d', $scope, 'previous_year');
        self::assertSame(32, $reader->calls, 'compare mode is part of the cache key');

        $service->bi('custom', $scope, 'previous_period', '2026-08-01', '2026-08-10');
        self::assertSame(40, $reader->calls, 'custom from/to are part of the cache key');

        $service->bi('custom', $scope, 'previous_period', '2026-08-01', '2026-08-10');
        self::assertSame(40, $reader->calls, 'the same custom window reuses the cache entry');
    }

    public function testFailureFallsBackToZerosInsteadOfThrowing(): void
    {
        $reader = $this->reader(true);
        $result = (new DashboardBiService($reader))->bi('7d', new CommerceScope('store-a', 'channel-a', 'en', 'VND'));

        self::assertIsArray($result['sales']);
        self::assertSame(0, $result['sales']['gross_minor']);
        self::assertSame(0, $result['sales']['orders']);
        self::assertSame(0, $result['sales']['aov_minor']);
        self::assertSame(0, $result['sales']['refunds_minor']);
        self::assertSame([], $result['sales']['by_day']);
        self::assertSame(['sessions' => 0, 'product_views' => 0, 'add_to_cart' => 0, 'checkout_started' => 0, 'orders' => 0], $result['funnel']);
        self::assertSame(['failed_payments' => 0, 'pending_refunds' => 0, 'queue_dead_letters' => 0, 'open_ops_alerts' => 0], $result['ops']);
        self::assertSame([], $result['top_products']);
        self::assertSame([], $result['low_stock']);
    }

    public function testSingleCurrencySalesStayAnObjectAndMultiCurrencyBecomesAList(): void
    {
        $single = $this->reader(false, [[
            'currency' => 'VND', 'gross_minor' => 300, 'orders' => 3, 'aov_minor' => 100, 'refunds_minor' => 10,
            'by_day' => [['date' => '2026-09-20', 'gross_minor' => 300, 'orders' => 3]],
        ]]);
        $singleResult = (new DashboardBiService($single))->bi('7d', new CommerceScope('s', 'c', 'en', 'VND'));
        self::assertArrayHasKey('gross_minor', $singleResult['sales']);

        $multi = $this->reader(false, [
            ['currency' => 'USD', 'gross_minor' => 100, 'orders' => 1, 'aov_minor' => 100, 'refunds_minor' => 0, 'by_day' => []],
            ['currency' => 'VND', 'gross_minor' => 300, 'orders' => 3, 'aov_minor' => 100, 'refunds_minor' => 0, 'by_day' => []],
        ]);
        $multiResult = (new DashboardBiService($multi))->bi('7d', new CommerceScope('s-multi', 'c', 'en', 'VND'));
        self::assertCount(2, $multiResult['sales']);
        self::assertCount(2, $multiResult['sales_by_currency']);
    }

    public function testEmptyPayloadHasZeroedShape(): void
    {
        $payload = (new DashboardBiService($this->reader()))->emptyPayload('7d', new CommerceScope('s', 'c', 'en', 'VND'));
        self::assertSame('7d', $payload['range']);
        self::assertSame(['from' => '', 'to' => ''], $payload['window']);
        self::assertSame([], $payload['sales_by_currency']);
        self::assertSame([], $payload['top_products']);
        self::assertSame([], $payload['top_customers']);
        self::assertSame([], $payload['today_orders']);
        self::assertSame([], $payload['low_stock']);
        self::assertIsString($payload['generated_at']);
        self::assertSame('VND', $payload['sales']['currency']);
        self::assertSame(0, $payload['sales']['gross_minor']);
        self::assertSame(0, $payload['funnel']['sessions']);
        self::assertSame(0, $payload['ops']['failed_payments']);
    }

    /** @param list<array<string, mixed>> $sales */
    private function reader(bool $fail = false, array $sales = []): DashboardBiReader
    {
        return new class ($fail, $sales) implements DashboardBiReader {
            public int $calls = 0;
            public function __construct(private readonly bool $fail, private readonly array $sales) {}
            private function touch(): void
            {
                $this->calls++;
                if ($this->fail) throw new \RuntimeException('aggregate failed');
            }
            public function sales(string $from, string $to, CommerceScope $scope): array
            {
                $this->touch();
                return $this->sales;
            }
            public function funnel(string $from, string $to, CommerceScope $scope): array
            {
                $this->touch();
                return ['sessions' => 0, 'product_views' => 0, 'add_to_cart' => 0, 'checkout_started' => 0, 'orders' => 0];
            }
            public function topProducts(string $from, string $to, CommerceScope $scope): array
            {
                $this->touch();
                return [];
            }
            public function lowStock(CommerceScope $scope): array
            {
                $this->touch();
                return [];
            }
            public function todayOrders(CommerceScope $scope, int $limit = 5): array
            {
                $this->touch();
                return [];
            }
            public function topCustomers(string $from, string $to, CommerceScope $scope, int $limit = 5): array
            {
                $this->touch();
                return [];
            }
            public function ops(CommerceScope $scope): array
            {
                $this->touch();
                return ['failed_payments' => 0, 'pending_refunds' => 0, 'queue_dead_letters' => 0, 'open_ops_alerts' => 0];
            }
        };
    }
}
