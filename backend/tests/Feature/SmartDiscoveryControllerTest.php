<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SmartDiscoveryController;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class SmartDiscoveryControllerTest extends TestCase
{
    private SmartDiscoveryController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new SmartDiscoveryController();
        $this->seedProduct('p-1', 'Linen Shirt', 'linen-shirt');
        $this->seedVariant('v-1', 'p-1', 45000);
        $this->seedProduct('p-2', 'Linen Pants', 'linen-pants');
        $this->seedVariant('v-2', 'p-2', 55000);
        Database::table('product_images')->insert([
            'id' => 'img-1', 'product_id' => 'p-2', 'url' => '/catalog/b2c/linen-pants-front.svg',
            'alt' => 'Front', 'sort' => 0, 'type' => 'image', 'mime_type' => 'image/svg+xml', 'role' => 'gallery',
        ]);
        Database::table('smart_search_terms')->insert([
            'id' => 'sg-1', 'query' => 'linen shirt', 'submits' => 5, 'clicks' => 2,
        ]);
        Database::table('smart_affinities')->insert([
            'id' => 'aff-1', 'product_a' => 'v-1', 'product_b' => 'v-2', 'orders' => 3, 'score' => 90,
        ]);
        Database::table('smart_review_rollups')->insert([
            'id' => 'roll-1', 'product_id' => 'p-1', 'rating_avg' => 4.5, 'rating_count' => 10,
            'pos_count' => 8, 'neg_count' => 2, 'aspects_json' => '["soft"]', 'excerpts_json' => '{"good": "soft"}',
            'computed_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedProduct(string $id, string $name, string $slug, ?string $minTier = null): void
    {
        Database::table('products')->insert(array_filter([
            'id' => $id, 'name' => $name, 'slug' => $slug, 'status' => 'active',
            'currency' => 'VND', 'min_tier' => $minTier,
        ], static fn ($v): bool => $v !== null));
    }

    private function seedVariant(string $id, string $productId, int $priceMinor): void
    {
        Database::table('product_variants')->insert([
            'id' => $id, 'product_id' => $productId, 'sku' => 'SKU-' . $id, 'price_minor' => $priceMinor,
        ]);
    }

    /** @return array<string, mixed> */
    private static function data(\Siro\Core\Response $response): array
    {
        $payload = $response->payload();
        self::assertIsArray($payload['data'] ?? null);
        return $payload['data'];
    }

    public function testSuggestEmptyQueryReturnsEmpty(): void
    {
        $response = $this->controller->suggest(new Request('GET', '/api/discovery/suggest', ['q' => ''], [], []));
        self::assertSame([], $response->payload()['data']);
        self::assertSame([], $response->payload()['products']);
    }

    public function testSuggestReturnsResults(): void
    {
        $response = $this->controller->suggest(new Request('GET', '/api/discovery/suggest', ['q' => 'lin'], [], []));
        self::assertSame('linen shirt', $response->payload()['data'][0]['query']);
    }

    public function testSuggestFailsClosedWhenTablesMissing(): void
    {
        Database::connection()->exec('DROP TABLE smart_search_terms');
        $response = $this->controller->suggest(new Request('GET', '/api/discovery/suggest', ['q' => 'lin'], [], []));
        self::assertSame([], $response->payload()['data']);
        self::assertSame([], $response->payload()['products']);
    }

    public function testAffinitiesHappy(): void
    {
        $request = new Request('GET', '/api/discovery/affinities', [], [], []);
        $request->setParams(['id' => 'v-1']);
        $response = $this->controller->affinities($request);
        self::assertSame(200, $response->statusCode());
        $data = self::data($response);
        self::assertCount(1, $data);
        self::assertSame('v-2', $data[0]['variant_id']);
        self::assertSame(3, $data[0]['orders']);
        self::assertSame('Linen Pants', $data[0]['name']);
        self::assertSame(55000, $data[0]['price_minor']);
    }

    public function testAffinitiesFailsClosedWhenTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE smart_affinities');
        $request = new Request('GET', '/api/discovery/affinities', [], [], []);
        $request->setParams(['id' => 'v-1']);
        self::assertSame([], self::data($this->controller->affinities($request)));
    }

    public function testAffinitiesGatedBaseReturnsEmpty(): void
    {
        $this->seedProduct('p-gold', 'Gold Vault', 'gold-vault', 'gold');
        $this->seedVariant('v-gold', 'p-gold', 99000);
        $request = new Request('GET', '/api/discovery/affinities', [], [], []);
        $request->setParams(['id' => 'v-gold']);
        self::assertSame([], self::data($this->controller->affinities($request)));
    }

    public function testAffinitiesVariantMissingReturnsEmpty(): void
    {
        Database::connection()->exec('DROP TABLE product_variants');
        $request = new Request('GET', '/api/discovery/affinities', [], [], []);
        $request->setParams(['id' => 'v-1']);
        self::assertSame([], self::data($this->controller->affinities($request)));
    }

    public function testAffinitiesCardFailureSkipsCard(): void
    {
        Database::connection()->exec('DROP TABLE product_images');
        $request = new Request('GET', '/api/discovery/affinities', [], [], []);
        $request->setParams(['id' => 'v-1']);
        $data = self::data($this->controller->affinities($request));
        self::assertCount(1, $data);
        self::assertSame('v-2', $data[0]['variant_id']);
        self::assertArrayNotHasKey('name', $data[0]);
    }

    public function testReviewSummaryHappyAndMissing(): void
    {
        $request = new Request('GET', '/api/discovery/review-summary', [], [], []);
        $request->setParams(['id' => 'p-1']);
        $response = $this->controller->reviewSummary($request);
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertIsArray($data);
        self::assertSame(4.5, $data['rating_avg']);
        self::assertSame(10, $data['rating_count']);
        self::assertSame(['soft'], $data['aspects']);

        $noRow = new Request('GET', '/api/discovery/review-summary', [], [], []);
        $noRow->setParams(['id' => 'p-2']);
        self::assertNull($this->controller->reviewSummary($noRow)->payload()['data']);
    }

    public function testReviewSummaryFailsClosedWhenTableMissing(): void
    {
        Database::connection()->exec('DROP TABLE smart_review_rollups');
        $request = new Request('GET', '/api/discovery/review-summary', [], [], []);
        $request->setParams(['id' => 'p-1']);
        self::assertNull($this->controller->reviewSummary($request)->payload()['data']);
    }

    public function testReviewSummaryHiddenAndMissingProductsReturnNull(): void
    {
        $this->seedProduct('p-gold', 'Gold Vault', 'gold-vault', 'gold');
        $request = new Request('GET', '/api/discovery/review-summary', [], [], []);
        $request->setParams(['id' => 'p-gold']);
        self::assertNull($this->controller->reviewSummary($request)->payload()['data']);

        Database::connection()->exec('DROP TABLE products');
        $request2 = new Request('GET', '/api/discovery/review-summary', [], [], []);
        $request2->setParams(['id' => 'p-1']);
        self::assertNull($this->controller->reviewSummary($request2)->payload()['data']);
    }

    public function testSuggestWithAuthenticatedMemberRunsTierLookup(): void
    {
        $request = new Request('GET', '/api/discovery/suggest', ['q' => 'lin'], [], []);
        $request->setUser(['id' => 'member-1']);
        $response = $this->controller->suggest($request);
        self::assertSame('linen shirt', $response->payload()['data'][0]['query']);
        self::assertNotEmpty($response->payload()['products']);
    }

    public function testAffinitiesWithAuthenticatedMemberRunsTierLookup(): void
    {
        $request = new Request('GET', '/api/discovery/affinities', [], [], []);
        $request->setParams(['id' => 'v-1']);
        $request->setUser(['id' => 'member-1']);
        $data = self::data($this->controller->affinities($request));
        self::assertCount(1, $data);
        self::assertSame('v-2', $data[0]['variant_id']);
    }
}
