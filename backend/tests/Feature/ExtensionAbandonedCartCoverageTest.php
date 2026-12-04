<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AbandonedCart\AbandonedCartService;
use App\Extensions\Siro\AbandonedCart\Extension as AbandonedCartExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CouponStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\ConsentRecordRepository;
use App\Repositories\CouponRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Abandoned Cart (Free, siro/abandoned-cart).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionAbandonedCartTest: defaultScope, listener-failure catch,
 * ensureRecoveryCoupon catch paths, createCoupon rules arms +
 * create-failure rethrow, validateCouponRules arms, snapshot/delivery
 * insert-failure swallows, consent-failure fail-closed, overview
 * recovered carts, controller scope-400s + createCoupon 422s, and
 * Extension::config(). Harness copied from ExtensionAbandonedCartTest.
 */
final class ExtensionAbandonedCartCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AbandonedCartExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->sent = [];
        $sent = &$this->sent;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        Event::flush();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->resetMountedRoutes();
        Container::setInstance(new Container());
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

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'cart-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'cart', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access, ?string $idempotencyKey = null): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('cart-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AbandonedCartExtension())->manifest()));
        $service->enable(AbandonedCartExtension::id());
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

    private function seedCustomer(string $id, string $email, bool $consented): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('customers')->insert(['id' => $id, 'email' => $email, 'name' => 'Lan Test', 'created_at' => $now]);
        Database::table('customer_notification_preferences')->insert([
            'customer_id' => $id, 'transactional_email' => 1, 'marketing_email' => $consented ? 1 : 0,
            'idempotency_key' => null, 'request_fingerprint' => null, 'updated_at' => $now,
        ]);
    }

    private function seedCart(string $id, string $customerId, string $state = 'open'): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('carts')->insert([
            'id' => $id, 'customer_id' => $customerId, 'currency' => 'VND', 'state' => $state,
            'expires_at' => date('Y-m-d H:i:s', time() + 86400), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $totals */
    private function emitAbandoned(string $cartId, string $customerId, array $totals = []): void
    {
        Event::emit('cart.abandoned', [
            'cart_id' => $cartId,
            'customer_id' => $customerId,
            'totals_minor' => $totals === [] ? ['currency' => 'VND', 'total_minor' => 250000, 'lines' => [['name' => 'Silk dress', 'qty' => 1, 'unit_price_minor' => 250000]]] : $totals,
            'at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function realCoupons(): CouponService
    {
        return new CouponService(new CouponStoreAdapter(new CouponRepository()));
    }

    private function realConsent(): ConsentService
    {
        return new ConsentService(new ConsentRecordRepository());
    }

    private function plugin(?ConsentService $consent = null, ?CouponService $coupons = null): AbandonedCartService
    {
        return new AbandonedCartService($consent, $coupons);
    }

    private function seedSnapshot(string $cartId, string $customerId, int $totalMinor = 250000): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_abandoned_cart_snapshots')->insert([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'cart_id' => $cartId, 'customer_id' => $customerId,
            'snapshot_json' => json_encode(['total_minor' => $totalMinor, 'currency' => 'VND', 'lines' => []], JSON_THROW_ON_ERROR),
            'abandoned_at' => date('Y-m-d H:i:s', time() - 3600),
            'created_at' => $now, 'updated_at' => $now,
        ]);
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

    private function dropTrigger(string $name): void
    {
        Database::connection()->exec('DROP TRIGGER IF EXISTS ' . $name);
    }

    // ------------------------------------------------------------ defaultScope + listener catch (71, 82-83)

    public function testDefaultScopeReturnsPlatformScope(): void
    {
        self::assertSame(['store_id' => 'default', 'channel_id' => 'web'], AbandonedCartService::defaultScope());
    }

    public function testListenerFailureDoesNotThrow(): void
    {
        $this->enableFree();
        // NaN cannot be JSON-encoded with JSON_THROW_ON_ERROR, so the
        // snapshot save throws inside handleAbandoned — and the listener
        // swallows it instead of breaking the core scheduler flow.
        $this->plugin()->onCartAbandoned([
            'cart_id' => 'cart-1',
            'customer_id' => null,
            'totals_minor' => ['bad' => NAN],
            'at' => date('Y-m-d H:i:s'),
        ]);
        self::assertCount(0, $this->rows('SELECT * FROM ext_abandoned_cart_snapshots'));
        self::assertCount(0, $this->sent);
    }

    // ------------------------------------------------------------ ensureRecoveryCoupon catch paths (152, 158, 160)

    public function testEnsureRecoveryCouponAllFailureReturnsEmpty(): void
    {
        $this->enableFree();
        // Dropping the coupons table makes every all() call throw: the
        // outer catch runs, the inner re-check throws too, '' is returned.
        $this->dropTable('coupons');
        $code = $this->plugin($this->realConsent(), $this->realCoupons())->ensureRecoveryCoupon('cart-1');
        self::assertSame('', $code);
    }

    public function testEnsureRecoveryCouponCreateFailureReturnsEmpty(): void
    {
        $this->enableFree();
        $this->abortTrigger('cov_trg_ac_coupon_ins', 'coupons', 'BEFORE INSERT');
        try {
            $code = $this->plugin($this->realConsent(), $this->realCoupons())->ensureRecoveryCoupon('cart-1');
        } finally {
            $this->dropTrigger('cov_trg_ac_coupon_ins');
        }
        self::assertSame('', $code, 'All 3 create attempts fail; no coupon is reused');
        self::assertCount(0, $this->rows('SELECT * FROM coupons WHERE code = ?', [AbandonedCartService::recoveryCouponCode('cart-1')]));
    }

    // ------------------------------------------------------------ createCoupon rules arms + rethrow (192, 200, 213-214, 217, 225, 229, 233, 236, 240)

    public function testCreateCouponArrayRules(): void
    {
        $this->enableFree();
        $created = $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon([
            'code' => 'COV-ARR',
            'rules' => ['type' => 'percent', 'value' => 10],
        ]);
        self::assertSame('COV-ARR', $created['code'] ?? null);
    }

    public function testCreateCouponNonObjectRulesThrows(): void
    {
        $this->enableFree();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Coupon rules must be a JSON object');
        $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon(['code' => 'COV-BAD', 'rules' => 123]);
    }

    public function testCreateCouponCreateFailureRethrows(): void
    {
        $this->enableFree();
        $this->abortTrigger('cov_trg_ac_coupon_ins2', 'coupons', 'BEFORE INSERT');
        try {
            $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon(['code' => 'COV-NEW']);
            self::fail('Expected the store failure to propagate');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('cov-abort', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ac_coupon_ins2');
        }
    }

    public function testCreateCouponBadCurrencyThrows(): void
    {
        $this->enableFree();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Coupon currency is invalid');
        $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon([
            'code' => 'COV-CUR', 'rules' => ['currency' => 'USDD'],
        ]);
    }

    public function testCreateCouponBadLimitThrows(): void
    {
        $this->enableFree();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Coupon usage_limit must be a non-negative integer');
        $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon([
            'code' => 'COV-LIM', 'rules' => ['usage_limit' => -1],
        ]);
    }

    public function testCreateCouponBadTypeThrows(): void
    {
        $this->enableFree();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Coupon type is unsupported');
        $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon([
            'code' => 'COV-TYP', 'rules' => ['type' => 'bogus'],
        ]);
    }

    public function testCreateCouponBadValueThrows(): void
    {
        $this->enableFree();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Coupon value is invalid');
        $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon([
            'code' => 'COV-VAL', 'rules' => ['type' => 'percent', 'value' => 101],
        ]);
    }

    public function testCreateCouponBadDateThrows(): void
    {
        $this->enableFree();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Coupon ends_at is invalid');
        $this->plugin($this->realConsent(), $this->realCoupons())->createCoupon([
            'code' => 'COV-DAT', 'rules' => ['ends_at' => 'not-a-date'],
        ]);
    }

    // ------------------------------------------------------------ snapshot / delivery swallows (275, 302)

    public function testSnapshotInsertFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->abortTrigger('cov_trg_ac_snap_ins', 'ext_abandoned_cart_snapshots', 'BEFORE INSERT');
        try {
            $this->plugin()->onCartAbandoned([
                'cart_id' => 'cart-1', 'customer_id' => null,
                'totals_minor' => ['currency' => 'VND', 'total_minor' => 100000, 'lines' => []],
                'at' => date('Y-m-d H:i:s'),
            ]);
        } finally {
            $this->dropTrigger('cov_trg_ac_snap_ins');
        }
        self::assertCount(0, $this->rows('SELECT * FROM ext_abandoned_cart_snapshots'));
    }

    public function testDeliveryInsertFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedCart('cart-1', 'cust-1');
        // The reminder mail is sent, but recording the delivery aborts —
        // the failure is swallowed and the flow completes normally.
        $this->abortTrigger('cov_trg_ac_del_ins', 'ext_abandoned_cart_deliveries', 'BEFORE INSERT');
        try {
            $this->emitAbandoned('cart-1', 'cust-1');
        } finally {
            $this->dropTrigger('cov_trg_ac_del_ins');
        }
        self::assertCount(1, $this->sent, 'The reminder mail was still sent');
        self::assertCount(0, $this->rows('SELECT * FROM ext_abandoned_cart_deliveries'));
        self::assertCount(1, $this->rows('SELECT * FROM ext_abandoned_cart_snapshots'));
    }

    // ------------------------------------------------------------ consent fail-closed (312, 314)

    public function testConsentFailureSendsNothing(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedCart('cart-1', 'cust-1');
        // ConsentService unresolvable: hasMarketingConsent catches the
        // resolver throw and treats the customer as unconsented.
        Container::getInstance()->instance(ConsentService::class, new \stdClass());
        try {
            $this->plugin(null, $this->realCoupons())->onCartAbandoned([
                'cart_id' => 'cart-1', 'customer_id' => 'cust-1',
                'totals_minor' => ['currency' => 'VND', 'total_minor' => 250000, 'lines' => []],
                'at' => date('Y-m-d H:i:s'),
            ]);
        } finally {
            Container::setInstance(new Container());
        }
        self::assertCount(1, $this->rows('SELECT * FROM ext_abandoned_cart_snapshots'), 'Snapshot is still kept');
        self::assertCount(0, $this->sent, 'No mail without a readable consent answer');
    }

    // ------------------------------------------------------------ overview recovered carts (348-350)

    public function testOverviewCountsRecoveredCarts(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedCart('cart-1', 'cust-1', 'converted');
        $this->seedSnapshot('cart-1', 'cust-1', 250000);
        $this->seedCart('cart-2', 'cust-1', 'open');
        $this->seedSnapshot('cart-2', 'cust-1', 100000);
        $overview = $this->plugin()->overview($this->scope());
        $stats = [];
        foreach ($overview['stats'] ?? [] as $stat) {
            $stats[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertSame(2, $stats['Abandoned carts'] ?? null);
        self::assertSame(1, $stats['Recovered carts'] ?? null);
        self::assertSame(250000, $stats['Recovered revenue (minor)'] ?? null);
    }

    // ------------------------------------------------------------ controller scope-400s + 422s (25-26, 35-36, 45-46, 69-70, 74)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $authOnly = ['Authorization' => 'Bearer ' . $admin['access']];

        $overview = $this->call('GET', '/api/ext/siro/abandoned-cart/admin/overview', [], $authOnly);
        self::assertSame(400, $overview['status'], 'overview without scope: ' . json_encode($overview['json']));

        $snapshots = $this->call('GET', '/api/ext/siro/abandoned-cart/admin/snapshots', [], $authOnly);
        self::assertSame(400, $snapshots['status'], 'snapshots without scope: ' . json_encode($snapshots['json']));

        $deliveries = $this->call('GET', '/api/ext/siro/abandoned-cart/admin/deliveries', [], $authOnly);
        self::assertSame(400, $deliveries['status'], 'deliveries without scope: ' . json_encode($deliveries['json']));
    }

    public function testCreateCouponInvalidCodeReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/abandoned-cart/coupons', ['code' => 'x'], $this->headers($admin['access']));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testCreateCouponTableFailureReturns422(): void
    {
        $this->enableFree();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('coupons');
        $admin = $this->token('admin');
        $result = $this->call('POST', '/api/ext/siro/abandoned-cart/coupons', ['code' => 'COV-TBL'], $this->headers($admin['access']));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('Coupon could not be created', (string) ($result['json']['message'] ?? ''));
    }

    // ------------------------------------------------------------ Extension::config() (88)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new AbandonedCartExtension())->config();
        self::assertSame(['coupon_percent_off' => 10, 'coupon_valid_days' => 7, 'coupon_usage_limit' => 1], $config);
    }
}
