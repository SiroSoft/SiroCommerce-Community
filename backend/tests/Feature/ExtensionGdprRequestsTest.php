<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\AbandonedCart\Extension as AbandonedCartExtension;
use App\Extensions\Siro\Affiliate\Extension as AffiliateExtension;
use App\Extensions\Siro\EmailCapturePopup\Extension as EmailCapturePopupExtension;
use App\Extensions\Siro\GdprRequests\Extension as GdprRequestsExtension;
use App\Extensions\Siro\GdprRequests\GdprRequestsService;
use App\Extensions\Siro\PreorderSales\Extension as PreorderSalesExtension;
use App\Extensions\Siro\ProductQa\Extension as ProductQaExtension;
use App\Extensions\Siro\ReviewRequests\Extension as ReviewRequestsExtension;
use App\Models\Extension;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionMigrationRunner;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shared\Hooks\HookBus;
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
 * Lane C2 — GDPR Data Requests (Free). Tests the request workflow, admin
 * review, dry-run gate, blocked erasure, export assembly, guest verify /
 * resend, consent non-gating, due-scan sweeps and the lifecycle.
 */
final class ExtensionGdprRequestsTest extends TestCase
{
    private const EXTENSION_ID = 'siro/gdpr-requests';
    private const BASE = '/api/ext/siro/gdpr-requests';

    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    private ?string $packedZip = null;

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
        if ($this->packedZip !== null && is_file($this->packedZip)) @unlink($this->packedZip);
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

