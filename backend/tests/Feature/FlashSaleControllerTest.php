<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\FlashSaleController;
use App\Modules\Promotion\Application\FlashSaleService;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class FlashSaleControllerTest extends TestCase
{
    private FlashSaleController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new FlashSaleController(new FlashSaleService());
    }

    private function seedSale(string $name = 'Big Sale'): string
    {
        $id = Ids::new();
        Database::table('flash_sales')->insert([
            'id' => $id, 'name' => $name, 'state' => 'draft',
            'starts_at' => '2026-12-10 00:00:00', 'ends_at' => '2026-12-12 00:00:00',
            'priority' => 0, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function seedVariant(): string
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
        return $variantId;
    }

    /** @param array<string, mixed> $body */
    private function request(array $body = [], array $headers = [], ?string $id = null, ?string $item = null): Request
    {
        $request = new Request('POST', '/admin/flash-sales', [], $headers, $body);
        $params = [];
        if ($id !== null) $params['id'] = $id;
        if ($item !== null) $params['item'] = $item;
        $request->setParams($params);
        return $request;
    }

    public function testIndexListsSalesWithItems(): void
    {
        $saleId = $this->seedSale();
        $variantId = $this->seedVariant();
        Database::table('flash_sale_items')->insert([
            'id' => Ids::new(), 'sale_id' => $saleId, 'variant_id' => $variantId,
            'sale_price_minor' => 30000, 'cap_qty' => 5, 'sold_qty' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->seedSale('Second Sale');
        $response = $this->controller->index($this->request());
        self::assertSame(200, $response->statusCode());
        self::assertCount(2, $response->payload()['data']);
        $first = null;
        foreach ($response->payload()['data'] as $row) {
            if ($row['name'] === 'Big Sale') $first = $row;
        }
        self::assertNotNull($first);
        self::assertCount(1, $first['items']);
        self::assertSame(30000, (int) $first['items'][0]['sale_price_minor']);
    }

    public function testIndexEmpty(): void
    {
        $response = $this->controller->index($this->request());
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']);
    }

    public function testStoreHappyPathIs201(): void
    {
        $response = $this->controller->store($this->request([
            'name' => 'Winter Sale', 'starts_at' => '2026-12-20 00:00:00', 'ends_at' => '2026-12-22 00:00:00',
            'state' => 'active', 'priority' => 3,
        ], ['Idempotency-Key' => 'fs-1']));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Winter Sale', $response->payload()['data']['name']);
        self::assertSame('active', $response->payload()['data']['state']);
        self::assertSame(3, (int) $response->payload()['data']['priority']);
    }

    public function testStoreRequiresValidKey(): void
    {
        $response = $this->controller->store($this->request([
            'name' => 'Winter Sale', 'starts_at' => '2026-12-20 00:00:00', 'ends_at' => '2026-12-22 00:00:00',
        ], ['Idempotency-Key' => '-bad']));
        self::assertSame(422, $response->statusCode());
        self::assertSame('A valid Idempotency-Key is required', $response->payload()['message']);
    }

    public function testStoreInvalidWindowIs422(): void
    {
        $response = $this->controller->store($this->request([
            'name' => 'Bad Sale', 'starts_at' => '2026-12-22 00:00:00', 'ends_at' => '2026-12-20 00:00:00',
        ], ['Idempotency-Key' => 'fs-bad-window']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid sale window', (string) $response->payload()['message']);
    }

    public function testStoreInvalidStateIs422(): void
    {
        $response = $this->controller->store($this->request([
            'name' => 'Bad Sale', 'starts_at' => '2026-12-20 00:00:00', 'ends_at' => '2026-12-22 00:00:00', 'state' => 'live',
        ], ['Idempotency-Key' => 'fs-bad-state']));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid sale state', (string) $response->payload()['message']);
    }

    public function testUpdateHappyPath(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request(
            ['name' => '  Renamed Sale ', 'state' => 'ACTIVE', 'priority' => -2, 'min_tier' => 'GOLD'],
            [],
            $saleId,
        ));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('Renamed Sale', $response->payload()['data']['name']);
        self::assertSame('active', $response->payload()['data']['state']);
        self::assertSame(0, (int) $response->payload()['data']['priority']);
        self::assertSame('gold', $response->payload()['data']['min_tier']);
    }

    public function testUpdateWindow(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request(
            ['starts_at' => '2026-12-11 00:00:00', 'ends_at' => '2026-12-13 00:00:00'],
            [],
            $saleId,
        ));
        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        self::assertSame('2026-12-11 00:00:00', $response->payload()['data']['starts_at']);
    }

    public function testUpdateUnknownSaleIs404(): void
    {
        $response = $this->controller->update($this->request(['name' => 'x'], [], 'sale-nope'));
        self::assertSame(404, $response->statusCode());
    }

    public function testUpdateInvalidTierIs422(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request(['min_tier' => 'diamond'], [], $saleId));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('min_tier must be bronze|silver|gold|platinum', (string) $response->payload()['message']);
    }

    public function testUpdateInvalidNameIs422(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request(['name' => '   '], [], $saleId));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Invalid sale name', $response->payload()['message']);
    }

    public function testUpdateInvalidStateIs422(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request(['state' => 'live'], [], $saleId));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Invalid sale state', $response->payload()['message']);
    }

    public function testUpdateInvalidWindowIs422(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request(['starts_at' => '2026-12-13 00:00:00'], [], $saleId));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Invalid sale window', $response->payload()['message']);
    }

    public function testUpdateNoChangesIs422(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->update($this->request([], [], $saleId));
        self::assertSame(422, $response->statusCode());
        self::assertSame('No changes', $response->payload()['message']);
    }

    public function testUpdateClearsTierWithEmptyString(): void
    {
        $saleId = $this->seedSale();
        $set = $this->controller->update($this->request(['min_tier' => 'gold'], [], $saleId));
        self::assertSame(200, $set->statusCode());
        $cleared = $this->controller->update($this->request(['min_tier' => ''], [], $saleId));
        self::assertSame(200, $cleared->statusCode(), json_encode($cleared->payload()));
        self::assertNull($cleared->payload()['data']['min_tier']);
    }

    public function testAddItemHappyPathIs201(): void
    {
        $saleId = $this->seedSale();
        $variantId = $this->seedVariant();
        $response = $this->controller->addItem($this->request(
            ['variant_id' => $variantId, 'sale_price_minor' => 29900, 'cap_qty' => 10],
            ['Idempotency-Key' => 'fs-item-1'],
            $saleId,
        ));
        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        self::assertSame(29900, (int) $response->payload()['data']['sale_price_minor']);
    }

    public function testAddItemDuplicateIs409(): void
    {
        $saleId = $this->seedSale();
        $variantId = $this->seedVariant();
        $first = $this->controller->addItem($this->request(
            ['variant_id' => $variantId, 'sale_price_minor' => 29900],
            ['Idempotency-Key' => 'fs-item-dup-1'],
            $saleId,
        ));
        self::assertSame(201, $first->statusCode());
        $second = $this->controller->addItem($this->request(
            ['variant_id' => $variantId, 'sale_price_minor' => 29900],
            ['Idempotency-Key' => 'fs-item-dup-2'],
            $saleId,
        ));
        self::assertSame(409, $second->statusCode());
        self::assertStringContainsString('already in this sale', (string) $second->payload()['message']);
    }

    public function testAddItemUnknownSaleIs404(): void
    {
        $variantId = $this->seedVariant();
        $response = $this->controller->addItem($this->request(
            ['variant_id' => $variantId, 'sale_price_minor' => 100],
            ['Idempotency-Key' => 'fs-item-nope'],
            'sale-nope',
        ));
        self::assertSame(404, $response->statusCode());
    }

    public function testAddItemUnknownVariantIs422(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->addItem($this->request(
            ['variant_id' => 'var-nope', 'sale_price_minor' => 100],
            ['Idempotency-Key' => 'fs-item-bad-var'],
            $saleId,
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Variant not found', (string) $response->payload()['message']);
    }

    public function testAddItemNegativePriceIs422(): void
    {
        $saleId = $this->seedSale();
        $variantId = $this->seedVariant();
        $response = $this->controller->addItem($this->request(
            ['variant_id' => $variantId, 'sale_price_minor' => -5],
            ['Idempotency-Key' => 'fs-item-neg'],
            $saleId,
        ));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('must be >= 0', (string) $response->payload()['message']);
    }

    public function testAddItemRequiresValidKey(): void
    {
        $saleId = $this->seedSale();
        $variantId = $this->seedVariant();
        $response = $this->controller->addItem($this->request(
            ['variant_id' => $variantId, 'sale_price_minor' => 100],
            [],
            $saleId,
        ));
        self::assertSame(422, $response->statusCode());
        self::assertSame('A valid Idempotency-Key is required', $response->payload()['message']);
    }

    public function testRemoveItemHappyPath(): void
    {
        $saleId = $this->seedSale();
        $variantId = $this->seedVariant();
        $itemId = Ids::new();
        Database::table('flash_sale_items')->insert([
            'id' => $itemId, 'sale_id' => $saleId, 'variant_id' => $variantId,
            'sale_price_minor' => 30000, 'cap_qty' => 5, 'sold_qty' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $response = $this->controller->removeItem($this->request([], [], $saleId, $itemId));
        self::assertSame(200, $response->statusCode());
        self::assertSame('Flash sale item removed', $response->payload()['message']);
        self::assertSame([], Database::select('SELECT id FROM flash_sale_items WHERE id = ?', [$itemId]));
    }

    public function testRemoveItemUnknownIs404(): void
    {
        $saleId = $this->seedSale();
        $response = $this->controller->removeItem($this->request([], [], $saleId, 'item-nope'));
        self::assertSame(404, $response->statusCode());
    }
}
