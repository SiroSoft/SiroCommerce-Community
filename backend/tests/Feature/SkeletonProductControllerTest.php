<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\SkeletonProductController;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

final class SkeletonProductControllerTest extends TestCase
{
    private SkeletonProductController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->controller = Container::getInstance()->make(SkeletonProductController::class);
    }

    /** @return array{0:string,1:string} [productId, variantId] */
    private function seedProduct(string $slug, int $priceMinor = 50000): array
    {
        $id = Ids::new();
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Widget', 'slug' => $slug,
            'status' => 'active', 'type' => 'simple',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $id, 'sku' => 'SKU-' . $variantId, 'price_minor' => $priceMinor,
        ]);
        return [$id, $variantId];
    }

    private function seedPlan(string $id = 'plan-1'): void
    {
        Database::table('subscription_plans')->insert([
            'id' => $id, 'name' => 'Monthly', 'amount_minor' => 10000, 'currency' => 'VND',
            'interval' => 'month', 'interval_count' => 1, 'state' => 'active',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $body */
    private function updateRequest(array $body, string $id): Request
    {
        $request = new Request('PUT', '/admin/products/' . $id, [], [], $body);
        $request->setParams(['id' => $id]);
        return $request;
    }

    public function testUpdateWithStringIdResolves(): void
    {
        [$id] = $this->seedProduct('widget-str');
        $response = $this->controller->update($this->updateRequest(['name' => 'Widget Renamed'], $id));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        // The rename persists in the database…
        self::assertSame('Widget Renamed', Database::select('SELECT name FROM products WHERE id = ?', [$id])[0]['name']);
        // …but the response still shows the old name: update() re-reads
        // via Product::find(), which returns the identity-map-cached row
        // from before the update (stale-response quirk, see findings).
        self::assertSame('Widget', $response->payload()['data']['name']);
    }

    public function testUpdateLoweringPriceRunsPriceDropCheck(): void
    {
        [$id, $variantId] = $this->seedProduct('widget-drop', 50000);
        // price is major units: 100 -> 10000 minor < 50000, a strict drop.
        $response = $this->controller->update($this->updateRequest(['price' => 100], $id));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame(100.0, (float) $response->payload()['data']['price']);
        self::assertSame(10000, (int) Database::select('SELECT price_minor FROM product_variants WHERE id = ?', [$variantId])[0]['price_minor']);
    }

    public function testUpdateWithSubscriptionPlanIds(): void
    {
        [$id] = $this->seedProduct('widget-plan');
        $this->seedPlan('plan-1');
        $response = $this->controller->update($this->updateRequest(['subscription_plan_ids' => ['plan-1']], $id));
        self::assertSame(200, $response->statusCode(), (string) json_encode($response->payload()));
        self::assertSame(['plan-1'], $response->payload()['data']['subscription_plan_ids']);
    }

    public function testUpdateWithNonArraySubscriptionPlanIdsIs422(): void
    {
        [$id] = $this->seedProduct('widget-plan-bad');
        $response = $this->controller->update($this->updateRequest(['subscription_plan_ids' => 'not-array'], $id));
        self::assertSame(422, $response->statusCode());
        self::assertSame('subscription_plan_ids must be an array', $response->payload()['message']);
    }

    public function testUpdateWithUnknownPlanIs422(): void
    {
        [$id] = $this->seedProduct('widget-plan-unknown');
        $response = $this->controller->update($this->updateRequest(['subscription_plan_ids' => ['no-such-plan']], $id));
        self::assertSame(422, $response->statusCode());
        self::assertSame('Subscription plan is unknown or disabled', $response->payload()['message']);
    }

    public function testUpdateWithNonStringPlanIdIs422(): void
    {
        [$id] = $this->seedProduct('widget-plan-int');
        $response = $this->controller->update($this->updateRequest(['subscription_plan_ids' => [123]], $id));
        self::assertSame(422, $response->statusCode());
        self::assertSame('subscription_plan_ids must be a list of plan ids', $response->payload()['message']);
    }
}
