<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AbandonedCart\Extension as AbandonedCartExtension;
use App\Extensions\Siro\Affiliate\Extension as AffiliateExtension;
use App\Extensions\Siro\EmailCapturePopup\Extension as EmailCapturePopupExtension;
use App\Extensions\Siro\GdprRequests\Extension as GdprRequestsExtension;
use App\Extensions\Siro\GdprRequests\GdprRequestsController;
use App\Extensions\Siro\GdprRequests\GdprRequestsService;
use App\Extensions\Siro\PreorderSales\Extension as PreorderSalesExtension;
use App\Extensions\Siro\ProductQa\Extension as ProductQaExtension;
use App\Extensions\Siro\ReviewRequests\Extension as ReviewRequestsExtension;
use App\Models\Extension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionMigrationRunner;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shared\Hooks\HookBus;
use App\Providers\CommerceServiceProvider;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use App\Support\Mailer;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Lane B — GDPR Data Requests coverage. Targets the lines the baseline
 * full-suite run left uncovered (service 127, controller 61, Extension 2):
 * guest-submit failure branches, rectification address ownership, resend
 * expiry, guest cancel, shopper list, confirm/cancel/block/close success
 * paths, dry-run state gate, the guest dry-run + erasure branches, the
 * affiliate-empty / no-sibling-tables export branches, download resolve
 * branches, admin-actor table, settings defaults, notify/audit/tick
 * failure handling, the privacy-service container fallback, and the
 * controller scope-400 / empty-route-id branches.
 *
 * Two honest-behaviour notes (asserted as-is, production code untouched):
 * - cancelGuest returns null (404) on an email mismatch — it does NOT
 *   throw; only a cancel in an illegal state throws (422).
 * - The service's check-then-insert race guards (saveSettings insert
 *   catch, reject's null-after-update, transitionRequest's TRANSITIONS
 *   check, onDueTick's catch when no step throws) have no deterministic
 *   trigger in a single-threaded test run and are reported, not forced.
 */
