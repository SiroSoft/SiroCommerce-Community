<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\PreorderSales\Extension as PreorderSalesExtension;
use App\Extensions\Siro\PreorderSales\PreorderSalesController;
use App\Extensions\Siro\PreorderSales\PreorderSalesService;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shared\Hooks\HookBus;
use App\Modules\Shared\Hooks\HookDecision;
use App\Modules\Shared\Hooks\HookName;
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
use App\Support\Ids;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — Pre-order Sales (siro/preorder-sales).
 *
 * Drives the service, controller, Extension and queue migration to full
 * line coverage. The happy paths live in ExtensionPreorderSalesTest; this
 * file covers the error/edge branches: settings coercion, listener failure
 * containment, queue-insert races, buyer-identity fallbacks, scope 400s,
 * and the admin-table reads. Tests only — production code is untouched.
 */
final class ExtensionPreorderSalesCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> Captured fake-mail sends. */
    private array $sent = [];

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

    /**
     * Auth + Idempotency-Key but NO scope headers: every scope-guarded
     * controller method must answer 400 before touching the service.
     * @return array<string, string>
     */
    private function noScopeHeaders(?string $access = null): array
    {
        $headers = ['Idempotency-Key' => 'preorder-noscope-' . bin2hex(random_bytes(6))];
        if ($access !== null) $headers['Authorization'] = 'Bearer ' . $access;
        return $headers;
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

    /** @return array<string, mixed>|null */
    private function orderRow(string $orderId): ?array
    {
        return $this->firstRow('SELECT * FROM orders WHERE id = ?', [$orderId]);
    }

    /**
     * Seed an order + preorder line + cart intent directly (no checkout
     * flow), for listener paths that need an order identity the checkout
     * never stamps (a ghost member id, or no identity at all).
     */
    private function seedPlacedOrder(string $orderId, string $lineId, string $cartId, string $variantId, ?string $customerId, ?string $guestEmail, string $number): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('orders')->insert([
            'id' => $orderId, 'number' => $number, 'customer_id' => $customerId, 'guest_email' => $guestEmail,
            'currency' => 'VND', 'subtotal_minor' => 20000, 'grand_total_minor' => 20000,
            'state' => 'paid', 'idempotency_key' => 'seed-' . $orderId, 'created_at' => $now,
        ]);
        Database::table('order_lines')->insert([
            'id' => $lineId, 'order_id' => $orderId, 'variant_id' => $variantId, 'sku' => 'SKU-' . $variantId,
            'name' => 'Preorder ' . $variantId, 'qty' => 1, 'unit_price_minor' => 20000, 'is_preorder' => 1,
        ]);
        Database::table('ext_preorder_cart_intents')->insert([
            'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web', 'cart_id' => $cartId,
            'variant_id' => $variantId, 'qty' => 1, 'window_id' => 'seed-window', 'expected_date_at_add' => '2027-03-01',
            'created_at' => $now,
        ]);
    }

    /**
     * Invoke a controller method directly (for paths the router never
     * reaches: empty route ids, no signed-in user).
     * @return array{status: int, json: mixed}
     */
    private function callController(\Closure $invoke): array
    {
        $response = $invoke();
        self::assertInstanceOf(Response::class, $response);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    // ------------------------------------------------------------ service

    public function testDefaultScopeReturnsDefaultStoreAndChannel(): void
    {
        self::assertSame(['store_id' => 'default', 'channel_id' => 'web'], PreorderSalesService::defaultScope());
    }

    public function testSaveSettingsInsertThenUpdate(): void
    {
        $this->enableFree();
        Database::connection()->exec('DELETE FROM ext_preorder_settings');
        // No row yet: the INSERT path.
        $inserted = $this->plugin()->saveSettings($this->scope(), ['enabled' => 0, 'allow_mixed_cart' => 0, 'notify_on_date_change' => 1]);
        self::assertSame(['enabled' => 0, 'allow_mixed_cart' => 0, 'notify_on_date_change' => 1], $inserted);
        self::assertCount(1, $this->rows('SELECT * FROM ext_preorder_settings'));
        // Row exists now: the UPDATE path; omitted keys keep their value.
        $updated = $this->plugin()->saveSettings($this->scope(), ['enabled' => 1]);
        self::assertSame(['enabled' => 1, 'allow_mixed_cart' => 0, 'notify_on_date_change' => 1], $updated);
        self::assertCount(1, $this->rows('SELECT * FROM ext_preorder_settings'));
    }

    public function testSaveSettingsFlagCoercion(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        // Bool true -> 1.
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/settings', ['enabled' => true], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        self::assertSame(1, $res['json']['data']['enabled'] ?? null);
        // Int outside 0/1 -> 422.
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/settings', ['enabled' => 2], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        // String '1' -> 1.
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/settings', ['enabled' => '1', 'allow_mixed_cart' => '0'], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        self::assertSame(1, $res['json']['data']['enabled'] ?? null);
        self::assertSame(0, $res['json']['data']['allow_mixed_cart'] ?? null);
        // Anything else -> 422.
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/settings', ['enabled' => 'maybe'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('must be 0 or 1', (string) json_encode($res['json']));
    }

    public function testSeedSettingsInsertFailureIsSwallowed(): void
    {
        $this->enableFree();
        Database::connection()->exec('DELETE FROM ext_preorder_settings');
        // A BEFORE INSERT trigger that aborts every write: the concurrent-seed
        // race path. seedSettings must swallow it, not throw.
        Database::connection()->exec("CREATE TRIGGER preorder_settings_fail_test BEFORE INSERT ON ext_preorder_settings BEGIN SELECT RAISE(ABORT, 'settings insert blocked for test'); END;");
        try {
            $this->plugin()->seedSettings($this->scope());
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_settings_fail_test');
        }
        self::assertSame([], $this->rows('SELECT * FROM ext_preorder_settings'));
    }

    public function testGuestOrderUrlMintFailureReturnsEmpty(): void
    {
        $this->enableFree();
        $this->seedProduct('p-mint', 'v-mint', 20000, true);
        $this->createWindow('p-mint', 'v-mint', '2027-03-01');
        $placed = $this->placePreorder('v-mint', 1, 'mint-key-1');
        $order = $this->orderRow($placed['order_id']);
        self::assertNotNull($order);
        // The mint needs guest_order_access; without the table both attempts
        // throw inside recoverGuestAccess and the link degrades to ''.
        $this->dropTable('guest_order_access');
        $method = new \ReflectionMethod(PreorderSalesService::class, 'guestOrderUrl');
        $method->setAccessible(true);
        self::assertSame('', $method->invoke($this->plugin(), $order));
    }

    public function testAddToCartRejectsNonPreorderProduct(): void
    {
        $this->enableFree();
        $this->seedProduct('p-norm', 'v-norm', 20000, false);
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-norm', 'qty' => 1], $this->publicHeaders());
        self::assertSame(422, $added['status']);
        self::assertStringContainsString('not flagged for pre-order', (string) json_encode($added['json']));
    }

    public function testAddToCartBadCartTokenReturns401(): void
    {
        $this->enableFree();
        $this->seedProduct('p-tok', 'v-tok', 20000, true);
        $this->createWindow('p-tok', 'v-tok', '2027-03-01');
        $opened = $this->carts->open(null, 'VND');
        $cartId = (string) ($opened['id'] ?? '');
        self::assertNotSame('', $cartId);
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-tok', 'qty' => 1, 'cart_id' => $cartId, 'cart_token' => 'wrong-token'], $this->publicHeaders());
        self::assertSame(401, $added['status']);
        self::assertStringContainsString('not authorized', (string) json_encode($added['json']));
    }

    public function testAddToCartCartServiceUnavailableReturns422(): void
    {
        $this->enableFree();
        $this->seedProduct('p-csu', 'v-csu', 20000, true);
        $this->createWindow('p-csu', 'v-csu', '2027-03-01');
        // Break the container binding: make() returns a non-CartService, so
        // cartService() throws 'Cart service is unavailable'.
        Container::getInstance()->instance(CartService::class, new \stdClass());
        try {
            $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-csu', 'qty' => 1], $this->publicHeaders());
            self::assertSame(422, $added['status']);
            self::assertStringContainsString('Cart service is unavailable', (string) json_encode($added['json']));
        } finally {
            // Restore a clean container so later tests resolve real services.
            Container::setInstance(new Container());
            (new CommerceServiceProvider())->register();
        }
    }

    public function testMixedCartOffRejectsPreorderJoiningNormalCart(): void
    {
        $this->enableFree();
        $this->seedProduct('p-mix', 'v-mix', 20000, true);
        $this->seedProduct('p-mix-n', 'v-mix-n', 5000, false);
        $this->createWindow('p-mix', 'v-mix', '2027-03-01');
        $this->plugin()->saveSettings($this->scope(), ['allow_mixed_cart' => 0]);
        $opened = $this->carts->open(null, 'VND');
        $cartId = (string) ($opened['id'] ?? '');
        $cartToken = (string) ($opened['access_token'] ?? '');
        self::assertNotSame('', $cartId);
        self::assertNotSame('', $cartToken);
        $this->carts->addLine($cartId, 'v-mix-n', 1);
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-mix', 'qty' => 1, 'cart_id' => $cartId, 'cart_token' => $cartToken], $this->publicHeaders());
        self::assertSame(422, $added['status']);
        self::assertStringContainsString('mixing', (string) json_encode($added['json']));
        // The preorder line never landed; only the normal line remains.
        self::assertSame([], $this->rows('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', [$cartId]));
    }

    public function testSecondAddUpdatesIntentQty(): void
    {
        $this->enableFree();
        $this->seedProduct('p-merge', 'v-merge', 20000, true);
        $this->createWindow('p-merge', 'v-merge', '2027-03-01');
        $first = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-merge', 'qty' => 1], $this->publicHeaders());
        self::assertContains($first['status'], [200, 201]);
        $cartId = (string) ($first['json']['data']['cart_id'] ?? '');
        $cartToken = (string) ($first['json']['data']['access_token'] ?? '');
        self::assertNotSame('', $cartId);
        $second = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-merge', 'qty' => 1, 'cart_id' => $cartId, 'cart_token' => $cartToken], $this->publicHeaders());
        self::assertContains($second['status'], [200, 201]);
        self::assertSame(2, $second['json']['data']['qty'] ?? null);
        // The second add merges into the existing line and UPDATES the intent.
        $intent = $this->firstRow('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', [$cartId]);
        self::assertNotNull($intent);
        self::assertSame(2, (int) ($intent['qty'] ?? 0));
        $lines = $this->rows('SELECT * FROM cart_lines WHERE cart_id = ? AND variant_id = ?', [$cartId, 'v-merge']);
        self::assertCount(1, $lines);
        self::assertSame(2, (int) ($lines[0]['qty'] ?? 0));
    }

    public function testFailedAddCleanupFailureIsLoggedNotThrown(): void
    {
        $this->enableFree();
        $this->seedProduct('p-clean', 'v-clean', 20000, true);
        $this->createWindow('p-clean', 'v-clean', '2027-03-01');
        // Drop cart_lines so the empty-cart cleanup cannot read them: the
        // add fails on qty > 99, the cleanup throws, and the original 422
        // is still the response (the cleanup failure is only logged).
        $this->dropTable('cart_lines');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-clean', 'qty' => 100], $this->publicHeaders());
        self::assertSame(422, $added['status']);
        // The cart the failed add opened is still there: cleanup never ran.
        self::assertCount(1, $this->rows('SELECT id FROM carts'));
    }

    public function testUnresolvableOrderCustomerBecomesNull(): void
    {
        $this->enableFree();
        $this->seedProduct('p-ghost', 'v-ghost', 20000, true);
        $this->createWindow('p-ghost', 'v-ghost', '2027-03-01');
        $this->seedPlacedOrder('ord-ghost-1', 'line-ghost-1', 'cart-ghost-1', 'v-ghost', 'ghost-123', null, 'HD26-GHOST-1');
        $this->plugin()->onOrderPlaced(['order_id' => 'ord-ghost-1', 'cart_id' => 'cart-ghost-1']);
        // The row is still created (admin side works); the unresolvable
        // member stamp becomes null instead of breaking the listener.
        $queue = $this->queueRowForOrder('ord-ghost-1');
        self::assertNotNull($queue);
        self::assertNull($queue['customer_id']);
        self::assertSame([], $this->rows('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', ['cart-ghost-1']));
        self::assertSame([], $this->sent, 'No buyer identity, so no confirmed mail');
    }

    public function testIsLifecycleEnabledReturnsTrueWhenExtensionTableMissing(): void
    {
        $this->enableFree();
        $this->dropTable('extensions');
        // Extension::find caches in the identity map; clear it so the
        // lookup really hits the (missing) table and throws.
        \Siro\Core\Model::clearIdentityMap();
        self::assertTrue(PreorderSalesService::isLifecycleEnabled());
    }

    public function testBeforePlaceRejectsWhenSettingsDisabled(): void
    {
        $this->enableFree();
        $this->seedProduct('p-bp1', 'v-bp1', 20000, true);
        $this->createWindow('p-bp1', 'v-bp1', '2027-03-01');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-bp1', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->plugin()->saveSettings($this->scope(), ['enabled' => 0]);
        $decision = $this->plugin()->beforePlace(['cart_id' => $cartId]);
        self::assertInstanceOf(HookDecision::class, $decision);
        self::assertSame('reject', $decision->type);
        self::assertStringContainsString('disabled', (string) $decision->reason);
    }

    public function testBeforePlaceRejectsWhenWindowWithdrawn(): void
    {
        $this->enableFree();
        $this->seedProduct('p-bp2', 'v-bp2', 20000, true);
        $window = $this->createWindow('p-bp2', 'v-bp2', '2027-03-01');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-bp2', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        Database::table('ext_preorder_windows')->where('id', (string) ($window['id'] ?? ''))->delete();
        PreorderSalesService::clearWindowCache();
        $decision = $this->plugin()->beforePlace(['cart_id' => $cartId]);
        self::assertSame('reject', $decision->type);
        self::assertStringContainsString('withdrawn', (string) $decision->reason);
    }

    public function testBeforePlaceRejectsMixedCart(): void
    {
        $this->enableFree();
        $this->seedProduct('p-bp3', 'v-bp3', 20000, true);
        $this->seedProduct('p-bp3-n', 'v-bp3-n', 5000, false);
        $this->createWindow('p-bp3', 'v-bp3', '2027-03-01');
        $this->plugin()->saveSettings($this->scope(), ['allow_mixed_cart' => 0]);
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-bp3', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->carts->addLine($cartId, 'v-bp3-n', 1);
        $decision = $this->plugin()->beforePlace(['cart_id' => $cartId]);
        self::assertSame('reject', $decision->type);
        self::assertStringContainsString('mixing', (string) $decision->reason);
    }

    public function testBeforePlaceCatchRejectsFailClosed(): void
    {
        $this->enableFree();
        $this->seedProduct('p-bp4', 'v-bp4', 20000, true);
        $this->createWindow('p-bp4', 'v-bp4', '2027-03-01');
        $added = $this->call('POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-bp4', 'qty' => 1], $this->publicHeaders());
        $cartId = (string) ($added['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        // The cart-line read throws (table gone): validation must fail
        // closed with a reject, never let the place through.
        $this->dropTable('cart_lines');
        $decision = $this->plugin()->beforePlace(['cart_id' => $cartId]);
        self::assertSame('reject', $decision->type);
        self::assertStringContainsString('unavailable', (string) $decision->reason);
    }

    public function testOnOrderPlacedListenerFailureDoesNotThrow(): void
    {
        $this->enableFree();
        $this->seedProduct('p-lf', 'v-lf', 20000, true);
        $this->createWindow('p-lf', 'v-lf', '2027-03-01');
        $this->seedPlacedOrder('ord-lf-1', 'line-lf-1', 'cart-lf-1', 'v-lf', null, 'buyer@example.com', 'HD26-LF-1');
        // A BEFORE DELETE trigger that aborts the intent cleanup: the
        // listener must swallow it (core flow never breaks) after the
        // queue row was already written.
        Database::connection()->exec("CREATE TRIGGER preorder_intent_delete_fail_test BEFORE DELETE ON ext_preorder_cart_intents BEGIN SELECT RAISE(ABORT, 'intent delete blocked for test'); END;");
        try {
            $this->plugin()->onOrderPlaced(['order_id' => 'ord-lf-1', 'cart_id' => 'cart-lf-1']);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_intent_delete_fail_test');
        }
        self::assertNotNull($this->queueRowForOrder('ord-lf-1'));
        self::assertNotSame([], $this->rows('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', ['cart-lf-1']));
    }

    public function testQueueInsertRaceIsCaughtAndSkipped(): void
    {
        $this->enableFree();
        $this->seedProduct('p-race', 'v-race', 20000, true);
        $this->createWindow('p-race', 'v-race', '2027-03-01');
        $this->seedPlacedOrder('ord-race-1', 'line-race-1', 'cart-race-1', 'v-race', null, 'buyer@example.com', 'HD26-RACE-1');
        // Another writer already claimed this (order, line): the unique key
        // fires, the insert is caught, and the intent is left for the
        // healing scan instead of duplicating the queue row.
        $now = date('Y-m-d H:i:s');
        Database::table('ext_preorder_queue')->insert([
            'id' => Ids::new(), 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => 'ord-race-1', 'order_line_id' => 'line-race-1', 'product_id' => 'p-race',
            'variant_id' => 'v-race', 'customer_id' => null, 'guest_email' => 'buyer@example.com',
            'qty' => 1, 'qty_allocated' => 0, 'queue_seq' => 1,
            'expected_date_at_order' => '2027-03-01', 'expected_date_current' => '2027-03-01',
            'state' => 'queued', 'allocated_at' => null, 'fulfilled_at' => null,
            'cancelled_at' => null, 'cancel_reason' => null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->plugin()->onOrderPlaced(['order_id' => 'ord-race-1', 'cart_id' => 'cart-race-1']);
        self::assertCount(1, $this->queueRowsForOrder('ord-race-1'));
        self::assertNotSame([], $this->rows('SELECT * FROM ext_preorder_cart_intents WHERE cart_id = ?', ['cart-race-1']));
    }

    public function testOnOrderDeliveredFailureIsSwallowed(): void
    {
        $this->enableFree();
        $this->seedProduct('p-del2', 'v-del2', 20000, true);
        $this->createWindow('p-del2', 'v-del2', '2027-03-01');
        $placed = $this->placePreorder('v-del2', 1, 'del2-key-1');
        self::assertSame('queued', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
        // A BEFORE UPDATE trigger that aborts the fulfilment write: the
        // delivered listener must swallow it and the row stays queued.
        Database::connection()->exec("CREATE TRIGGER preorder_queue_update_fail_test BEFORE UPDATE ON ext_preorder_queue BEGIN SELECT RAISE(ABORT, 'queue update blocked for test'); END;");
        try {
            $this->plugin()->onOrderDelivered(['order_id' => $placed['order_id']]);
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_queue_update_fail_test');
        }
        self::assertSame('queued', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
    }

    public function testDateHistoryTableListsChangedDates(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-hist', 'v-hist', 20000, true);
        $window = $this->createWindow('p-hist', 'v-hist', '2027-03-01');
        $placed = $this->placePreorder('v-hist', 1, 'hist-key-1');
        self::assertNotNull($this->queueRowForOrder($placed['order_id']));
        $changed = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => '2027-04-01'], $this->headers($admin['access']));
        self::assertSame(200, $changed['status'], (string) json_encode($changed['json']));
        $history = $this->call('GET', '/api/ext/siro/preorder-sales/admin/date-history', [], $this->headers($admin['access']));
        self::assertSame(200, $history['status']);
        $rows = $history['json']['data']['table']['rows'] ?? [];
        self::assertCount(1, $rows);
        self::assertSame('2027-03-01', $rows[0]['old_date'] ?? null);
        self::assertSame('2027-04-01', $rows[0]['new_date'] ?? null);
        self::assertSame('v-hist', $rows[0]['variant_id'] ?? null);
    }

    public function testAllocationLogTableListsManualActions(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-log', 'v-log', 20000, true);
        $this->createWindow('p-log', 'v-log', '2027-03-01');
        $placed = $this->placePreorder('v-log', 1, 'log-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $this->plugin()->manualAllocate($this->scope(), (string) $queue['id'], 'merchant@test.local', 'test allocate');
        $log = $this->call('GET', '/api/ext/siro/preorder-sales/admin/allocation-log', [], $this->headers($admin['access']));
        self::assertSame(200, $log['status']);
        $rows = $log['json']['data']['table']['rows'] ?? [];
        self::assertCount(1, $rows);
        self::assertSame('manual', $rows[0]['action'] ?? null);
        self::assertSame((string) $queue['id'], $rows[0]['queue_id'] ?? null);
        self::assertSame('merchant@test.local', $rows[0]['actor'] ?? null);
        self::assertSame('test allocate', $rows[0]['reason'] ?? null);
    }

    public function testCreateWindowRejectsVariantOfAnotherProduct(): void
    {
        $this->enableFree();
        $this->seedProduct('p-wa', 'v-wa', 20000, true);
        $this->seedProduct('p-wb', 'v-wb', 20000, true);
        try {
            $this->plugin()->createWindow($this->scope(), ['product_id' => 'p-wa', 'variant_id' => 'v-wb', 'expected_date' => '2027-03-01'], 'test-merchant');
            self::fail('Expected createWindow to reject a variant of another product');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('does not belong', $exception->getMessage());
        }
    }

    public function testUpdateWindowRejectsStatusEdit(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-uw1', 'v-uw1', 20000, true);
        $window = $this->createWindow('p-uw1', 'v-uw1', '2027-03-01');
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'], ['status' => 'closed'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('own action', (string) json_encode($res['json']));
    }

    public function testUpdateWindowEditsNoteAndMaxQty(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-uw2', 'v-uw2', 20000, true);
        $window = $this->createWindow('p-uw2', 'v-uw2', '2027-03-01');
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'], ['expected_note' => 'Ships in spring', 'max_qty' => 5], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        self::assertSame('Ships in spring', $res['json']['data']['expected_note'] ?? null);
        self::assertSame(5, $res['json']['data']['max_qty'] ?? null);
        // The date still goes through the change-date flow only.
        self::assertSame('2027-03-01', $res['json']['data']['expected_date'] ?? null);
    }

    public function testReopenWindowViaHttp(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-re', 'v-re', 20000, true);
        $window = $this->createWindow('p-re', 'v-re', '2027-03-01');
        $closed = $this->plugin()->closeWindow($this->scope(), (string) $window['id'], 'merchant@test.local');
        self::assertSame('closed', $closed['status'] ?? null);
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/reopen', [], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        self::assertSame('open', $res['json']['data']['status'] ?? null);
    }

    public function testManualAllocateRejectsNonQueuedRow(): void
    {
        $this->enableFree();
        $this->seedProduct('p-ma', 'v-ma', 20000, true);
        $this->createWindow('p-ma', 'v-ma', '2027-03-01');
        $placed = $this->placePreorder('v-ma', 1, 'ma-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $this->plugin()->manualAllocate($this->scope(), (string) $queue['id'], 'merchant@test.local', 'first allocate');
        try {
            $this->plugin()->manualAllocate($this->scope(), (string) $queue['id'], 'merchant@test.local', 'second allocate');
            self::fail('Expected manualAllocate to reject an already-allocated row');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Only queued', $exception->getMessage());
        }
    }

    public function testCancelQueueRowRejectsNonCancellableRow(): void
    {
        $this->enableFree();
        $this->seedProduct('p-cx', 'v-cx', 20000, true);
        $this->createWindow('p-cx', 'v-cx', '2027-03-01');
        $placed = $this->placePreorder('v-cx', 1, 'cx-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $this->plugin()->cancelQueueRow($this->scope(), (string) $queue['id'], 'merchant@test.local', 'first cancel');
        try {
            $this->plugin()->cancelQueueRow($this->scope(), (string) $queue['id'], 'merchant@test.local', 'second cancel');
            self::fail('Expected cancelQueueRow to reject an already-cancelled row');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Only queued or allocated', $exception->getMessage());
        }
    }

    public function testBuyerEmailFallsBackToOrderMemberStamp(): void
    {
        $this->enableFree();
        $this->seedProduct('p-fb', 'v-fb', 20000, true);
        $this->createWindow('p-fb', 'v-fb', '2027-03-01');
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        // Auth registration creates no customer profile; without one the
        // member stamp is unresolvable and no mail is ever sent. Provision
        // the profile for the member email so the order stamp resolves.
        Database::table('customers')->insert([
            'id' => Ids::new(), 'email' => $member['email'], 'name' => 'preorder',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $placed = $this->placeMemberPreorder('v-fb', 1, 'fb-key-1', $userId);
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        self::assertNotNull($queue['customer_id'], 'The member stamp must resolve to a profile id at place time');
        self::assertSame(1, count($this->sent), 'The confirmed mail went to the member email');
        // Break the queue row's member link: the order stamp is the only
        // identity left, so the allocated mail must still reach the member.
        Database::table('ext_preorder_queue')->where('id', (string) $queue['id'])->update(['customer_id' => 'ghost-123']);
        $sentBefore = count($this->sent);
        $this->plugin()->manualAllocate($this->scope(), (string) $queue['id'], 'merchant@test.local', 'test allocate');
        self::assertSame('allocated', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
        self::assertCount($sentBefore + 1, $this->sent);
        self::assertSame($member['email'], $this->sent[count($this->sent) - 1]['to'] ?? null);
    }

    public function testBuyerEmailNullSendsNoMail(): void
    {
        $this->enableFree();
        $this->seedProduct('p-noid', 'v-noid', 20000, true);
        $this->createWindow('p-noid', 'v-noid', '2027-03-01');
        $this->seedPlacedOrder('ord-noid-1', 'line-noid-1', 'cart-noid-1', 'v-noid', null, null, 'HD26-NOID-1');
        $this->plugin()->onOrderPlaced(['order_id' => 'ord-noid-1', 'cart_id' => 'cart-noid-1']);
        $queue = $this->queueRowForOrder('ord-noid-1');
        self::assertNotNull($queue);
        self::assertSame([], $this->sent, 'No identity anywhere, so no confirmed mail');
        $this->plugin()->manualAllocate($this->scope(), (string) $queue['id'], 'merchant@test.local', 'test allocate');
        self::assertSame('allocated', $this->queueRowForOrder('ord-noid-1')['state'] ?? null);
        self::assertSame([], $this->sent, 'Still no mail: buyerEmail is null');
    }

    public function testCreateWindowRejectsBadDate(): void
    {
        $this->enableFree();
        $this->seedProduct('p-bd', 'v-bd', 20000, true);
        try {
            $this->plugin()->createWindow($this->scope(), ['product_id' => 'p-bd', 'variant_id' => 'v-bd', 'expected_date' => 'not-a-date'], 'test-merchant');
            self::fail('Expected createWindow to reject a malformed expected_date');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('YYYY-MM-DD', $exception->getMessage());
        }
    }

    public function testProductSavedHookClearsWindowCache(): void
    {
        $this->enableFree();
        $result = HookBus::shared()->dispatch(HookName::CatalogProductSaved, ['product_id' => 'p-hook']);
        self::assertContains('preorder-sales.catalog-product-saved:continue', $result['decisions'] ?? []);
    }

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        $config = (new PreorderSalesExtension())->config();
        self::assertIsArray($config);
        self::assertSame(true, $config['allow_mixed_cart'] ?? null);
        self::assertSame(true, $config['notify_on_date_change'] ?? null);
    }

    public function testQueueMigrationDownRefusesOpenPreorders(): void
    {
        $this->enableFree();
        $this->seedProduct('p-mig', 'v-mig', 20000, true);
        $this->createWindow('p-mig', 'v-mig', '2027-03-01');
        $placed = $this->placePreorder('v-mig', 1, 'mig-key-1');
        self::assertNotNull($this->queueRowForOrder($placed['order_id']));
        $migration = require $this->basePath() . '/app/Extensions/Siro/PreorderSales/migrations/20261127000073_create_ext_preorder_queue.php';
        try {
            $migration->down();
            self::fail('Expected down() to refuse while preorders are still open');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('still open', $exception->getMessage());
        }
        self::assertTrue($this->tableExists('ext_preorder_queue'));
        // Cancel the open row, then down() drops the table.
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $this->plugin()->cancelQueueRow($this->scope(), (string) $queue['id'], 'merchant@test.local', 'test cancel');
        $migration->down();
        self::assertFalse($this->tableExists('ext_preorder_queue'));
    }

    // ------------------------------------------------------------ controller

    public function testScopeMissingReturns400ForAllScopeGuardedEndpoints(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $noScopeAdmin = $this->noScopeHeaders($admin['access']);
        $noScopePublic = $this->noScopeHeaders();
        // [method, path, body, headers] — every scope-guarded endpoint must
        // answer 400 before the service is touched.
        $cases = [
            ['GET', '/api/ext/siro/preorder-sales/windows?product_id=p-x', [], $noScopePublic],
            ['POST', '/api/ext/siro/preorder-sales/cart', ['variant_id' => 'v-x', 'qty' => 1], $noScopePublic],
            ['GET', '/api/ext/siro/preorder-sales/admin/overview', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/preorder-sales/admin/queue', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/preorder-sales/admin/windows', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/preorder-sales/admin/date-history', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/preorder-sales/admin/allocation-log', [], $noScopeAdmin],
            ['GET', '/api/ext/siro/preorder-sales/admin/settings', [], $noScopeAdmin],
            ['PUT', '/api/ext/siro/preorder-sales/admin/settings', ['enabled' => 1], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/windows', ['product_id' => 'p-x', 'variant_id' => 'v-x'], $noScopeAdmin],
            ['PUT', '/api/ext/siro/preorder-sales/admin/windows/w-x', ['expected_note' => 'x'], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/windows/w-x/change-date-preview', ['expected_date' => '2027-04-01'], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/windows/w-x/change-date', ['expected_date' => '2027-04-01'], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/windows/w-x/close', [], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/queue/q-x/allocate', ['reason' => 'x'], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/queue/q-x/cancel', ['reason' => 'x'], $noScopeAdmin],
            ['POST', '/api/ext/siro/preorder-sales/admin/run-allocation', [], $noScopeAdmin],
        ];
        foreach ($cases as [$method, $path, $body, $headers]) {
            $res = $this->call($method, $path, $body, $headers);
            self::assertSame(400, $res['status'], $method . ' ' . $path . ' should be 400 without scope headers: ' . (string) json_encode($res['json']));
        }
    }

    public function testCartBadTokenReturns401(): void
    {
        $this->enableFree();
        $opened = $this->carts->open(null, 'VND');
        $cartId = (string) ($opened['id'] ?? '');
        self::assertNotSame('', $cartId);
        $res = $this->call('GET', '/api/ext/siro/preorder-sales/cart/' . $cartId . '?token=wrong-token', [], []);
        self::assertSame(401, $res['status']);
    }

    public function testUpdateSettingsSavesAndReturnsSettings(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/settings', ['enabled' => 1, 'allow_mixed_cart' => 0], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        self::assertSame(1, $res['json']['data']['enabled'] ?? null);
        self::assertSame(0, $res['json']['data']['allow_mixed_cart'] ?? null);
        self::assertSame(1, $res['json']['data']['notify_on_date_change'] ?? null);
    }

    public function testCreateWindowViaHttp(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-cw', 'v-cw', 20000, true);
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows', ['product_id' => 'p-cw', 'variant_id' => 'v-cw', 'expected_date' => '2027-03-01'], $this->headers($admin['access']));
        self::assertContains($res['status'], [200, 201], (string) json_encode($res['json']));
        self::assertSame('v-cw', $res['json']['data']['variant_id'] ?? null);
        self::assertSame('open', $res['json']['data']['status'] ?? null);
    }

    public function testCreateWindowFailsWhenWindowsTableMissing(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-cw2', 'v-cw2', 20000, true);
        $this->dropTable('ext_preorder_windows');
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows', ['product_id' => 'p-cw2', 'variant_id' => 'v-cw2', 'expected_date' => '2027-03-01'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('could not be created', (string) json_encode($res['json']));
    }

    public function testUpdateWindowFailsWhenWindowsTableMissing(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-uw3', 'v-uw3', 20000, true);
        $window = $this->createWindow('p-uw3', 'v-uw3', '2027-03-01');
        $this->dropTable('ext_preorder_windows');
        $res = $this->call('PUT', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'], ['expected_note' => 'x'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('could not be updated', (string) json_encode($res['json']));
    }

    public function testChangeDatePreviewUnknownWindowReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/unknown-window/change-date-preview', ['expected_date' => '2027-04-01'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('not found', (string) json_encode($res['json']));
    }

    public function testChangeDateUnknownWindowReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/unknown-window/change-date', ['expected_date' => '2027-04-01'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('not found', (string) json_encode($res['json']));
    }

    public function testChangeDateFailsWhenHistoryTableMissing(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-cd', 'v-cd', 20000, true);
        $window = $this->createWindow('p-cd', 'v-cd', '2027-03-01');
        $this->dropTable('ext_preorder_date_history');
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/' . $window['id'] . '/change-date', ['expected_date' => '2027-04-01'], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('could not be changed', (string) json_encode($res['json']));
        // The transaction rolled back: the window still has the old date.
        self::assertSame('2027-03-01', $this->firstRow('SELECT * FROM ext_preorder_windows WHERE id = ?', [(string) $window['id']])['expected_date'] ?? null);
    }

    public function testSetWindowStatusUnknownWindowReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/windows/unknown-window/reopen', [], $this->headers($admin['access']));
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('not found', (string) json_encode($res['json']));
    }

    public function testAllocateViaHttp(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-al', 'v-al', 20000, true);
        $this->createWindow('p-al', 'v-al', '2027-03-01');
        $placed = $this->placePreorder('v-al', 1, 'al-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/allocate', ['reason' => 'stock arrived'], $this->headers($admin['access']));
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        self::assertSame('allocated', $res['json']['data']['state'] ?? null);
    }

    public function testAllocateEmptyIdReturns422Direct(): void
    {
        $this->enableFree();
        // No route id at all: the router always supplies one, so call the
        // controller directly with no params.
        $res = $this->callController(function () {
            $request = new Request('POST', '/api/ext/siro/preorder-sales/admin/queue//allocate', [], $this->publicHeaders(), ['reason' => 'x'], '127.0.0.1');
            return (new PreorderSalesController())->allocate($request);
        });
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('Queue id is required', (string) json_encode($res['json']));
    }

    public function testAllocateNonQueuedReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-al2', 'v-al2', 20000, true);
        $this->createWindow('p-al2', 'v-al2', '2027-03-01');
        $placed = $this->placePreorder('v-al2', 1, 'al2-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $first = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/allocate', ['reason' => 'first'], $this->headers($admin['access']));
        self::assertSame(200, $first['status']);
        $second = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/allocate', ['reason' => 'second'], $this->headers($admin['access']));
        self::assertSame(422, $second['status']);
        self::assertStringContainsString('Only queued', (string) json_encode($second['json']));
    }

    public function testAllocateLogFailureReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-al3', 'v-al3', 20000, true);
        $this->createWindow('p-al3', 'v-al3', '2027-03-01');
        $placed = $this->placePreorder('v-al3', 1, 'al3-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        Database::connection()->exec("CREATE TRIGGER preorder_log_fail_cov_test BEFORE INSERT ON ext_preorder_allocation_log BEGIN SELECT RAISE(ABORT, 'log insert blocked for test'); END;");
        try {
            $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/allocate', ['reason' => 'x'], $this->headers($admin['access']));
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_log_fail_cov_test');
        }
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('could not be allocated', (string) json_encode($res['json']));
        self::assertSame('queued', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
    }

    public function testCancelNonCancellableReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-cx2', 'v-cx2', 20000, true);
        $this->createWindow('p-cx2', 'v-cx2', '2027-03-01');
        $placed = $this->placePreorder('v-cx2', 1, 'cx2-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $first = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/cancel', ['reason' => 'first'], $this->headers($admin['access']));
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        $second = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/cancel', ['reason' => 'second'], $this->headers($admin['access']));
        self::assertSame(422, $second['status']);
        self::assertStringContainsString('Only queued or allocated', (string) json_encode($second['json']));
    }

    public function testCancelLogFailureReturns422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedProduct('p-cx3', 'v-cx3', 20000, true);
        $this->createWindow('p-cx3', 'v-cx3', '2027-03-01');
        $placed = $this->placePreorder('v-cx3', 1, 'cx3-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        Database::connection()->exec("CREATE TRIGGER preorder_log_fail_cov_test2 BEFORE INSERT ON ext_preorder_allocation_log BEGIN SELECT RAISE(ABORT, 'log insert blocked for test'); END;");
        try {
            $res = $this->call('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queue['id'] . '/cancel', ['reason' => 'x'], $this->headers($admin['access']));
        } finally {
            Database::connection()->exec('DROP TRIGGER IF EXISTS preorder_log_fail_cov_test2');
        }
        self::assertSame(422, $res['status']);
        self::assertStringContainsString('could not be cancelled', (string) json_encode($res['json']));
        self::assertSame('queued', $this->queueRowForOrder($placed['order_id'])['state'] ?? null);
    }

    public function testAllocateActorDefaultsToAdminWithoutUser(): void
    {
        $this->enableFree();
        $this->seedProduct('p-act', 'v-act', 20000, true);
        $this->createWindow('p-act', 'v-act', '2027-03-01');
        $placed = $this->placePreorder('v-act', 1, 'act-key-1');
        $queue = $this->queueRowForOrder($placed['order_id']);
        self::assertNotNull($queue);
        $queueId = (string) $queue['id'];
        // Direct controller call with no signed-in user: actor() falls back
        // to 'admin' and the log row records it.
        $res = $this->callController(function () use ($queueId) {
            $request = new Request('POST', '/api/ext/siro/preorder-sales/admin/queue/' . $queueId . '/allocate', [], $this->publicHeaders(), ['reason' => 'test allocate'], '127.0.0.1');
            $request->setParams(['id' => $queueId]);
            return (new PreorderSalesController())->allocate($request);
        });
        self::assertSame(200, $res['status'], (string) json_encode($res['json']));
        $log = $this->firstRow('SELECT * FROM ext_preorder_allocation_log WHERE queue_id = ?', [$queueId]);
        self::assertNotNull($log);
        self::assertSame('admin', $log['actor'] ?? null);
    }

    public function testMyPreordersReturns404WhenCustomerLookupFails(): void
    {
        $this->enableFree();
        $member = $this->token('viewer');
        // The customer lookup reads the customers table: with it gone the
        // controller must answer 404, not 500.
        $this->dropTable('customers');
        $res = $this->call('GET', '/api/ext/siro/preorder-sales/my-preorders', [], $this->headers($member['access']));
        self::assertSame(404, $res['status']);
    }
}
