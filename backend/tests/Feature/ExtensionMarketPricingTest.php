<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\MarketPricing\Extension as MarketPricingExtension;
use App\Extensions\Siro\MarketPricing\MarketPricingService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/market-pricing: scoped markets with exchange rate, basis-point
 * adjustment and rounding rules, explicit per-variant market prices,
 * base-price fallback / unavailable semantics, public storefront
 * contract, auth matrix, packaging and QIT-lite. Pure internal logic.
 */
final class ExtensionMarketPricingTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(MarketPricingExtension::class);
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

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'market-pricing-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'market-pricing', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'market-pricing-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'market-pricing-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new MarketPricingExtension())->manifest()));
        $service->enable(MarketPricingExtension::id());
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

    /** Seed a product + variant; returns [productId, variantId]. */
    private function seedVariant(int $priceMinor = 10000, string $currency = 'USD', ?int $compareMinor = null): array
    {
        $productId = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('products')->insert([
            'id' => $productId,
            'name' => 'Widget',
            'slug' => 'widget-' . $productId,
            'status' => 'active',
            'type' => 'simple',
            'bundle_pricing_mode' => 'component_sum',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId,
            'product_id' => $productId,
            'sku' => 'SKU-' . $variantId,
            'price_minor' => $priceMinor,
            'compare_price_minor' => $compareMinor,
            'currency' => $currency,
        ]);
        return [$productId, $variantId];
    }

    private function configuredService(): MarketPricingService
    {
        $service = new MarketPricingService();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $service->save($scope, ['enabled' => true, 'base_currency' => 'USD', 'default_rounding' => 'none']);
        return $service;
    }

    public function testManifestAndMigrationDeclareScopedMarketPricing(): void
    {
        self::assertContains(MarketPricingExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new MarketPricingExtension())->manifest();
        self::assertSame('siro/market-pricing', $manifest['id']);
        self::assertSame(['market-pricing:read', 'market-pricing:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206180002_create_ext_market_pricing.php', $manifest['migrations'][0]);
        self::assertSame(['pdp.below-atc'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/markets', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('admin/prices', $manifest['admin']['panels'][2]['endpoint']);
        self::assertSame('admin/status', $manifest['admin']['panels'][3]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/MarketPricing/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/market-pricing', $package['id'] ?? null);
        self::assertSame(['pdp.below-atc'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach (['ext_market_pricing', 'ext_market_pricing_markets', 'ext_market_pricing_prices'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/market-pricing/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/market-pricing/admin/markets', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/market-pricing/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertSame('USD', $allowed['json']['data']['base_currency']);
        self::assertArrayHasKey('table', $allowed['json']['data']);

        // Public contract works without auth, empty while disabled.
        $public = $this->call('GET', '/api/ext/siro/market-pricing/public/markets', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['enabled']);
        self::assertSame([], $public['json']['data']['markets']);
    }

    public function testConversionMathAcrossCurrenciesAndAdjustment(): void
    {
        $this->enablePlugin();
        $service = $this->configuredService();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        [, $variantId] = $this->seedVariant(10000, 'USD', 12000); // $100.00, compare $120.00

        $eu = $service->saveMarket($scope, [
            'market_code' => 'eu', 'name' => 'Europe', 'currency' => 'EUR', 'exchange_rate' => 0.92,
        ]);
        self::assertSame(920000, $eu['exchange_rate_micro']);
        $resolved = $service->resolvePrice($scope, 'eu', $variantId);
        self::assertSame('converted', $resolved['source']);
        self::assertSame('EUR', $resolved['currency']);
        self::assertSame(9200, $resolved['price_minor']); // €92.00
        self::assertSame(11040, $resolved['compare_price_minor']); // €110.40
        self::assertSame(10000, $resolved['base_price_minor']);
        self::assertSame('USD', $resolved['base_currency']);

        // +5% regional adjustment.
        $service->saveMarket($scope, ['market_code' => 'eu', 'price_adjustment_bps' => 500]);
        self::assertSame(9660, $service->resolvePrice($scope, 'eu', $variantId)['price_minor']); // €96.60

        // Zero-decimal currency: $100 at 155 JPY/USD = ¥15,500.
        $service->saveMarket($scope, [
            'market_code' => 'jp', 'name' => 'Japan', 'currency' => 'JPY', 'exchange_rate' => 155,
        ]);
        $jp = $service->resolvePrice($scope, 'jp', $variantId);
        self::assertSame(15500, $jp['price_minor']);
        self::assertSame('JPY', $jp['currency']);

        // Large rate: $100 at 25,000 VND/USD = ₫2,500,000.
        $vn = $service->saveMarket($scope, [
            'market_code' => 'vn', 'name' => 'Vietnam', 'currency' => 'VND', 'exchange_rate' => '25000',
        ]);
        self::assertSame(25000000000, $vn['exchange_rate_micro']);
        self::assertSame(2500000, $service->resolvePrice($scope, 'vn', $variantId)['price_minor']);

        // Direct conversion contract, incl. never-zero for positive base.
        self::assertSame(9200, $service->convertMinor(10000, 'USD', 'EUR', 920000, 0, 'none'));
        self::assertSame(1, $service->convertMinor(1, 'USD', 'EUR', 1000, 0, 'none'));
        self::assertSame(0, $service->convertMinor(0, 'USD', 'EUR', 920000, 0, 'charm_99'));
    }

    public function testRoundingRules(): void
    {
        $this->enablePlugin();
        $service = $this->configuredService();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        [, $variantId] = $this->seedVariant(10000, 'USD');
        $service->saveMarket($scope, [
            'market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => 0.92, 'price_adjustment_bps' => 500,
        ]); // converted €96.60 before rounding

        $cases = [
            'none' => 9660,
            'charm_99' => 9699,
            'charm_95' => 9695,
            'nearest_whole' => 9700,
            'nearest_10' => 10000,
            'nearest_100' => 10000,
        ];
        foreach ($cases as $mode => $expected) {
            $service->saveMarket($scope, ['market_code' => 'eu', 'rounding_mode' => $mode]);
            self::assertSame(
                $expected,
                $service->resolvePrice($scope, 'eu', $variantId)['price_minor'],
                'rounding ' . $mode
            );
        }

        // Inherit falls back to the settings default rounding.
        $service->save($scope, ['default_rounding' => 'charm_99']);
        $service->saveMarket($scope, ['market_code' => 'eu', 'rounding_mode' => 'inherit']);
        self::assertSame(9699, $service->resolvePrice($scope, 'eu', $variantId)['price_minor']);

        // Zero-decimal charm + nearest rules directly.
        self::assertSame(15599, $service->applyRounding(15500, 'JPY', 'charm_99'));
        self::assertSame(15595, $service->applyRounding(15500, 'JPY', 'charm_95'));
        self::assertSame(15599, $service->applyRounding(15599, 'JPY', 'charm_99'));
        self::assertSame(15600, $service->applyRounding(15550, 'JPY', 'nearest_100'));
        self::assertSame(9299, $service->applyRounding(9200, 'EUR', 'charm_99'));
        self::assertSame(99, $service->applyRounding(50, 'EUR', 'charm_99'));
    }

    public function testExplicitMarketPriceWinsAndDeletes(): void
    {
        $this->enablePlugin();
        $service = $this->configuredService();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        [, $variantId] = $this->seedVariant(10000, 'USD');
        $service->saveMarket($scope, [
            'market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => 0.92,
        ]);

        $saved = $service->savePrice($scope, [
            'market_code' => 'eu', 'variant_id' => $variantId,
            'price_minor' => 8999, 'compare_price_minor' => 10999,
        ]);
        self::assertSame('EUR', $saved['currency']);
        $resolved = $service->resolvePrice($scope, 'eu', $variantId);
        self::assertSame('market_price', $resolved['source']);
        self::assertSame(8999, $resolved['price_minor']);
        self::assertSame(10999, $resolved['compare_price_minor']);

        // Upsert updates in place.
        $service->savePrice($scope, ['market_code' => 'eu', 'variant_id' => $variantId, 'price_minor' => 8499]);
        self::assertSame(8499, $service->resolvePrice($scope, 'eu', $variantId)['price_minor']);
        self::assertCount(1, $service->prices($scope, 'eu'));

        $deleted = $service->deletePrice($scope, 'eu', $variantId);
        self::assertTrue($deleted['deleted']);
        $after = $service->resolvePrice($scope, 'eu', $variantId);
        self::assertSame('converted', $after['source']);
        self::assertSame(9200, $after['price_minor']);
    }

    public function testFallbackAndUnavailableSemantics(): void
    {
        $this->enablePlugin();
        $service = new MarketPricingService();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        [, $variantId] = $this->seedVariant(10000, 'USD');
        [, $eurVariantId] = $this->seedVariant(10000, 'EUR');

        // Plugin disabled: base fallback.
        $disabled = $service->resolvePrice($scope, 'eu', $variantId);
        self::assertSame('base_fallback', $disabled['source']);
        self::assertSame(10000, $disabled['price_minor']);
        self::assertSame('USD', $disabled['currency']);

        $service->save($scope, ['enabled' => true, 'base_currency' => 'USD']);
        $service->saveMarket($scope, ['market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => 0.92]);
        $service->saveMarket($scope, ['market_code' => 'uk', 'currency' => 'GBP', 'exchange_rate' => 0.79, 'enabled' => false]);

        // Unknown market and disabled market fall back to base.
        self::assertSame('base_fallback', $service->resolvePrice($scope, 'xx', $variantId)['source']);
        self::assertSame('base_fallback', $service->resolvePrice($scope, 'uk', $variantId)['source']);

        // Variant currency is not the base currency: never convert blindly.
        $mismatch = $service->resolvePrice($scope, 'eu', $eurVariantId);
        self::assertSame('base_fallback', $mismatch['source']);
        self::assertSame('EUR', $mismatch['currency']);

        // fallback_to_base off: unresolved reports unavailable.
        $service->save($scope, ['fallback_to_base' => false]);
        self::assertSame('unavailable', $service->resolvePrice($scope, 'xx', $variantId)['source']);
        self::assertSame('unavailable', $service->resolvePrice($scope, 'eu', $eurVariantId)['source']);
        // Resolved prices are unaffected.
        self::assertSame('converted', $service->resolvePrice($scope, 'eu', $variantId)['source']);
    }

    public function testScopeIsolationAndMarketDeleteCascadesPrices(): void
    {
        $this->enablePlugin();
        $service = $this->configuredService();
        $scope = new CommerceScope('default', 'web', 'en', 'USD');
        $otherScope = new CommerceScope('store-b', 'web', 'en', 'USD');
        [, $variantId] = $this->seedVariant(10000, 'USD');
        $service->saveMarket($scope, ['market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => 0.92]);
        $service->savePrice($scope, ['market_code' => 'eu', 'variant_id' => $variantId, 'price_minor' => 8999]);

        self::assertSame([], $service->markets($otherScope));
        self::assertSame('base_fallback', $service->resolvePrice($otherScope, 'eu', $variantId)['source']);

        $deleted = $service->deleteMarket($scope, 'eu');
        self::assertTrue($deleted['deleted']);
        self::assertSame(1, $deleted['prices_deleted']);
        self::assertSame([], $service->prices($scope));
        self::assertSame('base_fallback', $service->resolvePrice($scope, 'eu', $variantId)['source']);
    }

    public function testInvalidInputReturns422(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/market-pricing/admin/settings', [
            'enabled' => true, 'base_currency' => 'USD',
        ], $this->headers($admin['access']));
        [, $variantId] = $this->seedVariant(10000, 'USD');

        $marketCases = [
            ['market_code' => 'Bad Code!', 'currency' => 'EUR'],
            ['market_code' => 'eu', 'currency' => 'XXX'],
            ['market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => 0],
            ['market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => -1],
            ['market_code' => 'eu', 'currency' => 'EUR', 'price_adjustment_bps' => -10000],
            ['market_code' => 'eu', 'currency' => 'EUR', 'rounding_mode' => 'charm_50'],
        ];
        foreach ($marketCases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/market-pricing/admin/markets', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }

        $settingsBad = $this->call('PUT', '/api/ext/siro/market-pricing/admin/settings', [
            'base_currency' => 'XXX',
        ], $this->headers($admin['access']));
        self::assertSame(422, $settingsBad['status']);
        $roundingBad = $this->call('PUT', '/api/ext/siro/market-pricing/admin/settings', [
            'default_rounding' => 'inherit',
        ], $this->headers($admin['access']));
        self::assertSame(422, $roundingBad['status']);

        $this->call('PUT', '/api/ext/siro/market-pricing/admin/markets', [
            'market_code' => 'eu', 'currency' => 'EUR', 'exchange_rate' => 0.92,
        ], $this->headers($admin['access']));
        $priceCases = [
            ['market_code' => 'zz', 'variant_id' => $variantId, 'price_minor' => 100],
            ['market_code' => 'eu', 'variant_id' => 'missing-variant', 'price_minor' => 100],
            ['market_code' => 'eu', 'variant_id' => $variantId, 'price_minor' => -5],
            ['market_code' => 'eu', 'variant_id' => $variantId, 'price_minor' => 1000, 'compare_price_minor' => 500],
        ];
        foreach ($priceCases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/market-pricing/admin/prices', $body, $this->headers($admin['access']));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }
    }

    public function testHttpPublicContractAndAdminPanels(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        [$productId, $variantId] = $this->seedVariant(10000, 'USD', 12000);
        [, $variant2Id] = $this->seedVariant(5000, 'USD');

        $this->call('PUT', '/api/ext/siro/market-pricing/admin/settings', [
            'enabled' => true, 'base_currency' => 'USD', 'default_rounding' => 'charm_99',
        ], $this->headers($admin['access']));
        $market = $this->call('PUT', '/api/ext/siro/market-pricing/admin/markets', [
            'market_code' => 'eu', 'name' => 'Europe', 'currency' => 'EUR',
            'exchange_rate' => 0.92, 'rounding_mode' => 'inherit',
        ], $this->headers($admin['access']));
        self::assertSame(200, $market['status'], (string) json_encode($market['json']));
        $this->call('PUT', '/api/ext/siro/market-pricing/admin/markets', [
            'market_code' => 'jp', 'name' => 'Japan', 'currency' => 'JPY', 'exchange_rate' => 155,
        ], $this->headers($admin['access']));

        $markets = $this->call('GET', '/api/ext/siro/market-pricing/public/markets', [], $this->scopeHeaders());
        self::assertSame(200, $markets['status']);
        self::assertIsArray($markets['json']);
        self::assertTrue($markets['json']['data']['enabled']);
        self::assertCount(2, $markets['json']['data']['markets']);

        // Product-wide resolution with inherited charm_99 rounding.
        $prices = $this->call('POST', '/api/ext/siro/market-pricing/public/prices', [
            'market_code' => 'eu', 'product_id' => $productId,
        ], $this->scopeHeaders());
        self::assertSame(200, $prices['status'], (string) json_encode($prices['json']));
        self::assertIsArray($prices['json']);
        self::assertCount(1, $prices['json']['data']['prices']);
        self::assertSame($variantId, $prices['json']['data']['prices'][0]['variant_id']);
        self::assertSame(9299, $prices['json']['data']['prices'][0]['price_minor']); // €92.99
        self::assertSame('converted', $prices['json']['data']['prices'][0]['source']);

        // Batch by variant ids; unknown ids skipped, not fabricated.
        $batch = $this->call('POST', '/api/ext/siro/market-pricing/public/prices', [
            'market_code' => 'jp', 'variant_ids' => [$variantId, $variant2Id, 'missing-variant'],
        ], $this->scopeHeaders());
        self::assertSame(200, $batch['status'], (string) json_encode($batch['json']));
        self::assertIsArray($batch['json']);
        self::assertCount(2, $batch['json']['data']['prices']);
        self::assertSame(15599, $batch['json']['data']['prices'][0]['price_minor']); // ¥15,599 charm
        self::assertSame(7799, $batch['json']['data']['prices'][1]['price_minor']); // $50 -> ¥7,750 -> charm ¥7,799

        $status = $this->call('GET', '/api/ext/siro/market-pricing/admin/status', [], $this->headers($admin['access']));
        self::assertSame(200, $status['status']);
        self::assertIsArray($status['json']);
        self::assertSame(2, $status['json']['data']['markets']);
        self::assertSame(2, $status['json']['data']['enabled_markets']);
        self::assertArrayHasKey('table', $status['json']['data']);

        $adminMarkets = $this->call('GET', '/api/ext/siro/market-pricing/admin/markets', [], $this->headers($admin['access']));
        self::assertIsArray($adminMarkets['json']);
        self::assertCount(2, $adminMarkets['json']['data']['markets']);
        self::assertArrayHasKey('table', $adminMarkets['json']['data']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/MarketPricing';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'market-pricing-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/market-pricing/admin/settings', [
            'enabled' => true, 'base_currency' => 'USD',
        ], $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(MarketPricingExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/market-pricing/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);

        $lifecycle->uninstall(MarketPricingExtension::id(), true);
        foreach (['ext_market_pricing', 'ext_market_pricing_markets', 'ext_market_pricing_prices'] as $table) {
            $tables = $this->tableNamesLike($table);
            self::assertSame([], $tables, $table);
        }
    }
}
