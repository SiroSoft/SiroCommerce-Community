<?php

declare(strict_types=1);

namespace App\Modules\Dashboard\Application;

use App\Modules\Dashboard\Contracts\DashboardBiReader;
use App\Support\CommerceScope;
use Siro\Core\Cache;

/**
 * Actionable business pulse for the admin dashboard. The reader is best-effort:
 * a failed aggregate degrades to zeros rather than failing the whole request.
 */
final class DashboardBiService
{
    private const CACHE_TTL_SECONDS = 60;
    private const RANGES = ['7d' => 7, '30d' => 30, '90d' => 90];

    public function __construct(private readonly DashboardBiReader $reader) {}

    /** @return array<string, mixed> */
    public function bi(string $range, CommerceScope $scope, string $compare = 'previous_period', ?string $from = null, ?string $to = null): array
    {
        [$windowFrom, $windowTo] = self::windowForRange($range, null, $from, $to);
        [$previousFrom, $previousTo] = self::previousWindowForRange($range, null, $compare, $from, $to);
        $key = 'admin:dashboard:bi:v2:' . $range . ':' . $compare . ':' . ($from ?? '') . ':' . ($to ?? '') . ':' . $scope->key();
        /** @var array<string, mixed> $payload */
        $payload = Cache::remember($key, self::CACHE_TTL_SECONDS, function () use ($range, $compare, $windowFrom, $windowTo, $previousFrom, $previousTo, $scope): array {
            $blocks = $this->attempt(fn (): array => $this->reader->sales($windowFrom, $windowTo, $scope), []);
            $previousBlocks = $this->attempt(fn (): array => $this->reader->sales($previousFrom, $previousTo, $scope), []);
            return [
                'range' => $range,
                'compare' => $compare,
                'window' => ['from' => $windowFrom, 'to' => $windowTo],
                'previous_window' => ['from' => $previousFrom, 'to' => $previousTo],
                'sales' => count($blocks) === 1 ? $this->withComparison($blocks[0], $previousBlocks) : ($blocks === [] ? $this->zeroSalesBlock($scope->currency) : $this->compareSales($blocks, $previousBlocks)),
                'sales_by_currency' => $this->compareSales($blocks, $previousBlocks),
                'funnel' => $this->normalizeFunnel($this->attempt(fn (): array => $this->reader->funnel($windowFrom, $windowTo, $scope), [])),
                'top_products' => $this->attempt(fn (): array => $this->reader->topProducts($windowFrom, $windowTo, $scope), []),
                'top_customers' => $this->attempt(fn (): array => $this->reader->topCustomers($windowFrom, $windowTo, $scope), []),
                'today_orders' => $this->attempt(fn (): array => $this->reader->todayOrders($scope), []),
                'low_stock' => $this->attempt(fn (): array => $this->reader->lowStock($scope), []),
                'ops' => $this->normalizeOps($this->attempt(fn (): array => $this->reader->ops($scope), [])),
                'generated_at' => gmdate('c'),
            ];
        });
        return $payload;
    }