    private function service(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new GdprRequestsExtension())->manifest()));
        $service->enable(GdprRequestsExtension::id());
        $this->migrateSiblingExtensionTables();
        $this->remountRoutes();
    }

    /**
     * The extended §4 coverage reads/writes sibling-extension tables
     * (affiliate, preorder, review-requests, email-capture, product-qa,
     * abandoned-cart). Those extensions are NOT enabled here — only their
     * migrations run, so the tables exist for the seeds and the coverage
     * assertions without booting the siblings (C2 gate find, 29 Nov 2026:
     * the seeds inserted into tables nothing had created).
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

    /**
     * Register a real member (auth user) and return the login + email, so
     * a test can seed the matching customer profile and place an order
     * stamped with the auth user id — the production identity split.
     * @return array{access: string, email: string}
     */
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

    private function seedInvoice(string $id, string $orderId): void
    {
        Database::table('invoices')->insert([
            'id' => $id, 'number' => 'INV-' . $id, 'order_id' => $orderId,
            'payment_id' => 'pay-' . $id, 'state' => 'paid', 'currency' => 'VND',
            'amount_minor' => 100000, 'evidence_json' => '{"method":"cod"}',
            'idempotency_key' => 'inv-' . $id, 'issued_at' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedPayment(string $id, string $orderId): void
    {
        Database::table('payments')->insert([
            'id' => $id, 'order_id' => $orderId, 'provider' => 'cod',
            'amount_minor' => 100000, 'state' => 'captured',
            'idempotency_key' => 'pay-' . $id,
        ]);
    }

    private function seedReview(string $id, string $productId, string $customerId, string $orderId, string $lineId): void
    {
        Database::table('product_reviews')->insert([
            'id' => $id, 'product_id' => $productId, 'customer_id' => $customerId,
            'order_id' => $orderId, 'order_line_id' => $lineId, 'rating' => 5,
            'title' => 'Great', 'body' => 'Loved it', 'status' => 'approved',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedWishlist(string $id, string $customerId, string $productId): void
    {
        Database::table('wishlists')->insert([
            'id' => $id, 'customer_id' => $customerId, 'product_id' => $productId,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedLoyalty(string $accountId, string $customerId, int $points): void
    {
        Database::table('loyalty_accounts')->insert([
            'id' => $accountId, 'customer_id' => $customerId, 'balance_points' => $points,
            'state' => 'active', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('loyalty_ledger')->insert([
            'id' => 'led-' . $accountId, 'account_id' => $accountId, 'customer_id' => $customerId,
            'operation' => 'earn', 'points' => $points, 'idempotency_key' => 'loy-' . $accountId,
            'request_fingerprint' => hash('sha256', $accountId), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedGiftCredit(string $id, string $customerId, int $balance): void
    {
        Database::table('gift_credits')->insert([
            'id' => $id, 'code' => 'GIFT-' . $id, 'owner_customer_id' => $customerId,
            'type' => 'gift', 'amount_minor' => $balance, 'balance_minor' => $balance,
            'currency' => 'VND', 'state' => 'active', 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedSubscription(string $id, string $customerId): void
    {
        Database::table('subscriptions')->insert([
            'id' => $id, 'customer_id' => $customerId, 'plan_id' => 'plan-1',
            'provider' => 'stripe', 'currency' => 'VND', 'amount_minor' => 99000,
            'interval' => 'month', 'state' => 'active',
            'next_billing_at' => date('Y-m-d H:i:s', time() + 30 * 86400),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedAffiliate(string $code, string $customerId, string $orderId): void
    {
        Database::table('ext_affiliate_referrers')->insert([
            'id' => 'ref-' . $code, 'store_id' => 'default', 'channel_id' => 'web',
            'code' => $code, 'customer_id' => $customerId, 'state' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('ext_affiliate_ledger')->insert([
            'id' => 'aff-' . $code, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'code' => $code, 'amount_minor' => 5000,
            'currency' => 'VND', 'state' => 'pending', 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedPreorder(string $id, string $customerId, string $orderId, string $lineId): void
    {
        Database::table('ext_preorder_queue')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => $lineId, 'product_id' => 'prod-1',
            'variant_id' => 'var-1', 'customer_id' => $customerId, 'guest_email' => null,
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

    private function seedProductQa(string $id, string $customerName): void
    {
        Database::table('ext_product_qa')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'product_id' => 'prod-1', 'customer_name' => $customerName,
            'question' => 'Is this in stock?', 'state' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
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

    private function seedAbandonedCart(string $id, string $customerId, string $email): void
    {
        Database::table('ext_abandoned_cart_snapshots')->insert([
            'id' => $id, 'store_id' => 'default', 'channel_id' => 'web',
            'cart_id' => 'cart-' . $id, 'customer_id' => $customerId,
            'snapshot_json' => json_encode(['email' => $email, 'items' => []]),
            'abandoned_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'),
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

    private function seedGuestAccess(string $id, string $orderId): void
    {
        Database::table('guest_order_access')->insert([
            'id' => $id, 'order_id' => $orderId, 'token_hash' => hash('sha256', 'tok-' . $id),
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
    }

    private function seedLegalHold(string $customerId): void
    {
        Database::table('privacy_requests')->insert([
            'id' => 'hold-' . $customerId, 'customer_id' => $customerId, 'type' => 'legal_hold',
            'state' => 'completed', 'idempotency_key' => 'hold-' . $customerId,
            'fingerprint' => hash('sha256', 'hold-' . $customerId), 'legal_hold' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------------ readers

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
    private function requestRows(): array
    {
        return Database::table('ext_gdpr_requests')->orderBy('created_at')->get();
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

    // ------------------------------------------------------- full-seed helper

    /**
     * Seed the full §4 dataset for one customer: 2 orders (1 line each),
     * 1 invoice, 1 payment, 3 reviews, 5 wishlist rows, loyalty 1240 pts,
     * gift credit, 1 subscription, affiliate referrer + pending ledger,
     * preorder, email capture, product QA, review queue pending + sent,
     * abandoned cart, outbox rows, guest access, address, consent event.
     */
    private function seedFullCustomer(string $customerId, string $email, int $giftBalance = 0): void
    {
        $this->seedCustomer($customerId, $email, false);
        $this->seedAddress('addr-1', $customerId);
        $this->seedProduct('prod-1');
        $this->seedProduct('prod-2');
        $this->seedProduct('prod-3');
        $this->seedProduct('prod-4');
        $this->seedProduct('prod-5');
        $this->seedVariant('var-1', 'prod-1');
        $this->seedOrder('order-1', $customerId);
        $this->seedOrder('order-2', $customerId);
        $this->seedLine('line-1', 'order-1', 'var-1');
        $this->seedLine('line-2', 'order-2', 'var-1');
        $this->seedLine('line-3', 'order-2', 'var-1');
        $this->seedInvoice('inv-1', 'order-1');
        $this->seedPayment('pay-1', 'order-1');
        // product_reviews is unique on (customer_id, order_line_id) — one
        // review per line, so the three reviews need three lines.
        $this->seedReview('rev-1', 'prod-1', $customerId, 'order-1', 'line-1');
        $this->seedReview('rev-2', 'prod-1', $customerId, 'order-2', 'line-2');
        $this->seedReview('rev-3', 'prod-1', $customerId, 'order-2', 'line-3');
        // wishlists is unique on (customer_id, product_id) — one row per
        // product, so the five rows need five products.
        for ($i = 1; $i <= 5; $i++) {
            $this->seedWishlist('wish-' . $i, $customerId, 'prod-' . $i);
        }
        $this->seedLoyalty('loy-1', $customerId, 1240);
        $this->seedGiftCredit('gift-1', $customerId, $giftBalance);
        $this->seedSubscription('sub-1', $customerId);
        $this->seedAffiliate('AFF1', $customerId, 'order-1');
        $this->seedPreorder('pre-1', $customerId, 'order-1', 'line-1');
        $this->seedEmailCapture('ec-1', $email, $customerId);
        $this->seedProductQa('qa-1', 'Lan Test');
        $this->seedReviewQueue('rq-1', 'order-1', 'line-1', $customerId, $email);
        // ext_review_requests_queue is unique on (store, channel, order,
        // line) — the sent row needs a different line than the pending row.
        $this->seedSentReviewQueue('rq-2', 'order-2', 'line-2', $customerId, $email);
        $this->seedAbandonedCart('ac-1', $customerId, $email);
        $this->seedOutbox('ob-1', 'order-1', $email, $customerId);
        $this->seedOutbox('ob-2', $customerId, $email, $customerId);
        $this->seedGuestAccess('goa-1', 'order-1');
        Database::table('consent_audit_events')->insert([
            'id' => 'cae-1', 'customer_id' => $customerId, 'purpose' => 'marketing',
            'granted' => 0, 'version' => 'v1', 'source' => 'checkout',
            'occurred_at' => date('Y-m-d H:i:s'),
        ]);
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

    /** @return array<string, string> entity => action */
    private function previewActions(array $preview): array
    {
        $out = [];
        foreach ($preview as $entry) {
            $out[(string) ($entry['entity'] ?? '')] = (string) ($entry['action'] ?? '');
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

    private function countMailTo(string $to): int
    {
        $count = 0;
        foreach ($this->sent as $mail) {
            if (($mail['to'] ?? '') === $to) $count++;
        }
        return $count;
    }

    // ------------------------------------------------------------------ tests

    public function testManifestValidAndMailBindingNullByDefault(): void
    {
        $manifest = (new GdprRequestsExtension())->manifest();
        self::assertSame('siro/gdpr-requests', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame('^1.0', $manifest['requires']['core']);
        self::assertSame('^0.3', $manifest['requires']['commerce']);
        self::assertContains('gdpr-requests:manage', $manifest['capabilities']);
        self::assertContains('my-account', $manifest['slots']['storefront']);
        self::assertContains('footer', $manifest['slots']['storefront']);
        self::assertSame('Commerce', $manifest['slots']['admin']['section']);
        self::assertSame('siro-gdpr-requests', $manifest['license']['sku']);
        self::assertFalse($manifest['license']['required']);

        // The platform deliberately leaves the GDPR bindings null until
        // the plugin boots (a platform test asserts that).
        self::assertNull(MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_RECEIVED));
        self::assertNull(MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_VERIFY));
        self::assertNull(MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_EXPORT_READY));
        self::assertNull(MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_CLOSED));

        $this->enableFree();
        self::assertSame('gdpr_request_received', MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_RECEIVED));
        self::assertSame('gdpr_identity_verify', MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_VERIFY));
        self::assertSame('gdpr_export_ready', MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_EXPORT_READY));
        self::assertSame('gdpr_request_closed', MailTemplateRegistry::templateFor(GdprRequestsService::EVENT_CLOSED));
        self::assertSame('enabled', $this->state(self::EXTENSION_ID));
    }

    public function testRoutesAuthMatrix(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $viewer = $this->token('viewer');

        $noAuth = $this->call('GET', self::BASE . '/admin/overview');
        self::assertSame(401, $noAuth['status'], (string) json_encode($noAuth['json']));

        $forbidden = $this->call('GET', self::BASE . '/admin/overview', [], $this->headers($viewer['access']));
        self::assertSame(403, $forbidden['status'], (string) json_encode($forbidden['json']));

        $ok = $this->call('GET', self::BASE . '/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertIsArray($ok['json']['data']['stats'] ?? null);

        $noAuthShopper = $this->call('POST', self::BASE . '/requests', ['type' => 'export']);
        self::assertSame(401, $noAuthShopper['status']);

        // The guest submit route is public (no auth needed).
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status'], (string) json_encode($guest['json']));
        self::assertSame('identity_pending', $guest['json']['data']['state']);
    }

    public function testIdempotencyKeyRequired(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $created = $this->submitSignedIn($member['access'], 'export');

        $noKey = $this->call('POST', self::BASE . '/admin/requests/' . $created['id'] . '/approve', [], [
            'Authorization' => 'Bearer ' . $admin['access'],
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND',
        ]);
        self::assertSame(422, $noKey['status'], (string) json_encode($noKey['json']));
    }

    public function testDedupeSecondOpenRequestReturns422WithExistingId(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $first = $this->submitSignedIn($member['access'], 'export');

        $second = $this->call('POST', self::BASE . '/requests', ['type' => 'export'], $this->headers($member['access']));
        self::assertSame(422, $second['status'], (string) json_encode($second['json']));
        self::assertStringContainsString((string) $first['id'], (string) json_encode($second['json']));

        // A different type while the export is open is allowed.
        $other = $this->call('POST', self::BASE . '/requests', ['type' => 'erasure'], $this->headers($member['access']));
        self::assertSame(201, $other['status'], (string) json_encode($other['json']));
    }

    public function testStateMachineIllegalTransitions(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $created = $this->submitSignedIn($member['access'], 'export');

        // Fulfil from 'received' (not approved) is refused with 422.
        $fulfil = $this->call('POST', self::BASE . '/admin/requests/' . $created['id'] . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(422, $fulfil['status'], (string) json_encode($fulfil['json']));

        // Approve from 'identity_pending' is refused with 422 (SPEC §11.1:
        // illegal transition on an existing request, not "not found").
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status']);
        $guestId = (string) $guest['json']['data']['id'];
        $approveGuest = $this->call('POST', self::BASE . '/admin/requests/' . $guestId . '/approve', [], $this->headers($admin['access']));
        self::assertSame(422, $approveGuest['status'], (string) json_encode($approveGuest['json']));

        // Approve of a request that does not exist at all stays 404.
        $approveMissing = $this->call('POST', self::BASE . '/admin/requests/does-not-exist-1234567890/approve', [], $this->headers($admin['access']));
        self::assertSame(404, $approveMissing['status'], (string) json_encode($approveMissing['json']));

        // Cancel from 'fulfilled' is refused with 422.
        $this->approveRequest($admin['access'], (string) $created['id']);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $created['id'] . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        $cancel = $this->call('POST', self::BASE . '/requests/' . $created['id'] . '/cancel', [], $this->headers($member['access']));
        self::assertSame(422, $cancel['status'], (string) json_encode($cancel['json']));

        // Cancel of a request that does not exist at all stays 404.
        $cancelMissing = $this->call('POST', self::BASE . '/requests/does-not-exist-1234567890/cancel', [], $this->headers($member['access']));
        self::assertSame(404, $cancelMissing['status'], (string) json_encode($cancelMissing['json']));
    }

    public function testSignedInExportEndToEnd(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email']);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        self::assertSame('received', $created['state']);
        self::assertNotNull($this->mailTo($member['email'], 'received'));

        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);
        self::assertTrue((bool) ($fulfilled['json']['data']['download_available'] ?? false));

        // The emailed link downloads the file; the payload never sits in
        // the request row (only the token hash does).
        $download = $this->downloadUrlFromMail($member['email']);
        self::assertNotNull($download, 'Export-ready mail must carry a download link');
        $row = $this->requestRow($requestId);
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $download['token']), $row['download_token_hash']);
        $res = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode($download['token']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        $payload = $this->downloadFileJson($res['body']);
        self::assertNotNull($payload, 'Download response must name the export file');
        self::assertSame($member['email'], $payload['customer']['email']);
        self::assertCount(2, $payload['orders']);
        self::assertCount(1, $payload['orders'][0]['lines']);
        self::assertCount(1, $payload['invoices']);
        self::assertCount(1, $payload['payments']['payments']);
        self::assertCount(3, $payload['reviews']);
        self::assertCount(5, $payload['wishlist']);
        self::assertSame(1240, $payload['loyalty']['account']['balance_points']);
        self::assertCount(1, $payload['gift_credits']);
        self::assertSame('AFF1', $payload['affiliate']['referrer']['code']);
        self::assertCount(1, $payload['subscriptions']);
        self::assertIsArray($payload['extension_data']);
        self::assertIsArray($payload['requests']);
        self::assertCount(1, $payload['addresses']);

        // The signed-in shopper can also download from my-account.
        $mine = $this->call('GET', self::BASE . '/requests/' . $requestId . '/download', [], $this->headers($member['access']));
        self::assertSame(200, $mine['status']);
        self::assertNotNull($this->downloadFileJson($mine['body']));

        // After the 7-day expiry the link is gone (410).
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET download_expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $requestId]);
        $expired = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode($download['token']));
        self::assertSame(410, $expired['status'], (string) json_encode($expired['json']));
    }

    public function testGuestExportEndToEnd(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $this->seedProduct('prod-1');
        $this->seedVariant('var-1', 'prod-1');
        $this->seedLine('line-g1', 'order-g1', 'var-1');
        $this->seedGuestAccess('goa-g1', 'order-g1');

        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status'], (string) json_encode($guest['json']));
        $requestId = (string) $guest['json']['data']['id'];
        self::assertSame('identity_pending', $guest['json']['data']['state']);
        $row = $this->requestRow($requestId);
        self::assertNotNull($row);
        self::assertSame('guest@test.local', $row['guest_email_pending']);

        $verify = $this->verifyUrlFromMail('guest@test.local');
        self::assertNotNull($verify, 'Verification mail must carry the link');

        // First click verifies; the second click is gone (410, single-use).
        $click = $this->call('GET', self::BASE . '/public/verify?request_id=' . urlencode($verify['request_id']) . '&token=' . urlencode($verify['token']));
        self::assertSame(200, $click['status'], (string) json_encode($click['json']));
        self::assertSame('under_review', $click['json']['data']['state']);
        $row = $this->requestRow($requestId);
        self::assertNotNull($row);
        self::assertNull($row['guest_email_pending']);
        self::assertNull($row['verify_token_hash']);
        $secondClick = $this->call('GET', self::BASE . '/public/verify?request_id=' . urlencode($verify['request_id']) . '&token=' . urlencode($verify['token']));
        self::assertSame(410, $secondClick['status']);

        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));

        $download = $this->downloadUrlFromMail('guest@test.local');
        self::assertNotNull($download);
        $res = $this->call('GET', self::BASE . '/public/download?request_id=' . urlencode($download['request_id']) . '&token=' . urlencode($download['token']));
        self::assertSame(200, $res['status']);
        $payload = $this->downloadFileJson($res['body']);
        self::assertNotNull($payload);
        self::assertNull($payload['customer']);
        self::assertSame('ORD-G1', $payload['orders'][0]['number']);
    }

    public function testSlaPauseAcrossVerification(): void
    {
        $this->enableFree();
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status']);
        $requestId = (string) $guest['json']['data']['id'];
        $originalDue = (string) $guest['json']['data']['sla_due_at'];

        // Pretend the request sat unverified for 2 days.
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET created_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 2 * 86400), $requestId]);
        $verify = $this->verifyUrlFromMail('guest@test.local');
        self::assertNotNull($verify);
        $click = $this->call('GET', self::BASE . '/public/verify?request_id=' . urlencode($verify['request_id']) . '&token=' . urlencode($verify['token']));
        self::assertSame(200, $click['status']);

        $row = $this->requestRow($requestId);
        self::assertNotNull($row);
        self::assertEqualsWithDelta(2 * 86400, (int) $row['sla_paused_seconds'], 15);
        $expectedDue = strtotime($originalDue) + 2 * 86400;
        self::assertEqualsWithDelta($expectedDue, (int) strtotime((string) $row['sla_due_at']), 15);
    }

    public function testGuestResendSameTokenWrongEmailAndLimits(): void
    {
        $this->enableFree();
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status']);
        $requestId = (string) $guest['json']['data']['id'];
        $first = $this->verifyUrlFromMail('guest@test.local');
        self::assertNotNull($first);
        $hashBefore = (string) $this->requestRow($requestId)['verify_token_hash'];
        $sentBefore = $this->countMailTo('guest@test.local');

        // Wrong email: same generic 422, no mail sent.
        $wrong = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'someone-else@test.local',
        ], $this->publicHeaders());
        self::assertSame(422, $wrong['status']);
        self::assertSame($sentBefore, $this->countMailTo('guest@test.local'));

        // First resend: same token, same link.
        $resend1 = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(200, $resend1['status'], (string) json_encode($resend1['json']));
        self::assertSame($sentBefore + 1, $this->countMailTo('guest@test.local'));
        self::assertSame($hashBefore, (string) $this->requestRow($requestId)['verify_token_hash']);
        $mails = array_values(array_filter($this->sent, static fn (array $mail): bool => ($mail['to'] ?? '') === 'guest@test.local' && str_contains((string) ($mail['subject'] ?? ''), 'Verify your data request')));
        $lastMail = end($mails);
        self::assertNotFalse($lastMail);
        preg_match('/https?:\/\/\S+/', (string) ($lastMail['body'] ?? ''), $matches);
        parse_str((string) parse_url($matches[0], PHP_URL_QUERY), $query);
        self::assertSame($first['token'], (string) ($query['token'] ?? ''));

        // Second resend inside 60s: 429.
        $tooSoon = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(429, $tooSoon['status']);

        // Backdate the resend events past 60s: resends 2 and 3 succeed,
        // the 4th hits the max-3 limit.
        $backdate = static function () use ($requestId): void {
            Database::connection()->prepare(
                "UPDATE ext_gdpr_request_events SET created_at = datetime('now', '-61 seconds') WHERE request_id = ? AND note LIKE 'Verification email resent%'"
            )->execute([$requestId]);
        };
        $backdate();
        $resend2 = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(200, $resend2['status']);
        $backdate();
        $resend3 = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(200, $resend3['status']);
        $backdate();
        $resend4 = $this->call('POST', self::BASE . '/public/resend-verify', [
            'request_id' => $requestId, 'email' => 'guest@test.local',
        ], $this->publicHeaders());
        self::assertSame(429, $resend4['status']);

        // The resends are audit-logged.
        $resendEvents = $this->rows(
            "SELECT * FROM ext_gdpr_request_events WHERE request_id = ? AND note LIKE 'Verification email resent%'",
            [$requestId]
        );
        self::assertCount(3, $resendEvents);
    }

    public function testGuestTokenExpiryAndDueScanExpires(): void
    {
        $this->enableFree();
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        self::assertSame(201, $guest['status']);
        $requestId = (string) $guest['json']['data']['id'];
        $verify = $this->verifyUrlFromMail('guest@test.local');
        self::assertNotNull($verify);

        // Expired link: the click is gone.
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET verify_expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $requestId]);
        $click = $this->call('GET', self::BASE . '/public/verify?request_id=' . urlencode($verify['request_id']) . '&token=' . urlencode($verify['token']));
        self::assertSame(410, $click['status']);

        // The due tick expires the request and clears the pending email.
        Event::emit('gdpr-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        $row = $this->requestRow($requestId);
        self::assertNotNull($row);
        self::assertSame('expired', $row['state']);
        self::assertNull($row['guest_email_pending']);
        self::assertNull($row['verify_token_hash']);
        self::assertNotNull($this->mailTo('guest@test.local', 'expired'));
    }

    public function testDryRunPreviewCountsAndWritesNothing(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email']);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);

        $before = [
            'wishlists' => count($this->rows('SELECT * FROM wishlists WHERE customer_id = ?', ['cust-1'])),
            'name' => (string) $this->rows('SELECT name FROM customers WHERE id = ?', ['cust-1'])[0]['name'],
        ];
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status'], (string) json_encode($dryRun['json']));
        $preview = $dryRun['json']['data']['preview'];
        self::assertIsArray($preview);
        $counts = $this->previewByEntity($preview);
        self::assertSame(1, $counts['customers']);
        self::assertSame(2, $counts['orders']);
        self::assertSame(1, $counts['invoices']);
        self::assertSame(1, $counts['payments']);
        self::assertSame(1, $counts['addresses']);
        self::assertSame(1, $counts['customer_notification_preferences']);
        self::assertSame(1, $counts['consent_audit_events']);
        self::assertSame(3, $counts['product_reviews']);
        self::assertSame(5, $counts['wishlists']);
        self::assertSame(1, $counts['loyalty_accounts']);
        self::assertSame(1, $counts['loyalty_ledger']);
        self::assertSame(1, $counts['gift_credits']);
        self::assertSame('retain', $this->previewActions($preview)['gift_credits']);
        self::assertSame(1, $counts['ext_affiliate_referrers']);
        self::assertSame(1, $counts['ext_affiliate_ledger']);
        self::assertSame(1, $counts['subscriptions']);
        self::assertSame(1, $counts['guest_order_access']);
        self::assertSame(1, $counts['ext_abandoned_cart_snapshots']);
        self::assertSame(2, $counts['ext_review_requests_queue']);
        self::assertSame(1, $counts['ext_preorder_queue']);
        self::assertSame(1, $counts['ext_email_capture_subscribers']);
        self::assertSame(1, $counts['ext_product_qa']);
        self::assertSame(2, $counts['outbox_messages']);
        self::assertSame(1, $counts['ext_gdpr_requests']);

        // The dry-run writes nothing to the merchant data.
        self::assertSame($before['wishlists'], count($this->rows('SELECT * FROM wishlists WHERE customer_id = ?', ['cust-1'])));
        self::assertSame($before['name'], (string) $this->rows('SELECT name FROM customers WHERE id = ?', ['cust-1'])[0]['name']);
        self::assertSame('approved', (string) $this->requestRow($requestId)['state']);

        // Dry-run on a non-erasure type is refused.
        $export = $this->submitSignedIn($member['access'], 'export');
        $badDryRun = $this->call('GET', self::BASE . '/admin/requests/' . $export['id'] . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(422, $badDryRun['status']);
    }

    public function testDryRunPreviewBlocksOnGiftBalance(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email'], 100000);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status']);
        $actions = $this->previewActions($dryRun['json']['data']['preview']);
        self::assertSame('block', $actions['gift_credits']);
    }

    public function testErasureRequiresDryRun(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email']);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);

        // No confirmation flag: refused.
        $noFlag = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(422, $noFlag['status']);
        // Confirmation without any dry-run: refused.
        $noPreview = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(422, $noPreview['status']);
        // Dry-run, then change the data: the preview is stale, refused.
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status']);
        // A new wishlist row on a fresh product changes the preview counts.
        $this->seedProduct('prod-6');
        $this->seedWishlist('wish-6', 'cust-1', 'prod-6');
        $stale = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(422, $stale['status'], (string) json_encode($stale['json']));
        // Fresh dry-run, then fulfil: works.
        $dryRun2 = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun2['status']);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);
    }

    public function testSignedInErasureEndToEnd(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email']);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status']);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);

        $email = $member['email'];
        // Customer anonymised by core (name + email); phone is untouched
        // by core's anonymise — recorded as a known gap, not asserted.
        $customer = $this->rows('SELECT * FROM customers WHERE id = ?', ['cust-1'])[0];
        self::assertSame('Deleted customer', $customer['name']);
        self::assertStringStartsWith('deleted-', (string) $customer['email']);
        self::assertStringEndsWith('@invalid.local', (string) $customer['email']);
        // Financial records retained, untouched.
        self::assertCount(2, $this->rows('SELECT * FROM orders WHERE customer_id = ?', ['cust-1']));
        self::assertCount(1, $this->rows('SELECT * FROM invoices WHERE order_id = ?', ['order-1']));
        self::assertCount(1, $this->rows('SELECT * FROM payments WHERE order_id = ?', ['order-1']));
        self::assertNull($this->rows('SELECT guest_email FROM orders WHERE id = ?', ['order-1'])[0]['guest_email']);
        // Addresses deleted; preferences zeroed; consent proof retained.
        self::assertCount(0, $this->rows('SELECT * FROM addresses WHERE customer_id = ?', ['cust-1']));
        $prefs = $this->rows('SELECT * FROM customer_notification_preferences WHERE customer_id = ?', ['cust-1'])[0];
        self::assertSame(0, (int) $prefs['transactional_email']);
        self::assertSame(0, (int) $prefs['marketing_email']);
        self::assertCount(1, $this->rows('SELECT * FROM consent_audit_events WHERE customer_id = ?', ['cust-1']));
        // Reviews retained with the original customer id (author resolves
        // to 'Deleted customer' through the anonymised customer row).
        self::assertCount(3, $this->rows('SELECT * FROM product_reviews WHERE customer_id = ?', ['cust-1']));
        // Wishlist deleted; loyalty closed + forfeited, ledger retained.
        self::assertCount(0, $this->rows('SELECT * FROM wishlists WHERE customer_id = ?', ['cust-1']));
        $loyalty = $this->rows('SELECT * FROM loyalty_accounts WHERE customer_id = ?', ['cust-1'])[0];
        self::assertSame(0, (int) $loyalty['balance_points']);
        self::assertSame('closed', $loyalty['state']);
        self::assertCount(1, $this->rows('SELECT * FROM loyalty_ledger WHERE customer_id = ?', ['cust-1']));
        // Zero-balance gift credit retained as liability history.
        $gift = $this->rows('SELECT * FROM gift_credits WHERE owner_customer_id = ?', ['cust-1'])[0];
        self::assertSame('active', $gift['state']);
        self::assertSame(0, (int) $gift['balance_minor']);
        // Affiliate severed + deactivated; unpaid commission forfeited.
        $referrer = $this->rows('SELECT * FROM ext_affiliate_referrers WHERE code = ?', ['AFF1'])[0];
        self::assertNull($referrer['customer_id']);
        self::assertSame('inactive', $referrer['state']);
        self::assertSame('forfeited', $this->rows('SELECT * FROM ext_affiliate_ledger WHERE code = ?', ['AFF1'])[0]['state']);
        // Subscription cancelled.
        $subscription = $this->rows('SELECT * FROM subscriptions WHERE customer_id = ?', ['cust-1'])[0];
        self::assertSame('cancelled', $subscription['state']);
        self::assertNotNull($subscription['cancelled_at']);
        // Preorder anonymised (row kept); email capture deleted; QA renamed.
        self::assertNull($this->rows('SELECT * FROM ext_preorder_queue WHERE id = ?', ['pre-1'])[0]['customer_id']);
        self::assertCount(0, $this->rows('SELECT * FROM ext_email_capture_subscribers WHERE customer_id = ?', ['cust-1']));
        self::assertSame('Deleted customer', $this->rows('SELECT * FROM ext_product_qa WHERE id = ?', ['qa-1'])[0]['customer_name']);
        // Review queue: pending deleted, sent anonymised.
        self::assertCount(0, $this->rows('SELECT * FROM ext_review_requests_queue WHERE id = ?', ['rq-1']));
        $sent = $this->rows('SELECT * FROM ext_review_requests_queue WHERE id = ?', ['rq-2'])[0];
        self::assertSame('deleted@invalid.local', $sent['customer_email']);
        self::assertSame('Deleted customer', $sent['customer_name']);
        // Abandoned cart deleted; outbox scrubbed; guest access revoked.
        self::assertCount(0, $this->rows('SELECT * FROM ext_abandoned_cart_snapshots WHERE customer_id = ?', ['cust-1']));
        $outbox = $this->rows('SELECT * FROM outbox_messages WHERE id = ?', ['ob-1'])[0];
        self::assertStringNotContainsString($email, (string) $outbox['payload_json']);
        self::assertStringNotContainsString('cust-1', (string) $outbox['payload_json']);
        self::assertNotNull($this->rows('SELECT * FROM guest_order_access WHERE order_id = ?', ['order-1'])[0]['revoked_at']);
        // Prior export payloads in privacy_requests are scrubbed.
        foreach ($this->rows('SELECT * FROM privacy_requests WHERE customer_id = ?', ['cust-1']) as $privacyRow) {
            self::assertStringContainsString('"purged":true', (string) $privacyRow['result_json']);
        }
        // The request's own history is retained as compliance proof, and
        // a fulfilled notice was sent (to the anonymised address, since
        // the customer email was already replaced by then).
        self::assertSame('fulfilled', (string) $this->requestRow($requestId)['state']);
        $fulfilledMails = array_values(array_filter($this->sent, static fn (array $mail): bool => str_contains((string) ($mail['subject'] ?? ''), 'fulfilled')));
        self::assertNotSame([], $fulfilledMails, 'A fulfilled notice mail must have been sent');
    }

    public function testBlockedErasureGiftBalanceThenVoid(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email'], 100000);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status']);

        $blocked = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $blocked['status'], (string) json_encode($blocked['json']));
        self::assertSame('blocked', $blocked['json']['data']['state']);
        self::assertSame('gift_credit_balance', $blocked['json']['data']['blocked_reason']);
        self::assertNotNull($this->mailTo($member['email'], 'blocked'));

        // Void the credit, re-run the preview (the old one is stale: the
        // gift action flipped block -> retain), then fulfil.
        Database::connection()->prepare("UPDATE gift_credits SET state = 'voided', balance_minor = 0 WHERE owner_customer_id = ?")
            ->execute(['cust-1']);
        $dryRun2 = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun2['status']);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);
    }

    /**
     * B3 regression: two dry-run previews recorded in the SAME second
     * must still resolve to the preview matching the current data. The
     * old `latestDryRun` (`ORDER BY created_at DESC, id DESC`) picked
     * between same-second previews at random because `Ids::new()` is
     * random, so this flow flaked ~1/3. The tie is forced here by
     * rewriting both events to one fixed second, so the test is
     * deterministic — it does not depend on the two dry-runs happening
     * to land in the same wall-clock second.
     */
    public function testDryRunGateResolvesSameSecondPreviews(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email'], 100000);
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status']);

        $blocked = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $blocked['status'], (string) json_encode($blocked['json']));
        self::assertSame('blocked', $blocked['json']['data']['state']);

        // Void the credit: the first preview is now stale.
        Database::connection()->prepare("UPDATE gift_credits SET state = 'voided', balance_minor = 0 WHERE owner_customer_id = ?")
            ->execute(['cust-1']);
        // Fulfil without a fresh preview is still refused (gate stays strict).
        $stale = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(422, $stale['status'], (string) json_encode($stale['json']));
        self::assertSame('blocked', (string) $this->requestRow($requestId)['state']);

        $dryRun2 = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun2['status']);

        // Force the same-second tie both previews would hit by timing
        // luck: rewrite every dry-run event to one fixed second.
        Database::connection()->prepare(
            "UPDATE ext_gdpr_request_events SET created_at = '2026-11-29 12:00:00' WHERE request_id = ? AND note LIKE 'Dry-run preview: %'"
        )->execute([$requestId]);
        $tied = $this->rows(
            "SELECT created_at FROM ext_gdpr_request_events WHERE request_id = ? AND note LIKE 'Dry-run preview: %'",
            [$requestId]
        );
        self::assertCount(2, $tied, 'Exactly two dry-run previews must exist');
        foreach ($tied as $event) {
            self::assertSame('2026-11-29 12:00:00', (string) $event['created_at'], 'Both previews must share one second');
        }

        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);
    }

    public function testBlockedErasureLegalHoldThenRelease(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email']);
        $this->seedLegalHold('cust-1');
        $created = $this->submitSignedIn($member['access'], 'erasure');
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $dryRun = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun['status']);

        $blocked = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $blocked['status'], (string) json_encode($blocked['json']));
        self::assertSame('blocked', $blocked['json']['data']['state']);
        self::assertSame('legal_hold', $blocked['json']['data']['blocked_reason']);

        Database::connection()->prepare("UPDATE privacy_requests SET legal_hold = 0 WHERE customer_id = ? AND type = 'legal_hold'")
            ->execute(['cust-1']);
        $dryRun2 = $this->call('GET', self::BASE . '/admin/requests/' . $requestId . '/dry-run', [], $this->headers($admin['access']));
        self::assertSame(200, $dryRun2['status']);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => true], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);
    }

    public function testRectificationAppliesCorrection(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedFullCustomer('cust-1', $member['email']);
        $created = $this->submitSignedIn($member['access'], 'rectification', ['field' => 'name', 'value' => 'Lan Moi']);
        $requestId = (string) $created['id'];
        $this->approveRequest($admin['access'], $requestId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status'], (string) json_encode($fulfilled['json']));
        self::assertSame('fulfilled', $fulfilled['json']['data']['state']);
        self::assertSame('Lan Moi', (string) $this->rows('SELECT name FROM customers WHERE id = ?', ['cust-1'])[0]['name']);
        $notice = $this->mailTo($member['email'], 'fulfilled');
        self::assertNotNull($notice);
        self::assertStringContainsString('Lan Test', (string) ($notice['body'] ?? ''));

        // Address correction goes to the address row.
        $created2 = $this->submitSignedIn($member['access'], 'rectification', ['field' => 'address.city', 'value' => 'Da Nang', 'address_id' => 'addr-1']);
        $requestId2 = (string) $created2['id'];
        $this->approveRequest($admin['access'], $requestId2);
        $fulfilled2 = $this->call('POST', self::BASE . '/admin/requests/' . $requestId2 . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled2['status']);
        self::assertSame('Da Nang', (string) $this->rows('SELECT city FROM addresses WHERE id = ?', ['addr-1'])[0]['city']);

        // Customer-phone correction goes to the first address phone —
        // there is no customers.phone column on this base.
        $created3 = $this->submitSignedIn($member['access'], 'rectification', ['field' => 'phone', 'value' => '+84900000099']);
        $requestId3 = (string) $created3['id'];
        $this->approveRequest($admin['access'], $requestId3);
        $fulfilled3 = $this->call('POST', self::BASE . '/admin/requests/' . $requestId3 . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled3['status'], (string) json_encode($fulfilled3['json']));
        self::assertSame('fulfilled', $fulfilled3['json']['data']['state']);
        self::assertSame('+84900000099', (string) $this->rows('SELECT phone FROM addresses WHERE id = ?', ['addr-1'])[0]['phone']);

        // Rectification is signed-in only: guests cannot request it.
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guestRect = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'rectification',
        ], $this->publicHeaders());
        self::assertSame(422, $guestRect['status']);
    }

    public function testRejectionEmailsReason(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];
        $rejected = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/reject', ['reason' => 'Out of scope'], $this->headers($admin['access']));
        self::assertSame(200, $rejected['status'], (string) json_encode($rejected['json']));
        self::assertSame('rejected', $rejected['json']['data']['state']);
        self::assertSame('Out of scope', $rejected['json']['data']['rejection_reason']);
        $notice = $this->mailTo($member['email'], 'rejected');
        self::assertNotNull($notice);
        self::assertStringContainsString('Out of scope', (string) ($notice['body'] ?? ''));

        // A rejected request cannot be fulfilled afterwards.
        $fulfil = $this->call('POST', self::BASE . '/admin/requests/' . $requestId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(422, $fulfil['status']);
    }

    public function testDirectCorePanel(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedCustomer('cust-1', 'lan@test.local', true);
        Database::table('privacy_requests')->insert([
            'id' => 'pr-1', 'customer_id' => 'cust-1', 'type' => 'export',
            'state' => 'completed', 'idempotency_key' => 'pr-1',
            'fingerprint' => hash('sha256', 'pr-1'), 'result_json' => '{"customer_id":"cust-1"}',
            'legal_hold' => 0, 'created_at' => date('Y-m-d H:i:s'),
            'completed_at' => date('Y-m-d H:i:s'),
        ]);
        $res = $this->call('GET', self::BASE . '/admin/direct', [], $this->headers($admin['access']));
        self::assertSame(200, $res['status']);
        $rows = $res['json']['data']['table']['rows'] ?? [];
        self::assertNotSame([], $rows);
        $types = array_column($rows, 'type');
        self::assertContains('export', $types);
    }

    public function testConsentNeverGated(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        // Marketing consent OFF: the transactional receipt must still send.
        $this->seedCustomer('cust-1', $member['email'], false);
        $created = $this->submitSignedIn($member['access'], 'export');
        self::assertSame('received', $created['state']);
        self::assertNotNull($this->mailTo($member['email'], 'received'));
    }

    public function testDueScanSweeps(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();

        // (a) Unverified guest request with an expired link.
        $this->seedGuestOrder('order-g1', 'guest@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'guest@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        $guestId = (string) $guest['json']['data']['id'];
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET verify_expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $guestId]);

        // (b) Fulfilled export 8 days ago (auto-close, download NOT expired).
        $this->seedFullCustomer('cust-1', $member['email']);
        $export = $this->submitSignedIn($member['access'], 'export');
        $exportId = (string) $export['id'];
        $this->approveRequest($admin['access'], $exportId);
        $fulfilled = $this->call('POST', self::BASE . '/admin/requests/' . $exportId . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled['status']);
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET fulfilled_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 8 * 86400), $exportId]);

        // (c) Fulfilled export recently, download expired (file delete).
        $export2 = $this->submitSignedIn($member['access'], 'export');
        // Dedupe: the first export is fulfilled, so a second export is open.
        $export2Id = (string) $export2['id'];
        $this->approveRequest($admin['access'], $export2Id);
        $fulfilled2 = $this->call('POST', self::BASE . '/admin/requests/' . $export2Id . '/fulfil', ['dry_run_confirmed' => false], $this->headers($admin['access']));
        self::assertSame(200, $fulfilled2['status']);
        $row2 = $this->requestRow($export2Id);
        self::assertNotNull($row2);
        $file2 = GdprRequestsService::defaultExportDir() . '/' . $row2['download_token_hash'] . '.json';
        self::assertFileExists($file2);
        Database::connection()->prepare('UPDATE ext_gdpr_requests SET download_expires_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', time() - 60), $export2Id]);

        // (d) Closed request 25 months ago (retention purge, default 24).
        $old = $this->submitSignedIn($member['access'], 'erasure');
        $oldId = (string) $old['id'];
        Database::connection()->prepare("UPDATE ext_gdpr_requests SET state = 'closed', closed_at = ?, created_at = ? WHERE id = ?")
            ->execute([date('Y-m-d H:i:s', time() - 25 * 30 * 86400), date('Y-m-d H:i:s', time() - 25 * 30 * 86400), $oldId]);

        // A dry-run tick with nothing pending emits nothing.
        Event::emit('gdpr-requests.due', 'not-an-array');
        self::assertSame('identity_pending', (string) $this->requestRow($guestId)['state']);

        Event::emit('gdpr-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame('expired', (string) $this->requestRow($guestId)['state']);
        self::assertSame('closed', (string) $this->requestRow($exportId)['state']);
        self::assertFileDoesNotExist($file2);
        self::assertNull($this->requestRow($export2Id)['download_token_hash']);
        self::assertNull($this->requestRow($oldId));
        self::assertSame([], $this->eventRows($oldId));
    }

    public function testAdminPanelsQueueOverviewSettings(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $created = $this->submitSignedIn($member['access'], 'export');
        $this->seedGuestOrder('order-g1', 'lan.nguyen@test.local', 'ORD-G1');
        $guest = $this->call('POST', self::BASE . '/public/requests', [
            'order_number' => 'ORD-G1', 'email' => 'lan.nguyen@test.local', 'type' => 'export',
        ], $this->publicHeaders());
        $guestId = (string) $guest['json']['data']['id'];

        $overview = $this->call('GET', self::BASE . '/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overview['status']);
        $stats = [];
        foreach ($overview['json']['data']['stats'] as $stat) {
            $stats[(string) $stat['label']] = $stat['value'];
        }
        self::assertSame(1, $stats['Received']);
        self::assertSame(1, $stats['Awaiting verification']);

        // The queue never shows a full guest email — domain only.
        $queue = $this->call('GET', self::BASE . '/admin/requests', [], $this->headers($admin['access']));
        self::assertSame(200, $queue['status']);
        $rows = $queue['json']['data']['table']['rows'];
        self::assertCount(2, $rows);
        $byId = [];
        foreach ($rows as $row) $byId[(string) $row['id']] = $row;
        self::assertSame('cust-1', $byId[(string) $created['id']]['requester']);
        self::assertSame('guest@test.local', $byId[$guestId]['requester']);
        self::assertStringNotContainsString('lan.nguyen@test.local', (string) json_encode($rows));

        // Detail shows the full guest email only while identity_pending.
        $detail = $this->call('GET', self::BASE . '/admin/requests/' . $guestId, [], $this->headers($admin['access']));
        self::assertSame(200, $detail['status']);
        self::assertSame('lan.nguyen@test.local', $detail['json']['data']['guest_email']);
        self::assertNotSame([], $detail['json']['data']['events']);

        // Settings: defaults, valid save, out-of-range rejected.
        $settings = $this->call('GET', self::BASE . '/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $settings['status']);
        self::assertSame(30, $settings['json']['data']['sla_days']);
        self::assertSame(7, $settings['json']['data']['verify_expiry_days']);
        self::assertSame(7, $settings['json']['data']['export_download_days']);
        self::assertSame(24, $settings['json']['data']['request_retention_months']);
        $okSettings = $this->call('PUT', self::BASE . '/admin/settings', ['sla_days' => 15], $this->headers($admin['access']));
        self::assertSame(200, $okSettings['status']);
        self::assertSame(15, $okSettings['json']['data']['sla_days']);
        $badSettings = $this->call('PUT', self::BASE . '/admin/settings', ['sla_days' => 99], $this->headers($admin['access']));
        self::assertSame(422, $badSettings['status']);
    }

    public function testLifecycleInstallEnableDisableUninstall(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $created = $this->submitSignedIn($member['access'], 'export');
        $requestId = (string) $created['id'];

        $service = $this->service();
        $service->disable(self::EXTENSION_ID);
        self::assertSame('disabled', $this->state(self::EXTENSION_ID));
        self::assertTrue($this->tableExists('ext_gdpr_requests'));
        self::assertCount(1, $this->requestRows());

        // Disabled: routes are not mounted, and the due tick does nothing.
        $this->remountRoutes();
        $gone = $this->call('GET', self::BASE . '/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        Event::emit('gdpr-requests.due', ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame('received', (string) $this->requestRow($requestId)['state']);

        $service->uninstall(self::EXTENSION_ID, false);
        self::assertSame('disabled', $this->state(self::EXTENSION_ID));
        self::assertCount(1, $this->requestRows());

        $service->install(ExtensionManifest::fromArray((new GdprRequestsExtension())->manifest()));
        $service->enable(self::EXTENSION_ID);
        self::assertSame('enabled', $this->state(self::EXTENSION_ID));
        self::assertCount(1, $this->requestRows());
        self::assertSame('received', (string) $this->requestRow($requestId)['state']);
    }

    public function testUninstallRemoveDataDropsTablesKeepsCoreIntact(): void
    {
        $this->enableFree();
        $member = $this->memberToken();
        $this->seedCustomer('cust-1', $member['email'], true);
        $this->submitSignedIn($member['access'], 'export');
        self::assertCount(1, $this->requestRows());

        $service = $this->service();
        $service->uninstall(self::EXTENSION_ID, true);
        self::assertNull($this->state(self::EXTENSION_ID));
        self::assertFalse($this->tableExists('ext_gdpr_requests'));
        self::assertFalse($this->tableExists('ext_gdpr_request_events'));
        self::assertFalse($this->tableExists('ext_gdpr_settings'));
        self::assertTrue($this->tableExists('orders'));
        self::assertTrue($this->tableExists('customers'));
        self::assertCount(1, $this->rows('SELECT * FROM customers WHERE id = ?', ['cust-1']));
    }

    // ------------------------------------------------------------ QIT

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/GdprRequests';
        $installer = new ExtensionPackageInstaller($this->basePath());
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-gdpr-requests-' . bin2hex(random_bytes(4)) . '.zip';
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
