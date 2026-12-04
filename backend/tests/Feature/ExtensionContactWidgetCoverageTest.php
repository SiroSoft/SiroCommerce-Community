<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ContactWidget\Extension as ContactWidgetExtension;
use App\Extensions\Siro\ContactWidget\ContactWidgetService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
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
 * Coverage lane B — Contact Widget (siro/contact-widget).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionContactWidgetTest: save insert/update failure branches,
 * normalizeEnabled/Url/Email/Label coercion arms, boolFromRow string/
 * fallback arms, controller scope-400s + 409, and Extension
 * config()/scope()/fromArrayScope(). Harness copied from
 * ExtensionContactWidgetTest.
 */
final class ExtensionContactWidgetCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        // Loads Extension.php, which requires the self-contained src/ classes.
        class_exists(ContactWidgetExtension::class);
        ExtensionRegistry::reset();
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
        $email = 'cw-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'cw', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', ?string $key = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $key ?? ('cw-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'cw-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableContactWidget(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ContactWidgetExtension())->manifest()));
        $service->enable(ContactWidgetExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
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
            'zalo_url' => 'https://zalo.me/123456789',
            'whatsapp_url' => 'https://wa.me/84123456789',
            'email' => 'support@example.com',
            'label' => 'Need help?',
        ];
    }

    private function scope(string $store = 'default', string $channel = 'web'): CommerceScope
    {
        return new CommerceScope($store, $channel, 'en', 'VND');
    }

    private function plugin(): ContactWidgetService
    {
        return new ContactWidgetService();
    }

    /**
     * Seed a settings row directly, bypassing validation, so states the
     * public flows cannot produce can be staged (empty id, string/float
     * enabled).
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'enabled' => 0, 'zalo_url' => '', 'whatsapp_url' => '', 'email' => '',
            'label' => 'Contact us', 'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_contact_widget')->insert($row);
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

    // ------------------------------------------------------------ save failures (93-98, 102, 119, 140)

    public function testSaveInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableContactWidget();
        $this->abortTrigger('cov_trg_cw_ins', 'ext_contact_widget', 'BEFORE INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Contact widget could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_cw_ins');
        }
    }

    public function testSaveSavedRowMissingThrows(): void
    {
        $this->enableContactWidget();
        $this->deleteTrigger('cov_trg_cw_ins_del', 'ext_contact_widget', 'AFTER INSERT');
        try {
            $this->plugin()->save($this->scope(), $this->settingsBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Contact widget could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_cw_ins_del');
        }
    }

    public function testSaveEmptyIdRowThrows(): void
    {
        $this->enableContactWidget();
        // A settings row whose id is the empty string: find() returns it,
        // updateExisting() refuses the blank id.
        $this->seedRow(['id' => '']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Contact widget could not be saved');
        $this->plugin()->save($this->scope(), ['label' => 'Changed label']);
    }

    public function testUpdateRowSavedRowMissingThrows(): void
    {
        $this->enableContactWidget();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $this->deleteTrigger('cov_trg_cw_upd_del', 'ext_contact_widget', 'AFTER UPDATE');
        try {
            $this->plugin()->save($this->scope(), ['label' => 'Changed label']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Contact widget could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_cw_upd_del');
        }
    }

    // ------------------------------------------------------------ normalize arms (194, 199, 202, 211, 221, 224, 231, 239, 257)

    public function testSaveIntegerEnabledCoerces(): void
    {
        $this->enableContactWidget();
        $on = $this->plugin()->save($this->scope(), ['enabled' => 1]);
        self::assertTrue($on['enabled'] ?? false);
        $off = $this->plugin()->save($this->scope('store-b', 'web'), ['enabled' => 0]);
        self::assertFalse($off['enabled'] ?? true);
    }

    public function testSaveStringEnabledCoerces(): void
    {
        $this->enableContactWidget();
        $on = $this->plugin()->save($this->scope(), ['enabled' => 'true']);
        self::assertTrue($on['enabled'] ?? false);
        $off = $this->plugin()->save($this->scope('store-b', 'web'), ['enabled' => 'false']);
        self::assertFalse($off['enabled'] ?? true);
    }

    public function testSaveNullUrlReturnsEmpty(): void
    {
        $this->enableContactWidget();
        $saved = $this->plugin()->save($this->scope(), ['zalo_url' => null]);
        self::assertSame('', $saved['zalo_url'] ?? null);
    }

    public function testSaveLongUrlThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zalo URL must be at most 2048 characters');
        $this->plugin()->save($this->scope(), ['zalo_url' => 'https://example.test/' . str_repeat('a', 2100)]);
    }

    public function testSaveSpacedUrlThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zalo URL must be a valid URL');
        $this->plugin()->save($this->scope(), ['zalo_url' => 'https://example.test/has space']);
    }

    public function testSaveInvalidUrlThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zalo URL must be a valid URL');
        // Parses as https with a host, but FILTER_VALIDATE_URL rejects
        // the underscore hostname.
        $this->plugin()->save($this->scope(), ['zalo_url' => 'https://exa_mple.com']);
    }

    public function testSaveNullEmailReturnsEmpty(): void
    {
        $this->enableContactWidget();
        $saved = $this->plugin()->save($this->scope(), ['email' => null]);
        self::assertSame('', $saved['email'] ?? null);
    }

    public function testSaveNonStringLabelThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Label must be a string');
        $this->plugin()->save($this->scope(), ['label' => 123]);
    }

    // ------------------------------------------------------------ boolFromRow arms (275-276, 278)

    public function testSettingsDecodesStringEnabled(): void
    {
        $this->enableContactWidget();
        $this->seedRow(['enabled' => 'yes']);
        $settings = $this->plugin()->settings($this->scope());
        self::assertTrue($settings['enabled'] ?? false, "String 'yes' reads as enabled");
    }

    public function testSettingsDecodesFloatEnabledAsFalse(): void
    {
        $this->enableContactWidget();
        // A non-integral REAL survives INTEGER affinity as a float, so
        // boolFromRow falls through to false.
        $this->seedRow(['enabled' => 0.5]);
        $settings = $this->plugin()->settings($this->scope());
        self::assertFalse($settings['enabled'] ?? true);
    }

    // ------------------------------------------------------------ controller scope-400s + 409 (28-29, 61-62, 68-69, 78-79)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableContactWidget();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $settings = $this->call('GET', '/api/ext/siro/contact-widget/admin/settings', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $settings['status'], 'settings without scope: ' . json_encode($settings['json']));

        $save = $this->call('PUT', '/api/ext/siro/contact-widget/admin/settings', $this->settingsBody(), $noScope);
        self::assertSame(400, $save['status'], 'save without scope: ' . json_encode($save['json']));

        $public = $this->call('GET', '/api/ext/siro/contact-widget/public', [], []);
        self::assertSame(400, $public['status'], 'publicData without scope: ' . json_encode($public['json']));
    }

    public function testSaveTableFailureReturns409(): void
    {
        $this->enableContactWidget();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_contact_widget');
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/contact-widget/admin/settings', $this->settingsBody(), $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension config + scope builders (75, 104-109, 117-122)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new ContactWidgetExtension())->config();
        self::assertSame(['default_label' => 'Contact us', 'slot' => 'footer'], $config);
    }

    public function testExtensionScopeBuilders(): void
    {
        $scope = ContactWidgetExtension::scope('store-1', 'web');
        self::assertSame('store-1', $scope->storeId);
        self::assertSame('web', $scope->channelId);
        self::assertSame('en', $scope->locale);
        self::assertSame('VND', $scope->currency);

        $defaults = ContactWidgetExtension::scope('', '');
        self::assertSame('default', $defaults->storeId);
        self::assertSame('web', $defaults->channelId);

        $fromArray = ContactWidgetExtension::fromArrayScope(['store_id' => 'store-1', 'channel_id' => 'web']);
        self::assertSame('store-1', $fromArray->storeId);
        self::assertSame('web', $fromArray->channelId);

        $fromEmpty = ContactWidgetExtension::fromArrayScope([]);
        self::assertSame('default', $fromEmpty->storeId);
        self::assertSame('web', $fromEmpty->channelId);
        self::assertSame('en', $fromEmpty->locale);
        self::assertSame('VND', $fromEmpty->currency);
    }

    public function testExtensionShutdownIsCallable(): void
    {
        $extension = new ContactWidgetExtension();
        $extension->boot();
        $extension->shutdown();
        self::assertTrue(true);
    }

    public function testMigrationDownDropsTable(): void
    {
        $this->enableContactWidget();
        $migration = require $this->basePath() . '/app/Extensions/Siro/ContactWidget/migrations/20261123000003_create_ext_contact_widget.php';
        $migration->down();
        $tables = Database::connection()->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'ext_contact_widget'")->fetchAll();
        self::assertSame([], $tables);
    }

    // ------------------------------------------------------------ publicData (41-53) + update path (142)

    public function testPublicDataReturnsLinksWhenEnabled(): void
    {
        $this->enableContactWidget();
        $saved = $this->plugin()->save($this->scope(), $this->settingsBody());
        self::assertTrue($saved['enabled'] ?? false);

        $public = $this->plugin()->publicData($this->scope());
        self::assertTrue($public['enabled'] ?? false);
        self::assertSame('https://zalo.me/123456789', $public['links']['zalo'] ?? null);
        self::assertSame('https://wa.me/84123456789', $public['links']['whatsapp'] ?? null);
        self::assertSame('support@example.com', $public['links']['email'] ?? null);
        self::assertSame('Need help?', $public['label'] ?? null);
    }

    public function testPublicDataHidesLinksWhenDisabled(): void
    {
        $this->enableContactWidget();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $this->plugin()->save($this->scope(), ['enabled' => false]);

        $public = $this->plugin()->publicData($this->scope());
        self::assertFalse($public['enabled'] ?? true);
        self::assertNull($public['links']['zalo']);
        self::assertNull($public['links']['whatsapp']);
        self::assertNull($public['links']['email']);
    }

    public function testPublicDataDefaultsWhenNoRow(): void
    {
        $this->enableContactWidget();
        $public = $this->plugin()->publicData($this->scope());
        self::assertFalse($public['enabled'] ?? true);
        self::assertNull($public['links']['zalo']);
        self::assertSame('Contact us', $public['label'] ?? null);
    }

    public function testSaveSecondSaveUpdatesExistingRow(): void
    {
        $this->enableContactWidget();
        $first = $this->plugin()->save($this->scope(), $this->settingsBody());
        $second = $this->plugin()->save($this->scope(), ['label' => 'Changed label']);
        self::assertSame($first['id'] ?? null, $second['id'] ?? null);
        self::assertSame('Changed label', $second['label'] ?? null);
        self::assertTrue($second['enabled'] ?? false);
    }

    // ------------------------------------------------------------ insert race winner (98)

    public function testSaveInsertRaceWinnerUpdatesExisting(): void
    {
        $this->enableContactWidget();
        // The production race: another request commits a row for this scope
        // between find() and insert(), so the outer INSERT fails and the
        // catch path updates the winner. Staged with a BEFORE INSERT
        // trigger: it inserts the winner, then RAISE(FAIL) aborts the outer
        // INSERT while PRESERVING the trigger's insert (RAISE(ABORT) and a
        // plain UNIQUE violation would roll the winner back too).
        Database::connection()->exec(
            "CREATE TRIGGER cov_trg_cw_ins_win BEFORE INSERT ON ext_contact_widget BEGIN "
            . "INSERT INTO ext_contact_widget (id, store_id, channel_id, enabled, zalo_url, whatsapp_url, email, label, created_at, updated_at) "
            . "VALUES ('cov-winner-id', NEW.store_id, NEW.channel_id, 0, '', '', '', 'Contact us', NEW.created_at, NEW.updated_at); "
            . "SELECT RAISE(FAIL, 'cov-race'); END;"
        );
        try {
            $saved = $this->plugin()->save($this->scope(), $this->settingsBody());
        } finally {
            $this->dropTrigger('cov_trg_cw_ins_win');
        }
        self::assertSame('cov-winner-id', $saved['id'] ?? null);
        self::assertTrue($saved['enabled'] ?? false);
        self::assertSame('Need help?', $saved['label'] ?? null);
    }

    // ------------------------------------------------------------ normalize arms (205, 214, 228, 242, 249, 262)

    public function testSaveInvalidEnabledStringThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Enabled must be a boolean (true/false)');
        $this->plugin()->save($this->scope(), ['enabled' => 'maybe']);
    }

    public function testSaveNonStringUrlThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zalo URL must be a string');
        $this->plugin()->save($this->scope(), ['zalo_url' => 123]);
    }

    public function testSaveNonHttpsUrlThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Zalo URL must be an https URL');
        $this->plugin()->save($this->scope(), ['zalo_url' => 'http://example.com']);
    }

    public function testSaveNonStringEmailThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Email must be a string');
        $this->plugin()->save($this->scope(), ['email' => 123]);
    }

    public function testSaveInvalidEmailThrows(): void
    {
        $this->enableContactWidget();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Email must be a valid email address');
        $this->plugin()->save($this->scope(), ['email' => 'not-an-email']);
    }

    public function testSaveLabelLengthThrows(): void
    {
        $this->enableContactWidget();
        try {
            $this->plugin()->save($this->scope(), ['label' => '']);
            self::fail('Expected InvalidArgumentException for empty label');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Label must be between 1 and 40 characters', $exception->getMessage());
        }
        try {
            $this->plugin()->save($this->scope(), ['label' => str_repeat('x', 41)]);
            self::fail('Expected InvalidArgumentException for long label');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Label must be between 1 and 40 characters', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ controller settings/public/422 (32-46, 67, 81)

    public function testSettingsEndpointReturnsStats(): void
    {
        $this->enableContactWidget();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $admin = $this->token('admin');

        $result = $this->call('GET', '/api/ext/siro/contact-widget/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        $data = $result['json']['data'] ?? [];
        self::assertSame('Enabled', $data['stats'][0]['value'] ?? null);
        self::assertSame('3', $data['stats'][1]['value'] ?? null);
        self::assertSame('Need help?', $data['stats'][2]['value'] ?? null);

        $empty = $this->call('GET', '/api/ext/siro/contact-widget/admin/settings', [], $this->headers($admin['access'], 'store-b', 'web'));
        self::assertSame(200, $empty['status'], (string) json_encode($empty['json']));
        $emptyData = $empty['json']['data'] ?? [];
        self::assertSame('Disabled', $emptyData['stats'][0]['value'] ?? null);
        self::assertSame('0', $emptyData['stats'][1]['value'] ?? null);
    }

    public function testSaveEndpointInvalidEnabledReturns422(): void
    {
        $this->enableContactWidget();
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/contact-widget/admin/settings', ['enabled' => 'maybe'], $this->headers($admin['access']));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testPublicEndpointReturnsPayload(): void
    {
        $this->enableContactWidget();
        $this->plugin()->save($this->scope(), $this->settingsBody());
        $scopeHeaders = ['X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND'];

        $result = $this->call('GET', '/api/ext/siro/contact-widget/public', [], $scopeHeaders);
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertTrue($result['json']['data']['enabled'] ?? false);
        self::assertSame('https://zalo.me/123456789', $result['json']['data']['links']['zalo'] ?? null);

        $this->plugin()->save($this->scope(), ['enabled' => false]);
        $disabled = $this->call('GET', '/api/ext/siro/contact-widget/public', [], $scopeHeaders);
        self::assertSame(200, $disabled['status'], (string) json_encode($disabled['json']));
        self::assertFalse($disabled['json']['data']['enabled'] ?? true);
        self::assertNull($disabled['json']['data']['links']['zalo']);
    }
}
