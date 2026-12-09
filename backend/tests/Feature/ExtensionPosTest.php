<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\Pos\Extension as PosExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/pos: admin-only till — product search by name/SKU/barcode, cash
 * and recorded-card sales creating real core orders with inventory
 * deduction, discount cap, walk-in vs registered customer, idempotent
 * replay, receipts, history + per-operator shift summary, barcode
 * mapping, scope isolation, packaging/QIT and lifecycle.
 */
final class ExtensionPosTest extends TestCase
{
    private const BASE = '/api/ext/siro/pos';

    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(PosExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function token(string $role = 'admin'): string
    {
        $email = 'pos-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'pos operator', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web', string $currency = 'VND'): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => $currency,
            'Idempotency-Key' => 'pos-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enablePos(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new PosExtension())->manifest()));
        $service->enable(PosExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @param array{store?: string, channel?: string, currency?: string, status?: string, stock?: int, price?: int, type?: string} $opts */
    private function seedVariant(string $productId, string $variantId, string $name, string $sku, array $opts = []): void
    {
        Database::table('products')->insert([
            'id' => $productId,
            'name' => $name,
            'slug' => strtolower(str_replace(' ', '-', $name)) . '-' . $productId,
            'status' => $opts['status'] ?? 'active',
            'store_id' => $opts['store'] ?? 'default',
            'channel_id' => $opts['channel'] ?? 'web',
            'locale' => 'en',
            'currency' => $opts['currency'] ?? 'VND',
            'type' => $opts['type'] ?? 'simple',
        ]);
        Database::table('product_variants')->insert([
            'id' => $variantId,
            'product_id' => $productId,
            'sku' => $sku,
            'price_minor' => $opts['price'] ?? 100000,
        ]);
        Database::table('inventory_items')->insert([
            'id' => 'inv-' . $variantId,
            'variant_id' => $variantId,
            'source_id' => 'default',
            'on_hand' => $opts['stock'] ?? 10,
            'reserved' => 0,
        ]);
    }

    private function seedCustomer(string $id, string $email, string $name = 'Lan Test'): void
    {
        Database::table('customers')->insert([
            'id' => $id,
            'email' => $email,
            'name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function stockOf(string $variantId): int
    {
        $rows = Database::select(
            'SELECT on_hand, reserved FROM inventory_items WHERE variant_id = ? AND source_id = ?',
            [$variantId, 'default']
        );
        self::assertNotSame([], $rows);
        return (int) $rows[0]['on_hand'];
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function saleBody(array $overrides = []): array
    {
        return array_merge([
            'items' => [['variant_id' => 'var-1', 'qty' => 2]],
            'discount_percent' => 10,
            'customer_id' => null,
            'payment_method' => 'cash',
            'tendered_minor' => 200000,
        ], $overrides);
    }

    /** Complete one sale through the endpoint and return the receipt. @param array<string, mixed> $overrides @return array<string, mixed> */
    private function sell(string $admin, array $overrides = [], ?string $idempotencyKey = null): array
    {
        $headers = $this->headers($admin);
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $response = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody($overrides), $headers);
        self::assertSame(201, $response['status'], (string) json_encode($response['json']));
        self::assertIsArray($response['json']);
        self::assertIsArray($response['json']['data']);
        return $response['json']['data'];
    }

    public function testManifestAndMigrationDeclareScopedPos(): void
    {
        self::assertContains(PosExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new PosExtension())->manifest();
        self::assertSame('siro/pos', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['pos:read', 'pos:manage'], $manifest['capabilities']);
        self::assertSame(['pos:manage'], $manifest['permissions']);
        self::assertSame(['migrations/20261206210001_create_ext_pos.php'], $manifest['migrations']);
        self::assertSame(
            ['admin/transactions', 'admin/summary', 'admin/barcodes', 'admin/settings'],
            array_column($manifest['admin']['panels'], 'endpoint')
        );

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/Pos/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/pos', $package['id'] ?? null);
        self::assertSame($manifest['migrations'], $package['migrations'] ?? null);
        self::assertSame($manifest['permissions'], $package['permissions'] ?? null);

        $this->enablePos();
        foreach (['ext_pos_settings', 'ext_pos_transactions', 'ext_pos_barcodes'] as $table) {
            $statement = Database::connection()->query(
                "SELECT store_id, channel_id FROM {$table} LIMIT 0"
            );
            self::assertNotFalse($statement, $table);
            self::assertSame(2, $statement->columnCount(), $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePos();
        $noAuth = $this->call('GET', self::BASE . '/admin/products', [], $this->headers());
        self::assertSame(401, $noAuth['status']);
        $viewer = $this->token('viewer');
        $denied = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($viewer));
        self::assertSame(403, $denied['status']);
        $deniedSale = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody(), $this->headers($viewer));
        self::assertSame(403, $deniedSale['status']);

        $admin = $this->token('admin');
        $ok = $this->call('GET', self::BASE . '/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertIsArray($ok['json']);
        self::assertTrue($ok['json']['data']['enabled']);
        self::assertSame(100, $ok['json']['data']['max_discount_percent']);
        self::assertSame('VND', $ok['json']['data']['currency']);
    }

    public function testSearchByNameSkuAndBarcodeWithScopeIsolation(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 7]);
        $this->seedVariant('prod-2', 'var-2', 'Red Hat', 'HAT-RED', ['price' => 50000]);
        $this->seedVariant('prod-3', 'var-3', 'Blue Shirt Outlet', 'SHIRT-OUT', ['store' => 'store-b']);
        $this->seedVariant('prod-4', 'var-4', 'Draft Scarf', 'SCARF-1', ['status' => 'draft']);
        $admin = $this->token('admin');

        $byName = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($admin), ['q' => 'shirt']);
        self::assertSame(200, $byName['status'], (string) json_encode($byName['json']));
        self::assertIsArray($byName['json']);
        $items = $byName['json']['data']['items'];
        self::assertCount(1, $items, 'other-store and draft products stay hidden');
        self::assertSame('var-1', $items[0]['variant_id']);
        self::assertSame(100000, $items[0]['price_minor']);
        self::assertSame(7, $items[0]['available']);
        self::assertSame('VND', $items[0]['currency']);

        $bySku = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($admin), ['q' => 'HAT-RED']);
        self::assertIsArray($bySku['json']);
        self::assertSame('var-2', $bySku['json']['data']['items'][0]['variant_id']);

        // Barcode mapping, then scanner-style exact lookup.
        $saved = $this->call('PUT', self::BASE . '/admin/barcodes', [
            'variant_id' => 'var-2', 'barcode' => '8935001234567',
        ], $this->headers($admin));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        $byBarcode = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($admin), ['q' => '8935001234567']);
        self::assertIsArray($byBarcode['json']);
        self::assertCount(1, $byBarcode['json']['data']['items']);
        self::assertSame('var-2', $byBarcode['json']['data']['items'][0]['variant_id']);
        self::assertSame('8935001234567', $byBarcode['json']['data']['items'][0]['barcode']);

        // Moving the barcode to another variant re-points the scan.
        $moved = $this->call('PUT', self::BASE . '/admin/barcodes', [
            'variant_id' => 'var-1', 'barcode' => '8935001234567',
        ], $this->headers($admin));
        self::assertSame(200, $moved['status']);
        $afterMove = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($admin), ['q' => '8935001234567']);
        self::assertIsArray($afterMove['json']);
        self::assertSame('var-1', $afterMove['json']['data']['items'][0]['variant_id']);

        // Unknown variant cannot take a barcode.
        $bad = $this->call('PUT', self::BASE . '/admin/barcodes', [
            'variant_id' => 'var-nope', 'barcode' => '111',
        ], $this->headers($admin));
        self::assertSame(422, $bad['status']);
    }

