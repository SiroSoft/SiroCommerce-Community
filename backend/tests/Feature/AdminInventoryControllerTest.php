<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminInventoryController;
use App\Modules\Inventory\Application\InventoryAdminService;
use App\Modules\Inventory\Application\InventoryQueryService;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Repositories\ProductRepository;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class AdminInventoryControllerTest extends TestCase
{
    private AdminInventoryController $controller;

    /** @var array<string, string> */
    private array $scopeHeaders = [
        'X-Store-Id' => 'default', 'X-Channel-Id' => 'default',
        'X-Locale' => 'en', 'X-Currency' => 'VND',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $container = Container::getInstance();
        $this->controller = new AdminInventoryController(
            $container->make(InventoryQueryService::class),
            $container->make(InventoryAdminService::class),
            $container->make(ProductRepository::class),
        );
    }

    /** @return array{0:string,1:string} [productId, variantId] */
    private function seedVariant(int $onHand = 10, string $sourceId = 'default'): array
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $productId,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId, 'price_minor' => 50000,
        ]);
        $this->seedSource($sourceId);
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'source_id' => $sourceId,
            'on_hand' => $onHand, 'reserved' => 0, 'low_threshold' => 0,
        ]);
        return [$productId, $variantId];
    }

    private function seedSource(string $sourceId): void
    {
        if (Database::select('SELECT id FROM inventory_sources WHERE source_id = ?', [$sourceId]) === []) {
            Database::table('inventory_sources')->insert([
                'id' => Ids::new(), 'source_id' => $sourceId, 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
    }

    /** @param array<string, mixed> $body */
    private function request(string $variantId, array $body = [], array $headers = [], array $query = []): Request
    {
        $request = new Request('POST', '/admin/inventory', $query, array_merge($this->scopeHeaders, $headers), $body);
        $request->setParams(['variant' => $variantId]);
        return $request;
    }

    public function testShowHappyPath(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->show($this->request($variantId));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame(10, (int) $response->payload()['data']['available']);
        self::assertSame(10, (int) $response->payload()['data']['on_hand']);
    }

    public function testShowUnknownVariantIs404(): void
    {
        $response = $this->controller->show($this->request('var-nope'));
        self::assertSame(404, $response->statusCode());
        self::assertSame('Inventory item not found', $response->payload()['message']);
    }

    public function testShowMissingScopeIs400(): void
    {
        [, $variantId] = $this->seedVariant();
        $request = new Request('POST', '/admin/inventory', [], [], []);
        $request->setParams(['variant' => $variantId]);
        $response = $this->controller->show($request);
        self::assertSame(400, $response->statusCode());
    }

    public function testShowVariantWithoutInventoryIs404(): void
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $productId,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId, 'price_minor' => 50000,
        ]);
        $response = $this->controller->show($this->request($variantId));
        self::assertSame(404, $response->statusCode());
    }

    public function testSourcesHappyPath(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->sources($this->request($variantId));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertCount(1, $response->payload()['data']);
        self::assertSame('default', $response->payload()['data'][0]['source_id']);
    }

    public function testSourcesUnknownVariantIs404(): void
    {
        $response = $this->controller->sources($this->request('var-nope'));
        self::assertSame(404, $response->statusCode());
    }

    public function testAdjustHappyPath(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->adjust($this->request($variantId, ['on_hand' => 25], ['idempotency-key' => 'adj-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Stock updated', $response->payload()['message']);
        $row = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ?', [$variantId]);
        self::assertSame(25, (int) $row[0]['on_hand']);
        self::assertArrayHasKey('adjustment', $response->payload()['data']);
    }

    public function testAdjustWithoutKeyGeneratesOne(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->adjust($this->request($variantId, ['on_hand' => 7]));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $row = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ?', [$variantId]);
        self::assertSame(7, (int) $row[0]['on_hand']);
    }

    public function testAdjustInvalidKeyIs422(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->adjust($this->request($variantId, ['on_hand' => 5], ['idempotency-key' => '-bad key!']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('A valid Idempotency-Key is required', $response->payload()['message']);
    }

    public function testAdjustUnknownVariantIs404(): void
    {
        $response = $this->controller->adjust($this->request('var-nope', ['on_hand' => 5], ['idempotency-key' => 'adj-nope']));
        self::assertSame(404, $response->statusCode());
    }

    public function testTransferHappyPath(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $this->seedSource('wh-2');
        $response = $this->controller->transfer($this->request($variantId, [
            'from_source_id' => 'default', 'to_source_id' => 'wh-2', 'qty' => 4, 'reason' => 'rebalance',
        ], ['idempotency-key' => 'xfer-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $from = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'default']);
        $to = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'wh-2']);
        self::assertSame(6, (int) $from[0]['on_hand']);
        self::assertSame(4, (int) $to[0]['on_hand']);
    }

    public function testTransferRequiresKey(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->transfer($this->request($variantId, [
            'from_source_id' => 'default', 'to_source_id' => 'wh-2', 'qty' => 1,
        ]));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Idempotency-Key is required', $response->payload()['message']);
    }

    public function testTransferExceedingStockIs422(): void
    {
        [, $variantId] = $this->seedVariant(2);
        $this->seedSource('wh-2');
        $response = $this->controller->transfer($this->request($variantId, [
            'from_source_id' => 'default', 'to_source_id' => 'wh-2', 'qty' => 99,
        ], ['idempotency-key' => 'xfer-over']));
        self::assertSame(422, $response->statusCode());
    }

    public function testTransferDuplicateRowIdRethrowsAndRollsBack(): void
    {
        // A PK collision inside the transfer transaction surfaces the
        // PDOException (lines 193-194): the catch finds no existing row
        // for the fresh idempotency key and rethrows; the stock moves
        // roll back with it. Lines 195-200 (existing row found in the
        // catch) need a concurrent duplicate submission racing the
        // pre-check — not reproducible single-threaded.
        [, $variantId] = $this->seedVariant(100);
        $this->seedSource('wh-2');
        $repo = new \App\Repositories\InventoryRepository();
        $first = $repo->transfer([
            'from_source_id' => 'default', 'to_source_id' => 'wh-2',
            'variant_id' => $variantId, 'qty' => 4, 'idempotency_key' => 'xfer-dup-1',
        ]);
        $firstId = (string) ($first['id'] ?? '');
        self::assertNotSame('', $firstId);
        try {
            $repo->transfer([
                'id' => $firstId,
                'from_source_id' => 'default', 'to_source_id' => 'wh-2',
                'variant_id' => $variantId, 'qty' => 4, 'idempotency_key' => 'xfer-dup-2',
            ]);
            self::fail('Expected a duplicate transfer row id to fail');
        } catch (\PDOException $e) {
            self::assertStringContainsString('UNIQUE constraint failed', $e->getMessage());
        }
        $from = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'default']);
        $to = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'wh-2']);
        self::assertSame(96, (int) $from[0]['on_hand']);
        self::assertSame(4, (int) $to[0]['on_hand']);
        self::assertSame(1, (int) Database::select('SELECT COUNT(*) AS c FROM inventory_transfers WHERE idempotency_key = ?', ['xfer-dup-1'])[0]['c']);
        self::assertSame(0, (int) Database::select('SELECT COUNT(*) AS c FROM inventory_transfers WHERE idempotency_key = ?', ['xfer-dup-2'])[0]['c']);
    }

    public function testTransferSameKeySameQtyReplaysWithoutMovingStock(): void
    {
        [, $variantId] = $this->seedVariant(100);
        $this->seedSource('wh-2');
        $repo = new \App\Repositories\InventoryRepository();
        $data = [
            'from_source_id' => 'default', 'to_source_id' => 'wh-2',
            'variant_id' => $variantId, 'qty' => 4, 'idempotency_key' => 'xfer-replay-1',
        ];
        $first = $repo->transfer($data);
        $second = $repo->transfer($data);
        self::assertSame($first['id'], $second['id']);
        self::assertSame('completed', $second['state']);
        $from = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'default']);
        $to = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'wh-2']);
        self::assertSame(96, (int) $from[0]['on_hand']);
        self::assertSame(4, (int) $to[0]['on_hand']);
        self::assertSame(1, (int) Database::select('SELECT COUNT(*) AS c FROM inventory_transfers WHERE idempotency_key = ?', ['xfer-replay-1'])[0]['c']);
    }

    public function testTransferSameKeyDifferentQtyConflicts(): void
    {
        [, $variantId] = $this->seedVariant(100);
        $this->seedSource('wh-2');
        $repo = new \App\Repositories\InventoryRepository();
        $repo->transfer([
            'from_source_id' => 'default', 'to_source_id' => 'wh-2',
            'variant_id' => $variantId, 'qty' => 4, 'idempotency_key' => 'xfer-fp-1',
        ]);
        try {
            $repo->transfer([
                'from_source_id' => 'default', 'to_source_id' => 'wh-2',
                'variant_id' => $variantId, 'qty' => 5, 'idempotency_key' => 'xfer-fp-1',
            ]);
            self::fail('Expected an idempotency fingerprint conflict');
        } catch (\RuntimeException $e) {
            self::assertSame('Idempotency key conflicts with the transfer request', $e->getMessage());
        }
        // The conflicting replay moved no stock.
        $from = Database::select('SELECT on_hand FROM inventory_items WHERE variant_id = ? AND source_id = ?', [$variantId, 'default']);
        self::assertSame(96, (int) $from[0]['on_hand']);
    }

    public function testPriorityHappyPath(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->priority($this->request($variantId, ['source_id' => 'default', 'priority' => 5]));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame(5, (int) $response->payload()['data']['priority']);
        // Priority is per variant+source, not on inventory_sources.
        $row = Database::select('SELECT priority FROM inventory_source_priorities WHERE variant_id = ? AND source_id = ?', [$variantId, 'default']);
        self::assertCount(1, $row);
        self::assertSame(5, (int) $row[0]['priority']);
    }

    public function testReplenishmentListsHints(): void
    {
        [$productId, $variantId] = $this->seedVariant(3);
        Database::table('replenishment_hints')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'product_id' => $productId, 'sold_7' => 14, 'sold_30' => 60,
            'on_hand' => 3, 'available' => 3, 'days_of_cover' => 1, 'suggested_qty' => 20,
            'computed_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('replenishment_hints')->insert([
            'id' => Ids::new(), 'variant_id' => 'var-other', 'product_id' => $productId, 'sold_7' => 0, 'sold_30' => 0,
            'on_hand' => 50, 'available' => 50, 'days_of_cover' => 99, 'suggested_qty' => 0,
            'computed_at' => date('Y-m-d H:i:s'),
        ]);
        $all = $this->controller->replenishment($this->request($variantId));
        self::assertSame(200, $all->statusCode());
        self::assertCount(2, $all->payload()['data']);
        $low = $this->controller->replenishment($this->request($variantId, [], [], ['low_only' => '1']));
        self::assertSame(200, $low->statusCode());
        self::assertCount(1, $low->payload()['data']);
        self::assertSame(20, (int) $low->payload()['data'][0]['suggested_qty']);
    }

    public function testReplenishmentMissingTableReturnsEmpty(): void
    {
        [, $variantId] = $this->seedVariant(3);
        Database::connection()->exec('DROP TABLE replenishment_hints');
        $response = $this->controller->replenishment($this->request($variantId));
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']);
    }

    public function testAtpHappyPath(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->atp($this->request($variantId, [
            'qty' => 2, 'cart_id' => 'cart-1',
        ], ['idempotency-key' => 'atp-1']));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('ATP reserved', $response->payload()['message']);
        $reserved = Database::select('SELECT reserved FROM inventory_items WHERE variant_id = ?', [$variantId]);
        self::assertSame(2, (int) $reserved[0]['reserved']);
    }

    public function testAtpRequiresKey(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->atp($this->request($variantId, ['qty' => 2, 'cart_id' => 'cart-1']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Idempotency-Key is required', $response->payload()['message']);
    }

    public function testAtpZeroQtyIs422(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->atp($this->request($variantId, [
            'qty' => 0, 'cart_id' => 'cart-1',
        ], ['idempotency-key' => 'atp-zero']));
        self::assertSame(422, $response->statusCode());
    }

    public function testAdjustNegativeOnHandIs409(): void
    {
        [, $variantId] = $this->seedVariant(10);
        $response = $this->controller->adjust($this->request($variantId, ['on_hand' => -1], ['idempotency-key' => 'adj-neg']));
        self::assertSame(409, $response->statusCode());
        self::assertSame('on_hand cannot be negative', $response->payload()['message']);
    }
}
