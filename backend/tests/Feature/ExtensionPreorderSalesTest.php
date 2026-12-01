<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\ScheduledCommerceOperationsCommand;
use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\PreorderSales\Extension as PreorderSalesExtension;
use App\Extensions\Siro\PreorderSales\PreorderSalesService;
use App\Models\Extension;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\Reservation;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Order\Application\OrderManager;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Preorder\Application\PreorderScheduledScan;
use App\Modules\Shared\Hooks\HookBus;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\OrderRepository;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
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
 * Batch 2 C3 — Pre-order Sales free package (siro/preorder-sales).
 * RULE-E10 test matrix rows 1-8 + SPEC §10 lane tests T1–T21 (T20 LCP/a11y
 * is a live-check item, recorded in lanes/c3/REPORT.md, not a unit test).
 */
final class ExtensionPreorderSalesTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

    private ?string $packedZip = null;

    private CartService $carts;
    private CheckoutService $checkout;
    private QuoteService $quotes;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $container = Container::getInstance();
        $this->carts = $container->make(CartService::class);
        $this->checkout = $container->make(CheckoutService::class);
        $this->quotes = $container->make(QuoteService::class);
        class_exists(PreorderSalesExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        PreorderSalesService::clearWindowCache();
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
        HookBus::resetShared();
        MailTemplateRegistry::reset();
        Mailer::reset();
        PreorderSalesService::clearWindowCache();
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
        // The test Request never parses `?k=v` out of the path (core
        // Request takes the query array as-is) and the Router matches the
        // raw path — a query string in the URL would 404 static routes
        // and leak into dynamic segments. Split it like a real web
        // server does before dispatching.
        $query = [];
        $cleanPath = $path;
        $question = strpos($path, '?');
        if ($question !== false) {
            parse_str((string) substr($path, $question + 1), $query);
            $cleanPath = (string) substr($path, 0, $question);
        }
        $request = new Request($method, $cleanPath, $query, $headers, $body, '127.0.0.1');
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

    /** @return array{access: string, role: string, email: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'preorder-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'preorder', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role, 'email' => $email];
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
            'Idempotency-Key' => $idempotencyKey ?? ('preorder-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function publicHeaders(?string $idempotencyKey = null): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => $idempotencyKey ?? ('preorder-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new PreorderSalesExtension())->manifest()));
        $service->enable(PreorderSalesExtension::id());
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

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function plugin(): PreorderSalesService
    {
        return new PreorderSalesService();
    }

    private function seedProduct(string $productId, string $variantId, int $priceMinor, bool $isPreorder, bool $allowBackorder = false, ?int $stock = null): void
    {
        Product::create([
            'id' => $productId, 'name' => 'Preorder ' . $productId, 'slug' => 'preorder-' . $productId,
            'type' => 'simple', 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web',
            'locale' => 'en', 'currency' => 'VND', 'is_preorder' => $isPreorder ? 1 : 0,
            'allow_backorder' => $allowBackorder ? 1 : 0,
        ]);
        (new CartRepository())->createVariant(['id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId, 'price_minor' => $priceMinor]);
        if ($stock !== null) (new InventoryRepository())->setOnHand($variantId, $stock, 'test');
    }

    /** @return array<string, mixed> */
    private function createWindow(string $productId, string $variantId, ?string $expectedDate, ?int $maxQty = null, ?string $note = null): array
    {
        return $this->plugin()->createWindow($this->scope(), [
            'product_id' => $productId, 'variant_id' => $variantId,
            'expected_date' => $expectedDate, 'max_qty' => $maxQty, 'expected_note' => $note,
        ], 'test-merchant');
    }

    /**
     * Place a preorder order through the real flow: HTTP preorder add
     * (writes the cart line + intent) -> quote -> place. Returns order +
     * line ids. `guest_token` is the plain token from the place response
     * — core stores only a sha256 hash (`guest_order_access`), never the
     * plain token on the orders row, so tests must carry it from here.
     * @return array{order_id: string, line_id: string, cart_id: string, number: string, guest_token: string}
     */
    private function placePreorder(string $variantId, int $qty, string $key, string $email = 'buyer@example.com', ?string $customerId = null): array
    {
        $body = ['variant_id' => $variantId, 'qty' => $qty];
        if ($customerId !== null) $body['customer_id'] = $customerId;
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', $body, $this->publicHeaders());
        self::assertContains($added['status'], [200, 201], (string) json_encode($added['json']));
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, $key, $email, null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        $lines = (new OrderRepository())->lines($orderId);
        self::assertNotSame([], $lines);
        $lineId = (string) ($lines[0]['id'] ?? '');
        return ['order_id' => $orderId, 'line_id' => $lineId, 'cart_id' => $cartId, 'number' => (string) ($placed['number'] ?? ''), 'guest_token' => (string) ($placed['guest_access_token'] ?? '')];
    }

    private function memberUserId(string $email): string
    {
        $rows = $this->rows('SELECT id FROM users WHERE email = ?', [$email]);
        self::assertNotSame([], $rows, 'The member user row must exist');
        $userId = (string) (int) ($rows[0]['id'] ?? 0);
        self::assertNotSame('', $userId, 'The member user id must not be empty');
        return $userId;
    }

    /**
     * Place a preorder as a real member: the cart is an unclaimed cart
     * (as the storefront creates it), but checkout stamps the order with
     * the auth user id — the production identity split.
     * @return array{order_id: string, line_id: string, cart_id: string, number: string, guest_token: string}
     */
    private function placeMemberPreorder(string $variantId, int $qty, string $key, string $userId): array
    {
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => $variantId, 'qty' => $qty], $this->publicHeaders());
        self::assertContains($added['status'], [200, 201], (string) json_encode($added['json']));
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, $key, null, null, ['store_id' => 'default', 'channel_id' => 'web'], null, $userId);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        $lines = (new OrderRepository())->lines($orderId);
        self::assertNotSame([], $lines);
        $lineId = (string) ($lines[0]['id'] ?? '');
        return ['order_id' => $orderId, 'line_id' => $lineId, 'cart_id' => $cartId, 'number' => (string) ($placed['number'] ?? ''), 'guest_token' => (string) ($placed['guest_access_token'] ?? '')];
    }

    /** @return list<array<string, mixed>> */
    private function queueRowsForOrder(string $orderId): array
    {
        return $this->rows('SELECT * FROM ext_preorder_queue WHERE order_id = ? ORDER BY queue_seq ASC', [$orderId]);
    }

    /** @return array<string, mixed>|null */
    private function queueRowForOrder(string $orderId): ?array
    {
        $rows = $this->queueRowsForOrder($orderId);
        return $rows[0] ?? null;
    }

    /** @return array<string, mixed> */
    private function scan(): array
    {
        return (new PreorderScheduledScan())->scan(100, false);
    }

    private function deliverOrder(string $orderId): void
    {
        $manager = Container::getInstance()->make(OrderManager::class);
        self::assertInstanceOf(OrderManager::class, $manager);
        foreach (['paid', 'processing', 'ready_to_ship', 'shipped', 'delivered'] as $to) {
            $manager->transition($orderId, $to, 'test');
        }
    }

    /** @return array<string, mixed>|null */
    private function orderRow(string $orderId): ?array
    {
        return $this->firstRow('SELECT * FROM orders WHERE id = ?', [$orderId]);
    }

    /**
     * Extract the guest_token query value from a captured mail body
     * ('' when the mail carries no token). Mail bodies are text-only,
     * so the URL appears literally.
     * @param array<string, mixed> $mail
     */
    private function guestTokenFromMail(array $mail): string
    {
        $body = (string) ($mail['body'] ?? '');
        if (preg_match('/guest_token=([A-Za-z0-9%._-]+)/', $body, $matches) !== 1) return '';
        return rawurldecode($matches[1]);
    }

    // ------------------------------------------------------------ RULE-E10 #1

    public function testManifestValidAndBadManifestRejected(): void
    {
        self::assertContains(PreorderSalesExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new PreorderSalesExtension())->manifest();
        self::assertSame('siro/preorder-sales', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['preorder-sales:read', 'preorder-sales:manage'], $manifest['capabilities']);
        self::assertSame(['preorder-sales:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261127000071_create_ext_preorder_windows.php', $manifest['migrations'][0]);
        self::assertSame('migrations/20261127000076_create_ext_preorder_settings.php', $manifest['migrations'][5]);
        self::assertSame('admin/overview', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/allocation-log', $manifest['admin']['panels'][4]['endpoint']);
        self::assertSame('Commerce', $manifest['admin']['section']);
        self::assertArrayNotHasKey('requires_extensions', $manifest);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/PreorderSales/manifest.json');
        self::assertIsString($raw);
        $json = json_decode($raw, true);
        self::assertIsArray($json);
        self::assertSame('siro.extension/2', $json['schema'] ?? null);
        self::assertSame('App\\Extensions\\Siro\\PreorderSales\\Extension', $json['provider'] ?? null);
        // RV-20: slots.storefront is a flat string list, priorities live
        // in the storefront registry entry, never in the manifest.
        self::assertSame(['pdp.below-atc', 'cart', 'my-account', 'order-status'], $json['slots']['storefront'] ?? null);
        foreach ($json['slots']['storefront'] as $slot) self::assertIsString($slot);
        self::assertSame('^0.3', $json['requires']['commerce'] ?? null);
        self::assertSame('^1.0', $json['requires']['core'] ?? null);
        // Manifest class and manifest.json agree.
        self::assertSame($json['id'], $manifest['id']);
        self::assertSame($json['version'], $manifest['version']);

        // Bad manifests are rejected: an admin panel whose permission is
        // not declared in the manifest permissions.
        try {
            ExtensionManifest::fromArray([
                'id' => 'siro/preorder-sales', 'version' => '1.0.0',
                'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
                'permissions' => ['preorder-sales:manage'],
                'admin' => ['label' => 'Pre-order sales', 'section' => 'Commerce', 'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'preorder-sales:read'],
                ]],
            ]);
            self::fail('Expected InvalidArgumentException for admin panel permission not in manifest permissions');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('permission', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        ExtensionManifest::fromArray([
            'version' => '1.0.0',
            'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
        ]);
    }

    public function testVersionMismatchBlocksEnable(): void
    {
        $service = $this->service();
        $service->discover();
        $this->expectException(\InvalidArgumentException::class);
        $service->install(ExtensionManifest::fromArray([
            'id' => 'siro/preorder-sales', 'version' => '1.0.0',
            'requires' => ['core' => '^99.0', 'commerce' => '^0.1'],
            'capabilities' => [], 'permissions' => [],
        ]));
    }

    public function testMigrationsCreateSixScopedTables(): void
    {
        $this->enableFree();
        foreach (['ext_preorder_windows', 'ext_preorder_cart_intents', 'ext_preorder_queue', 'ext_preorder_date_history', 'ext_preorder_allocation_log', 'ext_preorder_settings'] as $table) {
            self::assertTrue($this->tableExists($table), $table . ' missing after install');
            $columns = $this->rows('PRAGMA table_info(' . $table . ')');
            $names = [];
            foreach ($columns as $column) $names[] = (string) ($column['name'] ?? '');
            self::assertContains('store_id', $names, $table . ' missing store_id');
            self::assertContains('channel_id', $names, $table . ' missing channel_id');
        }
        // RV-21: queue_seq is a plain bigint, assigned in code — the
        // migration contains no AUTO_INCREMENT spelling for it.
        $migration = (string) file_get_contents($this->basePath() . '/app/Extensions/Siro/PreorderSales/migrations/20261127000073_create_ext_preorder_queue.php');
        self::assertStringNotContainsString('AUTO_INCREMENT', $migration);
        self::assertStringNotContainsString('autoIncrement', $migration);
        self::assertStringContainsString("bigint('queue_seq')", $migration);
    }

    // ------------------------------------------------------------ RULE-E10 #2

    public function testInstallEnableDisableUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableFree();
        self::assertSame('enabled', $this->state('siro/preorder-sales'));
        self::assertTrue($this->tableExists('ext_preorder_windows'));
        self::assertTrue($this->tableExists('ext_preorder_queue'));

        $this->seedProduct('p-keep-1', 'v-keep-1', 20000, true);
        $this->createWindow('p-keep-1', 'v-keep-1', '2027-03-01');
        $placed = $this->placePreorder('v-keep-1', 1, 'keep-key-1');
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));

        $service = $this->service();
        $service->disable('siro/preorder-sales');
        self::assertSame('disabled', $this->state('siro/preorder-sales'));
        self::assertTrue($this->tableExists('ext_preorder_queue'));
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));

        $service->uninstall('siro/preorder-sales', false);
        self::assertSame('disabled', $this->state('siro/preorder-sales'));
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));

        // Reinstall reuses the data; the listener works again.
        $service->install(ExtensionManifest::fromArray((new PreorderSalesExtension())->manifest()));
        $service->enable('siro/preorder-sales');
        self::assertSame('enabled', $this->state('siro/preorder-sales'));
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        $placed2 = $this->placePreorder('v-keep-1', 1, 'keep-key-2');
        self::assertCount(1, $this->queueRowsForOrder($placed2['order_id']));
        self::assertCount(2, $this->sent);
    }

    // ------------------------------------------------------------ RULE-E10 #3 + T17

    public function testUninstallRemoveDataBlockedWithOpenPreordersThenSucceedsAfterCancel(): void
    {
        $this->enableFree();
        $this->seedProduct('p-un-1', 'v-un-1', 20000, true);
        $this->createWindow('p-un-1', 'v-un-1', '2027-03-01');
        $placed = $this->placePreorder('v-un-1', 1, 'un-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);

        $service = $this->service();
        try {
            $service->uninstall('siro/preorder-sales', true);
            self::fail('Expected remove-data uninstall to be refused while a paid preorder is open');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('paid preorder', $exception->getMessage());
            self::assertStringContainsString('1', $exception->getMessage());
        }
        // Nothing was dropped: tables and the claim survive the refusal.
        self::assertTrue($this->tableExists('ext_preorder_queue'));
        self::assertTrue($this->tableExists('ext_preorder_windows'));
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        self::assertNotNull($this->state('siro/preorder-sales'));

        // After the merchant cancels (and refunds via core), remove-data
        // succeeds and the six tables are gone with core untouched.
        $this->plugin()->cancelQueueRow($this->scope(), (string) ($queue['id'] ?? ''), 'merchant@test.local', 'Product will never arrive');
        $service->uninstall('siro/preorder-sales', true);
        self::assertNull($this->state('siro/preorder-sales'));
        foreach (['ext_preorder_windows', 'ext_preorder_cart_intents', 'ext_preorder_queue', 'ext_preorder_date_history', 'ext_preorder_allocation_log', 'ext_preorder_settings'] as $table) {
            self::assertFalse($this->tableExists($table), $table . ' should be gone');
        }
        self::assertTrue($this->tableExists('orders'));
        self::assertTrue($this->tableExists('order_lines'));
        self::assertCount(1, $this->rows('SELECT * FROM orders WHERE id = ?', [$placed['order_id']]));
    }

    // ------------------------------------------------------------ RULE-E10 #4

    public function testRoutesAuthMatrix(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $viewer = $this->token('viewer');

        $noAuth = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview');
        self::assertSame(401, $noAuth['status'], (string) json_encode($noAuth['json']));

        $forbidden = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview', [], $this->headers($viewer['access']));
        self::assertSame(403, $forbidden['status'], (string) json_encode($forbidden['json']));

        $ok = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertIsArray($ok['json']['data']['stats'] ?? null);

        // Public reads need no auth: windows + order-status shape.
        $this->seedProduct('p-auth-1', 'v-auth-1', 20000, true);
        $this->createWindow('p-auth-1', 'v-auth-1', '2027-03-01');
        $windows = $this->call('GET', '/api/ext/siro/preorder-sales/windows?product_id=p-auth-1', [], $this->publicHeaders());
        self::assertSame(200, $windows['status'], (string) json_encode($windows['json']));
        self::assertTrue($windows['json']['data']['windows'][0]['purchasable'] ?? false);

        // Public cart add needs no auth either (guest-capable, 'public').
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-auth-1', 'qty' => 1], $this->publicHeaders());
        self::assertContains($added['status'], [200, 201], (string) json_encode($added['json']));
    }

    // ------------------------------------------------------------ RULE-E10 #5

    public function testIdempotencyKeyRequiredAndReplaySafe(): void
    {
        $this->enableFree();
        $this->seedProduct('p-idem-1', 'v-idem-1', 20000, true);
        $this->createWindow('p-idem-1', 'v-idem-1', '2027-03-01');

        $noKey = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-idem-1', 'qty' => 1], [
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND',
        ]);
        self::assertSame(422, $noKey['status'], (string) json_encode($noKey['json']));

        $first = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-idem-1', 'qty' => 1], $this->publicHeaders('key-idem-1'));
        self::assertContains($first['status'], [200, 201], (string) json_encode($first['json']));
        $cartId = (string) ($first['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        // NOTE: the platform idempotency middleware validates the key
        // format only — it stores no response and replays nothing (same
        // as the C6 lane). A second POST with the same key therefore
        // reaches the handler again; replay-safety at the order level is
        // core's (PlaceOrderService replays by its own idempotency key),
        // and the queue claim is deduped by its unique key (below).
        $second = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-idem-1', 'qty' => 1], $this->publicHeaders('key-idem-1'));
        self::assertContains($second['status'], [200, 201]);

        // Re-emitted order.placed: one queue row, one mail — never a duplicate.
        $placed = $this->placePreorder('v-idem-1', 1, 'idem-key-2');
        Event::emit('order.placed', ['order_id' => $placed['order_id'], 'cart_id' => $placed['cart_id'], 'customer_id' => null, 'total_minor' => 20000]);
        Event::emit('order.placed', ['order_id' => $placed['order_id'], 'cart_id' => $placed['cart_id'], 'customer_id' => null, 'total_minor' => 20000]);
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        self::assertCount(1, $this->sent);
    }

    // ------------------------------------------------------------ RULE-E10 #6

    public function testListenerFailureDoesNotBreakCoreFlow(): void
    {
        $this->enableFree();
        // Garbage payloads must not throw.
        Event::emit('order.placed', ['customer_id' => 'nobody']);
        Event::emit('order.placed', 'not-an-array');
        self::assertSame([], $this->sent);

        // A throwing mail provider must not break the listener either:
        // the queue row is still created, the order still places.
        Mailer::useProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { throw new \RuntimeException('smtp down'); }
        });
        $this->seedProduct('p-fail-1', 'v-fail-1', 20000, true);
        $this->createWindow('p-fail-1', 'v-fail-1', '2027-03-01');
        $placed = $this->placePreorder('v-fail-1', 1, 'fail-key-1');
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        self::assertSame([], $this->sent);
    }

    // ------------------------------------------------------------ RULE-E10 #7

    public function testUpgradeKeepsStateEnabled(): void
    {
        $this->enableFree();
        $service = $this->service();
        $service->disable('siro/preorder-sales');
        self::assertSame('disabled', $this->state('siro/preorder-sales'));
        $service->upgrade(ExtensionManifest::fromArray((new PreorderSalesExtension())->manifest()));
        self::assertSame('enabled', $this->state('siro/preorder-sales'));
    }

    // ------------------------------------------------------------ store scope

    public function testStoreScopeIsolation(): void
    {
        $this->enableFree();
        $this->seedProduct('p-scope-1', 'v-scope-1', 20000, true);
        $this->createWindow('p-scope-1', 'v-scope-1', '2027-03-01');
        $placed = $this->placePreorder('v-scope-1', 1, 'scope-key-1');

        // Another store sees no windows and no queue rows.
        $other = new CommerceScope('other-store', 'web', 'en', 'VND');
        $windows = $this->plugin()->windowsForProduct($other, 'p-scope-1');
        self::assertSame([], $windows['windows']);
        $queue = $this->plugin()->queueTable($other);
        self::assertSame([], $queue['table']['rows']);
        // Default scope still sees everything.
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
    }

    // ------------------------------------------------------------ admin panels

    public function testAdminPanelsShowOverviewQueueWindowsHistoryAndLog(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-panel-1', 'v-panel-1', 20000, true);
        $window = $this->createWindow('p-panel-1', 'v-panel-1', '2027-03-01', 10, 'First batch');
        $placed = $this->placePreorder('v-panel-1', 2, 'panel-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);

        $overview = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overview['status']);
        $stats = $overview['json']['data']['stats'] ?? [];
        $byLabel = [];
        foreach ($stats as $stat) {
            if (is_array($stat)) $byLabel[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertSame(1, $byLabel['Open preorders'] ?? null);
        self::assertSame(2, $byLabel['Open preorder qty'] ?? null);
        self::assertSame(1, $byLabel['Windows open'] ?? null);

        $queueResp = $this->call('GET', '/api/ext/siro/preorder-sales/admin/queue', [], $this->headers($admin['access']));
        self::assertSame(200, $queueResp['status']);
        $queueRows = $queueResp['json']['data']['table']['rows'] ?? [];
        self::assertCount(1, $queueRows);
        self::assertSame('buyer@example.com', $queueRows[0]['buyer'] ?? null);
        self::assertSame('1', $queueRows[0]['queue_position'] ?? null);
        self::assertSame('2027-03-01', $queueRows[0]['expected_date_current'] ?? null);

        $windowsResp = $this->call('GET', '/api/ext/siro/preorder-sales/admin/windows', [], $this->headers($admin['access']));
        self::assertSame(200, $windowsResp['status']);
        $windowRows = $windowsResp['json']['data']['table']['rows'] ?? [];
        self::assertCount(1, $windowRows);
        self::assertSame('2', $windowRows[0]['sold_qty'] ?? null);
        self::assertSame('First batch', $windowRows[0]['expected_note'] ?? null);

        $history = $this->call('GET', '/api/ext/siro/preorder-sales/admin/date-history', [], $this->headers($admin['access']));
        self::assertSame(200, $history['status']);
        self::assertSame([], $history['json']['data']['table']['rows'] ?? null);

        $log = $this->call('GET', '/api/ext/siro/preorder-sales/admin/allocation-log', [], $this->headers($admin['access']));
        self::assertSame(200, $log['status']);
        self::assertSame([], $log['json']['data']['table']['rows'] ?? null);

        $settings = $this->call('GET', '/api/ext/siro/preorder-sales/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $settings['status']);
        self::assertSame(1, $settings['json']['data']['enabled'] ?? null);
        self::assertSame(1, $settings['json']['data']['allow_mixed_cart'] ?? null);

        // Queue filters: state + variant.
        $filtered = $this->call('GET', '/api/ext/siro/preorder-sales/admin/queue?state=allocated', [], $this->headers($admin['access']));
        self::assertSame([], $filtered['json']['data']['table']['rows'] ?? null);
        $byVariant = $this->call('GET', '/api/ext/siro/preorder-sales/admin/queue?variant_id=v-panel-1', [], $this->headers($admin['access']));
        self::assertCount(1, $byVariant['json']['data']['table']['rows'] ?? []);
    }

    // ------------------------------------------------------------ QIT

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/PreorderSales';
        $installer = new ExtensionPackageInstaller($this->basePath());
        // Explicit temp output: the default pack path is <source>/dist/…
        // inside the repo — never write the zip into the worktree.
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-preorder-sales-' . bin2hex(random_bytes(4)) . '.zip';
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

    // ------------------------------------------------------------ T1 (D2)

    public function testT1NoReservationRowForPreorderPlace(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t1', 'v-t1', 20000, true);
        $this->createWindow('p-t1', 'v-t1', '2027-03-01');
        $placed = $this->placePreorder('v-t1', 2, 't1-key-1');
        self::assertSame(0, Reservation::query()->where('variant_id', 'v-t1')->count());
        self::assertNull((new InventoryRepository())->findItem('v-t1', 'default'));
        $orderLines = (new OrderRepository())->lines($placed['order_id']);
        self::assertSame(1, (int) ($orderLines[0]['is_preorder'] ?? 0));
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
    }

    // ------------------------------------------------------------ T2 (D2)

    public function testT2ExpirySweepLeavesQueueRowUntouched(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t2', 'v-t2', 20000, true);
        $this->createWindow('p-t2', 'v-t2', '2027-03-01');
        $placed = $this->placePreorder('v-t2', 1, 't2-key-1');
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));

        // An expired held reservation for another variant, to prove the
        // sweep runs and only touches `held` reservations.
        $this->seedProduct('p-t2b', 'v-t2b', 15000, false, false, 5);
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-t2b', 1);
        $this->quotes->quote($cartId);
        $placedNormal = $this->checkout->place($cartId, 't2-key-2', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        self::assertSame(1, Reservation::query()->where('variant_id', 'v-t2b')->where('state', 'committed')->count());

        $dbFile = dirname(__DIR__, 2) . '/storage/tests/' . str_replace('\\', '_', static::class) . '_' . md5($this->name() . ':' . getmypid()) . '.db';
        $previous = getenv('DB_DATABASE');
        putenv('DB_DATABASE=' . $dbFile);
        try {
            $command = new ScheduledCommerceOperationsCommand(dirname(__DIR__, 2));
            ob_start();
            $exit = $command->run(['--apply', '--limit=100']);
            $output = (string) ob_get_clean();
        } finally {
            if ($previous === false) putenv('DB_DATABASE');
            else putenv('DB_DATABASE=' . $previous);
        }
        self::assertSame(0, $exit, $output);
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('preorders', $decoded);
        // The preorder queue row is untouched by every sweep.
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        self::assertSame('queued', $queue['state'] ?? null);
        self::assertSame(1, Reservation::query()->where('variant_id', 'v-t2b')->where('state', 'committed')->count());
        self::assertSame(0, Reservation::query()->where('variant_id', 'v-t2')->count());
    }

    // ------------------------------------------------------------ T3 (D3 FIFO)

    public function testT3AllocationFifoAllocatesOnlyHead(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t3', 'v-t3', 20000, true);
        $this->createWindow('p-t3', 'v-t3', '2027-03-01');
        $a = $this->placePreorder('v-t3', 2, 't3-key-a');
        $b = $this->placePreorder('v-t3', 3, 't3-key-b');
        $rowA = $this->queueRowForOrder($a['order_id']);
        $rowB = $this->queueRowForOrder($b['order_id']);
        self::assertNotNull($rowA);
        self::assertNotNull($rowB);
        self::assertSame(1, (int) ($rowA['queue_seq'] ?? 0));
        self::assertSame(2, (int) ($rowB['queue_seq'] ?? 0));

        (new InventoryRepository())->setOnHand('v-t3', 2, 'test');
        $result = $this->scan();
        self::assertSame(1, $result['allocated']);
        self::assertSame('allocated', $this->queueRowForOrder($a['order_id'])['state'] ?? null);
        self::assertSame('queued', $this->queueRowForOrder($b['order_id'])['state'] ?? null);
        $auto = $this->rows("SELECT * FROM ext_preorder_allocation_log WHERE action = 'auto'");
        self::assertCount(1, $auto);
        self::assertSame((string) ($rowA['id'] ?? ''), (string) ($auto[0]['queue_id'] ?? ''));
        $autoB = $this->rows("SELECT * FROM ext_preorder_allocation_log WHERE action = 'auto' AND queue_id = ?", [(string) ($rowB['id'] ?? '')]);
        self::assertSame([], $autoB);
    }

    // ------------------------------------------------------------ T4 (D3 head-of-line)

    public function testT4HeadOfLineBlockingNoSkipping(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t4', 'v-t4', 20000, true);
        $this->createWindow('p-t4', 'v-t4', '2027-03-01');
        $a = $this->placePreorder('v-t4', 5, 't4-key-a');
        $b = $this->placePreorder('v-t4', 1, 't4-key-b');
        (new InventoryRepository())->setOnHand('v-t4', 2, 'test');
        $result = $this->scan();
        self::assertSame(0, $result['allocated']);
        self::assertSame(1, $result['blocked']);
        self::assertSame('queued', $this->queueRowForOrder($a['order_id'])['state'] ?? null);
        self::assertSame('queued', $this->queueRowForOrder($b['order_id'])['state'] ?? null);
        $skips = $this->rows("SELECT * FROM ext_preorder_allocation_log WHERE action = 'skip'");
        self::assertCount(1, $skips);
        self::assertSame((string) ($this->queueRowForOrder($a['order_id'])['id'] ?? ''), (string) ($skips[0]['queue_id'] ?? ''));
        self::assertStringContainsString('head-of-line', (string) ($skips[0]['reason'] ?? ''));

        // Manual allocate is the escape hatch — with actor + reason.
        $rowB = $this->queueRowForOrder($b['order_id']);
        self::assertNotNull($rowB);
        $allocated = $this->plugin()->manualAllocate($this->scope(), (string) ($rowB['id'] ?? ''), 'merchant@test.local', 'Small order, customer is waiting at the shop');
        self::assertSame('allocated', $allocated['state'] ?? null);
        $manual = $this->rows("SELECT * FROM ext_preorder_allocation_log WHERE action = 'manual'");
        self::assertCount(1, $manual);
        self::assertSame('merchant@test.local', $manual[0]['actor'] ?? null);
        self::assertSame('Small order, customer is waiting at the shop', $manual[0]['reason'] ?? null);
        // A stays ahead of B in position: queue_seq is untouched.
        self::assertSame('queued', $this->queueRowForOrder($a['order_id'])['state'] ?? null);
        self::assertSame(1, (int) ($this->queueRowForOrder($a['order_id'])['queue_seq'] ?? 0));
        self::assertSame(2, (int) ($this->queueRowForOrder($b['order_id'])['queue_seq'] ?? 0));
    }

    // ------------------------------------------------------------ T5 (manual trace)

    public function testT5ManualAllocateRequiresActorAndReasonAndKeepsOrder(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t5', 'v-t5', 20000, true);
        $this->createWindow('p-t5', 'v-t5', '2027-03-01');
        $a = $this->placePreorder('v-t5', 1, 't5-key-a');
        $b = $this->placePreorder('v-t5', 1, 't5-key-b');
        $rowB = $this->queueRowForOrder($b['order_id']);
        self::assertNotNull($rowB);
        $idB = (string) ($rowB['id'] ?? '');

        try {
            $this->plugin()->manualAllocate($this->scope(), $idB, 'merchant@test.local', '');
            self::fail('Expected manual allocate without a reason to fail');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('reason', $exception->getMessage());
        }
        $allocated = $this->plugin()->manualAllocate($this->scope(), $idB, 'merchant@test.local', 'VIP customer, approved by the owner');
        self::assertSame('allocated', $allocated['state'] ?? null);
        self::assertSame('2', $allocated['queue_position'] ?? null);
        $queue = $this->plugin()->queueTable($this->scope());
        $positions = [];
        foreach ($queue['table']['rows'] as $row) $positions[(string) ($row['id'] ?? '')] = $row['queue_position'] ?? null;
        $rowA = $this->queueRowForOrder($a['order_id']);
        self::assertNotNull($rowA);
        self::assertSame('1', $positions[(string) ($rowA['id'] ?? '')] ?? null);
        self::assertSame('2', $positions[$idB] ?? null);
        // preorder_ready mail went to B's buyer with the real order URL.
        self::assertCount(3, $this->sent);
        $ready = $this->sent[2];
        self::assertSame('buyer@example.com', $ready['to'] ?? null);
        self::assertStringContainsString('/order-result?order=', (string) ($ready['body'] ?? ''));
        // The ready mail carries a FRESH guest token that actually opens
        // B's order-status panel (minted via core recovery — the old
        // code read the always-NULL orders.guest_access_token column).
        $readyToken = $this->guestTokenFromMail($ready);
        self::assertNotSame('', $readyToken);
        $readyStatus = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $b['order_id'] . '&guest_token=' . rawurlencode($readyToken), [], $this->publicHeaders());
        self::assertSame(200, $readyStatus['status'], (string) json_encode($readyStatus['json']));
    }

    // ------------------------------------------------------------ T6 (slip)

    public function testT6DateSlipNotifiesBuyersAndKeepsSnapshot(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t6', 'v-t6', 20000, true);
        $window = $this->createWindow('p-t6', 'v-t6', '2027-03-01');
        $a = $this->placePreorder('v-t6', 1, 't6-key-a');
        $b = $this->placePreorder('v-t6', 1, 't6-key-b', 'second@example.com');
        self::assertCount(2, $this->sent);

        $preview = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date-preview', ['expected_date' => '2027-04-15'], $this->headers($admin['access']));
        self::assertSame(200, $preview['status'], (string) json_encode($preview['json']));
        self::assertSame('2027-03-01', $preview['json']['data']['old_date'] ?? null);
        self::assertSame('2027-04-15', $preview['json']['data']['new_date'] ?? null);
        self::assertSame(2, $preview['json']['data']['affected_buyers'] ?? null);

        $changed = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => '2027-04-15'], $this->headers($admin['access']));
        self::assertSame(200, $changed['status'], (string) json_encode($changed['json']));
        self::assertSame(2, $changed['json']['data']['version'] ?? null);
        self::assertSame(2, $changed['json']['data']['notified_count'] ?? null);

        // History row with old -> new + notified count.
        $history = $this->rows('SELECT * FROM ext_preorder_date_history WHERE window_id = ?', [$window['id']]);
        self::assertCount(1, $history);
        self::assertSame('2027-03-01', $history[0]['old_date'] ?? null);
        self::assertSame('2027-04-15', $history[0]['new_date'] ?? null);
        self::assertSame(2, (int) ($history[0]['notified_count'] ?? 0));
        // Snapshot is immutable; live date moved.
        self::assertSame('2027-03-01', $this->queueRowForOrder($a['order_id'])['expected_date_at_order'] ?? null);
        self::assertSame('2027-04-15', $this->queueRowForOrder($a['order_id'])['expected_date_current'] ?? null);
        self::assertSame('2027-04-15', $this->queueRowForOrder($b['order_id'])['expected_date_current'] ?? null);
        // Both buyers got the date-changed mail.
        self::assertCount(4, $this->sent);
        $mail = $this->sent[2];
        self::assertSame('buyer@example.com', $mail['to'] ?? null);
        self::assertStringContainsString('2027-04-15', (string) ($mail['body'] ?? ''));
        // M1: the date-changed mail carries a guest token minted via core
        // recovery, and minting NO LONGER rotates — the token from the
        // place response keeps validating alongside the mailed token.
        $freshToken = $this->guestTokenFromMail($mail);
        self::assertNotSame('', $freshToken);
        $stale = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $a['order_id'] . '&guest_token=' . rawurlencode($a['guest_token']), [], $this->publicHeaders());
        self::assertSame(200, $stale['status'], 'M1: the place-response token must keep validating after a post-order mail');
        // My-account / order-status show the new date: the order-status
        // panel (fresh guest token) carries the live date, not the snapshot.
        $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $a['order_id'] . '&guest_token=' . rawurlencode($freshToken), [], $this->publicHeaders());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertSame('2027-04-15', $status['json']['data']['preorders'][0]['expected_date_current'] ?? null);
        self::assertSame('2027-03-01', $status['json']['data']['preorders'][0]['expected_date_at_order'] ?? null);
    }

    // ------------------------------------------------------------ T7 (TBC)

    public function testT7DateSlipToTbcShowsTbcCopy(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t7', 'v-t7', 20000, true);
        $window = $this->createWindow('p-t7', 'v-t7', '2027-03-01');
        $placed = $this->placePreorder('v-t7', 1, 't7-key-1');
        $changed = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => null], $this->headers($admin['access']));
        self::assertSame(200, $changed['status'], (string) json_encode($changed['json']));
        $windows = $this->plugin()->windowsForProduct($this->scope(), 'p-t7');
        self::assertCount(1, $windows['windows']);
        self::assertArrayHasKey('expected_date', $windows['windows'][0]);
        self::assertNull($windows['windows'][0]['expected_date']);
        // The queue row stores NULL for TBC (a `date` column cannot hold
        // the words); the presentation layer maps null -> 'to be
        // confirmed' (enrichQueueRow), which the order-status panel shows.
        $queueT7 = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queueT7);
        self::assertArrayHasKey('expected_date_current', $queueT7);
        self::assertNull($queueT7['expected_date_current']);
        // M1: the date-changed mail minted a fresh token WITHOUT rotating:
        // the place-response token keeps validating (same contract as T6).
        $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . rawurlencode($placed['guest_token']), [], $this->publicHeaders());
        self::assertSame(200, $status['status'], 'M1: the place-response token must keep validating after a post-order mail');
        $mail = $this->sent[1];
        $freshToken = $this->guestTokenFromMail($mail);
        self::assertNotSame('', $freshToken);
        $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . rawurlencode($freshToken), [], $this->publicHeaders());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertSame('to be confirmed', $status['json']['data']['preorders'][0]['expected_date_current'] ?? null);
        self::assertStringContainsString('New expected date: to be confirmed.', (string) ($mail['body'] ?? ''));
        self::assertStringContainsString('Previous expected date: 2027-03-01.', (string) ($mail['body'] ?? ''));
    }

    // ------------------------------------------------------------ T8 (mixed)

    public function testT8MixedCartOneOrderShipWhenWhole(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t8a', 'v-t8a', 20000, true);
        $this->seedProduct('p-t8b', 'v-t8b', 15000, false, false, 10);
        $this->createWindow('p-t8a', 'v-t8a', '2027-03-01');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t8a', 'qty' => 2], $this->publicHeaders());
        self::assertContains($added['status'], [200, 201]);
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        $cartToken = (string) ($added['json']['data']['access_token'] ?? '');
        $this->carts->addLine($cartId, 'v-t8b', 2);
        $cartRead = $this->call('GET', '/api/ext/siro/preorder-sales/cart/' . $cartId . '?token=' . rawurlencode($cartToken), [], $this->publicHeaders());
        self::assertSame(200, $cartRead['status'], (string) json_encode($cartRead['json']));
        self::assertTrue($cartRead['json']['data']['has_preorder'] ?? false);
        self::assertTrue($cartRead['json']['data']['ship_when_whole'] ?? false);
        self::assertCount(1, $cartRead['json']['data']['lines'] ?? []);
        self::assertSame('2027-03-01', $cartRead['json']['data']['lines'][0]['expected_date'] ?? null);

        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, 't8-key-1', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        $orderLines = (new OrderRepository())->lines($orderId);
        self::assertCount(2, $orderLines);
        $byVariant = [];
        foreach ($orderLines as $line) $byVariant[(string) $line['variant_id']] = $line;
        self::assertSame(1, (int) ($byVariant['v-t8a']['is_preorder'] ?? 0));
        self::assertSame(0, (int) ($byVariant['v-t8b']['is_preorder'] ?? 0));
        self::assertSame(0, Reservation::query()->where('variant_id', 'v-t8a')->count());
        self::assertSame(1, Reservation::query()->where('variant_id', 'v-t8b')->where('state', 'committed')->count());
        $item = (new InventoryRepository())->findItem('v-t8b', 'default');
        self::assertNotNull($item);
        self::assertSame(8, (int) ($item['on_hand'] ?? -1));
        self::assertCount(1, $this->queueRowsForOrder($orderId));
    }

    // ------------------------------------------------------------ T9 (D7)

    public function testT9StockArrivesMidCartConvertsToNormal(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t9', 'v-t9', 20000, true);
        $this->createWindow('p-t9', 'v-t9', '2027-03-01');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t9', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        $this->quotes->quote($cartId);
        // Stock arrives while the line sits in the cart.
        (new InventoryRepository())->setOnHand('v-t9', 5, 'test');
        $placed = $this->checkout->place($cartId, 't9-key-1', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        $orderLines = (new OrderRepository())->lines($orderId);
        self::assertCount(1, $orderLines);
        self::assertSame(0, (int) ($orderLines[0]['is_preorder'] ?? 1));
        self::assertSame(1, Reservation::query()->where('variant_id', 'v-t9')->where('state', 'committed')->count());
        self::assertSame([], $this->queueRowsForOrder($orderId));
        self::assertSame([], $this->rows('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', [$cartId]));
        self::assertSame([], $this->sent);
    }

    // ------------------------------------------------------------ T10 (flag survival)

    public function testT10FlagSurvivesCartQuotePlace(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t10', 'v-t10', 20000, true);
        $this->createWindow('p-t10', 'v-t10', '2027-03-01');
        $placed = $this->placePreorder('v-t10', 1, 't10-key-1');
        $orderLines = (new OrderRepository())->lines($placed['order_id']);
        self::assertCount(1, $orderLines);
        self::assertSame(1, (int) ($orderLines[0]['is_preorder'] ?? 0));
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        self::assertSame($placed['order_id'], $queue['order_id'] ?? null);
        self::assertSame($placed['line_id'], $queue['order_line_id'] ?? null);
        self::assertSame('2027-03-01', $queue['expected_date_at_order'] ?? null);
        self::assertSame('2027-03-01', $queue['expected_date_current'] ?? null);
        // The quote snapshot still matches (flag does not break it): the
        // place above succeeded through the real quote+place flow.
        $snapshot = $this->firstRow(
            'SELECT lines_json FROM pricing_snapshots WHERE owner_type = ? AND owner_id = ? ORDER BY created_at DESC LIMIT 1',
            ['cart', $placed['cart_id']]
        );
        self::assertNotNull($snapshot);
        $stored = json_decode((string) ($snapshot['lines_json'] ?? ''), true);
        self::assertIsArray($stored);
        self::assertSame(1, (int) ($stored[0]['is_preorder'] ?? 0));
    }

    // ------------------------------------------------------------ T11/T12 (veto)

    public function testT11PlaceVetoedWhenWindowClosedAfterAdd(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t11', 'v-t11', 20000, true);
        $window = $this->createWindow('p-t11', 'v-t11', '2027-03-01');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t11', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        $this->quotes->quote($cartId);
        $closed = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/close', [], $this->headers($admin['access']));
        self::assertSame(200, $closed['status']);
        try {
            $this->checkout->place($cartId, 't11-key-1', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
            self::fail('Expected place to be vetoed when the window closed after add');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Hook rejected', $exception->getMessage());
            self::assertStringContainsString('closed', $exception->getMessage());
        }
        self::assertSame([], $this->rows('SELECT * FROM orders WHERE guest_email = ? AND idempotency_key = ?', ['buyer@example.com', 't11-key-1']));
        self::assertSame([], $this->sent);
    }

    public function testT12PlaceVetoedWhenCapReachedAfterAdd(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t12', 'v-t12', 20000, true);
        $this->createWindow('p-t12', 'v-t12', '2027-03-01', 2);
        // First buyer takes the whole cap.
        $this->placePreorder('v-t12', 2, 't12-key-a');
        // Second buyer added while 1 slot was still free, then the cap filled.
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t12', 'qty' => 1], $this->publicHeaders());
        // The add itself is rejected once the cap is reached (same gate).
        self::assertSame(422, $added['status'], (string) json_encode($added['json']));
        self::assertStringContainsString('maximum quantity', (string) json_encode($added['json']));
    }

    public function testT12bPlaceVetoedWhenCapReachedBetweenAddAndPlace(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t12b', 'v-t12b', 20000, true);
        $this->createWindow('p-t12b', 'v-t12b', '2027-03-01', 2);
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t12b', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        $this->quotes->quote($cartId);
        // Another buyer takes the remaining cap before this cart places.
        $this->placePreorder('v-t12b', 2, 't12b-key-a');
        try {
            $this->checkout->place($cartId, 't12b-key-b', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
            self::fail('Expected place to be vetoed when the cap filled after add');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Hook rejected', $exception->getMessage());
            self::assertStringContainsString('maximum quantity', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ T13 (healing)

    public function testT13HealingScanRecreatesMissingQueueRow(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t13', 'v-t13', 20000, true);
        $this->createWindow('p-t13', 'v-t13', '2027-03-01');
        $placed = $this->placePreorder('v-t13', 1, 't13-key-1');
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        $overviewBefore = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overviewBefore['status']);
        // Simulate the missed order.placed event: delete the queue row.
        Database::table('ext_preorder_queue')->where('order_id', $placed['order_id'])->delete();
        self::assertSame([], $this->queueRowsForOrder($placed['order_id']));
        $overview = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview', [], $this->headers($admin['access']));
        $stats = $overview['json']['data']['stats'] ?? [];
        $byLabel = [];
        foreach ($stats as $stat) {
            if (is_array($stat)) $byLabel[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertStringContainsString('1 paid preorder', (string) ($byLabel['Unmatched paid preorders'] ?? ''));

        $result = $this->scan();
        self::assertSame(1, $result['healed']);
        $healed = $this->queueRowsForOrder($placed['order_id']);
        self::assertCount(1, $healed);
        self::assertSame('queued', $healed[0]['state'] ?? null);
        self::assertSame(1, (int) ($healed[0]['queue_seq'] ?? 0));
        // Idempotent: run it twice, still one row.
        $result2 = $this->scan();
        self::assertSame(0, $result2['healed']);
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        $overviewAfter = $this->call('GET', '/api/ext/siro/preorder-sales/admin/overview', [], $this->headers($admin['access']));
        $statsAfter = $overviewAfter['json']['data']['stats'] ?? [];
        $byLabelAfter = [];
        foreach ($statsAfter as $stat) {
            if (is_array($stat)) $byLabelAfter[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        self::assertStringContainsString('No paid preorder', (string) ($byLabelAfter['Unmatched paid preorders'] ?? ''));
    }

    // ------------------------------------------------------------ T14 (backorder)

    public function testT14BackorderTakesPrecedence(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t14', 'v-t14', 20000, true, true);
        $this->createWindow('p-t14', 'v-t14', '2027-03-01');
        $windows = $this->plugin()->windowsForProduct($this->scope(), 'p-t14');
        self::assertFalse($windows['windows'][0]['purchasable'] ?? true);
        self::assertStringContainsString('backorder', $windows['windows'][0]['reason'] ?? '');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t14', 'qty' => 1], $this->publicHeaders());
        self::assertSame(422, $added['status'], (string) json_encode($added['json']));
        // A normal add + place buys as backorder, not preorder: no queue
        // row. NOTE: core `reserve()` is stock-gated (`tryReserve`
        // requires on_hand - reserved >= qty), so a zero-stock backorder
        // line cannot place at all — this part uses a stocked backorder
        // variant to prove the normal path creates no preorder claim.
        $this->seedProduct('p-t14b', 'v-t14b', 20000, true, true, 1);
        $this->createWindow('p-t14b', 'v-t14b', '2027-03-01');
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) $cart['id'];
        $this->carts->addLine($cartId, 'v-t14b', 1);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, 't14-key-1', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        self::assertSame([], $this->queueRowsForOrder($orderId));
        self::assertSame([], $this->sent);
    }

    // ------------------------------------------------------------ T15 (gate)

    public function testT15IsPreorderWithoutWindowCannotBeBought(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t15', 'v-t15', 20000, true);
        $windows = $this->plugin()->windowsForProduct($this->scope(), 'p-t15');
        self::assertSame([], $windows['windows']);
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t15', 'qty' => 1], $this->publicHeaders());
        self::assertSame(422, $added['status'], (string) json_encode($added['json']));
        self::assertStringContainsString('no pre-order window', (string) json_encode($added['json']));
    }

    public function testWindowCreateRequiresPreorderFlag(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t15b', 'v-t15b', 20000, false);
        $resp = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows', ['product_id' => 'p-t15b', 'variant_id' => 'v-t15b', 'expected_date' => '2027-03-01'], $this->headers($admin['access']));
        self::assertSame(422, $resp['status'], (string) json_encode($resp['json']));
        self::assertStringContainsString('flagged for pre-order', (string) json_encode($resp['json']));
    }

    public function testWindowDateEditIsRejectedInFavourOfChangeDateFlow(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t15c', 'v-t15c', 20000, true);
        $window = $this->createWindow('p-t15c', 'v-t15c', '2027-03-01');
        $resp = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'], ['expected_date' => '2027-05-01'], $this->headers($admin['access']));
        self::assertSame(422, $resp['status'], (string) json_encode($resp['json']));
        self::assertStringContainsString('date-change flow', (string) json_encode($resp['json']));
        $still = $this->firstRow('SELECT * FROM ext_preorder_windows WHERE id = ?', [$window['id']]);
        self::assertSame('2027-03-01', $still['expected_date'] ?? null);
        self::assertSame(1, (int) ($still['version'] ?? 0));
    }

    // ------------------------------------------------------------ T16 (disable)

    public function testT16DisableStopsNewPreordersKeepsClaims(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t16', 'v-t16', 20000, true);
        $this->createWindow('p-t16', 'v-t16', '2027-03-01');
        $placed = $this->placePreorder('v-t16', 1, 't16-key-1');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t16', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        $this->quotes->quote($cartId);

        $this->service()->disable('siro/preorder-sales');
        self::assertSame('disabled', $this->state('siro/preorder-sales'));
        // New preorders stop: PDP block gone, cart endpoint 422.
        $windows = $this->plugin()->windowsForProduct($this->scope(), 'p-t16');
        self::assertFalse($windows['windows'][0]['purchasable'] ?? true);
        $added2 = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-t16', 'qty' => 1], $this->publicHeaders());
        self::assertSame(422, $added2['status']);
        // A cart built while enabled cannot place while disabled.
        try {
            $this->checkout->place($cartId, 't16-key-2', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web']);
            self::fail('Expected place to be vetoed while the plugin is disabled');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Hook rejected', $exception->getMessage());
            self::assertStringContainsString('disabled', $exception->getMessage());
        }
        // Claims are intact and the scan does not allocate while disabled.
        self::assertCount(1, $this->queueRowsForOrder($placed['order_id']));
        (new InventoryRepository())->setOnHand('v-t16', 5, 'test');
        $result = $this->scan();
        self::assertSame(0, $result['allocated']);
        self::assertSame('queued', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
        // Re-enable resumes allocation.
        $this->service()->enable('siro/preorder-sales');
        $result2 = $this->scan();
        self::assertSame(1, $result2['allocated']);
        self::assertSame('allocated', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
    }

    // ------------------------------------------------------------ T18 (guest)

    public function testT18GuestPreorderEndToEnd(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t18', 'v-t18', 20000, true);
        $this->createWindow('p-t18', 'v-t18', '2027-03-01');
        $placed = $this->placePreorder('v-t18', 1, 't18-key-1', 'guest@example.com');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        self::assertSame('guest@example.com', $queue['guest_email'] ?? null);
        self::assertSame('', (string) ($queue['customer_id'] ?? ''));
        // preorder_confirmed went to the guest.
        self::assertCount(1, $this->sent);
        $mail = $this->sent[0];
        self::assertSame('guest@example.com', $mail['to'] ?? null);
        self::assertStringContainsString('2027-03-01', (string) ($mail['body'] ?? ''));
        self::assertStringContainsString($placed['number'], (string) ($mail['body'] ?? ''));
        // The confirmed mail deliberately carries NO guest token: it is
        // built inside the synchronous order.placed listener, before the
        // place response hands the buyer the original token — minting
        // there would invalidate that token.
        self::assertStringNotContainsString('guest_token=', (string) ($mail['body'] ?? ''));
        // Order-status panel via the guest token (from the place
        // response — core never persists the plain token).
        $guestToken = $placed['guest_token'];
        self::assertNotSame('', $guestToken);
        $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . rawurlencode($guestToken), [], $this->publicHeaders());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertCount(1, $status['json']['data']['preorders'] ?? []);
        self::assertSame('2027-03-01', $status['json']['data']['preorders'][0]['expected_date_current'] ?? null);
        // A wrong token learns nothing.
        $wrong = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=wrong-token', [], $this->publicHeaders());
        self::assertSame(404, $wrong['status']);
    }

    public function testDateChangedMailForMemberOrderHasNoGuestToken(): void
    {
        $this->enableFree();
        $user = $this->token('viewer');
        $profileId = 'cust-member-notoken';
        Database::table('customers')->insert([
            'id' => $profileId, 'email' => $user['email'], 'name' => 'Buyer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = $this->memberUserId($user['email']);
        $this->seedProduct('p-my-nt', 'v-my-nt', 20000, true);
        $window = $this->createWindow('p-my-nt', 'v-my-nt', '2027-03-01');
        $placed = $this->placeMemberPreorder('v-my-nt', 1, 'my-nt-key-1', $userId);
        $admin = $this->token('admin');
        $changed = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => '2027-04-15'], $this->headers($admin['access']));
        self::assertSame(200, $changed['status'], (string) json_encode($changed['json']));
        self::assertCount(2, $this->sent);
        $mail = $this->sent[1];
        self::assertStringContainsString('/order-result?order=', (string) ($mail['body'] ?? ''));
        // Member orders authenticate by session — no token is minted and
        // no guest token appears in the mail; no guest_order_access row
        // exists for a member order at all.
        self::assertStringNotContainsString('guest_token=', (string) ($mail['body'] ?? ''));
        self::assertSame([], $this->rows('SELECT * FROM guest_order_access WHERE order_id = ?', [$placed['order_id']]));
    }

    // ------------------------------------------------------------ T19 (cancel)

    public function testT19MerchantCancelLinksRefundAndMovesNoMoney(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-t19', 'v-t19', 20000, true);
        $this->createWindow('p-t19', 'v-t19', '2027-03-01');
        $placed = $this->placePreorder('v-t19', 1, 't19-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $paymentsBefore = $this->rows('SELECT * FROM payments');
        $resp = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/cancel', ['reason' => 'Supplier cancelled the batch'], $this->headers($admin['access']));
        self::assertSame(200, $resp['status'], (string) json_encode($resp['json']));
        self::assertSame('cancelled', $resp['json']['data']['state'] ?? null);
        self::assertSame($placed['order_id'], $resp['json']['data']['order_id'] ?? null);
        self::assertStringContainsString('refund', $resp['json']['data']['refund_note'] ?? '');
        $row = $this->queueRowForOrder($placed['order_id']);
        self::assertSame('cancelled', $row['state'] ?? null);
        self::assertSame('Supplier cancelled the batch', $row['cancel_reason'] ?? null);
        // Cancellation mail states the refund follows via the normal process.
        self::assertCount(2, $this->sent);
        self::assertStringContainsString('Supplier cancelled the batch', (string) ($this->sent[1]['body'] ?? ''));
        // The cancelled mail carries a FRESH guest token that actually
        // opens the order-status panel.
        $cancelToken = $this->guestTokenFromMail($this->sent[1]);
        self::assertNotSame('', $cancelToken);
        $cancelStatus = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . rawurlencode($cancelToken), [], $this->publicHeaders());
        self::assertSame(200, $cancelStatus['status'], (string) json_encode($cancelStatus['json']));
        // No money moved: no payment rows appeared, order state unchanged.
        self::assertSame($paymentsBefore, $this->rows('SELECT * FROM payments'));
        self::assertSame('awaiting_payment', $this->orderRow($placed['order_id'])['state'] ?? null);
        // The log carries the cancel with actor + reason.
        $log = $this->rows("SELECT * FROM ext_preorder_allocation_log WHERE action = 'cancel'");
        self::assertCount(1, $log);
        self::assertSame($admin['email'], $log[0]['actor'] ?? null);
    }

    // ------------------------------------------------------------ fulfilment

    public function testAddToCartIntentFailureRollsBackCartLine(): void
    {
        $this->enableFree();
        $this->seedProduct('p-tx-a', 'v-tx-a', 20000, true);
        $this->createWindow('p-tx-a', 'v-tx-a', '2027-03-01');
        $opened = $this->carts->open(null, 'VND');
        $cartId = (string) ($opened['id'] ?? '');
        $cartToken = (string) ($opened['access_token'] ?? '');
        self::assertNotSame('', $cartId);
        self::assertNotSame('', $cartToken);
        // Force the intent insert to fail: a BEFORE INSERT trigger that
        // aborts every write to the intents table.
        Database::connection()->exec("CREATE TRIGGER preorder_intent_fail_test BEFORE INSERT ON ext_preorder_cart_intents BEGIN SELECT RAISE(ABORT, 'intent insert blocked for test'); END;");
        try {
            try {
                $this->plugin()->addToCart($this->scope(), ['variant_id' => 'v-tx-a', 'qty' => 1, 'cart_id' => $cartId, 'cart_token' => $cartToken]);
                self::fail('Expected addToCart to fail when the intent insert fails');
            } catch (\Throwable $exception) {
                self::assertStringContainsString('intent insert blocked', $exception->getMessage());
            }
            // The cart line was rolled back with the failed intent: no
            // orphan flagged line, no intent row.
            self::assertSame([], $this->rows('SELECT * FROM cart_lines WHERE cart_id = ?', [$cartId]));
            self::assertSame([], $this->rows('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', [$cartId]));
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_intent_fail_test');
        }
    }

    public function testManualAllocateAndCancelLogFailureRollsBackState(): void
    {
        $this->enableFree();
        $this->seedProduct('p-tx-b', 'v-tx-b', 20000, true);
        $this->createWindow('p-tx-b', 'v-tx-b', '2027-03-01');
        $placed = $this->placePreorder('v-tx-b', 1, 'tx-b-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $queueId = (string) ($queue['id'] ?? '');
        Database::connection()->exec("CREATE TRIGGER preorder_log_fail_test BEFORE INSERT ON ext_preorder_allocation_log BEGIN SELECT RAISE(ABORT, 'log insert blocked for test'); END;");
        try {
            try {
                $this->plugin()->manualAllocate($this->scope(), $queueId, 'merchant@test.local', 'test allocate');
                self::fail('Expected manualAllocate to fail when the log insert fails');
            } catch (\Throwable $exception) {
                self::assertStringContainsString('log insert blocked', $exception->getMessage());
            }
            // State rolled back with the failed log: still queued, no log row, no mail.
            $row = $this->queueRowForOrder($placed['order_id']);
            self::assertSame('queued', $row['state'] ?? null);
            self::assertSame([], $this->rows('SELECT * FROM ext_preorder_allocation_log WHERE queue_id = ?', [$queueId]));

            try {
                $this->plugin()->cancelQueueRow($this->scope(), $queueId, 'merchant@test.local', 'test cancel');
                self::fail('Expected cancelQueueRow to fail when the log insert fails');
            } catch (\Throwable $exception) {
                self::assertStringContainsString('log insert blocked', $exception->getMessage());
            }
            $row = $this->queueRowForOrder($placed['order_id']);
            self::assertSame('queued', $row['state'] ?? null);
            self::assertSame([], $this->rows('SELECT * FROM ext_preorder_allocation_log WHERE queue_id = ?', [$queueId]));
            self::assertCount(1, $this->sent, 'Only the confirmed mail was sent; the failed admin actions sent none');
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_log_fail_test');
        }
    }

    public function testDeliveredOrderMarksQueueRowsFulfilled(): void
    {
        $this->enableFree();
        $this->seedProduct('p-del', 'v-del', 20000, true);
        $this->createWindow('p-del', 'v-del', '2027-03-01');
        $a = $this->placePreorder('v-del', 1, 'del-key-a');
        $b = $this->placePreorder('v-del', 1, 'del-key-b');
        (new InventoryRepository())->setOnHand('v-del', 1, 'test');
        $this->scan();
        self::assertSame('allocated', $this->queueRowForOrder($a['order_id'])['state'] ?? null);
        self::assertSame('queued', $this->queueRowForOrder($b['order_id'])['state'] ?? null);
        $this->deliverOrder($a['order_id']);
        self::assertSame('fulfilled', $this->queueRowForOrder($a['order_id'])['state'] ?? null);
        self::assertNotSame('', (string) ($this->queueRowForOrder($a['order_id'])['fulfilled_at'] ?? ''));
        // B is untouched by A's delivery.
        self::assertSame('queued', $this->queueRowForOrder($b['order_id'])['state'] ?? null);
    }

    // ------------------------------------------------------------ T21 (sequence)

    public function testT21QueueSequenceAssignment(): void
    {
        $this->enableFree();
        $this->seedProduct('p-t21', 'v-t21', 20000, true);
        $this->createWindow('p-t21', 'v-t21', '2027-03-01');
        $a = $this->placePreorder('v-t21', 1, 't21-key-a');
        $b = $this->placePreorder('v-t21', 1, 't21-key-b');
        $rowA = $this->queueRowForOrder($a['order_id']);
        $rowB = $this->queueRowForOrder($b['order_id']);
        self::assertSame(1, (int) ($rowA['queue_seq'] ?? 0));
        self::assertSame(2, (int) ($rowB['queue_seq'] ?? 0));
        // A direct duplicate queue_seq insert is rejected by the database.
        try {
            Database::table('ext_preorder_queue')->insert([
                'id' => \App\Support\Ids::new(), 'store_id' => 'default', 'channel_id' => 'web',
                'order_id' => 'order-dup', 'order_line_id' => 'line-dup', 'product_id' => 'p-t21',
                'variant_id' => 'v-t21', 'customer_id' => null, 'guest_email' => 'dup@example.com',
                'qty' => 1, 'qty_allocated' => 0, 'queue_seq' => 1,
                'expected_date_at_order' => null, 'expected_date_current' => null, 'state' => 'queued',
                'allocated_at' => null, 'fulfilled_at' => null, 'cancelled_at' => null, 'cancel_reason' => null,
                'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            self::fail('Expected a duplicate queue_seq insert to fail');
        } catch (\Throwable $exception) {
            self::assertStringContainsString('UNIQUE', $exception->getMessage());
        }
        // The healing scan takes the next sequence, never reuses a position.
        Database::table('ext_preorder_queue')->where('order_id', $b['order_id'])->delete();
        $this->scan();
        $healed = $this->queueRowForOrder($b['order_id']);
        self::assertNotNull($healed);
        self::assertSame(2, (int) ($healed['queue_seq'] ?? 0));
    }

    // ------------------------------------------------------------ run-allocation

    public function testRunAllocationAdminActionReusesScan(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-run', 'v-run', 20000, true);
        $this->createWindow('p-run', 'v-run', '2027-03-01');
        $placed = $this->placePreorder('v-run', 1, 'run-key-1');
        (new InventoryRepository())->setOnHand('v-run', 3, 'test');
        $resp = $this->call('POST', '/api/ext/siro/preorder-sales/admin/run-allocation', [], $this->headers($admin['access']));
        self::assertSame(200, $resp['status'], (string) json_encode($resp['json']));
        self::assertSame(1, $resp['json']['data']['allocated'] ?? null);
        self::assertTrue($resp['json']['data']['tables_present'] ?? false);
        self::assertSame('allocated', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
    }

    public function testMyPreordersListsCustomerPreorders(): void
    {
        $this->enableFree();
        $user = $this->token('viewer');
        Database::table('customers')->insert([
            'id' => 'cust-t18', 'email' => $user['email'], 'name' => 'Buyer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->seedProduct('p-my', 'v-my', 20000, true);
        $this->createWindow('p-my', 'v-my', '2027-03-01');
        $placed = $this->placePreorder('v-my', 1, 'my-key-1', $user['email'], 'cust-t18');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        self::assertSame('cust-t18', $queue['customer_id'] ?? null);
        $resp = $this->call('GET', '/api/ext/siro/preorder-sales/my-preorders', [], $this->headers($user['access']));
        self::assertSame(200, $resp['status'], (string) json_encode($resp['json']));
        self::assertCount(1, $resp['json']['data']['preorders'] ?? []);
        self::assertSame($placed['order_id'], $resp['json']['data']['preorders'][0]['order_id'] ?? null);
    }

    public function testMemberPreorderVisibleInMyPreordersAndOrderStatus(): void
    {
        $this->enableFree();
        $user = $this->token('viewer');
        $profileId = 'cust-member-b02';
        Database::table('customers')->insert([
            'id' => $profileId, 'email' => $user['email'], 'name' => 'Buyer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = $this->memberUserId($user['email']);
        self::assertNotSame($profileId, $userId, 'Profile and user ids must differ (the production split)');
        $this->seedProduct('p-my-b02', 'v-my-b02', 20000, true);
        $this->createWindow('p-my-b02', 'v-my-b02', '2027-03-01');
        // B-02: a REAL member place — the order is stamped with the auth
        // user id, exactly as core stamps a member checkout.
        $placed = $this->placeMemberPreorder('v-my-b02', 1, 'my-b02-key-1', $userId);

        // The production split, proven in the rows: the order keeps the
        // user id stamp; the queue row is canonicalized to the profile.
        $order = $this->orderRow($placed['order_id']);
        self::assertNotNull($order);
        self::assertSame($userId, $order['customer_id'] ?? null, 'orders.customer_id keeps the auth user id stamp');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        self::assertSame($profileId, $queue['customer_id'] ?? null, 'queue row stores the canonical profile id (B-02)');

        $resp = $this->call('GET', '/api/ext/siro/preorder-sales/my-preorders', [], $this->headers($user['access']));
        self::assertSame(200, $resp['status'], (string) json_encode($resp['json']));
        self::assertCount(1, $resp['json']['data']['preorders'] ?? [], 'my-preorders must list the member\'s own preorder (B-02)');
        self::assertSame($placed['order_id'], $resp['json']['data']['preorders'][0]['order_id'] ?? null);

        $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'], [], $this->headers($user['access']));
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertCount(1, $status['json']['data']['preorders'] ?? [], 'order-status must not 404 for the member who placed it (B-02)');
    }

    public function testMemberPreorderHealingScanKeepsProfileId(): void
    {
        $this->enableFree();
        $user = $this->token('viewer');
        $profileId = 'cust-member-b02-heal';
        Database::table('customers')->insert([
            'id' => $profileId, 'email' => $user['email'], 'name' => 'Buyer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $userId = $this->memberUserId($user['email']);
        $this->seedProduct('p-my-b02h', 'v-my-b02h', 20000, true);
        $this->createWindow('p-my-b02h', 'v-my-b02h', '2027-03-01');
        $placed = $this->placeMemberPreorder('v-my-b02h', 1, 'my-b02h-key-1', $userId);
        self::assertSame($profileId, $this->queueRowForOrder($placed['order_id'])['customer_id'] ?? null);
        // Simulate the missed order.placed event: delete the queue row.
        Database::table('ext_preorder_queue')->where('order_id', $placed['order_id'])->delete();
        $result = $this->scan();
        self::assertSame(1, $result['healed']);
        $healed = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($healed);
        self::assertSame($profileId, $healed['customer_id'] ?? null, 'healed row stores the canonical profile id (B-02)');
    }

    public function testScanAllocationFailsClosedWhenExtensionLookupErrors(): void
    {
        $this->enableFree();
        $this->seedProduct('p-f02', 'v-f02', 20000, true);
        $this->createWindow('p-f02', 'v-f02', '2027-03-01');
        $placed = $this->placePreorder('v-f02', 1, 'f02-key-1');
        (new InventoryRepository())->setOnHand('v-f02', 5, 'test');
        // F-02: make the Extension lookup itself throw (drop the table —
        // each test gets a fresh SQLite file, so this is contained).
        // Allocation must NOT proceed while the plugin state cannot be
        // established; healing + the intent sweep stay out of this gate.
        // NOTE: Model::find serves the Extension row from a static
        // identity map — clear it first or the lookup never hits the DB.
        Database::connection()->exec('DROP TABLE extensions');
        Extension::clearIdentityMap();
        $result = $this->scan();
        self::assertSame(0, $result['allocated'], 'allocation must fail closed on an Extension lookup error (F-02)');
        self::assertSame('queued', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
    }

    // ------------------------------------------------------------ Audit tickets M1 + L8

    public function testM1PostOrderMailsDoNotRotateGuestToken(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-m1', 'v-m1', 20000, true);
        $window = $this->createWindow('p-m1', 'v-m1', '2027-03-01');
        $placed = $this->placePreorder('v-m1', 1, 'm1-key-1');
        self::assertNotSame('', $placed['guest_token']);
        self::assertCount(1, $this->sent);

        $changed1 = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => '2027-04-15'], $this->headers($admin['access']));
        self::assertSame(200, $changed1['status'], (string) json_encode($changed1['json']));
        $changed2 = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => '2027-05-01'], $this->headers($admin['access']));
        self::assertSame(200, $changed2['status'], (string) json_encode($changed2['json']));
        self::assertCount(3, $this->sent);

        $token1 = $this->guestTokenFromMail($this->sent[1]);
        $token2 = $this->guestTokenFromMail($this->sent[2]);
        self::assertNotSame('', $token1);
        self::assertNotSame('', $token2);
        self::assertNotSame($token1, $token2);
        // Every issued token still opens the order-status panel: the
        // place-response token and both mailed tokens.
        foreach ([$placed['guest_token'], $token1, $token2] as $token) {
            $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . rawurlencode($token), [], $this->publicHeaders());
            self::assertSame(200, $status['status'], 'token ' . substr($token, 0, 8) . '... must keep validating');
        }
        // Three live access rows (place + two mints); the latest minted
        // token expires ~7 days out, not 24h.
        $rows = $this->rows('SELECT * FROM guest_order_access WHERE order_id = ?', [$placed['order_id']]);
        self::assertCount(3, $rows);
        $expires = 0;
        foreach ($rows as $row) {
            if (hash_equals((string) ($row['token_hash'] ?? ''), hash('sha256', $token2))) {
                $expires = strtotime((string) ($row['expires_at'] ?? ''));
            }
        }
        self::assertGreaterThan(time() + 6 * 86400, $expires);
        self::assertLessThanOrEqual(time() + 7 * 86400 + 120, $expires);
    }

    public function testM1ScopeMismatchMailNeverCarriesBareUrl(): void
    {
        $this->enableFree();
        $this->seedProduct('p-m1b', 'v-m1b', 20000, true);
        $window = $this->createWindow('p-m1b', 'v-m1b', '2027-03-01');
        $placed = $this->placePreorder('v-m1b', 1, 'm1b-key-1');
        self::assertCount(1, $this->sent);

        // Admin scope carries a tenant the order does not have: the old
        // mint (admin scope) returned null and the mail carried a bare
        // token-less URL. The mint now runs in the order's own scope.
        $tenantScope = new CommerceScope('default', 'web', 'en', 'VND', 'tenant-x');
        $changed = $this->plugin()->changeDate($tenantScope, (string) $window['id'], '2027-04-15', 'test-merchant');
        self::assertSame(1, (int) ($changed['notified_count'] ?? 0));
        self::assertCount(2, $this->sent);
        $mail = $this->sent[1];
        $token = $this->guestTokenFromMail($mail);
        self::assertNotSame('', $token, 'the scope-mismatched mail must carry a working guest token, never a bare URL');
        $status = $this->call('GET', '/api/ext/siro/preorder-sales/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . rawurlencode($token), [], $this->publicHeaders());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
    }

    public function testL8FailedAddLeavesNoEmptyCart(): void
    {
        $this->enableFree();
        $this->seedProduct('p-l8a', 'v-l8a', 20000, true);
        $this->createWindow('p-l8a', 'v-l8a', '2027-03-01');
        $cartsBefore = count($this->rows('SELECT id FROM carts'));
        $emptyBefore = count($this->rows('SELECT id FROM carts c WHERE NOT EXISTS (SELECT 1 FROM cart_lines l WHERE l.cart_id = c.id)'));

        // qty 100 passes the preorder gates but CartService::addLine
        // rejects it (> 99) inside the transaction, after the cart was
        // opened — the failed add must not leave the empty cart behind.
        try {
            $this->plugin()->addToCart($this->scope(), ['variant_id' => 'v-l8a', 'qty' => 100]);
            self::fail('addToCart with qty 100 must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('99', $exception->getMessage());
        }
        self::assertSame($cartsBefore, count($this->rows('SELECT id FROM carts')));
        self::assertSame($emptyBefore, count($this->rows('SELECT id FROM carts c WHERE NOT EXISTS (SELECT 1 FROM cart_lines l WHERE l.cart_id = c.id)')));
    }

    public function testL8MintFailureNeverYieldsBareUrl(): void
    {
        $service = $this->plugin();
        $method = new \ReflectionMethod(PreorderSalesService::class, 'guestOrderUrl');
        $method->setAccessible(true);

        // Unknown order: the mint returns null — the old code fell back
        // to a bare token-less URL; the mail must carry no link at all.
        $ghost = ['id' => 'missing-order', 'customer_id' => null, 'guest_email' => 'ghost@example.com', 'number' => 'HD26-GHOST', 'store_id' => 'default', 'channel_id' => 'web'];
        self::assertSame('', $method->invoke($service, $ghost));

        // Guest order with no email/number on file: same — no bare URL.
        $noContact = ['id' => 'missing-order-2', 'customer_id' => null, 'guest_email' => null, 'number' => null, 'store_id' => 'default', 'channel_id' => 'web'];
        self::assertSame('', $method->invoke($service, $noContact));

        // Member orders still get the plain URL (session auth, no token
        // needed) — that bare URL is correct for members, not a fallback.
        $member = ['id' => 'member-order', 'customer_id' => 'cust-1', 'guest_email' => null, 'number' => 'HD26-M1', 'store_id' => 'default', 'channel_id' => 'web'];
        $memberUrl = $method->invoke($service, $member);
        self::assertStringContainsString('/order-result?order=member-order', (string) $memberUrl);
        self::assertStringNotContainsString('guest_token=', (string) $memberUrl);
    }
}
