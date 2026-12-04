<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\SizeGuide\Extension as SizeGuideExtension;
use App\Extensions\Siro\SizeGuide\SizeGuideService;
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
 * Coverage lane B — Size Guide (siro/size-guide).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionSizeGuideTest: upsert insert/update failure branches,
 * normalize title/columns/rows/note/active coercion arms, decode
 * fallbacks, boolValue string/fallback arms, controller scope-400s +
 * 409, and Extension::config(). Harness copied from
 * ExtensionSizeGuideTest.
 */
final class ExtensionSizeGuideCoverageTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(SizeGuideExtension::class);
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

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'sg-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'sg', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $key ?? ('sg-cov-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => 'sg-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableSizeGuide(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new SizeGuideExtension())->manifest()));
        $service->enable(SizeGuideExtension::id());
        $this->remountRoutes();
    }

    private function remountRoutes(): void
    {
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function chartBody(array $overrides = []): array
    {
        $body = [
            'title' => 'Apparel size guide',
            'columns' => ['Size', 'Chest (cm)', 'Length (cm)'],
            'rows' => [
                ['S', '96', '68'],
                ['M', '102', '70'],
                ['L', '108', '72'],
            ],
            'note' => 'Measurements are approximate; size up for a relaxed fit.',
            'active' => true,
        ];
        return array_merge($body, $overrides);
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): SizeGuideService
    {
        return new SizeGuideService();
    }

    /**
     * Seed a chart row directly, bypassing validation, so states the
     * public flows cannot produce can be staged (empty id, invalid JSON,
     * string/float active, bool cells).
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedRow(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'category_slug' => 'cov-cat',
            'title' => 'Seeded chart',
            'columns_json' => json_encode(['Size', 'Chest'], JSON_THROW_ON_ERROR),
            'rows_json' => json_encode([['S', '96']], JSON_THROW_ON_ERROR),
            'note' => null, 'active' => 1,
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_size_guide_charts')->insert($row);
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

    // ------------------------------------------------------------ upsert failures (101-102, 106, 111, 125, 147)

    public function testUpsertInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enableSizeGuide();
        $this->abortTrigger('cov_trg_sg_ins', 'ext_size_guide_charts', 'BEFORE INSERT');
        try {
            $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Size guide chart could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sg_ins');
        }
    }

    public function testUpsertSavedRowMissingThrows(): void
    {
        $this->enableSizeGuide();
        $this->deleteTrigger('cov_trg_sg_ins_del', 'ext_size_guide_charts', 'AFTER INSERT');
        try {
            $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Size guide chart could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sg_ins_del');
        }
    }

    public function testUpsertEmptyIdRowThrows(): void
    {
        $this->enableSizeGuide();
        // A chart row whose id is the empty string: find() returns it,
        // update() refuses the blank id.
        $this->seedRow(['id' => '', 'category_slug' => 'cov-cat']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Size guide chart could not be saved');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody());
    }

    public function testUpsertUpdateSavedRowMissingThrows(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['category_slug' => 'cov-cat']);
        $this->deleteTrigger('cov_trg_sg_upd_del', 'ext_size_guide_charts', 'AFTER UPDATE');
        try {
            $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['title' => 'Changed title']));
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Size guide chart could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_sg_upd_del');
        }
    }

    // ------------------------------------------------------------ normalize arms (172, 198, 225, 243-244, 247, 251, 264, 267, 271, 301, 306, 309, 402)

    public function testUpsertMissingTitleThrows(): void
    {
        $this->enableSizeGuide();
        $data = $this->chartBody();
        unset($data['title']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('title must be between 1 and 120 characters');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $data);
    }

    public function testUpsertNonListColumnsThrows(): void
    {
        $this->enableSizeGuide();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('columns must be a list of column names');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['columns' => 'Size']));
    }

    public function testUpsertNonListRowsThrows(): void
    {
        $this->enableSizeGuide();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('rows must be a list of arrays');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['rows' => 'S']));
    }

    public function testUpsertNullCellBecomesEmptyString(): void
    {
        $this->enableSizeGuide();
        $saved = $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['rows' => [[null, '96', '68']]]));
        self::assertSame('', $saved['rows'][0][0] ?? null);
        self::assertSame('96', $saved['rows'][0][1] ?? null);
    }

    public function testUpsertNonScalarCellThrows(): void
    {
        $this->enableSizeGuide();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('row cells must be strings or numbers');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['rows' => [[['nested'], '96', '68']]]));
    }

    public function testUpsertLongCellThrows(): void
    {
        $this->enableSizeGuide();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('row cells must be at most 200 characters');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['rows' => [[str_repeat('x', 201), '96', '68']]]));
    }

    public function testUpsertWithoutNoteStoresNull(): void
    {
        $this->enableSizeGuide();
        $data = $this->chartBody();
        unset($data['note']);
        $saved = $this->plugin()->upsert($this->scope(), 'cov-cat', $data);
        self::assertArrayHasKey('note', $saved);
        self::assertNull($saved['note']);
    }

    public function testUpsertNonStringNoteThrows(): void
    {
        $this->enableSizeGuide();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('note must be a string');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['note' => 123]));
    }

    public function testUpsertBlankNoteStoresNull(): void
    {
        $this->enableSizeGuide();
        $saved = $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['note' => '   ']));
        self::assertArrayHasKey('note', $saved);
        self::assertNull($saved['note']);
    }

    public function testUpsertIntegerActiveCoerces(): void
    {
        $this->enableSizeGuide();
        $on = $this->plugin()->upsert($this->scope(), 'cov-on', $this->chartBody(['active' => 1]));
        self::assertTrue($on['active'] ?? false);
        $off = $this->plugin()->upsert($this->scope(), 'cov-off', $this->chartBody(['active' => 0]));
        self::assertFalse($off['active'] ?? true);
    }

    public function testUpsertStringActiveCoerces(): void
    {
        $this->enableSizeGuide();
        $on = $this->plugin()->upsert($this->scope(), 'cov-on', $this->chartBody(['active' => 'true']));
        self::assertTrue($on['active'] ?? false);
        $off = $this->plugin()->upsert($this->scope(), 'cov-off', $this->chartBody(['active' => 'false']));
        self::assertFalse($off['active'] ?? true);
    }

    public function testUpsertJavascriptTitleThrows(): void
    {
        $this->enableSizeGuide();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('title must not contain scripts');
        $this->plugin()->upsert($this->scope(), 'cov-cat', $this->chartBody(['title' => 'javascript:alert(1)']));
    }

    // ------------------------------------------------------------ decode + boolValue fallbacks (360, 376, 381, 386, 414-417, 419-420, 423, 434)

    public function testAdminListDecodesInvalidColumnsAsEmpty(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['columns_json' => 'not-json']);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(1, $rows);
        self::assertSame([], $rows[0]['columns'] ?? null);
    }

    public function testAdminListDecodesInvalidRowsAsEmpty(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['rows_json' => 'not-json']);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(1, $rows);
        self::assertSame([], $rows[0]['rows'] ?? null);
    }

    public function testAdminListSkipsNonListRow(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['rows_json' => json_encode([['S', '96'], 'junk'], JSON_THROW_ON_ERROR)]);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(1, $rows);
        self::assertCount(1, $rows[0]['rows'] ?? []);
        self::assertSame(['S', '96'], $rows[0]['rows'][0] ?? null);
    }

    public function testAdminListDecodesBoolCells(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['rows_json' => json_encode([[true, false, 5]], JSON_THROW_ON_ERROR)]);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(1, $rows);
        self::assertSame(['1', '0', '5'], $rows[0]['rows'][0] ?? null);
    }

    public function testAdminListDecodesStringActive(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['category_slug' => 'cov-yes', 'active' => 'yes']);
        $this->seedRow(['category_slug' => 'cov-no', 'active' => 'no']);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(2, $rows);
        $bySlug = [];
        foreach ($rows as $row) {
            $bySlug[(string) ($row['category_slug'] ?? '')] = $row['active'] ?? null;
        }
        self::assertTrue($bySlug['cov-yes'] ?? false, "String 'yes' reads as active");
        self::assertFalse($bySlug['cov-no'] ?? true, "String 'no' reads as inactive");
    }

    public function testAdminListDecodesFloatActiveAsFalse(): void
    {
        $this->enableSizeGuide();
        // A non-integral REAL survives INTEGER affinity as a float, so
        // boolValue returns null and present() falls back to false.
        $this->seedRow(['active' => 0.5]);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(1, $rows);
        self::assertFalse($rows[0]['active'] ?? true);
    }

    public function testAdminListPresentsNullNote(): void
    {
        $this->enableSizeGuide();
        $this->seedRow(['note' => null]);
        $rows = $this->plugin()->adminList($this->scope());
        self::assertCount(1, $rows);
        self::assertArrayHasKey('note', $rows[0]);
        self::assertNull($rows[0]['note']);
    }

    // ------------------------------------------------------------ controller scope-400s + 409 (25-26, 46, 49-50, 62)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableSizeGuide();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $list = $this->call('GET', '/api/ext/siro/size-guide/admin/charts', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $list['status'], 'adminList without scope: ' . json_encode($list['json']));

        $upsert = $this->call('PUT', '/api/ext/siro/size-guide/admin/charts/cov-cat', $this->chartBody(), $noScope);
        self::assertSame(400, $upsert['status'], 'upsert without scope: ' . json_encode($upsert['json']));

        $public = $this->call('GET', '/api/ext/siro/size-guide/public', [], [], ['category' => 'cov-cat']);
        self::assertSame(400, $public['status'], 'publicChart without scope: ' . json_encode($public['json']));
    }

    public function testUpsertTableFailureReturns409(): void
    {
        $this->enableSizeGuide();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_size_guide_charts');
        $admin = $this->token('admin');
        $result = $this->call('PUT', '/api/ext/siro/size-guide/admin/charts/cov-cat', $this->chartBody(), $this->headers($admin['access']));
        self::assertSame(409, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (76)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new SizeGuideExtension())->config();
        self::assertSame(['max_columns' => 8, 'max_rows' => 50, 'max_note_length' => 300], $config);
    }
}
