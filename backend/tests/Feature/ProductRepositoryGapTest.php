<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Search\Contracts\CatalogSearchProvider;
use App\Repositories\ProductRepository;
use App\Support\Ids;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * ProductRepository gap coverage: provider search failure, brands/types
 * filters, name sort, brand facets, typo fallback (incl. the equal-score
 * tie-break and lazy category load), booking detail slot fallback, and
 * the swallowed member-price / flash-sale failures in findBySlug.
 */
final class ProductRepositoryGapTest extends TestCase
{
    private ProductRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new ProductRepository();
    }

    // ------------------------------------------------------------------ seeds

    /** @param array<string, mixed> $extra @return array{0: string, 1: string} */
    private function seedProduct(string $name, array $extra = []): array
    {
        $id = Ids::new();
        Database::table('products')->insert(array_merge([
            'id' => $id, 'name' => $name, 'slug' => 'product-' . $id,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ], $extra));
        return [$id, 'product-' . $id];
    }

    private function seedVariant(string $productId, int $priceMinor = 50000): string
    {
        $id = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $id, 'product_id' => $productId, 'sku' => 'SKU-' . $id, 'price_minor' => $priceMinor,
        ]);
        return $id;
    }

    private function seedCategory(string $name = 'Gadgets'): string
    {
        $id = Ids::new();
        Database::table('categories')->insert([
            'id' => $id, 'parent_id' => null, 'name' => $name,
            'slug' => 'cat-' . $id, 'sort' => 0,
        ]);
        return $id;
    }

    // ------------------------------------------------------------------ tests

    public function testProviderSearchFailureFallsBackToSql(): void
    {
        [$id] = $this->seedProduct('Widget Pro');
        $throwing = new class implements CatalogSearchProvider {
            /** @param array<string, mixed> $filters @return array{ids: list<string>, total: int}|null */
            public function search(string $q, array $filters, int $limit, int $offset): ?array
            {
                throw new \RuntimeException('search backend down');
            }
        };
        $repo = new ProductRepository($throwing);
        $page = $repo->paginateActive(1, 10, null, ['search' => 'widget', 'sort' => 'featured']);
        $ids = array_column($page['data'], 'id');
        self::assertContains($id, $ids);
    }

    public function testBrandsFilter(): void
    {
        [$a] = $this->seedProduct('Alpha', ['brand_id' => 'brand-a']);
        [$b] = $this->seedProduct('Beta', ['brand_id' => 'brand-b']);
        [$c] = $this->seedProduct('Gamma', ['brand_id' => 'brand-a']);

        $page = $this->repo->paginateActive(1, 10, null, ['brands' => ['Brand-A', ' brand-a ']]);
        $ids = array_column($page['data'], 'id');
        self::assertSame(2, count($ids));
        self::assertContains($a, $ids);
        self::assertContains($c, $ids);
        self::assertNotContains($b, $ids);
    }

    public function testTypesFilter(): void
    {
        $this->seedProduct('Alpha', ['type' => 'simple']);
        [$booking] = $this->seedProduct('Beta', ['type' => 'booking']);

        $page = $this->repo->paginateActive(1, 10, null, ['types' => ['booking']]);
        self::assertSame([$booking], array_column($page['data'], 'id'));
    }

    public function testSortByNameDesc(): void
    {
        $this->seedProduct('Alpha');
        $this->seedProduct('Beta');
        $this->seedProduct('Gamma');

        $page = $this->repo->paginateActive(1, 10, null, ['sort' => 'name_desc']);
        self::assertSame(['Gamma', 'Beta', 'Alpha'], array_column($page['data'], 'name'));
    }

    public function testBrandFacets(): void
    {
        $this->seedProduct('Alpha', ['brand_id' => 'brand-a']);
        $this->seedProduct('Beta', ['brand_id' => 'brand-b']);
        $this->seedProduct('Gamma', ['brand_id' => 'brand-a']);

        $page = $this->repo->paginateActive(1, 10, null, []);
        $brands = $page['meta']['facets']['brand'] ?? [];
        $byValue = [];
        foreach ($brands as $facet) $byValue[(string) $facet['value']] = (int) $facet['count'];
        self::assertSame(2, $byValue['brand-a'] ?? 0);
        self::assertSame(1, $byValue['brand-b'] ?? 0);
    }

    public function testTypoFallbackWithEqualScores(): void
    {
        $categoryId = $this->seedCategory();
        [$first] = $this->seedProduct('Blue Widget', ['category_id' => $categoryId]);
        [$second] = $this->seedProduct('Blue Widget', ['category_id' => $categoryId]);

        $page = $this->repo->paginateActive(1, 10, null, ['search' => 'widgte', 'sort' => 'featured']);
        self::assertSame(2, (int) $page['meta']['total']);
        $ids = array_column($page['data'], 'id');
        // Equal scores + equal folded names: tie broken by id.
        $expected = [$first, $second];
        sort($expected, SORT_STRING);
        self::assertSame($expected, $ids);
    }

    public function testFindBySlugBookingFallbackSlots(): void
    {
        [$productId, $slug] = $this->seedProduct('Yoga Class', ['type' => 'booking']);
        $firstVariant = $this->seedVariant($productId, 80000);
        $secondVariant = $this->seedVariant($productId, 90000);
        Database::table('booking_slots')->insert([
            'id' => Ids::new(), 'variant_id' => $secondVariant, 'starts_at' => '2026-12-25 10:00:00',
            'ends_at' => '2026-12-25 11:00:00', 'capacity' => 4, 'price_minor' => 90000, 'currency' => 'USD',
        ]);

        $detail = $this->repo->findBySlug($slug);
        self::assertNotNull($detail);
        self::assertSame(1, count($detail['booking_slots'] ?? []));
        self::assertSame($secondVariant, $detail['booking_slots'][0]['variant_id']);
        self::assertSame(1, (int) ($detail['booking']['slots_count'] ?? 0));
        // booking.variant_id is variants[0], and catalogProjections orders
        // variants by id, so it is whichever random id sorts first — not
        // necessarily the first one seeded.
        $sorted = [$firstVariant, $secondVariant];
        sort($sorted, SORT_STRING);
        self::assertSame($sorted[0], $detail['booking']['variant_id']);
    }

    public function testFindBySlugMemberPriceFailureIsSwallowed(): void
    {
        [$productId, $slug] = $this->seedProduct('Simple Goods');
        $this->seedVariant($productId);
        Database::connection()->exec('DROP TABLE member_prices');

        $detail = $this->repo->findBySlug($slug);
        self::assertNotNull($detail);
        self::assertArrayNotHasKey('member_prices', $detail);
    }

    public function testFindBySlugFlashSaleFailureIsSwallowed(): void
    {
        [$productId, $slug] = $this->seedProduct('Simple Goods');
        $this->seedVariant($productId);
        Database::connection()->exec('DROP TABLE flash_sales');

        $detail = $this->repo->findBySlug($slug);
        self::assertNotNull($detail);
        self::assertArrayNotHasKey('flash_sales', $detail);
    }
}
