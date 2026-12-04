<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\StoreLocator\Extension as StoreLocatorExtension;
use App\Extensions\Siro\StoreLocator\StoreLocatorController;
use App\Extensions\Siro\StoreLocator\StoreLocatorService;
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
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Store Locator (siro/store-locator).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionStoreLocatorTest: create/update/delete failure branches,
 * normalize/text/coordinate/active coercion arms, present() null and
 * string fallbacks, controller scope-400s + 409s + direct-call 422,
 * public-row null projections, and Extension::config(). Harness copied
 * from ExtensionStoreLocatorTest.
 */
final class ExtensionStoreLocatorCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        // Loads Extension.php, which requires the self-contained src/ classes.
        class_exists(StoreLocatorExtension::class);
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

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed}
     */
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
        $email = 'locator-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'locator', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web', ?string $key = null): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $key ?? ('locator-cov-' . bin2hex(random_bytes(6))),
        ];
        if ($access !== null && $access !== '') {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'locator-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableStoreLocator(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new StoreLocatorExtension())->manifest()));
        $service->enable(StoreLocatorExtension::id());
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
    private function locationBody(string $name = 'Siro Flagship'): array
    {
        return [
            'name' => $name,
            'address' => '123 Nguyen Hue',
            'city' => 'Ho Chi Minh City',
            'phone' => '+84 28 1234 5678',
            'hours' => 'Mon-Sat 09:00-21:00',
            'latitude' => 10.7769,
            'longitude' => 106.7009,
            'active' => true,
        ];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): StoreLocatorService
    {
        return new StoreLocatorService();
    }

    /**
     * Seed a location row directly, bypassing validation, so states the
     * public flows cannot produce can be staged (non-numeric latitude,
     * string/NULL active, empty name).
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'name' => 'Seeded Store', 'address' => '1 Test Street', 'city' => 'Ho Chi Minh City',
            'phone' => null, 'hours' => null, 'latitude' => null, 'longitude' => null,
            'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_store_locations')->insert($row);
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

    /** @return array{status: int, json: mixed} */
    private function directCall(StoreLocatorController $controller, string $method, Request $request): array
    {
        $response = $controller->{$method}($request);
        self::assertInstanceOf(Response::class, $response);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    // ------------------------------------------------------------ create failures (98-99, 103, 108)

    public function testCreateInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableStoreLocator();
        $this->abortTrigger('cov_trg_loc_ins', 'ext_store_locations', 'BEFORE INSERT');
        try {
            $this->plugin()->create($this->scope(), $this->locationBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Store location could not be created', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_loc_ins');
        }
    }

    public function testCreateSavedRowMissingThrows(): void
    {
        $this->enableStoreLocator();
        $this->deleteTrigger('cov_trg_loc_ins_del', 'ext_store_locations', 'AFTER INSERT');
        try {
            $this->plugin()->create($this->scope(), $this->locationBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Store location could not be created', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_loc_ins_del');
        }
    }

    // ------------------------------------------------------------ update / delete guards (124, 158, 171)

    public function testUpdateBlankIdThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Store location id is required');
        $this->plugin()->update($this->scope(), '   ', ['name' => 'Nope']);
    }

    public function testUpdateSavedRowMissingThrows(): void
    {
        $this->enableStoreLocator();
        $id = $this->seedRow();
        $this->deleteTrigger('cov_trg_loc_upd_del', 'ext_store_locations', 'AFTER UPDATE');
        try {
            $this->plugin()->update($this->scope(), $id, ['name' => 'Renamed Store']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Store location could not be updated', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_loc_upd_del');
        }
    }

    public function testDeleteBlankIdThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Store location id is required');
        $this->plugin()->delete($this->scope(), '');
    }

    // ------------------------------------------------------------ normalize fallbacks (219, 248-249, 269, 385)

    public function testUpdateWithoutActiveKeepsCurrentValue(): void
    {
        $this->enableStoreLocator();
        $id = $this->seedRow(['active' => 1]);
        $updated = $this->plugin()->update($this->scope(), $id, ['name' => 'Renamed Store']);
        self::assertNotNull($updated);
        self::assertSame('Renamed Store', $updated['name'] ?? null);
        self::assertTrue($updated['active'] ?? false, 'Active falls back to the current row value');
    }

    public function testUpdateMissingNameWithEmptyCurrentThrows(): void
    {
        $this->enableStoreLocator();
        $id = $this->seedRow();
        Database::table('ext_store_locations')->where('id', $id)->update(['name' => '']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('name is required');
        $this->plugin()->update($this->scope(), $id, ['city' => 'Ha Noi']);
    }

    public function testUpdateWithoutPhoneOnPhonelessRowReturnsNull(): void
    {
        $this->enableStoreLocator();
        $id = $this->seedRow(['phone' => null]);
        $updated = $this->plugin()->update($this->scope(), $id, ['name' => 'Renamed Store']);
        self::assertNotNull($updated);
        self::assertArrayHasKey('phone', $updated);
        self::assertNull($updated['phone'], 'No phone in data and none on the row: null');
    }

    public function testUpdateWithNoChangesOnCoordinateFreeRowIsNoop(): void
    {
        $this->enableStoreLocator();
        $id = $this->seedRow(['latitude' => null, 'longitude' => null]);
        $before = $this->plugin()->listAll($this->scope());
        self::assertCount(1, $before);
        $updated = $this->plugin()->update($this->scope(), $id, []);
        self::assertNotNull($updated);
        self::assertSame($before[0]['updated_at'] ?? null, $updated['updated_at'] ?? null, 'Unchanged update is a no-op');
        self::assertArrayHasKey('latitude', $updated);
        self::assertNull($updated['latitude']);
        self::assertArrayHasKey('longitude', $updated);
        self::assertNull($updated['longitude']);
    }

    // ------------------------------------------------------------ text / optional-text coercions (275, 281, 289, 292, 296, 300)

    public function testCreateNonStringNameThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('name must be a string');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['name' => 123]));
    }

    public function testCreateShortNameThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('name must be between 2 and 120 characters');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['name' => 'x']));
    }

    public function testCreateNullPhoneReturnsNull(): void
    {
        $this->enableStoreLocator();
        $created = $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['phone' => null]));
        self::assertArrayHasKey('phone', $created);
        self::assertNull($created['phone']);
    }

    public function testCreateNonStringPhoneThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('phone must be a string');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['phone' => 123]));
    }

    public function testCreateBlankPhoneReturnsNull(): void
    {
        $this->enableStoreLocator();
        $created = $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['phone' => '   ']));
        self::assertArrayHasKey('phone', $created);
        self::assertNull($created['phone']);
    }

    public function testCreateLongPhoneThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('phone must be at most 40 characters');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['phone' => str_repeat('9', 41)]));
    }

    // ------------------------------------------------------------ coordinate coercions (311-313, 317, 320, 324)

    public function testCreateBlankLatitudeStringReturnsNull(): void
    {
        $this->enableStoreLocator();
        $created = $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['latitude' => '   ', 'longitude' => null]));
        self::assertArrayHasKey('latitude', $created);
        self::assertNull($created['latitude']);
        self::assertArrayHasKey('longitude', $created);
        self::assertNull($created['longitude']);
    }

    public function testCreateArrayLatitudeThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('latitude must be a number');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['latitude' => [10.5]]));
    }

    public function testCreateNonNumericLatitudeThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('latitude must be a number');
        // The HTTP validator rejects this first; the service arm needs a direct call.
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['latitude' => 'north']));
    }

    public function testCreateOutOfRangeLatitudeThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('latitude must be between -90 and 90');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['latitude' => 200]));
    }

    // ------------------------------------------------------------ active coercions (354, 359, 362)

    public function testCreateIntegerActiveCoerces(): void
    {
        $this->enableStoreLocator();
        $created = $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['active' => 0]));
        self::assertFalse($created['active'] ?? true);
    }

    public function testCreateStringActiveCoerces(): void
    {
        $this->enableStoreLocator();
        $on = $this->plugin()->create($this->scope(), array_merge($this->locationBody('String On'), ['active' => 'true']));
        self::assertTrue($on['active'] ?? false);
        $off = $this->plugin()->create($this->scope(), array_merge($this->locationBody('String Off'), ['active' => 'false']));
        self::assertFalse($off['active'] ?? true);
    }

    // ------------------------------------------------------------ idempotency key (395, 398) + plain text (409)

    public function testCreateEmptyIdempotencyKeyGeneratesRandomId(): void
    {
        $this->enableStoreLocator();
        $created = $this->plugin()->create($this->scope(), $this->locationBody(), '');
        self::assertNotSame('', $created['id'] ?? '');
        self::assertSame(26, strlen((string) ($created['id'] ?? '')));
    }

    public function testCreateInvalidIdempotencyKeyThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency-Key is invalid');
        $this->plugin()->create($this->scope(), $this->locationBody(), 'bad key!');
    }

    public function testCreateJavascriptNameThrows(): void
    {
        $this->enableStoreLocator();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('name must not contain scripts');
        $this->plugin()->create($this->scope(), array_merge($this->locationBody(), ['name' => 'javascript:alert(1)']));
    }

    // ------------------------------------------------------------ present() fallbacks (337, 345, 457-458, 460, 475)

    public function testListActivePresentsCoordinateFreeRow(): void
    {
        $this->enableStoreLocator();
        $this->seedRow(['latitude' => null, 'longitude' => null]);
        $rows = $this->plugin()->listActive($this->scope());
        self::assertCount(1, $rows);
        self::assertArrayHasKey('latitude', $rows[0]);
        self::assertNull($rows[0]['latitude']);
        self::assertArrayHasKey('longitude', $rows[0]);
        self::assertNull($rows[0]['longitude']);
    }

    public function testListPresentsNonNumericLatitudeAsNull(): void
    {
        $this->enableStoreLocator();
        $this->seedRow(['latitude' => 'abc', 'longitude' => 'def']);
        $rows = $this->plugin()->listAll($this->scope());
        self::assertCount(1, $rows);
        self::assertArrayHasKey('latitude', $rows[0]);
        self::assertNull($rows[0]['latitude']);
        self::assertArrayHasKey('longitude', $rows[0]);
        self::assertNull($rows[0]['longitude']);
    }

    public function testListPresentsStringActiveAsBool(): void
    {
        $this->enableStoreLocator();
        $this->seedRow(['active' => 'yes']);
        $rows = $this->plugin()->listAll($this->scope());
        self::assertCount(1, $rows);
        self::assertTrue($rows[0]['active'] ?? false, "String 'yes' reads as active");
    }

    public function testListPresentsNonScalarActiveAsFalse(): void
    {
        $this->enableStoreLocator();
        // The active column is NOT NULL, so NULL cannot be seeded; a
        // non-integral REAL (0.5) survives INTEGER affinity as a float
        // and reaches the boolFromRow fallback.
        $this->seedRow(['active' => 0.5]);
        $rows = $this->plugin()->listAll($this->scope());
        self::assertCount(1, $rows);
        self::assertFalse($rows[0]['active'] ?? true, 'Non-scalar active reads as inactive');
    }

    public function testListPresentsPhonelessRow(): void
    {
        $this->enableStoreLocator();
        $this->seedRow(['phone' => null, 'hours' => null]);
        $rows = $this->plugin()->listAll($this->scope());
        self::assertCount(1, $rows);
        self::assertArrayHasKey('phone', $rows[0]);
        self::assertNull($rows[0]['phone']);
        self::assertArrayHasKey('hours', $rows[0]);
        self::assertNull($rows[0]['hours']);
    }

    // ------------------------------------------------------------ controller scope-400s (25-26, 41-42, 65, 92, 110-111)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableStoreLocator();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $public = $this->call('GET', '/api/ext/siro/store-locator/public', [], []);
        self::assertSame(400, $public['status'], 'publicList without scope: ' . json_encode($public['json']));

        $adminList = $this->call('GET', '/api/ext/siro/store-locator/admin', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $adminList['status'], 'adminList without scope: ' . json_encode($adminList['json']));

        $create = $this->call('POST', '/api/ext/siro/store-locator/admin', $this->locationBody(), $noScope);
        self::assertSame(400, $create['status'], 'adminCreate without scope: ' . json_encode($create['json']));

        $update = $this->call('PUT', '/api/ext/siro/store-locator/admin/cov-id-1', ['name' => 'Renamed'], $noScope);
        self::assertSame(400, $update['status'], 'adminUpdate without scope: ' . json_encode($update['json']));

        $delete = $this->call('DELETE', '/api/ext/siro/store-locator/admin/cov-id-1', [], $noScope);
        self::assertSame(400, $delete['status'], 'adminDelete without scope: ' . json_encode($delete['json']));
    }

    // ------------------------------------------------------------ controller 409s (68-69, 95-96, 114-115)

    public function testAdminCreateTableFailureReturns409(): void
    {
        $this->enableStoreLocator();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_store_locations');
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/store-locator/admin', $this->locationBody(), $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    public function testAdminUpdateTableFailureReturns409(): void
    {
        $this->enableStoreLocator();
        $this->dropTable('ext_store_locations');
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/store-locator/admin/cov-id-1', ['name' => 'Renamed'], $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    public function testAdminDeleteTableFailureReturns409(): void
    {
        $this->enableStoreLocator();
        $this->dropTable('ext_store_locations');
        $admin = $this->token('admin');
        $result = $this->call('DELETE', '/api/ext/siro/store-locator/admin/cov-id-1', [], $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ controller direct-call 422 (112-113)

    public function testAdminDeleteEmptyIdReturns422(): void
    {
        $this->enableStoreLocator();
        $admin = $this->token('admin');
        $controller = new StoreLocatorController();
        // No route param: param('id', '') yields '', the service throws
        // InvalidArgumentException and the controller maps it to 422.
        $request = new Request('DELETE', '/api/ext/siro/store-locator/admin/', [], $this->headers($admin['access']), [], '127.0.0.1');
        $result = $this->directCall($controller, 'adminDelete', $request);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ public-row null projections (149, 163)

    public function testPublicListProjectsNullPhoneAndCoordinates(): void
    {
        $this->enableStoreLocator();
        $admin = $this->token('admin');
        $body = $this->locationBody('Minimal Store');
        unset($body['phone'], $body['hours'], $body['latitude'], $body['longitude']);
        $created = $this->call('POST', '/api/ext/siro/store-locator/admin', $body, $this->headers($admin['access']));
        self::assertSame(200, $created['status'], (string) json_encode($created['json']));
        $public = $this->call('GET', '/api/ext/siro/store-locator/public', [], $this->headers());
        self::assertSame(200, $public['status'], (string) json_encode($public['json']));
        self::assertCount(1, $public['json']['data'] ?? []);
        $row = $public['json']['data'][0];
        self::assertArrayHasKey('phone', $row);
        self::assertNull($row['phone']);
        self::assertArrayHasKey('latitude', $row);
        self::assertNull($row['latitude']);
        self::assertArrayHasKey('longitude', $row);
        self::assertNull($row['longitude']);
        self::assertSame('Minimal Store', $row['name'] ?? null);
    }

    // ------------------------------------------------------------ Extension::config() (73)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new StoreLocatorExtension())->config();
        self::assertSame(['default_label' => 'Stores', 'slot' => 'footer'], $config);
    }
}
