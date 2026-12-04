<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ReviewRequests\Extension as ReviewRequestsExtension;
use App\Extensions\Siro\ReviewRequests\ReviewRequestsService;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ProductVariant;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Consent\Application\ConsentService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\ReviewStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Review\Application\ReviewService;
use App\Modules\Shared\Hooks\HookBus;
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
 * Coverage lane B — Review Requests Free (siro/review-requests).
 *
 * The happy paths live in ExtensionReviewRequestsTest; this file covers
 * the failure/edge branches: listener catches, enqueue failure branches
 * (unknown order, unresolvable customer, invalid email, no lines, blank
 * line id, insert race), due-processing failure paths (claim skip,
 * mark-status/failed/attempt/cancel swallow, consent throw), resend
 * failure, settings defaults/insert-failure, and the controller
 * scope-400s and settings-save failure. Tests only — production code
 * is untouched.
 */
final class ExtensionReviewRequestsCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    /** @var list<bool> Scripted fake-mail results (empty = always true). */
    private array $mailResults = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ReviewRequestsExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->sent = [];
        $this->mailResults = [];
        $sent = &$this->sent;
        $results = &$this->mailResults;
        Mailer::useProvider(new class($sent, $results) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @var list<bool> */
            public array $results;
            /** @param list<array<string, mixed>> $sent @param list<bool> $results */
            public function __construct(array &$sent, array &$results) { $this->sent = &$sent; $this->results = &$results; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool
            {
                $this->sent[] = $mail;
                return array_shift($this->results) ?? true;
            }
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
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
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
        $email = 'rr-cov-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'rr cov', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('rr-cov-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => 'rr-cov-noscope-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ReviewRequestsExtension())->manifest()));
        $service->enable(ReviewRequestsExtension::id());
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

    private function seedOrder(string $orderId, string $customerId, string $state, string $number = 'RR-1'): void
    {
        Order::create([
            'id' => $orderId, 'number' => $number, 'customer_id' => $customerId,
            'currency' => 'VND', 'subtotal_minor' => 1000, 'grand_total_minor' => 1000,
            'state' => $state, 'idempotency_key' => 'rr-key-' . $orderId,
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

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): ReviewRequestsService
    {
        return new ReviewRequestsService();
    }

    /** Enqueue an order delivered N days ago (deterministic due dates). */
    private function deliverOrder(string $orderId, string $customerId, int $deliveredDaysAgo, string $lineId = 'line-1', string $variantId = 'var-1'): void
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
    }

    /** Submit a real review through ReviewService and return its id. */
    private function submitReview(string $customerId, string $productId, string $orderId, string $lineId, int $rating): string
    {
        $service = new ReviewService(new ReviewStoreAdapter());
        $review = $service->submit($customerId, $productId, [
            'order_id' => $orderId, 'order_line_id' => $lineId,
            'rating' => $rating, 'title' => 'Review', 'body' => 'Body text.',
        ]);
        self::assertIsString($review['id'] ?? null);
        return (string) $review['id'];
    }

    /** Insert one free queue row directly (bypasses enqueueFromOrder). */
    private function seedQueueRow(string $orderId, string $lineId, string $customerId, string $status = 'pending', int $attempts = 0): string
    {
        $id = Ids::new();
        $now = date('Y-m-d H:i:s');
        Database::table('ext_review_requests_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId,
            'customer_id' => $customerId, 'customer_email' => $customerId . '@test.local',
            'customer_name' => 'Lan Test', 'product_id' => 'prod-1', 'product_name' => 'Silk dress',
            'delivered_at' => date('Y-m-d H:i:s', time() - 22 * 86400),
            'due_at' => date('Y-m-d H:i:s', time() - 3600),
            'status' => $status, 'sent_at' => null,
            'attempts' => $attempts, 'last_error' => null,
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
        $this->enableFree();
        $admin = $this->token('admin');
        $cases = [
            ['GET', '/api/ext/siro/review-requests/admin/overview', []],
            ['GET', '/api/ext/siro/review-requests/admin/requests', []],
            ['GET', '/api/ext/siro/review-requests/admin/settings', []],
            ['PUT', '/api/ext/siro/review-requests/admin/settings', ['delay_days' => 5]],
        ];
        foreach ($cases as [$method, $path, $body]) {
            $res = $this->call($method, $path, $body, $this->noScopeHeaders($admin['access']));
            self::assertSame(400, $res['status'], $method . ' ' . $path . ': ' . (string) json_encode($res['json']));
        }
    }

    public function testUpdateSettingsSaveFailureReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        // The settings table is gone: saveSettings throws a PDOException
        // (not InvalidArgumentException), so the controller answers 422
        // with the generic 'Settings could not be saved'.
        $this->dropTable('ext_review_requests_settings');
        $res = $this->call('PUT', '/api/ext/siro/review-requests/admin/settings', ['delay_days' => 5], $this->headers($admin['access']));
        self::assertSame(422, $res['status'], (string) json_encode($res['json']));
        self::assertStringContainsString('Settings could not be saved', (string) json_encode($res['json']));
    }

    // ------------------------------------------------------------ service: statics + listeners

    public function testDefaultScopeReturnsPlatformDefaults(): void
    {
        self::assertSame(['store_id' => 'default', 'channel_id' => 'web'], ReviewRequestsService::defaultScope());
    }

    public function testOnFulfillmentDeliveredFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->dropTable('fulfillment_orders');
        $this->plugin()->onFulfillmentDelivered(['fulfillment_id' => 'f-cov-1']);
        self::assertTrue(true);
    }

    public function testOnOrderDeliveredFailureIsSwallowed(): void
    {
        $this->enableFree();
        // enqueueFromOrder throws (orders table gone) and the listener
        // catches it — unlike Pro's onOrderDelivered, Free enqueues
        // directly inside the listener's try.
        $this->dropTable('orders');
        $this->plugin()->onOrderDelivered(['order_id' => 'order-1']);
        self::assertTrue(true);
    }

    public function testOnReviewSubmittedFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->dropTable('product_reviews');
        $this->plugin()->onReviewSubmitted(['review_id' => 'r-cov-1']);
        self::assertTrue(true);
    }

    public function testOnDueTickFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->dropTable('ext_review_requests_queue');
        $summary = $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame(['processed' => 0, 'sent' => 0, 'failed' => 0, 'superseded' => 0, 'skipped' => 0, 'retried' => 0], $summary);
    }

    // ------------------------------------------------------------ enqueue

    public function testEnqueueUnknownOrderFails(): void
    {
        $this->enableFree();
        $counts = $this->plugin()->enqueueFromOrder('ghost-order', date('Y-m-d H:i:s'));
        self::assertSame(['enqueued' => 0, 'skipped_guest' => 0, 'failed' => 1], $counts);
    }

    public function testEnqueueUnresolvableCustomerFails(): void
    {
        $this->enableFree();
        // No customer profile and no auth user for this stamp: the
        // engagement resolution throws and the order fails closed.
        $this->seedOrder('order-1', 'ghost-123', 'delivered');
        $counts = $this->plugin()->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(1, $counts['failed']);
        self::assertSame([], $this->queueRows());
    }

    public function testEnqueueInvalidEmailFails(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'not-an-email', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        $counts = $this->plugin()->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(1, $counts['failed']);
        self::assertSame([], $this->queueRows());
    }

    public function testEnqueueOrderWithoutLinesFails(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'cust-1@test.local', true);
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $counts = $this->plugin()->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(1, $counts['failed']);
        self::assertSame([], $this->queueRows());
    }

    public function testEnqueueBlankLineIdFails(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'cust-1@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        // A line row whose id is the empty string: neither order_line_id
        // nor id resolves to a line id, so the line fails and is skipped.
        Database::table('order_lines')->insert([
            'id' => '', 'order_id' => 'order-1', 'variant_id' => 'var-1',
            'sku' => 'SKU-blank', 'name' => 'Blank line', 'qty' => 1, 'unit_price_minor' => 1000,
        ]);
        $counts = $this->plugin()->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(1, $counts['failed']);
        self::assertSame([], $this->queueRows());
    }

    public function testEnqueueLineInsertRaceReturnsNull(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'cust-1@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        Database::connection()->exec("CREATE TRIGGER rr_queue_insert_fail_cov BEFORE INSERT ON ext_review_requests_queue BEGIN SELECT RAISE(ABORT, 'queue insert blocked for test'); END;");
        try {
            $counts = $this->plugin()->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_insert_fail_cov');
        }
        self::assertSame(0, $counts['enqueued']);
        self::assertSame([], $this->queueRows());
    }

    // ------------------------------------------------------------ due processing

    public function testProcessRowClaimFailureSkips(): void
    {
        $this->enableFree();
        $this->deliverOrder('order-1', 'cust-1', 22);
        Database::connection()->exec("CREATE TRIGGER rr_queue_update_fail_cov BEFORE UPDATE ON ext_review_requests_queue BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDue(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_update_fail_cov');
        }
        self::assertSame(1, $summary['processed']);
        self::assertSame(1, $summary['skipped']);
        self::assertSame('pending', $this->queueRows()[0]['status']);
    }

    public function testMarkStatusFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->deliverOrder('order-1', 'cust-1', 22);
        // Flush the listeners so the review submission does NOT cancel
        // the row via the event path; the processor must find the review
        // itself and supersede the row.
        Event::flush();
        $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        // Only abort updates that change the status: the claim UPDATE
        // (status untouched) must succeed so the flow reaches markStatus.
        Database::connection()->exec("CREATE TRIGGER rr_queue_update_fail_cov2 BEFORE UPDATE ON ext_review_requests_queue WHEN NEW.status <> 'pending' BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDue(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_update_fail_cov2');
        }
        self::assertSame(1, $summary['superseded']);
        self::assertSame('pending', $this->queueRows()[0]['status']);
    }

    public function testMarkFailedFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'cust-1@test.local', true);
        $rowId = $this->seedQueueRow('ghost-order', 'line-1', 'cust-1');
        // Only abort updates that set last_error: the claim UPDATE (which
        // leaves last_error alone) must succeed so the flow reaches
        // markFailed.
        Database::connection()->exec("CREATE TRIGGER rr_queue_update_fail_cov3 BEFORE UPDATE ON ext_review_requests_queue WHEN NEW.last_error IS NOT NULL BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDue(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_update_fail_cov3');
        }
        self::assertSame(1, $summary['failed']);
        $row = $this->firstRow('SELECT * FROM ext_review_requests_queue WHERE id = ?', [$rowId]);
        self::assertSame('pending', $row['status'] ?? null);
        self::assertSame(1, (int) ($row['attempts'] ?? 0), 'the claim UPDATE ran before the failed mark');
    }

    public function testMarkAttemptFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->deliverOrder('order-1', 'cust-1', 22);
        // Script the next mail send to fail; the row retries.
        $this->mailResults[] = false;
        Database::connection()->exec("CREATE TRIGGER rr_queue_update_fail_cov4 BEFORE UPDATE ON ext_review_requests_queue WHEN NEW.last_error IS NOT NULL BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $summary = $this->plugin()->processDue(date('Y-m-d H:i:s'), 100);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_update_fail_cov4');
        }
        self::assertSame(1, $summary['retried']);
        $row = $this->queueRows()[0];
        self::assertSame('pending', $row['status']);
        self::assertSame(1, (int) ($row['attempts'] ?? 0), 'the claim UPDATE ran before the failed mark');
        self::assertArrayHasKey('last_error', $row);
        self::assertNull($row['last_error'], 'the aborted mark left last_error unset');
    }

    public function testCancelPendingFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->deliverOrder('order-1', 'cust-1', 22);
        Database::connection()->exec("CREATE TRIGGER rr_queue_update_fail_cov5 BEFORE UPDATE ON ext_review_requests_queue BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $this->submitReview('cust-1', 'prod-1', 'order-1', 'line-1', 5);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_update_fail_cov5');
        }
        // The review submission itself succeeds; only the pending-cancel
        // failed, so the row stays pending.
        self::assertSame('pending', $this->queueRows()[0]['status']);
    }

    public function testHasMarketingConsentFailureReturnsFalse(): void
    {
        $this->enableFree();
        $this->deliverOrder('order-1', 'cust-1', 22);
        // A consent lookup that throws: hasMarketingConsent catches and
        // returns false, so the row fails as consent_revoked.
        // (ConsentService is final, so no subclass fake: rebind the
        // container to a throwing closure instead. clear() first — a
        // singleton resolved by an earlier test would shadow the binding.)
        $container = Container::getInstance();
        $container->clear();
        $container->bind(ConsentService::class, static function (): never {
            throw new \RuntimeException('consent boom for test');
        });
        try {
            $summary = $this->plugin()->processDue(date('Y-m-d H:i:s'), 100);
        } finally {
            Container::setInstance(new Container());
        }
        self::assertSame(1, $summary['failed']);
        $row = $this->queueRows()[0];
        self::assertSame('failed', $row['status']);
        self::assertSame('consent_revoked', $row['last_error']);
    }

    // ------------------------------------------------------------ resend + settings

    public function testResendFailureReturnsNull(): void
    {
        $this->enableFree();
        $rowId = $this->seedQueueRow('order-1', 'line-1', 'cust-1', 'failed');
        Database::connection()->exec("CREATE TRIGGER rr_queue_update_fail_cov6 BEFORE UPDATE ON ext_review_requests_queue BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $result = $this->plugin()->resend($rowId);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_queue_update_fail_cov6');
        }
        self::assertNull($result);
    }

    public function testSettingsDefaultsWhenNoRow(): void
    {
        $this->enableFree();
        $settings = $this->plugin()->settings(new CommerceScope('other', 'web', 'en', 'VND'));
        self::assertArrayHasKey('id', $settings);
        self::assertNull($settings['id']);
        self::assertSame('other', $settings['store_id'] ?? null);
        self::assertTrue($settings['enabled'] ?? false);
        self::assertSame(7, $settings['delay_days'] ?? null);
    }

    public function testSaveSettingsInsertFailureThrows(): void
    {
        $this->enableFree();
        Database::connection()->exec("CREATE TRIGGER rr_settings_insert_fail_cov BEFORE INSERT ON ext_review_requests_settings BEGIN SELECT RAISE(ABORT, 'settings insert blocked for test'); END;");
        try {
            $this->plugin()->saveSettings(new CommerceScope('other', 'web', 'en', 'VND'), ['delay_days' => 5]);
            self::fail('Expected saveSettings to fail when the insert fails and no row exists');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be saved', $exception->getMessage());
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS rr_settings_insert_fail_cov');
        }
    }

    // ------------------------------------------------------------ extension

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        self::assertSame(['delay_days' => 7, 'enabled' => true], (new ReviewRequestsExtension())->config());
    }

    public function testBootSeedFailureIsBestEffort(): void
    {
        $this->enableFree();
        $this->dropTable('ext_review_requests_settings');
        // boot() must not throw when settings seeding fails.
        (new ReviewRequestsExtension())->boot();
        self::assertTrue(true);
    }

    public function testIsHookEnabledReturnsTrueWhenLookupFails(): void
    {
        $this->enableFree();
        $this->dropTable('extensions');
        Model::clearIdentityMap();
        self::assertTrue(ReviewRequestsExtension::isHookEnabled());
    }
}
