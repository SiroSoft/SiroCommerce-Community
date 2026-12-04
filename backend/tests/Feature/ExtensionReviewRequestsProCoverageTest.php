<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ReviewRequests\Extension as ReviewRequestsExtension;
use App\Extensions\Siro\ReviewRequests\ReviewRequestsService;
use App\Extensions\Siro\ReviewRequestsPro\Extension as ReviewRequestsProExtension;
use App\Extensions\Siro\ReviewRequestsPro\ReviewRequestsProService;
use App\Models\Extension;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ProductVariant;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Coupon\Contracts\CouponStore;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CouponStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Review\Application\ReviewService;
use App\Modules\Shared\Hooks\HookBus;
use App\Repositories\CouponRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use App\Support\Mailer;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Model;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Review Requests Pro (siro/review-requests-pro).
 *
 * The happy paths live in ExtensionReviewRequestsProTest; this file covers
 * the failure/edge branches: listener catches, step-processing outcomes
 * (cancelled / failed / retried / skipped), coupon-creation failure
 * paths, settings defaults/row/insert-failure, report attribution to
 * steps 1 and 2, the coupons table body, and the controller scope-400s
 * and settings-save failure. Tests only — production code is untouched.
 */
final class ExtensionReviewRequestsProCoverageTest extends TestCase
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
        class_exists(ReviewRequestsExtension::class);
        class_exists(ReviewRequestsProExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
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
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-rr-pro-cov-' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'Unable to generate RSA key pair for Pro tests');
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        $this->privateKey = $key;
        $this->setEnv('EXTENSION_LICENSE_PUBLIC_KEY', $details['key']);
        $this->activateLicense();

        Container::getInstance()->singleton(CouponStore::class, static fn (): object => new CouponStoreAdapter(new CouponRepository()));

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
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->resetMountedRoutes();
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
            'license_id' => 'lic_rr_pro',
            'customer_id' => 'cust_rr_pro',
            'edition' => 'pro',
            'extensions' => ['siro/review-requests-pro'],
            'features' => ['review-requests.pro'],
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
        $email = 'rrp-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'rrp cov', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('rrp-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /**
     * Auth + Idempotency-Key but NO scope headers: every scope-guarded
     * controller method must answer 400 before touching the service.
     * @return array<string, string>
     */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'rrp-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function installBoth(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ReviewRequestsExtension())->manifest()));
        $service->install(ExtensionManifest::fromArray((new ReviewRequestsProExtension())->manifest()));
    }

    private function enableBoth(): void
    {
        $service = $this->service();
        $service->enable(ReviewRequestsExtension::id());
        $service->enable(ReviewRequestsProExtension::id());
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

    private function seedVariant(string $variantId, string $productId): void
    {
        ProductVariant::create(['id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId, 'price_minor' => 1000, 'stock' => 5]);
    }

    private function seedOrder(string $orderId, string $customerId, string $state, string $number = ''): void
    {
        Order::create([
            'id' => $orderId, 'number' => $number !== '' ? $number : 'RRP-' . $orderId, 'customer_id' => $customerId,
            'currency' => 'VND', 'subtotal_minor' => 1000, 'grand_total_minor' => 1000,
            'state' => $state, 'idempotency_key' => 'rrp-key-' . $orderId,
            'store_id' => 'default', 'channel_id' => 'web',
        ]);
    }

    private function seedLine(string $lineId, string $orderId, string $variantId, string $name = 'Silk dress'): void
    {
        OrderLine::create(['id' => $lineId, 'order_id' => $orderId, 'variant_id' => $variantId, 'sku' => 'SKU-' . $lineId, 'name' => $name, 'qty' => 1, 'unit_price_minor' => 1000]);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @return array<string, mixed>|null */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = $this->rows($sql, $params);
        return $rows[0] ?? null;
    }

    private function tableExists(string $table): bool
    {
        return $this->rows("SELECT name FROM sqlite_master WHERE type='table' AND name=?", [$table]) !== [];
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    /** @return list<array<string, mixed>> */
    private function queueRows(): array
    {
        return $this->rows('SELECT * FROM ext_review_requests_queue ORDER BY created_at ASC');
    }

    /** @return list<array<string, mixed>> */
    private function stepRows(): array
    {
        return $this->rows('SELECT * FROM ext_review_requests_pro_steps ORDER BY step ASC');
    }

    /** @return list<array<string, mixed>> */
    private function couponRows(): array
    {
        return $this->rows('SELECT * FROM ext_review_requests_pro_coupons ORDER BY issued_at ASC');
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): ReviewRequestsProService
    {
        return new ReviewRequestsProService();
    }

    /**
     * Deliver an order N days ago through the real services (free enqueue +
     * Pro step creation), bypassing the live hook/event path so the due
     * dates are deterministic.
     */
    private function deliverOrderWithSteps(string $orderId, string $customerId, int $deliveredDaysAgo, string $lineId = 'line-1', string $variantId = 'var-1'): void
    {
        if ($this->rows('SELECT id FROM customers WHERE id = ?', [$customerId]) === []) {
            $this->seedCustomer($customerId, $customerId . '@test.local', true);
        }
        if ($this->rows('SELECT id FROM product_variants WHERE id = ?', [$variantId]) === []) {
            $this->seedVariant($variantId, 'prod-1');
        }
        $this->seedOrder($orderId, $customerId, 'delivered');
        $this->seedLine($lineId, $orderId, $variantId);
        $deliveredAt = date('Y-m-d H:i:s', time() - $deliveredDaysAgo * 86400);
        (new ReviewRequestsService())->enqueueFromOrder($orderId, $deliveredAt);
        (new ReviewRequestsProService())->onDelivery($orderId, $deliveredAt);
    }

    /** Submit a real review through ReviewService and return its id. */
    private function submitReview(string $customerId, string $productId, string $orderId, string $lineId, int $rating): string
    {
        $service = new \App\Modules\Review\Application\ReviewService(new \App\Modules\Platform\Infrastructure\ReviewStoreAdapter());
        $review = $service->submit($customerId, $productId, [
            'order_id' => $orderId, 'order_line_id' => $lineId,
            'rating' => $rating, 'title' => 'Review', 'body' => 'Body text.',
        ]);
        self::assertIsString($review['id'] ?? null);
        return (string) $review['id'];
    }

    private function approveReview(string $reviewId): void
    {
        $service = new \App\Modules\Review\Application\ReviewService(new \App\Modules\Platform\Infrastructure\ReviewStoreAdapter());
        $review = $service->moderate($reviewId, 'approved', '');
        self::assertNotNull($review);
    }

    /** Mark the free queue row for an order as sent (step 1 done). */
    private function markQueueSent(string $orderId): void
    {
        $stmt = Database::connection()->prepare('UPDATE ext_review_requests_queue SET status = ?, sent_at = ? WHERE order_id = ?');
        if ($stmt instanceof \PDOStatement) $stmt->execute(['sent', date('Y-m-d H:i:s', time() - 86400), $orderId]);
    }

    /** Insert one Pro step row directly (bypasses ensureSteps). */
    private function seedStepRow(string $queueId, int $step, string $dueAt, int $attempts = 0): string
    {
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('ext_review_requests_pro_steps')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'queue_id' => $queueId, 'step' => $step, 'due_at' => $dueAt, 'status' => 'pending',
            'sent_at' => null, 'attempts' => $attempts, 'last_error' => null,
            'idempotency_key' => 'cov-step-' . bin2hex(random_bytes(6)),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return $id;
    }

    /** Insert one free queue row directly (bypasses enqueueFromOrder). */
    private function seedQueueRow(string $orderId, string $lineId, string $customerId, string $status = 'sent'): string
    {
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('ext_review_requests_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId,
            'customer_id' => $customerId, 'customer_email' => $customerId . '@test.local',
            'customer_name' => 'Lan Test', 'product_id' => 'prod-1', 'product_name' => 'Silk dress',
            'delivered_at' => date('Y-m-d H:i:s', time() - 22 * 86400),
            'due_at' => date('Y-m-d H:i:s', time() - 15 * 86400),
            'status' => $status, 'sent_at' => $status === 'sent' ? date('Y-m-d H:i:s', time() - 15 * 86400) : null,
            'attempts' => 0, 'last_error' => null,
            'idempotency_key' => 'cov-queue-' . bin2hex(random_bytes(6)),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return $id;
    }

    private function past(): string
    {
        return date('Y-m-d H:i:s', time() - 3600);
    }

    // ------------------------------------------------------------ controller

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $cases = [
            ['GET', '/api/ext/siro/review-requests-pro/admin/report', []],
            ['GET', '/api/ext/siro/review-requests-pro/admin/sequences', []],
            ['GET', '/api/ext/siro/review-requests-pro/admin/coupons', []],
            ['GET', '/api/ext/siro/review-requests-pro/admin/settings', []],
            ['PUT', '/api/ext/siro/review-requests-pro/admin/settings', ['step2_delay_days' => 3]],
        ];
        foreach ($cases as [$method, $path, $body]) {
            $res = $this->call($method, $path, $body, $this->noScopeHeaders($admin['access']));
            self::assertSame(400, $res['status'], $method . ' ' . $path . ': ' . (string) json_encode($res['json']));
        }
    }

    public function testUpdateSettingsSaveFailureReturns422(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        // The settings table is gone: saveSettings throws a PDOException
        // (not InvalidArgumentException), so the controller answers 422
        // with the generic 'Settings could not be saved'.
        $this->dropTable('ext_review_requests_pro_settings');
        $res = $this->call('PUT', '/api/ext/siro/review-requests-pro/admin/settings', ['step2_delay_days' => 3], $this->headers($admin['access']));
        self::assertSame(422, $res['status'], (string) json_encode($res['json']));
        self::assertStringContainsString('Settings could not be saved', (string) json_encode($res['json']));
    }

    // ------------------------------------------------------------ listeners

    public function testOnDeliveryFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('ext_review_requests_queue');
        // Never throws: the listener logs and returns.
        $this->plugin()->onDelivery('order-1', date('Y-m-d H:i:s'));
        self::assertTrue(true);
    }

    public function testOnEnqueuedFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('ext_review_requests_pro_steps');
        // A well-formed enqueued row reaches ensureStep, whose firstRow
        // select throws on the dropped steps table; the listener swallows it.
        $this->plugin()->onEnqueued(['rows' => [[
            'id' => 'q-cov-1', 'order_line_id' => 'line-cov-1',
            'store_id' => 'default', 'channel_id' => 'web',
            'due_at' => $this->past(),
        ]]]);
        self::assertTrue(true);
    }

    public function testOnFulfillmentDeliveredFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('fulfillment_orders');
        // FulfillmentOrder::find throws on the dropped table; the listener
        // logs and returns.
        $this->plugin()->onFulfillmentDelivered(['fulfillment_id' => 'f-cov-1']);
        self::assertTrue(true);
    }

    public function testOnReviewSubmittedFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('product_reviews');
        // ProductReview::find throws on the dropped table; the listener
        // logs and returns.
        $this->plugin()->onReviewSubmitted(['review_id' => 'r-cov-1']);
        self::assertTrue(true);
    }

    public function testOnReviewApprovedCouponInsertRaceReturnsWithoutEmail(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $reviewId = $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        // The audit insert aborts (trigger): the coupon itself is still
        // created by ensureCoupon, but no audit row and no coupon email.
        Database::connection()->exec("CREATE TRIGGER rr_pro_coupons_insert_fail_cov BEFORE INSERT ON ext_review_requests_pro_coupons BEGIN SELECT RAISE(ABORT, 'coupon audit insert blocked for test'); END;");
        try {
            $this->approveReview($reviewId);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_coupons_insert_fail_cov');
        }
        self::assertSame([], $this->couponRows(), 'the aborted audit insert must leave no coupon row');
        $couponMails = array_filter($this->sent, static fn (array $m): bool => str_contains((string) ($m['subject'] ?? ''), 'coupon'));
        self::assertSame([], $couponMails, 'no coupon email when the audit insert fails');
        // The coupon itself was created before the audit insert failed.
        $service = new CouponService(new CouponStoreAdapter(new CouponRepository()));
        $codes = array_map(static fn (array $c): string => strtoupper((string) ($c['code'] ?? '')), $service->all());
        self::assertContains('RR-REVIEW-' . strtoupper(substr(md5($reviewId), 0, 8)), $codes);
    }

    public function testOnReviewApprovedOuterFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $reviewId = $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        // Approve without the event path (listeners flushed), so the Pro
        // listener does not run yet; then drop the coupons table and call
        // the listener directly — its coupon lookup throws.
        Event::flush();
        $stmt = Database::connection()->prepare("UPDATE product_reviews SET status = 'approved' WHERE id = ?");
        if ($stmt instanceof \PDOStatement) $stmt->execute([$reviewId]);
        // The direct UPDATE bypasses the model identity map: clear it so
        // ProductReview::find re-reads the row as approved.
        Model::clearIdentityMap();
        $this->dropTable('ext_review_requests_pro_coupons');
        $this->plugin()->onReviewApproved(['review_id' => $reviewId]);
        self::assertTrue(true);
    }

    public function testOnDueTickFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('ext_review_requests_pro_steps');
        $summary = $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame(['processed' => 0, 'sent' => 0, 'failed' => 0, 'cancelled' => 0, 'skipped' => 0, 'retried' => 0], $summary);
    }

    // ------------------------------------------------------------ steps

    public function testEnsureStepInsertRaceIsNoOp(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // A second queue row with no steps yet; the steps insert aborts
        // (trigger) and ensureSteps swallows it — no steps are created.
        $queueId = $this->seedQueueRow('order-9', 'line-9', 'cust-9');
        Database::connection()->exec("CREATE TRIGGER rr_pro_steps_insert_fail_cov BEFORE INSERT ON ext_review_requests_pro_steps BEGIN SELECT RAISE(ABORT, 'step insert blocked for test'); END;");
        try {
            $this->plugin()->ensureSteps($this->firstRow('SELECT * FROM ext_review_requests_queue WHERE id = ?', [$queueId]) ?? []);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_steps_insert_fail_cov');
        }
        self::assertSame([], $this->stepRows());
    }

    public function testProcessStepWithMissingQueueRowCancels(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $stepId = $this->seedStepRow('ghost-queue', 2, $this->past());
        $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        self::assertSame(1, $summary['processed']);
        self::assertSame(1, $summary['cancelled']);
        $step = $this->firstRow('SELECT * FROM ext_review_requests_pro_steps WHERE id = ?', [$stepId]);
        self::assertSame('cancelled', $step['status'] ?? null);
    }

    public function testProcessStepWithReviewCancels(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $this->markQueueSent('order-1');
        // Flush the listeners so the review submission does NOT cancel
        // the steps via the event path; the due processor must find the
        // review itself and cancel the step.
        Event::flush();
        $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        self::assertSame(2, $summary['processed']);
        self::assertSame(2, $summary['cancelled']);
        foreach ($this->stepRows() as $step) {
            self::assertSame('cancelled', $step['status']);
        }
    }

    public function testProcessStepOrderNotDeliveredFails(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->seedCustomer('cust-1', 'cust-1@test.local', true);
        $queueId = $this->seedQueueRow('ghost-order', 'line-1', 'cust-1');
        $stepId = $this->seedStepRow($queueId, 2, $this->past());
        $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        self::assertSame(1, $summary['processed']);
        self::assertSame(1, $summary['failed']);
        $step = $this->firstRow('SELECT * FROM ext_review_requests_pro_steps WHERE id = ?', [$stepId]);
        self::assertSame('failed', $step['status'] ?? null);
        self::assertSame('order_not_delivered', $step['last_error'] ?? null);
    }

    public function testProcessStepConsentFailureReturnsFalse(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $this->markQueueSent('order-1');
        // A consent lookup that throws: hasMarketingConsent catches and
        // returns false, so the step fails as consent_revoked.
        // (ConsentService is final, so no subclass fake: rebind the
        // container to a throwing closure instead. clear() first — a
        // singleton resolved by an earlier test would shadow the binding.)
        $container = Container::getInstance();
        $container->clear();
        $container->bind(ConsentService::class, static function (): never {
            throw new \RuntimeException('consent boom for test');
        });
        try {
            $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        } finally {
            Container::setInstance(new Container());
        }
        self::assertSame(1, $summary['failed']);
        $steps = $this->stepRows();
        self::assertSame('failed', $steps[0]['status']);
        self::assertSame('consent_revoked', $steps[0]['last_error']);
    }

    public function testProcessStepMailFailureRetriesThenFails(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $this->markQueueSent('order-1');
        // Unbind the mail template: every send returns false.
        MailTemplateRegistry::reset();
        $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        self::assertSame(1, $summary['retried']);
        $steps = $this->stepRows();
        self::assertSame('pending', $steps[0]['status']);
        self::assertSame('mail_send_failed', $steps[0]['last_error']);
        self::assertSame(1, (int) $steps[0]['attempts']);
        // Two attempts already spent: the next failure is terminal.
        $stmt = Database::connection()->prepare('UPDATE ext_review_requests_pro_steps SET attempts = ? WHERE step = ?');
        if ($stmt instanceof \PDOStatement) $stmt->execute([2, 2]);
        $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        self::assertSame(1, $summary['failed']);
        $steps = $this->stepRows();
        self::assertSame('failed', $steps[0]['status']);
        self::assertSame('mail_send_failed', $steps[0]['last_error']);
        self::assertSame(3, (int) $steps[0]['attempts']);
    }

    public function testClaimStepRowFailureSkips(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $this->markQueueSent('order-1');
        Database::connection()->exec("CREATE TRIGGER rr_pro_steps_update_fail_cov BEFORE UPDATE ON ext_review_requests_pro_steps BEGIN SELECT RAISE(ABORT, 'step update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_steps_update_fail_cov');
        }
        self::assertSame(2, $summary['skipped'], 'both due steps fail the claim');
        self::assertSame('pending', $this->stepRows()[0]['status']);
    }

    public function testMarkStepStatusFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $stepId = $this->seedStepRow('ghost-queue', 2, $this->past());
        Database::connection()->exec("CREATE TRIGGER rr_pro_steps_update_fail_cov2 BEFORE UPDATE ON ext_review_requests_pro_steps BEGIN SELECT RAISE(ABORT, 'step update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_steps_update_fail_cov2');
        }
        // The cancel outcome still stands even though the status update failed.
        self::assertSame(1, $summary['cancelled']);
        self::assertSame('pending', ($this->firstRow('SELECT * FROM ext_review_requests_pro_steps WHERE id = ?', [$stepId])['status'] ?? null));
    }

    public function testMarkStepFailedFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->seedCustomer('cust-1', 'cust-1@test.local', true);
        $queueId = $this->seedQueueRow('ghost-order', 'line-1', 'cust-1');
        $stepId = $this->seedStepRow($queueId, 2, $this->past());
        // Only abort updates that set last_error: the claim UPDATE (which
        // leaves last_error alone) must succeed so the flow reaches
        // markStepFailed.
        Database::connection()->exec("CREATE TRIGGER rr_pro_steps_update_fail_cov3 BEFORE UPDATE ON ext_review_requests_pro_steps WHEN NEW.last_error IS NOT NULL BEGIN SELECT RAISE(ABORT, 'step update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_steps_update_fail_cov3');
        }
        self::assertSame(1, $summary['failed']);
        $step = $this->firstRow('SELECT * FROM ext_review_requests_pro_steps WHERE id = ?', [$stepId]);
        self::assertSame('pending', $step['status'] ?? null);
        self::assertSame(1, (int) ($step['attempts'] ?? 0), 'the claim UPDATE ran before the failed mark');
    }

    public function testMarkStepAttemptFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $this->markQueueSent('order-1');
        MailTemplateRegistry::reset();
        // Only abort updates that set last_error: the claim UPDATE (which
        // leaves last_error alone) must succeed so the flow reaches
        // markStepAttempt.
        Database::connection()->exec("CREATE TRIGGER rr_pro_steps_update_fail_cov4 BEFORE UPDATE ON ext_review_requests_pro_steps WHEN NEW.last_error IS NOT NULL BEGIN SELECT RAISE(ABORT, 'step update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDueSteps(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_steps_update_fail_cov4');
        }
        // The retry outcome still stands even though the attempt-mark failed.
        self::assertSame(1, $summary['retried']);
        $step = $this->stepRows()[0];
        self::assertSame('pending', $step['status']);
        self::assertSame(1, (int) ($step['attempts'] ?? 0), 'the claim UPDATE ran before the failed mark');
        self::assertArrayHasKey('last_error', $step);
        self::assertNull($step['last_error'], 'the aborted mark left last_error unset');
    }

    public function testCancelStepsFailureIsSwallowed(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        Database::connection()->exec("CREATE TRIGGER rr_pro_steps_update_fail_cov5 BEFORE UPDATE ON ext_review_requests_pro_steps BEGIN SELECT RAISE(ABORT, 'step update blocked for test'); END;");
        try {
            $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_steps_update_fail_cov5');
        }
        // The review submission itself succeeds; only the step cancel
        // failed, so the steps stay pending.
        foreach ($this->stepRows() as $step) {
            self::assertSame('pending', $step['status']);
        }
    }

    // ------------------------------------------------------------ coupons

    public function testEnsureCouponCreationFailureReturnsEmpty(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $reviewId = $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        Event::flush();
        $stmt = Database::connection()->prepare("UPDATE product_reviews SET status = 'approved' WHERE id = ?");
        if ($stmt instanceof \PDOStatement) $stmt->execute([$reviewId]);
        // The direct UPDATE bypasses the model identity map: clear it so
        // ProductReview::find re-reads the row as approved.
        Model::clearIdentityMap();

        // An unrelated coupon already exists, and coupon creation aborts
        // (trigger): the retry scan sees only the unrelated code, so no
        // coupon is issued for the review.
        // (CouponService is final, so no subclass fake: the trigger makes
        // the real create() throw instead.)
        Database::table('coupons')->insert(['id' => Ids::new(), 'code' => 'OTHER', 'rules' => '{}', 'state' => 'active']);
        Database::connection()->exec("CREATE TRIGGER rr_pro_coupons_create_fail_cov BEFORE INSERT ON coupons BEGIN SELECT RAISE(ABORT, 'coupon create blocked for test'); END;");
        try {
            $this->plugin()->onReviewApproved(['review_id' => $reviewId]);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_coupons_create_fail_cov');
        }
        self::assertSame([], $this->couponRows());
        $couponMails = array_filter($this->sent, static fn (array $m): bool => str_contains((string) ($m['subject'] ?? ''), 'coupon'));
        self::assertSame([], $couponMails);
    }

    public function testEnsureCouponRetryScanFailureReturnsEmpty(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $reviewId = $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        Event::flush();
        $stmt = Database::connection()->prepare("UPDATE product_reviews SET status = 'approved' WHERE id = ?");
        if ($stmt instanceof \PDOStatement) $stmt->execute([$reviewId]);
        // The direct UPDATE bypasses the model identity map: clear it so
        // ProductReview::find re-reads the row as approved.
        Model::clearIdentityMap();

        // The coupons table is gone: create() throws AND the retry scan
        // throws, so the inner catch swallows it and no coupon is issued.
        $this->dropTable('coupons');
        $this->plugin()->onReviewApproved(['review_id' => $reviewId]);
        self::assertTrue(true);
    }

    // ------------------------------------------------------------ settings

    public function testSettingsForScopeDefaultsAndRow(): void
    {
        $this->installBoth();
        $this->enableBoth();
        // No settings row for this scope: the hardcoded defaults.
        $defaults = $this->plugin()->settingsForScope(['store_id' => 'other', 'channel_id' => 'web']);
        self::assertSame([
            'step2_delay_days' => 7, 'step3_delay_days' => 14,
            'coupon_percent_off' => 10, 'coupon_valid_days' => 30, 'coupon_usage_limit' => 1,
        ], $defaults);
        // The enabled scope has a seeded row: its stored values.
        $stored = $this->plugin()->settingsForScope(['store_id' => 'default', 'channel_id' => 'web']);
        self::assertSame(7, $stored['step2_delay_days']);
        self::assertSame(14, $stored['step3_delay_days']);
        self::assertSame(10, $stored['coupon_percent_off']);
        // settings() with no row reports id null.
        $noRow = $this->plugin()->settings(new CommerceScope('other', 'web', 'en', 'VND'));
        self::assertArrayHasKey('id', $noRow);
        self::assertNull($noRow['id']);
        self::assertSame(7, $noRow['step2_delay_days'] ?? null);
    }

    public function testSaveSettingsInsertFailureThrows(): void
    {
        $this->installBoth();
        $this->enableBoth();
        Database::connection()->exec("CREATE TRIGGER rr_pro_settings_insert_fail_cov BEFORE INSERT ON ext_review_requests_pro_settings BEGIN SELECT RAISE(ABORT, 'settings insert blocked for test'); END;");
        try {
            $this->plugin()->saveSettings(new CommerceScope('other', 'web', 'en', 'VND'), ['step2_delay_days' => 3]);
            self::fail('Expected saveSettings to fail when the insert fails and no row exists');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_pro_settings_insert_fail_cov');
        }
    }

    // ------------------------------------------------------------ report

    public function testReportAttributesToStep2(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        // Step 1 + step 2 sent (step 2 sent yesterday); step 3 pending.
        $this->markQueueSent('order-1');
        $steps = $this->stepRows();
        $stmt = Database::connection()->prepare("UPDATE ext_review_requests_pro_steps SET status = 'sent', sent_at = ? WHERE id = ?");
        if ($stmt instanceof \PDOStatement) $stmt->execute([date('Y-m-d H:i:s', time() - 86400), $steps[0]['id']]);
        $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        // The submission cancelled the queue row; restore it to sent so
        // the attribution query sees the line.
        $this->markQueueSent('order-1');
        $report = $this->call('GET', '/api/ext/siro/review-requests-pro/admin/report', [], $this->headers($admin['access']));
        self::assertSame(200, $report['status'], (string) json_encode($report['json']));
        $byLabel = [];
        foreach ($report['json']['data']['stats'] ?? [] as $stat) {
            $byLabel[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertSame(0, $byLabel['Reviews attributed to step 1'] ?? null);
        self::assertSame(1, $byLabel['Reviews attributed to step 2'] ?? null);
        self::assertSame(0, $byLabel['Reviews attributed to step 3'] ?? null);
    }

    public function testReportAttributesToStep1(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        // Step 1 sent, no Pro step sent.
        $this->markQueueSent('order-1');
        $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        $this->markQueueSent('order-1');
        $report = $this->call('GET', '/api/ext/siro/review-requests-pro/admin/report', [], $this->headers($admin['access']));
        self::assertSame(200, $report['status'], (string) json_encode($report['json']));
        $byLabel = [];
        foreach ($report['json']['data']['stats'] ?? [] as $stat) {
            $byLabel[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertSame(1, $byLabel['Reviews attributed to step 1'] ?? null);
        self::assertSame(0, $byLabel['Reviews attributed to step 2'] ?? null);
        self::assertSame(0, $byLabel['Reviews attributed to step 3'] ?? null);
    }

    public function testCouponsTableListsIssuedCoupons(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $admin = $this->token('admin');
        $this->deliverOrderWithSteps('order-1', 'cust-1', 22);
        $reviewId = $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        $this->approveReview($reviewId);
        $res = $this->call('GET', '/api/ext/siro/review-requests-pro/admin/coupons', [], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        $rows = $res['json']['data']['table']['rows'] ?? [];
        self::assertCount(1, $rows);
        self::assertSame($reviewId, $rows[0]['review_id'] ?? null);
        self::assertSame('5', $rows[0]['rating'] ?? null);
        self::assertSame('RR-REVIEW-' . strtoupper(substr(md5($reviewId), 0, 8)), $rows[0]['coupon_code'] ?? null);
    }

    // ------------------------------------------------------------ extension

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        self::assertSame([
            'step2_delay_days' => 7, 'step3_delay_days' => 14,
            'coupon_percent_off' => 10, 'coupon_valid_days' => 30, 'coupon_usage_limit' => 1,
        ], (new ReviewRequestsProExtension())->config());
    }

    public function testBootSeedFailureIsBestEffort(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('ext_review_requests_pro_settings');
        // boot() must not throw when settings seeding fails.
        (new ReviewRequestsProExtension())->boot();
        self::assertTrue(true);
    }

    public function testIsHookEnabledReturnsTrueWhenLookupFails(): void
    {
        $this->installBoth();
        $this->enableBoth();
        $this->dropTable('extensions');
        Model::clearIdentityMap();
        self::assertTrue(ReviewRequestsProExtension::isHookEnabled());
    }
}
