<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\AdminProductController;
use App\Models\SubscriptionPlan;
use App\Modules\Catalog\Application\CatalogAdminService;
use App\Modules\Catalog\Contracts\CatalogAdminPort;
use App\Modules\Inventory\Application\InventoryAdminService;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Repositories\ProductRepository;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/**
 * Lane-A round 21: AdminProductController store() tags normalization and
 * update() subscription-plan arms.
 *
 * VERIFIED UNTESTABLE (see PROGRESS-21.md):
 * - update() null-result 404 (134) and destroy() delete-false 404 (153):
 *   both need the product to vanish between findInScope() and the service
 *   call — race-only in a single-threaded test.
 */
final class AdminProductControllerCoverageTest extends TestCase
{
    private AdminProductController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $container = Container::getInstance();
        $this->controller = new AdminProductController(
            new CatalogAdminService(
                $container->make(CatalogAdminPort::class),
                $container->make(InventoryAdminService::class),
            ),
            new ProductRepository(),
        );
    }

    public function testStoreNormalizesTags(): void
    {
        $response = $this->controller->store($this->request(
            ['name' => 'Widget', 'tags' => ['  Foo ', '', 123, 'foo', 'Foo', null]]
        ));

        self::assertSame(201, $response->statusCode(), json_encode($response->payload()));
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame('["Foo","foo"]', $data['tags_json'] ?? null);
    }

    public function testUpdateRejectsNonArraySubscriptionPlanIds(): void
    {
        [$productId] = $this->seedProduct('widget-1');
        $request = $this->request(['subscription_plan_ids' => 'not-an-array']);
        $request->setParams(['id' => $productId]);

        self::assertSame(422, $this->controller->update($request)->statusCode());
    }

    public function testUpdateSyncsSubscriptionPlans(): void
    {
        [$productId] = $this->seedProduct('widget-2');
        SubscriptionPlan::create([
            'id' => 'plan-monthly', 'name' => 'Monthly', 'amount_minor' => 1000,
            'currency' => 'VND', 'interval' => 'month', 'interval_count' => 1, 'state' => 'active',
        ]);
        $request = $this->request(['subscription_plan_ids' => ['plan-monthly']]);
        $request->setParams(['id' => $productId]);

        $response = $this->controller->update($request);

        self::assertSame(200, $response->statusCode(), json_encode($response->payload()));
        $data = $response->payload()['data'] ?? null;
        self::assertIsArray($data);
        self::assertSame(['plan-monthly'], $data['subscription_plan_ids'] ?? null);
    }

    public function testUpdateRejectsUnknownSubscriptionPlan(): void
    {
        [$productId] = $this->seedProduct('widget-3');
        $request = $this->request(['subscription_plan_ids' => ['plan-nope']]);
        $request->setParams(['id' => $productId]);

        self::assertSame(422, $this->controller->update($request)->statusCode());
    }

    /** @param array<string, mixed> $body */
    private function request(array $body): Request
    {
        return new Request('POST', '/admin/products', [], [
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND',
        ], $body, '127.0.0.1');
    }

    /** @return array{0: string} */
    private function seedProduct(string $slug): array
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Widget', 'slug' => $slug,
            'status' => 'active', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $id, 'sku' => 'SKU-' . $variantId, 'price_minor' => 50000,
        ]);

        return [$id];
    }
}
