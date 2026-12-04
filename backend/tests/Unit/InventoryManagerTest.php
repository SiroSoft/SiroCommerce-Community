<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Inventory\Application\InventoryManager;
use App\Modules\Inventory\Contracts\InventoryStore;
use Tests\TestCase;

final class InventoryManagerTest extends TestCase
{
    public function testReserveBundleReservesAllComponents(): void
    {
        $store = new InMemoryInventoryStore(['v1' => 10, 'v2' => 5]);
        $manager = new InventoryManager($store);

        $reservations = $manager->reserveBundle([
            ['variant_id' => 'v1', 'qty' => 2],
            ['variant_id' => 'v2', 'qty' => 3, 'source_id' => 'default'],
        ], 'cart-1');

        self::assertCount(2, $reservations);
        self::assertSame('held', $reservations[0]['state']);
        self::assertSame(2, $reservations[0]['qty']);
        self::assertSame(3, $reservations[1]['qty']);
        self::assertSame(8, $store->stock('v1'));
        self::assertSame(2, $store->stock('v2'));
    }

    public function testReserveBundleRequiresComponents(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Bundle components are required');
        (new InventoryManager(new InMemoryInventoryStore()))->reserveBundle([], 'cart-1');
    }

    public function testReserveBundleRollsBackHeldReservationsOnFailure(): void
    {
        $store = new InMemoryInventoryStore(['v1' => 10, 'v2' => 0]);
        $manager = new InventoryManager($store);

        try {
            $manager->reserveBundle([
                ['variant_id' => 'v1', 'qty' => 2],
                ['variant_id' => 'v2', 'qty' => 1],
            ], 'cart-1');
            self::fail('Expected reserveBundle() to throw.');
        } catch (\RuntimeException $e) {
            self::assertSame('Out of stock', $e->getMessage());
        }

        // The v1 hold was released again and its stock restored.
        self::assertSame(10, $store->stock('v1'));
        $held = array_filter($store->reservations(), static fn (array $row): bool => $row['variant_id'] === 'v1');
        self::assertCount(1, $held);
        self::assertSame('released', array_values($held)[0]['state']);
    }

    public function testReserveAcrossSourcesRecoversFromPdoExceptionViaIdempotency(): void
    {
        $existing = [
            'id' => 'res-existing', 'variant_id' => 'v1', 'source_id' => 'default',
            'cart_id' => 'cart-1', 'qty' => 1, 'state' => 'held',
            'allocation_key' => 'alloc-1', 'evidence_json' => '{}',
        ];
        $store = new InMemoryInventoryStore(['v1' => 10]);
        $store->byIdempotencyReturns = [null, $existing];
        $store->byAllocationKey = [$existing];
        $store->throwOnAvailability = true;

        $result = (new InventoryManager($store))->reserveAcrossSources('v1', 1, 'cart-1', 900, [], 'idem-1');

        self::assertSame([$existing], $result);
    }

    public function testReserveAcrossSourcesFallsBackToSingleReservationWhenAllocationGroupEmpty(): void
    {
        $existing = [
            'id' => 'res-existing', 'variant_id' => 'v1', 'source_id' => 'default',
            'cart_id' => 'cart-1', 'qty' => 1, 'state' => 'held',
            'allocation_key' => 'alloc-1', 'evidence_json' => '{}',
        ];
        $store = new InMemoryInventoryStore(['v1' => 10]);
        $store->byIdempotencyReturns = [null, $existing];
        $store->byAllocationKey = [];
        $store->throwOnAvailability = true;

        $result = (new InventoryManager($store))->reserveAcrossSources('v1', 1, 'cart-1', 900, [], 'idem-1');

        self::assertSame([$existing], $result);
    }

    public function testReserveAcrossSourcesRethrowsPdoExceptionWithoutIdempotencyKey(): void
    {
        $store = new InMemoryInventoryStore(['v1' => 10]);
        $store->throwOnAvailability = true;

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('simulated storage failure');
        (new InventoryManager($store))->reserveAcrossSources('v1', 1, 'cart-1');
    }

    public function testReserveAcrossSourcesRethrowsPdoExceptionWhenNoExistingReservation(): void
    {
        $store = new InMemoryInventoryStore(['v1' => 10]);
        $store->byIdempotencyReturns = [null, null];
        $store->throwOnAvailability = true;

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('simulated storage failure');
        (new InventoryManager($store))->reserveAcrossSources('v1', 1, 'cart-1', 900, [], 'idem-1');
    }
}

