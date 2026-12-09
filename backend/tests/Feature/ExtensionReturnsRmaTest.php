<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ReturnsRma\Extension as ReturnsRmaExtension;
use App\Extensions\Siro\ReturnsRma\ReturnsRmaService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/returns-rma: guest-safe create (order number + email verified
 * against the scoped core order), status lookup, validation, return
 * window, duplicate guard, admin auth + state machine, scope
 * isolation, settings, packaging/QIT and lifecycle.
 */
final class ExtensionReturnsRmaTest extends TestCase
{
    private const BASE = '/api/ext/siro/returns-rma';

    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ReturnsRmaExtension::class);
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

    private function token(string $role = 'viewer'): string
    {
        $email = 'rma-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'rma', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
    }

    /** @return array<string, string> */
    private function headers(?string $access = null, string $store = 'default', string $channel = 'web'): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'rma-' . bin2hex(random_bytes(6)),
        ];
        if ($access !== null) {
            $headers['Authorization'] = 'Bearer ' . $access;
        }
        return $headers;
    }

    private function enableReturnsRma(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ReturnsRmaExtension())->manifest()));
        $service->enable(ReturnsRmaExtension::id());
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

    /** @param array{store?: string, channel?: string, daysAgo?: int, customerId?: string|null} $opts */
    private function seedOrder(string $id, string $number, ?string $guestEmail, array $opts = []): void
    {
        Database::table('orders')->insert([
            'id' => $id,
            'number' => $number,
            'customer_id' => $opts['customerId'] ?? null,
            'guest_email' => $guestEmail,
            'state' => 'delivered',
            'store_id' => $opts['store'] ?? 'default',
            'channel_id' => $opts['channel'] ?? 'web',
            'currency' => 'VND',
            'subtotal_minor' => 100000,
            'grand_total_minor' => 100000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s', time() - ($opts['daysAgo'] ?? 2) * 86400),
        ]);
    }

    private function seedCustomer(string $id, string $email): void
    {
        Database::table('customers')->insert([
            'id' => $id,
            'email' => $email,
            'name' => 'Lan Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function createBody(array $overrides = []): array
    {
        return array_merge([
            'order_number' => 'ORD-1001',
            'email' => 'guest@example.com',
            'reason' => 'damaged',
            'items' => [['name' => 'Blue shirt', 'qty' => 1]],
            'note' => 'Box arrived crushed',
        ], $overrides);
    }

    /** Create one request through the public endpoint and return its data. @return array<string, mixed> */
    private function createRequest(array $overrides = [], string $store = 'default', string $channel = 'web'): array
    {
        $response = $this->call('POST', self::BASE . '/public/requests', $this->createBody($overrides), $this->headers(null, $store, $channel));
        self::assertSame(201, $response['status'], (string) json_encode($response['json']));
        self::assertIsArray($response['json']);
        self::assertIsArray($response['json']['data']);
        return $response['json']['data'];
    }

    /** The public create route throttles at 10/min (production behaviour,
     * asserted by the 429 this suite hit before this helper existed);
     * clearing the limiter files simulates the window passing, exactly
     * like TestCase::setUp does between tests. */
    private function clearRateLimits(): void
    {
        foreach (glob($this->basePath() . '/storage/rate_limit/*.json') ?: [] as $rateFile) {
            @unlink($rateFile);
        }
    }

    /** Admin queue rows for a scope. @return list<array<string, string>> */
    private function queueRows(string $admin, string $store = 'default', string $channel = 'web'): array
    {
        $response = $this->call('GET', self::BASE . '/admin/requests', [], $this->headers($admin, $store, $channel));
        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
        self::assertIsArray($response['json']);
        return $response['json']['data']['table']['rows'];
    }

    public function testManifestAndMigrationDeclareScopedReturnsRma(): void
    {
        self::assertContains(ReturnsRmaExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new ReturnsRmaExtension())->manifest();
        self::assertSame('siro/returns-rma', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['returns-rma:read', 'returns-rma:manage'], $manifest['capabilities']);
        self::assertSame(['returns-rma:manage'], $manifest['permissions']);
        self::assertSame(['migrations/20261206000001_create_ext_returns_rma.php'], $manifest['migrations']);
        self::assertSame(['my-account', 'footer'], $manifest['slots']['storefront']);
        self::assertSame(
            ['admin/overview', 'admin/requests', 'admin/settings'],
            array_column($manifest['admin']['panels'], 'endpoint')
        );

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/ReturnsRma/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/returns-rma', $package['id'] ?? null);
        self::assertSame(['my-account', 'footer'], $package['slots']['storefront'] ?? null);
        self::assertSame($manifest['migrations'], $package['migrations'] ?? null);

        $this->enableReturnsRma();
        foreach (['ext_returns_rma_requests', 'ext_returns_rma_events', 'ext_returns_rma_settings'] as $table) {
            $statement = Database::connection()->query(
                "SELECT store_id, channel_id FROM {$table} LIMIT 0"
            );
            self::assertNotFalse($statement, $table);
            self::assertSame(2, $statement->columnCount(), $table);
        }
    }

    public function testGuestCreateAndStatusLookup(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');

        $public = $this->call('GET', self::BASE . '/public', [], $this->headers());
        self::assertSame(200, $public['status']);
        self::assertIsArray($public['json']);
        self::assertTrue($public['json']['data']['enabled']);
        self::assertSame(30, $public['json']['data']['return_window_days']);
        self::assertSame(ReturnsRmaService::REASONS, $public['json']['data']['reasons']);

        $created = $this->createRequest();
        self::assertMatchesRegularExpression('/^RMA-[A-Z2-9]{10}$/', (string) $created['rma_code']);
        self::assertSame('requested', $created['state']);
        self::assertSame('ORD-1001', $created['order_number']);
        self::assertSame('damaged', $created['reason']);
        self::assertSame([['name' => 'Blue shirt', 'qty' => 1]], $created['items']);
        // The public payload never echoes the email or internal ids.
        self::assertArrayNotHasKey('email', $created);
        self::assertArrayNotHasKey('id', $created);
        self::assertArrayNotHasKey('email_hash', $created);

        $status = $this->call('POST', self::BASE . '/public/status', [
            'rma_code' => strtolower((string) $created['rma_code']),
            'email' => 'Guest@Example.com',
        ], $this->headers());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertIsArray($status['json']);
        self::assertSame('requested', $status['json']['data']['state']);

        // Wrong email and unknown code are the same generic 404.
        $wrongEmail = $this->call('POST', self::BASE . '/public/status', [
            'rma_code' => $created['rma_code'],
            'email' => 'someone-else@example.com',
        ], $this->headers());
        $unknownCode = $this->call('POST', self::BASE . '/public/status', [
            'rma_code' => 'RMA-XXXXXXXXXX',
            'email' => 'guest@example.com',
        ], $this->headers());
        self::assertSame(404, $wrongEmail['status']);
        self::assertSame(404, $unknownCode['status']);
        self::assertIsArray($wrongEmail['json']);
        self::assertIsArray($unknownCode['json']);
        self::assertSame($wrongEmail['json']['message'], $unknownCode['json']['message']);
    }

    public function testVerificationFailuresAreGenericAndStoreNothing(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $this->seedOrder('ord-2', 'ORD-2002', 'guest@example.com', ['store' => 'store-b']);

        $cases = [
            'wrong email' => ['email' => 'someone-else@example.com'],
            'unknown order' => ['order_number' => 'ORD-9999'],
            'other store order' => ['order_number' => 'ORD-2002'],
        ];
        $messages = [];
        foreach ($cases as $label => $override) {
            $response = $this->call(
                'POST',
                self::BASE . '/public/requests',
                $this->createBody($override),
                $this->headers()
            );
            self::assertSame(422, $response['status'], $label);
            self::assertIsArray($response['json']);
            $messages[] = $response['json']['message'];
        }
        self::assertSame(
            ['No order matches that number and email'],
            array_values(array_unique($messages))
        );
        $rows = Database::select('SELECT id FROM ext_returns_rma_requests', []);
        self::assertSame([], $rows);
    }

    public function testAccountOrderVerifiesByCustomerEmailAndFreeTextItems(): void
    {
        $this->enableReturnsRma();
        $this->seedCustomer('cust-1', 'lan@example.com');
        $this->seedOrder('ord-1', 'ORD-1001', null, ['customerId' => 'cust-1']);

        $created = $this->createRequest([
            'email' => 'lan@example.com',
            'reason' => 'size',
            'items' => "Blue shirt (M)\nRed hat",
        ]);
        self::assertSame(
            [['name' => 'Blue shirt (M)', 'qty' => 1], ['name' => 'Red hat', 'qty' => 1]],
            $created['items']
        );

        $admin = $this->token('admin');
        $rows = $this->queueRows($admin);
        self::assertCount(1, $rows);
        $detail = $this->call('GET', self::BASE . '/admin/requests/' . $rows[0]['id'], [], $this->headers($admin));
        self::assertSame(200, $detail['status']);
        self::assertIsArray($detail['json']);
        self::assertSame('cust-1', $detail['json']['data']['customer_id']);
        self::assertTrue($detail['json']['data']['verified']);
        self::assertCount(1, $detail['json']['data']['events']);
    }

    public function testValidationRejectsBadReasonItemsAndEmail(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');

        $cases = [
            ['reason' => 'bored'],
            ['reason' => ''],
            ['email' => 'not-an-email'],
            ['order_number' => ''],
            ['items' => []],
            ['items' => ''],
            ['items' => [['name' => '', 'qty' => 1]]],
            ['items' => [['name' => 'Shirt', 'qty' => 0]]],
            ['items' => [['name' => 'Shirt', 'qty' => 1000]]],
            ['items' => array_fill(0, 21, 'Shirt')],
            ['items' => [42]],
            ['note' => str_repeat('x', 2001)],
        ];
        foreach ($cases as $index => $override) {
            if ($index === 9) {
                $this->clearRateLimits();
            }
            $response = $this->call(
                'POST',
                self::BASE . '/public/requests',
                $this->createBody($override),
                $this->headers()
            );
            self::assertSame(422, $response['status'], 'Expected 422 for ' . (string) json_encode($override));
        }
        $rows = Database::select('SELECT id FROM ext_returns_rma_requests', []);
        self::assertSame([], $rows);

        // Every allowlisted reason is accepted (one order each so the
        // duplicate guard does not interfere).
        $this->clearRateLimits();
        foreach (ReturnsRmaService::REASONS as $index => $reason) {
            $number = 'ORD-300' . $index;
            $this->seedOrder('ord-r' . $index, $number, 'guest@example.com');
            $created = $this->createRequest(['order_number' => $number, 'reason' => $reason]);
            self::assertSame($reason, $created['reason']);
        }
    }

    public function testReturnWindowAndDuplicateGuard(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-old', 'ORD-1001', 'guest@example.com', ['daysAgo' => 40]);

        $expired = $this->call('POST', self::BASE . '/public/requests', $this->createBody(), $this->headers());
        self::assertSame(422, $expired['status']);
        self::assertIsArray($expired['json']);
        self::assertStringContainsString('return window', (string) $expired['json']['message']);

        // Widening the window in settings lets the same order through.
        $admin = $this->token('admin');
        $saved = $this->call('PUT', self::BASE . '/admin/settings', ['return_window_days' => 60], $this->headers($admin));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        $created = $this->createRequest();

        $duplicate = $this->call('POST', self::BASE . '/public/requests', $this->createBody(), $this->headers());
        self::assertSame(422, $duplicate['status']);
        self::assertIsArray($duplicate['json']);
        self::assertStringContainsString((string) $created['rma_code'], (string) $duplicate['json']['message']);

        // Closing the open request frees the order for a new one.
        $rows = $this->queueRows($admin);
        $closed = $this->call('POST', self::BASE . '/admin/requests/' . $rows[0]['id'] . '/transition', [
            'action' => 'close',
            'note' => 'Handled in store',
        ], $this->headers($admin));
        self::assertSame(200, $closed['status'], (string) json_encode($closed['json']));
        $again = $this->createRequest();
        self::assertNotSame($created['rma_code'], $again['rma_code']);
    }

    public function testAdminAuthMatrixAndStateMachine(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $created = $this->createRequest();

        $noAuth = $this->call('GET', self::BASE . '/admin/requests', [], $this->headers());
        self::assertSame(401, $noAuth['status']);
        $viewer = $this->token('viewer');
        $denied = $this->call('GET', self::BASE . '/admin/requests', [], $this->headers($viewer));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $rows = $this->queueRows($admin);
        self::assertCount(1, $rows);
        self::assertSame($created['rma_code'], $rows[0]['rma_code']);
        self::assertSame('guest@example.com', $rows[0]['email']);
        self::assertSame('Yes', $rows[0]['verified']);
        $id = $rows[0]['id'];

        $transition = fn (string $action, string $note = ''): array => $this->call(
            'POST',
            self::BASE . '/admin/requests/' . $id . '/transition',
            ['action' => $action, 'note' => $note],
            $this->headers($admin)
        );

        // Illegal jumps out of `requested`.
        self::assertSame(422, $transition('receive')['status']);
        self::assertSame(422, $transition('refund')['status']);
        self::assertSame(422, $transition('explode')['status']);
        self::assertSame(422, $transition('reject')['status'], 'reject needs a reason');

        $approved = $transition('approve', 'Send it back');
        self::assertSame(200, $approved['status'], (string) json_encode($approved['json']));
        self::assertIsArray($approved['json']);
        self::assertSame('approved', $approved['json']['data']['state']);
        self::assertNotNull($approved['json']['data']['decided_at']);
        self::assertSame('Send it back', $approved['json']['data']['admin_note']);
        self::assertSame(422, $transition('approve')['status'], 'approve twice');
        self::assertSame(422, $transition('refund')['status'], 'refund before received');

        $received = $transition('receive');
        self::assertSame(200, $received['status']);
        self::assertIsArray($received['json']);
        self::assertSame('received', $received['json']['data']['state']);
        self::assertNotNull($received['json']['data']['received_at']);

        $refunded = $transition('refund');
        self::assertSame(200, $refunded['status']);
        self::assertIsArray($refunded['json']);
        self::assertSame('refunded', $refunded['json']['data']['state']);
        self::assertNotNull($refunded['json']['data']['refunded_at']);

        $closed = $transition('close');
        self::assertSame(200, $closed['status']);
        self::assertIsArray($closed['json']);
        self::assertSame('closed', $closed['json']['data']['state']);
        self::assertNotNull($closed['json']['data']['closed_at']);
        self::assertSame(422, $transition('close')['status'], 'closed is terminal');
        self::assertSame(422, $transition('approve')['status'], 'closed is terminal');

        $detail = $this->call('GET', self::BASE . '/admin/requests/' . $id, [], $this->headers($admin));
        self::assertSame(200, $detail['status']);
        self::assertIsArray($detail['json']);
        // submitted + approve + receive + refund + close
        self::assertCount(5, $detail['json']['data']['events']);

        $overview = $this->call('GET', self::BASE . '/admin/overview', [], $this->headers($admin));
        self::assertSame(200, $overview['status']);
        self::assertIsArray($overview['json']);
        $stats = array_column($overview['json']['data']['stats'], 'value', 'label');
        self::assertSame(0, $stats['Open requests']);
        self::assertSame(1, $stats['Closed']);
    }

    public function testRejectShowsReasonOnStatusLookup(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $created = $this->createRequest(['reason' => 'change-of-mind']);

        $admin = $this->token('admin');
        $rows = $this->queueRows($admin);
        $rejected = $this->call('POST', self::BASE . '/admin/requests/' . $rows[0]['id'] . '/transition', [
            'action' => 'reject',
            'note' => 'Final-sale item',
        ], $this->headers($admin));
        self::assertSame(200, $rejected['status'], (string) json_encode($rejected['json']));

        $status = $this->call('POST', self::BASE . '/public/status', [
            'rma_code' => $created['rma_code'],
            'email' => 'guest@example.com',
        ], $this->headers());
        self::assertSame(200, $status['status']);
        self::assertIsArray($status['json']);
        self::assertSame('rejected', $status['json']['data']['state']);
        self::assertSame('Final-sale item', $status['json']['data']['rejection_reason']);
    }

    public function testScopeIsolation(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $created = $this->createRequest();

        $admin = $this->token('admin');
        $rows = $this->queueRows($admin);
        $id = $rows[0]['id'];

        // Another store/channel sees an empty queue and absent ids.
        self::assertSame([], $this->queueRows($admin, 'store-b', 'web'));
        self::assertSame([], $this->queueRows($admin, 'default', 'mobile'));
        $detail = $this->call('GET', self::BASE . '/admin/requests/' . $id, [], $this->headers($admin, 'store-b', 'web'));
        self::assertSame(404, $detail['status']);
        $transition = $this->call('POST', self::BASE . '/admin/requests/' . $id . '/transition', [
            'action' => 'approve',
        ], $this->headers($admin, 'store-b', 'web'));
        self::assertSame(404, $transition['status']);

        // Status lookup is scoped too.
        $status = $this->call('POST', self::BASE . '/public/status', [
            'rma_code' => $created['rma_code'],
            'email' => 'guest@example.com',
        ], $this->headers(null, 'store-b', 'web'));
        self::assertSame(404, $status['status']);

        // Settings are independent per scope.
        $this->call('PUT', self::BASE . '/admin/settings', [
            'return_window_days' => 14,
            'instructions' => 'Store A instructions',
        ], $this->headers($admin));
        $other = $this->call('GET', self::BASE . '/admin/settings', [], $this->headers($admin, 'store-b', 'web'));
        self::assertSame(200, $other['status']);
        self::assertIsArray($other['json']);
        self::assertSame(30, $other['json']['data']['return_window_days']);
        self::assertSame('', $other['json']['data']['instructions']);
        $mine = $this->call('GET', self::BASE . '/public', [], $this->headers());
        self::assertIsArray($mine['json']);
        self::assertSame('Store A instructions', $mine['json']['data']['instructions']);
        self::assertSame(14, $mine['json']['data']['return_window_days']);
    }

    public function testSettingsValidationPartialUpdateAndDisable(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $admin = $this->token('admin');

        foreach ([0, 366, -1] as $window) {
            $response = $this->call('PUT', self::BASE . '/admin/settings', [
                'return_window_days' => $window,
            ], $this->headers($admin));
            self::assertSame(422, $response['status'], 'window ' . $window);
        }
        $badEnabled = $this->call('PUT', self::BASE . '/admin/settings', ['enabled' => 'maybe'], $this->headers($admin));
        self::assertSame(422, $badEnabled['status']);

        // Partial update keeps the other fields; replay is idempotent.
        $saved = $this->call('PUT', self::BASE . '/admin/settings', ['instructions' => 'Use the prepaid label'], $this->headers($admin));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));
        self::assertIsArray($saved['json']);
        self::assertSame(30, $saved['json']['data']['return_window_days']);
        self::assertTrue($saved['json']['data']['enabled']);
        self::assertArrayHasKey('table', $saved['json']['data']);
        $replay = $this->call('PUT', self::BASE . '/admin/settings', ['instructions' => 'Use the prepaid label'], $this->headers($admin));
        self::assertIsArray($replay['json']);
        self::assertSame($saved['json']['data']['id'], $replay['json']['data']['id']);

        $disabled = $this->call('PUT', self::BASE . '/admin/settings', ['enabled' => false], $this->headers($admin));
        self::assertSame(200, $disabled['status']);
        $public = $this->call('GET', self::BASE . '/public', [], $this->headers());
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['enabled']);
        $create = $this->call('POST', self::BASE . '/public/requests', $this->createBody(), $this->headers());
        self::assertSame(422, $create['status']);
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $headers = $this->headers();
        unset($headers['Idempotency-Key']);
        $response = $this->call('POST', self::BASE . '/public/requests', $this->createBody(), $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/ReturnsRma';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'returns-rma-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableReturnsRma();
        $this->seedOrder('ord-1', 'ORD-1001', 'guest@example.com');
        $this->createRequest();
        $admin = $this->token('admin');

        $lifecycle = $this->service();
        $lifecycle->disable(ReturnsRmaExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', self::BASE . '/admin/requests', [], $this->headers($admin));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', self::BASE . '/public', [], $this->headers());
        self::assertSame(404, $publicGone['status']);
        $health = $this->call('GET', '/health/live');
        self::assertSame(200, $health['status']);

        $lifecycle->uninstall(ReturnsRmaExtension::id(), true);
        foreach (['ext_returns_rma_requests', 'ext_returns_rma_events', 'ext_returns_rma_settings'] as $table) {
            $tables = Database::connection()
                ->query("SELECT name FROM sqlite_master WHERE type='table' AND name='{$table}'")
                ->fetchAll(\PDO::FETCH_COLUMN);
            self::assertSame([], $tables, $table);
        }
        $orders = Database::connection()
            ->query("SELECT name FROM sqlite_master WHERE type='table' AND name='orders'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['orders'], $orders);
    }
}
