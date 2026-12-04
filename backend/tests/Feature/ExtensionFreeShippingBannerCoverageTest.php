<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FreeShippingBanner\Extension as FreeShippingBannerExtension;
use App\Extensions\Siro\FreeShippingBanner\FreeShippingBannerService;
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
 * Coverage lane B — Free Shipping Banner (siro/free-shipping-banner).
 *
 * Targets the lines left uncovered by ExtensionFreeShippingBannerTest:
 * Extension config(), controller scope-400s on all three endpoints,
 * save update/insert failure branches (race winner, no-winner rethrow,
 * saved-row-missing), normalize threshold/currency throws, and the
 * intValue float/string + boolValue 'false' arms. Harness copied from
 * ExtensionFreeShippingBannerTest.
 */
final class ExtensionFreeShippingBannerCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(FreeShippingBannerExtension::class);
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
        $email = 'banner-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'banner', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('banner-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'banner-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableBanner(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new FreeShippingBannerExtension())->manifest()));
        $service->enable(FreeShippingBannerExtension::id());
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
    private function bannerBody(bool $active = true): array
    {
        return [
            'threshold_minor' => 500000,
            'message' => 'Free shipping on orders over 500,000 VND',
            'currency' => 'VND',
            'active' => $active,
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): FreeShippingBannerService
    {
        return new FreeShippingBannerService();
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

    // ------------------------------------------------------------ Extension config (77)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new FreeShippingBannerExtension())->config();
        self::assertIsArray($config);
        self::assertSame('Free shipping on qualifying orders', $config['default_message'] ?? null);
        self::assertSame(0, $config['default_threshold_minor'] ?? null);
    }

    // ------------------------------------------------------------ controller scope-400s (24-25, 42-43, 56-57)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableBanner();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/free-shipping-banner/admin/settings', [], $noScope);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $update = $this->call('PUT', '/api/ext/siro/free-shipping-banner/admin/settings', $this->bannerBody(), $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/free-shipping-banner/public', [], []);
        self::assertSame(400, $public['status'], 'public without scope: ' . json_encode($public['json']));
    }

    // ------------------------------------------------------------ save failure branches (96, 114-119, 124)

    public function testSaveUpdateRowMissingThrows(): void
    {
        $this->enableBanner();
        $this->plugin()->save($this->scope(), $this->bannerBody());
        $this->deleteTrigger('cov_trg_fsb_upd_del', 'ext_free_shipping_banner', 'AFTER UPDATE');
        try {
            $body = $this->bannerBody();
            $body['message'] = 'Changed message';
            $this->plugin()->save($this->scope(), $body);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Free shipping banner could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fsb_upd_del');
        }
    }

    public function testSaveInsertRaceWinnerReturnsWinner(): void
    {
        $this->enableBanner();
        // BEFORE INSERT trigger stages the winning row, then RAISE(FAIL)
        // aborts the outer INSERT while PRESERVING the trigger's insert.
        Database::connection()->exec(
            "CREATE TRIGGER cov_trg_fsb_ins_win BEFORE INSERT ON ext_free_shipping_banner BEGIN "
            . "INSERT INTO ext_free_shipping_banner (id, store_id, channel_id, threshold_minor, message, active, currency, created_at, updated_at) "
            . "VALUES ('cov-winner-id', NEW.store_id, NEW.channel_id, 100000, 'Winner message', 1, 'VND', NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(FAIL, 'cov-race'); END;"
        );
        try {
            $saved = $this->plugin()->save($this->scope(), $this->bannerBody());
        } finally {
            $this->dropTrigger('cov_trg_fsb_ins_win');
        }
        self::assertSame('cov-winner-id', $saved['id'] ?? null);
        self::assertSame('Winner message', $saved['message'] ?? null);
        self::assertSame(100000, $saved['threshold_minor'] ?? null);
    }

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableBanner();
        $this->abortTrigger('cov_trg_fsb_ins', 'ext_free_shipping_banner', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->bannerBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Free shipping banner could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fsb_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableBanner();
        $this->deleteTrigger('cov_trg_fsb_ins_del', 'ext_free_shipping_banner', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->bannerBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Free shipping banner could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fsb_ins_del');
        }
    }

    // ------------------------------------------------------------ normalize throws (160, 171)

    public function testSaveInvalidThresholdAndCurrencyThrow(): void
    {
        $this->enableBanner();
        foreach (['abc', -5] as $bad) {
            $body = $this->bannerBody();
            $body['threshold_minor'] = $bad;
            try {
                $this->plugin()->save($this->scope(), $body);
                self::fail('Expected InvalidArgumentException for threshold ' . var_export($bad, true));
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('threshold_minor must be a non-negative integer', $exception->getMessage());
            }
        }

        $body = $this->bannerBody();
        $body['currency'] = 'US';
        try {
            $this->plugin()->save($this->scope(), $body);
            self::fail('Expected InvalidArgumentException for short currency');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('currency must be a 3-letter code', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ intValue / boolValue arms (192-196, 215)

    public function testSaveNumericThresholdCoerces(): void
    {
        $this->enableBanner();
        $float = $this->plugin()->save($this->scope(), array_merge($this->bannerBody(), [
            'threshold_minor' => 5000.0,
            'active' => 'false',
        ]));
        self::assertSame(5000, $float['threshold_minor'] ?? null);
        self::assertFalse($float['active'] ?? true);

        $string = $this->plugin()->save($this->scope('store-b', 'web'), array_merge($this->bannerBody(), [
            'threshold_minor' => '7500',
            'active' => '0',
        ]));
        self::assertSame(7500, $string['threshold_minor'] ?? null);
        self::assertFalse($string['active'] ?? true);
    }
}
