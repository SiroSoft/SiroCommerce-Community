<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\MemberPriceController;
use App\Modules\Promotion\Application\MemberPriceService;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class MemberPriceControllerTest extends TestCase
{
    private MemberPriceController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new MemberPriceController(new MemberPriceService());
    }

    private function seedVariant(): string
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $productId,
            'status' => 'active', 'type' => 'simple',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId, 'price_minor' => 50000,
        ]);
        return $variantId;
    }

    public function testStoreHappyAndUpsertsSameTier(): void
    {
        $variantId = $this->seedVariant();
        $body = ['variant_id' => $variantId, 'tier' => 'gold', 'price_minor' => 40000, 'currency' => 'VND'];
        $first = $this->controller->store(new Request('POST', '/member-prices', [], ['Idempotency-Key' => 'mp-1'], $body));
        self::assertSame(201, $first->statusCode(), (string) json_encode($first->payload()));
        self::assertSame(40000, $first->payload()['data']['price_minor']);

        $second = $this->controller->store(new Request('POST', '/member-prices', [], ['Idempotency-Key' => 'mp-2'], array_merge($body, ['price_minor' => 35000])));
        self::assertSame(201, $second->statusCode());
        self::assertSame(35000, $second->payload()['data']['price_minor']);
        self::assertSame(1, (int) Database::connection()->query('SELECT COUNT(*) FROM member_prices')->fetchColumn());

        $list = $this->controller->index(new Request('GET', '/member-prices', ['variant_id' => $variantId], [], []));
        self::assertSame(200, $list->statusCode());
        self::assertCount(1, $list->payload()['data']);
    }

    public function testStoreRequiresValidKey(): void
    {
        $variantId = $this->seedVariant();
        $response = $this->controller->store(new Request('POST', '/member-prices', [], [], [
            'variant_id' => $variantId, 'tier' => 'gold', 'price_minor' => 40000,
        ]));
        self::assertSame(422, $response->statusCode());
        self::assertSame('A valid Idempotency-Key is required', $response->payload()['message']);
    }

    public function testStoreRejectsUnknownVariantAndBadTier(): void
    {
        $missing = $this->controller->store(new Request('POST', '/member-prices', [], ['Idempotency-Key' => 'mp-1'], [
            'variant_id' => 'no-such-variant', 'tier' => 'gold', 'price_minor' => 40000,
        ]));
        self::assertSame(422, $missing->statusCode());
        self::assertSame('Variant not found', $missing->payload()['message']);

        $variantId = $this->seedVariant();
        $badTier = $this->controller->store(new Request('POST', '/member-prices', [], ['Idempotency-Key' => 'mp-2'], [
            'variant_id' => $variantId, 'tier' => 'diamond', 'price_minor' => 40000,
        ]));
        self::assertSame(422, $badTier->statusCode());
        self::assertSame('tier must be bronze|silver|gold|platinum', $badTier->payload()['message']);
    }

    public function testDestroyHappyAndMissing(): void
    {
        $variantId = $this->seedVariant();
        $created = $this->controller->store(new Request('POST', '/member-prices', [], ['Idempotency-Key' => 'mp-1'], [
            'variant_id' => $variantId, 'tier' => 'silver', 'price_minor' => 45000,
        ]));
        $id = $created->payload()['data']['id'];
        $request = new Request('DELETE', '/member-prices/' . $id, [], [], []);
        $request->setParams(['id' => $id]);

        $deleted = $this->controller->destroy($request);
        self::assertSame(200, $deleted->statusCode());
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM member_prices')->fetchColumn());

        $again = $this->controller->destroy($request);
        self::assertSame(404, $again->statusCode());
        self::assertSame('Member price not found', $again->payload()['message']);
    }
}
