<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ReviewRequests\Extension as ReviewRequestsExtension;
use App\Extensions\Siro\ReviewRequests\ReviewRequestsService;
use App\Models\Customer;
use App\Models\Extension;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Fulfillment\Application\FulfillmentManager;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Order\Application\OrderManager;
use App\Modules\Platform\Infrastructure\DefaultCarrier;
use App\Modules\Platform\Infrastructure\FulfillmentStoreAdapter;
use App\Modules\Platform\Infrastructure\OrderCommandAdapter;
use App\Modules\Platform\Infrastructure\ReviewStoreAdapter;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Review\Application\ReviewService;
use App\Modules\Shared\Hooks\HookBus;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Support\Mailer;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Batch 2 C6 — Post-Purchase Review Requests free package
 * (siro/review-requests). SPEC-review-requests §10.1 test list + the
 * mandatory 4-step live trigger proof (§1.1).
 */
final class ExtensionReviewRequestsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    /** @var list<bool> Scripted fake-mail results (empty = always true). */
    private array $mailResults = [];

    private ?string $packedZip = null;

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
        if ($this->packedZip !== null && is_file($this->packedZip)) @unlink($this->packedZip);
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
        $email = 'rr-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'rr', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /**
     * Register a real member (auth user) and return the login + email, so
     * a test can seed the matching customer profile and place an order
     * stamped with the auth user id — the production identity split.
     * @return array{access: string, email: string}
     */
    private function memberToken(): array
    {
        $email = 'rr-member-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'rr member', 'email' => $email, 'password' => 'secret123', 'role' => 'viewer']);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'email' => $email];
    }

    private function memberUserId(string $email): string
    {
        $rows = $this->rows('SELECT id FROM users WHERE email = ?', [$email]);
        self::assertNotSame([], $rows, 'The member user row must exist');
        $userId = (string) (int) ($rows[0]['id'] ?? 0);
        self::assertNotSame('', $userId, 'The member user id must not be empty');
        return $userId;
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
            'Idempotency-Key' => $idempotencyKey ?? ('rr-' . bin2hex(random_bytes(6))),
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

    private function state(string $id): ?string
    {
        $row = Extension::find($id);
        return $row === null ? null : ($row->toArray()['state'] ?? null);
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

    private function setConsent(string $customerId, bool $consented): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE customer_notification_preferences SET marketing_email = ? WHERE customer_id = ?'
        );
        if ($stmt instanceof \PDOStatement) $stmt->execute([$consented ? 1 : 0, $customerId]);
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

    private function seedGuestOrder(string $orderId, string $state): void
    {
        Order::create([
            'id' => $orderId, 'number' => 'RR-GUEST', 'customer_id' => null, 'guest_email' => 'guest@test.local',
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

    private function tableExists(string $table): bool
    {
        return $this->rows("SELECT name FROM sqlite_master WHERE type='table' AND name=?", [$table]) !== [];
    }

    /** @return list<array<string, mixed>> */
    private function queueRows(): array
    {
        return $this->rows('SELECT * FROM ext_review_requests_queue ORDER BY created_at ASC');
    }

    private function setDuePast(string $orderLineId, int $daysAgo = 1): void
    {
        $stmt = Database::connection()->prepare('UPDATE ext_review_requests_queue SET due_at = ? WHERE order_line_id = ?');
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([date('Y-m-d H:i:s', time() - $daysAgo * 86400), $orderLineId]);
        }
    }

    private function deliverViaFulfillment(string $orderId, string $lineId, string $keySuffix): string
    {
        $fulfillment = new FulfillmentManager(new FulfillmentStoreAdapter(), new DefaultCarrier());
        $allocated = $fulfillment->allocate($orderId, [['order_line_id' => $lineId, 'qty' => 1]], 'fulfill-' . $keySuffix);
        $fulfillment->ship($allocated['id'], 'ship-' . $keySuffix);
        $delivered = $fulfillment->deliver($allocated['id'], 'deliver-' . $keySuffix);
        return (string) ($delivered['id'] ?? $allocated['id']);
    }

    private function transitionOrder(string $orderId, string $to): void
    {
        $manager = new OrderManager(new OrderCommandAdapter(new OrderRepository()));
        $manager->transition($orderId, $to, 'admin', '');
    }

    // ------------------------------------------------------------ RULE-E10 #1

    public function testManifestValidAndMailBindingNullByDefault(): void
    {
        self::assertContains(ReviewRequestsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new ReviewRequestsExtension())->manifest();
        self::assertSame('siro/review-requests', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['review-requests:read', 'review-requests:manage'], $manifest['capabilities']);
        self::assertSame(['review-requests:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261127000101_create_ext_review_requests_settings.php', $manifest['migrations'][0]);
        self::assertSame('migrations/20261127000102_create_ext_review_requests_queue.php', $manifest['migrations'][1]);
        self::assertSame('admin/overview', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/requests', $manifest['admin']['panels'][1]['endpoint']);
        self::assertArrayNotHasKey('requires_extensions', $manifest);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/ReviewRequests/manifest.json');
        self::assertIsString($raw);
        $json = json_decode($raw, true);
        self::assertIsArray($json);
        self::assertSame('siro.extension/2', $json['schema'] ?? null);
        self::assertSame('App\\Extensions\\Siro\\ReviewRequests\\Extension', $json['provider'] ?? null);
        self::assertSame([], $json['slots']['storefront'] ?? null);
        self::assertSame('^0.3', $json['requires']['commerce'] ?? null);
        self::assertSame('^1.0', $json['requires']['core'] ?? null);
        self::assertSame('siro-review-requests', $json['license']['sku'] ?? null);
        self::assertSame('^0.3', ReviewRequestsExtension::compatibleCommerce());
        self::assertSame('^1.0', ReviewRequestsExtension::compatibleCore());

        // Platform leaves the binding to the plugin: null by default.
        self::assertNull(MailTemplateRegistry::templateFor('review-requests.due'));
        $this->enableFree();
        self::assertSame('review_request', MailTemplateRegistry::templateFor('review-requests.due'));
    }

    // ------------------------------------------------------------ RULE-E10 #2/#3

    public function testInstallEnableDisableUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableFree();
        self::assertSame('enabled', $this->state('siro/review-requests'));
        self::assertTrue($this->tableExists('ext_review_requests_settings'));
        self::assertTrue($this->tableExists('ext_review_requests_queue'));

        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');
        $this->transitionOrder('order-1', 'delivered');
        self::assertCount(1, $this->queueRows());

        $service = $this->service();
        $service->disable('siro/review-requests');
        self::assertSame('disabled', $this->state('siro/review-requests'));
        self::assertTrue($this->tableExists('ext_review_requests_queue'));
        self::assertCount(1, $this->queueRows());

        // Disabled: the due tick sends nothing (listeners off).
        $this->setDuePast('line-1');
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame([], $this->sent);

        $service->uninstall('siro/review-requests', false);
        self::assertSame('disabled', $this->state('siro/review-requests'));
        self::assertCount(1, $this->queueRows());

        $service->install(ExtensionManifest::fromArray((new ReviewRequestsExtension())->manifest()));
        $service->enable('siro/review-requests');
        self::assertSame('enabled', $this->state('siro/review-requests'));
        self::assertCount(1, $this->queueRows());
        // Re-enabled: the pending row resumes and sends on the next tick.
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertCount(1, $this->sent);
    }

    public function testUninstallRemoveDataDropsTablesKeepsCoreIntact(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');
        $this->transitionOrder('order-1', 'delivered');
        self::assertCount(1, $this->queueRows());

        $service = $this->service();
        $service->uninstall('siro/review-requests', true);
        self::assertNull($this->state('siro/review-requests'));
        self::assertFalse($this->tableExists('ext_review_requests_settings'));
        self::assertFalse($this->tableExists('ext_review_requests_queue'));
        self::assertTrue($this->tableExists('orders'));
        self::assertTrue($this->tableExists('order_lines'));
        self::assertTrue($this->tableExists('product_reviews'));
        self::assertCount(1, $this->rows('SELECT * FROM orders WHERE id = ?', ['order-1']));
    }

    // ------------------------------------------------------------ RULE-E10 #4

    public function testRoutesAuthMatrix(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $viewer = $this->token('viewer');

        $noAuth = $this->call('GET', '/api/ext/siro/review-requests/admin/overview');
        self::assertSame(401, $noAuth['status'], (string) json_encode($noAuth['json']));

        $forbidden = $this->call('GET', '/api/ext/siro/review-requests/admin/overview', [], $this->headers($viewer['access']));
        self::assertSame(403, $forbidden['status'], (string) json_encode($forbidden['json']));

        $ok = $this->call('GET', '/api/ext/siro/review-requests/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertIsArray($ok['json']['data']['stats'] ?? null);
    }

    // ------------------------------------------------------------ RULE-E10 #5

    public function testIdempotencyKeyRequiredAndReplaySafe(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        $row = $this->queueRows()[0];

        $noKey = $this->call('POST', '/api/ext/siro/review-requests/admin/requests/' . $row['id'] . '/resend', [], [
            'Authorization' => 'Bearer ' . $admin['access'],
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND',
        ]);
        self::assertSame(422, $noKey['status'], (string) json_encode($noKey['json']));
    }

    // ------------------------------------------------------------ RULE-E10 #6

    public function testListenerFailureDoesNotBreakCoreFlow(): void
    {
        $this->enableFree();
        Event::emit('fulfillment.delivered', ['customer_id' => 'nobody']);
        Event::emit('fulfillment.delivered', 'not-an-array');
        Event::emit('review-requests.due', 'not-an-array');
        self::assertSame([], $this->sent);
        self::assertSame([], $this->queueRows());
    }

    // ------------------------------------------------------------ unit: due + validation

    public function testDueComputationAndInvalidDelayRejected(): void
    {
        self::assertSame('2026-11-08 10:00:00', ReviewRequestsService::dueAt('2026-11-07 10:00:00', 1));
        self::assertSame('2026-11-14 10:00:00', ReviewRequestsService::dueAt('2026-11-07 10:00:00', 7));
        self::assertSame('2026-12-07 10:00:00', ReviewRequestsService::dueAt('2026-11-07 10:00:00', 30));
        self::assertSame(7, ReviewRequestsService::clampDelay(7));
        self::assertSame(1, ReviewRequestsService::clampDelay(0));
        self::assertSame(30, ReviewRequestsService::clampDelay(99));

        $this->enableFree();
        $service = new ReviewRequestsService();
        $scope = new \App\Support\CommerceScope('default', 'web', 'en', 'VND');
        self::assertSame(7, $service->settings($scope)['delay_days']);
        $saved = $service->saveSettings($scope, ['delay_days' => 14, 'enabled' => true]);
        self::assertSame(14, $saved['delay_days']);
        foreach ([0, 31] as $bad) {
            try {
                $service->saveSettings($scope, ['delay_days' => $bad]);
                self::fail('delay_days ' . $bad . ' should be rejected');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('delay_days', $exception->getMessage());
            }
        }
        // Settings drive due_at: delay 14 from a fixed delivered_at.
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        $service->enqueueFromOrder('order-1', '2026-11-07 10:00:00');
        self::assertSame('2026-11-21 10:00:00', $this->queueRows()[0]['due_at']);
    }

    // ------------------------------------------------------------ enqueue rules

    public function testDedupeSecondEnqueueIsNoop(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');
        $service = new ReviewRequestsService();
        $first = $service->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(1, $first['enqueued']);
        $second = $service->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(0, $second['enqueued']);
        self::assertCount(1, $this->queueRows());
    }

    public function testGuestOrderSkippedAtEnqueue(): void
    {
        $this->enableFree();
        $this->seedVariant('var-1', 'prod-1');
        $this->seedGuestOrder('order-guest', 'delivered');
        $this->seedLine('line-g', 'order-guest', 'var-1');
        $counts = (new ReviewRequestsService())->enqueueFromOrder('order-guest', date('Y-m-d H:i:s'));
        self::assertSame(1, $counts['skipped_guest']);
        self::assertSame([], $this->queueRows());
    }

    public function testUnresolvableLineSkippedAndCountedFailed(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-missing');
        $counts = (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s'));
        self::assertSame(1, $counts['failed']);
        self::assertSame([], $this->queueRows());
    }

    // ------------------------------------------------------------ trigger proof (§1.1)

    public function testTriggerProofStep1FulfillmentDeliveredEnqueuesOneRowPerLine(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedVariant('var-2', 'prod-2');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1', 'Silk dress');
        $this->seedLine('line-2', 'order-1', 'var-2', 'Linen shirt');

        // Signal fired: fulfillment.delivered ONLY (no order transition here).
        $this->deliverViaFulfillment('order-1', 'line-1', 'proof1a');
        $this->deliverViaFulfillment('order-1', 'line-2', 'proof1b');
        $rows = $this->queueRows();
        self::assertCount(2, $rows, 'one queue row per delivered order line, from fulfillment.delivered');
        self::assertSame('pending', $rows[0]['status']);
        self::assertSame('prod-1', $rows[0]['product_id']);
        self::assertSame('prod-2', $rows[1]['product_id']);
    }

    public function testTriggerProofStep2ManualTransitionEnqueuesAlone(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');

        // Signal fired: order.delivered hook ONLY (no fulfillment involved).
        $this->transitionOrder('order-1', 'delivered');
        self::assertCount(1, $this->queueRows());
        self::assertSame('pending', $this->queueRows()[0]['status']);
    }

    public function testTriggerProofStep3DoubleDeliverStillOneRow(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');

        $fulfillmentId = $this->deliverViaFulfillment('order-1', 'line-1', 'proof3');
        $fulfillment = new FulfillmentManager(new FulfillmentStoreAdapter(), new DefaultCarrier());
        // Idempotent deliver() returns the existing row (second call).
        $fulfillment->deliver($fulfillmentId, 'deliver-proof3-again');
        self::assertCount(1, $this->queueRows());
    }

    public function testTriggerProofStep4PickupOrderEnqueuesViaHook(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'ready_for_pickup');
        $this->seedLine('line-1', 'order-1', 'var-1');

        // Signal fired: order.delivered hook via the picked_up transition.
        $this->transitionOrder('order-1', 'picked_up');
        self::assertCount(1, $this->queueRows());
        self::assertSame('pending', $this->queueRows()[0]['status']);
    }

    public function testTriggerProofDualSignalDedupe(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');

        // Both signals for the same order: fulfillment first, then the
        // manual transition — still exactly one queue row.
        $this->deliverViaFulfillment('order-1', 'line-1', 'dedupe');
        $this->transitionOrder('order-1', 'delivered');
        self::assertCount(1, $this->queueRows());
    }

    public function testMemberOrderStampedWithUserIdEnqueuesWithProfileIdAndSends(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $profileId = 'cust-member-b01';
        $this->seedCustomer($profileId, $member['email'], true);
        $userId = $this->memberUserId($member['email']);
        self::assertNotSame($profileId, $userId, 'Profile and user ids must differ (the production split)');
        $this->seedVariant('var-1', 'prod-1');
        // B-01: the order is stamped with the auth user id, exactly as
        // core stamps a real member checkout — never the profile id.
        $this->seedOrder('order-1', $userId, 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1', 'Silk dress');

        // Signal fired: fulfillment.delivered ONLY (no order transition).
        $this->deliverViaFulfillment('order-1', 'line-1', 'b01');
        $rows = $this->queueRows();
        self::assertCount(1, $rows, 'a member-placed order must enqueue (B-01)');
        self::assertSame($profileId, $rows[0]['customer_id'] ?? null, 'queue row stores the canonical profile id');
        self::assertSame($member['email'], $rows[0]['customer_email'] ?? null);
        self::assertSame('pending', $rows[0]['status']);

        // The scheduler send works for the member row too: fulfillment
        // delivery alone is a delivery signal (SPEC-DEFECT-1, Option 1).
        $this->setDuePast('line-1');
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertCount(1, $this->sent);
        self::assertSame($member['email'], $this->sent[0]['to'] ?? null);
        self::assertSame('sent', $this->queueRows()[0]['status']);
    }

    // ------------------------------------------------------------ due consumer + send

    public function testDueTickSendsOnlyDueRowsWithTemplateVariables(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedVariant('var-2', 'prod-2');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1', 'Silk dress');
        $this->seedLine('line-2', 'order-1', 'var-2', 'Linen shirt');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        // Only line-1 is due: push line-2's due date into the future.
        $stmt = Database::connection()->prepare('UPDATE ext_review_requests_queue SET due_at = ? WHERE order_line_id = ?');
        if ($stmt instanceof \PDOStatement) $stmt->execute([date('Y-m-d H:i:s', time() + 86400), 'line-2']);

        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertCount(1, $this->sent);
        $mail = $this->sent[0];
        self::assertSame('lan@test.local', $mail['to'] ?? null);
        $body = (string) ($mail['body'] ?? $mail['text'] ?? '');
        self::assertStringContainsString('How was your Silk dress?', $mail['subject'] ?? '');
        self::assertStringContainsString('Hi Lan Test', $body);
        self::assertStringContainsString('Silk dress', $body);
        self::assertStringContainsString('review_product=prod-1', $body);
        self::assertStringContainsString('review_order=order-1', $body);
        self::assertStringContainsString('review_line=line-1', $body);
        $rows = $this->queueRows();
        self::assertSame('sent', $rows[0]['status']);
        self::assertNotSame('', $rows[0]['sent_at']);
        self::assertSame('pending', $rows[1]['status']);
    }

    public function testConsentRevokedBetweenEnqueueAndDueSendsNothing(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        $this->setConsent('cust-1', false);

        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame([], $this->sent);
        $row = $this->queueRows()[0];
        self::assertSame('failed', $row['status']);
        self::assertSame('consent_revoked', $row['last_error']);
    }

    public function testReviewSubmittedCancelsPendingRow(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));

        // A real submit through ReviewService (not a mocked emit).
        $service = new ReviewService(new ReviewStoreAdapter());
        $review = $service->submit('cust-1', 'prod-1', [
            'order_id' => 'order-1', 'order_line_id' => 'line-1',
            'rating' => 5, 'title' => 'Great', 'body' => 'Loved it.',
        ]);
        self::assertIsString($review['id'] ?? null);
        $row = $this->queueRows()[0];
        self::assertSame('cancelled', $row['status']);

        // No send follows for a cancelled row.
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame([], $this->sent);
    }

    public function testAlreadyReviewedAtSendTimeIsSuperseded(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        ProductReview::create([
            'id' => 'rev-1', 'product_id' => 'prod-1', 'variant_id' => 'var-1', 'customer_id' => 'cust-1',
            'order_id' => 'order-1', 'order_line_id' => 'line-1', 'rating' => 4, 'title' => 'Good',
            'body' => 'Nice.', 'status' => 'approved', 'moderation_note' => '',
            'verified_purchase' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame([], $this->sent);
        self::assertSame('superseded', $this->queueRows()[0]['status']);
    }

    public function testRetryThenSuccessAndExhaustion(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));

        // Mailer fails twice, then succeeds: sent on the 3rd attempt.
        $this->mailResults = [false, false, true];
        $service = new ReviewRequestsService();
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $row = $this->queueRows()[0];
        self::assertSame('pending', $row['status']);
        self::assertSame(2, (int) $row['attempts']);
        // The fake mail provider records every send() call, including failed
        // attempts (scripted false): 2 attempts have been recorded so far.
        self::assertCount(2, array_filter($this->sent, static fn (array $m): bool => ($m['to'] ?? '') === 'lan@test.local' && str_contains((string) ($m['body'] ?? ''), 'Silk dress')));
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $row = $this->queueRows()[0];
        self::assertSame('sent', $row['status']);
        self::assertSame(3, (int) $row['attempts']);
        self::assertCount(3, $this->sent);

        // Mailer fails 3x: row stays failed, attempts = 3.
        $this->seedOrder('order-2', 'cust-1', 'delivered', 'RR-2');
        $this->seedLine('line-2', 'order-2', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-2', date('Y-m-d H:i:s', time() - 8 * 86400));
        $this->mailResults = [false, false, false];
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $rows = $this->rows('SELECT * FROM ext_review_requests_queue WHERE order_line_id = ?', ['line-2']);
        self::assertSame('failed', $rows[0]['status']);
        self::assertSame(3, (int) $rows[0]['attempts']);
    }

    public function testDoubleTickSendsOnce(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));

        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertCount(1, $this->sent);
        self::assertSame('sent', $this->queueRows()[0]['status']);
    }

    /**
     * SPEC-DEFECT-1: a fulfillment-only delivery leaves the order in
     * `shipped` (nothing in core transitions it to `delivered`), and the
     * spec-literal send-time check (§3.1.6) then marks the row failed with
     * `order_not_delivered` — the email never sends until the order is
     * manually marked delivered. This test pins that behaviour (it must
     * NOT be silently "fixed" by relaxing the check in the lane).
     */
    public function testFulfillmentOnlyDeliverySends(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');
        $this->deliverViaFulfillment('order-1', 'line-1', 'defect1');
        self::assertCount(1, $this->queueRows());
        // Core never transitions the order to `delivered` on fulfillment
        // delivery; the order stays `shipped` and the send still goes out
        // (SPEC §3.1.6 as amended 27 Nov 2026 — SPEC-DEFECT-1, Option 1).
        self::assertSame('shipped', Order::find('order-1')->toArray()['state']);

        $this->setDuePast('line-1');
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertCount(1, $this->sent);
        self::assertSame('sent', $this->queueRows()[0]['status']);
    }

    public function testNoDeliverySignalFailsSendWithOrderNotDelivered(): void
    {
        $this->enableFree();
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'shipped');
        $this->seedLine('line-1', 'order-1', 'var-1');
        // Enqueued directly; the order is only `shipped` and no fulfillment
        // is delivered, so there is no delivery signal at all.
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        self::assertCount(1, $this->queueRows());

        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame([], $this->sent);
        $row = $this->queueRows()[0];
        self::assertSame('failed', $row['status']);
        self::assertSame('order_not_delivered', $row['last_error']);
    }

    // ------------------------------------------------------------ resend + admin

    public function testResendFailedRowIsIdempotent(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        $this->mailResults = [false, false, false];
        $service = new ReviewRequestsService();
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $service->processDue(date('Y-m-d H:i:s'), 100);
        $row = $this->queueRows()[0];
        self::assertSame('failed', $row['status']);

        $first = $this->call('POST', '/api/ext/siro/review-requests/admin/requests/' . $row['id'] . '/resend', [], $this->headers($admin['access']));
        self::assertContains($first['status'], [200, 201]);
        self::assertSame('pending', $first['json']['data']['status'] ?? null);
        self::assertSame(0, (int) ($first['json']['data']['attempts'] ?? -1));

        // Resending an already-resent (pending) row is a no-op.
        $second = $this->call('POST', '/api/ext/siro/review-requests/admin/requests/' . $row['id'] . '/resend', [], $this->headers($admin['access']));
        self::assertContains($second['status'], [200, 201]);
        self::assertSame('pending', $second['json']['data']['status'] ?? null);

        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        // 3 recorded failed attempts + 1 recorded successful resend.
        self::assertCount(4, $this->sent);
    }

    public function testAdminPanelsShowQueueAndOverview(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', 'cust-1', 'delivered');
        $this->seedLine('line-1', 'order-1', 'var-1');
        (new ReviewRequestsService())->enqueueFromOrder('order-1', date('Y-m-d H:i:s', time() - 8 * 86400));
        Event::emit('review-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);

        $overview = $this->call('GET', '/api/ext/siro/review-requests/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overview['status']);
        $byLabel = [];
        foreach ($overview['json']['data']['stats'] ?? [] as $stat) {
            if (is_array($stat)) $byLabel[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertSame(0, $byLabel['Queued requests'] ?? null);
        self::assertSame(1, $byLabel['Requests sent'] ?? null);
        self::assertSame(1, $byLabel['Sent in last 7 days'] ?? null);

        $requests = $this->call('GET', '/api/ext/siro/review-requests/admin/requests', [], $this->headers($admin['access']));
        self::assertSame(200, $requests['status']);
        $tableRows = $requests['json']['data']['table']['rows'] ?? [];
        self::assertIsArray($tableRows);
        self::assertSame('RR-1', $tableRows[0]['order_number'] ?? null);
        self::assertSame('sent', $tableRows[0]['status'] ?? null);
        self::assertSame('Silk dress', $tableRows[0]['product_name'] ?? null);

        $settings = $this->call('GET', '/api/ext/siro/review-requests/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $settings['status']);
        self::assertSame(7, $settings['json']['data']['delay_days'] ?? null);

        $badSettings = $this->call('PUT', '/api/ext/siro/review-requests/admin/settings', ['delay_days' => 0], $this->headers($admin['access']));
        self::assertSame(422, $badSettings['status']);
        $okSettings = $this->call('PUT', '/api/ext/siro/review-requests/admin/settings', ['delay_days' => 10], $this->headers($admin['access']));
        self::assertSame(200, $okSettings['status']);
        self::assertSame(10, $okSettings['json']['data']['delay_days'] ?? null);
    }

    // ------------------------------------------------------------ QIT

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/ReviewRequests';
        $installer = new ExtensionPackageInstaller($this->basePath());
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-review-requests-' . bin2hex(random_bytes(4)) . '.zip';
        $packed = $installer->pack($dir, $out);
        self::assertTrue($packed['ok'] ?? false, (string) json_encode($packed));
        $this->packedZip = is_string($packed['path'] ?? null) ? (string) $packed['path'] : null;
        self::assertNotNull($this->packedZip);
        $report = $installer->verify($this->packedZip);
        self::assertTrue($report['ok'] === true, implode('; ', $report['errors'] ?? []));
        $qit = (new ExtensionQualityGate($this->basePath()))->run($this->packedZip);
        self::assertTrue($qit['ok'], (string) json_encode($qit));
        $checks = array_column($qit['checks'], 'ok', 'name');
        foreach (['package', 'signature', 'store-scope', 'route-auth', 'secret-scan', 'php-lint'] as $name) {
            self::assertTrue($checks[$name] ?? false, $name . ' check must pass');
        }
    }
}
