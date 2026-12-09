<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\TableRateShipping\Extension as TableRateExtension;
use App\Extensions\Siro\TableRateShipping\TableRateService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/table-rate-shipping: zone x condition-tier price tables.
 *
 * Covers tier boundaries (exact min/max, above top tier), per-unit
 * surcharges, free-over thresholds, zone/country/region matching,
 * disabled zones/rates, currency scope, zero weight, overlap
 * validation, admin authz, CSV import/export idempotency, shopper
 * selection idempotency, and the real quote -> place-order path with
 * SHIPPING_PROVIDER=table (displayed rate == charged rate).
 */
final class ExtensionTableRateShippingTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    /** @var array<string, array{real: string|false, env: mixed}> */
    private array $envSnapshots = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(TableRateExtension::class);
        ExtensionRegistry::reset();
        Container::setInstance(null);
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';

        (new CartRepository())->createVariant([
            'id' => 'table-rate-variant-1',
            'product_id' => 'table-rate-product-1',
            'sku' => 'TABLE-001',
            'price_minor' => 100000,
            'weight_g' => 800,
        ]);
        (new CartRepository())->createVariant([
            'id' => 'table-rate-variant-heavy',
            'product_id' => 'table-rate-product-heavy',
            'sku' => 'TABLE-HEAVY',
            'price_minor' => 600000,
            'weight_g' => 5000,
        ]);
        $inventory = new InventoryRepository();
        foreach (['table-rate-variant-1', 'table-rate-variant-heavy'] as $variantId) {
            $inventory->setOnHand($variantId, 100, 'test', 'default');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envSnapshots as $key => $snapshot) {
            $snapshot['real'] === false ? putenv($key) : putenv($key . '=' . $snapshot['real']);
            if ($snapshot['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $snapshot['env'];
            }
        }
        $this->envSnapshots = [];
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
     * @return array{status: int, json: mixed, raw: string}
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
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'raw' => $output];
    }

    /** @param array<string, string> $values */
    private function env(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->envSnapshots)) {
                $this->envSnapshots[$key] = ['real' => getenv($key), 'env' => $_ENV[$key] ?? null];
            }
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'table-rate-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'table-rate', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'table-rate-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'table-rate-' . bin2hex(random_bytes(6)),
        ];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function enablePlugin(): void
    {
        $service = new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new TableRateExtension())->manifest()));
        $service->enable(TableRateExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /**
     * Standard fixture table:
     *  - Zone "Vietnam" (VN, priority 10): Standard weight tiers
     *    0-1000g = 30000, 1001-3000g = 45000, 3001g+ = 60000
     *    + 5000 per started 1000g above 3000; free over 500000.
     *    Express weight 0g+ = 80000 (priority 20).
     *  - Zone "Ho Chi Minh" (VN + region, priority 5): Local
     *    item_count 1-3 = 15000.
     *  - Zone "Rest of world" (*, priority 90): Intl subtotal
     *    0+ = 250000.
     *
     * @return array<string, string> zone/rate ids by key
     */
    private function seedTable(TableRateService $service): array
    {
        $scope = $this->scope();
        $vn = $service->saveZone($scope, ['name' => 'Vietnam', 'countries' => 'VN', 'regions' => '', 'priority' => 10, 'enabled' => true]);
        $hcm = $service->saveZone($scope, ['name' => 'Ho Chi Minh', 'countries' => 'VN', 'regions' => 'Ho Chi Minh,TP.HCM', 'priority' => 5, 'enabled' => true]);
        $row = $service->saveZone($scope, ['name' => 'Rest of world', 'countries' => '*', 'regions' => '', 'priority' => 90, 'enabled' => true]);
        $ids = ['zone_vn' => (string) $vn['id'], 'zone_hcm' => (string) $hcm['id'], 'zone_row' => (string) $row['id']];

        $tier = static fn (array $overrides): array => $overrides + [
            'zone_id' => $ids['zone_vn'],
            'label' => 'Standard',
            'condition_type' => 'weight',
            'currency' => 'VND',
            'priority' => 10,
            'enabled' => true,
        ];
        $ids['std_1'] = (string) $service->saveRate($scope, $tier(['min_value' => 0, 'max_value' => 1000, 'price_minor' => 30000, 'free_over_minor' => 500000]))['id'];
        $ids['std_2'] = (string) $service->saveRate($scope, $tier(['min_value' => 1001, 'max_value' => 3000, 'price_minor' => 45000, 'free_over_minor' => 500000]))['id'];
        $ids['std_3'] = (string) $service->saveRate($scope, $tier(['min_value' => 3001, 'max_value' => null, 'price_minor' => 60000, 'per_unit_minor' => 5000, 'per_unit_step' => 1000, 'free_over_minor' => 500000]))['id'];
        $ids['express'] = (string) $service->saveRate($scope, $tier(['label' => 'Express', 'min_value' => 0, 'max_value' => null, 'price_minor' => 80000, 'priority' => 20]))['id'];
        $ids['local'] = (string) $service->saveRate($scope, [
            'zone_id' => $ids['zone_hcm'], 'label' => 'Local', 'condition_type' => 'item_count',
            'min_value' => 1, 'max_value' => 3, 'price_minor' => 15000, 'currency' => 'VND',
            'priority' => 10, 'enabled' => true,
        ])['id'];
        $ids['intl'] = (string) $service->saveRate($scope, [
            'zone_id' => $ids['zone_row'], 'label' => 'International', 'condition_type' => 'subtotal',
            'min_value' => 0, 'max_value' => null, 'price_minor' => 250000, 'currency' => 'VND',
            'priority' => 10, 'enabled' => true,
        ])['id'];
        return $ids;
    }

    /** @return array{string, array<string, string>, string} cart id, headers, token */
    private function cartWithLine(string $variantId, int $qty): array
    {
        $cart = $this->call('POST', '/api/carts', []);
        self::assertSame(201, $cart['status']);
        $cartId = (string) $cart['json']['data']['id'];
        $token = (string) $cart['json']['data']['access_token'];
        $headers = ['X-Cart-Token' => $token];
        $line = $this->call('POST', "/api/carts/{$cartId}/lines", ['variant_id' => $variantId, 'qty' => $qty], $headers);
        self::assertSame(201, $line['status'], $line['raw']);
        return [$cartId, $headers, $token];
    }

    // -- lifecycle / manifest -------------------------------------------

    public function testManifestAndTables(): void
    {
        $manifest = (new TableRateExtension())->manifest();
        self::assertSame('siro/table-rate-shipping', $manifest['id']);
        self::assertSame(['table-rate:manage'], $manifest['permissions']);
        $this->enablePlugin();
        foreach (['ext_table_rate_zones', 'ext_table_rate_rates', 'ext_table_rate_selections'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
        self::assertArrayHasKey('table', ExtensionRegistry::shippings());
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/table-rate-shipping/admin/zones', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/table-rate-shipping/admin/rates', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);
        $deniedWrite = $this->call('PUT', '/api/ext/siro/table-rate-shipping/admin/zones', ['name' => 'X'], $this->headers($viewer['access']));
        self::assertSame(403, $deniedWrite['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/table-rate-shipping/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status'], $allowed['raw']);
        self::assertSame(0, $allowed['json']['data']['zones_total']);
        self::assertArrayHasKey('table', $allowed['json']['data']);
    }

    // -- pricing boundaries ----------------------------------------------

    public function testWeightTierBoundariesAndPerUnitSurcharge(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $this->seedTable($service);
        $quote = fn (int $weight, int $subtotal = 100000): array => $service->quote($this->scope(), 'VND', 'VN', 'Ha Noi', $subtotal, $weight, 1);

        // Exact band edges are inclusive.
        self::assertSame(30000, $quote(0)[0]['amount_minor'], 'weight 0 lands in the first tier');
        self::assertSame(30000, $quote(1000)[0]['amount_minor'], 'exact max stays in tier');
        self::assertSame(45000, $quote(1001)[0]['amount_minor'], 'one gram over moves up');
        self::assertSame(45000, $quote(3000)[0]['amount_minor']);
        // Top tier: 60000 + 5000 per started 1000g above 3001.
        self::assertSame(60000, $quote(3001)[0]['amount_minor'], 'at band min, no surcharge yet');
        self::assertSame(65000, $quote(4001)[0]['amount_minor'], 'first started step');
        self::assertSame(70000, $quote(5001)[0]['amount_minor'], 'second started step');
        self::assertSame(70000, $quote(5000)[0]['amount_minor'], 'partial step rounds up');
    }

    public function testFreeOverThresholdBoundary(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $this->seedTable($service);
        $below = $service->quote($this->scope(), 'VND', 'VN', 'Ha Noi', 499999, 800, 1);
        self::assertSame(30000, $below[0]['amount_minor']);
        $at = $service->quote($this->scope(), 'VND', 'VN', 'Ha Noi', 500000, 800, 1);
        self::assertSame(0, $at[0]['amount_minor'], 'at the threshold ships free');
        self::assertTrue($at[0]['free']);
        // Express has no free-over: still charged, still offered.
        $labels = array_column($at, 'label');
        self::assertContains('Express', $labels);
    }

    public function testZoneCountryRegionMatchingAndPriority(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $this->seedTable($service);

        // HCM region zone (priority 5) beats the national zone.
        $hcm = $service->quote($this->scope(), 'VND', 'VN', 'ho chi minh', 100000, 800, 2);
        self::assertSame('Local', $hcm[0]['label']);
        self::assertSame(15000, $hcm[0]['amount_minor']);
        // Item count above the local band: local drops out.
        $hcmMany = $service->quote($this->scope(), 'VND', 'VN', 'Ho Chi Minh', 100000, 800, 4);
        self::assertSame('Standard', $hcmMany[0]['label']);
        // Other region: national zone only.
        $hn = $service->quote($this->scope(), 'VND', 'VN', 'Ha Noi', 100000, 800, 2);
        self::assertSame('Standard', $hn[0]['label']);
        // Unknown country falls to the wildcard zone.
        $us = $service->quote($this->scope(), 'VND', 'US', 'California', 100000, 800, 1);
        self::assertCount(1, $us);
        self::assertSame(250000, $us[0]['amount_minor']);
        // No destination at all: only the wildcard zone can match.
        $none = $service->quote($this->scope(), 'VND', '', '', 100000, 800, 1);
        self::assertCount(1, $none);
        self::assertSame('International', $none[0]['label']);
    }

    public function testDisabledZoneRateAndCurrencyScope(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $ids = $this->seedTable($service);

        // Currency scope: VND table never quotes in USD.
        self::assertSame([], $service->quote($this->scope(), 'USD', 'VN', 'Ha Noi', 100000, 800, 1));

        // Disabled rate drops out; express becomes the VN offer.
        $rate = $service->rates($this->scope(), $ids['zone_vn'])[0];
        $service->saveRate($this->scope(), [
            'id' => $ids['std_1'], 'zone_id' => $ids['zone_vn'], 'label' => 'Standard',
            'condition_type' => 'weight', 'min_value' => 0, 'max_value' => 1000,
            'price_minor' => 30000, 'currency' => 'VND', 'priority' => 10, 'enabled' => false,
        ]);
        unset($rate);
        $quoted = $service->quote($this->scope(), 'VND', 'VN', 'Ha Noi', 100000, 800, 1);
        self::assertSame('Express', $quoted[0]['label']);

        // Disabled zone removes all of its rates.
        $service->saveZone($this->scope(), [
            'id' => $ids['zone_vn'], 'name' => 'Vietnam', 'countries' => 'VN',
            'regions' => '', 'priority' => 10, 'enabled' => false,
        ]);
        $quoted = $service->quote($this->scope(), 'VND', 'VN', 'Ha Noi', 100000, 800, 1);
        self::assertSame('International', $quoted[0]['label'], 'wildcard zone still applies');
    }

    public function testOverlapValidation(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $ids = $this->seedTable($service);

        // Same label/condition/currency overlapping tier is rejected.
        try {
            $service->saveRate($this->scope(), [
                'zone_id' => $ids['zone_vn'], 'label' => 'standard', 'condition_type' => 'weight',
                'min_value' => 500, 'max_value' => 1500, 'price_minor' => 1,
                'currency' => 'VND', 'enabled' => true,
            ]);
            self::fail('overlapping tier must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('overlaps', $exception->getMessage());
        }

        // A disabled overlapping tier is allowed (draft), as is a
        // different label or a different currency.
        $draft = $service->saveRate($this->scope(), [
            'zone_id' => $ids['zone_vn'], 'label' => 'Standard', 'condition_type' => 'weight',
            'min_value' => 500, 'max_value' => 1500, 'price_minor' => 1,
            'currency' => 'VND', 'enabled' => false,
        ]);
        self::assertFalse($draft['enabled']);
        $usd = $service->saveRate($this->scope(), [
            'zone_id' => $ids['zone_vn'], 'label' => 'Standard', 'condition_type' => 'weight',
            'min_value' => 0, 'max_value' => 1000, 'price_minor' => 500,
            'currency' => 'USD', 'enabled' => true,
        ]);
        self::assertSame('USD', $usd['currency']);
        // Enabling the draft now collides and must fail.
        try {
            $service->saveRate($this->scope(), [
                'id' => (string) $draft['id'], 'zone_id' => $ids['zone_vn'], 'label' => 'Standard',
                'condition_type' => 'weight', 'min_value' => 500, 'max_value' => 1500,
                'price_minor' => 1, 'currency' => 'VND', 'enabled' => true,
            ]);
            self::fail('enabling an overlapping tier must be rejected');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        // Invalid bands are rejected too.
        try {
            $service->saveRate($this->scope(), [
                'zone_id' => $ids['zone_vn'], 'label' => 'Bad', 'condition_type' => 'weight',
                'min_value' => 2000, 'max_value' => 1000, 'price_minor' => 1, 'currency' => 'VND',
            ]);
            self::fail('max < min must be rejected');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testSubtotalAndItemCountConditions(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $zone = $service->saveZone($this->scope(), ['name' => 'Only', 'countries' => 'VN', 'priority' => 10]);
        $zoneId = (string) $zone['id'];
        $service->saveRate($this->scope(), [
            'zone_id' => $zoneId, 'label' => 'By subtotal', 'condition_type' => 'subtotal',
            'min_value' => 0, 'max_value' => 199999, 'price_minor' => 20000, 'currency' => 'VND', 'priority' => 10,
        ]);
        $service->saveRate($this->scope(), [
            'zone_id' => $zoneId, 'label' => 'By subtotal', 'condition_type' => 'subtotal',
            'min_value' => 200000, 'max_value' => null, 'price_minor' => 10000, 'currency' => 'VND', 'priority' => 10,
        ]);
        $service->saveRate($this->scope(), [
            'zone_id' => $zoneId, 'label' => 'Per item', 'condition_type' => 'item_count',
            'min_value' => 1, 'max_value' => null, 'price_minor' => 5000,
            'per_unit_minor' => 2000, 'per_unit_step' => 1, 'currency' => 'VND', 'priority' => 20,
        ]);
        $small = $service->quote($this->scope(), 'VND', 'VN', '', 199999, 0, 3);
        self::assertSame(20000, $small[0]['amount_minor']);
        self::assertSame(9000, $small[1]['amount_minor'], '5000 + 2 extra items x 2000');
        $big = $service->quote($this->scope(), 'VND', 'VN', '', 200000, 0, 1);
        self::assertSame(10000, $big[0]['amount_minor'], 'exact subtotal boundary moves tier');
    }

    // -- CSV --------------------------------------------------------------

    public function testCsvExportImportRoundTripIsIdempotent(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $this->seedTable($service);
        $csv = $service->exportCsv($this->scope());
        self::assertStringStartsWith(implode(',', TableRateService::CSV_HEADER), $csv);

        // Re-importing the export updates in place, never duplicates.
        $result = $service->importCsv($this->scope(), $csv);
        self::assertSame(0, $result['created']);
        self::assertSame(6, $result['updated']);
        self::assertSame(0, $result['failed']);
        self::assertCount(6, $service->rates($this->scope()));
        self::assertCount(3, $service->zones($this->scope()));

        // A bad row is reported by line; valid rows still apply.
        $bad = $csv . "Vietnam,VN,,10,1,Broken,weight,not-a-number,,1000,0,0,0,VND,10,1\n";
        $result = $service->importCsv($this->scope(), $bad);
        self::assertSame(1, $result['failed']);
        self::assertSame(8, $result['errors'][0]['line']);

        // Wrong header is refused outright.
        try {
            $service->importCsv($this->scope(), "a,b,c\n1,2,3\n");
            self::fail('bad header must be rejected');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    // -- public contract + selection --------------------------------------

    public function testPublicRatesAndSelectionIdempotency(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $ids = $this->seedTable($service);
        [$cartId, , $token] = $this->cartWithLine('table-rate-variant-1', 2);

        // Bad cart token is refused without leaking rates.
        $denied = $this->call('GET', '/api/ext/siro/table-rate-shipping/public/rates', [], $this->scopeHeaders(), [
            'cart_id' => $cartId, 'cart_token' => 'wrong', 'country' => 'VN', 'region' => 'Ha Noi',
        ]);
        self::assertSame(403, $denied['status']);

        $rates = $this->call('GET', '/api/ext/siro/table-rate-shipping/public/rates', [], $this->scopeHeaders(), [
            'cart_id' => $cartId, 'cart_token' => $token, 'country' => 'VN', 'region' => 'Ha Noi',
        ]);
        self::assertSame(200, $rates['status'], $rates['raw']);
        $data = $rates['json']['data'];
        self::assertSame(200000, $data['subtotal_minor']);
        self::assertSame(1600, $data['weight_g'], '2 x 800g from variant weights');
        self::assertSame(2, $data['item_count']);
        self::assertSame('Standard', $data['rates'][0]['label']);
        self::assertSame(45000, $data['rates'][0]['amount_minor'], '1600g tier');

        // Select Express twice: same selection row, idempotent.
        $select = fn (): array => $this->call('POST', '/api/ext/siro/table-rate-shipping/public/select', [
            'cart_id' => $cartId, 'cart_token' => $token, 'rate_id' => $ids['express'],
            'country' => 'VN', 'region' => 'Ha Noi',
        ], $this->scopeHeaders());
        $first = $select();
        self::assertSame(200, $first['status'], $first['raw']);
        $second = $select();
        self::assertSame(200, $second['status'], $second['raw']);
        self::assertSame(
            $first['json']['data']['selection']['id'],
            $second['json']['data']['selection']['id'],
            'replaying the same pick returns the same selection',
        );
        self::assertSame('Express', $second['json']['data']['rates'][0]['label'], 'selected rate quotes first');
        self::assertTrue($second['json']['data']['rates'][0]['selected']);

        // Selecting a rate that does not apply is a 422, not a silent pick.
        $invalid = $this->call('POST', '/api/ext/siro/table-rate-shipping/public/select', [
            'cart_id' => $cartId, 'cart_token' => $token, 'rate_id' => $ids['local'],
            'country' => 'VN', 'region' => 'Ha Noi',
        ], $this->scopeHeaders());
        self::assertSame(422, $invalid['status']);
    }

    // -- real quote path ----------------------------------------------------

    public function testCheckoutQuoteAndPlaceOrderChargeSelectedTableRate(): void
    {
        $this->enablePlugin();
        $this->env(['SHIPPING_PROVIDER' => 'table']);
        $service = new TableRateService();
        $ids = $this->seedTable($service);

        [$cartId, $cartHeaders, $token] = $this->cartWithLine('table-rate-variant-1', 1);
        // Default (no selection): Standard 800g = 30000.
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders + $this->scopeHeaders(), [
            'destination_country' => 'VN', 'destination_region' => 'Ha Noi',
        ]);
        self::assertSame(200, $quote['status'], $quote['raw']);
        self::assertSame(30000, $quote['json']['data']['shipping_minor']);
        self::assertSame(130000, $quote['json']['data']['total_minor']);

        // Shopper picks Express; the next quote charges Express.
        $service->selectRate($this->scope(), $cartId, $token, $ids['express'], 'VN', 'Ha Noi');
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders + $this->scopeHeaders(), [
            'destination_country' => 'VN', 'destination_region' => 'Ha Noi',
        ]);
        self::assertSame(200, $quote['status'], $quote['raw']);
        self::assertSame(80000, $quote['json']['data']['shipping_minor']);
        self::assertSame(180000, $quote['json']['data']['total_minor']);

        // Place order charges exactly the quoted shipping/total.
        /** @var QuoteService $quotes */
        $quotes = Container::getInstance()->make(QuoteService::class);
        $scope = ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND', 'cart_id' => $cartId];
        $checkoutQuote = $quotes->quote($cartId, null, [
            'scope' => $scope,
            'destination' => ['country' => 'VN', 'region' => 'Ha Noi'],
            'shipping_method' => 'standard',
        ]);
        self::assertSame(80000, $checkoutQuote['shipping_minor']);
        /** @var CheckoutService $checkout */
        $checkout = Container::getInstance()->make(CheckoutService::class);
        $order = $checkout->place($cartId, 'table-rate-place-1', null, null, $scope, 'cod');
        self::assertMatchesRegularExpression('/^SC-[0-9A-F]{10}$/', (string) ($order['number'] ?? ''));
        self::assertSame(80000, $order['shipping_minor']);
        self::assertSame(180000, $order['grand_total_minor']);
    }

    public function testQuoteFailsLoudWhenNoRateApplies(): void
    {
        $this->enablePlugin();
        $this->env(['SHIPPING_PROVIDER' => 'table']);
        $service = new TableRateService();
        // Only a VN zone, no wildcard: a US destination has no rate.
        $zone = $service->saveZone($this->scope(), ['name' => 'Vietnam only', 'countries' => 'VN', 'priority' => 10]);
        $service->saveRate($this->scope(), [
            'zone_id' => (string) $zone['id'], 'label' => 'Standard', 'condition_type' => 'weight',
            'min_value' => 0, 'max_value' => null, 'price_minor' => 30000, 'currency' => 'VND',
        ]);
        [$cartId, $cartHeaders] = $this->cartWithLine('table-rate-variant-1', 1);
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], $cartHeaders + $this->scopeHeaders(), [
            'destination_country' => 'US', 'destination_region' => 'California',
        ]);
        self::assertSame(422, $quote['status'], 'no applicable rate must fail, not charge free shipping');
        self::assertStringContainsString('No shipping rate', (string) ($quote['json']['message'] ?? ''));
    }

    public function testPdpEstimateUsesTableRate(): void
    {
        $this->enablePlugin();
        $this->env([
            'SHIPPING_PROVIDER' => 'table',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
        ]);
        $service = new TableRateService();
        $this->seedTable($service);

        $estimate = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'table-rate-variant-1',
            'destination' => ['country' => 'VN', 'region' => 'Ha Noi', 'postal_code' => '100000'],
        ], $this->scopeHeaders());
        self::assertSame(200, $estimate['status'], $estimate['raw']);
        $data = $estimate['json']['data'];
        self::assertSame('table', $data['provider']);
        self::assertTrue($data['estimated']);
        self::assertSame('estimated', $data['disclaimer']);
        self::assertSame(30000, $data['methods'][0]['amount_minor'], '800g standard tier');
        self::assertSame('Standard', $data['methods'][0]['label']);
    }

    public function testAdminCrudOverHttpAndPreview(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $headers = $this->headers($admin['access']);

        $zone = $this->call('PUT', '/api/ext/siro/table-rate-shipping/admin/zones', [
            'name' => 'Vietnam', 'countries' => 'vn', 'regions' => '', 'priority' => 10, 'enabled' => true,
        ], $headers);
        self::assertSame(200, $zone['status'], $zone['raw']);
        $zoneId = (string) $zone['json']['data']['zone']['id'];
        self::assertSame('VN', $zone['json']['data']['zone']['countries'], 'country codes normalize to upper case');

        $rate = $this->call('PUT', '/api/ext/siro/table-rate-shipping/admin/rates', [
            'zone_id' => $zoneId, 'label' => 'Standard', 'condition_type' => 'weight',
            'min_value' => 0, 'max_value' => 1000, 'price_minor' => 30000, 'currency' => 'VND',
        ], $this->headers($admin['access']));
        self::assertSame(200, $rate['status'], $rate['raw']);

        $preview = $this->call('POST', '/api/ext/siro/table-rate-shipping/admin/preview', [
            'country' => 'VN', 'region' => 'Ha Noi', 'subtotal_minor' => 100000,
            'weight_g' => 800, 'item_count' => 1, 'currency' => 'VND',
        ], $this->headers($admin['access']));
        self::assertSame(200, $preview['status'], $preview['raw']);
        self::assertSame(30000, $preview['json']['data']['rates'][0]['amount_minor']);

        $export = $this->call('GET', '/api/ext/siro/table-rate-shipping/admin/export', [], $this->headers($admin['access']));
        self::assertSame(200, $export['status']);
        self::assertStringContainsString('Vietnam,VN', $export['raw']);

        $delete = $this->call('POST', '/api/ext/siro/table-rate-shipping/admin/zones/delete', [
            'id' => $zoneId,
        ], $this->headers($admin['access']));
        self::assertSame(200, $delete['status'], $delete['raw']);
        self::assertSame(1, $delete['json']['data']['rates_deleted'], 'deleting a zone removes its rates');
    }
    // -- audit fix round --------------------------------------------------

    public function testCatalogMirrorMatchesBackendCatalog(): void
    {
        $backend = json_decode((string) file_get_contents($this->basePath() . '/resources/ecosystem/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
        $mirror = json_decode((string) file_get_contents($this->basePath() . '/../apps/storefront/public/ecosystem/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
        $backendIds = array_column($backend['items'], 'id');
        $mirrorIds = array_column($mirror['items'], 'id');
        sort($backendIds);
        sort($mirrorIds);
        self::assertSame($backendIds, $mirrorIds, 'storefront catalog mirror must list every backend item');
        self::assertContains('siro/table-rate-shipping', $mirrorIds);
    }

    public function testEmptyCountriesRejectedNotSilentlyWorldwide(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        foreach (['', '   ', ',,'] as $countries) {
            try {
                $service->saveZone($this->scope(), ['name' => 'Sneaky world', 'countries' => $countries]);
                self::fail('empty countries must be rejected, not widened to *');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Countries are required', $exception->getMessage());
            }
        }
        self::assertCount(0, $service->zones($this->scope()));
        // Explicit * is still the way to declare a catch-all zone.
        $world = $service->saveZone($this->scope(), ['name' => 'World', 'countries' => '*']);
        self::assertSame('*', $world['countries']);
    }

    public function testCsvBoolSpellingsParseAndInvalidBoolIsRowError(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $header = implode(',', TableRateService::CSV_HEADER);
        $csv = $header . "\n"
            . "Off zone,VN,,10,false,Standard,weight,0,,30000,0,0,0,VND,10,no\n"
            . "On zone,US,,10,yes,Express,weight,0,,80000,0,0,0,VND,10,TRUE\n"
            . "Bad zone,DE,,10,maybe,Standard,weight,0,,1000,0,0,0,VND,10,1\n"
            . "Bad rate,FR,,10,1,Standard,weight,0,,1000,0,0,0,VND,10,perhaps\n";
        $result = $service->importCsv($this->scope(), $csv);
        self::assertSame(2, $result['created']);
        self::assertSame(2, $result['failed']);
        $zones = [];
        foreach ($service->zones($this->scope()) as $zone) {
            $zones[(string) $zone['name']] = $zone;
        }
        self::assertFalse($zones['Off zone']['enabled'], 'zone_enabled=false must import disabled');
        self::assertTrue($zones['On zone']['enabled']);
        self::assertArrayNotHasKey('Bad zone', $zones, 'invalid bool row must not create its zone');
        self::assertArrayNotHasKey('Bad rate', $zones, 'invalid rate bool must not create its zone');
        $rates = $service->rates($this->scope());
        self::assertCount(2, $rates);
        foreach ($rates as $rate) {
            if ($rate['label'] === 'Standard') {
                self::assertFalse($rate['enabled'], 'enabled=no must import disabled');
            } else {
                self::assertTrue($rate['enabled'], 'enabled=TRUE must import enabled');
            }
        }
        // Disabled zone+rate never quote.
        self::assertSame([], $service->quote($this->scope(), 'VND', 'VN', '', 100000, 800, 1));
    }

    public function testCsvBadRateRowDoesNotCreateOrModifyZone(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $header = implode(',', TableRateService::CSV_HEADER);
        // New zone + invalid rate: zone must not be created.
        $result = $service->importCsv($this->scope(), $header . "\n"
            . "Ghost,VN,,10,1,Broken,weight,not-a-number,,1000,0,0,0,VND,10,1\n");
        self::assertSame(1, $result['failed']);
        self::assertCount(0, $service->zones($this->scope()), 'bad rate row created its zone');

        // Existing zone + invalid rate that also tries to rewrite the
        // zone (countries/priority/enabled): zone stays untouched.
        $zone = $service->saveZone($this->scope(), ['name' => 'Vietnam', 'countries' => 'VN', 'priority' => 10, 'enabled' => true]);
        $result = $service->importCsv($this->scope(), $header . "\n"
            . "Vietnam,US,,99,0,Broken,weight,0,,1000,500,0,0,VND,10,1\n");
        self::assertSame(1, $result['failed'], 'per-unit without step is invalid');
        $after = $service->zones($this->scope())[0];
        self::assertSame($zone['id'], $after['id']);
        self::assertSame('VN', $after['countries'], 'bad row rewrote zone countries');
        self::assertSame(10, $after['priority']);
        self::assertTrue($after['enabled']);
        self::assertCount(0, $service->rates($this->scope()));
    }

    public function testCsvEmptyZoneAndFormulaNamesRoundTrip(): void
    {
        $this->enablePlugin();
        $service = new TableRateService();
        $empty = $service->saveZone($this->scope(), ['name' => 'Empty zone', 'countries' => 'VN', 'priority' => 30, 'enabled' => false]);
        $formula = $service->saveZone($this->scope(), ['name' => '=SUM(A1:A2)', 'countries' => 'US', 'priority' => 40, 'enabled' => true]);
        $service->saveRate($this->scope(), [
            'zone_id' => (string) $formula['id'], 'label' => '@express', 'condition_type' => 'weight',
            'min_value' => 0, 'max_value' => null, 'price_minor' => 80000, 'currency' => 'VND', 'enabled' => true,
        ]);

        $csv = $service->exportCsv($this->scope());
        self::assertStringContainsString('Empty zone,VN,,30,0,,,,,,,,,,,', $csv, 'empty zone exports as a zone-only row');
        self::assertStringContainsString("'=SUM(A1:A2)", $csv, 'formula-like zone name is prefixed on export');
        self::assertStringContainsString("'@express", $csv, 'formula-like label is prefixed on export');

        // Re-import twice: no apostrophe growth, no duplicates, the
        // empty zone survives with its fields intact.
        $service->importCsv($this->scope(), $csv);
        $result = $service->importCsv($this->scope(), $service->exportCsv($this->scope()));
        self::assertSame(0, $result['failed']);
        $zones = $service->zones($this->scope());
        self::assertCount(2, $zones);
        $names = array_column($zones, 'name');
        self::assertContains('Empty zone', $names);
        self::assertContains('=SUM(A1:A2)', $names, 'formula prefix must not accumulate');
        foreach ($zones as $zone) {
            if ($zone['name'] === 'Empty zone') {
                self::assertSame($empty['id'], $zone['id']);
                self::assertFalse($zone['enabled']);
                self::assertSame(30, $zone['priority']);
            }
        }
        $rates = $service->rates($this->scope());
        self::assertCount(1, $rates);
        self::assertSame('@express', $rates[0]['label']);
    }

    public function testPdpEstimateFailsLoudWhenNoTableRateApplies(): void
    {
        $this->enablePlugin();
        $this->env([
            'SHIPPING_PROVIDER' => 'table',
            'SHIPPING_ORIGIN_COUNTRY' => 'VN',
            'SHIPPING_ORIGIN_REGION' => 'HN',
            'SHIPPING_ORIGIN_POSTAL_CODE' => '100000',
        ]);
        $service = new TableRateService();
        // VN-only table: a US destination has no rate. The PDP must
        // fail like checkout, not fall back to a native amount.
        $zone = $service->saveZone($this->scope(), ['name' => 'Vietnam only', 'countries' => 'VN', 'priority' => 10]);
        $service->saveRate($this->scope(), [
            'zone_id' => (string) $zone['id'], 'label' => 'Standard', 'condition_type' => 'weight',
            'min_value' => 0, 'max_value' => null, 'price_minor' => 30000, 'currency' => 'VND',
        ]);
        $estimate = $this->call('POST', '/api/storefront/shipping-estimate', [
            'variant_id' => 'table-rate-variant-1',
            'destination' => ['country' => 'US', 'region' => 'California', 'postal_code' => '90001'],
        ], $this->scopeHeaders());
        self::assertSame(422, $estimate['status'], 'PDP estimate must not fall back to native: ' . $estimate['raw']);
        self::assertStringContainsString('No shipping rate', (string) ($estimate['json']['message'] ?? ''));
    }

    public function testSelectionInsertRaceConvergesOnWinnerRow(): void
    {
        $this->enablePlugin();
        $pdo = Database::connection();
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            self::markTestSkipped('race simulation uses a SQLite trigger');
        }
        $service = new TableRateService();
        $ids = $this->seedTable($service);
        [$cartId, , $token] = $this->cartWithLine('table-rate-variant-1', 1);
        // Simulate a concurrent first pick: a trigger inserts the
        // winner's selection row just before ours and abandons our
        // INSERT (RAISE(IGNORE) keeps the winner row, like a winner
        // that committed first). Our pick must converge on it.
        $pdo->exec(
            "CREATE TRIGGER tr_selection_race BEFORE INSERT ON ext_table_rate_selections "
            . "WHEN NEW.id != 'race-winner' BEGIN "
            . "INSERT INTO ext_table_rate_selections (id, store_id, channel_id, cart_id, rate_id, country, region, amount_minor, currency, created_at, updated_at) "
            . "VALUES ('race-winner', 'default', 'web', NEW.cart_id, NEW.rate_id, NEW.country, NEW.region, NEW.amount_minor, NEW.currency, NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(IGNORE); "
            . 'END'
        );
        try {
            $result = $service->selectRate($this->scope(), $cartId, $token, $ids['express'], 'VN', 'Ha Noi');
        } finally {
            $pdo->exec('DROP TRIGGER IF EXISTS tr_selection_race');
        }
        self::assertSame('race-winner', $result['selection']['id'], 'loser of the insert race must reuse the winner row');
        self::assertSame($ids['express'], $result['selection']['rate_id']);
        self::assertTrue($result['rates'][0]['selected']);
    }

}
