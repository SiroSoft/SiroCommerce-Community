<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\HeadlessGraphQlController;
use App\Modules\Headless\Application\HeadlessQueryService;
use App\Modules\Headless\Contracts\HeadlessSchemaReader;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Tests\TestCase;

/** HeadlessGraphQlController — schema, validation precedence, persisted queries, error mapping. */
final class HeadlessGraphQlControllerTest extends TestCase
{
    private HeadlessGraphQlController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $schema = new class implements HeadlessSchemaReader {
            /** @return array<string, mixed> */
            public function definition(): array { return ['types' => ['Query' => ['product' => 'Product']]]; }
            /** @return array{max_query_bytes: int, max_depth: int, max_complexity: int, read_only: bool} */
            public function limits(): array { return ['max_query_bytes' => 20000, 'max_depth' => 8, 'max_complexity' => 80, 'read_only' => true]; }
        };
        $this->controller = new HeadlessGraphQlController(
            Container::getInstance()->make(HeadlessQueryService::class),
            $schema,
        );
        \Siro\Core\Cache::forget('catalog:active:global:1:20:' . md5((string) json_encode([])));
    }

    /** @param array<string, mixed> $body */
    private function req(array $body, array $headers = []): Request
    {
        $headers = array_merge(['X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'], $headers);

        return new Request('POST', '/graphql', [], $headers, $body);
    }

    private function seedProduct(string $slug = 'widget'): void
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
        if (Database::select('SELECT id FROM inventory_sources WHERE source_id = ?', ['default']) === []) {
            Database::table('inventory_sources')->insert([
                'id' => Ids::new(), 'source_id' => 'default', 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'source_id' => 'default', 'on_hand' => 10, 'reserved' => 0, 'low_threshold' => 0,
        ]);
    }

    public function testSchemaReturnsDefinitionAndLimits(): void
    {
        $response = $this->controller->schema(new Request('GET', '/graphql/schema', [], [], []));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame(['types' => ['Query' => ['product' => 'Product']]], $data['schema']);
        self::assertSame(20000, $data['limits']['max_query_bytes']);
        self::assertSame('public, max-age=60', $response->getHeader('Cache-Control'));
    }

    public function testExecuteHappyPath(): void
    {
        $this->seedProduct();
        $response = $this->controller->execute($this->req(['query' => '{ product(slug: "widget") { id name slug } }']));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame('Widget', $data['product']['name']);
        self::assertSame('private, no-store', $response->getHeader('Cache-Control'));
        self::assertNotSame('', (string) $response->getHeader('X-Commerce-Scope'));
    }

    public function testMissingQueryFieldIsInvalidRequest(): void
    {
        $response = $this->controller->execute($this->req(['notquery' => '{ product { id } }']));
        self::assertSame(400, $response->statusCode());
        self::assertSame('INVALID_REQUEST', $response->payload()['errors'][0]['code']);
    }

    public function testMutationIsRejectedReadOnly(): void
    {
        $response = $this->controller->execute($this->req(['query' => 'mutation { placeOrder { id } }']));
        self::assertSame(400, $response->statusCode());
        self::assertSame('READ_ONLY', $response->payload()['errors'][0]['code']);
    }

    public function testNonArrayVariablesAreInvalid(): void
    {
        $response = $this->controller->execute($this->req(['query' => '{ product(slug: "widget") { id } }', 'variables' => 'nope']));
        self::assertSame(400, $response->statusCode());
        self::assertSame('INVALID_REQUEST', $response->payload()['errors'][0]['code']);
    }

    public function testNonArrayExtensionsAreInvalid(): void
    {
        $response = $this->controller->execute($this->req(['query' => '{ product(slug: "widget") { id } }', 'extensions' => 'nope']));
        self::assertSame(400, $response->statusCode());
        self::assertSame('INVALID_REQUEST', $response->payload()['errors'][0]['code']);
    }

    public function testPersistedQueryWithWrongHashIsRejected(): void
    {
        $source = '{ product(slug: "widget") { id } }';
        $response = $this->controller->execute($this->req([
            'query' => $source,
            'extensions' => ['persistedQuery' => ['sha256Hash' => str_repeat('0', 64), 'version' => 1]],
        ]));
        self::assertSame(400, $response->statusCode());
        self::assertSame('VALIDATION_ERROR', $response->payload()['errors'][0]['code']);
    }

    public function testPersistedQueryWithNonArrayValueIsRejected(): void
    {
        $response = $this->controller->execute($this->req([
            'query' => '{ product(slug: "widget") { id } }',
            'extensions' => ['persistedQuery' => 'not-an-object'],
        ]));
        self::assertSame(400, $response->statusCode());
        self::assertSame('VALIDATION_ERROR', $response->payload()['errors'][0]['code']);
    }

    public function testPersistedQueryWithCorrectHashExecutes(): void
    {
        $this->seedProduct();
        $source = '{ product(slug: "widget") { id name } }';
        $response = $this->controller->execute($this->req([
            'query' => $source,
            'extensions' => ['persistedQuery' => ['sha256Hash' => hash('sha256', $source), 'version' => 1]],
        ]));
        self::assertSame(200, $response->statusCode());
        self::assertSame('Widget', $response->payload()['data']['product']['name']);
    }

    public function testTooManyVariablesIsRequestLimit(): void
    {
        $variables = [];
        for ($i = 0; $i < 21; $i++) {
            $variables['v' . $i] = 'x';
        }
        $response = $this->controller->execute($this->req(['query' => '{ product(slug: "widget") { id } }', 'variables' => $variables]));
        self::assertSame(413, $response->statusCode());
        self::assertSame('REQUEST_LIMIT', $response->payload()['errors'][0]['code']);
    }

    public function testOversizedQueryIsQueryTooLarge(): void
    {
        $source = '{ product(slug: "widget") { id } }' . str_repeat(' ', 20001);
        $response = $this->controller->execute($this->req(['query' => $source]));
        self::assertSame(413, $response->statusCode());
        self::assertSame('QUERY_TOO_LARGE', $response->payload()['errors'][0]['code']);
    }

    public function testUnknownOrderIsForbidden(): void
    {
        $response = $this->controller->execute($this->req(['query' => '{ order(id: "ord-nope") { id } }']));
        self::assertSame(403, $response->statusCode());
        self::assertSame('FORBIDDEN', $response->payload()['errors'][0]['code']);
    }

    public function testMissingScopeIsScopeError(): void
    {
        $request = new Request('POST', '/graphql', [], [], ['query' => '{ product(slug: "widget") { id } }']);
        $response = $this->controller->execute($request);
        self::assertSame(400, $response->statusCode());
        self::assertSame('SCOPE_ERROR', $response->payload()['errors'][0]['code']);
    }

    public function testUnknownFieldIsValidationError(): void
    {
        $response = $this->controller->execute($this->req(['query' => '{ nope { id } }']));
        self::assertSame(400, $response->statusCode());
        self::assertSame('VALIDATION_ERROR', $response->payload()['errors'][0]['code']);
    }
}
