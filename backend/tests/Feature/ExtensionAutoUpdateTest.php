<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ExtensionAutoUpdateCommand;
use App\Extension\ExtensionRegistry;
use App\Models\Extension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\EcosystemCatalogService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\Schema;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Opt-in auto-update: schema/model flag, admin HTTP toggle, and the scheduled
 * command that only updates opted-in free published compatible plugins.
 */
final class ExtensionAutoUpdateTest extends TestCase
{
    private Router $router;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        ExtensionRegistry::reset();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testMigrationAndModelExposeAutoUpdateDefaultingToFalse(): void
    {
        self::assertTrue(Schema::hasColumn('extensions', 'auto_update'));

        $created = Extension::create([
            'id' => 'siro/schema-check',
            'version' => '1.0.0',
            'state' => 'discovered',
            'manifest_json' => '{}',
            'auto_update' => true,
        ]);
        self::assertInstanceOf(Extension::class, $created);

        $stored = Extension::query()->where('id', 'siro/schema-check')->first();
        self::assertInstanceOf(Extension::class, $stored);
        self::assertTrue($stored->auto_update === true);

        $default = Extension::create([
            'id' => 'siro/default-check',
            'version' => '1.0.0',
            'state' => 'discovered',
            'manifest_json' => '{}',
        ]);
        self::assertInstanceOf(Extension::class, $default);
        self::assertFalse($default->auto_update === true);
    }