    /**
     * Calendar-day window used by the range selector. 7d/30d/90d include
     * today; today/week/month/year are calendar-anchored; custom takes
     * explicit YYYY-MM-DD from/to (at most 365 days).
     *
     * @return array{0: string, 1: string}
     */
    public static function windowForRange(string $range, ?int $now = null, ?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate] = self::dateWindowForRange($range, $now, $from, $to);
        return [$fromDate . ' 00:00:00', $toDate . ' 23:59:59'];
    }

    /**
     * The comparison window: previous_period is the equal-length window
     * immediately before the selected range; previous_year is the same
     * window shifted back one year.
     *
     * @return array{0: string, 1: string}
     */
    public static function previousWindowForRange(string $range, ?int $now = null, string $compare = 'previous_period', ?string $from = null, ?string $to = null): array
    {
        if ($compare !== 'previous_period' && $compare !== 'previous_year') throw new \InvalidArgumentException('Compare must be previous_period or previous_year');
        [$fromDate, $toDate] = self::dateWindowForRange($range, $now, $from, $to);
        if ($compare === 'previous_year') {
            return [
                date('Y-m-d', (int) strtotime('-1 year', (int) strtotime($fromDate))) . ' 00:00:00',
                date('Y-m-d', (int) strtotime('-1 year', (int) strtotime($toDate))) . ' 23:59:59',
            ];
        }
        $days = (int) (((int) strtotime($toDate) - (int) strtotime($fromDate)) / 86400) + 1;
        $previousTo = date('Y-m-d', (int) strtotime('-1 day', (int) strtotime($fromDate)));
        $previousFrom = date('Y-m-d', (int) strtotime('-' . ($days - 1) . ' days', (int) strtotime($previousTo)));
        return [$previousFrom . ' 00:00:00', $previousTo . ' 23:59:59'];
    }

    /** @return array{0: string, 1: string} */
    private static function dateWindowForRange(string $range, ?int $now, ?string $from, ?string $to): array
    {
        $now ??= time();
        $today = date('Y-m-d', $now);
        $days = self::RANGES[$range] ?? null;
        if ($days !== null) {
            return [date('Y-m-d', (int) strtotime('-' . ($days - 1) . ' days', $now)), $today];
        }
        return match ($range) {
            'today' => [$today, $today],
            'week' => [date('Y-m-d', (int) strtotime('monday this week', $now)), $today],
            'month' => [date('Y-m-01', $now), $today],
            'year' => [date('Y-01-01', $now), $today],
            'custom' => self::customDates($from, $to),
            default => throw new \InvalidArgumentException('Range must be one of today, week, month, year, 7d, 30d, 90d, custom'),
        };
    }

    /** @return array{0: string, 1: string} */
    private static function customDates(?string $from, ?string $to): array
    {
        if ($from === null || $to === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
            throw new \InvalidArgumentException('Custom range needs from and to as YYYY-MM-DD dates');
        }
        $fromTs = (int) strtotime($from);
        $toTs = (int) strtotime($to);
        if ($fromTs > $toTs) throw new \InvalidArgumentException('Custom range from must be on or before to');
        if (($toTs - $fromTs) / 86400 + 1 > 365) throw new \InvalidArgumentException('Custom range must be at most 365 days');
        return [$from, $to];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param list<array<string, mixed>> $previousBlocks
     * @return list<array<string, mixed>>
     */
    private function compareSales(array $blocks, array $previousBlocks): array
    {
        /** @var array<string, array<string, mixed>> $previousByCurrency */
        $previousByCurrency = [];
        foreach ($previousBlocks as $block) {
            if (is_string($block['currency'] ?? null)) {
                $previousByCurrency[strtoupper($block['currency'])] = $block;
            }
        }
        return array_map(fn (array $block): array => $this->withComparison($block, $previousBlocks, $previousByCurrency), $blocks);
    }

    /**
     * @param array<string, mixed> $block
     * @param list<array<string, mixed>> $previousBlocks
     * @param array<string, array<string, mixed>>|null $previousByCurrency
     * @return array<string, mixed>
     */
    private function withComparison(array $block, array $previousBlocks, ?array $previousByCurrency = null): array
    {
        if ($previousByCurrency === null) {
            /** @var array<string, array<string, mixed>> $previousByCurrency */
            $previousByCurrency = [];
            foreach ($previousBlocks as $previous) {
                if (is_string($previous['currency'] ?? null)) {
                    $previousByCurrency[strtoupper($previous['currency'])] = $previous;
                }
            }
        }
        $currency = strtoupper(is_string($block['currency'] ?? null) ? $block['currency'] : '');
        $previous = $previousByCurrency[$currency] ?? [];
        $previousGross = is_int($previous['gross_minor'] ?? null) ? $previous['gross_minor'] : 0;
        $previousOrders = is_int($previous['orders'] ?? null) ? $previous['orders'] : 0;
        $previousAov = is_int($previous['aov_minor'] ?? null) ? $previous['aov_minor'] : 0;
        return $block + [
            'previous_gross_minor' => $previousGross,
            'previous_orders' => $previousOrders,
            'previous_aov_minor' => $previousAov,
            'gross_change_pct' => $this->changePercent(is_int($block['gross_minor'] ?? null) ? $block['gross_minor'] : 0, $previousGross),
            'orders_change_pct' => $this->changePercent(is_int($block['orders'] ?? null) ? $block['orders'] : 0, $previousOrders),
            'aov_change_pct' => $this->changePercent(is_int($block['aov_minor'] ?? null) ? $block['aov_minor'] : 0, $previousAov),
        ];
    }

    private function changePercent(int $current, int $previous): ?float
    {
        if ($previous === 0) return null;
        return round((($current - $previous) / $previous) * 100, 1);
    }

    /** @return array<string, mixed> */
    public function emptyPayload(string $range, CommerceScope $scope): array
    {
        return [
            'range' => $range,
            'window' => ['from' => '', 'to' => ''],
            'sales' => $this->zeroSalesBlock($scope->currency),
            'sales_by_currency' => [],
            'funnel' => $this->normalizeFunnel([]),
            'top_products' => [],
            'top_customers' => [],
            'today_orders' => [],
            'low_stock' => [],
            'ops' => $this->normalizeOps([]),
            'generated_at' => gmdate('c'),
        ];
    }

    /**
     * @template T of array
     * @param callable(): T $read
     * @param T $fallback
     * @return T
     */
    private function attempt(callable $read, array $fallback): array
    {
        try {
            return $read();
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /** @return array<string, mixed> */
    private function zeroSalesBlock(string $currency): array
    {
        return ['currency' => strtoupper($currency), 'gross_minor' => 0, 'orders' => 0, 'aov_minor' => 0, 'refunds_minor' => 0, 'by_day' => [], 'previous_gross_minor' => 0, 'previous_orders' => 0, 'previous_aov_minor' => 0, 'gross_change_pct' => null, 'orders_change_pct' => null, 'aov_change_pct' => null];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{sessions: int, product_views: int, add_to_cart: int, checkout_started: int, orders: int}
     */
    private function normalizeFunnel(array $row): array
    {
        return [
            'sessions' => is_int($row['sessions'] ?? null) ? $row['sessions'] : 0,
            'product_views' => is_int($row['product_views'] ?? null) ? $row['product_views'] : 0,
            'add_to_cart' => is_int($row['add_to_cart'] ?? null) ? $row['add_to_cart'] : 0,
            'checkout_started' => is_int($row['checkout_started'] ?? null) ? $row['checkout_started'] : 0,
            'orders' => is_int($row['orders'] ?? null) ? $row['orders'] : 0,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{failed_payments: int, pending_refunds: int, queue_dead_letters: int, open_ops_alerts: int}
     */
    private function normalizeOps(array $row): array
    {
        return [
            'failed_payments' => is_int($row['failed_payments'] ?? null) ? $row['failed_payments'] : 0,
            'pending_refunds' => is_int($row['pending_refunds'] ?? null) ? $row['pending_refunds'] : 0,
            'queue_dead_letters' => is_int($row['queue_dead_letters'] ?? null) ? $row['queue_dead_letters'] : 0,
            'open_ops_alerts' => is_int($row['open_ops_alerts'] ?? null) ? $row['open_ops_alerts'] : 0,
        ];
    }
}