    public function testCashSaleWalkInCreatesPaidOrderAndDeductsStock(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 10, 'price' => 100000]);
        $admin = $this->token('admin');

        $receipt = $this->sell($admin);
        // 2 x 100000 = 200000 subtotal, 10% discount, tendered 200000.
        self::assertSame(200000, $receipt['subtotal_minor']);
        self::assertSame(20000, $receipt['discount_minor']);
        self::assertSame(180000, $receipt['grand_total_minor']);
        self::assertSame(200000, $receipt['tendered_minor']);
        self::assertSame(20000, $receipt['change_minor']);
        self::assertSame('cash', $receipt['payment_method']);
        self::assertSame('Walk-in customer', $receipt['customer_label']);
        self::assertNull($receipt['customer_id']);
        self::assertSame('VND', $receipt['currency']);
        self::assertCount(1, $receipt['lines']);
        self::assertSame('SHIRT-BLU-M', $receipt['lines'][0]['sku']);
        self::assertSame(200000, $receipt['lines'][0]['line_total_minor']);

        // Real core order: paid, scoped, totals match the till.
        $orders = Database::select('SELECT * FROM orders WHERE id = ?', [$receipt['order_id']]);
        self::assertCount(1, $orders);
        self::assertSame('paid', $orders[0]['state']);
        self::assertSame($receipt['order_number'], $orders[0]['number']);
        self::assertSame(180000, (int) $orders[0]['grand_total_minor']);
        self::assertSame(20000, (int) $orders[0]['discount_minor']);
        self::assertSame(0, (int) $orders[0]['shipping_minor']);
        self::assertSame(0, (int) $orders[0]['tax_minor']);
        self::assertSame('default', $orders[0]['store_id']);
        self::assertSame('web', $orders[0]['channel_id']);

        $payments = Database::select('SELECT * FROM payments WHERE order_id = ?', [$receipt['order_id']]);
        self::assertCount(1, $payments);
        self::assertSame('pos_cash', $payments[0]['provider']);
        self::assertSame('captured', $payments[0]['state']);
        self::assertSame(180000, (int) $payments[0]['amount_minor']);

        // Stock deducted through core inventory (reserve + commit).
        self::assertSame(8, $this->stockOf('var-1'));
        $reservations = Database::select(
            'SELECT state, order_id FROM reservations WHERE variant_id = ?',
            ['var-1']
        );
        self::assertCount(1, $reservations);
        self::assertSame('committed', $reservations[0]['state']);
        self::assertSame($receipt['order_id'], $reservations[0]['order_id']);

        // Receipt reprint + history + summary see the sale.
        $reprint = $this->call('GET', self::BASE . '/admin/transactions/' . $receipt['id'], [], $this->headers($admin));
        self::assertSame(200, $reprint['status']);
        self::assertIsArray($reprint['json']);
        self::assertSame($receipt['order_number'], $reprint['json']['data']['order_number']);

        $history = $this->call('GET', self::BASE . '/admin/transactions', [], $this->headers($admin));
        self::assertSame(200, $history['status']);
        self::assertIsArray($history['json']);
        self::assertCount(1, $history['json']['data']['items']);
        self::assertCount(1, $history['json']['data']['table']['rows']);

        $summary = $this->call('GET', self::BASE . '/admin/summary', [], $this->headers($admin));
        self::assertSame(200, $summary['status'], (string) json_encode($summary['json']));
        self::assertIsArray($summary['json']);
        self::assertSame(1, $summary['json']['data']['count']);
        self::assertSame(180000, $summary['json']['data']['grand_total_minor']);
        self::assertSame(180000, $summary['json']['data']['by_payment_method']['cash']['grand_total_minor']);
        self::assertSame(0, $summary['json']['data']['by_payment_method']['card']['grand_total_minor']);
        self::assertCount(1, $summary['json']['data']['by_operator']);
        self::assertSame(180000, $summary['json']['data']['by_operator'][0]['cash_total_minor']);
    }

    public function testCardSaleWithCustomerRecordsTenderOnly(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 5, 'price' => 100000]);
        $this->seedCustomer('cust-1', 'lan@example.com');
        $admin = $this->token('admin');

        $customers = $this->call('GET', self::BASE . '/admin/customers', [], $this->headers($admin), ['q' => 'lan']);
        self::assertSame(200, $customers['status']);
        self::assertIsArray($customers['json']);
        self::assertSame('cust-1', $customers['json']['data']['items'][0]['id']);

        $receipt = $this->sell($admin, [
            'items' => [['variant_id' => 'var-1', 'qty' => 1]],
            'discount_percent' => 0,
            'customer_id' => 'cust-1',
            'payment_method' => 'card',
            'tendered_minor' => null,
        ]);
        self::assertSame('card', $receipt['payment_method']);
        self::assertSame('cust-1', $receipt['customer_id']);
        self::assertSame('Lan Test', $receipt['customer_label']);
        self::assertNull($receipt['tendered_minor']);
        self::assertSame(0, $receipt['change_minor']);
        self::assertSame(100000, $receipt['grand_total_minor']);

        $orders = Database::select('SELECT customer_id, state FROM orders WHERE id = ?', [$receipt['order_id']]);
        self::assertSame('cust-1', $orders[0]['customer_id']);
        self::assertSame('paid', $orders[0]['state']);
        $payments = Database::select('SELECT provider, state FROM payments WHERE order_id = ?', [$receipt['order_id']]);
        self::assertSame('pos_card', $payments[0]['provider']);
        self::assertSame('captured', $payments[0]['state']);
        self::assertSame(4, $this->stockOf('var-1'));
    }

    public function testInsufficientStockFailsWholeSaleWithoutOrder(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 1]);
        $this->seedVariant('prod-2', 'var-2', 'Red Hat', 'HAT-RED', ['stock' => 10, 'price' => 50000]);
        $admin = $this->token('admin');

        $response = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody([
            'items' => [
                ['variant_id' => 'var-2', 'qty' => 1],
                ['variant_id' => 'var-1', 'qty' => 2],
            ],
            'discount_percent' => 0,
            'tendered_minor' => 999999,
        ]), $this->headers($admin));
        self::assertSame(409, $response['status'], (string) json_encode($response['json']));
        self::assertSame([], Database::select('SELECT id FROM orders', []));
        self::assertSame([], Database::select('SELECT id FROM ext_pos_transactions', []));
        // The first line's reservation was rolled back too.
        self::assertSame(10, $this->stockOf('var-2'));
        self::assertSame(1, $this->stockOf('var-1'));
        $held = Database::select("SELECT id FROM reservations WHERE state = 'held'", []);
        self::assertSame([], $held);
    }

    public function testIdempotentReplayAndConflict(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 10]);
        $admin = $this->token('admin');

        $first = $this->sell($admin, [], 'pos-replay-key-1');
        $replay = $this->sell($admin, [], 'pos-replay-key-1');
        self::assertSame($first['id'], $replay['id']);
        self::assertSame($first['order_id'], $replay['order_id']);
        self::assertSame(8, $this->stockOf('var-1'), 'replay must not deduct twice');
        self::assertCount(1, Database::select('SELECT id FROM orders', []));

        $conflict = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody([
            'items' => [['variant_id' => 'var-1', 'qty' => 1]],
        ]), array_merge($this->headers($admin), ['Idempotency-Key' => 'pos-replay-key-1']));
        self::assertSame(422, $conflict['status']);
        self::assertSame(8, $this->stockOf('var-1'));
    }

    public function testSaleValidationRejectsBadInput(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 10]);
        $admin = $this->token('admin');

        $cases = [
            'empty items' => ['items' => []],
            'zero qty' => ['items' => [['variant_id' => 'var-1', 'qty' => 0]]],
            'huge qty' => ['items' => [['variant_id' => 'var-1', 'qty' => 1000]]],
            'unknown variant' => ['items' => [['variant_id' => 'var-nope', 'qty' => 1]]],
            'discount over 100' => ['discount_percent' => 101],
            'negative discount' => ['discount_percent' => -1],
            'bad payment' => ['payment_method' => 'bitcoin'],
            'tendered too low' => ['tendered_minor' => 1000],
            'unknown customer' => ['customer_id' => 'cust-nope'],
        ];
        foreach ($cases as $label => $override) {
            $response = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody($override), $this->headers($admin));
            self::assertSame(422, $response['status'], $label . ': ' . (string) json_encode($response['json']));
        }
        self::assertSame([], Database::select('SELECT id FROM orders', []));
        self::assertSame(10, $this->stockOf('var-1'));

        // Mutation without an Idempotency-Key is rejected by the loader.
        $headers = $this->headers($admin);
        unset($headers['Idempotency-Key']);
        $noKey = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody(), $headers);
        self::assertSame(422, $noKey['status']);
    }

    public function testSettingsCapDiscountAndDisableTill(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 10]);
        $admin = $this->token('admin');

        $saved = $this->call('PUT', self::BASE . '/admin/settings', [
            'max_discount_percent' => 5,
            'receipt_header' => 'Siro Store',
            'receipt_footer' => 'Thank you!',
        ], $this->headers($admin));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertIsArray($saved['json']);
        self::assertSame(5, $saved['json']['data']['max_discount_percent']);
        self::assertSame('Siro Store', $saved['json']['data']['receipt_header']);

        $overCap = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody([
            'discount_percent' => 10,
        ]), $this->headers($admin));
        self::assertSame(422, $overCap['status']);

        $receipt = $this->sell($admin, ['discount_percent' => 5, 'tendered_minor' => 200000]);
        self::assertSame(10000, $receipt['discount_minor']);
        self::assertSame('Siro Store', $receipt['receipt_header']);
        self::assertSame('Thank you!', $receipt['receipt_footer']);

        $badCap = $this->call('PUT', self::BASE . '/admin/settings', [
            'max_discount_percent' => 101,
        ], $this->headers($admin));
        self::assertSame(422, $badCap['status']);

        $disabled = $this->call('PUT', self::BASE . '/admin/settings', ['enabled' => false], $this->headers($admin));
        self::assertSame(200, $disabled['status']);
        $blocked = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody([
            'discount_percent' => 0,
        ]), $this->headers($admin));
        self::assertSame(409, $blocked['status']);
    }

    public function testSummaryByOperatorAndScopeIsolation(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 20, 'price' => 100000]);
        $adminA = $this->token('admin');
        $adminB = $this->token('admin');

        $this->sell($adminA, ['items' => [['variant_id' => 'var-1', 'qty' => 1]], 'discount_percent' => 0, 'tendered_minor' => 100000]);
        $this->sell($adminB, [
            'items' => [['variant_id' => 'var-1', 'qty' => 1]],
            'discount_percent' => 0,
            'payment_method' => 'card',
            'tendered_minor' => null,
        ]);

        $summary = $this->call('GET', self::BASE . '/admin/summary', [], $this->headers($adminA));
        self::assertSame(200, $summary['status']);
        self::assertIsArray($summary['json']);
        self::assertSame(2, $summary['json']['data']['count']);
        self::assertSame(200000, $summary['json']['data']['grand_total_minor']);
        self::assertCount(2, $summary['json']['data']['by_operator']);
        $cashByOperator = array_column($summary['json']['data']['by_operator'], 'cash_total_minor');
        sort($cashByOperator);
        self::assertSame([0, 100000], $cashByOperator);

        // Yesterday has no sales; another store sees nothing.
        $yesterday = $this->call('GET', self::BASE . '/admin/summary', [], $this->headers($adminA), [
            'date' => date('Y-m-d', time() - 86400),
        ]);
        self::assertIsArray($yesterday['json']);
        self::assertSame(0, $yesterday['json']['data']['count']);

        $otherStore = $this->call('GET', self::BASE . '/admin/transactions', [], $this->headers($adminA, 'store-b'));
        self::assertIsArray($otherStore['json']);
        self::assertSame([], $otherStore['json']['data']['items']);

        $badDate = $this->call('GET', self::BASE . '/admin/summary', [], $this->headers($adminA), ['date' => '06-12-2026']);
        self::assertSame(422, $badDate['status']);
    }

    /**
     * Audit regressions: LIKE wildcards in search are literal (and the
     * ESCAPE clause is MySQL-safe), non-physical product types are not
     * sellable at the till, client-sent prices are ignored, money
     * overflow is a clean 422, card tendered does not break replay, and
     * a replay still returns the receipt after the till is disabled.
     */
    public function testAuditRegressions(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', '100% Cotton_Shirt ~Sale', 'TEE-100', ['stock' => 10, 'price' => 99999]);
        $this->seedVariant('prod-2', 'var-2', '1000 CottonXShirt Sale', 'TEE-1000', ['stock' => 10]);
        $this->seedVariant('prod-3', 'var-3', 'Spa Booking', 'SPA-1', ['type' => 'booking']);
        $this->seedVariant('prod-4', 'var-4', 'Configurable Coat', 'COAT-1', ['type' => 'configurable', 'stock' => 3]);
        $admin = $this->token('admin');

        // %, _ and ~ in the query match literally, not as wildcards.
        $literal = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($admin), ['q' => '100% Cotton_Shirt ~Sale']);
        self::assertSame(200, $literal['status'], (string) json_encode($literal['json']));
        self::assertIsArray($literal['json']);
        self::assertCount(1, $literal['json']['data']['items']);
        self::assertSame('var-1', $literal['json']['data']['items'][0]['variant_id']);

        // Booking-type products never appear at the till and cannot sell.
        $bookingSearch = $this->call('GET', self::BASE . '/admin/products', [], $this->headers($admin), ['q' => 'Spa']);
        self::assertIsArray($bookingSearch['json']);
        self::assertSame([], $bookingSearch['json']['data']['items']);
        $bookingSale = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody([
            'items' => [['variant_id' => 'var-3', 'qty' => 1]],
            'discount_percent' => 0,
        ]), $this->headers($admin));
        self::assertSame(422, $bookingSale['status']);

        // Client-sent price fields are ignored; server price + half-up
        // discount rounding win (10% of 99999 = 10000).
        $receipt = $this->sell($admin, [
            'items' => [['variant_id' => 'var-1', 'qty' => 1, 'unit_price_minor' => 1, 'price_minor' => 1]],
            'discount_percent' => 10,
            'tendered_minor' => 100000,
        ], 'pos-audit-key-1');
        self::assertSame(99999, $receipt['subtotal_minor']);
        self::assertSame(10000, $receipt['discount_minor']);
        self::assertSame(89999, $receipt['grand_total_minor']);
        self::assertSame(10001, $receipt['change_minor']);

        // Configurable products sell and snapshot their real type.
        $coat = $this->sell($admin, [
            'items' => [['variant_id' => 'var-4', 'qty' => 1]],
            'discount_percent' => 0,
            'tendered_minor' => 100000,
        ]);
        $coatLines = Database::select('SELECT product_type FROM order_lines WHERE order_id = ?', [$coat['order_id']]);
        self::assertSame('configurable', $coatLines[0]['product_type']);

        // Tendered beyond signed-INT storage is a 422, not a rollback 500.
        $overflow = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody([
            'tendered_minor' => 3000000000,
        ]), $this->headers($admin));
        self::assertSame(422, $overflow['status']);

        // Card replay: tendered sent on the replay still matches.
        $card = $this->sell($admin, [
            'items' => [['variant_id' => 'var-1', 'qty' => 1]],
            'discount_percent' => 0,
            'payment_method' => 'card',
            'tendered_minor' => null,
        ], 'pos-audit-card-1');
        $cardReplay = $this->sell($admin, [
            'items' => [['variant_id' => 'var-1', 'qty' => 1]],
            'discount_percent' => 0,
            'payment_method' => 'card',
            'tendered_minor' => 99999,
        ], 'pos-audit-card-1');
        self::assertSame($card['id'], $cardReplay['id']);

        // Replay after disabling the till returns the original receipt;
        // a genuinely new sale is still blocked.
        $disabled = $this->call('PUT', self::BASE . '/admin/settings', ['enabled' => false], $this->headers($admin));
        self::assertSame(200, $disabled['status']);
        $replay = $this->sell($admin, [
            'items' => [['variant_id' => 'var-1', 'qty' => 1]],
            'discount_percent' => 10,
            'tendered_minor' => 100000,
        ], 'pos-audit-key-1');
        self::assertSame($receipt['id'], $replay['id']);
        $blocked = $this->call('POST', self::BASE . '/admin/sales', $this->saleBody(), $this->headers($admin));
        self::assertSame(409, $blocked['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/Pos';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pos-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enablePos();
        $this->seedVariant('prod-1', 'var-1', 'Blue Shirt', 'SHIRT-BLU-M', ['stock' => 10]);
        $admin = $this->token('admin');
        $receipt = $this->sell($admin);

        $lifecycle = $this->service();
        $lifecycle->disable(PosExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', self::BASE . '/admin/transactions', [], $this->headers($admin));
        self::assertSame(404, $gone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(PosExtension::id(), true);
        foreach (['ext_pos_settings', 'ext_pos_transactions', 'ext_pos_barcodes'] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
        // The core order created by the till survives uninstall.
        $orders = Database::select('SELECT id FROM orders WHERE id = ?', [$receipt['order_id']]);
        self::assertCount(1, $orders);
    }
}