    public function testAdminToggleValidatesPermissionsBodyAndPersistsOnlyTheFlag(): void
    {
        self::assertSame(401, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa', 'enabled' => true])['status']);
        self::assertSame(403, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa', 'enabled' => true], $this->headers('viewer') + ['Idempotency-Key' => 'viewer-toggle'])['status']);

        $admin = $this->headers('admin');
        self::assertSame(422, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa', 'enabled' => true], $admin)['status']);
        self::assertSame(422, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'Bad/ID', 'enabled' => true], $admin + ['Idempotency-Key' => 'bad-id'])['status']);
        self::assertSame(422, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa'], $admin + ['Idempotency-Key' => 'missing-enabled'])['status']);
        self::assertSame(422, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa', 'enabled' => 'yes'], $admin + ['Idempotency-Key' => 'non-bool'])['status']);
        self::assertSame(404, $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/not-real', 'enabled' => true], $admin + ['Idempotency-Key' => 'unknown-id'])['status']);

        $list = $this->call('GET', '/api/admin/extensions', [], $admin);
        self::assertSame(200, $list['status']);
        self::assertFalse($this->listedItem($list['json'], 'siro/product-qa')['auto_update']);

        $on = $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa', 'enabled' => true], $admin + ['Idempotency-Key' => 'auto-on']);
        self::assertSame(200, $on['status']);
        self::assertSame(['id' => 'siro/product-qa', 'auto_update' => true], $on['json']['data']);

        $row = Extension::query()->where('id', 'siro/product-qa')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertTrue($row->auto_update === true);
        self::assertSame('discovered', $row->state);

        $listOn = $this->call('GET', '/api/admin/extensions', [], $admin);
        self::assertTrue($this->listedItem($listOn['json'], 'siro/product-qa')['auto_update']);

        $off = $this->call('POST', '/api/admin/extensions/auto-update', ['id' => 'siro/product-qa', 'enabled' => false], $admin + ['Idempotency-Key' => 'auto-off']);
        self::assertSame(200, $off['status']);
        self::assertSame(false, $off['json']['data']['auto_update']);

        $row->refresh();
        self::assertFalse($row->auto_update === true);
        self::assertSame('discovered', $row->state);
    }

    public function testCommandUpdatesOptedInFreePluginAndSkipsProFailedAndIncompatible(): void
    {
        $lifecycle = new ExtensionLifecycleService(ExtensionDiscovery::classes($this->base()));
        $this->installWithVersion($lifecycle, 'siro/product-qa', '1.0.0');
        $this->installWithVersion($lifecycle, 'siro/email-capture-popup', '1.0.0');
        $this->installWithVersion($lifecycle, 'siro/contact-widget', '1.0.0');
        $this->installWithVersion($lifecycle, 'siro/size-guide', '1.0.0');

        $lifecycle->disable('siro/product-qa');
        $lifecycle->disable('siro/email-capture-popup');
        $lifecycle->disable('siro/contact-widget');
        $failed = Extension::query()->where('id', 'siro/size-guide')->first();
        self::assertInstanceOf(Extension::class, $failed);
        $failed->setAttribute('state', 'failed');
        $failed->save();

        foreach (['siro/product-qa', 'siro/email-capture-popup', 'siro/contact-widget', 'siro/size-guide'] as $id) {
            $lifecycle->setAutoUpdate($id, true);
        }

        $payload = $this->baseCatalog();
        foreach ($payload['items'] as &$item) {
            $id = is_array($item) ? ($item['id'] ?? null) : null;
            if ($id === 'siro/product-qa') {
                $item['latest_version'] = '1.1.0';
            } elseif ($id === 'siro/email-capture-popup') {
                $item['edition'] = 'pro';
                $item['license_required'] = true;
                $item['latest_version'] = '2.0.0';
            } elseif ($id === 'siro/contact-widget') {
                $item['latest_version'] = '1.1.0';
                $item['min_core'] = '^99.0';
            }
        }
        unset($item);

        $summary = $this->runCommand($this->tempCatalog($payload), []);

        self::assertFalse($summary['dry_run']);
        self::assertSame(3, $summary['checked']);
        self::assertSame(1, $summary['candidates']);
        self::assertSame([['id' => 'siro/product-qa', 'from' => '1.0.0', 'to' => '1.0.0', 'state' => 'disabled']], $summary['updated']);
        self::assertSame('pro_or_licensed', $summary['skipped']['siro/email-capture-popup']);
        self::assertSame('incompatible', $summary['skipped']['siro/contact-widget']);
        self::assertArrayNotHasKey('siro/size-guide', $summary['skipped']);
        self::assertSame([], $summary['failed']);

        $updated = Extension::query()->where('id', 'siro/product-qa')->first();
        self::assertInstanceOf(Extension::class, $updated);
        self::assertSame('1.0.0', $updated->version);
        self::assertSame('disabled', $updated->state);
        self::assertTrue($updated->auto_update === true);

        $pro = Extension::query()->where('id', 'siro/email-capture-popup')->first();
        self::assertInstanceOf(Extension::class, $pro);
        self::assertSame('1.0.0', $pro->version);

        $incompatible = Extension::query()->where('id', 'siro/contact-widget')->first();
        self::assertInstanceOf(Extension::class, $incompatible);
        self::assertSame('1.0.0', $incompatible->version);

        $stillFailed = Extension::query()->where('id', 'siro/size-guide')->first();
        self::assertInstanceOf(Extension::class, $stillFailed);
        self::assertSame('1.0.0', $stillFailed->version);
        self::assertSame('failed', $stillFailed->state);
    }

    public function testCommandDryRunReportsCandidatesWithoutWriting(): void
    {
        $lifecycle = new ExtensionLifecycleService(ExtensionDiscovery::classes($this->base()));
        $this->installWithVersion($lifecycle, 'siro/product-qa', '1.0.0');
        $lifecycle->disable('siro/product-qa');
        $lifecycle->setAutoUpdate('siro/product-qa', true);

        $payload = $this->baseCatalog();
        foreach ($payload['items'] as &$item) {
            if (is_array($item) && ($item['id'] ?? null) === 'siro/product-qa') {
                $item['latest_version'] = '1.1.0';
            }
        }
        unset($item);

        $before = Extension::query()->where('id', 'siro/product-qa')->first();
        self::assertInstanceOf(Extension::class, $before);
        $before->setAttribute('updated_at', '2000-01-01 00:00:00');
        $before->save();

        $summary = $this->runCommand($this->tempCatalog($payload), ['--dry-run']);

        self::assertTrue($summary['dry_run']);
        self::assertSame(1, $summary['candidates']);
        self::assertSame(['siro/product-qa'], $summary['would_update']);
        self::assertSame([], $summary['updated']);

        $row = Extension::query()->where('id', 'siro/product-qa')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('1.0.0', $row->version);
        self::assertSame('disabled', $row->state);
        self::assertSame('2000-01-01 00:00:00', $row->updated_at);
    }

    private function installWithVersion(ExtensionLifecycleService $lifecycle, string $id, string $version): void
    {
        $target = null;
        foreach ($lifecycle->discover() as $manifest) {
            if ($manifest->id === $id) {
                $target = $manifest;
                break;
            }
        }
        self::assertNotNull($target);
        $lifecycle->install($target);
        $row = Extension::query()->where('id', $id)->first();
        self::assertInstanceOf(Extension::class, $row);
        $row->setAttribute('version', $version);
        $row->save();
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $args
     * @return array<string, mixed>
     */
    private function runCommand(string $catalogPath, array $args): array
    {
        ob_start();
        $exit = (new ExtensionAutoUpdateCommand($this->base(), $catalogPath))->run($args);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function base(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseCatalog(): array
    {
        $raw = file_get_contents($this->base() . '/resources/ecosystem/catalog.json');
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function tempCatalog(array $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'siro-auto-update-');
        self::assertIsString($path);
        file_put_contents($path, json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    private function listedItem(array $json, string $id): array
    {
        $items = $json['data'] ?? [];
        self::assertIsArray($items);
        foreach ($items as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $id) {
                return $item;
            }
        }
        self::fail('Extension not listed: ' . $id);
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $role): array
    {
        $email = 'auto-update-' . $role . '-' . bin2hex(random_bytes(4)) . '@shop.test';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => $role, 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');

        return ['Authorization' => 'Bearer ' . $tokens->access, 'X-Store-Id' => 'default', 'X-Channel-Id' => 'default', 'X-Locale' => 'en', 'X-Currency' => 'VND'];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: array<string, mixed>}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $e) {
            $response = $e->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        $decoded = json_decode($output, true);

        return ['status' => $response->statusCode(), 'json' => is_array($decoded) ? $decoded : []];
    }
}

