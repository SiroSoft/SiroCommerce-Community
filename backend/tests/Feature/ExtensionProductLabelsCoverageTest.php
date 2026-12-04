<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ProductLabels\Extension as ProductLabelsExtension;
use App\Extensions\Siro\ProductLabels\ProductLabelsController;
use App\Extensions\Siro\ProductLabels\ProductLabelsService;
use App\Extensions\Siro\ProductLabels\RuleEvaluator;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Catalog\Application\CatalogService;
use App\Modules\Dashboard\Contracts\DashboardBiReader;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Product Labels (siro/product-labels).
 *
 * The happy paths live in ExtensionProductLabelsTest; this file covers
 * the failure/edge branches: the default catalog / best-seller resolvers
 * (container failure, wrong type, unbound reader), stats counting,
 * create/update race and missing-row paths, condition normalization
 * branches and coercions, the pure RuleEvaluator branches, and the
 * scope-400 / actor-fallback controller paths. Tests only — production
 * code is untouched.
 */
final class ExtensionProductLabelsCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ProductLabelsExtension::class);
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

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'labels-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'labels', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', ?string $idempotencyKey = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('labels-' . bin2hex(random_bytes(6))),
        ];
    }

    /**
     * Auth + Idempotency-Key but NO scope headers: every scope-guarded
     * controller method must answer 400 before touching the service.
     * @return array<string, string>
     */
    private function noScopeHeaders(?string $access = null): array
    {
        $headers = ['Idempotency-Key' => 'labels-noscope-' . bin2hex(random_bytes(6))];
        if ($access !== null) $headers['Authorization'] = 'Bearer ' . $access;
        return $headers;
    }

    private function enableLabels(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ProductLabelsExtension())->manifest()));
        $service->enable(ProductLabelsExtension::id());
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

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @return array<string, mixed>|null */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    private function tableExists(string $table): bool
    {
        return $this->rows("SELECT name FROM sqlite_master WHERE type='table' AND name=?", [$table]) !== [];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): ProductLabelsService
    {
        return new ProductLabelsService();
    }

    /** @return array<string, mixed> */
    private function ruleBody(string $key = 'sale-10', array $overrides = []): array
    {
        return array_merge([
            'rule_key' => $key,
            'text' => 'Sale',
            'kind' => 'sale',
            'conditions' => ['on_sale' => true],
            'priority' => 100,
            'active' => true,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function createRule(array $headers, array $body): array
    {
        $response = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $body, $headers);
        self::assertContains($response['status'], [200, 201], json_encode($response['json']));
        self::assertIsArray($response['json']);
        return $response['json'];
    }

    private function seedProduct(string $id, string $slug, int $priceMinor, ?int $compareMinor, ?string $createdAt = null): void
    {
        Database::table('products')->insert([
            'id' => $id,
            'name' => 'Label Test ' . $slug,
            'slug' => $slug,
            'status' => 'active',
            'store_id' => 'default',
            'channel_id' => 'web',
            'locale' => 'en',
            'currency' => 'VND',
            'created_at' => $createdAt ?? date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('product_variants')->insert([
            'id' => 'v-' . $id,
            'product_id' => $id,
            'sku' => 'SKU-' . strtoupper($id) . '-' . bin2hex(random_bytes(3)),
            'price_minor' => $priceMinor,
            'compare_price_minor' => $compareMinor,
            'currency' => 'VND',
            'status' => 'active',
        ]);
    }

    /**
     * Invoke a controller method directly (for paths the router never
     * reaches: no signed-in user).
     * @return array{status: int, json: mixed}
     */
    private function callController(\Closure $invoke): array
    {
        $response = $invoke();
        self::assertInstanceOf(Response::class, $response);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function resetContainer(): void
    {
        // The labels harness runs on a bare container (no provider
        // registration in setUp); a fresh instance restores exactly that.
        Container::setInstance(new Container());
    }

    // ------------------------------------------------------------ service: resolvers

    public function testDefaultProductResolverContainerFailureReturnsNull(): void
    {
        $this->enableLabels();
        $this->seedProduct('p-cov-res-1', 'cov-res-1', 80000, 100000);
        // Break the container binding: make() throws, the default
        // product resolver catches and labelsForSlug returns null.
        // clear() first: a singleton resolved by an earlier test would
        // otherwise shadow the new binding in make().
        $container = Container::getInstance();
        $container->clear();
        $container->bind(CatalogService::class, static function (): never {
            throw new \RuntimeException('catalog boom for test');
        });
        try {
            self::assertNull($this->plugin()->labelsForSlug($this->scope(), 'cov-res-1'));
        } finally {
            $this->resetContainer();
        }
    }

    public function testDefaultProductResolverWrongTypeReturnsNull(): void
    {
        $this->enableLabels();
        $this->seedProduct('p-cov-res-2', 'cov-res-2', 80000, 100000);
        // make() returns a non-CatalogService: the resolver returns null.
        Container::getInstance()->instance(CatalogService::class, new \stdClass());
        try {
            self::assertNull($this->plugin()->labelsForSlug($this->scope(), 'cov-res-2'));
        } finally {
            $this->resetContainer();
        }
    }

    public function testDefaultBestSellerResolverRealReaderReturnsEmptyWithoutOrders(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-bs-unbound', ['text' => 'Best Seller', 'kind' => 'best_seller', 'conditions' => [], 'priority' => 10]));
        // The container binds DashboardBiReader to the real repository
        // (CommerceNativeProvider); with no orders topProducts returns [],
        // so the best-seller rule matches nothing.
        $labels = $this->plugin()->labelsForProduct($this->scope(), ['id' => 'p-cov-bs-1', 'price_minor' => 1000]);
        self::assertSame([], $labels);
    }

    public function testDefaultBestSellerResolverContainerFailureReturnsEmpty(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-bs-throw', ['text' => 'Best Seller', 'kind' => 'best_seller', 'conditions' => [], 'priority' => 10]));
        // Break the reader binding: make() throws, the default resolver
        // catches and returns []. clear() first: the real reader was
        // already resolved as a singleton by an earlier test and would
        // otherwise shadow the new binding in make().
        $container = Container::getInstance();
        $container->clear();
        $container->bind(DashboardBiReader::class, static function (): never {
            throw new \RuntimeException('bi boom for test');
        });
        try {
            $labels = $this->plugin()->labelsForProduct($this->scope(), ['id' => 'p-cov-bs-1', 'price_minor' => 1000]);
            self::assertSame([], $labels);
        } finally {
            $this->resetContainer();
        }
    }

    public function testDefaultBestSellerResolverWrongTypeReturnsEmpty(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-bs-wrong', ['text' => 'Best Seller', 'kind' => 'best_seller', 'conditions' => [], 'priority' => 10]));
        // make() returns a non-reader: the resolver returns [].
        Container::getInstance()->instance(DashboardBiReader::class, new \stdClass());
        try {
            $labels = $this->plugin()->labelsForProduct($this->scope(), ['id' => 'p-cov-bs-1', 'price_minor' => 1000]);
            self::assertSame([], $labels);
        } finally {
            $this->resetContainer();
        }
    }

    public function testDefaultBestSellerResolverReadsTopProducts(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-bs-bound', ['text' => 'Best Seller', 'kind' => 'best_seller', 'conditions' => [], 'priority' => 10]));
        // A fake BI reader: one real id, one empty id (skipped by the loop).
        $reader = new class implements DashboardBiReader {
            public function sales(string $from, string $to, CommerceScope $scope): array { return []; }
            public function funnel(string $from, string $to, CommerceScope $scope): array { return ['sessions' => 0, 'product_views' => 0, 'add_to_cart' => 0, 'checkout_started' => 0, 'orders' => 0]; }
            /** @return list<array{product_id: string, name: string, slug: string, qty: int, revenue_minor: int}> */
            public function topProducts(string $from, string $to, CommerceScope $scope): array
            {
                return [
                    ['product_id' => 'p-cov-bs-1', 'name' => 'A', 'slug' => 'a', 'qty' => 9, 'revenue_minor' => 9000],
                    ['product_id' => '', 'name' => 'B', 'slug' => 'b', 'qty' => 1, 'revenue_minor' => 100],
                ];
            }
            public function lowStock(CommerceScope $scope): array { return []; }
            public function todayOrders(CommerceScope $scope, int $limit = 5): array { return []; }
            public function topCustomers(string $from, string $to, CommerceScope $scope, int $limit = 5): array { return []; }
            public function ops(CommerceScope $scope): array { return []; }
        };
        Container::getInstance()->instance(DashboardBiReader::class, $reader);
        try {
            $labels = $this->plugin()->labelsForProduct($this->scope(), ['id' => 'p-cov-bs-1', 'price_minor' => 1000]);
            self::assertSame(['Best Seller'], array_column($labels, 'text'));
            self::assertSame([], $this->plugin()->labelsForProduct($this->scope(), ['id' => 'p-cov-bs-2', 'price_minor' => 1000]));
        } finally {
            $this->resetContainer();
        }
    }

    // ------------------------------------------------------------ service: stats + CRUD

    public function testStatsCountsActiveAndKinds(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-st-new', ['text' => 'New', 'kind' => 'new', 'conditions' => [], 'priority' => 1]));
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-st-sale', ['text' => 'Sale', 'kind' => 'sale', 'conditions' => [], 'priority' => 2]));
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-st-bs', ['text' => 'Best', 'kind' => 'best_seller', 'conditions' => [], 'priority' => 3]));
        $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-st-off', ['text' => 'Off', 'kind' => 'custom', 'conditions' => [], 'priority' => 4, 'active' => false]));
        $stats = $this->plugin()->stats($this->scope());
        self::assertSame(4, $stats['total'] ?? null);
        self::assertSame(3, $stats['active'] ?? null);
        self::assertSame(['new' => 1, 'sale' => 1, 'best_seller' => 1, 'custom' => 1], $stats['by_kind'] ?? null);
        // The admin stats endpoint renders the same numbers.
        $res = $this->call('GET', '/api/ext/siro/product-labels/admin/stats', [], $this->headers($admin['access']));
        self::assertSame(200, $res['status']);
        self::assertSame(4, $res['json']['data']['total'] ?? null);
        self::assertSame(3, $res['json']['data']['active'] ?? null);
    }

    public function testCreateInsertFailureThrowsRuntimeError(): void
    {
        $this->enableLabels();
        // A BEFORE INSERT trigger that aborts every write: the insert
        // throws, no idempotency winner and no duplicate exist, so the
        // create fails with a RuntimeException.
        Database::connection()->exec("CREATE TRIGGER labels_rules_insert_fail_test BEFORE INSERT ON ext_product_label_rules BEGIN SELECT RAISE(ABORT, 'rule insert blocked for test'); END;");
        try {
            $this->plugin()->create($this->scope(), $this->ruleBody('cov-race-1'), 'cov-key-1', 'admin@test.local');
            self::fail('Expected create to fail when the insert fails');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS labels_rules_insert_fail_test');
        }
    }

    public function testCreateSavedRowMissingThrows(): void
    {
        $this->enableLabels();
        // An AFTER INSERT trigger that deletes the row just written: the
        // insert succeeds but the re-read finds nothing.
        Database::connection()->exec("CREATE TRIGGER labels_rules_insert_vanish_test AFTER INSERT ON ext_product_label_rules BEGIN DELETE FROM ext_product_label_rules WHERE id = NEW.id; END;");
        try {
            $this->plugin()->create($this->scope(), $this->ruleBody('cov-vanish-1'), null, 'admin@test.local');
            self::fail('Expected create to fail when the saved row is missing');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS labels_rules_insert_vanish_test');
        }
    }

    public function testUpdateNothingToUpdateReturns422(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $created = $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-nothing'));
        $ruleId = (string) ($created['data']['id'] ?? '');
        $res = $this->call('PUT', '/api/ext/siro/product-labels/admin/rules/' . $ruleId, [], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('Nothing to update', (string) json_encode($res['json']));
    }

    public function testUpdateConditionsWritesJson(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $created = $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-upd-cond', ['conditions' => ['on_sale' => true]]));
        $ruleId = (string) ($created['data']['id'] ?? '');
        $res = $this->call('PUT', '/api/ext/siro/product-labels/admin/rules/' . $ruleId, ['conditions' => ['discount_min_pct' => 20]], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        // floatValue normalizes 20 to 20.0 in memory, but the
        // conditions_json round-trip collapses whole floats: json_encode
        // writes 20, so present() decodes int 20. Real behavior, asserted
        // as-is.
        self::assertSame(['discount_min_pct' => 20], $res['json']['data']['conditions'] ?? null);
    }

    public function testUpdateSavedRowMissingThrows(): void
    {
        $this->enableLabels();
        $created = $this->plugin()->create($this->scope(), $this->ruleBody('cov-upd-vanish'), null, 'admin@test.local');
        $ruleId = (string) ($created['id'] ?? '');
        // An AFTER UPDATE trigger that deletes the row just written: the
        // update succeeds but the re-read finds nothing.
        Database::connection()->exec("CREATE TRIGGER labels_rules_update_vanish_test AFTER UPDATE ON ext_product_label_rules BEGIN DELETE FROM ext_product_label_rules WHERE id = NEW.id; END;");
        try {
            $this->plugin()->update($this->scope(), $ruleId, ['text' => 'Gone'], 'admin@test.local');
            self::fail('Expected update to fail when the saved row is missing');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be updated', $exception->getMessage());
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS labels_rules_update_vanish_test');
        }
    }

    // ------------------------------------------------------------ service: normalization

    public function testNormalizeConditionsStringForms(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        // A JSON string decodes to an object and is accepted.
        $ok = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-cond-str', ['conditions' => '{"on_sale":true}']), $this->headers($admin['access']));
        self::assertContains($ok['status'], [200, 201], (string) json_encode($ok['json']));
        self::assertSame(['on_sale' => true], $ok['json']['data']['conditions'] ?? null);
        // A JSON string that decodes to a scalar is not an object.
        $scalar = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-cond-scalar', ['conditions' => '"hello"']), $this->headers($admin['access']));
        self::assertSame(422, $scalar['status']);
        // A JSON list is not an object.
        $list = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-cond-list', ['conditions' => '[1,2]']), $this->headers($admin['access']));
        self::assertSame(422, $list['status']);
        // Over the 2000-byte cap.
        $big = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-cond-big', ['conditions' => ['tag' => [str_repeat('x', 2001)]]]), $this->headers($admin['access']));
        self::assertSame(422, $big['status']);
        self::assertStringContainsString('at most 2000 bytes', (string) json_encode($big['json']));
    }

    public function testNormalizeConditionBranches(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $cases = [
            ['cov-nc-newdays', ['is_new_days' => 7], ['is_new_days' => 7]],
            ['cov-nc-onsale', ['on_sale' => false], ['on_sale' => false]],
            ['cov-nc-discount', ['discount_min_pct' => 25.5], ['discount_min_pct' => 25.5]],
            ['cov-nc-rating', ['rating_min' => 4.5], ['rating_min' => 4.5]],
            ['cov-nc-cat', ['category' => 'shoes'], ['category' => ['shoes']]],
            ['cov-nc-tag', ['tag' => ['a', 'b']], ['tag' => ['a', 'b']]],
            ['cov-nc-ids', ['product_ids' => ['p-1', 'p-2']], ['product_ids' => ['p-1', 'p-2']]],
            ['cov-nc-pricemin', ['price_min_minor' => 1000], ['price_min_minor' => 1000]],
            ['cov-nc-pricemax', ['price_max_minor' => 5000], ['price_max_minor' => 5000]],
            ['cov-nc-stock', ['stock_max' => 5], ['stock_max' => 5]],
            ['cov-nc-bs', ['best_seller' => true], ['best_seller' => true]],
        ];
        foreach ($cases as [$key, $conditions, $expected]) {
            $res = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody($key, ['conditions' => $conditions]), $this->headers($admin['access']));
            self::assertContains($res['status'], [200, 201], $key . ': ' . (string) json_encode($res['json']));
            self::assertSame($expected, $res['json']['data']['conditions'] ?? null, $key);
        }
    }

    public function testNormalizeStringListFailures(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $cases = [
            ['cov-sl-type', ['category' => 123]],
            ['cov-sl-empty', ['category' => []]],
            ['cov-sl-many', ['category' => array_fill(0, 51, 'x')]],
            ['cov-sl-blank', ['category' => ['']]],
            ['cov-sl-long', ['category' => [str_repeat('y', 65)]]],
        ];
        foreach ($cases as [$key, $conditions]) {
            $res = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody($key, ['conditions' => $conditions]), $this->headers($admin['access']));
            self::assertSame(422, $res['status'], $key . ': ' . (string) json_encode($res['json']));
        }
    }

    public function testValueCoercions(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        // Priority as a whole float and as a numeric string.
        $float = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-float', ['priority' => 5.0]), $this->headers($admin['access']));
        self::assertContains($float['status'], [200, 201], (string) json_encode($float['json']));
        self::assertSame(5, $float['json']['data']['priority'] ?? null);
        $string = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-string', ['priority' => '7']), $this->headers($admin['access']));
        self::assertContains($string['status'], [200, 201], (string) json_encode($string['json']));
        self::assertSame(7, $string['json']['data']['priority'] ?? null);
        // Priority as a non-numeric string: intValue returns null.
        $bad = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-bad', ['priority' => 'abc']), $this->headers($admin['access']));
        self::assertSame(422, $bad['status']);
        // discount_min_pct as a numeric string.
        $disc = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-disc', ['conditions' => ['discount_min_pct' => '10.5']]), $this->headers($admin['access']));
        self::assertContains($disc['status'], [200, 201], (string) json_encode($disc['json']));
        self::assertSame(10.5, $disc['json']['data']['conditions']['discount_min_pct'] ?? null);
        $discBad = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-discbad', ['conditions' => ['discount_min_pct' => 'abc']]), $this->headers($admin['access']));
        self::assertSame(422, $discBad['status']);
        // active as 'true' / 'false' strings.
        $true = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-true', ['active' => 'true']), $this->headers($admin['access']));
        self::assertContains($true['status'], [200, 201], (string) json_encode($true['json']));
        self::assertTrue($true['json']['data']['active'] ?? null);
        $false = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-co-false', ['active' => 'false']), $this->headers($admin['access']));
        self::assertContains($false['status'], [200, 201], (string) json_encode($false['json']));
        self::assertFalse($false['json']['data']['active'] ?? true);
    }

    public function testNormalizeConditionInvalidValues(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        // on_sale that boolValue cannot coerce.
        $bool = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-nc-badbool', ['conditions' => ['on_sale' => 'maybe']]), $this->headers($admin['access']));
        self::assertSame(422, $bool['status'], (string) json_encode($bool['json']));
        self::assertStringContainsString('must be a boolean', (string) json_encode($bool['json']));
        // A negative price floor.
        $neg = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-nc-negprice', ['conditions' => ['price_min_minor' => -5]]), $this->headers($admin['access']));
        self::assertSame(422, $neg['status'], (string) json_encode($neg['json']));
        self::assertStringContainsString('must be a non-negative integer', (string) json_encode($neg['json']));
        // A non-numeric stock cap.
        $nan = $this->call('POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-nc-nanstock', ['conditions' => ['stock_max' => 'abc']]), $this->headers($admin['access']));
        self::assertSame(422, $nan['status'], (string) json_encode($nan['json']));
    }

    // ------------------------------------------------------------ RuleEvaluator (pure)

    public function testEvaluatorIsNewDaysInvalidReturnsFalse(): void
    {
        self::assertFalse(RuleEvaluator::matches(['is_new_days' => 'bogus'], ['created_at' => date('Y-m-d H:i:s')]));
        self::assertFalse(RuleEvaluator::matches(['is_new_days' => 30], []));
    }

    public function testEvaluatorCategoryEmptyActualReturnsFalse(): void
    {
        self::assertFalse(RuleEvaluator::matches(['category' => 'shoes'], []));
        self::assertFalse(RuleEvaluator::matches(['category' => 'shoes'], ['category' => '']));
        self::assertTrue(RuleEvaluator::matches(['category' => 'shoes'], ['category' => 'shoes']));
        self::assertFalse(RuleEvaluator::matches(['category' => ['a', 'b']], ['category' => 'c']));
    }

    public function testEvaluatorTagNonArrayReturnsFalse(): void
    {
        self::assertFalse(RuleEvaluator::matches(['tag' => 'x'], ['tags' => 'not-an-array']));
        self::assertFalse(RuleEvaluator::matches(['tag' => 'x'], ['tags' => []]));
        self::assertFalse(RuleEvaluator::matches(['tag' => 'x'], ['tags' => [1, null, '']]));
        self::assertTrue(RuleEvaluator::matches(['tag' => 'x'], ['tags' => ['y', 'x']]));
    }

    public function testEvaluatorNumericCoercions(): void
    {
        // price_minor as a whole float and as a numeric string.
        self::assertTrue(RuleEvaluator::matches(['price_min_minor' => 100], ['price_minor' => 150.0]));
        self::assertTrue(RuleEvaluator::matches(['price_min_minor' => 100], ['price_minor' => '150']));
        self::assertFalse(RuleEvaluator::matches(['price_min_minor' => 100], ['price_minor' => 'abc']));
        // rating as a numeric string.
        self::assertTrue(RuleEvaluator::matches(['rating_min' => 4.0], ['rating' => '4.5']));
        self::assertFalse(RuleEvaluator::matches(['rating_min' => 4.0], ['rating' => 'bad']));
    }

    public function testEvaluatorStringValueCoercions(): void
    {
        // product id as an int coerces to its string form.
        self::assertTrue(RuleEvaluator::matches(['product_ids' => ['123']], ['id' => 123]));
        self::assertTrue(RuleEvaluator::matches(['product_ids' => ['1.5']], ['id' => 1.5]));
        // product id of any other type coerces to '' and never matches.
        self::assertFalse(RuleEvaluator::matches(['product_ids' => ['x']], ['id' => ['weird']]));
        self::assertFalse(RuleEvaluator::matches(['product_ids' => ['x']], []));
    }

    // ------------------------------------------------------------ controller: scope + actor

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableLabels();
        $admin = $this->token('admin');
        $created = $this->createRule($this->headers($admin['access']), $this->ruleBody('cov-scope-1'));
        $ruleId = (string) ($created['data']['id'] ?? '');

        $cases = [
            ['GET', '/api/ext/siro/product-labels/admin/stats', []],
            ['GET', '/api/ext/siro/product-labels/admin/rules', []],
            ['GET', '/api/ext/siro/product-labels/admin/rules/' . $ruleId, []],
            ['POST', '/api/ext/siro/product-labels/admin/rules', $this->ruleBody('cov-scope-2')],
            ['PUT', '/api/ext/siro/product-labels/admin/rules/' . $ruleId, ['text' => 'X']],
            ['DELETE', '/api/ext/siro/product-labels/admin/rules/' . $ruleId, []],
            ['GET', '/api/ext/siro/product-labels/public/labels', []],
        ];
        foreach ($cases as [$method, $path, $body]) {
            $query = $method === 'GET' && str_contains($path, '/public/labels')
                ? ['product_slug' => 'anything'] : [];
            $res = $this->call($method, $path, $body, $this->noScopeHeaders($admin['access']), $query);
            self::assertSame(400, $res['status'], $method . ' ' . $path . ': ' . (string) json_encode($res['json']));
        }
    }

    public function testActorDefaultsToSystemWithoutUser(): void
    {
        $this->enableLabels();
        $controller = new ProductLabelsController();
        $request = new Request('POST', '/api/ext/siro/product-labels/admin/rules', [], [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'labels-actor-' . bin2hex(random_bytes(6)),
        ], $this->ruleBody('cov-actor'), '127.0.0.1');
        $result = $this->callController(static fn () => $controller->store($request));
        self::assertContains($result['status'], [200, 201], (string) json_encode($result['json']));
        $audit = $this->firstRow(
            "SELECT actor FROM ext_product_label_audit WHERE action = 'rule.created' AND rule_id = ?",
            [(string) ($result['json']['data']['id'] ?? '')],
        );
        self::assertNotNull($audit, 'Expected an audit row for the created rule');
        self::assertSame('system', $audit['actor'] ?? null);
    }

    // ------------------------------------------------------------ extension

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $extension = new ProductLabelsExtension();
        self::assertSame([
            'default_new_days' => 30,
            'max_labels_per_product' => 3,
            'default_priority' => 100,
        ], $extension->config());
    }
}