final class ExtensionGdprRequestsCoverageTest extends TestCase
{
    private const EXTENSION_ID = 'siro/gdpr-requests';
    private const BASE = '/api/ext/siro/gdpr-requests';

    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(GdprRequestsExtension::class);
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
            public function send(array $mail): bool
            {
                $this->sent[] = $mail;
                return true;
            }
        });
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        $this->resetMountedRoutes();
        // Export files created by fulfilment live under the default dir.
        $dir = GdprRequestsService::defaultExportDir();
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.json') ?: [] as $file) {
                @unlink($file);
            }
        }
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

    // ------------------------------------------------------------------ setup

    private function lifecycleService(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function enableFree(bool $migrateSiblings = true): void
    {
        $service = $this->lifecycleService();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new GdprRequestsExtension())->manifest()));
        $service->enable(GdprRequestsExtension::id());
        if ($migrateSiblings) $this->migrateSiblingExtensionTables();
        $this->remountRoutes();
    }

    /**
     * The extended §4 coverage reads/writes sibling-extension tables
     * (affiliate, preorder, review-requests, email-capture, product-qa,
     * abandoned-cart). Those extensions are NOT enabled here — only their
     * migrations run, so the tables exist for the seeds and the coverage
     * assertions without booting the siblings.
     */
    private function migrateSiblingExtensionTables(): void
    {
        /** @var list<class-string> $siblings */
        $siblings = [
            AffiliateExtension::class,
            PreorderSalesExtension::class,
            EmailCapturePopupExtension::class,
            ProductQaExtension::class,
            ReviewRequestsExtension::class,
            AbandonedCartExtension::class,
        ];
        foreach ($siblings as $class) {
            $dir = ExtensionMigrationRunner::extensionDir($class);
            if ($dir !== null) ExtensionMigrationRunner::migrate($class::id(), $dir);
        }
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

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'gdpr-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'gdpr', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array{access: string, email: string} */
    private function memberToken(): array
    {
        $email = 'gdpr-member-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'gdpr member', 'email' => $email, 'password' => 'secret123', 'role' => 'viewer']);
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

    /** @return array<string, string> Public (unauthenticated) guest calls: scope + idempotency, no auth. */
    private function publicHeaders(?string $idempotencyKey = null): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('gdpr-' . bin2hex(random_bytes(6))),
        ];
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
            'Idempotency-Key' => $idempotencyKey ?? ('gdpr-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Auth + idempotency, deliberately no scope headers. */
    private function headersWithoutScope(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'gdpr-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> Idempotency only, deliberately no scope headers. */
    private function publicHeadersWithoutScope(): array
    {
        return ['Idempotency-Key' => 'gdpr-' . bin2hex(random_bytes(6))];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed, body: string}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $query = [];
        $uriPath = $path;
        if (str_contains($path, '?')) {
            [$uriPath, $queryString] = explode('?', $path, 2);
            parse_str($queryString, $query);
        }
        $request = new Request($method, $uriPath, $query, $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'body' => $output];
    }

    /**
     * Invoke a controller method directly, bypassing the router (the route
     * always supplies {id}, so the empty-route-id branches are only
     * reachable this way). Mirrors call()'s response capture.
     * @return array{status: int, json: mixed, body: string}
     */
    private function directCall(string $method, Request $request): array
    {
        $controller = new GdprRequestsController();
        try {
            $response = $controller->$method($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true), 'body' => $output];
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    /** A service built exactly as the controller's default: no privacy service injected. */
    private function gdprService(): GdprRequestsService
    {
        return new GdprRequestsService();
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    // ------------------------------------------------------------------- seeds

    private function seedCustomer(string $id, string $email, bool $consented, string $name = 'Lan Test'): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('customers')->insert([
            'id' => $id, 'email' => $email, 'name' => $name,
            'created_at' => $now,
        ]);
        Database::table('customer_notification_preferences')->insert([
            'customer_id' => $id, 'transactional_email' => 1, 'marketing_email' => $consented ? 1 : 0,
            'updated_at' => $now,
        ]);
    }

    private function seedAddress(string $id, string $customerId): void
    {
        Database::table('addresses')->insert([
            'id' => $id, 'customer_id' => $customerId, 'label' => 'home',
            'line1' => '12 Nguyen Hue', 'city' => 'Ho Chi Minh City', 'phone' => '+84900000001',
        ]);
    }

    private function seedProduct(string $id): void
    {
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Test Product', 'slug' => 'test-product-' . $id,
            'status' => 'active', 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedVariant(string $id, string $productId): void
    {
        Database::table('product_variants')->insert([
            'id' => $id, 'product_id' => $productId, 'sku' => 'SKU-' . $id,
            'price_minor' => 100000,
        ]);
    }

    /** @param array{state?: string, number?: string, guest_email?: string|null} $opts */
    private function seedOrder(string $id, string $customerId, array $opts = []): void
    {
        Database::table('orders')->insert([
            'id' => $id, 'number' => $opts['number'] ?? ('ORD-' . $id),
            'customer_id' => $customerId, 'guest_email' => $opts['guest_email'] ?? null,
            'state' => $opts['state'] ?? 'delivered', 'store_id' => 'default', 'channel_id' => 'web',
            'currency' => 'VND', 'subtotal_minor' => 100000, 'grand_total_minor' => 100000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedGuestOrder(string $id, string $email, string $number): void
    {
        Database::table('orders')->insert([
            'id' => $id, 'number' => $number, 'customer_id' => null,
            'guest_email' => $email, 'state' => 'delivered', 'store_id' => 'default', 'channel_id' => 'web',
            'currency' => 'VND', 'subtotal_minor' => 50000, 'grand_total_minor' => 50000,
            'idempotency_key' => 'idem-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedLine(string $id, string $orderId, string $variantId): void
    {
        Database::table('order_lines')->insert([
            'id' => $id, 'order_id' => $orderId, 'variant_id' => $variantId,
            'sku' => 'SKU-' . $variantId, 'name' => 'Test Product', 'qty' => 1,
            'unit_price_minor' => 100000,
        ]);
    }

    private function seedGuestAccess(string $id, string $orderId): void
    {
        Database::table('guest_order_access')->insert([
            'id' => $id, 'order_id' => $orderId, 'token_hash' => hash('sha256', 'tok-' . $id),
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
    }

    private function seedReviewQueue(string $id, string $orderId, string $lineId, string $customerId, string $email): void
    {
        Database::table('ext_review_requests_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId, 'customer_id' => $customerId,
            'customer_email' => $email, 'customer_name' => 'Lan Test',
            'product_id' => 'prod-1', 'product_name' => 'Test Product',
            'delivered_at' => date('Y-m-d H:i:s'), 'due_at' => date('Y-m-d H:i:s', time() + 86400),
            'status' => 'pending', 'idempotency_key' => 'rrq-' . $id, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedSentReviewQueue(string $id, string $orderId, string $lineId, string $customerId, string $email): void
    {
        Database::table('ext_review_requests_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId, 'customer_id' => $customerId,
            'customer_email' => $email, 'customer_name' => 'Lan Test',
            'product_id' => 'prod-1', 'product_name' => 'Test Product',
            'delivered_at' => date('Y-m-d H:i:s'), 'due_at' => date('Y-m-d H:i:s', time() + 86400),
            'status' => 'sent', 'sent_at' => date('Y-m-d H:i:s'), 'idempotency_key' => 'rrq-' . $id,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Guest-owned review-queue row: email is the only link. The column is
     * NOT NULL, so guest rows carry the placeholder 'guest' as customer id
     * (the guest branch matches on customer_email, never on this id). */
    private function seedGuestReviewQueue(string $id, string $orderId, string $lineId, string $email, string $status): void
    {
        Database::table('ext_review_requests_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId, 'customer_id' => 'guest',
            'customer_email' => $email, 'customer_name' => 'Guest buyer',
            'product_id' => 'prod-1', 'product_name' => 'Test Product',
            'delivered_at' => date('Y-m-d H:i:s'), 'due_at' => date('Y-m-d H:i:s', time() + 86400),
            'status' => $status, 'sent_at' => $status === 'pending' ? null : date('Y-m-d H:i:s'),
            'idempotency_key' => 'rrq-' . $id, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedPreorderGuest(string $id, string $orderId, string $lineId, string $email): void
    {
        Database::table('ext_preorder_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId, 'product_id' => 'prod-1',
            'variant_id' => 'var-1', 'customer_id' => null, 'guest_email' => $email,
            'qty' => 1, 'queue_seq' => 1, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedEmailCapture(string $id, string $email, ?string $customerId): void
    {
        Database::table('ext_email_capture_subscribers')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'email' => $email, 'customer_id' => $customerId, 'source' => 'popup',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedOutbox(string $id, string $aggregateId, string $email, string $customerId): void
    {
        Database::table('outbox_messages')->insert([
            'id' => $id, 'event_id' => 'evt-' . $id, 'topic' => 'order.placed',
            'aggregate_type' => 'order', 'aggregate_id' => $aggregateId,
            'payload_json' => json_encode(['customer_id' => $customerId, 'email' => $email]),
            'state' => 'pending',
        ]);
    }

    /**
     * Seed a request row directly, for states the public flows cannot
     * produce (a guest request with no email at all, an already-approved
     * guest export). Columns mirror the migration; ids are arbitrary.
     */
    private function seedGuestRequestRow(string $id, string $type, string $state, array $overrides = []): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('ext_gdpr_requests')->insert(array_merge([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'type' => $type, 'state' => $state, 'customer_id' => null,
            'guest_email_hash' => '', 'guest_email_pending' => null, 'guest_order_id' => null,
            'verify_token_hash' => null, 'verify_expires_at' => null,
            'details_json' => null, 'sla_due_at' => date('Y-m-d H:i:s', time() + 30 * 86400),
            'sla_paused_seconds' => 0, 'download_token_hash' => null, 'download_expires_at' => null,
            'blocked_reason' => null, 'rejection_reason' => null, 'core_privacy_request_id' => null,
            'fulfilled_at' => null, 'closed_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ], $overrides));
    }

    // ------------------------------------------------------------------ readers

    /** @return list<array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $rows = Database::select($sql, $params);
        return array_values(array_filter($rows, 'is_array'));
    }

    /** @return list<array<string, mixed>> */
    private function eventRows(string $requestId): array
    {
        return Database::table('ext_gdpr_request_events')->where('request_id', $requestId)->orderBy('created_at')->get();
    }

    /** @return array<string, mixed>|null */
    private function requestRow(string $id): ?array
    {
        $rows = Database::table('ext_gdpr_requests')->where('id', $id)->get();
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function submitSignedIn(string $access, string $type, array $extra = []): array
    {
        $res = $this->call('POST', self::BASE . '/requests', array_merge(['type' => $type], $extra), $this->headers($access));
        self::assertSame(201, $res['status'], (string) json_encode($res['json']));
        /** @var array<string, mixed> $data */
        $data = $res['json']['data'];
        return $data;
    }

    private function approveRequest(string $adminAccess, string $requestId): array
    {
        $approve = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/approve', [], $this->headers($adminAccess));
        self::assertSame(200, $approve['status'], (string) json_encode($approve['json']));
        return $approve;
    }

    /** @return array{request_id: string, token: string}|null */
    private function urlFromMail(string $to, string $subjectNeedle): ?array
    {
        foreach ($this->sent as $mail) {
            if (($mail['to'] ?? '') !== $to) continue;
            if (!str_contains((string) ($mail['subject'] ?? ''), $subjectNeedle)) continue;
            $body = (string) ($mail['body'] ?? '');
            if (preg_match('/https?:\/\/\S+/', $body, $matches) !== 1) continue;
            $url = rtrim($matches[0], " \t\n\r\"'");
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (isset($query['request_id'], $query['token'])) {
                return ['request_id' => (string) $query['request_id'], 'token' => (string) $query['token']];
            }
        }
        return null;
    }

    /** @return array{request_id: string, token: string}|null */
    private function verifyUrlFromMail(string $to): ?array
    {
        return $this->urlFromMail($to, 'Verify your data request');
    }

    /** @return array{request_id: string, token: string}|null */
    private function downloadUrlFromMail(string $to): ?array
    {
        return $this->urlFromMail($to, 'export ready');
    }

    /** Read the export file behind a download response body ([File: path]). */
    private function downloadFileJson(string $body): ?array
    {
        if (preg_match('/\[File: ([^\]]+)\]/', $body, $matches) !== 1) return null;
        $path = trim($matches[1]);
        if (!is_file($path)) return null;
        $decoded = json_decode((string) file_get_contents($path), true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @return array<string, int> entity => count */
    private function previewByEntity(array $preview): array
    {
        $out = [];
        foreach ($preview as $entry) {
            $out[(string) ($entry['entity'] ?? '')] = (int) ($entry['count'] ?? 0);
        }
        return $out;
    }

    private function mailTo(string $to, string $subjectNeedle): ?array
    {
        foreach ($this->sent as $mail) {
            if (($mail['to'] ?? '') !== $to) continue;
            if (str_contains((string) ($mail['subject'] ?? ''), $subjectNeedle)) return $mail;
        }
        return null;
    }

    // ------------------------------------------------------------------ tests

    public function testDefaultScopeAndExtensionConfig(): void
    {
        self::assertSame(
            ['store_id' => 'default', 'channel_id' => 'web'],
            GdprRequestsService::defaultScope()
        );
        self::assertSame(
            [
                'sla_days' => GdprRequestsService::DEFAULT_SLA_DAYS,
                'verify_expiry_days' => GdprRequestsService::DEFAULT_VERIFY_EXPIRY_DAYS,
                'export_download_days' => GdprRequestsService::DEFAULT_EXPORT_DOWNLOAD_DAYS,
                'request_retention_months' => GdprRequestsService::DEFAULT_REQUEST_RETENTION_MONTHS,
                'enabled' => true,
            ],
            (new GdprRequestsExtension())->config()
        );
    }

    public function testGuestSubmitFailureBranches(): void
    {
        $this->enableFree();

        // Unknown order number: no order matches.
        $unknown = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-NOPE', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(422, $unknown['status'], (string) json_encode($unknown['json']));
        self::assertStringContainsString('No order matches', (string) ($unknown['json']['message'] ?? ''));

        // The order belongs to a registered customer: the guest path refuses.
        $this->seedOrder('order-reg', 'cust-1', ['number' => 'ORD-REG']);
        $registered = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-REG', 'email' => 'someone@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(422, $registered['status'], (string) json_encode($registered['json']));
        self::assertStringContainsString('registered account', (string) ($registered['json']['message'] ?? ''));

        // Email mismatch: indistinguishable from "no order" by design.
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $mismatch = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'other@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(422, $mismatch['status'], (string) json_encode($mismatch['json']));
        self::assertStringContainsString('No order matches', (string) ($mismatch['json']['message'] ?? ''));

        // A second open request of the same type for the same email is a duplicate.
        $first = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $first['status'], (string) json_encode($first['json']));
        $duplicate = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(422, $duplicate['status'], (string) json_encode($duplicate['json']));
        self::assertStringContainsString('already exists', (string) ($duplicate['json']['message'] ?? ''));
    }

    public function testRectificationAddressOwnership(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $this->seedAddress('addr-1', 'cust-1');
        $this->seedCustomer('cust-2', 'other@test.local', false);
        $this->seedAddress('addr-other', 'cust-2');

        // An address belonging to another customer is refused.
        $foreign = $this->call('POST', self::BASE . '/requests', [
            'type' => 'rectification', 'field' => 'address.city', 'value' => 'Da Nang', 'address_id' => 'addr-other',
        ], $this->headers($member['access']));
        self::assertSame(422, $foreign['status'], (string) json_encode($foreign['json']));
        self::assertStringContainsString('does not belong', (string) ($foreign['json']['message'] ?? ''));

        // The shopper's own address is accepted (positive control).
        $own = $this->call('POST', self::BASE . '/requests', [
            'type' => 'rectification', 'field' => 'address.city', 'value' => 'Da Nang', 'address_id' => 'addr-1',
        ], $this->headers($member['access']));
        self::assertSame(201, $own['status'], (string) json_encode($own['json']));
        self::assertSame('rectification', $own['json']['data']['type']);
    }

    public function testResendVerifyNoPendingAndExpired(): void
    {
        $this->enableFree();
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $first = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $first['status']);
        $requestId = (string) $first['json']['data']['id'];

        // Unknown request id: no pending verification.
        $unknown = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => 'no-such-request', 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(422, $unknown['status'], (string) json_encode($unknown['json']));
        self::assertStringContainsString('No pending verification', (string) ($unknown['json']['message'] ?? ''));

        // Expired link: the resend is refused, not re-sent.
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET verify_expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $requestId]);
        $expired = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(422, $expired['status'], (string) json_encode($expired['json']));
        self::assertStringContainsString('expired', (string) ($expired['json']['message'] ?? ''));

        // A verified request is no longer pending either. The second guest
        // needs its own email: dedupe is by (email, type), not by order.
        $this->seedGuestOrder('order-g2', 'guest2@test.local', 'ORD-G2');
        $second = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G2', 'email' => 'guest2@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $second['status']);
        $verify = $this->verifyUrlFromMail('guest2@test.local');
        self::assertNotNull($verify, 'Verification mail must carry the link');
        $click = $this->call('GET', self::BASE . '/public/verify?request_id=' . urlencode($verify['request_id']) . '&token=' . urlencode($verify['token']));
        self::assertSame(200, $click['status'], (string) json_encode($click['json']));
        $resend = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => (string) $second['json']['data']['id'], 'email' => 'guest2@test.local',
        ], $this->publicHeaders());
        self::assertSame(422, $resend['status'], (string) json_encode($resend['json']));
        self::assertStringContainsString('No pending verification', (string) ($resend['json']['message'] ?? ''));
    }

    public function testCancelGuestFlow(): void
    {
        $this->enableFree();
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status']);
        $requestId = (string) $guest['json']['data']['id'];

        // Unknown id: 404.
        $unknown = $this->call('POST', self::BASE . '/public/requests/no-such-id/cancel', [
            'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));

        // Wrong email: also 404 — cancelGuest returns null on a hash
        // mismatch instead of throwing (honest behaviour, asserted as-is).
        $wrong = $this->call('POST', self::BASE . '/public/requests/' . $requestId . '/cancel', [
            'email' => 'someone-else@test.local',
        ], $this->publicHeaders());
        self::assertSame(404, $wrong['status'], (string) json_encode($wrong['json']));

        // Matching email cancels the request.
        $cancelled = $this->call('POST', self::BASE . '/public/requests/' . $requestId . '/cancel', [
            'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(200, $cancelled['status'], (string) json_encode($cancelled['json']));
        self::assertSame('cancelled', $cancelled['json']['data']['state']);
        self::assertSame('cancelled', (string) $this->requestRow($requestId)['state']);

        // Cancelling again is an illegal transition: 422.
        $again = $this->call('POST', self::BASE . '/public/requests/' . $requestId . '/cancel', [
            'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(422, $again['status'], (string) json_encode($again['json']));
        self::assertStringContainsString('cannot be cancelled', (string) ($again['json']['message'] ?? ''));
    }

    public function testListForCustomerReturnsRows(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $export = $this->submitSignedIn($member['access'], 'export');
        $erasure = $this->submitSignedIn($member['access'], 'erasure');

        $list = $this->call('GET', self::BASE . '/requests', [], $this->headers($member['access']));
        self::assertSame(200, $list['status'], (string) json_encode($list['json']));
        $rows = $list['json']['data'];
        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        $ids = array_column($rows, 'id');
        self::assertContains((string) $export['id'], $ids);
        self::assertContains((string) $erasure['id'], $ids);
    }

    public function testListForUnknownCustomerReturns404(): void
    {
        $this->enableFree();
        $stranger = $this->token('viewer');
        $list = $this->call('GET', self::BASE . '/requests', [], $this->headers($stranger['access']));
        self::assertSame(404, $list['status'], (string) json_encode($list['json']));
    }

    public function testScopeHeadersMissingReturns400(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $admin = $this->token('admin');

        $cases = [
            ['POST', self::BASE . '/requests', ['type' => 'export'], $this->headersWithoutScope($member['access'])],
            ['GET', self::BASE . '/requests', [], $this->headersWithoutScope($member['access'])],
            ['POST', self::BASE . '/public/requests', ['order_number' => 'ORD-X', 'email' => 'g@test.local', 'type' => 'export'], $this->publicHeadersWithoutScope()],
            ['GET', self::BASE . '/admin/overview', [], $this->headersWithoutScope($admin['access'])],
            ['GET', self::BASE . '/admin/requests', [], $this->headersWithoutScope($admin['access'])],
            ['GET', self::BASE . '/admin/direct', [], $this->headersWithoutScope($admin['access'])],
            ['GET', self::BASE . '/admin/settings', [], $this->headersWithoutScope($admin['access'])],
            ['PUT', self::BASE . '/admin/settings', ['sla_days' => 20], $this->headersWithoutScope($admin['access'])],
        ];
        foreach ($cases as [$method, $path, $body, $headers]) {
            $res = $this->call($method, $path, $body, $headers);
            self::assertSame(400, $res['status'], $method . ' ' . $path . ': ' . (string) json_encode($res['json']));
        }
    }

    public function testCancelSignedInSuccessAndErrors(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];

        $cancelled = $this->call('POST', self::BASE . '/requests/' . $requestId . '/cancel', [], $this->headers($member['access']));
        self::assertSame(200, $cancelled['status'], (string) json_encode($cancelled['json']));
        self::assertSame('cancelled', $cancelled['json']['data']['state']);

        // Cancelling again is an illegal transition: 422.
        $again = $this->call('POST', self::BASE . '/requests/' . $requestId . '/cancel', [], $this->headers($member['access']));
        self::assertSame(422, $again['status'], (string) json_encode($again['json']));

        // Unknown id: 404.
        $unknown = $this->call('POST', self::BASE . '/requests/no-such-id/cancel', [], $this->headers($member['access']));
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));
    }

    public function testConfirmSignedInFlow(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);

        // Confirming a fulfilled request closes it.
        $confirmed = $this->call('POST', self::BASE . '/requests/' . $requestId . '/confirm', [], $this->headers($member['access']));
        self::assertSame(200, $confirmed['status'], (string) json_encode($confirmed['json']));
        self::assertSame('closed', $confirmed['json']['data']['state']);
        self::assertNotNull($this->requestRow($requestId)['closed_at']);

        // Confirming again (now closed) is an illegal transition: 422.
        $again = $this->call('POST', self::BASE . '/requests/' . $requestId . '/confirm', [], $this->headers($member['access']));
        self::assertSame(422, $again['status'], (string) json_encode($again['json']));

        // Unknown id: 404.
        $unknown = $this->call('POST', self::BASE . '/requests/no-such-id/confirm', [], $this->headers($member['access']));
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));

        // A merely-received request cannot be confirmed: 422.
        $fresh = $this->submitSignedIn($member['access'], 'erasure');
        $tooEarly = $this->call('POST', self::BASE . '/requests/' . $fresh['id'] . '/confirm', [], $this->headers($member['access']));
        self::assertSame(422, $tooEarly['status'], (string) json_encode($tooEarly['json']));

        // An authenticated user with no customer profile: 404.
        $stranger = $this->token('viewer');
        $noCustomer = $this->call('POST', self::BASE . '/requests/' . $requestId . '/confirm', [], $this->headers($stranger['access']));
        self::assertSame(404, $noCustomer['status'], (string) json_encode($noCustomer['json']));

        // Direct call without a route id: 422 (the route always supplies one).
        $request = new Request('POST', self::BASE . '/requests/confirm', [], $this->headers($member['access']), [], '127.0.0.1');
        $request->setUser(['id' => $this->memberUserId($member['email']), 'email' => $member['email']]);
        $direct = $this->directCall('confirm', $request);
        self::assertSame(422, $direct['status'], (string) json_encode($direct['json']));
    }

    public function testBlockRequestFlow(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];

        $blocked = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/block', ['note' => 'Awaiting legal review'], $this->headers($admin['access']));
        self::assertSame(200, $blocked['status'], (string) json_encode($blocked['json']));
        self::assertSame('blocked', $blocked['json']['data']['state']);
        self::assertSame('Awaiting legal review', $blocked['json']['data']['blocked_reason']);

        // A blank note throws at the service layer.
        try {
            $this->gdprService()->block($requestId, 'admin:test', '   ');
            self::fail('Blocking with a blank note must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('block note', $exception->getMessage());
        }

        // Unknown id: 404.
        $unknown = $this->call('POST', self::BASE . '/admin/requests/no-such-id/block', ['note' => 'hold'], $this->headers($admin['access']));
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));

        // A fulfilled request cannot be blocked: 422. The blocked export
        // above still counts as open, so the fulfilled export belongs to a
        // second member.
        $member2 = $this->memberToken();
        $this->seedCustomer('cust-2', $member2['email'], false);
        $third = $this->submitSignedIn($member2['access'], 'export');
        $thirdId = (string) $third['id'];
        $this->approveRequest($admin['access'], $thirdId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $thirdId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        $tooLate = $this->call('POST', self::BASE . '/admin/requests/' . $thirdId . '/block', ['note' => 'too late'], $this->headers($admin['access']));
        self::assertSame(422, $tooLate['status'], (string) json_encode($tooLate['json']));

        // Direct call without a route id: 422.
        $request = new Request('POST', self::BASE . '/admin/requests/block', [], $this->headers($admin['access']), ['note' => 'hold'], '127.0.0.1');
        $request->setUser(['id' => '1', 'email' => 'admin@test.local']);
        $direct = $this->directCall('block', $request);
        self::assertSame(422, $direct['status'], (string) json_encode($direct['json']));
    }

    public function testCloseFulfilledRequest(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));

        $closed = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/close', [], $this->headers($admin['access']));
        self::assertSame(200, $closed['status'], (string) json_encode($closed['json']));
        self::assertSame('closed', $closed['json']['data']['state']);
        self::assertNotNull($this->requestRow($requestId)['closed_at']);

        // Unknown id: 404.
        $unknown = $this->call('POST', self::BASE . '/admin/requests/no-such-id/close', [], $this->headers($admin['access']));
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));

        // A merely-received request cannot be closed: 422.
        $fresh = $this->submitSignedIn($member['access'], 'erasure');
        $tooEarly = $this->call('POST', self::BASE . '/admin/requests/' . $fresh['id'] . '/close', [], $this->headers($admin['access']));
        self::assertSame(422, $tooEarly['status'], (string) json_encode($tooEarly['json']));

        // Direct call without a route id: 422.
        $request = new Request('POST', self::BASE . '/admin/requests/close', [], $this->headers($admin['access']), [], '127.0.0.1');
        $request->setUser(['id' => '1', 'email' => 'admin@test.local']);
        $direct = $this->directCall('close', $request);
        self::assertSame(422, $direct['status'], (string) json_encode($direct['json']));
    }

    public function testDryRunWrongStateThrows(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status'], (string) json_encode($dryRun['json']));
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);

        // A fulfilled erasure no longer offers a dry-run preview.
        $tooLate = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(422, $tooLate['status'], (string) json_encode($tooLate['json']));
        self::assertStringContainsString('not available in state', (string) ($tooLate['json']['message'] ?? ''));
    }

    public function testGuestErasureDryRunAndFulfilment(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $this->seedProduct('prod-1');
        $this->seedVariant('var-1', 'prod-1');
        $this->seedLine('line-g1', 'order-g1', 'var-1');
        $this->seedLine('line-g2', 'order-g1', 'var-1');
        $this->seedGuestAccess('goa-g1', 'order-g1');
        $this->seedGuestReviewQueue('rq-p', 'order-g1', 'line-g1', 'guest@test.local', 'pending');
        $this->seedGuestReviewQueue('rq-s', 'order-g1', 'line-g2', 'guest@test.local', 'sent');
        $this->seedPreorderGuest('pre-g1', 'order-g1', 'line-g1', 'guest@test.local');
        $this->seedEmailCapture('ec-g1', 'guest@test.local', null);
        $this->seedOutbox('ob-g1', 'order-g1', 'guest@test.local', '');

        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'erasure',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status'], (string) json_encode($guest['json']));
        $requestId = (string) $guest['json']['data']['id'];
        $verify = $this->verifyUrlFromMail('guest@test.local');
        self::assertNotNull($verify, 'Verification mail must carry the link');
        $click = $this->call('GET', self::BASE . '/public/verify?request_id=' . urlencode($verify['request_id']) . '&token=' . urlencode($verify['token']));
        self::assertSame(200, $click['status'], (string) json_encode($click['json']));
        $this->approveRequest($admin['access'], $requestId);

        // The guest dry-run branch counts by email, not by customer id.
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status'], (string) json_encode($dryRun['json']));
        $counts = $this->previewByEntity($dryRun['json']['data']['preview']);
        self::assertSame(1, $counts['orders']);
        self::assertSame(1, $counts['guest_order_access']);
        self::assertSame(2, $counts['ext_review_requests_queue']);
        self::assertSame(1, $counts['ext_preorder_queue']);
        self::assertSame(1, $counts['ext_email_capture_subscribers']);
        self::assertSame(1, $counts['outbox_messages']);

        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);

        // Guest order email nulled; guest access revoked.
        self::assertNull($this->rows('SELECT guest_email FROM orders WHERE id = ?', ['order-g1'])[0]['guest_email']);
        self::assertNotNull($this->rows('SELECT revoked_at FROM guest_order_access WHERE order_id = ?', ['order-g1'])[0]['revoked_at']);
        // Pending review-queue row deleted; sent row anonymised.
        self::assertSame([], $this->rows('SELECT * FROM ext_review_requests_queue WHERE id = ?', ['rq-p']));
        $sent = $this->rows('SELECT * FROM ext_review_requests_queue WHERE id = ?', ['rq-s'])[0];
        self::assertSame('deleted@invalid.local', $sent['customer_email']);
        self::assertSame('Deleted customer', $sent['customer_name']);
        // Preorder guest email nulled; email capture deleted; outbox scrubbed.
        self::assertNull($this->rows('SELECT guest_email FROM ext_preorder_queue WHERE id = ?', ['pre-g1'])[0]['guest_email']);
        self::assertSame([], $this->rows('SELECT * FROM ext_email_capture_subscribers WHERE id = ?', ['ec-g1']));
        $outbox = $this->rows('SELECT * FROM outbox_messages WHERE id = ?', ['ob-g1'])[0];
        self::assertStringNotContainsString('guest@test.local', (string) $outbox['payload_json']);
    }

    public function testGuestDryRunWithEmptyEmail(): void
    {
        $this->enableFree();
        // A guest erasure with no email and no order anywhere: the
        // by-email counters take their empty early return.
        $this->seedGuestRequestRow('cov-empty-erasure-01', 'erasure', 'approved');
        $preview = $this->gdprService()->dryRun('cov-empty-erasure-01', 'admin:test');
        self::assertNotNull($preview);
        $counts = $this->previewByEntity($preview['preview']);
        self::assertSame(0, $counts['orders']);
        self::assertSame(0, $counts['ext_review_requests_queue']);
        self::assertSame(0, $counts['ext_preorder_queue']);
        self::assertSame(0, $counts['ext_email_capture_subscribers']);
        self::assertSame(0, $counts['outbox_messages']);
    }

    public function testExportWithoutAffiliateRows(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $this->seedOrder('order-1', 'cust-1');
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));

        $download = $this->downloadUrlFromMail($member['email']);
        self::assertNotNull($download, 'Export-ready mail must carry a download link');
        $res = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode($download['token']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        $payload = $this->downloadFileJson($res['body']);
        self::assertNotNull($payload);
        self::assertNull($payload['affiliate']['referrer']);
        self::assertSame([], $payload['affiliate']['attributions']);
        self::assertSame([], $payload['affiliate']['ledger']);
        self::assertSame('cust-1', $payload['customer']['id']);
    }

    public function testExportWithoutSiblingTables(): void
    {
        // Sibling-extension tables never migrated: every hasTable guard
        // takes its missing-table branch (affiliate export early return).
        $this->enableFree(false);
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $this->seedOrder('order-1', 'cust-1');
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);

        $download = $this->downloadUrlFromMail($member['email']);
        self::assertNotNull($download, 'Export-ready mail must carry a download link');
        $res = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode($download['token']));
        self::assertSame(200, $res['status']);
        $payload = $this->downloadFileJson($res['body']);
        self::assertNotNull($payload);
        self::assertNull($payload['affiliate']['referrer']);
        self::assertSame([], $payload['affiliate']['attributions']);
        // The extension-data shape is stable even with no sibling tables:
        // empty lists (null for the single-row email capture).
        self::assertSame([], $payload['extension_data']['abandoned_cart_snapshots']);
        self::assertSame([], $payload['extension_data']['review_requests']);
        self::assertSame([], $payload['extension_data']['preorders']);
        self::assertNull($payload['extension_data']['email_capture']);
        self::assertSame([], $payload['extension_data']['product_qa']);
    }

    public function testOwnRequestsExportEmptyForGuestWithoutEmail(): void
    {
        $this->enableFree();
        // Approved guest export with neither a customer id nor an email
        // hash: the own-requests export has nothing to match and returns [].
        $this->seedGuestRequestRow('cov-empty-export-01', 'export', 'approved');
        $fulfilled = $this->gdprService()->fulfil('cov-empty-export-01', 'admin:test', false);
        self::assertNotNull($fulfilled);
        self::assertSame('fulfilled', $fulfilled['state']);
        $row = $this->requestRow('cov-empty-export-01');
        self::assertNotNull($row);
        $hash = (string) ($row['download_token_hash'] ?? '');
        self::assertNotSame('', $hash);
        $path = GdprRequestsService::defaultExportDir() . '/' . $hash . '.json';
        self::assertFileExists($path);
        $payload = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($payload);
        self::assertNull($payload['customer']);
        self::assertSame([], $payload['requests']);
        self::assertSame([], $payload['orders']);
    }

    public function testDownloadResolveBranches(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $memberA = $this->memberToken();
        $memberB = $this->memberToken();
        $this->seedCustomer('cust-a', $memberA['email'], false);
        $this->seedCustomer('cust-b', $memberB['email'], false);
        $created = $this->submitSignedIn($memberA['access'], 'export');
        $requestId = (string) $created['id'];

        // Not yet fulfilled: the download is not found (type/state check).
        $notReady = $this->call('GET', self::BASE . '/requests/' . $requestId . '/download', [], $this->headers($memberA['access']));
        self::assertSame(404, $notReady['status'], (string) json_encode($notReady['json']));
        // Another customer's request: also 404 (shopper mismatch).
        $other = $this->call('GET', self::BASE . '/requests/' . $requestId . '/download', [], $this->headers($memberB['access']));
        self::assertSame(404, $other['status'], (string) json_encode($other['json']));

        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        $download = $this->downloadUrlFromMail($memberA['email']);
        self::assertNotNull($download, 'Export-ready mail must carry a download link');

        // Wrong token: 404 (token mismatch).
        $wrong = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode(str_repeat('0', 64)));
        self::assertSame(404, $wrong['status'], (string) json_encode($wrong['json']));
        // Unknown request id: 404.
        $unknown = $this->call('GET', self::BASE . '/public/download?request_id=does-not-exist&token=' . urlencode($download['token']));
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));
        // Empty query params: 404.
        $empty = $this->call('GET', self::BASE . '/public/download');
        self::assertSame(404, $empty['status'], (string) json_encode($empty['json']));
        // The real token still downloads (positive control).
        $ok = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode($download['token']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertNotNull($this->downloadFileJson($ok['body']));
    }

    public function testRequestsTableShowsAdminActor(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);

        $table = $this->call('GET', self::BASE . '/admin/requests', [], $this->headers($admin['access']));
        self::assertSame(200, $table['status'], (string) json_encode($table['json']));
        $rows = $table['json']['data']['table']['rows'];
        self::assertCount(1, $rows);
        self::assertSame($requestId, $rows[0]['id']);
        self::assertSame('approved', $rows[0]['state']);
        self::assertNotSame('', $rows[0]['admin_actor'], 'The approving admin must show in the table');
        self::assertStringStartsWith('admin:', (string) $rows[0]['admin_actor']);
    }

    public function testSettingsDefaultsWhenNoRow(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        Database::connection()->prepare('DELETE FROM ext_gdpr_settings')->execute();

        $settings = $this->call('GET', self::BASE . '/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $settings['status'], (string) json_encode($settings['json']));
        $data = $settings['json']['data'];
        self::assertTrue($data['enabled']);
        self::assertSame(30, $data['sla_days']);
        self::assertSame(7, $data['verify_expiry_days']);
        self::assertSame(7, $data['export_download_days']);
        self::assertSame(24, $data['request_retention_months']);

        // Out-of-range save: 422.
        $bad = $this->call('PUT', self::BASE . '/admin/settings', ['sla_days' => 5], $this->headers($admin['access']));
        self::assertSame(422, $bad['status'], (string) json_encode($bad['json']));
        self::assertStringContainsString('sla_days', (string) ($bad['json']['message'] ?? ''));

        // A valid save with no row inserts (not updates) and returns 200.
        $ok = $this->call('PUT', self::BASE . '/admin/settings', [
            'sla_days' => 20, 'verify_expiry_days' => 5, 'export_download_days' => 3, 'request_retention_months' => 12,
        ], $this->headers($admin['access']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertSame(20, $ok['json']['data']['sla_days']);
        self::assertSame(5, $ok['json']['data']['verify_expiry_days']);
        self::assertSame(3, $ok['json']['data']['export_download_days']);
        self::assertSame(12, $ok['json']['data']['request_retention_months']);
    }

    public function testNotifyFailureIsAuditLogged(): void
    {
        $this->enableFree();
        // Unbind every mail template after boot: the send fails, the
        // submit still succeeds, and the failure is audit-logged.
        MailTemplateRegistry::reset();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        self::assertSame('received', $created['state']);
        $requestId = (string) $created['id'];
        $failed = array_values(array_filter(
            $this->eventRows($requestId),
            static fn (array $event): bool => str_contains((string) ($event['note'] ?? ''), 'Notification failed')
        ));
        self::assertNotSame([], $failed, 'A failed notification must be audit-logged, not silent');
    }

    public function testDirectServiceFulfilCoversPrivacyFallback(): void
    {
        $this->enableFree();
        (new CommerceServiceProvider())->register();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $this->seedAddress('addr-1', 'cust-1');

        // A service built without an injected privacy service resolves it
        // from the container on first use (the HTTP path always injects
        // one, so this fallback never runs there).
        $service = $this->gdprService();
        $created = $service->submitSignedIn($this->scope(), 'cust-1', 'export');
        $requestId = (string) $created['id'];
        $approved = $service->approve($requestId, 'admin:test');
        self::assertNotNull($approved);
        self::assertSame('approved', $approved['state']);
        $fulfilled = $service->fulfil($requestId, 'admin:test', false);
        self::assertNotNull($fulfilled);
        self::assertSame('fulfilled', $fulfilled['state']);
        self::assertNotNull($this->requestRow($requestId)['download_token_hash']);
    }

    public function testUpdateSettingsWithDroppedTable(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->dropTable('ext_gdpr_settings');
        $res = $this->call('PUT', self::BASE . '/admin/settings', [
            'sla_days' => 20, 'verify_expiry_days' => 5, 'export_download_days' => 3, 'request_retention_months' => 12,
        ], $this->headers($admin['access']));
        self::assertSame(422, $res['status'], (string) json_encode($res['json']));
        self::assertStringContainsString('Settings could not be saved', (string) ($res['json']['message'] ?? ''));
    }

    public function testDueTickCatchOnBrokenTable(): void
    {
        $this->enableFree();
        $this->dropTable('ext_gdpr_requests');
        // Every tick step reads the dropped table; the tick must swallow
        // the failure and log it instead of bubbling up to the emitter.
        Event::emit('gdpr-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        Event::emit('gdpr-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertTrue(true, 'The due tick completed without throwing');
    }

    public function testAuditEventFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->dropTable('ext_gdpr_request_events');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        // The submit's audit insert fails; the request itself is still created.
        $created = $this->submitSignedIn($member['access'], 'export');
        self::assertSame('received', $created['state']);
        self::assertNotNull($this->requestRow((string) $created['id']));
    }

    public function testIsEnabledReturnsTrueWhenLookupFails(): void
    {
        $this->enableFree();
        $this->dropTable('extensions');
        \Siro\Core\Model::clearIdentityMap();
        self::assertTrue(GdprRequestsService::isEnabled());
    }

    public function testBootSeedFailureIsBestEffort(): void
    {
        // The settings table is created by enable(), so the failure has to
        // be staged after it: delete the seeded row, arm a trigger that
        // aborts every insert into the settings table, then invoke boot()
        // directly (the same code path enable() runs). seedSettings calls
        // saveSettings, the insert fails, saveSettings' catch re-reads,
        // finds nothing and throws — and boot's catch swallows it. The
        // settings row stays absent, which proves the failure path ran (a
        // silently successful seed would leave a row and fail this
        // assertion instead of passing quietly).
        $this->enableFree();
        Database::connection()->prepare('DELETE FROM ext_gdpr_settings')->execute();
        Database::connection()->exec(
            'CREATE TRIGGER cov_abort_settings_insert BEFORE INSERT ON ext_gdpr_settings '
            . "BEGIN SELECT RAISE(ABORT, 'coverage: abort settings insert'); END;"
        );
        (new GdprRequestsExtension())->boot();
        self::assertSame('enabled', $this->state(GdprRequestsExtension::id()));
        self::assertSame([], $this->rows('SELECT * FROM ext_gdpr_settings'));
    }

    public function testRejectIllegalStateReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));

        // A fulfilled request cannot be rejected: 422 (service throw + controller catch).
        $rejected = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/reject', ['reason' => 'too late'], $this->headers($admin['access']));
        self::assertSame(422, $rejected['status'], (string) json_encode($rejected['json']));
        self::assertStringContainsString('cannot be rejected', (string) ($rejected['json']['message'] ?? ''));

        // Unknown id: 404 (reject returns null).
        $unknown = $this->call('POST', self::BASE . '/admin/requests/no-such-id/reject', ['reason' => 'nope'], $this->headers($admin['access']));
        self::assertSame(404, $unknown['status'], (string) json_encode($unknown['json']));
    }

    public function testDueTickPurgesOldExportAndDeletesFile(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        $row = $this->requestRow($requestId);
        self::assertNotNull($row);
        $hash = (string) ($row['download_token_hash'] ?? '');
        self::assertNotSame('', $hash);
        $path = GdprRequestsService::defaultExportDir() . '/' . $hash . '.json';
        self::assertFileExists($path);

        // Age the request past the 24-month retention window (the file's
        // download link itself is still valid — the purge keys on created_at).
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET created_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 800 * 86400), $requestId]);
        Event::emit('gdpr-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);

        self::assertNull($this->requestRow($requestId), 'The retention-expired request must be purged');
        self::assertFileDoesNotExist($path, 'The purged request’s export file must be deleted');
        self::assertSame([], $this->eventRows($requestId), 'The purged request’s audit trail goes with it');
    }

    public function testDirectControllerCancelGuestEmptyRouteId(): void
    {
        $this->enableFree();
        $request = new Request('POST', self::BASE . '/public/requests/cancel', [], $this->publicHeaders(), ['email' => 'guest@test.local'], '127.0.0.1');
        $direct = $this->directCall('cancelGuest', $request);
        self::assertSame(422, $direct['status'], (string) json_encode($direct['json']));
        self::assertStringContainsString('Request id is required', (string) ($direct['json']['message'] ?? ''));
    }
}
