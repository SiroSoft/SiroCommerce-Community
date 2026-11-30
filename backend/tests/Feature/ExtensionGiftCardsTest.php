<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\GiftCards\Extension as GiftCardsExtension;
use App\Extensions\Siro\GiftCards\GiftCardsService;
use App\Models\Extension;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Payment\Application\PaymentCommandService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Promotion\Application\GiftCreditService;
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
 * Batch 3 C3 — Gift Card Purchase free package (siro/gift-cards).
 * SPEC-gift-cards §10.1 Free lane tests.
 */
final class ExtensionGiftCardsTest extends TestCase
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
        class_exists(GiftCardsExtension::class);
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
        $email = 'gift-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'gift', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => $idempotencyKey ?? ('gift-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => $idempotencyKey ?? ('gift-' . bin2hex(random_bytes(6))),
        ];
    }

    private function enableFree(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new GiftCardsExtension())->manifest()));
        $service->enable(GiftCardsExtension::id());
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

    private function plugin(): GiftCardsService
    {
        return new GiftCardsService();
    }

    private function seedGiftProduct(string $productId, string $variantId, int $priceMinor, string $type = 'virtual'): void
    {
        if (Product::find($productId) === null) {
            Product::create([
                'id' => $productId, 'name' => 'Gift ' . $productId, 'slug' => 'gift-' . $productId,
                'type' => $type, 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web',
                'locale' => 'en', 'currency' => 'VND',
            ]);
        }
        (new CartRepository())->createVariant(['id' => $variantId, 'product_id' => $productId, 'sku' => 'GC-' . $variantId, 'price_minor' => $priceMinor]);
        // Virtual gift variants still flow through the core inventory
        // reservation at place time (preorder precedent) — stock the
        // test variant generously; the product code never touches stock.
        (new InventoryRepository())->setOnHand($variantId, 100, 'test');
    }

    /** @param list<string> $productIds */
    private function allowlist(array $productIds): void
    {
        $this->plugin()->saveSettings($this->scope(), ['product_ids' => $productIds]);
    }

    /**
     * Full PDP flow through the real endpoints: intent POST (public)
     * then the variant into the cart via CartService, quote, place.
     * @return array{order_id: string, line_id: string, cart_id: string, number: string, guest_token: string, payment_id: string, grand_total: int}
     */
    private function placeGiftCard(string $variantId, int $qty, string $key, string $email = 'buyer@example.com', string $recipientEmail = 'friend@example.com', string $message = 'Happy birthday!', ?string $customerId = null): array
    {
        $intent = $this->call('POST', '/api/ext/siro/gift-cards/intents', [
            'variant_id' => $variantId, 'recipient_email' => $recipientEmail, 'message' => $message,
        ], $this->publicHeaders());
        self::assertContains($intent['status'], [200, 201], (string) json_encode($intent['json']));
        $cartId = (string) ($intent['json']['data']['cart_id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->carts->addLine($cartId, $variantId, $qty);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, $key, $email, null, ['store_id' => 'default', 'channel_id' => 'web'], null, $customerId);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        $lines = (new OrderRepository())->lines($orderId);
        self::assertNotSame([], $lines);
        $payments = (new OrderRepository())->payments($orderId);
        self::assertNotSame([], $payments);
        return [
            'order_id' => $orderId, 'line_id' => (string) ($lines[0]['id'] ?? ''),
            'cart_id' => $cartId, 'number' => (string) ($placed['number'] ?? ''),
            'guest_token' => (string) ($placed['guest_access_token'] ?? ''),
            'payment_id' => (string) ($payments[0]['id'] ?? ''),
            'grand_total' => (int) ($placed['grand_total_minor'] ?? 0),
        ];
    }

    /** Place a gift-card line WITHOUT an intent (core Add to Cart path). */
    private function placeGiftCardNoIntent(string $variantId, int $qty, string $key, string $email = 'buyer@example.com'): array
    {
        $cart = $this->carts->open(null, 'VND');
        $cartId = (string) ($cart['id'] ?? '');
        self::assertNotSame('', $cartId);
        $this->carts->addLine($cartId, $variantId, $qty);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, $key, $email, null, ['store_id' => 'default', 'channel_id' => 'web']);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        $lines = (new OrderRepository())->lines($orderId);
        $payments = (new OrderRepository())->payments($orderId);
        return [
            'order_id' => $orderId, 'line_id' => (string) ($lines[0]['id'] ?? ''),
            'cart_id' => $cartId, 'number' => (string) ($placed['number'] ?? ''),
            'guest_token' => (string) ($placed['guest_access_token'] ?? ''),
            'payment_id' => (string) ($payments[0]['id'] ?? ''),
            'grand_total' => (int) ($placed['grand_total_minor'] ?? 0),
        ];
    }

    private function capture(string $orderId, string $paymentId, int $amountMinor, string $key): void
    {
        /** @var PaymentCommandService $payments */
        $payments = Container::getInstance()->make(PaymentCommandService::class);
        $captured = $payments->execute($paymentId, 'capture', $amountMinor, 'VND', $key, ['order_id' => $orderId]);
        self::assertSame('captured', $captured['state'] ?? null, (string) json_encode($captured));
    }

    private function orderAdmin(): OrderAdminService
    {
        /** @var OrderAdminService $service */
        $service = Container::getInstance()->make(OrderAdminService::class);
        return $service;
    }

    private function markPaid(string $orderId): void
    {
        $this->orderAdmin()->transition($orderId, 'paid', 'test-admin', 'mark paid');
    }

    /** @param array<int, array<string, mixed>> $allocation */
    private function refund(string $orderId, int $amountMinor, string $key, array $allocation = []): void
    {
        $this->orderAdmin()->refund($orderId, $amountMinor, 'test-admin', 'test refund', $key, $allocation);
    }

    private function refundToCredit(string $orderId, string $key): void
    {
        $this->orderAdmin()->refundToCredit($orderId, 'test-admin', 'test refund to credit', $key);
    }

    /** @return list<array<string, mixed>> */
    private function giftRowsForOrder(string $orderId): array
    {
        return $this->rows('SELECT * FROM ext_gift_cards_orders WHERE order_id = ? ORDER BY unit_index ASC', [$orderId]);
    }

    /** @return array<string, mixed>|null */
    private function giftRowForOrder(string $orderId): ?array
    {
        $rows = $this->giftRowsForOrder($orderId);
        return $rows[0] ?? null;
    }

    /** @return list<array<string, mixed>> */
    private function deliveryRowsForOrder(string $orderId): array
    {
        return $this->rows(
            'SELECT d.* FROM ext_gift_cards_deliveries d JOIN ext_gift_cards_orders g ON g.id = d.gift_order_id WHERE g.order_id = ? ORDER BY d.created_at ASC',
            [$orderId]
        );
    }

    /** @return array<string, mixed>|null */
    private function creditRow(?string $creditId): ?array
    {
        if ($creditId === null || $creditId === '') return null;
        return $this->firstRow('SELECT * FROM gift_credits WHERE id = ?', [$creditId]);
    }

    /** @return string the customer-profile id for the member email */
    private function memberProfile(string $email, string $profileId): string
    {
        // Preorder precedent: my-account reads resolve through the
        // customers profile row (customerForEmail); a users row alone
        // 404s. The profile id differs from the auth user id on purpose
        // (the production split) — place() stamps the user id and the
        // service canonicalises it to this profile id.
        Database::table('customers')->insert([
            'id' => $profileId, 'email' => $email, 'name' => 'Buyer Test',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $profileId;
    }

    private function memberUserId(string $email): string
    {
        $rows = $this->rows('SELECT id FROM users WHERE email = ?', [$email]);
        self::assertNotSame([], $rows, 'The member user row must exist');
        $userId = (string) (int) ($rows[0]['id'] ?? 0);
        self::assertNotSame('', $userId, 'The member user id must not be empty');
        return $userId;
    }

    // ------------------------------------------------------------ manifest + lifecycle

    public function testManifestValidAndBadManifestRejected(): void
    {
        $manifest = ExtensionManifest::fromArray((new GiftCardsExtension())->manifest());
        self::assertSame('siro/gift-cards', $manifest->id);
        self::assertSame('1.0.0', $manifest->version);
        try {
            ExtensionManifest::fromArray(['id' => 'siro/gift-cards', 'version' => '1.0.0', 'requires' => ['core' => '^1.0', 'commerce' => '^0.3'], 'slots' => ['storefront' => ['no-such-slot']]]);
            self::fail('Unknown slot must be rejected');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function testMigrationsCreateFourScopedTables(): void
    {
        $this->enableFree();
        foreach (['ext_gift_cards_settings', 'ext_gift_cards_cart_intents', 'ext_gift_cards_orders', 'ext_gift_cards_deliveries'] as $table) {
            self::assertTrue($this->tableExists($table), $table . ' must exist');
        }
        $settings = $this->plugin()->settings($this->scope());
        self::assertSame(50000, $settings['min_amount_minor']);
        self::assertSame(5000000, $settings['max_amount_minor']);
        self::assertSame(12, $settings['default_expiry_months']);
    }

    public function testInstallEnableDisableUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableFree();
        self::assertSame('enabled', $this->state('siro/gift-cards'));
        $this->seedGiftProduct('p-keep-1', 'v-keep-1', 100000);
        $this->allowlist(['p-keep-1']);
        $placed = $this->placeGiftCard('v-keep-1', 1, 'keep-key-1');
        self::assertCount(1, $this->giftRowsForOrder($placed['order_id']));

        $service = $this->service();
        $service->disable('siro/gift-cards');
        self::assertSame('disabled', $this->state('siro/gift-cards'));
        self::assertCount(1, $this->giftRowsForOrder($placed['order_id']));

        $service->uninstall('siro/gift-cards', false);
        self::assertSame('disabled', $this->state('siro/gift-cards'));
        self::assertCount(1, $this->giftRowsForOrder($placed['order_id']));

        $service->install(ExtensionManifest::fromArray((new GiftCardsExtension())->manifest()));
        $service->enable('siro/gift-cards');
        self::assertSame('enabled', $this->state('siro/gift-cards'));
        self::assertCount(1, $this->giftRowsForOrder($placed['order_id']));
    }

    public function testUninstallRemoveDataDropsTablesKeepsCore(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-un-1', 'v-un-1', 100000);
        $this->allowlist(['p-un-1']);
        $placed = $this->placeGiftCard('v-un-1', 1, 'un-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'un-capture-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        self::assertSame('issued', $row['status'] ?? null);
        $creditId = (string) ($row['credit_id'] ?? '');

        $this->service()->uninstall('siro/gift-cards', true);
        self::assertNull($this->state('siro/gift-cards'));
        foreach (['ext_gift_cards_settings', 'ext_gift_cards_cart_intents', 'ext_gift_cards_orders', 'ext_gift_cards_deliveries'] as $table) {
            self::assertFalse($this->tableExists($table), $table . ' should be gone');
        }
        // Core is untouched: the issued code stays redeemable.
        self::assertTrue($this->tableExists('gift_credits'));
        $credit = $this->creditRow($creditId);
        self::assertNotNull($credit);
        self::assertSame('active', $credit['state'] ?? null);
    }

    public function testRoutesAuthMatrix(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $viewer = $this->token('viewer');

        $noAuth = $this->call('GET', '/api/ext/siro/gift-cards/admin/overview');
        self::assertSame(401, $noAuth['status'], (string) json_encode($noAuth['json']));

        $forbidden = $this->call('GET', '/api/ext/siro/gift-cards/admin/overview', [], $this->headers($viewer['access']));
        self::assertSame(403, $forbidden['status'], (string) json_encode($forbidden['json']));

        $ok = $this->call('GET', '/api/ext/siro/gift-cards/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertIsArray($ok['json']['data']['stats'] ?? null);

        $this->seedGiftProduct('p-auth-1', 'v-auth-1', 100000);
        $this->allowlist(['p-auth-1']);
        $status = $this->call('GET', '/api/ext/siro/gift-cards/product-status?product_id=p-auth-1', [], $this->publicHeaders());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertTrue($status['json']['data']['is_gift_card'] ?? false);
    }

    public function testIdempotencyKeyRequiredOnIntentPost(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-idem-1', 'v-idem-1', 100000);
        $this->allowlist(['p-idem-1']);
        $noKey = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-idem-1', 'recipient_email' => 'a@example.com'], [
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND',
        ]);
        self::assertSame(422, $noKey['status'], (string) json_encode($noKey['json']));
    }

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/GiftCards';
        $installer = new ExtensionPackageInstaller($this->basePath());
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-gift-cards-' . bin2hex(random_bytes(4)) . '.zip';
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

    // ------------------------------------------------------------ unit: validation + velocity

    public function testDenominationOutsideRangeRejected(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-range-1', 'v-range-cheap', 10000);
        $this->seedGiftProduct('p-range-1', 'v-range-ok', 100000);
        $this->seedGiftProduct('p-range-1', 'v-range-rich', 6000000);
        $this->allowlist(['p-range-1']);

        $cheap = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-range-cheap', 'recipient_email' => 'a@example.com'], $this->publicHeaders());
        self::assertSame(422, $cheap['status'], (string) json_encode($cheap['json']));
        $rich = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-range-rich', 'recipient_email' => 'a@example.com'], $this->publicHeaders());
        self::assertSame(422, $rich['status'], (string) json_encode($rich['json']));
        $ok = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-range-ok', 'recipient_email' => 'a@example.com'], $this->publicHeaders());
        self::assertContains($ok['status'], [200, 201], (string) json_encode($ok['json']));
    }

    public function testIntentUpsertUpdatesNeverDuplicates(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-up-1', 'v-up-1', 100000);
        $this->allowlist(['p-up-1']);
        $first = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-up-1', 'recipient_email' => 'first@example.com'], $this->publicHeaders());
        self::assertContains($first['status'], [200, 201]);
        $cartId = (string) ($first['json']['data']['cart_id'] ?? '');
        $token = (string) ($first['json']['data']['access_token'] ?? '');
        self::assertNotSame('', $cartId);
        $second = $this->call('POST', '/api/ext/siro/gift-cards/intents', [
            'variant_id' => 'v-up-1', 'recipient_email' => 'second@example.com', 'cart_id' => $cartId, 'cart_token' => $token,
        ], $this->publicHeaders());
        self::assertContains($second['status'], [200, 201]);
        $rows = $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ?', [$cartId]);
        self::assertCount(1, $rows);
        self::assertSame('second@example.com', $rows[0]['recipient_email'] ?? null);
    }

    public function testRecipientValidation(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-val-1', 'v-val-1', 100000);
        $this->allowlist(['p-val-1']);
        $bad = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-val-1', 'recipient_email' => 'not-an-email'], $this->publicHeaders());
        self::assertSame(422, $bad['status'], (string) json_encode($bad['json']));
        $long = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-val-1', 'recipient_email' => 'a@example.com', 'message' => str_repeat('x', 501)], $this->publicHeaders());
        self::assertSame(422, $long['status'], (string) json_encode($long['json']));
        $empty = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-val-1', 'recipient_email' => 'a@example.com', 'message' => ''], $this->publicHeaders());
        self::assertContains($empty['status'], [200, 201], (string) json_encode($empty['json']));
    }

    public function testNonAllowlistedAndNonVirtualProductsRejected(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-no-1', 'v-no-1', 100000);
        // Not allowlisted yet.
        $rejected = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-no-1', 'recipient_email' => 'a@example.com'], $this->publicHeaders());
        self::assertSame(422, $rejected['status'], (string) json_encode($rejected['json']));
        $this->seedGiftProduct('p-simple-1', 'v-simple-1', 100000, 'simple');
        // Settings-save itself rejects a non-virtual product.
        try {
            $this->allowlist(['p-simple-1']);
            self::fail('Allowlisting a non-virtual product must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('not a virtual product', $exception->getMessage());
        }
    }

    public function testSessionVelocityEleventhIntentIs429(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-vel-1', 'v-vel-1', 100000);
        $this->allowlist(['p-vel-1']);
        // 10 intents from the same IP (the test client is always
        // 127.0.0.1): each on a fresh cart so the (cart, variant) key
        // does not dedupe them.
        for ($i = 0; $i < 10; $i++) {
            $response = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-vel-1', 'recipient_email' => 'v' . $i . '@example.com'], $this->publicHeaders());
            self::assertContains($response['status'], [200, 201], 'intent ' . $i . ': ' . (string) json_encode($response['json']));
        }
        $eleventh = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-vel-1', 'recipient_email' => 'v10@example.com'], $this->publicHeaders());
        self::assertSame(429, $eleventh['status'], (string) json_encode($eleventh['json']));
        self::assertStringNotContainsString('gift-card limit', (string) json_encode($eleventh['json']));
    }

    public function testBuyerDailyVelocityBlocksSixthPurchase(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-day-1', 'v-day-1', 100000);
        $this->allowlist(['p-day-1']);
        // 5 purchases already recorded for this buyer today.
        for ($i = 0; $i < 5; $i++) {
            $placed = $this->placeGiftCard('v-day-1', 1, 'day-key-' . $i, 'daily@example.com', 'r' . $i . '@example.com');
            $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'day-cap-' . $i);
        }
        $sixth = $this->call('POST', '/api/ext/siro/gift-cards/intents', [
            'variant_id' => 'v-day-1', 'recipient_email' => 'r5@example.com', 'buyer_email' => 'daily@example.com',
        ], $this->publicHeaders());
        self::assertSame(429, $sixth['status'], (string) json_encode($sixth['json']));
    }

    public function testExpiryComputation(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-exp-1', 'v-exp-1', 100000);
        $this->allowlist(['p-exp-1']);
        $this->plugin()->saveSettings($this->scope(), ['default_expiry_months' => 1]);
        $placed = $this->placeGiftCard('v-exp-1', 1, 'exp-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'exp-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $expires = (string) ($row['expires_at'] ?? '');
        self::assertNotSame('', $expires);
        $months = (strtotime($expires) - time()) / (30 * 86400);
        self::assertGreaterThan(0.5, $months);
        self::assertLessThan(1.5, $months);

        $this->plugin()->saveSettings($this->scope(), ['default_expiry_months' => 0]);
        $placed2 = $this->placeGiftCard('v-exp-1', 1, 'exp-key-2');
        $this->capture($placed2['order_id'], $placed2['payment_id'], $placed2['grand_total'], 'exp-cap-2');
        $row2 = $this->giftRowForOrder($placed2['order_id']);
        self::assertNotNull($row2);
        self::assertNull($row2['expires_at']);
    }

    public function testCodeMaskingNeverLeaksFullCode(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-mask-1', 'v-mask-1', 100000);
        $this->allowlist(['p-mask-1']);
        $placed = $this->placeGiftCard('v-mask-1', 1, 'mask-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'mask-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $credit = $this->creditRow((string) ($row['credit_id'] ?? ''));
        self::assertNotNull($credit);
        $fullCode = (string) ($credit['code'] ?? '');
        self::assertNotSame('', $fullCode);
        self::assertSame('GC-••••-••' . substr($fullCode, -4), $row['code_masked'] ?? null);
        self::assertStringNotContainsString($fullCode, (string) json_encode($row));
        // Order-status read (guest token) never contains the code.
        $status = $this->call('GET', '/api/ext/siro/gift-cards/order-status?order_id=' . $placed['order_id'] . '&guest_token=' . $placed['guest_token'], [], $this->publicHeaders());
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertStringNotContainsString($fullCode, (string) json_encode($status['json']));
    }

    // ------------------------------------------------------------ issue flow

    public function testIssueOnPaymentCapturedRealCapture(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-issue-1', 'v-issue-1', 200000);
        $this->allowlist(['p-issue-1']);
        $placed = $this->placeGiftCard('v-issue-1', 2, 'issue-key-1', 'buyer@example.com', 'friend@example.com', 'Enjoy!');
        // Before capture: two pending rows, zero codes, zero mail.
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(2, $rows);
        foreach ($rows as $row) self::assertSame('pending_issue', $row['status']);
        self::assertSame([], $this->sent);

        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'issue-cap-1');
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('issued', $row['status']);
            $credit = $this->creditRow((string) ($row['credit_id'] ?? ''));
            self::assertNotNull($credit);
            self::assertSame('active', $credit['state'] ?? null);
            self::assertSame(200000, $credit['amount_minor'] ?? null);
            self::assertSame(200000, $credit['balance_minor'] ?? null);
            self::assertSame('VND', $credit['currency'] ?? null);
            self::assertNull($credit['owner_customer_id'] ?? null);
            $ledger = $this->firstRow('SELECT * FROM gift_credit_ledger WHERE idempotency_key = ?', [(string) ($row['idempotency_key'] ?? '')]);
            self::assertNotNull($ledger);
            self::assertSame('gift-issue:' . $placed['order_id'] . ':' . $placed['line_id'] . ':' . ($row['unit_index'] ?? ''), $row['idempotency_key'] ?? null);
        }
        // One delivery email per unit, with code + amount + message.
        self::assertCount(2, $this->sent);
        $body = (string) ($this->sent[0]['body'] ?? '');
        self::assertStringContainsString('friend@example.com', (string) ($this->sent[0]['to'] ?? ''));
        self::assertStringContainsString('Enjoy!', $body);
        self::assertStringContainsString('200,000', $body);
        self::assertStringContainsString('/checkout', $body);
        $deliveries = $this->deliveryRowsForOrder($placed['order_id']);
        self::assertCount(2, $deliveries);
        foreach ($deliveries as $delivery) self::assertSame('sent', $delivery['status']);
    }

    public function testDoubleEmitIssuesExactlyOnce(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-double-1', 'v-double-1', 100000);
        $this->allowlist(['p-double-1']);
        $placed = $this->placeGiftCard('v-double-1', 1, 'double-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'double-cap-1');
        // Second emit: the API capture, then the admin mark-paid re-emit.
        Event::emit('payment.captured', ['order_id' => $placed['order_id'], 'payment_id' => $placed['payment_id']]);
        $this->markPaid($placed['order_id']);
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(1, $rows);
        self::assertSame('issued', $rows[0]['status']);
        $credits = $this->rows('SELECT * FROM gift_credits WHERE type = ? AND amount_minor = ?', ['gift', 100000]);
        self::assertCount(1, $credits);
        $ledger = $this->rows('SELECT * FROM gift_credit_ledger WHERE idempotency_key = ?', [(string) ($rows[0]['idempotency_key'] ?? '')]);
        self::assertCount(1, $ledger);
        self::assertCount(1, $this->sent);
    }

    public function testNoIssueBeforeCapture(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-nocap-1', 'v-nocap-1', 100000);
        $this->allowlist(['p-nocap-1']);
        $placed = $this->placeGiftCard('v-nocap-1', 1, 'nocap-key-1');
        // Placed + authorized (place authorizes the payment), never
        // captured: zero codes, row stays pending_issue.
        $payment = $this->firstRow('SELECT * FROM payments WHERE order_id = ?', [$placed['order_id']]);
        self::assertNotNull($payment);
        self::assertSame('authorized', $payment['state'] ?? null);
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(1, $rows);
        self::assertSame('pending_issue', $rows[0]['status']);
        self::assertSame([], $this->rows('SELECT * FROM gift_credits WHERE type = ?', ['gift']));
        self::assertSame([], $this->sent);
    }

    public function testPartialCaptureIssuesNothing(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-part-1', 'v-part-1', 100000);
        $this->allowlist(['p-part-1']);
        $placed = $this->placeGiftCard('v-part-1', 1, 'part-key-1');
        // A second, still-authorized payment makes the order unsettled.
        Payment::create([
            'id' => $placed['order_id'] . '-payment-2', 'order_id' => $placed['order_id'],
            'provider' => 'cod', 'amount_minor' => 50000, 'currency' => 'VND', 'state' => 'authorized',
            'captured_amount_minor' => 0, 'idempotency_key' => $placed['order_id'] . '-pay2-key',
        ]);
        Event::emit('payment.captured', ['order_id' => $placed['order_id'], 'payment_id' => $placed['payment_id']]);
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(1, $rows);
        self::assertSame('pending_issue', $rows[0]['status']);
        // Once the second payment is captured too, the row issues.
        $second = $this->firstRow('SELECT * FROM payments WHERE id = ?', [$placed['order_id'] . '-payment-2']);
        self::assertNotNull($second);
        Database::table('payments')->where('id', $placed['order_id'] . '-payment-2')->update(['state' => 'captured', 'captured_amount_minor' => 50000]);
        Database::table('payments')->where('id', $placed['payment_id'])->update(['state' => 'captured', 'captured_amount_minor' => $placed['grand_total']]);
        Event::emit('payment.captured', ['order_id' => $placed['order_id'], 'payment_id' => $placed['payment_id']]);
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertSame('issued', $rows[0]['status']);
    }

    public function testCodIssuesOnlyOnMarkPaid(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-cod-1', 'v-cod-1', 100000);
        $this->allowlist(['p-cod-1']);
        $placed = $this->placeGiftCard('v-cod-1', 1, 'cod-key-1');
        // COD: placed, no capture, no code.
        self::assertSame('pending_issue', ($this->giftRowForOrder($placed['order_id']) ?? [])['status'] ?? null);
        $this->markPaid($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        self::assertSame('issued', $row['status']);
        self::assertCount(1, $this->sent);
    }

    public function testOrderPlacedRekeysIntentQtyThree(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-rekey-1', 'v-rekey-1', 100000);
        $this->allowlist(['p-rekey-1']);
        $placed = $this->placeGiftCard('v-rekey-1', 3, 'rekey-key-1', 'buyer@example.com', 'trio@example.com', 'For the three of you');
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(3, $rows);
        foreach ($rows as $unit => $row) {
            self::assertSame($unit, (int) ($row['unit_index'] ?? -1));
            self::assertSame('trio@example.com', $row['recipient_email'] ?? null);
            self::assertSame('For the three of you', $row['message'] ?? null);
        }
        // The intent is consumed.
        self::assertSame([], $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ?', [$placed['cart_id']]));
    }

    public function testNoIntentFailSafeEmailsBuyer(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-nointent-1', 'v-nointent-1', 100000);
        $this->allowlist(['p-nointent-1']);
        $placed = $this->placeGiftCardNoIntent('v-nointent-1', 1, 'nointent-key-1', 'buyer@example.com');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        self::assertSame('buyer@example.com', $row['recipient_email'] ?? null);
        self::assertSame('no_recipient_intent', $row['last_error'] ?? null);
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'nointent-cap-1');
        self::assertCount(1, $this->sent);
        self::assertSame('buyer@example.com', (string) ($this->sent[0]['to'] ?? ''));
    }

    public function testEnableTimeSweepIssuesSettledPendingRows(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-sweep-1', 'v-sweep-1', 100000);
        $this->allowlist(['p-sweep-1']);
        $placed = $this->placeGiftCard('v-sweep-1', 1, 'sweep-key-1');
        // Disable, then capture while disabled (no listener runs).
        $this->service()->disable('siro/gift-cards');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'sweep-cap-1');
        self::assertSame('pending_issue', ($this->giftRowForOrder($placed['order_id']) ?? [])['status'] ?? null);
        self::assertSame([], $this->sent);
        // Re-enable: the sweep issues the settled row.
        $this->service()->enable('siro/gift-cards');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        self::assertSame('issued', $row['status']);
        self::assertCount(1, $this->sent);
    }

    public function testListenerFailureDoesNotBreakCoreFlow(): void
    {
        $this->enableFree();
        Event::emit('order.placed', ['customer_id' => 'nobody']);
        Event::emit('order.placed', 'not-an-array');
        Event::emit('payment.captured', ['customer_id' => 'nobody']);
        Event::emit('payment.captured', 'not-an-array');
        self::assertSame([], $this->sent);
        // A throwing mail provider must not break issue: the code is
        // issued, the delivery stays pending for the tick.
        Mailer::useProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { throw new \RuntimeException('smtp down'); }
        });
        $this->seedGiftProduct('p-fail-1', 'v-fail-1', 100000);
        $this->allowlist(['p-fail-1']);
        $placed = $this->placeGiftCard('v-fail-1', 1, 'fail-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'fail-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        self::assertSame('issued', $row['status']);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertNotNull($delivery);
        self::assertSame('pending', $delivery['status'] ?? null);
    }

    // ------------------------------------------------------------ refunds

    public function testFullRefundVoidsUnspentCode(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-ref-1', 'v-ref-1', 100000);
        $this->allowlist(['p-ref-1']);
        $placed = $this->placeGiftCard('v-ref-1', 1, 'ref-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ref-cap-1');
        // Core refund() transitions paid -> refunded; from
        // awaiting_payment the transition is illegal, so mark paid first.
        $this->markPaid($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $creditId = (string) ($row['credit_id'] ?? '');
        $this->refund($placed['order_id'], $placed['grand_total'], 'ref-refund-1', [['order_line_id' => $placed['line_id'], 'qty' => 1]]);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        $credit = $this->creditRow($creditId);
        self::assertSame('voided', $credit['state'] ?? null);
    }

    public function testFullRefundPartiallySpentVoidsRemainder(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-ref2-1', 'v-ref2-1', 100000);
        $this->allowlist(['p-ref2-1']);
        $placed = $this->placeGiftCard('v-ref2-1', 1, 'ref2-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ref2-cap-1');
        $this->markPaid($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $credit = $this->creditRow((string) ($row['credit_id'] ?? ''));
        self::assertNotNull($credit);
        // Recipient spends 40,000 of the 100,000 card.
        (new GiftCreditService())->redeemCode((string) ($credit['code'] ?? ''), null, 40000, 'VND', 'ref2-spend-1', null);
        $this->refund($placed['order_id'], $placed['grand_total'], 'ref2-refund-1', [['order_line_id' => $placed['line_id'], 'qty' => 1]]);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        self::assertSame('refund_voided_partial_spend:40000', $row['last_error'] ?? null);
        $credit = $this->creditRow((string) ($row['credit_id'] ?? ''));
        self::assertSame('voided', $credit['state'] ?? null);
        self::assertSame(60000, $credit['balance_minor'] ?? null);
    }

    public function testFullRefundExhaustedCodeIsUnrecoverable(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-ref3-1', 'v-ref3-1', 100000);
        $this->allowlist(['p-ref3-1']);
        $placed = $this->placeGiftCard('v-ref3-1', 1, 'ref3-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ref3-cap-1');
        $this->markPaid($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        $credit = $this->creditRow((string) (($row ?? [])['credit_id'] ?? ''));
        self::assertNotNull($credit);
        (new GiftCreditService())->redeemCode((string) ($credit['code'] ?? ''), null, 100000, 'VND', 'ref3-spend-1', null);
        $this->refund($placed['order_id'], $placed['grand_total'], 'ref3-refund-1', [['order_line_id' => $placed['line_id'], 'qty' => 1]]);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        self::assertSame('refund_code_exhausted', $row['last_error'] ?? null);
    }

    public function testPartialLineRefundLeavesCodeLive(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-ref4-1', 'v-ref4-1', 100000);
        $this->allowlist(['p-ref4-1']);
        $placed = $this->placeGiftCard('v-ref4-1', 2, 'ref4-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ref4-cap-1');
        $this->markPaid($placed['order_id']);
        // Refund 1 of 2 units: a partial-line refund, no void.
        $this->refund($placed['order_id'], 100000, 'ref4-refund-1', [['order_line_id' => $placed['line_id'], 'qty' => 1]]);
        $rows = $this->giftRowsForOrder($placed['order_id']);
        self::assertCount(2, $rows);
        foreach ($rows as $row) self::assertSame('issued', $row['status']);
    }

    public function testRefundBeforeCaptureClosesPendingRows(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-ref5-1', 'v-ref5-1', 100000);
        $this->allowlist(['p-ref5-1']);
        $placed = $this->placeGiftCard('v-ref5-1', 1, 'ref5-key-1');
        // Core cannot refund an order whose payment was never captured:
        // refund() needs captured funds and a paid order, and mark-paid
        // would issue the card first. So the refund-before-issue branch
        // is driven by seeding exactly what core's refund() would have
        // written (a refunds row with the line allocation + the order in
        // `refunded` state) and emitting the real `order.refunded` event
        // through the bus. The core refund() -> event integration is
        // proven by the other refund tests above.
        Database::table('refunds')->insert([
            'id' => 'ref5-' . bin2hex(random_bytes(8)),
            'order_id' => $placed['order_id'], 'payment_id' => $placed['payment_id'],
            'amount_minor' => $placed['grand_total'], 'reason' => 'test refund',
            'state' => 'done', 'idempotency_key' => 'ref5-refund-1',
            'evidence_json' => json_encode(['lines' => [['order_line_id' => $placed['line_id'], 'qty' => 1]]], JSON_THROW_ON_ERROR),
        ]);
        Database::table('orders')->where('id', $placed['order_id'])->update(['state' => 'refunded']);
        Event::emit('order.refunded', ['order_id' => $placed['order_id'], 'amount_minor' => $placed['grand_total'], 'idempotency_key' => 'ref5-refund-1', 'allocation' => [['order_line_id' => $placed['line_id'], 'qty' => 1]]]);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        self::assertSame('refund_before_issue', $row['last_error'] ?? null);
        // A late capture issues nothing.
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ref5-cap-1');
        self::assertSame([], $this->rows('SELECT * FROM gift_credits WHERE type = ?', ['gift']));
        self::assertSame([], $this->sent);
    }

    public function testRefundToCreditVoidsLikeProviderRefund(): void
    {
        $this->enableFree();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->seedGiftProduct('p-ref6-1', 'v-ref6-1', 100000);
        $this->allowlist(['p-ref6-1']);
        $placed = $this->placeGiftCard('v-ref6-1', 1, 'ref6-key-1', $member['email'], 'friend@example.com', 'Hi', $userId);
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ref6-cap-1');
        $this->markPaid($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('issued', $row['status'] ?? null);
        $this->refundToCredit($placed['order_id'], 'ref6-refund-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        $credit = $this->creditRow((string) ($row['credit_id'] ?? ''));
        self::assertSame('voided', $credit['state'] ?? null);
    }

    // ------------------------------------------------------------ gift-with-gift + due tick

    public function testGiftWithGiftVoidsIssuedCode(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-tender-1', 'v-tender-1', 100000);
        $this->allowlist(['p-tender-1']);
        // A funded bearer code to pay with.
        $funded = (new GiftCreditService())->issueCredit(null, null, 'gift', 100000, 'VND', 'tender-fund-1', null, null);
        $code = (string) ($funded['code'] ?? '');
        self::assertNotSame('', $code);
        // Buy a gift card paying with the gift code.
        $intent = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-tender-1', 'recipient_email' => 'friend@example.com'], $this->publicHeaders());
        self::assertContains($intent['status'], [200, 201]);
        $cartId = (string) ($intent['json']['data']['cart_id'] ?? '');
        $this->carts->addLine($cartId, 'v-tender-1', 1);
        $this->quotes->quote($cartId);
        $placed = $this->checkout->place($cartId, 'tender-key-1', 'buyer@example.com', null, ['store_id' => 'default', 'channel_id' => 'web'], null, null, null, [$code]);
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        // A fully gift-covered order has a zero total: PaymentCommand
        // capture rejects a 0 amount, so mark-paid settles it instead
        // (row update, no amount validation) and its re-emit of
        // payment.captured drives the issue listener.
        $this->markPaid($orderId);
        $row = $this->giftRowForOrder($orderId);
        self::assertNotNull($row);
        self::assertSame('voided_tender_abuse', $row['status'] ?? null);
        // No live code exists for this order, and nothing was emailed.
        $credit = $this->creditRow((string) ($row['credit_id'] ?? ''));
        self::assertNotNull($credit);
        self::assertSame('voided', $credit['state'] ?? null);
        self::assertSame([], $this->sent);
        self::assertSame([], $this->deliveryRowsForOrder($orderId));
    }

    public function testDueTickSendsOnlyDueRows(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-due-1', 'v-due-1', 100000);
        $this->allowlist(['p-due-1']);
        // Mailer off: issue succeeds, delivery stays pending.
        Mailer::useProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { return false; }
        });
        $placed = $this->placeGiftCard('v-due-1', 1, 'due-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'due-cap-1');
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertNotNull($delivery);
        self::assertSame('pending', $delivery['status'] ?? null);
        self::assertSame(1, (int) ($delivery['attempts'] ?? 0));
        // Two more failed ticks → failed at 3 attempts.
        $service = $this->plugin();
        $summary = $service->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame(1, $summary['retried']);
        $summary = $service->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame(1, $summary['failed']);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('failed', $delivery['status'] ?? null);
        self::assertSame(3, (int) ($delivery['attempts'] ?? 0));
        // A future deliver_at row is never sent early.
        Database::table('ext_gift_cards_deliveries')->where('id', (string) ($delivery['id'] ?? ''))->update([
            'status' => 'pending', 'attempts' => 0, 'deliver_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $summary = $service->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame(0, $summary['processed']);
    }

    public function testDueTickSendsNothingWhileDisabled(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-due2-1', 'v-due2-1', 100000);
        $this->allowlist(['p-due2-1']);
        Mailer::useProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { return false; }
        });
        $placed = $this->placeGiftCard('v-due2-1', 1, 'due2-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'due2-cap-1');
        $this->service()->disable('siro/gift-cards');
        $summary = $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame(0, $summary['processed']);
    }

    public function testResendRateLimitAndReset(): void
    {
        $this->enableFree();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->memberProfile($member['email'], 'cust-resend-1');
        $this->seedGiftProduct('p-resend-1', 'v-resend-1', 100000);
        $this->allowlist(['p-resend-1']);
        $placed = $this->placeGiftCard('v-resend-1', 1, 'resend-key-1', $member['email'], 'friend@example.com', 'Hi', $userId);
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'resend-cap-1');
        self::assertCount(1, $this->sent);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        // First resend inside the hour → 429 (already sent once).
        $first = $this->call('POST', '/api/ext/siro/gift-cards/my-gift-cards/' . $row['id'] . '/resend', [], $this->headers($member['access']));
        self::assertSame(429, $first['status'], (string) json_encode($first['json']));
        // After the cooldown, resend works and sends exactly once more.
        Database::table('ext_gift_cards_deliveries')->where('gift_order_id', (string) ($row['id'] ?? ''))->update([
            'sent_at' => date('Y-m-d H:i:s', time() - 3700),
        ]);
        $second = $this->call('POST', '/api/ext/siro/gift-cards/my-gift-cards/' . $row['id'] . '/resend', [], $this->headers($member['access']));
        self::assertContains($second['status'], [200, 201], (string) json_encode($second['json']));
        self::assertCount(2, $this->sent);
    }

    // ------------------------------------------------------------ my-account + admin

    public function testMyAccountListsMaskedCardsWithBalanceOnExpand(): void
    {
        $this->enableFree();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->memberProfile($member['email'], 'cust-acct-1');
        $this->seedGiftProduct('p-acct-1', 'v-acct-1', 100000);
        $this->allowlist(['p-acct-1']);
        $placed = $this->placeGiftCard('v-acct-1', 1, 'acct-key-1', $member['email'], 'friend@example.com', 'Hi', $userId);
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'acct-cap-1');
        $list = $this->call('GET', '/api/ext/siro/gift-cards/my-gift-cards', [], $this->headers($member['access']));
        self::assertSame(200, $list['status'], (string) json_encode($list['json']));
        $cards = $list['json']['data']['cards'] ?? [];
        self::assertCount(1, $cards);
        self::assertStringStartsWith('GC-••••-••', (string) ($cards[0]['code_masked'] ?? ''));
        $row = $this->giftRowForOrder($placed['order_id']);
        $credit = $this->creditRow((string) (($row ?? [])['credit_id'] ?? ''));
        self::assertStringNotContainsString((string) ($credit['code'] ?? ''), (string) json_encode($list['json']));
        $balance = $this->call('GET', '/api/ext/siro/gift-cards/my-gift-cards/' . ($row['id'] ?? '') . '/balance', [], $this->headers($member['access']));
        self::assertSame(200, $balance['status'], (string) json_encode($balance['json']));
        self::assertSame(100000, $balance['json']['data']['balance_minor'] ?? null);
        self::assertSame('active', $balance['json']['data']['state'] ?? null);
        // A guest buyer has no list.
        $guest = $this->call('GET', '/api/ext/siro/gift-cards/my-gift-cards', [], $this->publicHeaders());
        self::assertSame(401, $guest['status']);
    }

    public function testAdminPanelsShowOverviewCardsDeliveriesAndSettings(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedGiftProduct('p-admin-1', 'v-admin-1', 100000);
        $this->allowlist(['p-admin-1']);
        $placed = $this->placeGiftCard('v-admin-1', 1, 'admin-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'admin-cap-1');
        $overview = $this->call('GET', '/api/ext/siro/gift-cards/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(200, $overview['status']);
        $labels = array_column($overview['json']['data']['stats'] ?? [], 'value', 'label');
        self::assertSame(1, $labels['Gift cards issued'] ?? null);
        self::assertSame(1, $labels['Deliveries sent'] ?? null);
        $cards = $this->call('GET', '/api/ext/siro/gift-cards/admin/cards', [], $this->headers($admin['access']));
        self::assertSame(200, $cards['status']);
        self::assertCount(1, $cards['json']['data']['table']['rows'] ?? []);
        $deliveries = $this->call('GET', '/api/ext/siro/gift-cards/admin/deliveries', [], $this->headers($admin['access']));
        self::assertSame(200, $deliveries['status']);
        self::assertCount(1, $deliveries['json']['data']['table']['rows'] ?? []);
        $settings = $this->call('GET', '/api/ext/siro/gift-cards/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $settings['status']);
        self::assertContains('p-admin-1', $settings['json']['data']['product_ids'] ?? []);
        // Admin void.
        $row = $this->giftRowForOrder($placed['order_id']);
        $void = $this->call('POST', '/api/ext/siro/gift-cards/admin/cards/' . ($row['id'] ?? '') . '/void', [], $this->headers($admin['access']));
        self::assertContains($void['status'], [200, 201], (string) json_encode($void['json']));
        self::assertSame('voided_admin', ($this->giftRowForOrder($placed['order_id']) ?? [])['status'] ?? null);
    }

    public function testVirtualOnlyOrderShippingIsZero(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-ship-1', 'v-ship-1', 100000);
        $this->allowlist(['p-ship-1']);
        $placed = $this->placeGiftCard('v-ship-1', 1, 'ship-key-1');
        $order = $this->firstRow('SELECT * FROM orders WHERE id = ?', [$placed['order_id']]);
        self::assertNotNull($order);
        // The §1.2 live-proof gate, in miniature: a virtual-only order
        // must not be charged shipping.
        self::assertSame(0, (int) ($order['shipping_minor'] ?? -1));
        self::assertSame(100000, (int) ($order['grand_total_minor'] ?? 0));
    }
}
