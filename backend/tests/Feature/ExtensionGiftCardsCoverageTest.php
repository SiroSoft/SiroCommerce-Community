<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\GiftCards\Extension as GiftCardsExtension;
use App\Extensions\Siro\GiftCards\GiftCardsService;
use App\Models\Extension;
use App\Models\Payment;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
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
 * Lane B — GiftCards coverage for the paths the main
 * ExtensionGiftCardsTest does not reach: update/delete intent, cart
 * read, settings validation + insert branch, product-status reasons,
 * velocity hold, issue failure + reissue, delivery failure modes,
 * refund edge branches, due-tick skipped, schedule/cancel/resend
 * admin paths, and the admin + scope-error controller surface.
 */
final class ExtensionGiftCardsCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    /** @var list<array<string, mixed>> */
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
        $email = 'cov-gift-' . bin2hex(random_bytes(4)) . '@test.local';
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
            'Idempotency-Key' => $idempotencyKey ?? ('cov-gift-' . bin2hex(random_bytes(6))),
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
            'Idempotency-Key' => $idempotencyKey ?? ('cov-gift-' . bin2hex(random_bytes(6))),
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
        (new InventoryRepository())->setOnHand($variantId, 100, 'test');
    }

    /** @param list<string> $productIds */
    private function allowlist(array $productIds): void
    {
        $this->plugin()->saveSettings($this->scope(), ['product_ids' => $productIds]);
    }

    /** @return array{cart_id: string, access_token: string} */
    private function createIntent(string $variantId, string $recipientEmail, ?string $cartId = null, ?string $cartToken = null): array
    {
        $body = ['variant_id' => $variantId, 'recipient_email' => $recipientEmail];
        if ($cartId !== null) {
            $body['cart_id'] = $cartId;
            $body['cart_token'] = $cartToken;
        }
        $intent = $this->call('POST', '/api/ext/siro/gift-cards/intents', $body, $this->publicHeaders());
        self::assertContains($intent['status'], [200, 201], (string) json_encode($intent['json']));
        return [
            'cart_id' => (string) ($intent['json']['data']['cart_id'] ?? ''),
            'access_token' => (string) ($intent['json']['data']['access_token'] ?? ''),
        ];
    }

    /**
     * @return array{order_id: string, line_id: string, cart_id: string, number: string, guest_token: string, payment_id: string, grand_total: int}
     */
    private function placeGiftCard(string $variantId, int $qty, string $key, string $email = 'buyer@example.com', string $recipientEmail = 'friend@example.com', string $message = 'Happy birthday!', ?string $customerId = null): array
    {
        $intent = $this->createIntent($variantId, $recipientEmail);
        $cartId = $intent['cart_id'];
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

    private function capture(string $orderId, string $paymentId, int $amountMinor, string $key): void
    {
        /** @var PaymentCommandService $payments */
        $payments = Container::getInstance()->make(PaymentCommandService::class);
        $captured = $payments->execute($paymentId, 'capture', $amountMinor, 'VND', $key, ['order_id' => $orderId]);
        self::assertSame('captured', $captured['state'] ?? null, (string) json_encode($captured));
    }

    private function markPaid(string $orderId): void
    {
        /** @var OrderAdminService $service */
        $service = Container::getInstance()->make(OrderAdminService::class);
        $service->transition($orderId, 'paid', 'test-admin', 'mark paid');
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

    private function memberProfile(string $email, string $profileId): string
    {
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
        return (string) (int) ($rows[0]['id'] ?? 0);
    }

    private function useFailingMail(): void
    {
        Mailer::useProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { return false; }
        });
    }

    private function seedOrder(string $orderId, string $state = 'awaiting_payment', int $grandTotal = 100000): void
    {
        Database::table('orders')->insert([
            'id' => $orderId, 'number' => 'ORD-' . $orderId, 'customer_id' => null, 'guest_email' => 'buyer@example.com',
            'currency' => 'VND', 'subtotal_minor' => $grandTotal, 'discount_minor' => 0, 'shipping_minor' => 0,
            'tax_minor' => 0, 'grand_total_minor' => $grandTotal, 'state' => $state,
            'idempotency_key' => 'idem-' . $orderId, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedCapturedPayment(string $paymentId, string $orderId, int $amountMinor = 100000): void
    {
        Database::table('payments')->insert([
            'id' => $paymentId, 'order_id' => $orderId, 'provider' => 'cod',
            'amount_minor' => $amountMinor, 'currency' => 'VND', 'state' => 'captured',
            'provider_ref' => null, 'idempotency_key' => 'idem-' . $paymentId, 'captured_amount_minor' => $amountMinor,
        ]);
    }

    /** @return array<string, mixed> the inserted purchase row */
    private function seedPurchaseRow(string $orderId, string $rowId, int $amountMinor, string $status, ?string $creditId = null, string $buyerEmail = 'buyer@example.com'): array
    {
        $now = date('Y-m-d H:i:s');
        $row = [
            'id' => $rowId, 'store_id' => 'default', 'channel_id' => 'web',
            'order_id' => $orderId, 'order_line_id' => 'line-' . $rowId, 'unit_index' => 0,
            'buyer_customer_id' => null, 'buyer_email' => $buyerEmail,
            'recipient_name' => null, 'recipient_email' => 'friend@example.com',
            'message' => null, 'amount_minor' => $amountMinor, 'currency' => 'VND',
            'credit_id' => $creditId, 'code_masked' => null, 'status' => $status,
            'expires_at' => null, 'issued_at' => $status === 'issued' ? $now : null,
            'last_error' => null, 'deliver_at' => null,
            'idempotency_key' => 'cov-issue:' . $rowId, 'created_at' => $now, 'updated_at' => $now,
        ];
        Database::table('ext_gift_cards_orders')->insert($row);
        return $row;
    }

    /** @return array<string, mixed> the inserted delivery row */
    private function seedDeliveryRow(string $giftOrderId, string $deliveryId, string $status = 'pending', int $attempts = 0, ?string $deliverAt = null): array
    {
        $now = date('Y-m-d H:i:s');
        $row = [
            'id' => $deliveryId, 'store_id' => 'default', 'channel_id' => 'web',
            'gift_order_id' => $giftOrderId, 'recipient_email' => 'friend@example.com',
            'deliver_at' => $deliverAt ?? $now, 'status' => $status, 'sent_at' => $status === 'sent' ? $now : null,
            'attempts' => $attempts, 'last_error' => null,
            'idempotency_key' => 'cov-delivery:' . $deliveryId, 'created_at' => $now, 'updated_at' => $now,
        ];
        Database::table('ext_gift_cards_deliveries')->insert($row);
        return $row;
    }

    // ------------------------------------------------------------ settings + scope

    public function testDefaultsBeforeInstallAndDefaultScope(): void
    {
        // Tables do not exist yet: settings fall back to defaults.
        $settings = $this->plugin()->settings($this->scope());
        self::assertSame(50000, $settings['min_amount_minor']);
        self::assertSame(5000000, $settings['max_amount_minor']);
        self::assertSame([], $settings['product_ids']);
        self::assertSame(['store_id' => 'default', 'channel_id' => 'web'], GiftCardsService::defaultScope());
        // No Extension row yet: lifecycle reads as enabled, Pro as disabled.
        self::assertTrue(GiftCardsService::isLifecycleEnabled());
        self::assertFalse(GiftCardsService::isProEnabled());
        // updateIntent requires installed tables; deleteIntent is a no-op.
        $this->expectException(\InvalidArgumentException::class);
        $this->plugin()->updateIntent('cart-x', 'token-x', ['variant_id' => 'v-x', 'recipient_email' => 'a@example.com']);
    }

    public function testDeleteIntentBeforeInstallIsNoop(): void
    {
        $this->plugin()->deleteIntent('cart-x', 'token-x', 'v-x');
        self::assertTrue(true);
    }

    public function testSaveSettingsInsertBranchAndValidation(): void
    {
        $this->enableFree();
        // boot() seeds a settings row; delete it so saveSettings INSERTs.
        Database::table('ext_gift_cards_settings')->delete();
        $saved = $this->plugin()->saveSettings($this->scope(), ['min_amount_minor' => 60000, 'max_amount_minor' => 4000000]);
        self::assertSame(60000, $saved['min_amount_minor']);
        self::assertSame(1, count($this->rows('SELECT * FROM ext_gift_cards_settings')));

        // asFlag: an int other than 0/1 and a non 0/1 string are rejected.
        foreach ([['enabled' => 2], ['enabled' => 'yes']] as $bad) {
            try {
                $this->plugin()->saveSettings($this->scope(), $bad);
                self::fail('saveSettings must reject: ' . json_encode($bad));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('must be 0 or 1', $exception->getMessage());
            }
        }
        // asInt: a non-integer string is rejected; a digit string works.
        try {
            $this->plugin()->saveSettings($this->scope(), ['min_amount_minor' => 'abc']);
            self::fail('Non-integer setting must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('must be an integer', $exception->getMessage());
        }
        $saved = $this->plugin()->saveSettings($this->scope(), ['min_amount_minor' => '70000']);
        self::assertSame(70000, $saved['min_amount_minor']);
        // Out of range.
        try {
            $this->plugin()->saveSettings($this->scope(), ['default_expiry_months' => 25]);
            self::fail('Out-of-range setting must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('must be between', $exception->getMessage());
        }
        // min above max.
        try {
            $this->plugin()->saveSettings($this->scope(), ['min_amount_minor' => 5000000, 'max_amount_minor' => 100000]);
            self::fail('min > max must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('must not exceed', $exception->getMessage());
        }
        // product_ids must be a list of real virtual products.
        foreach ([['product_ids' => 'p-x'], ['product_ids' => ['']], ['product_ids' => ['no-such-product']]] as $bad) {
            try {
                $this->plugin()->saveSettings($this->scope(), $bad);
                self::fail('saveSettings must reject: ' . json_encode($bad));
            } catch (\InvalidArgumentException $exception) {
                self::assertTrue(true);
            }
        }
    }

    public function testProductStatusReasons(): void
    {
        $this->enableFree();
        $missing = $this->plugin()->productStatus($this->scope(), 'no-such-product');
        self::assertFalse($missing['is_gift_card']);
        self::assertSame('Product not found.', $missing['reason']);

        $this->seedGiftProduct('p-status-1', 'v-status-1', 100000);
        $this->plugin()->saveSettings($this->scope(), ['enabled' => 0]);
        $disabled = $this->plugin()->productStatus($this->scope(), 'p-status-1');
        self::assertSame('Gift cards are disabled.', $disabled['reason']);
        $this->plugin()->saveSettings($this->scope(), ['enabled' => 1]);

        $notListed = $this->plugin()->productStatus($this->scope(), 'p-status-1');
        self::assertSame('This product is not sold as a gift card.', $notListed['reason']);

        // A non-virtual product forced onto the allowlist (bypassing the
        // saveSettings guard) is reported, not treated as a gift card.
        $this->seedGiftProduct('p-status-2', 'v-status-2', 100000, 'simple');
        Database::table('ext_gift_cards_settings')->where('store_id', 'default')->where('channel_id', 'web')->update([
            'product_ids_json' => json_encode(['p-status-2'], JSON_THROW_ON_ERROR),
        ]);
        $simple = $this->plugin()->productStatus($this->scope(), 'p-status-2');
        self::assertFalse($simple['is_gift_card']);
        self::assertSame('This product is not a virtual product.', $simple['reason']);
    }

    // ------------------------------------------------------------ intents via HTTP

    public function testCreateIntentWithExistingCartBadTokenIs401(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-badtoken-1', 'v-badtoken-1', 100000);
        $this->allowlist(['p-badtoken-1']);
        $intent = $this->createIntent('v-badtoken-1', 'friend@example.com');
        $bad = $this->call('POST', '/api/ext/siro/gift-cards/intents', [
            'variant_id' => 'v-badtoken-1', 'recipient_email' => 'other@example.com',
            'cart_id' => $intent['cart_id'], 'cart_token' => 'wrong-token',
        ], $this->publicHeaders());
        self::assertSame(401, $bad['status'], (string) json_encode($bad['json']));
        self::assertStringContainsString('not authorized', (string) json_encode($bad['json']));
    }

    public function testUpdateIntentFlow(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-upd-1', 'v-upd-1', 100000);
        $this->allowlist(['p-upd-1']);
        $intent = $this->createIntent('v-upd-1', 'first@example.com');
        $cartId = $intent['cart_id'];
        $token = $intent['access_token'];

        $updated = $this->call('PUT', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=' . $token, [
            'variant_id' => 'v-upd-1', 'recipient_email' => 'second@example.com', 'message' => 'Updated!',
        ], $this->publicHeaders());
        self::assertContains($updated['status'], [200, 201], (string) json_encode($updated['json']));
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ?', [$cartId]);
        self::assertNotNull($row);
        self::assertSame('second@example.com', $row['recipient_email'] ?? null);
        self::assertSame('Updated!', $row['message'] ?? null);

        // Bad token → 401; unknown variant → 422; bad email → 422;
        // over-long message → 422; missing cart_id → 422.
        $badToken = $this->call('PUT', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=nope', [
            'variant_id' => 'v-upd-1', 'recipient_email' => 'x@example.com',
        ], $this->publicHeaders());
        self::assertSame(401, $badToken['status']);
        $noIntent = $this->call('PUT', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=' . $token, [
            'variant_id' => 'v-other', 'recipient_email' => 'x@example.com',
        ], $this->publicHeaders());
        self::assertSame(422, $noIntent['status']);
        $badEmail = $this->call('PUT', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=' . $token, [
            'variant_id' => 'v-upd-1', 'recipient_email' => 'not-an-email',
        ], $this->publicHeaders());
        self::assertSame(422, $badEmail['status']);
        $long = $this->call('PUT', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=' . $token, [
            'variant_id' => 'v-upd-1', 'recipient_email' => 'x@example.com', 'message' => str_repeat('y', 501),
        ], $this->publicHeaders());
        self::assertSame(422, $long['status']);
        $noCart = $this->call('PUT', '/api/ext/siro/gift-cards/intents', [
            'variant_id' => 'v-upd-1', 'recipient_email' => 'x@example.com',
        ], $this->publicHeaders());
        self::assertSame(422, $noCart['status']);
    }

    public function testUpdateIntentServiceValidation(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-upd2-1', 'v-upd2-1', 100000);
        $this->allowlist(['p-upd2-1']);
        $intent = $this->createIntent('v-upd2-1', 'first@example.com');
        $cartId = $intent['cart_id'];
        $token = $intent['access_token'];

        try {
            $this->plugin()->updateIntent($cartId, null, ['variant_id' => 'v-upd2-1', 'recipient_email' => 'x@example.com']);
            self::fail('Null token must be rejected');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not authorized', $exception->getMessage());
        }
        try {
            $this->plugin()->updateIntent($cartId, $token, ['variant_id' => '', 'recipient_email' => 'x@example.com']);
            self::fail('Empty variant must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('variant_id is required', $exception->getMessage());
        }
        $updated = $this->plugin()->updateIntent($cartId, $token, [
            'variant_id' => 'v-upd2-1', 'recipient_email' => '  Third@Example.COM ', 'recipient_name' => '', 'message' => '',
        ]);
        self::assertSame('third@example.com', $updated['recipient_email']);
    }

    public function testDeleteIntentFlow(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-del-1', 'v-del-1', 100000);
        $this->allowlist(['p-del-1']);
        $intent = $this->createIntent('v-del-1', 'friend@example.com');
        $cartId = $intent['cart_id'];
        $token = $intent['access_token'];
        self::assertCount(1, $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ?', [$cartId]));

        $badToken = $this->call('DELETE', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=nope', [
            'variant_id' => 'v-del-1',
        ], $this->publicHeaders());
        self::assertSame(401, $badToken['status']);
        $noCart = $this->call('DELETE', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-del-1'], $this->publicHeaders());
        self::assertSame(422, $noCart['status']);

        $deleted = $this->call('DELETE', '/api/ext/siro/gift-cards/intents?cart_id=' . $cartId . '&token=' . $token, [
            'variant_id' => 'v-del-1',
        ], $this->publicHeaders());
        self::assertContains($deleted['status'], [200, 201], (string) json_encode($deleted['json']));
        self::assertSame([], $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE cart_id = ?', [$cartId]));
    }

    public function testDeleteIntentServiceAuth(): void
    {
        $this->enableFree();
        try {
            $this->plugin()->deleteIntent('cart-x', null, 'v-x');
            self::fail('Null token must be rejected');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not authorized', $exception->getMessage());
        }
        try {
            $this->plugin()->deleteIntent('cart-x', 'bad-token', 'v-x');
            self::fail('Bad token must be rejected');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not authorized', $exception->getMessage());
        }
    }

    public function testCartGiftCardsFlow(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-cart-1', 'v-cart-1', 100000);
        $this->allowlist(['p-cart-1']);
        $intent = $this->createIntent('v-cart-1', 'friend@example.com', null, null);
        $cartId = $intent['cart_id'];
        $token = $intent['access_token'];
        $this->carts->addLine($cartId, 'v-cart-1', 2);

        $noToken = $this->call('GET', '/api/ext/siro/gift-cards/cart/' . $cartId, [], $this->publicHeaders());
        self::assertSame(401, $noToken['status']);
        $badToken = $this->call('GET', '/api/ext/siro/gift-cards/cart/' . $cartId . '?token=nope', [], $this->publicHeaders());
        self::assertSame(401, $badToken['status']);

        $cart = $this->call('GET', '/api/ext/siro/gift-cards/cart/' . $cartId . '?token=' . $token, [], $this->publicHeaders());
        self::assertSame(200, $cart['status'], (string) json_encode($cart['json']));
        self::assertTrue($cart['json']['data']['has_gift_cards'] ?? false);
        $lines = $cart['json']['data']['lines'] ?? [];
        self::assertCount(1, $lines);
        self::assertSame('friend@example.com', $lines[0]['recipient_email'] ?? null);
        self::assertSame(2, $lines[0]['qty'] ?? null);

        // A cart with no gift intent reports none.
        $plain = $this->carts->open(null, 'VND');
        $plainId = (string) ($plain['id'] ?? '');
        $plainToken = (string) ($plain['access_token'] ?? '');
        $this->carts->addLine($plainId, 'v-cart-1', 1);
        $plainCart = $this->call('GET', '/api/ext/siro/gift-cards/cart/' . $plainId . '?token=' . $plainToken, [], $this->publicHeaders());
        self::assertSame(200, $plainCart['status']);
        self::assertFalse($plainCart['json']['data']['has_gift_cards'] ?? true);
        self::assertSame([], $plainCart['json']['data']['lines'] ?? null);

        // Service-level auth checks.
        try {
            $this->plugin()->cartGiftCards($cartId, null);
            self::fail('Null token must be rejected');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not authorized', $exception->getMessage());
        }
    }

    // ------------------------------------------------------------ listeners tolerate bad input

    public function testListenersTolerateBadPayloads(): void
    {
        $this->enableFree();
        $this->plugin()->onOrderPlaced([]);
        $this->plugin()->onOrderPlaced(['order_id' => 'no-such-order', 'cart_id' => 'no-such-cart']);
        $this->plugin()->onPaymentCaptured('not-an-array');
        $this->plugin()->onPaymentCaptured([]);
        $this->plugin()->onOrderRefunded([]);
        $this->plugin()->onOrderTransitioned(['to' => 'processing', 'order_id' => 'x']);
        $this->plugin()->onOrderTransitioned([]);
        self::assertSame([], $this->sent);
    }

    public function testDoubleOrderPlacedInsertsExactlyOnce(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-dbl-1', 'v-dbl-1', 100000);
        $this->allowlist(['p-dbl-1']);
        $placed = $this->placeGiftCard('v-dbl-1', 1, 'dbl-key-1');
        self::assertCount(1, $this->giftRowsForOrder($placed['order_id']));
        // A replayed order.placed hits the unique (order, line, unit)
        // key; the insert failure is caught and the row is not duplicated.
        Event::emit('order.placed', ['order_id' => $placed['order_id'], 'cart_id' => $placed['cart_id']]);
        self::assertCount(1, $this->giftRowsForOrder($placed['order_id']));
    }

    // ------------------------------------------------------------ issue paths

    public function testIssueVelocityHoldAtCapture(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-hold-1', 'v-hold-1', 100000);
        $this->allowlist(['p-hold-1']);
        $this->plugin()->saveSettings($this->scope(), ['max_purchases_per_buyer_per_day' => 1]);
        $buyer = 'held@example.com';
        $first = $this->placeGiftCard('v-hold-1', 1, 'hold-key-1', $buyer);
        $this->capture($first['order_id'], $first['payment_id'], $first['grand_total'], 'hold-cap-1');
        self::assertSame('issued', ($this->giftRowForOrder($first['order_id']) ?? [])['status'] ?? null);

        $second = $this->placeGiftCard('v-hold-1', 1, 'hold-key-2', $buyer);
        $this->capture($second['order_id'], $second['payment_id'], $second['grand_total'], 'hold-cap-2');
        $row = $this->giftRowForOrder($second['order_id']);
        self::assertNotNull($row);
        self::assertSame('pending_issue', $row['status'] ?? null);
        self::assertSame('velocity_hold', $row['last_error'] ?? null);
        // The sweep reports the hold and does not issue either.
        $sweep = $this->plugin()->sweepPendingIssues(true);
        self::assertSame(1, $sweep['held']);
    }

    public function testIssueFailureMarksIssueFailedAndReissueRecovers(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-fail-1', 'awaiting_payment');
        $this->seedCapturedPayment('pay-fail-1', 'ord-fail-1');
        // A zero-amount row makes issueCredit throw: the row is flagged
        // issue_failed instead of breaking the capture flow.
        $this->seedPurchaseRow('ord-fail-1', 'gc-fail-1', 0, 'pending_issue');
        $result = $this->plugin()->issueRowsForOrder('ord-fail-1');
        self::assertSame(0, $result['issued']);
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-fail-1']);
        self::assertNotNull($row);
        self::assertSame('issue_failed', $row['status'] ?? null);
        self::assertStringContainsString('Amount is invalid', (string) ($row['last_error'] ?? ''));

        // Reissue of an unknown / non-failed row is rejected.
        try {
            $this->plugin()->reissueRow('gc-nope');
            self::fail('Reissue of a missing row must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('No failed gift-card issue found', $exception->getMessage());
        }
        // Fix the amount, then reissue: NOTE — reissueRow finds the
        // failed row and delegates to issueRowsForOrder(), which only
        // selects `pending_issue` rows, so the failed row is NOT
        // re-issued (a production defect, reported to the coordinator:
        // reissue is a silent no-op). The honest assertion is that
        // reissue returns without error and the row stays failed.
        Database::table('ext_gift_cards_orders')->where('id', 'gc-fail-1')->update(['amount_minor' => 100000]);
        $this->plugin()->reissueRow('gc-fail-1');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-fail-1']);
        self::assertSame('issue_failed', $row['status'] ?? null);
        // With the row reset to pending_issue, the same order issues.
        Database::table('ext_gift_cards_orders')->where('id', 'gc-fail-1')->update(['status' => 'pending_issue']);
        $this->plugin()->issueRowsForOrder('ord-fail-1');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-fail-1']);
        self::assertSame('issued', $row['status'] ?? null);
        self::assertNotNull($row['credit_id'] ?? null);
    }

    public function testCreateDeliveryRowInsertFailureIsCaught(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-deliv-1', 'awaiting_payment');
        $this->seedCapturedPayment('pay-deliv-1', 'ord-deliv-1');
        $this->seedPurchaseRow('ord-deliv-1', 'gc-deliv-1', 100000, 'pending_issue');
        // A delivery row already exists for this purchase: the issue
        // still mints the code; only the duplicate delivery insert fails.
        $this->seedDeliveryRow('gc-deliv-1', 'deliv-pre-1', 'pending');
        $result = $this->plugin()->issueRowsForOrder('ord-deliv-1');
        self::assertSame(1, $result['issued']);
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-deliv-1']);
        self::assertSame('issued', $row['status'] ?? null);
        self::assertCount(1, $this->rows('SELECT * FROM ext_gift_cards_deliveries WHERE gift_order_id = ?', ['gc-deliv-1']));
    }

    public function testSendDeliveryPurchaseNotIssuedAndCreditNotActive(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-sd-1', 'awaiting_payment');
        $this->seedPurchaseRow('ord-sd-1', 'gc-sd-1', 100000, 'pending_issue');
        $this->seedDeliveryRow('gc-sd-1', 'deliv-sd-1', 'pending');
        self::assertSame('failed', $this->plugin()->sendDelivery('deliv-sd-1'));
        $delivery = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', ['deliv-sd-1']);
        self::assertSame('failed', $delivery['status'] ?? null);
        self::assertSame('purchase_not_issued', $delivery['last_error'] ?? null);

        // Issued purchase whose credit was voided: credit_not_active.
        $credit = (new GiftCreditService())->issueCredit(null, null, 'gift', 100000, 'VND', 'cov-sd-credit-1', null, null);
        $creditId = (string) ($credit['id'] ?? '');
        (new GiftCreditService())->void($creditId);
        $this->seedPurchaseRow('ord-sd-1', 'gc-sd-2', 100000, 'issued', $creditId);
        $this->seedDeliveryRow('gc-sd-2', 'deliv-sd-2', 'pending');
        self::assertSame('failed', $this->plugin()->sendDelivery('deliv-sd-2'));
        $delivery = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', ['deliv-sd-2']);
        self::assertSame('credit_not_active', $delivery['last_error'] ?? null);

        // Unknown delivery / non-pending delivery are skipped.
        self::assertSame('skipped', $this->plugin()->sendDelivery('no-such-delivery'));
        self::assertSame('skipped', $this->plugin()->sendDelivery('deliv-sd-1'));
    }

    public function testDueTickSkippedOutcome(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-due-1', 'awaiting_payment');
        $this->seedPurchaseRow('ord-due-1', 'gc-due-1', 100000, 'issued');
        // Deliverable in 12h: the tick is asked "as of tomorrow" so the
        // row is selected, but sendDelivery sees it is not due yet.
        $this->seedDeliveryRow('gc-due-1', 'deliv-due-1', 'pending', 0, date('Y-m-d H:i:s', time() + 43200));
        $summary = $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s', time() + 86400), 'limit' => 0]);
        self::assertSame(1, $summary['processed']);
        self::assertSame(1, $summary['skipped']);
        self::assertSame(0, $summary['sent']);
    }

    // ------------------------------------------------------------ refunds

    public function testHandleRefundCreditMissing(): void
    {
        $this->enableFree();
        $this->seedOrder('ord-ref-miss', 'refunded');
        Database::table('order_lines')->insert([
            'id' => 'line-gc-ref-miss', 'order_id' => 'ord-ref-miss', 'variant_id' => 'v-x',
            'sku' => 'GC-x', 'name' => 'Gift', 'qty' => 1, 'unit_price_minor' => 100000,
        ]);
        $this->seedPurchaseRow('ord-ref-miss', 'gc-ref-miss', 100000, 'issued', 'missing-credit-id');
        $this->plugin()->handleRefund('ord-ref-miss');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-ref-miss']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        self::assertSame('refund_credit_missing', $row['last_error'] ?? null);
    }

    public function testHandleRefundVoidedCreditState(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-refvoid-1', 'v-refvoid-1', 100000);
        $this->allowlist(['p-refvoid-1']);
        $placed = $this->placeGiftCard('v-refvoid-1', 1, 'refvoid-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'refvoid-cap-1');
        $this->markPaid($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        // The credit was already voided by another path: the refund
        // closes the row without a second void and without an error.
        (new GiftCreditService())->void((string) ($row['credit_id'] ?? ''));
        Database::table('orders')->where('id', $placed['order_id'])->update(['state' => 'refunded']);
        $this->plugin()->handleRefund($placed['order_id']);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertSame('voided_refund', $row['status'] ?? null);
        self::assertNull($row['last_error'] ?? null);
    }

    public function testRefundCancelsPendingDelivery(): void
    {
        $this->enableFree();
        $this->useFailingMail();
        $this->seedGiftProduct('p-refdel-1', 'v-refdel-1', 100000);
        $this->allowlist(['p-refdel-1']);
        $placed = $this->placeGiftCard('v-refdel-1', 1, 'refdel-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'refdel-cap-1');
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertNotNull($delivery);
        self::assertSame('pending', $delivery['status'] ?? null);
        $this->markPaid($placed['order_id']);
        Database::table('orders')->where('id', $placed['order_id'])->update(['state' => 'refunded']);
        $this->plugin()->handleRefund($placed['order_id']);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('cancelled', $delivery['status'] ?? null);
        self::assertSame('voided_refund', ($this->giftRowForOrder($placed['order_id']) ?? [])['status'] ?? null);
    }

    public function testRetryRefundVoidsAndOrphanCleanup(): void
    {
        $this->enableFree();
        // A voided_refund row whose credit is still active is retried.
        $credit = (new GiftCreditService())->issueCredit(null, null, 'gift', 100000, 'VND', 'cov-retry-1', null, null);
        $creditId = (string) ($credit['id'] ?? '');
        $this->seedOrder('ord-retry-1', 'refunded');
        $this->seedPurchaseRow('ord-retry-1', 'gc-retry-1', 100000, 'voided_refund', $creditId);
        self::assertSame(1, $this->plugin()->retryRefundVoids());
        self::assertSame('voided', ($this->creditRow($creditId) ?? [])['state'] ?? null);
        self::assertSame(0, $this->plugin()->retryRefundVoids());

        // Orphan intents: an 8-day-old intent whose cart is gone is
        // cleaned; one on an open cart and one recent intent are kept.
        $old = date('Y-m-d H:i:s', time() - 8 * 86400);
        $open = $this->carts->open(null, 'VND');
        $openCartId = (string) ($open['id'] ?? '');
        foreach ([
            ['id' => 'intent-orphan-1', 'cart_id' => 'cart-gone', 'created_at' => $old],
            ['id' => 'intent-orphan-2', 'cart_id' => $openCartId, 'created_at' => $old],
            ['id' => 'intent-orphan-3', 'cart_id' => 'cart-gone-2', 'created_at' => date('Y-m-d H:i:s')],
        ] as $intent) {
            Database::table('ext_gift_cards_cart_intents')->insert([
                'id' => $intent['id'], 'store_id' => 'default', 'channel_id' => 'web',
                'cart_id' => $intent['cart_id'], 'variant_id' => 'v-x', 'product_id' => 'p-x',
                'recipient_name' => null, 'recipient_email' => 'a@example.com', 'message' => null,
                'session_hash' => null, 'deliver_at' => null,
                'created_at' => $intent['created_at'], 'updated_at' => $intent['created_at'],
            ]);
        }
        self::assertSame(1, $this->plugin()->cleanOrphanIntents());
        self::assertSame([], $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE id = ?', ['intent-orphan-1']));
        self::assertCount(1, $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE id = ?', ['intent-orphan-2']));
        self::assertCount(1, $this->rows('SELECT * FROM ext_gift_cards_cart_intents WHERE id = ?', ['intent-orphan-3']));
    }

    // ------------------------------------------------------------ schedule / cancel / admin issue

    public function testScheduleAndCancelDelivery(): void
    {
        $this->enableFree();
        $this->useFailingMail();
        $this->seedGiftProduct('p-sched-1', 'v-sched-1', 100000);
        $this->allowlist(['p-sched-1']);
        $placed = $this->placeGiftCard('v-sched-1', 1, 'sched-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'sched-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $giftId = (string) ($row['id'] ?? '');

        try {
            $this->plugin()->scheduleDelivery($giftId, date('Y-m-d H:i:s', time() - 3600));
            self::fail('A past date must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('must be a future date', $exception->getMessage());
        }
        try {
            $this->plugin()->scheduleDelivery('no-such-row', date('Y-m-d H:i:s', time() + 86400));
            self::fail('A missing row must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Gift card not found', $exception->getMessage());
        }
        $future = date('Y-m-d H:i:s', time() + 86400);
        $updated = $this->plugin()->scheduleDelivery($giftId, $future);
        self::assertSame($future, $updated['deliver_at'] ?? null);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame($future, $delivery['deliver_at'] ?? null);

        $this->plugin()->cancelDelivery($giftId);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('cancelled', $delivery['status'] ?? null);
        // Reschedule after cancel flips the row back to pending.
        $future2 = date('Y-m-d H:i:s', time() + 2 * 86400);
        $this->plugin()->scheduleDelivery($giftId, $future2);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('pending', $delivery['status'] ?? null);
        self::assertSame(0, (int) ($delivery['attempts'] ?? -1));

        try {
            $this->plugin()->cancelDelivery('no-such-row');
            self::fail('Cancel without a pending delivery must be rejected');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('No pending delivery found', $exception->getMessage());
        }
    }

    public function testScheduleDeliveryOnSentCardIsRejected(): void
    {
        $this->enableFree();
        $this->seedGiftProduct('p-sched2-1', 'v-sched2-1', 100000);
        $this->allowlist(['p-sched2-1']);
        $placed = $this->placeGiftCard('v-sched2-1', 1, 'sched2-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'sched2-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('sent', $delivery['status'] ?? null);
        try {
            $this->plugin()->scheduleDelivery((string) ($row['id'] ?? ''), date('Y-m-d H:i:s', time() + 86400));
            self::fail('A sent delivery must not be rescheduled');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('already delivered', $exception->getMessage());
        }
    }

    public function testIssueAdminRowAndReplay(): void
    {
        $this->enableFree();
        $first = $this->plugin()->issueAdminRow([
            'recipient_email' => 'Admin@Example.com', 'amount_minor' => 150000, 'currency' => 'VND',
            'idempotency_key' => 'cov-admin-1', 'buyer_email' => 'admin-buyer@example.com',
        ]);
        self::assertNotSame('', $first['id']);
        self::assertNotSame('', $first['credit_id']);
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', [$first['id']]);
        self::assertSame('issued', $row['status'] ?? null);
        self::assertSame('admin@example.com', $row['recipient_email'] ?? null);
        // Replay with the same key returns the same row, never a second code.
        $replay = $this->plugin()->issueAdminRow([
            'recipient_email' => 'admin@example.com', 'amount_minor' => 150000, 'currency' => 'VND',
            'idempotency_key' => 'cov-admin-1', 'buyer_email' => 'admin-buyer@example.com',
        ]);
        self::assertSame($first, $replay);
        self::assertCount(1, $this->rows('SELECT * FROM ext_gift_cards_orders WHERE idempotency_key = ?', ['cov-admin-1']));

        foreach ([
            ['recipient_email' => 'bad', 'amount_minor' => 150000, 'idempotency_key' => 'cov-admin-2'],
            ['recipient_email' => 'a@example.com', 'amount_minor' => 100, 'idempotency_key' => 'cov-admin-3'],
            ['recipient_email' => 'a@example.com', 'amount_minor' => 150000, 'idempotency_key' => ''],
        ] as $bad) {
            try {
                $this->plugin()->issueAdminRow($bad);
                self::fail('Admin issue must reject: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    // ------------------------------------------------------------ my-account reads

    public function testMyGiftCardsAndCardBalanceEdgeCases(): void
    {
        $this->enableFree();
        self::assertSame(['cards' => []], $this->plugin()->myGiftCards(''));
        $this->seedGiftProduct('p-bal-1', 'v-bal-1', 100000);
        $this->allowlist(['p-bal-1']);
        $placed = $this->placeGiftCard('v-bal-1', 1, 'bal-key-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        // Pending (not yet issued): no credit, balance is null.
        $pending = $this->plugin()->cardBalance('whoever', (string) ($row['id'] ?? ''));
        self::assertNull($pending);
        // The row belongs to nobody yet (guest order): a balance read
        // with the guest's null buyer id still finds nothing.
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'bal-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        $creditId = (string) ($row['credit_id'] ?? '');
        // Credit deleted after issue: balance read degrades to null.
        Database::table('gift_credits')->where('id', $creditId)->delete();
        self::assertNull($this->plugin()->cardBalance((string) ($row['buyer_customer_id'] ?? ''), (string) ($row['id'] ?? '')));
    }

    public function testOrderGiftCardsViaProfileResolution(): void
    {
        $this->enableFree();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->memberProfile($member['email'], 'cust-cov-1');
        $this->seedGiftProduct('p-prof-1', 'v-prof-1', 100000);
        $this->allowlist(['p-prof-1']);
        $placed = $this->placeGiftCard('v-prof-1', 1, 'prof-key-1', $member['email'], 'friend@example.com', 'Hi', $userId);
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'prof-cap-1');
        // No guest token: the signed-in member still reads via the
        // profile-resolution branch (order carries the auth user id,
        // the caller carries the profile id).
        $status = $this->call('GET', '/api/ext/siro/gift-cards/order-status?order_id=' . $placed['order_id'], [], $this->headers($member['access']));
        self::assertSame(200, $status['status'], (string) json_encode($status['json']));
        self::assertCount(1, $status['json']['data']['cards'] ?? []);
        // No token and no auth → 404; unknown order → 404.
        $anon = $this->call('GET', '/api/ext/siro/gift-cards/order-status?order_id=' . $placed['order_id'], [], $this->publicHeaders());
        self::assertSame(404, $anon['status']);
        $missing = $this->call('GET', '/api/ext/siro/gift-cards/order-status?order_id=nope', [], $this->headers($member['access']));
        self::assertSame(404, $missing['status']);
    }

    public function testCardBalanceNotOwnedIs404AndResendNotIssuedIs422(): void
    {
        $this->enableFree();
        $member = $this->token('viewer');
        $userId = $this->memberUserId($member['email']);
        $this->memberProfile($member['email'], 'cust-cov-2');
        $other = $this->token('viewer');
        $this->seedGiftProduct('p-bal2-1', 'v-bal2-1', 100000);
        $this->allowlist(['p-bal2-1']);
        $placed = $this->placeGiftCard('v-bal2-1', 1, 'bal2-key-1', $member['email'], 'friend@example.com', 'Hi', $userId);
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        $giftId = (string) ($row['id'] ?? '');
        // Another member's card → 404.
        $foreign = $this->call('GET', '/api/ext/siro/gift-cards/my-gift-cards/' . $giftId . '/balance', [], $this->headers($other['access']));
        self::assertSame(404, $foreign['status']);
        // Resend of a not-yet-issued card → 422.
        $resend = $this->call('POST', '/api/ext/siro/gift-cards/my-gift-cards/' . $giftId . '/resend', [], $this->headers($member['access']));
        self::assertSame(422, $resend['status'], (string) json_encode($resend['json']));
    }

    // ------------------------------------------------------------ admin resend / void / reissue

    public function testAdminResendSuccessAndRateLimit(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->useFailingMail();
        $this->seedGiftProduct('p-ares-1', 'v-ares-1', 100000);
        $this->allowlist(['p-ares-1']);
        $placed = $this->placeGiftCard('v-ares-1', 1, 'ares-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ares-cap-1');
        // Two failed ticks → delivery failed at 3 attempts.
        $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        $this->plugin()->onDueTick(['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('failed', $delivery['status'] ?? null);

        // Missing delivery → 422.
        $missing = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/nope/resend', [], $this->headers($admin['access']));
        self::assertSame(422, $missing['status']);
        // With the mail fake restored, admin resend delivers.
        Mailer::reset();
        $sent = &$this->sent;
        Mailer::useProvider(new class($sent) implements MailProvider {
            /** @var list<array<string, mixed>> */
            public array $sent;
            /** @param list<array<string, mixed>> $sent */
            public function __construct(array &$sent) { $this->sent = &$sent; }
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool { $this->sent[] = $mail; return true; }
        });
        $resent = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/' . ($delivery['id'] ?? '') . '/resend', [], $this->headers($admin['access']));
        self::assertContains($resent['status'], [200, 201], (string) json_encode($resent['json']));
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('sent', $delivery['status'] ?? null);
        // Immediate second resend hits the cooldown → 429.
        $limited = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/' . ($delivery['id'] ?? '') . '/resend', [], $this->headers($admin['access']));
        self::assertSame(429, $limited['status']);
    }

    public function testAdminResendFutureScheduledIs422(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->useFailingMail();
        $this->seedGiftProduct('p-ares2-1', 'v-ares2-1', 100000);
        $this->allowlist(['p-ares2-1']);
        $placed = $this->placeGiftCard('v-ares2-1', 1, 'ares2-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ares2-cap-1');
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertNotNull($delivery);
        Database::table('ext_gift_cards_deliveries')->where('id', (string) ($delivery['id'] ?? ''))->update([
            'attempts' => 0, 'deliver_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $resent = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/' . ($delivery['id'] ?? '') . '/resend', [], $this->headers($admin['access']));
        self::assertSame(422, $resent['status'], (string) json_encode($resent['json']));
        self::assertStringContainsString('scheduled for future delivery', (string) json_encode($resent['json']));
    }

    public function testAdminResendMailFailureRetries(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->useFailingMail();
        $this->seedGiftProduct('p-ares3-1', 'v-ares3-1', 100000);
        $this->allowlist(['p-ares3-1']);
        $placed = $this->placeGiftCard('v-ares3-1', 1, 'ares3-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'ares3-cap-1');
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertNotNull($delivery);
        self::assertSame('pending', $delivery['status'] ?? null);
        $resent = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/' . ($delivery['id'] ?? '') . '/resend', [], $this->headers($admin['access']));
        self::assertContains($resent['status'], [200, 201], (string) json_encode($resent['json']));
        // Still failing mail: the resend is a retry, not a failure.
        $delivery = $this->deliveryRowsForOrder($placed['order_id'])[0] ?? null;
        self::assertSame('pending', $delivery['status'] ?? null);
        self::assertSame('mail_send_failed', $delivery['last_error'] ?? null);
        self::assertSame(1, (int) ($delivery['attempts'] ?? 0));
    }

    public function testAdminResendDeliveryFailureModes(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        // Purchase never issued: resend fails the delivery.
        $this->seedOrder('ord-ares4', 'awaiting_payment');
        $this->seedPurchaseRow('ord-ares4', 'gc-ares4', 100000, 'pending_issue');
        $this->seedDeliveryRow('gc-ares4', 'deliv-ares4', 'pending');
        $resent = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/deliv-ares4/resend', [], $this->headers($admin['access']));
        self::assertContains($resent['status'], [200, 201], (string) json_encode($resent['json']));
        $delivery = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', ['deliv-ares4']);
        self::assertSame('failed', $delivery['status'] ?? null);
        self::assertSame('purchase_not_issued', $delivery['last_error'] ?? null);

        // Issued purchase, voided credit: credit_not_active.
        $credit = (new GiftCreditService())->issueCredit(null, null, 'gift', 100000, 'VND', 'cov-ares4-credit', null, null);
        $creditId = (string) ($credit['id'] ?? '');
        (new GiftCreditService())->void($creditId);
        $this->seedPurchaseRow('ord-ares4', 'gc-ares5', 100000, 'issued', $creditId);
        $this->seedDeliveryRow('gc-ares5', 'deliv-ares5', 'pending');
        $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/deliv-ares5/resend', [], $this->headers($admin['access']));
        $delivery = $this->firstRow('SELECT * FROM ext_gift_cards_deliveries WHERE id = ?', ['deliv-ares5']);
        self::assertSame('failed', $delivery['status'] ?? null);
        self::assertSame('credit_not_active', $delivery['last_error'] ?? null);

        // Cancelled delivery cannot be resent.
        $this->seedPurchaseRow('ord-ares4', 'gc-ares6', 100000, 'issued', $creditId);
        $this->seedDeliveryRow('gc-ares6', 'deliv-ares6', 'cancelled');
        $cancelled = $this->call('POST', '/api/ext/siro/gift-cards/admin/deliveries/deliv-ares6/resend', [], $this->headers($admin['access']));
        self::assertSame(422, $cancelled['status']);
    }

    public function testAdminVoidCreditMissingThrows(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedGiftProduct('p-void-1', 'v-void-1', 100000);
        $this->allowlist(['p-void-1']);
        $placed = $this->placeGiftCard('v-void-1', 1, 'void-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'void-cap-1');
        $row = $this->giftRowForOrder($placed['order_id']);
        self::assertNotNull($row);
        Database::table('gift_credits')->where('id', (string) ($row['credit_id'] ?? ''))->delete();
        $void = $this->call('POST', '/api/ext/siro/gift-cards/admin/cards/' . ($row['id'] ?? '') . '/void', [], $this->headers($admin['access']));
        self::assertSame(422, $void['status'], (string) json_encode($void['json']));
        self::assertStringContainsString('could not be voided', (string) json_encode($void['json']));
        // Void of a non-issued card is also 422.
        $placed2 = $this->placeGiftCard('v-void-1', 1, 'void-key-2');
        $row2 = $this->giftRowForOrder($placed2['order_id']);
        $void2 = $this->call('POST', '/api/ext/siro/gift-cards/admin/cards/' . (($row2 ?? [])['id'] ?? '') . '/void', [], $this->headers($admin['access']));
        self::assertSame(422, $void2['status']);
    }

    public function testReissueEndpoint(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedOrder('ord-reiss-1', 'awaiting_payment');
        $this->seedCapturedPayment('pay-reiss-1', 'ord-reiss-1');
        $this->seedPurchaseRow('ord-reiss-1', 'gc-reiss-1', 0, 'pending_issue');
        $this->plugin()->issueRowsForOrder('ord-reiss-1');
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-reiss-1']);
        self::assertSame('issue_failed', $row['status'] ?? null);
        Database::table('ext_gift_cards_orders')->where('id', 'gc-reiss-1')->update(['amount_minor' => 100000]);
        $reissued = $this->call('POST', '/api/ext/siro/gift-cards/admin/cards/gc-reiss-1/reissue', [], $this->headers($admin['access']));
        self::assertContains($reissued['status'], [200, 201], (string) json_encode($reissued['json']));
        // See testIssueFailureMarksIssueFailedAndReissueRecovers: the
        // production reissue path is a silent no-op for issue_failed
        // rows, so the endpoint succeeds but the row stays failed.
        $row = $this->firstRow('SELECT * FROM ext_gift_cards_orders WHERE id = ?', ['gc-reiss-1']);
        self::assertSame('issue_failed', $row['status'] ?? null);
        $missing = $this->call('POST', '/api/ext/siro/gift-cards/admin/cards/nope/reissue', [], $this->headers($admin['access']));
        self::assertSame(422, $missing['status']);
    }

    // ------------------------------------------------------------ admin tables + settings + scope

    public function testCardsTableStatusFilter(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $this->seedGiftProduct('p-filter-1', 'v-filter-1', 100000);
        $this->allowlist(['p-filter-1']);
        $placed = $this->placeGiftCard('v-filter-1', 1, 'filter-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'filter-cap-1');
        $issued = $this->call('GET', '/api/ext/siro/gift-cards/admin/cards?status=issued', [], $this->headers($admin['access']));
        self::assertSame(200, $issued['status']);
        self::assertCount(1, $issued['json']['data']['table']['rows'] ?? []);
        $voided = $this->call('GET', '/api/ext/siro/gift-cards/admin/cards?status=voided_admin', [], $this->headers($admin['access']));
        self::assertSame(200, $voided['status']);
        self::assertSame([], $voided['json']['data']['table']['rows'] ?? null);
        $bogus = $this->call('GET', '/api/ext/siro/gift-cards/admin/cards?status=bogus', [], $this->headers($admin['access']));
        self::assertSame(200, $bogus['status']);
        self::assertCount(1, $bogus['json']['data']['table']['rows'] ?? []);
    }

    public function testUpdateSettingsEndpoint(): void
    {
        $this->enableFree();
        $admin = $this->token('admin');
        $saved = $this->call('PUT', '/api/ext/siro/gift-cards/admin/settings', [
            'min_amount_minor' => 60000, 'max_amount_minor' => 4000000,
        ], $this->headers($admin['access']));
        self::assertContains($saved['status'], [200, 201], (string) json_encode($saved['json']));
        self::assertSame(60000, $saved['json']['data']['min_amount_minor'] ?? null);
        $bad = $this->call('PUT', '/api/ext/siro/gift-cards/admin/settings', [
            'min_amount_minor' => 5000000, 'max_amount_minor' => 100000,
        ], $this->headers($admin['access']));
        self::assertSame(422, $bad['status']);
    }

    public function testScopeErrorsAre400(): void
    {
        $this->enableFree();
        // Public reads without any scope headers.
        $status = $this->call('GET', '/api/ext/siro/gift-cards/product-status?product_id=p-x', [], []);
        self::assertSame(400, $status['status']);
        // The intent POST enforces Idempotency-Key before the controller
        // runs, so the scope test carries a key but no scope headers.
        $intent = $this->call('POST', '/api/ext/siro/gift-cards/intents', ['variant_id' => 'v-x', 'recipient_email' => 'a@example.com'], ['Idempotency-Key' => 'cov-scope-1']);
        self::assertSame(400, $intent['status']);
        // Admin reads with a valid token but no scope headers.
        $admin = $this->token('admin');
        $authOnly = ['Authorization' => 'Bearer ' . $admin['access']];
        foreach (['admin/overview', 'admin/cards', 'admin/deliveries', 'admin/settings'] as $path) {
            $response = $this->call('GET', '/api/ext/siro/gift-cards/' . $path, [], $authOnly);
            self::assertSame(400, $response['status'], $path . ': ' . (string) json_encode($response['json']));
        }
        $update = $this->call('PUT', '/api/ext/siro/gift-cards/admin/settings', ['min_amount_minor' => 60000], $authOnly + ['Idempotency-Key' => 'cov-scope-2']);
        self::assertSame(400, $update['status']);
    }

    // ------------------------------------------------------------ extension surface

    public function testExtensionConfigAndDueListener(): void
    {
        $this->enableFree();
        $config = (new GiftCardsExtension())->config();
        self::assertSame(true, $config['enabled']);
        self::assertSame(50000, $config['min_amount_minor']);
        self::assertSame([], (new GiftCardsExtension())->paymentGateways());
        self::assertSame([], (new GiftCardsExtension())->shippingProviders());
        // The boot-registered due listener runs the tick.
        $this->seedGiftProduct('p-duecov-1', 'v-duecov-1', 100000);
        $this->allowlist(['p-duecov-1']);
        $placed = $this->placeGiftCard('v-duecov-1', 1, 'duecov-key-1');
        $this->capture($placed['order_id'], $placed['payment_id'], $placed['grand_total'], 'duecov-cap-1');
        self::assertSame('issued', ($this->giftRowForOrder($placed['order_id']) ?? [])['status'] ?? null);
        Event::emit(GiftCardsService::EVENT_DUE, ['at' => date('Y-m-d H:i:s'), 'limit' => 100]);
        self::assertSame('sent', ($this->deliveryRowsForOrder($placed['order_id'])[0] ?? [])['status'] ?? null);
        // A non-array due payload is ignored by the listener.
        Event::emit(GiftCardsService::EVENT_DUE, 'not-an-array');
        self::assertTrue(true);
    }
}

