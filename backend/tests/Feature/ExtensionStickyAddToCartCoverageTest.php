<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\StickyAddToCart\Extension as StickyAddToCartExtension;
use App\Extensions\Siro\StickyAddToCart\StickyAddToCartService;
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
 * Coverage lane B — Sticky Add to Cart (siro/sticky-add-to-cart).
 *
 * Targets the lines left uncovered by ExtensionStickyAddToCartTest:
 * controller scope-400s on all four endpoints, save update/insert
 * failure branches (race winner, no-winner rethrow, saved-row-missing),
 * and the boolValue '0'/'false' string arm. Harness copied from
 * ExtensionStickyAddToCartTest.
 */
final class ExtensionStickyAddToCartCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(StickyAddToCartExtension::class);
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
        $email = 'sticky-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'sticky', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('sticky-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'sticky-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableSticky(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new StickyAddToCartExtension())->manifest()));
        $service->enable(StickyAddToCartExtension::id());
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
    private function settingsBody(bool $active = true): array
    {
        return [
            'button_label' => 'Add to Cart now',
            'show_price' => true,
            'active' => $active,
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): StickyAddToCartService
    {
        return new StickyAddToCartService();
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

    // ------------------------------------------------------------ controller scope-400s (33-34, 44-45, 66-67, 82-83)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableSticky();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/sticky-add-to-cart/admin/settings', [], $noScope);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $stats = $this->call('GET', '/api/ext/siro/sticky-add-to-cart/admin/stats', [], $noScope);
        self::assertSame(400, $stats['status'], 'stats without scope: ' . json_encode($stats['json']));

        $update = $this->call('PUT', '/api/ext/siro/sticky-add-to-cart/admin/settings', $this->settingsBody(), $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/sticky-add-to-cart/public', [], []);
        self::assertSame(400, $public['status'], 'public without scope: ' . json_encode($public['json']));
    }

    // ------------------------------------------------------------ save failure branches (93, 109-114, 119)

    public function testSaveUpdateRowMissingThrows(): void
    {
        $this->enableSticky();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $this->deleteTrigger('cov_trg_sac_upd_del', 'ext_sticky_atc_settings', 'AFTER UPDATE');
        try {
            $this->plugin()->save($this->scope(), ['button_label' => 'Changed label', 'show_price' => true, 'active' => true]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Sticky Add to Cart settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sac_upd_del');
        }
    }

    public function testSaveInsertRaceWinnerReturnsWinner(): void
    {
        $this->enableSticky();
        // BEFORE INSERT trigger stages the winning row, then RAISE(FAIL)
        // aborts the outer INSERT while PRESERVING the trigger's insert
        // (RAISE(ABORT) / a plain UNIQUE violation would roll it back).
        // The catch path returns the winner row as-is.
        Database::connection()->exec(
            "CREATE TRIGGER cov_trg_sac_ins_win BEFORE INSERT ON ext_sticky_atc_settings BEGIN "
            . "INSERT INTO ext_sticky_atc_settings (id, store_id, channel_id, button_label, show_price, active, created_at, updated_at) "
            . "VALUES ('cov-winner-id', NEW.store_id, NEW.channel_id, 'Winner label', 0, 0, NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(FAIL, 'cov-race'); END;"
        );
        try {
            $saved = $this->plugin()->save($this->scope(), $this->settingsBody());
        } finally {
            $this->dropTrigger('cov_trg_sac_ins_win');
        }
        self::assertSame('cov-winner-id', $saved['id'] ?? null);
        self::assertSame('Winner label', $saved['button_label'] ?? null);
        self::assertFalse($saved['active'] ?? true);
    }

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableSticky();
        $this->abortTrigger('cov_trg_sac_ins', 'ext_sticky_atc_settings', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Sticky Add to Cart settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sac_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableSticky();
        $this->deleteTrigger('cov_trg_sac_ins_del', 'ext_sticky_atc_settings', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Sticky Add to Cart settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sac_ins_del');
        }
    }

    // ------------------------------------------------------------ boolValue '0'/'false' arm (218)

    public function testSaveStringFalseCoerces(): void
    {
        $this->enableSticky();
        $saved = $this->plugin()->save($this->scope(), [
            'button_label' => 'Buy now',
            'show_price' => 'false',
            'active' => '0',
        ]);
        self::assertFalse($saved['show_price'] ?? true);
        self::assertFalse($saved['active'] ?? true);

        $on = $this->plugin()->save($this->scope('store-b', 'web'), [
            'button_label' => 'Buy now',
            'show_price' => 'true',
            'active' => '1',
        ]);
        self::assertTrue($on['show_price'] ?? false);
        self::assertTrue($on['active'] ?? false);
    }
}
