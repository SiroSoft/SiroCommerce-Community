<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AbandonedCart\Extension as AbandonedCartExtension;
use App\Extensions\Siro\AbandonedCartPro\AbandonedCartProService;
use App\Extensions\Siro\AbandonedCartPro\Extension as AbandonedCartProExtension;
use App\Models\Cart;
use App\Modules\Ai\Application\AiSuggestionService;
use App\Modules\Ai\Contracts\AiAuditWriter;
use App\Modules\Ai\Contracts\AiCostLedger;
use App\Modules\Ai\Contracts\AiSuggestionGateway;
use App\Modules\Ai\Contracts\AiSuggestionRequest;
use App\Modules\Ai\Contracts\AiSuggestionResult;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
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
 * Coverage lane B — Abandoned Cart Pro (siro/abandoned-cart-pro).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionAbandonedCartProTest / AbandonedCartProDueScanTest: step
 * defaults, saveStep/saveSegment race branches, onDueTick scope
 * failure, processSnapshot skip branches, SMS default body, AI copy
 * success path + aiCopies listing, consent/AI resolver guards, claim
 * retry branches, controller scope-400s + list endpoints, and
 * Extension::config(). Harness copied from ExtensionAbandonedCartProTest
 * (same license setup, fake mail, installBoth/enableBoth).
 */
final class ExtensionAbandonedCartProCoverageTest extends TestCase
{
    private const ENV_KEYS = [
        'EXTENSION_LICENSE_PUBLIC_KEY',
        'EXTENSION_LICENSE_PUBLIC_KEY_FILE',
        'EXTENSION_LICENSE_FILE',
        'EXTENSION_LICENSE_STORE_FILE',
    ];

    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    /** @var array<string, string> */
    private array $originalEnv = [];

    private string $tempDir = '';

    private int $licenseCounter = 0;

