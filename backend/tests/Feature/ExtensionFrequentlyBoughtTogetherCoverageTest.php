<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FrequentlyBoughtTogether\Extension as FrequentlyBoughtTogetherExtension;
use App\Extensions\Siro\FrequentlyBoughtTogether\FrequentlyBoughtTogetherService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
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
 * Coverage lane B — Frequently Bought Together (siro/frequently-bought-together).
 *
 * Targets the lines left uncovered by ExtensionFrequentlyBoughtTogetherTest:
 * controller scope-400s on all four endpoints, save update/insert failure
 * branches (race winner, no-winner rethrow, saved-row-missing), the
 * max_items normalize throw, the intValue null arm, and the boolValue
 * '0'/'false' arm. Harness copied from ExtensionFrequentlyBoughtTogetherTest.
 */
final class ExtensionFrequentlyBoughtTogetherCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(FrequentlyBoughtTogetherExtension::class);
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
        $email = 'fbt-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'fbt', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('fbt-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'fbt-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableFbt(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new FrequentlyBoughtTogetherExtension())->manifest()));
        $service->enable(FrequentlyBoughtTogetherExtension::id());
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
    private function settingsBody(bool $pdp = true, bool $cart = true, int $maxItems = 4): array
    {
        return [
            'pdp_enabled' => $pdp,
            'cart_enabled' => $cart,
            'max_items' => $maxItems,
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): FrequentlyBoughtTogetherService
    {
        return new FrequentlyBoughtTogetherService();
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

    // ------------------------------------------------------------ controller scope-400s (38-39, 49-50, 72-73, 88-89)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableFbt();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/settings', [], $noScope);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $stats = $this->call('GET', '/api/ext/siro/frequently-bought-together/admin/stats', [], $noScope);
        self::assertSame(400, $stats['status'], 'stats without scope: ' . json_encode($stats['json']));

        $update = $this->call('PUT', '/api/ext/siro/frequently-bought-together/admin/settings', $this->settingsBody(), $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/frequently-bought-together/public', [], []);
        self::assertSame(400, $public['status'], 'public without scope: ' . json_encode($public['json']));
    }

    // ------------------------------------------------------------ save failure branches (97, 113-118, 123)

    public function testSaveUpdateRowMissingThrows(): void
    {
        $this->enableFbt();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $this->deleteTrigger('cov_trg_fbt_upd_del', 'ext_fbt_settings', 'AFTER UPDATE');
        try {
            $body = $this->settingsBody();
            $body['max_items'] = 2;
            $this->plugin()->save($this->scope(), $body);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Frequently Bought Together settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fbt_upd_del');
        }
    }

    public function testSaveInsertRaceWinnerReturnsWinner(): void
    {
        $this->enableFbt();
        // BEFORE INSERT trigger stages the winning row, then RAISE(FAIL)
        // aborts the outer INSERT while PRESERVING the trigger's insert.
        Database::connection()->exec(
            "CREATE TRIGGER cov_trg_fbt_ins_win BEFORE INSERT ON ext_fbt_settings BEGIN "
            . "INSERT INTO ext_fbt_settings (id, store_id, channel_id, pdp_enabled, cart_enabled, max_items, created_at, updated_at) "
            . "VALUES ('cov-winner-id', NEW.store_id, NEW.channel_id, 1, 0, 2, NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(FAIL, 'cov-race'); END;"
        );
        try {
            $saved = $this->plugin()->save($this->scope(), $this->settingsBody());
        } finally {
            $this->dropTrigger('cov_trg_fbt_ins_win');
        }
        self::assertSame('cov-winner-id', $saved['id'] ?? null);
        self::assertSame(2, $saved['max_items'] ?? null);
        self::assertFalse($saved['cart_enabled'] ?? true);
    }

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableFbt();
        $this->abortTrigger('cov_trg_fbt_ins', 'ext_fbt_settings', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Frequently Bought Together settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fbt_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableFbt();
        $this->deleteTrigger('cov_trg_fbt_ins_del', 'ext_fbt_settings', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Frequently Bought Together settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fbt_ins_del');
        }
    }

    // ------------------------------------------------------------ normalize max_items throw (197) + boolValue arm (240)

    public function testSaveInvalidMaxItemsThrows(): void
    {
        $this->enableFbt();
        foreach ([0, 5, 'abc'] as $bad) {
            $body = $this->settingsBody();
            $body['max_items'] = $bad;
            try {
                $this->plugin()->save($this->scope(), $body);
                self::fail('Expected InvalidArgumentException for max_items ' . var_export($bad, true));
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('max_items must be an integer between 1 and 4', $exception->getMessage());
            }
        }
    }

    public function testSaveStringFalseCoerces(): void
    {
        $this->enableFbt();
        $saved = $this->plugin()->save($this->scope(), [
            'pdp_enabled' => 'false',
            'cart_enabled' => '0',
            'max_items' => '3',
        ]);
        self::assertFalse($saved['pdp_enabled'] ?? true);
        self::assertFalse($saved['cart_enabled'] ?? true);
        self::assertSame(3, $saved['max_items'] ?? null);
    }

    // ------------------------------------------------------------ intValue null arm (223)

    public function testSettingsNonIntegralMaxItemsFallsBackToDefault(): void
    {
        $this->enableFbt();
        // A REAL max_items (2.5) survives INTEGER affinity as a float, so
        // intValue() returns null and present() falls back to the default.
        $now = date('Y-m-d H:i:s');
        Database::table('ext_fbt_settings')->insert([
            'id' => Ids::new(),
            'store_id' => 'fbt-store', 'channel_id' => 'web',
            'pdp_enabled' => 1, 'cart_enabled' => 1, 'max_items' => 2.5,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $settings = $this->plugin()->settings($this->scope('fbt-store', 'web'));
        self::assertSame(4, $settings['max_items'] ?? null);
    }
}
