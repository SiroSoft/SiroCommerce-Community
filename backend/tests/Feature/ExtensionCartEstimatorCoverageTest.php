<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\CartEstimator\CartEstimatorService;
use App\Extensions\Siro\CartEstimator\Extension as CartEstimatorExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Cart Estimator (siro/cart-estimator).
 *
 * Targets the lines left uncovered by ExtensionCartEstimatorTest:
 * Extension boot() seed-failure catch, controller scope-400s on all
 * three endpoints, save update/insert failure branches (race winner,
 * no-winner rethrow, saved-row-missing), the TTL normalize throw, and
 * the intValue string + boolValue 'false' arms. Harness copied from
 * ExtensionCartEstimatorTest.
 */
final class ExtensionCartEstimatorCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(CartEstimatorExtension::class);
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
        $email = 'ce-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'ce', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('ce-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'ce-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableEstimator(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new CartEstimatorExtension())->manifest()));
        $service->enable(CartEstimatorExtension::id());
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

    /** @return array<string, mixed> */
    private function settingsBody(bool $enabled = true, string $country = 'VN', int $ttl = 300, bool $showTax = true): array
    {
        return [
            'enabled' => $enabled,
            'default_country' => $country,
            'cache_ttl_seconds' => $ttl,
            'show_tax_line' => $showTax,
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): CartEstimatorService
    {
        return new CartEstimatorService();
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    private function abortTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'cov-abort'); END;"
        );
    }

    private function deleteTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . ' BEGIN DELETE FROM ' . $table . ' WHERE id = NEW.id; END;'
        );
    }

    private function dropTrigger(string $name): void
    {
        Database::connection()->exec('DROP TRIGGER IF EXISTS ' . $name);
    }

    // ------------------------------------------------------------ Extension boot() seed failure (117)

    public function testBootSwallowsSeedFailureWhenTableMissing(): void
    {
        $this->enableEstimator();
        $this->dropTable('ext_cart_estimator_settings');
        // seedSettings -> find() prepares against the missing table and
        // throws; boot() is best-effort and swallows it.
        (new CartEstimatorExtension())->boot();
        self::assertTrue(true);
    }

    // ------------------------------------------------------------ controller scope-400s (37-38, 55-56, 73-74)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableEstimator();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/cart-estimator/admin/settings', [], $noScope);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $update = $this->call('PUT', '/api/ext/siro/cart-estimator/admin/settings', $this->settingsBody(), $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/cart-estimator/public', [], []);
        self::assertSame(400, $public['status'], 'public without scope: ' . json_encode($public['json']));
    }

    // ------------------------------------------------------------ save failure branches (125, 142-147, 152)

    public function testSaveUpdateRowMissingThrows(): void
    {
        $this->enableEstimator();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $this->deleteTrigger('cov_trg_ce_upd_del', 'ext_cart_estimator_settings', 'AFTER UPDATE');
        try {
            $body = $this->settingsBody();
            $body['default_country'] = 'US';
            $this->plugin()->save($this->scope(), $body);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Cart Estimator settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ce_upd_del');
        }
    }

    public function testSaveInsertRaceWinnerReturnsWinner(): void
    {
        $this->enableEstimator();
        // NOTE: boot() seeds the ('default','web') row, so the insert path
        // needs a different scope here.
        $scope = $this->scope('ce-race', 'web');
        // BEFORE INSERT trigger stages the winning row, then RAISE(FAIL)
        // aborts the outer INSERT while PRESERVING the trigger's insert.
        Database::connection()->exec(
            "CREATE TRIGGER cov_trg_ce_ins_win BEFORE INSERT ON ext_cart_estimator_settings BEGIN "
            . "INSERT INTO ext_cart_estimator_settings (id, store_id, channel_id, enabled, default_country, cache_ttl_seconds, show_tax_line, created_at, updated_at) "
            . "VALUES ('cov-winner-id', NEW.store_id, NEW.channel_id, 0, 'US', 600, 0, NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(FAIL, 'cov-race'); END;"
        );
        try {
            $saved = $this->plugin()->save($scope, $this->settingsBody());
        } finally {
            $this->dropTrigger('cov_trg_ce_ins_win');
        }
        self::assertSame('cov-winner-id', $saved['id'] ?? null);
        self::assertSame('US', $saved['default_country'] ?? null);
        self::assertSame(600, $saved['cache_ttl_seconds'] ?? null);
    }

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableEstimator();
        $this->abortTrigger('cov_trg_ce_ins', 'ext_cart_estimator_settings', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope('ce-race', 'web'), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Cart Estimator settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ce_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableEstimator();
        $this->deleteTrigger('cov_trg_ce_ins_del', 'ext_cart_estimator_settings', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope('ce-race', 'web'), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Cart Estimator settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ce_ins_del');
        }
    }

    // ------------------------------------------------------------ normalize TTL throw (224) + intValue/boolValue arms (253-256, 273)

    public function testSaveInvalidTtlThrows(): void
    {
        $this->enableEstimator();
        foreach ([30, 4000, 'abc'] as $bad) {
            $body = $this->settingsBody();
            $body['cache_ttl_seconds'] = $bad;
            try {
                $this->plugin()->save($this->scope(), $body);
                self::fail('Expected InvalidArgumentException for ttl ' . var_export($bad, true));
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('cache_ttl_seconds must be an integer between 60 and 3600', $exception->getMessage());
            }
        }
    }

    public function testSaveStringTtlAndFalseBooleansCoerce(): void
    {
        $this->enableEstimator();
        $saved = $this->plugin()->save($this->scope(), [
            'enabled' => 'false',
            'default_country' => 'US',
            'cache_ttl_seconds' => '300',
            'show_tax_line' => '0',
        ]);
        self::assertFalse($saved['enabled'] ?? true);
        self::assertSame(300, $saved['cache_ttl_seconds'] ?? null);
        self::assertFalse($saved['show_tax_line'] ?? true);
    }

    public function testSettingsNonIntegralTtlFallsBackToDefault(): void
    {
        $this->enableEstimator();
        // A REAL ttl (300.5) survives INTEGER affinity as a float, so
        // intValue() returns null and present() falls back to the default.
        $now = date('Y-m-d H:i:s');
        Database::table('ext_cart_estimator_settings')->insert([
            'id' => \App\Support\Ids::new(),
            'store_id' => 'ttl-store', 'channel_id' => 'web',
            'enabled' => 1, 'default_country' => 'VN',
            'cache_ttl_seconds' => 300.5, 'show_tax_line' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $settings = $this->plugin()->settings($this->scope('ttl-store', 'web'));
        self::assertSame(300, $settings['cache_ttl_seconds'] ?? null);
    }
}