    /** @var \OpenSSLAsymmetricKey */
    private mixed $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(AbandonedCartExtension::class);
        class_exists(AbandonedCartProExtension::class);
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

        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $_ENV)) {
                $env = $_ENV[$key];
                $this->originalEnv[$key] = is_scalar($env) ? (string) $env : '';
            }
            $this->setEnv($key, null);
        }
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-cart-pro-cov-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'Unable to generate RSA key pair for Pro tests');
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        $this->privateKey = $key;
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $details['key']);
        $this->activateLicense();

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
        foreach (self::ENV_KEYS as $key) {
            if (array_key_exists($key, $this->originalEnv)) {
                $this->setEnv($key, $this->originalEnv[$key]);
            } else {
                $this->setEnv($key, null);
            }
        }
        if (is_dir($this->tempDir)) {
            foreach (glob($this->tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) @unlink($file);
            @rmdir($this->tempDir);
        }
        parent::tearDown();
    }

    private function activateLicense(): void
    {
        $now = time();
        $payload = [
            'license_id' => 'lic_cart_pro',
            'customer_id' => 'cust_cart_pro',
            'edition' => 'pro',
            'extensions' => ['siro/abandoned-cart-pro'],
            'features' => ['abandoned-cart.pro'],
            'issued_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 3600),
            'not_before' => gmdate('Y-m-d\\TH:i:s\\Z', $now - 3600),
            'expires_at' => gmdate('Y-m-d\\TH:i:s\\Z', $now + 3600),
            'grace_days' => 30,
        ];
        $canonical = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = '';
        self::assertTrue(openssl_sign($canonical, $signature, $this->privateKey, OPENSSL_ALGO_SHA256));
        $license = json_encode(
            ['payload' => $payload, 'signature' => base64_encode($signature)],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $this->licenseCounter++;
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'active-' . $this->licenseCounter . '.json';
        self::assertNotFalse(file_put_contents($file, $license));
        $this->setEnv('EXTENSION_LICENSE_FILE', $file);
    }

    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key]);
            putenv($key);
            return;
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(\App\Modules\Extension\Application\ExtensionRouteLoader::class))->getProperty('mounted');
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
        $query = [];
        if (str_contains($path, '?')) {
            [$path, $queryString] = explode('?', $path, 2);
            parse_str($queryString, $query);
        }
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
        $email = 'pro-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'pro', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('pro-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'pro-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function installBoth(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new AbandonedCartExtension())->manifest()));
        $service->install(ExtensionManifest::fromArray((new AbandonedCartProExtension())->manifest()));
    }

    private function enableBoth(): void
    {
        $service = $this->service();
        $service->enable(AbandonedCartExtension::id());
        $service->enable(AbandonedCartProExtension::id());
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

    private function scope(?string $tenantId = null): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND', $tenantId);
    }

    private function plugin(): AbandonedCartProService
    {
        return new AbandonedCartProService();
    }

    private function seedCustomer(string $id, string $email, bool $consented, string $name = 'Lan Test'): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('customers')->insert(['id' => $id, 'email' => $email, 'name' => $name, 'created_at' => $now]);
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

    /** Seed a consented cart AND run the free step-1 reminder. Returns the cart id. */
    private function seedAbandonedWithFreeReminder(string $cartId = 'cart-1'): string
    {
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedCart($cartId, 'cust-1');
        Event::emit('cart.abandoned', [
            'cart_id' => $cartId,
            'customer_id' => 'cust-1',
            'totals_minor' => ['currency' => 'VND', 'total_minor' => 250000, 'lines' => [['name' => 'Silk dress', 'qty' => 1, 'unit_price_minor' => 250000]]],
            'at' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        self::assertCount(1, $this->sent, 'free step-1 reminder must have been sent');
        return $cartId;
    }

    /**
     * Seed a free snapshot row directly (bypasses the cart.abandoned event)
     * so edge states can be staged without a free step-1 delivery.
     * @param array<string, mixed> $overrides
     */
    private function seedSnapshot(array $overrides = []): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_abandoned_cart_snapshots')->insert(array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'cart_id' => 'cart-1', 'customer_id' => 'cust-1',
            'snapshot_json' => json_encode(['total_minor' => 250000, 'currency' => 'VND', 'lines' => []], JSON_THROW_ON_ERROR),
            'abandoned_at' => date('Y-m-d H:i:s', time() - 3600),
            'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
    }

    /** Seed a free step-1 delivery row directly (marks freeStepSent true). */
    private function seedFreeDelivery(string $cartId): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_abandoned_cart_deliveries')->insert([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'cart_id' => $cartId, 'signal' => 'abandoned_cart', 'step' => 1,
            'sent_at' => $now, 'idempotency_key' => 'cov-free-1-' . $cartId, 'created_at' => $now,
        ]);
    }

    /**
     * Seed a Pro delivery row directly (claim or final).
     * @param array<string, mixed> $overrides
     */
    private function seedProDelivery(array $overrides = []): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_abandoned_cart_pro_deliveries')->insert(array_merge([
            'id' => Ids::new(),
            'store_id' => 'default', 'channel_id' => 'web',
            'cart_id' => 'cart-1', 'step_number' => 2, 'channel' => 'email',
            'signal' => 'abandoned_cart', 'status' => AbandonedCartProService::CLAIM_STATUS,
            'sent_at' => null,
            'idempotency_key' => AbandonedCartProService::proIdempotencyKey('cart-1', 2, 'email'),
            'created_at' => $now,
        ], $overrides));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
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

    /** @return array{status: int, json: mixed} */
    private function saveStepViaHttp(string $access, array $body, ?string $key = null): array
    {
        return $this->call('POST', '/api/ext/siro/abandoned-cart-pro/admin/steps', $body, $this->headers($access, $key));
    }

    /** @return array{status: int, json: mixed} */
    private function runStepsViaHttp(string $access, ?string $key = null): array
    {
        return $this->call('POST', '/api/ext/siro/abandoned-cart-pro/admin/steps/run', [], $this->headers($access, $key));
    }

    /** @return array{0: AiSuggestionGateway, 1: AiCostLedger, 2: AiAuditWriter} */
    private function fakeAiParts(): array
    {
        $gateway = new class implements AiSuggestionGateway {
            public function suggest(AiSuggestionRequest $request): AiSuggestionResult
            {
                return new AiSuggestionResult('available', ['subject' => 'Cov AI subject', 'body' => 'Cov AI body, coupon {coupon_code}'], ['provider' => 'cov-test', 'model' => 'cov-model']);
            }
        };
        $costs = new class implements AiCostLedger {
            public function remainingMinor(string $tenantId): int { return 1000000; }
            public function reserveMinor(string $tenantId, int $amountMinor): bool { return true; }
        };
        $audit = new class implements AiAuditWriter {
            /** @param array<string, mixed> $metadata */
            public function record(string $tenantId, string $actorId, string $task, string $status, array $metadata = []): void {}
        };
        return [$gateway, $costs, $audit];
    }

    /** A real AiSuggestionService wired to controllable fakes. */
    private function fakeAiService(): AiSuggestionService
    {
        [$gateway, $costs, $audit] = $this->fakeAiParts();
        return new AiSuggestionService($gateway, $costs, $audit);
    }

    // ------------------------------------------------------------ steps (91-93, 95, 157)

    public function testStepsReturnsDefaultsWhenNoneConfigured(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $steps = $this->plugin()->steps($this->scope());
        self::assertCount(2, $steps);
        self::assertSame(2, $steps[0]['step_number'] ?? null);
        self::assertSame(24, $steps[0]['delay_hours'] ?? null);
        self::assertSame('email', $steps[0]['channel'] ?? null);
        self::assertTrue($steps[0]['active'] ?? false);
        self::assertSame(3, $steps[1]['step_number'] ?? null);
        self::assertSame(72, $steps[1]['delay_hours'] ?? null);
        self::assertNull($steps[0]['id'] ?? null, 'Defaults carry no row id');
    }

    public function testSaveStepInsertRaceThrows(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->abortTrigger('cov_trg_acp_step_ins', 'ext_abandoned_cart_pro_steps', 'BEFORE INSERT');
        try {
            $this->plugin()->saveStep($this->scope(), ['step_number' => 2, 'delay_hours' => 24, 'channel' => 'email']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_acp_step_ins');
        }
    }

    // ------------------------------------------------------------ segments (211, 222-228, 241-247)

    public function testSaveSegmentMinExceedsMaxThrows(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not exceed max_total_minor');
        $this->plugin()->saveSegment($this->scope(), ['name' => 'Cov', 'rules' => ['min_total_minor' => 5000, 'max_total_minor' => 1000]]);
    }

    public function testSaveSegmentUpdatePath(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $first = $this->plugin()->saveSegment($this->scope(), ['name' => 'CovUp', 'rules' => ['min_total_minor' => 100000]]);
        self::assertSame(100000, $first['rules']['min_total_minor'] ?? null);
        $second = $this->plugin()->saveSegment($this->scope(), ['name' => 'CovUp', 'rules' => ['min_total_minor' => 200000]]);
        self::assertSame($first['id'] ?? null, $second['id'] ?? null, 'Upsert by name keeps the same row');
        self::assertSame(200000, $second['rules']['min_total_minor'] ?? null);
    }

    public function testSaveSegmentInsertRaceThrows(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->abortTrigger('cov_trg_acp_seg_ins', 'ext_abandoned_cart_pro_segments', 'BEFORE INSERT');
        try {
            $this->plugin()->saveSegment($this->scope(), ['name' => 'CovRace', 'rules' => []]);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_acp_seg_ins');
        }
    }

    // ------------------------------------------------------------ onDueTick (365-368)

    public function testOnDueTickScopeFailureIsCounted(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // Drop the deliveries table FIRST, before any event/HTTP activity
        // holds a lock on it: the claim insert then throws AND the claim
        // lookup throws, so runDueSteps throws and the tick counts the
        // scope as failed instead of crashing the scheduler.
        $this->dropTable('ext_abandoned_cart_pro_deliveries');
        $admin = $this->token('admin');
        $this->seedAbandonedWithFreeReminder('cart-1');
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 0, 'channel' => 'email']);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        $summary = $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s')]);
        self::assertSame(1, $summary['failed'] ?? null);
        self::assertSame(0, $summary['scopes'] ?? null);
        self::assertSame(0, $summary['sent'] ?? null);
    }

    // ------------------------------------------------------------ processSnapshot skips (461-462, 474-475, 479-480, 485-486, 508-509)

    public function testProcessSnapshotBadCartSkips(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // Snapshot with an empty cart id: no cart can resolve.
        $this->seedSnapshot(['cart_id' => '']);
        $summary = $this->plugin()->runDueSteps($this->scope());
        self::assertSame(1, $summary['processed'] ?? null);
        self::assertSame(2, $summary['skipped'] ?? null, 'Both default steps skipped');
        self::assertSame(0, $summary['sent'] ?? null);
    }

    public function testProcessSnapshotNoFreeStepSkips(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedCart('cart-1', 'cust-1');
        // Snapshot exists but the free step-1 reminder was never sent.
        $this->seedSnapshot();
        $summary = $this->plugin()->runDueSteps($this->scope());
        self::assertSame(1, $summary['processed'] ?? null);
        self::assertSame(2, $summary['skipped'] ?? null);
        self::assertSame(0, $summary['sent'] ?? null);
    }

    public function testProcessSnapshotUnknownCustomerSkips(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // Consent holds for the ghost id (preferences row exists) but
        // there is no Customer row, so the snapshot is skipped.
        $now = date('Y-m-d H:i:s');
        Database::table('customer_notification_preferences')->insert([
            'customer_id' => 'ghost-1', 'transactional_email' => 1, 'marketing_email' => 1,
            'idempotency_key' => null, 'request_fingerprint' => null, 'updated_at' => $now,
        ]);
        $this->seedCart('cart-1', 'ghost-1');
        $this->seedSnapshot(['customer_id' => 'ghost-1']);
        $this->seedFreeDelivery('cart-1');
        $summary = $this->plugin()->runDueSteps($this->scope());
        self::assertSame(1, $summary['processed'] ?? null);
        self::assertSame(2, $summary['skipped'] ?? null);
        self::assertSame(0, $summary['sent'] ?? null);
    }

    public function testProcessSnapshotInvalidEmailSkips(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->seedAbandonedWithFreeReminder('cart-1');
        Database::table('customers')->where('id', 'cust-1')->update(['email' => 'not-an-email']);
        \App\Models\Customer::clearIdentityMap();
        $summary = $this->plugin()->runDueSteps($this->scope());
        self::assertSame(1, $summary['processed'] ?? null);
        self::assertSame(2, $summary['skipped'] ?? null, 'Default steps skipped for the invalid email');
        self::assertCount(1, $this->sent, 'Only the free step-1 email was sent');
    }

    public function testProcessSnapshotMissingSegmentSkips(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->seedAbandonedWithFreeReminder('cart-1');
        $segment = $this->call('POST', '/api/ext/siro/abandoned-cart-pro/admin/segments', ['name' => 'CovSeg', 'rules' => '{"min_total_minor":100000}'], $this->headers($admin['access']));
        self::assertContains($segment['status'], [200, 201], (string) json_encode($segment['json']));
        $segmentId = (string) ($segment['json']['data']['id'] ?? '');
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 0, 'channel' => 'email', 'segment_id' => $segmentId]);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        Database::table('ext_abandoned_cart_pro_segments')->where('id', $segmentId)->delete();
        $run = $this->runStepsViaHttp($admin['access'], 'cov-missing-seg');
        self::assertSame(200, $run['status'], (string) json_encode($run['json']));
        self::assertSame(0, $run['json']['data']['sent'] ?? null);
        self::assertGreaterThan(0, $run['json']['data']['skipped'] ?? 0);
        self::assertCount(1, $this->sent);
    }

    // ------------------------------------------------------------ SMS default body (597)

    public function testSmsStepWithoutTemplateUsesDefaultBody(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->seedAbandonedWithFreeReminder('cart-1');
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 0, 'channel' => 'sms']);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        $run = $this->runStepsViaHttp($admin['access'], 'cov-sms-default');
        self::assertSame(200, $run['status'], (string) json_encode($run['json']));
        self::assertSame(1, $run['json']['data']['prepared_sms'] ?? null);
        self::assertCount(1, $this->sent, 'No email is sent for an SMS step');
        $rows = $this->rows("SELECT * FROM ext_abandoned_cart_pro_deliveries WHERE cart_id = 'cart-1' AND step_number = 2");
        self::assertCount(1, $rows);
        self::assertSame('needs_provider', $rows[0]['status'] ?? null);
    }

    // ------------------------------------------------------------ AI copy (659-664, 727-739, 796-799)

    public function testRequestAiCopyWithAvailableProviderStoresDraft(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $service = new AbandonedCartProService(null, $this->fakeAiService());
        // A tenant-scoped request passes the policy check, so the fake
        // gateway's result is used instead of a budget failure.
        $draft = $service->requestAiCopy($this->scope('cov-tenant'), ['cart_id' => 'cart-1', 'step_number' => 2], 'admin-1');
        self::assertSame('available', $draft['status'] ?? null);
        self::assertSame('Cov AI subject', $draft['output']['subject'] ?? null);
        self::assertSame('Cov AI body, coupon {coupon_code}', $draft['output']['body'] ?? null);
        self::assertSame('cov-test', $draft['provider'] ?? null);
        self::assertSame('cov-model', $draft['model'] ?? null);
        self::assertCount(1, $this->rows("SELECT * FROM ext_abandoned_cart_pro_ai_copies WHERE cart_id = 'cart-1' AND status = 'available'"));
    }

    public function testAiCopiesListsAndFilters(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $service = new AbandonedCartProService(null, $this->fakeAiService());
        $service->requestAiCopy($this->scope('cov-tenant'), ['cart_id' => 'cart-1', 'step_number' => 2], 'admin-1');
        $service->requestAiCopy($this->scope('cov-tenant'), ['cart_id' => 'cart-2', 'step_number' => 2], 'admin-1');
        self::assertCount(2, $service->aiCopies($this->scope()));
        $filtered = $service->aiCopies($this->scope(), 'cart-1');
        self::assertCount(1, $filtered);
        self::assertSame('cart-1', $filtered[0]['cart_id'] ?? null);
        self::assertCount(0, $service->aiCopies($this->scope(), 'no-such-cart'));
    }

    public function testAiResolverUnavailableStoresFailedDraft(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // instance() a non-service object: ai() throws, requestAiCopy
        // catches it and stores the draft as failed with the reason.
        // NOTE: the scope must carry a tenantId, otherwise the
        // AiSuggestionRequest constructor throws first ("AI suggestions
        // require an explicit tenant scope") and ai() is never reached.
        Container::getInstance()->instance(AiSuggestionService::class, new \stdClass());
        try {
            $draft = $this->plugin()->requestAiCopy($this->scope('cov-tenant'), ['cart_id' => 'cart-1', 'step_number' => 2], 'admin-1');
        } finally {
            Container::setInstance(new Container());
        }
        self::assertSame('failed', $draft['status'] ?? null);
        self::assertStringContainsString('AI suggestion service is unavailable', (string) ($draft['reason'] ?? ''));
    }

    public function testAiResolverReturnsContainerService(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // Bind the AI interfaces to fakes so the container autowires a
        // REAL AiSuggestionService: ai() returns it (line 799) and the
        // draft is stored available through the container path.
        [$gateway, $costs, $audit] = $this->fakeAiParts();
        $container = Container::getInstance();
        $container->instance(AiSuggestionGateway::class, $gateway);
        $container->instance(AiCostLedger::class, $costs);
        $container->instance(AiAuditWriter::class, $audit);
        try {
            $draft = $this->plugin()->requestAiCopy($this->scope('cov-tenant'), ['cart_id' => 'cart-1', 'step_number' => 2], 'admin-1');
        } finally {
            Container::setInstance(new Container());
        }
        self::assertSame('available', $draft['status'] ?? null);
        self::assertSame('Cov AI subject', $draft['output']['subject'] ?? null);
        self::assertSame('cov-test', $draft['provider'] ?? null);
    }

    // ------------------------------------------------------------ consent guard (781-782)

    public function testConsentFailureSkipsSnapshot(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->seedAbandonedWithFreeReminder('cart-1');
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 0, 'channel' => 'email']);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        // ConsentService unresolvable: hasMarketingConsent catches the
        // resolver throw and treats the customer as unconsented.
        Container::getInstance()->instance(ConsentService::class, new \stdClass());
        try {
            $summary = $this->plugin()->runDueSteps($this->scope());
        } finally {
            Container::setInstance(new Container());
        }
        self::assertSame(1, $summary['processed'] ?? null);
        self::assertGreaterThan(0, $summary['skipped'] ?? 0);
        self::assertSame(0, $summary['sent'] ?? null);
        self::assertCount(1, $this->sent, 'Only the free step-1 email was sent');
    }

    // ------------------------------------------------------------ claim retry (898, 910-911)

    public function testClaimWithNoExistingRowReturnsFalse(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->seedAbandonedWithFreeReminder('cart-1');
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 0, 'channel' => 'email']);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        // The claim insert aborts but no delivery row exists, so the
        // lookup finds nothing and the claim is refused (skipped).
        $this->abortTrigger('cov_trg_acp_del_ins', 'ext_abandoned_cart_pro_deliveries', 'BEFORE INSERT');
        try {
            $run = $this->runStepsViaHttp($admin['access'], 'cov-claim-none');
        } finally {
            $this->dropTrigger('cov_trg_acp_del_ins');
        }
        self::assertSame(200, $run['status'], (string) json_encode($run['json']));
        self::assertSame(0, $run['json']['data']['sent'] ?? null);
        self::assertGreaterThan(0, $run['json']['data']['skipped'] ?? 0);
        self::assertCount(0, $this->rows("SELECT * FROM ext_abandoned_cart_pro_deliveries WHERE cart_id = 'cart-1'"));
    }

    public function testClaimRetryInsertFailureReturnsFalse(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->seedAbandonedWithFreeReminder('cart-1');
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 0, 'channel' => 'email']);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        // Stale claim (older than the 10-minute TTL) + an insert trigger
        // that aborts every insert: the reclaim releases the stale claim,
        // the retry insert aborts again, the step is skipped.
        $this->seedProDelivery(['created_at' => date('Y-m-d H:i:s', time() - 1200)]);
        $this->abortTrigger('cov_trg_acp_del_ins2', 'ext_abandoned_cart_pro_deliveries', 'BEFORE INSERT');
        try {
            $run = $this->runStepsViaHttp($admin['access'], 'cov-claim-retry');
        } finally {
            $this->dropTrigger('cov_trg_acp_del_ins2');
        }
        self::assertSame(200, $run['status'], (string) json_encode($run['json']));
        self::assertSame(0, $run['json']['data']['sent'] ?? null);
        self::assertGreaterThan(0, $run['json']['data']['skipped'] ?? 0);
        self::assertCount(0, $this->rows("SELECT * FROM ext_abandoned_cart_pro_deliveries WHERE cart_id = 'cart-1'"), 'Stale claim was released, retry never landed');
    }

    // ------------------------------------------------------------ controller scope-400s + lists (25-26, 35-36, 44-46, 48, 55-56, 75-77, 79, 86-87, 111-112, 121-122, 133-134, 143-144, 157-159, 161-162)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $headers = $this->noScopeHeaders($admin['access']);
        $calls = [
            ['GET', '/api/ext/siro/abandoned-cart-pro/admin/report', []],
            ['GET', '/api/ext/siro/abandoned-cart-pro/admin/segments', []],
            ['GET', '/api/ext/siro/abandoned-cart-pro/admin/segments/list', []],
            ['POST', '/api/ext/siro/abandoned-cart-pro/admin/segments', ['name' => 'Cov', 'rules' => '{}']],
            ['GET', '/api/ext/siro/abandoned-cart-pro/admin/steps', []],
            ['POST', '/api/ext/siro/abandoned-cart-pro/admin/steps', ['step_number' => 2, 'delay_hours' => 24, 'channel' => 'email']],
            ['POST', '/api/ext/siro/abandoned-cart-pro/admin/steps/run', []],
            ['GET', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies', []],
            ['POST', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies', ['cart_id' => 'cart-1', 'step_number' => 2]],
            ['PUT', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies/cov-copy-1/approve', []],
        ];
        foreach ($calls as [$method, $path, $body]) {
            $result = $this->call($method, $path, $body, $headers);
            self::assertSame(400, $result['status'], $method . ' ' . $path . ' must reject a missing scope: ' . json_encode($result['json']));
        }
    }

    public function testListStepsAndListSegmentsReturnConfigured(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $segment = $this->call('POST', '/api/ext/siro/abandoned-cart-pro/admin/segments', ['name' => 'CovList', 'rules' => '{"min_total_minor":100000}'], $this->headers($admin['access']));
        self::assertContains($segment['status'], [200, 201], (string) json_encode($segment['json']));
        $step = $this->saveStepViaHttp($admin['access'], ['step_number' => 2, 'delay_hours' => 24, 'channel' => 'email']);
        self::assertContains($step['status'], [200, 201], (string) json_encode($step['json']));
        $segments = $this->call('GET', '/api/ext/siro/abandoned-cart-pro/admin/segments/list', [], $this->headers($admin['access']));
        self::assertSame(200, $segments['status'], (string) json_encode($segments['json']));
        self::assertCount(1, $segments['json']['data'] ?? []);
        self::assertSame('CovList', $segments['json']['data'][0]['name'] ?? null);
        $steps = $this->call('GET', '/api/ext/siro/abandoned-cart-pro/admin/steps', [], $this->headers($admin['access']));
        self::assertSame(200, $steps['status'], (string) json_encode($steps['json']));
        self::assertCount(1, $steps['json']['data'] ?? []);
        self::assertSame(2, $steps['json']['data'][0]['step_number'] ?? null);
    }

    public function testListAiCopiesReturnsDrafts(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $draft = $this->call('POST', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies', ['cart_id' => 'cart-1', 'step_number' => 2], $this->headers($admin['access']));
        self::assertContains($draft['status'], [200, 201], (string) json_encode($draft['json']));
        self::assertSame('failed', $draft['json']['data']['status'] ?? null, 'No tenant scope and no AI provider: the draft is stored failed');
        $list = $this->call('GET', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies', [], $this->headers($admin['access']));
        self::assertSame(200, $list['status'], (string) json_encode($list['json']));
        self::assertCount(1, $list['json']['data'] ?? []);
        $filtered = $this->call('GET', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies?cart_id=cart-1', [], $this->headers($admin['access']));
        self::assertSame(200, $filtered['status'], (string) json_encode($filtered['json']));
        self::assertCount(1, $filtered['json']['data'] ?? []);
    }

    public function testRequestAiCopyInvalidStepReturns422(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        // step_number 99 passes the integer rule, the service throws.
        $result = $this->call('POST', '/api/ext/siro/abandoned-cart-pro/admin/ai-copies', ['cart_id' => 'cart-1', 'step_number' => 99], $this->headers($admin['access']));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ Extension::config() (99)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new AbandonedCartProExtension())->config();
        self::assertSame(['default_step2_delay_hours' => 24, 'default_step3_delay_hours' => 72], $config);
    }
}
