<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\FlatRateShipping\Extension as FlatRateShippingExtension;
use App\Extensions\Siro\FlatRateShipping\FlatRateSettingsService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Flat Rate Shipping (siro/flat-rate-shipping).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionFlatRateShippingTest / FlatRateQuoteIntegrationTest: save
 * insert/update failure branches, find() execute failure, normalize /
 * intValue coercion arms, controller scope-400s, and Extension
 * config()/normalizeStatus()/getRates() ctx arms. Harness copied from
 * ExtensionFlatRateShippingTest.
 */
final class ExtensionFlatRateShippingCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        // Loads Extension.php, which requires the self-contained src/ classes.
        class_exists(FlatRateShippingExtension::class);
        ExtensionRegistry::reset();
        Container::setInstance(null);
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        parent::tearDown();
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array{status: int, json: mixed} */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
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
        $email = 'flat-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'flat', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('flat-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'flat-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableFlatRate(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new FlatRateShippingExtension())->manifest()));
        $service->enable(FlatRateShippingExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): FlatRateSettingsService
    {
        return new FlatRateSettingsService();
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

    // ------------------------------------------------------------ save failures (97-105, 110, 138)

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableFlatRate();
        $this->abortTrigger('cov_trg_fr_ins', 'ext_flat_rate_settings', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), ['flat_minor' => 30000, 'free_over_minor' => 500000]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Flat rate settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fr_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableFlatRate();
        $this->deleteTrigger('cov_trg_fr_ins_del', 'ext_flat_rate_settings', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), ['flat_minor' => 30000, 'free_over_minor' => 500000]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Flat rate settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fr_ins_del');
        }
    }

    public function testUpdateRowSavedRowMissingThrows(): void
    {
        $this->enableFlatRate();
        $this->plugin()->save($this->scope(), ['flat_minor' => 30000, 'free_over_minor' => 500000]);
        $this->deleteTrigger('cov_trg_fr_upd_del', 'ext_flat_rate_settings', 'AFTER UPDATE');
        try {
            $this->plugin()->save($this->scope(), ['flat_minor' => 25000, 'free_over_minor' => 400000]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Flat rate settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_fr_upd_del');
        }
    }

    // ------------------------------------------------------------ find() execute failure (164-165)

    public function testFindExecuteFailureThrows(): void
    {
        $this->enableFlatRate();
        $rows = Database::select('PRAGMA database_list');
        $file = '';
        foreach ($rows as $row) {
            if (is_array($row) && ($row['name'] ?? null) === 'main') {
                $file = (string) ($row['file'] ?? '');
            }
        }
        self::assertNotSame('', $file, 'Test database file must be discoverable');
        // A second connection holding an EXCLUSIVE lock makes the SELECT
        // execute fail with SQLITE_BUSY instead of silently returning
        // no row.
        $lock = new \PDO('sqlite:' . $file);
        $lock->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $lock->exec('BEGIN EXCLUSIVE');
        try {
            $this->plugin()->find($this->scope());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be read', $exception->getMessage());
        } finally {
            $lock->exec('ROLLBACK');
        }
    }

    // ------------------------------------------------------------ normalize / intValue arms (188, 192, 202-203, 205-206, 208)

    public function testSaveNegativeFlatThrows(): void
    {
        $this->enableFlatRate();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('flat_minor must be a non-negative integer');
        $this->plugin()->save($this->scope(), ['flat_minor' => -1, 'free_over_minor' => 0]);
    }

    public function testSaveNegativeFreeOverThrows(): void
    {
        $this->enableFlatRate();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('free_over_minor must be a non-negative integer');
        $this->plugin()->save($this->scope(), ['flat_minor' => 0, 'free_over_minor' => -1]);
    }

    public function testSaveFloatValuesCoerce(): void
    {
        $this->enableFlatRate();
        $saved = $this->plugin()->save($this->scope(), ['flat_minor' => 100.0, 'free_over_minor' => 200.0]);
        self::assertSame(100, $saved['flat_minor'] ?? null);
        self::assertSame(200, $saved['free_over_minor'] ?? null);
    }

    public function testSaveStringValuesCoerce(): void
    {
        $this->enableFlatRate();
        $saved = $this->plugin()->save($this->scope(), ['flat_minor' => '1500', 'free_over_minor' => '200000']);
        self::assertSame(1500, $saved['flat_minor'] ?? null);
        self::assertSame(200000, $saved['free_over_minor'] ?? null);
    }

    public function testSaveNonNumericFlatThrows(): void
    {
        $this->enableFlatRate();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('flat_minor must be a non-negative integer');
        // 'abc' is not an int/integral-float/digit-string, so intValue
        // falls through to null and normalize throws.
        $this->plugin()->save($this->scope(), ['flat_minor' => 'abc', 'free_over_minor' => 0]);
    }

    // ------------------------------------------------------------ controller scope-400s (24-25, 40-41, 54-55)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableFlatRate();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/flat-rate-shipping/admin/settings', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $update = $this->call('PUT', '/api/ext/siro/flat-rate-shipping/admin/settings', ['flat_minor' => 30000, 'free_over_minor' => 500000], $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/flat-rate-shipping/public', [], []);
        self::assertSame(400, $public['status'], 'publicSettings without scope: ' . json_encode($public['json']));
    }

    // ------------------------------------------------------------ Extension config / normalizeStatus / getRates (85, 189, 202-203, 205, 222, 231-232)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new FlatRateShippingExtension())->config();
        self::assertSame(['flat_minor' => 30000, 'free_over_minor' => 500000], $config);
    }

    public function testNormalizeStatus(): void
    {
        $extension = new FlatRateShippingExtension();
        self::assertSame(['provider_status' => 'delivered', 'status' => 'delivered'], $extension->normalizeStatus('delivered'));
        self::assertSame(['provider_status' => 'shipped', 'status' => 'unknown'], $extension->normalizeStatus('shipped'));
    }

    public function testGetRatesStringOverrides(): void
    {
        $this->enableFlatRate();
        $rates = (new FlatRateShippingExtension())->getRates(
            ['subtotal_minor' => 0],
            ['flat_minor' => '1500', 'free_over_minor' => '200000'],
        );
        self::assertCount(1, $rates);
        self::assertSame('flat-std', $rates[0]['id'] ?? null);
        self::assertSame(1500, $rates[0]['amount_minor'] ?? null);
        self::assertSame(200000, $rates[0]['free_over_minor'] ?? null);
    }

    public function testGetRatesNonNumericOverrideFallsBackToDefaults(): void
    {
        $this->enableFlatRate();
        $rates = (new FlatRateShippingExtension())->getRates(
            ['subtotal_minor' => 0],
            ['flat_minor' => ['x']],
        );
        self::assertCount(1, $rates);
        self::assertSame(30000, $rates[0]['amount_minor'] ?? null, 'A non-numeric override is ignored in favour of the defaults');
    }

    public function testGetRatesEmptyScopeFallsBackToDefaults(): void
    {
        $this->enableFlatRate();
        $rates = (new FlatRateShippingExtension())->getRates(
            ['subtotal_minor' => 0],
            ['scope' => ['store_id' => '', 'channel_id' => 'web']],
        );
        self::assertCount(1, $rates);
        self::assertSame(30000, $rates[0]['amount_minor'] ?? null);
    }

    public function testGetRatesMissingTableFallsBackToDefaults(): void
    {
        $this->enableFlatRate();
        // Dropping the table makes the scoped settings read throw; the
        // quote falls back to the defaults instead of breaking.
        $this->dropTable('ext_flat_rate_settings');
        $rates = (new FlatRateShippingExtension())->getRates(
            ['subtotal_minor' => 0],
            ['scope' => ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'VND']],
        );
        self::assertCount(1, $rates);
        self::assertSame(30000, $rates[0]['amount_minor'] ?? null);
        self::assertSame(500000, $rates[0]['free_over_minor'] ?? null);
    }
}