/** In-memory InventoryStore for InventoryManager tests. */
final class InMemoryInventoryStore implements InventoryStore
{
    /** @var array<string, int> on-hand by variant id (source 'default'). */
    private array $stock;

    /** @var array<string, array<string, mixed>> reservations by id. */
    private array $reservations = [];

    /** @var list<array<string, mixed>|null> scripted reservationByIdempotency answers. */
    public array $byIdempotencyReturns = [];

    /** @var list<array<string, mixed>>|null scripted reservationsByAllocationKey answer. */
    public ?array $byAllocationKey = null;

    public bool $throwOnAvailability = false;

    /** @param array<string, int> $stock */
    public function __construct(array $stock = [])
    {
        $this->stock = $stock;
    }

    public function stock(string $variantId): int
    {
        return $this->stock[$variantId] ?? 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function reservations(): array
    {
        return array_values($this->reservations);
    }

    public function item(string $variantId, string $sourceId = 'default'): ?array
    {
        return ['variant_id' => $variantId, 'source_id' => $sourceId, 'on_hand' => $this->stock($variantId)];
    }

    public function tryReserve(string $variantId, int $qty, string $sourceId = 'default'): int
    {
        if (($this->stock[$variantId] ?? 0) < $qty) {
            return 0;
        }
        $this->stock[$variantId] -= $qty;
        return 1;
    }

    public function createReservation(array $data): array
    {
        $this->reservations[(string) $data['id']] = $data;
        return $data;
    }

    public function reservation(string $id): ?array
    {
        return $this->reservations[$id] ?? null;
    }

    public function reservationByIdempotency(string $key): ?array
    {
        if ($this->byIdempotencyReturns !== []) {
            return array_shift($this->byIdempotencyReturns);
        }
        foreach ($this->reservations as $row) {
            if (($row['idempotency_key'] ?? null) === $key) {
                return $row;
            }
        }
        return null;
    }

    public function reservationsByAllocationKey(string $key): array
    {
        if ($this->byAllocationKey !== null) {
            return $this->byAllocationKey;
        }
        return array_values(array_filter(
            $this->reservations,
            static fn (array $row): bool => ($row['allocation_key'] ?? null) === $key,
        ));
    }

    public function releaseReserved(string $variantId, int $qty, string $sourceId = 'default'): void
    {
        $this->stock[$variantId] = ($this->stock[$variantId] ?? 0) + $qty;
    }

    public function commitReserved(string $variantId, int $qty, string $sourceId = 'default'): void
    {
    }

    public function markReservation(string $id, string $state, ?string $orderId = null): int
    {
        if (!isset($this->reservations[$id]) || $this->reservations[$id]['state'] === $state) {
            return 0;
        }
        $this->reservations[$id]['state'] = $state;
        if ($orderId !== null) {
            $this->reservations[$id]['order_id'] = $orderId;
        }
        return 1;
    }

    public function ledger(array $data): void
    {
    }

    public function receiveReturn(string $variantId, int $qty, string $disposition, string $returnId, string $lineId, string $actor, string $sourceId = 'default'): void
    {
        $this->stock[$variantId] = ($this->stock[$variantId] ?? 0) + $qty;
    }

    public function sourceAvailability(string $variantId, ?string $storeId = null, ?string $companyId = null): array
    {
        if ($this->throwOnAvailability) {
            $this->throwOnAvailability = false;
            throw new \PDOException('simulated storage failure');
        }
        return [[
            'source_id' => 'default', 'available' => $this->stock($variantId),
            'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0, 'lead_time_hours' => 0,
        ]];
    }

    public function lockSources(string $variantId, array $sourceIds): void
    {
    }

    public function transfer(array $data): array
    {
        return $data;
    }

    public function adjustOnHand(string $variantId, int $onHand, string $actor, string $sourceId, string $evidence): array
    {
        $this->stock[$variantId] = $onHand;
        return ['variant_id' => $variantId, 'on_hand' => $onHand];
    }

    public function setSourcePriority(string $variantId, string $sourceId, int $priority): array
    {
        return ['variant_id' => $variantId, 'source_id' => $sourceId, 'priority' => $priority];
    }
}
