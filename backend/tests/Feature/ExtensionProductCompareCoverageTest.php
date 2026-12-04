<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ProductCompare\Extension as ProductCompareExtension;
use App\Extensions\Siro\ProductCompare\ProductCompareService;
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
 * Coverage lane B — Product Compare (siro/product-compare).
 *
 * Targets the lines left uncovered by ExtensionProductCompareTest:
 * controller scope-400s on all four endpoints, save update/insert failure
 * branches (race winner, no-winner rethrow, saved-row-missing), the
 * max_items normalize throw, and the intValue float/null arms. Harness
 * copied from ExtensionProductCompareTest.
 */
final class ExtensionProductCompareCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ProductCompareExtension::class);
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
        $email = 'product-compare-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'product-compare', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('product-compare-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'product-compare-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableProductCompare(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ProductCompareExtension())->manifest()));
        $service->enable(ProductCompareExtension::id());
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
    private function settingsBody(bool $enabled = true, int $maxItems = 4, bool $highlightDifferences = true, bool $showOnCards = true): array
    {
        return [
            'enabled' => $enabled,
            'max_items' => $maxItems,
            'highlight_differences' => $highlightDifferences,
            'show_on_cards' => $showOnCards,
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): ProductCompareService
    {
        return new ProductCompareService();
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

    // ------------------------------------------------------------ controller scope-400s (33-34, 44-45, 74-75, 90-91)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableProductCompare();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/product-compare/admin/settings', [], $noScope);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $stats = $this->call('GET', '/api/ext/siro/product-compare/admin/stats', [], $noScope);
        self::assertSame(400, $stats['status'], 'stats without scope: ' . json_encode($stats['json']));

        $update = $this->call('PUT', '/api/ext/siro/product-compare/admin/settings', $this->settingsBody(), $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/product-compare/public', [], []);
        self::assertSame(400, $public['status'], 'public without scope: ' . json_encode($public['json']));
    }

    // ------------------------------------------------------------ save failure branches (105, 122-127, 132)

    public function testSaveUpdateRowMissingThrows(): void
    {
        $this->enableProductCompare();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $this->deleteTrigger('cov_trg_pc_upd_del', 'ext_compare_settings', 'AFTER UPDATE');
        try {
            $body = $this->settingsBody();
            $body['max_items'] = 2;
            $this->plugin()->save($this->scope(), $body);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Product Compare settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_pc_upd_del');
        }
    }

    public function testSaveInsertRaceWinnerReturnsWinner(): void
    {
        $this->enableProductCompare();
        // BEFORE INSERT trigger stages the winning row, then RAISE(FAIL)
        // aborts the outer INSERT while PRESERVING the trigger's insert.
        Database::connection()->exec(
            "CREATE TRIGGER cov_trg_pc_ins_win BEFORE INSERT ON ext_compare_settings BEGIN "
            . "INSERT INTO ext_compare_settings (id, store_id, channel_id, enabled, max_items, highlight_differences, show_on_cards, created_at, updated_at) "
            . "VALUES ('cov-winner-id', NEW.store_id, NEW.channel_id, 1, 2, 0, 1, NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(FAIL, 'cov-race'); END;"
        );
        try {
            $saved = $this->plugin()->save($this->scope(), $this->settingsBody());
        } finally {
            $this->dropTrigger('cov_trg_pc_ins_win');
        }
        self::assertSame('cov-winner-id', $saved['id'] ?? null);
        self::assertSame(2, $saved['max_items'] ?? null);
        self::assertFalse($saved['highlight_differences'] ?? true);
    }

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableProductCompare();
        $this->abortTrigger('cov_trg_pc_ins', 'ext_compare_settings', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Product Compare settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_pc_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableProductCompare();
        $this->deleteTrigger('cov_trg_pc_ins_del', 'ext_compare_settings', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Product Compare settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_pc_ins_del');
        }
    }

    // ------------------------------------------------------------ normalize max_items throw (198) + intValue arms (253, 258)

    public function testSaveInvalidMaxItemsThrows(): void
    {
        $this->enableProductCompare();
        foreach ([1, 5, 'abc', 2.5] as $bad) {
            $body = $this->settingsBody();
            $body['max_items'] = $bad;
            try {
                $this->plugin()->save($this->scope(), $body);
                self::fail('Expected InvalidArgumentException for max_items ' . var_export($bad, true));
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('max_items must be an integer between 2 and 4', $exception->getMessage());
            }
        }
    }

    public function testSaveFloatMaxItemsCoerces(): void
    {
        $this->enableProductCompare();
        $saved = $this->plugin()->save($this->scope(), array_merge($this->settingsBody(), ['max_items' => 3.0]));
        self::assertSame(3, $saved['max_items'] ?? null);
    }
}
