<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\EmailCapturePopup\EmailCaptureController;
use App\Extensions\Siro\EmailCapturePopup\EmailCaptureService;
use App\Extensions\Siro\EmailCapturePopup\Extension as EmailCaptureExtension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Coupon\Contracts\CouponStore;
use App\Modules\Customer\Contracts\CustomerReader;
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
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Email Capture Popup (siro/email-capture-popup).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionEmailCapturePopupTest: subscribe insert/save failure
 * branches, welcome-coupon retry exhaustion, controller scope-400s +
 * subscribe 500 + createCoupon 422, X-Session-Id header fallback,
 * actor() fallbacks, container resolver guards, and
 * Extension::config(). Harness copied from
 * ExtensionEmailCapturePopupTest.
 */
final class ExtensionEmailCapturePopupCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sentMail = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(EmailCaptureExtension::class);
        ExtensionRegistry::reset();
        MailTemplateRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
        $sent = &$this->sentMail;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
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
        $email = 'popup-cov-' . $role . '-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'popup', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('popup-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function publicHeaders(string $store = 'default', string $channel = 'web', ?string $idempotencyKey = null, ?string $sessionId = null): array
    {
        $headers = [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('popup-cov-pub-' . bin2hex(random_bytes(6))),
        ];
        if ($sessionId !== null) {
            $headers['X-Session-Id'] = $sessionId;
        }
        return $headers;
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'popup-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePopup(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new EmailCaptureExtension())->manifest()));
        $service->enable(EmailCaptureExtension::id());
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

    private function optInSession(string $sessionId): void
    {
        $res = $this->call('POST', '/api/consent/marketing', ['marketing' => true], ['X-Session-Id' => $sessionId, 'Idempotency-Key' => 'consent-cov-' . bin2hex(random_bytes(6))]);
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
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

    private function anonReader(): CustomerReader
    {
        return new class implements CustomerReader {
            /** @return array<string, mixed>|null */
            public function find(string $id): ?array { return null; }
            /** @return array<string, mixed>|null */
            public function findByEmail(string $email): ?array { return null; }
            /** @return array<string, mixed>|null */
            public function address(string $customerId, string $addressId): ?array { return null; }
        };
    }

    private function plugin(?CouponService $coupons = null): EmailCaptureService
    {
        return new EmailCaptureService($this->realConsent(), $coupons ?? $this->realCoupons(), $this->anonReader());
    }

    /**
     * Seed a subscriber row directly.
     * @param array<string, mixed> $overrides
     * @return string The row id.
     */
    private function seedSubscriber(array $overrides = []): string
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'email' => 'seed-' . bin2hex(random_bytes(4)) . '@test.local',
            'customer_id' => null, 'source' => 'popup', 'coupon_code' => null,
            'consented_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ], $overrides);
        Database::table('ext_email_capture_subscribers')->insert($row);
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
    private function directCall(EmailCaptureController $controller, string $method, Request $request): array
    {
        $response = $controller->{$method}($request);
        self::assertInstanceOf(Response::class, $response);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    // ------------------------------------------------------------ subscribe failures (110, 121, 134)

    public function testSubscribeInsertFailureRethrowsWhenNoWinner(): void
    {
        $this->enablePopup();
        $this->abortTrigger('cov_trg_ec_ins', 'ext_email_capture_subscribers', 'BEFORE INSERT');
        try {
            $this->plugin()->subscribe($this->scope(), 'cov-' . bin2hex(random_bytes(4)) . '@test.local', 'popup', null);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Subscriber could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ec_ins');
        }
    }

    public function testSubscribeSavedRowMissingThrows(): void
    {
        $this->enablePopup();
        $this->deleteTrigger('cov_trg_ec_ins_del', 'ext_email_capture_subscribers', 'AFTER INSERT');
        try {
            $this->plugin()->subscribe($this->scope(), 'cov-' . bin2hex(random_bytes(4)) . '@test.local', 'popup', null);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('Subscriber could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_ec_ins_del');
        }
    }

    // ------------------------------------------------------------ welcome-coupon retry exhaustion (243-244, 247)

    public function testSubscribeCouponCreateFailureStillSubscribes(): void
    {
        $this->enablePopup();
        $session = 'popup-cov-coupon-' . bin2hex(random_bytes(6));
        $this->optInSession($session);
        $email = 'cov-coupon-' . bin2hex(random_bytes(4)) . '@test.local';
        // Every coupon insert aborts: all 3 welcome-coupon attempts fail
        // and createWelcomeCoupon returns null; the subscriber is still
        // stored with consented_at set and no coupon code.
        $this->abortTrigger('cov_trg_ec_coupon_ins', 'coupons', 'BEFORE INSERT');
        try {
            $result = $this->plugin()->subscribe($this->scope(), $email, 'popup', $session);
        } finally {
            $this->dropTrigger('cov_trg_ec_coupon_ins');
        }
        self::assertSame('', $result['coupon_code'] ?? null, 'No coupon after 3 failed attempts');
        self::assertNotSame('', $result['consented_at'] ?? '');
        self::assertFalse((bool) ($result['already_subscribed'] ?? true));
        $rows = Database::table('ext_email_capture_subscribers')->where('email', $email)->get();
        self::assertCount(1, $rows);
    }

    // ------------------------------------------------------------ controller scope-400s (57-58, 81-82, 102-103, 113-114, 128-129)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enablePopup();
        $admin = $this->token('admin');
        $noScope = $this->noScopeHeaders($admin['access']);

        $config = $this->call('GET', '/api/ext/siro/email-capture-popup/public', [], []);
        self::assertSame(400, $config['status'], 'publicConfig without scope: ' . json_encode($config['json']));

        $subscribeNoScope = $this->call('POST', '/api/ext/siro/email-capture-popup/subscribe', ['email' => 'cov2@test.local', 'source' => 'popup'], ['Idempotency-Key' => 'cov-noscope-' . bin2hex(random_bytes(6))]);
        self::assertSame(400, $subscribeNoScope['status'], 'subscribe without scope: ' . json_encode($subscribeNoScope['json']));

        $stats = $this->call('GET', '/api/ext/siro/email-capture-popup/admin/stats', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $stats['status'], 'stats without scope: ' . json_encode($stats['json']));

        $list = $this->call('GET', '/api/ext/siro/email-capture-popup/admin/subscribers', [], ['Authorization' => 'Bearer ' . $admin['access']]);
        self::assertSame(400, $list['status'], 'subscribers without scope: ' . json_encode($list['json']));

        $delete = $this->call('DELETE', '/api/ext/siro/email-capture-popup/admin/subscribers/cov-id-1', [], $noScope);
        self::assertSame(400, $delete['status'], 'deleteSubscriber without scope: ' . json_encode($delete['json']));
    }

    // ------------------------------------------------------------ X-Session-Id header fallback (77)

    public function testSubscribeSessionIdHeaderFallback(): void
    {
        $this->enablePopup();
        $session = 'popup-cov-hdr-' . bin2hex(random_bytes(6));
        $this->optInSession($session);
        $email = 'cov-hdr-' . bin2hex(random_bytes(4)) . '@test.local';
        // No session_id in the body: the controller falls back to the
        // X-Session-Id header, consent resolves, coupon + mail follow.
        $res = $this->call(
            'POST',
            '/api/ext/siro/email-capture-popup/subscribe',
            ['email' => $email, 'source' => 'popup'],
            $this->publicHeaders('default', 'web', null, $session)
        );
        self::assertSame(201, $res['status'], (string) json_encode($res['json']));
        self::assertNotSame('', $res['json']['data']['coupon_code'] ?? '');
        self::assertTrue((bool) ($res['json']['data']['mail_sent'] ?? false));
        self::assertCount(1, $this->sentMail);
    }

    // ------------------------------------------------------------ subscribe 500 (88-89)

    public function testSubscribeTableFailureReturns500(): void
    {
        $this->enablePopup();
        // Drop before any HTTP activity in this test so the table is not locked.
        $this->dropTable('ext_email_capture_subscribers');
        $res = $this->call('POST', '/api/ext/siro/email-capture-popup/subscribe', ['email' => 'cov@test.local', 'source' => 'popup'], $this->publicHeaders());
        self::assertSame(500, $res['status'], (string) json_encode($res['json']));
    }

    // ------------------------------------------------------------ createCoupon 422 (167-168)

    public function testCreateCouponStoreFailureReturns422(): void
    {
        $this->enablePopup();
        $store = new class implements CouponStore {
            /** @return array<int, array<string, mixed>> */
            public function all(): array { return []; }
            /** @param array<string, mixed> $data @return array<string, mixed> */
            public function create(array $data): array { throw new \InvalidArgumentException('cov coupon store failed'); }
            public function disable(string $id): bool { return false; }
            /** @param array<string, mixed> $data */
            public function update(string $id, array $data): bool { return false; }
        };
        $controller = new EmailCaptureController(null, new CouponService($store));
        $request = new Request('POST', '/api/ext/siro/email-capture-popup/coupons', [], $this->headers($this->token('admin')['access']), ['code' => 'COV10', 'rules' => '{}'], '127.0.0.1');
        $result = $this->directCall($controller, 'createCoupon', $request);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('cov coupon store failed', (string) ($result['json']['message'] ?? ''));
    }

    // ------------------------------------------------------------ actor() fallbacks (217-219, 222)

    public function testDeleteActorFallsBackToUserId(): void
    {
        $this->enablePopup();
        $id = $this->seedSubscriber();
        $admin = $this->token('admin');
        $controller = new EmailCaptureController($this->plugin(), $this->realCoupons());
        $request = new Request('DELETE', '/api/ext/siro/email-capture-popup/admin/subscribers/' . $id, [], $this->headers($admin['access']), [], '127.0.0.1');
        $request->setParams(['id' => $id]);
        $request->setUser(['id' => 42]);
        $result = $this->directCall($controller, 'deleteSubscriber', $request);
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertCount(0, Database::table('ext_email_capture_subscribers')->where('id', $id)->get());
    }

    public function testDeleteActorDefaultsToAdmin(): void
    {
        $this->enablePopup();
        $id = $this->seedSubscriber();
        $admin = $this->token('admin');
        $controller = new EmailCaptureController($this->plugin(), $this->realCoupons());
        $request = new Request('DELETE', '/api/ext/siro/email-capture-popup/admin/subscribers/' . $id, [], $this->headers($admin['access']), [], '127.0.0.1');
        $request->setParams(['id' => $id]);
        $result = $this->directCall($controller, 'deleteSubscriber', $request);
        self::assertSame(200, $result['status'], (string) json_encode($result['json']));
        self::assertCount(0, Database::table('ext_email_capture_subscribers')->where('id', $id)->get());
    }

    // ------------------------------------------------------------ container resolver guards (227-229, 236-238, 245-247)

    public function testContainerCouponServiceUnresolvableThrows(): void
    {
        $this->enablePopup();
        Container::getInstance()->instance(CouponService::class, new \stdClass());
        try {
            new EmailCaptureController();
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('CouponService could not be resolved', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    public function testContainerConsentServiceUnresolvableThrows(): void
    {
        $this->enablePopup();
        $container = Container::getInstance();
        $container->instance(CouponService::class, $this->realCoupons());
        $container->instance(ConsentService::class, new \stdClass());
        try {
            new EmailCaptureController();
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('ConsentService could not be resolved', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    public function testContainerCustomerReaderUnresolvableThrows(): void
    {
        $this->enablePopup();
        $container = Container::getInstance();
        $container->instance(CouponService::class, $this->realCoupons());
        $container->instance(ConsentService::class, $this->realConsent());
        $container->instance(CustomerReader::class, new \stdClass());
        try {
            new EmailCaptureController();
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertSame('CustomerReader could not be resolved', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    // ------------------------------------------------------------ Extension::config() (85)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new EmailCaptureExtension())->config();
        self::assertSame([
            'default_delay_ms' => 8000,
            'default_coupon_enabled' => true,
            'default_coupon_percent' => 10,
            'default_active' => true,
        ], $config);
    }
}
