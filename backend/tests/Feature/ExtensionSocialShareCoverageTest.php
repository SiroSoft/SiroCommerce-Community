<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\SocialShare\Extension as SocialShareExtension;
use App\Extensions\Siro\SocialShare\SocialShareService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Extension\Application\ExtensionRouteLoader;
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
 * Coverage lane B — Social Share (siro/social-share).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionSocialShareTest: save insert/update failure branches,
 * decode/stringList fallbacks, normalizeEnabled/label coercion arms,
 * boolValue string/fallback arms, controller scope-400s + 409, and
 * Extension::config(). Harness copied from ExtensionSocialShareTest.
 */
final class ExtensionSocialShareCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(SocialShareExtension::class);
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

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'share-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'share', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('share-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'share-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableSocialShare(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new SocialShareExtension())->manifest()));
        $service->enable(SocialShareExtension::id());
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
    private function settingsBody(): array
    {
        return [
            'enabled' => true,
            'networks' => SocialShareService::DEFAULT_NETWORKS,
            'label' => 'Share this product',
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): SocialShareService
    {
        return new SocialShareService();
    }

    /**
     * Seed a settings row directly, bypassing validation, so states the
     * public flows cannot produce can be staged (empty id, invalid JSON,
     * string/float enabled).
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'enabled' => 0, 'networks' => '[]', 'label' => 'Share this product',
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_social_share')->insert($row);
        return (string) $row['id'];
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

    // ------------------------------------------------------------ save failures (97-100, 107, 121, 141)

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableSocialShare();
        $this->abortTrigger('cov_trg_ss_ins', 'ext_social_share', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Social share settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ss_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableSocialShare();
        $this->deleteTrigger('cov_trg_ss_ins_del', 'ext_social_share', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Social share settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ss_ins_del');
        }
    }

    public function testSaveEmptyIdRowThrows(): void
    {
        $this->enableSocialShare();
        // A settings row whose id is the empty string: find() returns it,
        // updateExisting() refuses the blank id.
        $this->seedRow(['id' => '']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Social share settings could not be saved');
        $this->plugin()->save($this->scope(), ['label' => 'Changed label']);
    }

    public function testSaveUpdateSavedRowMissingThrows(): void
    {
        $this->enableSocialShare();
        $this->seedRow();
        $this->deleteTrigger('cov_trg_ss_upd_del', 'ext_social_share', 'AFTER UPDATE');
        try {
            $this->plugin()->save($this->scope(), ['label' => 'Changed label']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Social share settings could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ss_upd_del');
        }
    }

    // ------------------------------------------------------------ decode / stringList fallbacks (209-210, 223, 228, 232)

    public function testSettingsDecodesInvalidNetworksAsEmpty(): void
    {
        $this->enableSocialShare();
        $this->seedRow(['networks' => 'not-json']);
        $settings = $this->plugin()->settings($this->scope());
        self::assertSame([], $settings['networks'] ?? null);
    }

    public function testSettingsDecodesScalarNetworksAsEmpty(): void
    {
        $this->enableSocialShare();
        $this->seedRow(['networks' => '"abc"']);
        $settings = $this->plugin()->settings($this->scope());
        self::assertSame([], $settings['networks'] ?? null);
    }

    public function testSettingsSkipsNonStringNetwork(): void
    {
        $this->enableSocialShare();
        $this->seedRow(['networks' => '["facebook", 123]']);
        $settings = $this->plugin()->settings($this->scope());
        self::assertSame(['facebook'], $settings['networks'] ?? null);
    }

    public function testSettingsSkipsUnsupportedAndDuplicateNetworks(): void
    {
        $this->enableSocialShare();
        $this->seedRow(['networks' => '["facebook", "myspace", "facebook"]']);
        $settings = $this->plugin()->settings($this->scope());
        self::assertSame(['facebook'], $settings['networks'] ?? null);
    }

    // ------------------------------------------------------------ normalize arms (271, 279, 288)

    public function testSaveIntegerEnabledCoerces(): void
    {
        $this->enableSocialShare();
        $on = $this->plugin()->save($this->scope(), ['enabled' => 1]);
        self::assertTrue($on['enabled'] ?? false);
        $off = $this->plugin()->save($this->scope('store-b', 'web'), ['enabled' => 0]);
        self::assertFalse($off['enabled'] ?? true);
    }

    public function testSaveStringFalseEnabledCoerces(): void
    {
        $this->enableSocialShare();
        $saved = $this->plugin()->save($this->scope(), ['enabled' => 'false']);
        self::assertFalse($saved['enabled'] ?? true);
    }

    public function testSaveNonStringLabelThrows(): void
    {
        $this->enableSocialShare();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('label must be a string');
        // The HTTP validator rejects this first; the service arm needs a direct call.
        $this->plugin()->save($this->scope(), ['label' => 123]);
    }

    // ------------------------------------------------------------ boolValue arms (306-307, 309)

    public function testSettingsDecodesStringEnabled(): void
    {
        $this->enableSocialShare();
        $this->seedRow(['enabled' => 'yes']);
        $settings = $this->plugin()->settings($this->scope());
        self::assertTrue($settings['enabled'] ?? false, "String 'yes' reads as enabled");
    }

    public function testSettingsDecodesFloatEnabledAsFalse(): void
    {
        $this->enableSocialShare();
        // A non-integral REAL survives INTEGER affinity as a float, so
        // boolValue falls through to false.
        $this->seedRow(['enabled' => 0.5]);
        $settings = $this->plugin()->settings($this->scope());
        self::assertFalse($settings['enabled'] ?? true);
    }

    // ------------------------------------------------------------ controller scope-400s + 409 (24-25, 41-42, 48-49, 57-58)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableSocialShare();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/social-share/admin/settings', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $update = $this->call('PUT', '/api/ext/siro/social-share/admin/settings', $this->settingsBody(), $noScope);
        self::assertSame(400, $update['status'], 'update without scope: ' . json_encode($update['json']));

        $public = $this->call('GET', '/api/ext/siro/social-share/public', [], []);
        self::assertSame(400, $public['status'], 'publicSettings without scope: ' . json_encode($public['json']));
    }

    public function testUpdateTableFailureReturns409(): void
    {
        $this->enableSocialShare();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_social_share');
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/social-share/admin/settings', $this->settingsBody(), $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (73)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new SocialShareExtension())->config();
        self::assertSame(['default_label' => 'Share this product', 'default_enabled' => false, 'slot' => 'pdp'], $config);
    }
}
