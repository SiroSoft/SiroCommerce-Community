<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\LoyaltyPoints\Extension as LoyaltyPointsExtension;
use App\Extensions\Siro\LoyaltyPoints\LoyaltyPointsService;
use App\Models\Customer;
use App\Models\Extension;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Order;
use App\Models\Payment;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Order\Application\OrderManager;
use App\Modules\Payment\Application\PaymentCommandService;
use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Platform\Infrastructure\CodPaymentProvider;
use App\Modules\Platform\Infrastructure\CouponStoreAdapter;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Modules\Platform\Infrastructure\OrderAdminAdapter;
use App\Modules\Platform\Infrastructure\OrderCommandAdapter;
use App\Modules\Platform\Infrastructure\PaymentStoreAdapter;
use App\Modules\Platform\Infrastructure\PromotionStoreAdapter;
use App\Modules\Platform\Infrastructure\V2SideEffectRepository;
use App\Modules\Promotion\Application\PromotionService;
use App\Repositories\CouponRepository;
use App\Repositories\OrderRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use App\Contracts\CodPaymentGateway;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Batch 2 C1 — Loyalty Points free package (siro/loyalty-points).
 * Spec §14.1 tests 1–26 + RULE-E10 matrix rows 1–8.
 */
final class ExtensionLoyaltyPointsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

    private ?string $packedZip = null;

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(LoyaltyPointsExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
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
     * @param array<string, mixed> $query
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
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

    /** @return array{access: string, email: string} */
    private function tokenFor(string $email, string $role = 'viewer'): array
    {
        $auth = new AuthService(new \App\Modules\Platform\Infrastructure\UserStoreAdapter(new \App\Repositories\UserRepository()));
        $auth->register(['name' => 'Test', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'email' => $email];
    }

    /** @return array{access: string, email: string} */
    private function adminToken(): array
    {
        return $this->tokenFor('loyalty-admin-' . bin2hex(random_bytes(4)) . '@test.local', 'admin');
    }

    /** @return array{access: string, email: string} */
    private function ownerToken(): array
    {
        return $this->tokenFor('loyalty-owner-' . bin2hex(random_bytes(4)) . '@test.local', 'owner');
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
            'Idempotency-Key' => $idempotencyKey ?? ('loyalty-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> */
    private function publicHeaders(): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
        ];
    }

    private function enableLoyalty(): void
    {
        $service = $this->service();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new LoyaltyPointsExtension())->manifest()));
        $service->enable(LoyaltyPointsExtension::id());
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

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'en', 'VND');
    }

    private function engagement(): CustomerEngagementService
    {
        return new CustomerEngagementService();
    }

    private function plugin(): LoyaltyPointsService
    {
        return new LoyaltyPointsService();
    }

    private function seedCustomer(string $id, string $email): void
    {
        Customer::create(['id' => $id, 'email' => $email, 'name' => 'Loyalty Test', 'created_at' => date('Y-m-d H:i:s')]);
    }

    private function seedCart(string $id, string $customerId, string $currency = 'VND'): void
    {
        $now = date('Y-m-d H:i:s');
        Database::table('carts')->insert([
            'id' => $id, 'customer_id' => $customerId, 'currency' => $currency, 'state' => 'open',
            'expires_at' => date('Y-m-d H:i:s', time() + 86400), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function seedCartLine(string $cartId, string $lineId, int $unitPriceMinor, int $qty = 1): void
    {
        Database::table('cart_lines')->insert([
            'id' => $lineId, 'cart_id' => $cartId, 'variant_id' => 'variant-' . $lineId,
            'qty' => $qty, 'unit_price_minor' => $unitPriceMinor,
        ]);
    }

    private function settledOrder(string $customer, string $orderId, int $totalMinor, string $state = 'delivered', ?string $evidenceJson = null): void
    {
        Order::create([
            'id' => $orderId, 'number' => strtoupper($orderId), 'customer_id' => $customer, 'currency' => 'VND',
            'subtotal_minor' => $totalMinor, 'grand_total_minor' => $totalMinor, 'state' => $state,
            'store_id' => 'default', 'channel_id' => 'web',
            'promotion_evidence_json' => $evidenceJson,
            'idempotency_key' => $orderId . '-key',
        ]);
        $this->payment($orderId, 'captured', $totalMinor);
    }

    private function payment(string $orderId, string $state, int $amountMinor = 10000): void
    {
        Payment::create([
            'id' => $orderId . '-payment', 'order_id' => $orderId, 'provider' => 'cod', 'amount_minor' => $amountMinor,
            'currency' => 'VND', 'state' => $state,
            'captured_amount_minor' => $state === 'captured' ? $amountMinor : 0,
            'idempotency_key' => $orderId . '-payment-key',
        ]);
    }

    private function emitPaymentCaptured(string $orderId): void
    {
        Event::emit('payment.captured', ['order_id' => $orderId, 'payment_id' => $orderId . '-payment']);
    }

    /** @param array<string, mixed> $evidence */
    private function emitOrderPlaced(string $orderId, string $cartId, string $customerId): void
    {
        Event::emit('order.placed', ['order_id' => $orderId, 'cart_id' => $cartId, 'customer_id' => $customerId, 'total_minor' => 0]);
    }

    private function balance(string $customer): int
    {
        return (int) ($this->engagement()->loyalty($customer)['balance_points'] ?? 0);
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

    private function orderAdminService(): OrderAdminService
    {
        return new OrderAdminService(
            new OrderAdminAdapter(new OrderRepository()),
            new OrderManager(new OrderCommandAdapter(new OrderRepository())),
            new PaymentOperationService(new V2SideEffectRepository()),
            new CodPaymentProvider(new CodPaymentGateway()),
            new CustomerEngagementService()
        );
    }

    private function coupons(): CouponService
    {
        return new CouponService(new CouponStoreAdapter(new CouponRepository()));
    }

    /** @return array{status: int, json: mixed} */
    private function burnAs(string $access, string $cartId, int $points, ?string $key = null, ?string $cartToken = null): array
    {
        $headers = $this->headers($access, $key);
        if ($cartToken !== null && $cartToken !== '') $headers['X-Cart-Token'] = $cartToken;
        return $this->call('POST', '/api/ext/siro/loyalty-points/burn', ['cart_id' => $cartId, 'points' => $points], $headers);
    }

    // ------------------------------------------------------------ RULE-E10 #1

    public function testManifestValidAndBadManifestRejected(): void
    {
        self::assertContains(LoyaltyPointsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new LoyaltyPointsExtension())->manifest();
        self::assertSame('siro/loyalty-points', $manifest['id']);
        self::assertSame('1.0.0', $manifest['version']);
        self::assertSame(['loyalty-points:read', 'loyalty-points:manage', 'coupon:create'], $manifest['capabilities']);
        self::assertSame(['loyalty-points:manage', 'coupon:create'], $manifest['permissions']);
        self::assertSame('migrations/20261127000001_create_ext_loyalty_settings.php', $manifest['migrations'][0]);
        self::assertSame('migrations/20261127000002_create_ext_loyalty_redemptions.php', $manifest['migrations'][1]);
        self::assertSame(['my-account', 'pdp.below-atc', 'cart', 'checkout', 'order-status'], $manifest['slots']['storefront']);
        self::assertSame('admin/overview', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/redemptions', $manifest['admin']['panels'][1]['endpoint']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][2]['endpoint']);
        self::assertArrayNotHasKey('requires_extensions', $manifest);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/LoyaltyPoints/manifest.json');
        self::assertIsString($raw);
        $json = json_decode($raw, true);
        self::assertIsArray($json);
        self::assertSame('siro.extension/2', $json['schema'] ?? null);
        self::assertSame('App\\Extensions\\Siro\\LoyaltyPoints\\Extension', $json['provider'] ?? null);
        self::assertSame('^0.3', $json['requires']['commerce'] ?? null);
        self::assertSame('^1.0', $json['requires']['core'] ?? null);
        self::assertSame(10, $json['config']['points_value_minor'] ?? null);

        try {
            ExtensionManifest::fromArray([
                'id' => 'siro/loyalty-points', 'version' => '1.0.0',
                'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
                'permissions' => ['loyalty-points:manage'],
                'admin' => ['label' => 'Loyalty points', 'section' => 'Growth', 'panels' => [
                    ['key' => 'overview', 'title' => 'Overview', 'type' => 'stats', 'endpoint' => 'admin/overview', 'permission' => 'loyalty-points:read'],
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
            'id' => 'siro/loyalty-points', 'version' => '1.0.0',
            'requires' => ['core' => '^99.0', 'commerce' => '^0.1'],
            'capabilities' => [], 'permissions' => [],
        ]));
    }

    // ------------------------------------------------------------ accrual (spec §14.1 tests 1–8)

    public function testAccrualOnPaymentCapturedCreditsOncePerOrder(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-1', 'acc-1@test.local');
        $this->settledOrder('acc-1', 'acc-order-1', 10000, 'delivered');

        $this->emitPaymentCaptured('acc-order-1');
        self::assertSame(100, $this->balance('acc-1'));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'earn' AND order_id = ?", ['acc-1', 'acc-order-1']));
    }

    public function testDuplicatePaymentCapturedDoesNotDoubleCredit(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-2', 'acc-2@test.local');
        $this->settledOrder('acc-2', 'acc-order-2', 10000, 'delivered');

        $this->emitPaymentCaptured('acc-order-2');
        $this->emitPaymentCaptured('acc-order-2');
        $this->emitPaymentCaptured('acc-order-2');
        self::assertSame(100, $this->balance('acc-2'));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'earn'", ['acc-2']));
    }

    public function testGuestOrderAccruesNothingAndBreaksNothing(): void
    {
        $this->enableLoyalty();
        // Guest order: no customer_id at all.
        Order::create([
            'id' => 'guest-order-1', 'number' => 'GUEST-1', 'customer_id' => null, 'guest_email' => 'guest@test.local',
            'currency' => 'VND', 'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'delivered',
            'store_id' => 'default', 'channel_id' => 'web', 'idempotency_key' => 'guest-order-1-key',
        ]);
        $this->payment('guest-order-1', 'captured');
        $this->emitPaymentCaptured('guest-order-1');
        self::assertCount(0, $this->rows("SELECT * FROM loyalty_ledger WHERE order_id = ?", ['guest-order-1']));
    }

    public function testUnpaidCodOrderAccruesNothing(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-4', 'acc-4@test.local');
        Order::create([
            'id' => 'cod-order-1', 'number' => 'COD-1', 'customer_id' => 'acc-4', 'currency' => 'VND',
            'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'awaiting_payment',
            'store_id' => 'default', 'channel_id' => 'web', 'idempotency_key' => 'cod-order-1-key',
        ]);
        $this->payment('cod-order-1', 'pending');
        // A stray/early capture event for an unsettled order: the core gate
        // throws, the listener swallows, the balance is unchanged.
        $this->emitPaymentCaptured('cod-order-1');
        self::assertSame(0, $this->balance('acc-4'));
        self::assertCount(0, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ?", ['acc-4']));
    }

    public function testOrderTotalBelow100MinorEarnsNothing(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-5', 'acc-5@test.local');
        $this->settledOrder('acc-5', 'acc-order-5', 50, 'delivered');
        $this->emitPaymentCaptured('acc-order-5');
        self::assertSame(0, $this->balance('acc-5'));
    }

    public function testAutoAccrualDisabledStopsAccrualAndReEnableResumes(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-6', 'acc-6@test.local');
        $this->plugin()->saveSettings($this->scope(), ['auto_accrual_enabled' => 0]);
        $this->settledOrder('acc-6', 'acc-order-6a', 10000, 'delivered');
        $this->emitPaymentCaptured('acc-order-6a');
        self::assertSame(0, $this->balance('acc-6'));

        $this->plugin()->saveSettings($this->scope(), ['auto_accrual_enabled' => 1]);
        $this->settledOrder('acc-6', 'acc-order-6b', 10000, 'delivered');
        $this->emitPaymentCaptured('acc-order-6b');
        self::assertSame(100, $this->balance('acc-6'));
    }

    public function testAdminMarkPaidSafetyNetAccruesExactlyOnce(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-7', 'acc-7@test.local');
        Order::create([
            'id' => 'cod-order-7', 'number' => 'COD-7', 'customer_id' => 'acc-7', 'currency' => 'VND',
            'subtotal_minor' => 10000, 'grand_total_minor' => 10000, 'state' => 'awaiting_payment',
            'store_id' => 'default', 'channel_id' => 'web', 'idempotency_key' => 'cod-order-7-key',
        ]);
        $this->payment('cod-order-7', 'pending');

        $result = $this->orderAdminService()->transition('cod-order-7', 'paid', 'admin@test');
        self::assertSame('paid', $result['state']);
        self::assertSame(100, $this->balance('acc-7'));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'earn'", ['acc-7']));
    }

    public function testAccrualFailureDoesNotBreakCoreFlow(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('acc-8', 'acc-8@test.local');
        // Inactive loyalty account: core earn() throws; the listener must
        // swallow it and the capture flow must continue.
        LoyaltyAccount::create([
            'id' => Ids::new(), 'customer_id' => 'acc-8', 'balance_points' => 0,
            'state' => 'suspended', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->settledOrder('acc-8', 'acc-order-8', 10000, 'delivered');
        $this->emitPaymentCaptured('acc-order-8');
        self::assertSame(0, $this->balance('acc-8'));
        self::assertCount(0, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ?", ['acc-8']));
    }

    // ------------------------------------------------------------ refund (tests 9–11)

    public function testFullRefundAfterAccrualReversesEarnedPoints(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('ref-1', 'ref-1@test.local');
        $this->settledOrder('ref-1', 'ref-order-1', 10000, 'paid');
        $this->emitPaymentCaptured('ref-order-1');
        self::assertSame(100, $this->balance('ref-1'));

        $result = $this->orderAdminService()->refund('ref-order-1', 10000, 'admin@test', 'full refund', 'refund-full-1');
        self::assertSame('refunded', $result['state']);
        self::assertSame(0, $this->balance('ref-1'));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'refund'", ['ref-1']));
    }

    public function testPartialRefundReversesProportionally(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('ref-2', 'ref-2@test.local');
        $this->settledOrder('ref-2', 'ref-order-2', 10000, 'paid');
        $this->emitPaymentCaptured('ref-order-2');
        self::assertSame(100, $this->balance('ref-2'));

        $this->orderAdminService()->refund('ref-order-2', 5000, 'admin@test', 'half refund', 'refund-half-1');
        self::assertSame(50, $this->balance('ref-2'));
    }

    public function testBurnThenRefundNeverGoesNegative(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('ref-3@test.local');
        $this->seedCustomer('ref-3', 'ref-3@test.local');
        $this->settledOrder('ref-3', 'ref-order-3', 100000, 'paid');
        $this->emitPaymentCaptured('ref-order-3');
        self::assertSame(1000, $this->balance('ref-3'));

        // Burn 800 of the 1000 points (consume via the fallback endpoint).
        $this->seedCart('ref-cart-3', 'ref-3');
        $this->seedCartLine('ref-cart-3', 'ref-line-3', 50000, 1);
        $burn = $this->burnAs($customer['access'], 'ref-cart-3', 800, 'ref-burn-1');
        self::assertSame(201, $burn['status'], (string) json_encode($burn['json']));
        $code = (string) ($burn['json']['data']['coupon_code'] ?? '');
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$code])[0] ?? null;
        self::assertNotNull($coupon);
        $evidence = json_encode([['discount_minor' => 8000, 'coupon_id' => (string) ($coupon['id'] ?? ''), 'code' => $code]], JSON_THROW_ON_ERROR);
        Order::create([
            'id' => 'ref-order-3b', 'number' => 'REF-3B', 'customer_id' => 'ref-3', 'currency' => 'VND',
            'subtotal_minor' => 50000, 'grand_total_minor' => 42000, 'state' => 'paid',
            'store_id' => 'default', 'channel_id' => 'web',
            'promotion_evidence_json' => $evidence, 'idempotency_key' => 'ref-order-3b-key',
        ]);
        $consumed = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'ref-order-3b', 'coupon_code' => $code], $this->headers($customer['access'], 'ref-consume-1'));
        self::assertSame(200, $consumed['status'], (string) json_encode($consumed['json']));
        self::assertSame(200, $this->balance('ref-3'));

        // Full refund of the accrual order: reversal is capped at the
        // remaining 200 points; the balance never goes negative.
        $this->orderAdminService()->refund('ref-order-3', 100000, 'admin@test', 'full refund', 'refund-full-3');
        self::assertSame(0, $this->balance('ref-3'));
        self::assertGreaterThanOrEqual(0, $this->balance('ref-3'));
    }

    // ------------------------------------------------------------ burn math + coupon (tests 12–17)

    /** @return array{customer: array{access: string, email: string}, code: string, couponId: string} */
    private function burnedCustomer(string $prefix, int $orderTotalMinor, int $cartSubtotalMinor, int $points, string $cartId): array
    {
        $customer = $this->tokenFor($prefix . '@test.local');
        $this->seedCustomer($prefix, $prefix . '@test.local');
        $this->settledOrder($prefix, $prefix . '-order', $orderTotalMinor, 'delivered');
        $this->emitPaymentCaptured($prefix . '-order');
        $this->seedCart($cartId, $prefix);
        $this->seedCartLine($cartId, $cartId . '-line', $cartSubtotalMinor, 1);
        $burn = $this->burnAs($customer['access'], $cartId, $points, $prefix . '-burn-key');
        self::assertSame(201, $burn['status'], (string) json_encode($burn['json']));
        $code = (string) ($burn['json']['data']['coupon_code'] ?? '');
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$code])[0] ?? null;
        self::assertNotNull($coupon);
        return ['customer' => $customer, 'code' => $code, 'couponId' => (string) ($coupon['id'] ?? '')];
    }

    /**
     * Like burnedCustomer(), but the accrual order is stamped with the
     * member's AUTH USER id — exactly how PlaceOrderService stamps a real
     * member order — while the burn reservation is keyed to the customer
     * profile id (the production identity split, REVERIFY-REPORT §5.2).
     * @return array{customer: array{access: string, email: string}, profile: string, user: string, code: string, couponId: string}
     */
    private function burnedMember(string $prefix, int $points, string $cartId): array
    {
        $email = $prefix . '@test.local';
        $customer = $this->tokenFor($email);
        $this->seedCustomer($prefix, $email);
        $userRows = $this->rows('SELECT id FROM users WHERE email = ?', [$email]);
        $userId = (string) (int) ($userRows[0]['id'] ?? 0);
        self::assertNotSame('', $userId, 'The member user row must have an id');
        self::assertNotSame($prefix, $userId, 'Profile and user ids must differ (the production split)');
        $this->settledOrder($userId, $prefix . '-order', 100000, 'delivered');
        $this->emitPaymentCaptured($prefix . '-order');
        self::assertSame(1000, $this->balance($prefix), 'Accrual credits the profile for a user-stamped order');
        $this->seedCart($cartId, $prefix);
        $this->seedCartLine($cartId, $cartId . '-line', 50000, 1);
        $burn = $this->burnAs($customer['access'], $cartId, $points, $prefix . '-burn-key');
        self::assertSame(201, $burn['status'], (string) json_encode($burn['json']));
        $code = (string) ($burn['json']['data']['coupon_code'] ?? '');
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$code])[0] ?? null;
        self::assertNotNull($coupon);
        return ['customer' => $customer, 'profile' => $prefix, 'user' => $userId, 'code' => $code, 'couponId' => (string) ($coupon['id'] ?? '')];
    }

    public function testBurnMintsFixedSingleUseCouponAndLeavesBalanceUntouched(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-12', 100000, 50000, 1000, 'burn-cart-12');
        // Balance is 1000 (100000 / 100); the burn reserved 1000 points.
        self::assertSame(1000, $this->balance('burn-12'));

        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$setup['code']])[0];
        $rules = json_decode((string) ($coupon['rules'] ?? '{}'), true);
        self::assertIsArray($rules);
        self::assertSame('fixed', $rules['type'] ?? null);
        self::assertSame(10000, $rules['value'] ?? null);
        self::assertSame(1, $rules['usage_limit'] ?? null);
        self::assertSame('active', $coupon['state'] ?? null);
        $endsAt = strtotime((string) ($rules['ends_at'] ?? ''));
        self::assertNotFalse($endsAt);
        self::assertGreaterThan(time() + 6 * 86400, $endsAt);
        self::assertLessThanOrEqual(time() + 7 * 86400 + 60, $endsAt);

        $redemption = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$setup['code']])[0];
        self::assertSame('reserved', $redemption['state'] ?? null);
        self::assertSame(1000, (int) ($redemption['points'] ?? 0));
        self::assertSame(10000, (int) ($redemption['value_minor'] ?? 0));
        self::assertSame('loyalty-redeem:' . $setup['code'], $redemption['core_redeem_key'] ?? null);
        self::assertSame(1000, $this->balance('burn-12'), 'Redeem-on-consume: the balance is untouched at reserve time');
    }

    public function testBurnValidationRejectsOverdrawBelowMinimumAndDisabled(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('burn-13@test.local');
        $this->seedCustomer('burn-13', 'burn-13@test.local');
        $this->settledOrder('burn-13', 'burn-13-order', 100000, 'delivered');
        $this->emitPaymentCaptured('burn-13-order');
        self::assertSame(1000, $this->balance('burn-13'));
        $this->seedCart('burn-cart-13', 'burn-13');
        $this->seedCartLine('burn-cart-13', 'burn-13-line', 50000, 1);

        $overdraw = $this->burnAs($customer['access'], 'burn-cart-13', 1001, 'burn-13-over');
        self::assertSame(422, $overdraw['status'], (string) json_encode($overdraw['json']));
        $belowMin = $this->burnAs($customer['access'], 'burn-cart-13', 50, 'burn-13-min');
        self::assertSame(422, $belowMin['status'], (string) json_encode($belowMin['json']));

        $this->plugin()->saveSettings($this->scope(), ['burn_enabled' => 0]);
        $disabled = $this->burnAs($customer['access'], 'burn-cart-13', 100, 'burn-13-disabled');
        self::assertSame(422, $disabled['status'], (string) json_encode($disabled['json']));
        self::assertStringContainsString('burn_disabled', (string) json_encode($disabled['json']));
        $this->plugin()->saveSettings($this->scope(), ['burn_enabled' => 1]);
    }

    public function testBurnValueIsCappedAtCartSubtotal(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-14', 100000, 5000, 1000, 'burn-cart-14');
        $redemption = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$setup['code']])[0];
        self::assertSame(5000, (int) ($redemption['value_minor'] ?? 0));
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$setup['code']])[0];
        $rules = json_decode((string) ($coupon['rules'] ?? '{}'), true);
        self::assertSame(5000, $rules['value'] ?? null);
    }

    public function testSecondBurnOnSameCartReturnsExistingCode(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-15', 100000, 50000, 1000, 'burn-cart-15');
        $again = $this->burnAs($setup['customer']['access'], 'burn-cart-15', 500, 'burn-15-again');
        self::assertSame(201, $again['status'], (string) json_encode($again['json']));
        self::assertSame($setup['code'], $again['json']['data']['coupon_code'] ?? null);
        self::assertCount(1, $this->rows('SELECT * FROM coupons WHERE code = ?', [$setup['code']]));
        self::assertCount(1, $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE cart_id = ?', ['burn-cart-15']));
    }

    public function testCouponAndPromotionStackInQuote(): void
    {
        $this->enableLoyalty();
        // Seed a product + variant + stock (PromotionRulesTest pattern).
        \App\Models\Category::create(['id' => 'cat-loyal', 'name' => 'Loyal', 'slug' => 'loyal', 'sort' => 0, 'is_active' => 1]);
        \App\Models\Product::create(['id' => 'p-loyal', 'name' => 'Serum', 'slug' => 'loyal-serum', 'status' => 'active', 'category_id' => 'cat-loyal']);
        $carts = new \App\Repositories\CartRepository();
        $carts->createVariant(['id' => 'v-loyal', 'product_id' => 'p-loyal', 'sku' => 'LOYAL-001', 'price_minor' => 25000]);
        (new \App\Repositories\InventoryRepository())->setOnHand('v-loyal', 20, 'test');

        $admin = $this->adminToken();
        $rule = $this->call('POST', '/api/admin/promotion-rules', ['name' => 'Loyal ten off', 'kind' => 'cart_percent', 'value' => 10], $this->headers($admin['access'], 'loyal-rule-1'));
        self::assertSame(201, $rule['status'], (string) json_encode($rule['json']));

        // Real cart via the API (2 x 25000 = 50000 subtotal).
        $cart = $this->call('POST', '/api/carts', ['currency' => 'VND'], $this->publicHeaders());
        self::assertSame(201, $cart['status'], (string) json_encode($cart['json']));
        $cartId = (string) $cart['json']['data']['id'];
        $token = (string) $cart['json']['data']['access_token'];
        $line = $this->call('POST', "/api/carts/{$cartId}/lines", ['variant_id' => 'v-loyal', 'qty' => 2], ['X-Cart-Token' => $token]);
        self::assertSame(201, $line['status'], (string) json_encode($line['json']));

        // Give the cart an owner with 1000 points, then burn 1000 pts.
        $customer = $this->tokenFor('burn-16@test.local');
        $this->seedCustomer('burn-16', 'burn-16@test.local');
        $this->settledOrder('burn-16', 'burn-16-order', 100000, 'delivered');
        $this->emitPaymentCaptured('burn-16-order');
        Database::table('carts')->where('id', $cartId)->update(['customer_id' => 'burn-16']);
        $burn = $this->burnAs($customer['access'], $cartId, 1000, 'burn-16-key');
        self::assertSame(201, $burn['status'], (string) json_encode($burn['json']));
        $code = (string) ($burn['json']['data']['coupon_code'] ?? '');

        // Quote with the points coupon: BOTH discounts must apply (V9).
        $quote = $this->call('GET', "/api/carts/{$cartId}/quote", [], ['X-Cart-Token' => $token], ['coupon' => $code]);
        self::assertSame(200, $quote['status'], (string) json_encode($quote['json']));
        self::assertSame(50000, (int) ($quote['json']['data']['subtotal_minor'] ?? 0));
        self::assertSame(10000, (int) ($quote['json']['data']['discount_minor'] ?? 0), 'Points coupon discount');
        self::assertSame(4000, (int) ($quote['json']['data']['promotion_discount'] ?? 0), 'Promotion rule runs on the coupon-reduced base (40000 x 10%)');
    }

    public function testSameCodeCannotBeUsedForASecondOrder(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-17', 100000, 50000, 400, 'burn-cart-17');
        $code = $setup['code'];
        $couponId = $setup['couponId'];

        // Simulate the first order consuming the coupon at place time.
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $couponId, 'code' => $code]], JSON_THROW_ON_ERROR);
        $this->settledOrder('burn-17', 'burn-17-order-1', 50000, 'paid', $evidence);
        $promotions = new PromotionService(new PromotionStoreAdapter(), new PromotionStoreAdapter());
        $promotions->reserveUsage($couponId, 'burn-17-order-1', 4000);
        $promotions->commitUsage('burn-17-order-1');
        $this->emitOrderPlaced('burn-17-order-1', 'burn-cart-17', 'burn-17');
        self::assertSame(600, $this->balance('burn-17'));

        // Core usage accounting now rejects the code for a second order.
        $preview = $promotions->preview($code, 50000, 'VND', [], []);
        self::assertSame('Promotion usage limit reached', $preview['error'] ?? null);
    }

    // ------------------------------------------------------------ consume (tests 18–21)

    public function testOrderPlacedWithPointsCouponConsumesExactlyOnce(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-18', 100000, 50000, 400, 'burn-cart-18');
        $code = $setup['code'];
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $code]], JSON_THROW_ON_ERROR);
        $this->settledOrder('burn-18', 'burn-18-order-1', 50000, 'paid', $evidence);

        $this->emitOrderPlaced('burn-18-order-1', 'burn-cart-18', 'burn-18');
        self::assertSame(600, $this->balance('burn-18'));
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('consumed', $row['state'] ?? null);
        self::assertSame('burn-18-order-1', $row['order_id'] ?? null);
        self::assertNotNull($row['consumed_at'] ?? null);
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", ['burn-18']));

        // A replayed order.placed is a no-op success, not a second debit.
        $this->emitOrderPlaced('burn-18-order-1', 'burn-cart-18', 'burn-18');
        self::assertSame(600, $this->balance('burn-18'));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", ['burn-18']));
    }

    public function testConsumeFallbackDebitsOnceAcrossCartsAndReplaysSafe(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-19', 100000, 50000, 400, 'burn-cart-19');
        $code = $setup['code'];
        $customer = $setup['customer'];

        // The code was used in a DIFFERENT cart (cross-cart case).
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $code]], JSON_THROW_ON_ERROR);
        $this->settledOrder('burn-19', 'burn-19-order-2', 50000, 'paid', $evidence);

        $first = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'burn-19-order-2', 'coupon_code' => $code], $this->headers($customer['access'], 'burn-19-consume-1'));
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        self::assertSame(600, $this->balance('burn-19'));

        // Double-click / retry: no-op success, no second debit.
        $second = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'burn-19-order-2', 'coupon_code' => $code], $this->headers($customer['access'], 'burn-19-consume-2'));
        self::assertSame(200, $second['status'], (string) json_encode($second['json']));
        self::assertSame(600, $this->balance('burn-19'));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", ['burn-19']));
    }

    /**
     * Consume identity gap (REVERIFY-REPORT §5.2): the placed order is
     * stamped with the member's user id while the reservation is keyed to
     * the profile id. The order.placed primary path must resolve the stamp
     * and debit the profile — before this fix the lookup silently missed
     * and the shopper kept both the discount and the points.
     */
    public function testOrderPlacedWithPointsCouponConsumesForUserStampedOrder(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedMember('burn-38', 400, 'burn-cart-38');
        $code = $setup['code'];
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $code]], JSON_THROW_ON_ERROR);
        $this->settledOrder($setup['user'], 'burn-38-order-1', 50000, 'paid', $evidence);

        $this->emitOrderPlaced('burn-38-order-1', 'burn-cart-38', $setup['user']);
        self::assertSame(600, $this->balance($setup['profile']));
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('consumed', $row['state'] ?? null);
        self::assertSame('burn-38-order-1', $row['order_id'] ?? null);
        self::assertNotNull($row['consumed_at'] ?? null);
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", [$setup['profile']]));

        // A replayed order.placed is a no-op success, not a second debit.
        $this->emitOrderPlaced('burn-38-order-1', 'burn-cart-38', $setup['user']);
        self::assertSame(600, $this->balance($setup['profile']));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", [$setup['profile']]));
    }

    /**
     * Consume identity gap (REVERIFY-REPORT §5.2), fallback path: the
     * POST /consume endpoint must no longer 422 with "Order does not
     * belong to this customer" for a member's own user-stamped order.
     */
    public function testConsumeFallbackDebitsUserStampedOrder(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedMember('burn-39', 400, 'burn-cart-39');
        $code = $setup['code'];

        // The code was used in a DIFFERENT cart (cross-cart case) on a
        // user-stamped order.
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $code]], JSON_THROW_ON_ERROR);
        $this->settledOrder($setup['user'], 'burn-39-order-2', 50000, 'paid', $evidence);

        $first = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'burn-39-order-2', 'coupon_code' => $code], $this->headers($setup['customer']['access'], 'burn-39-consume-1'));
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        self::assertSame(600, $this->balance($setup['profile']));
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('consumed', $row['state'] ?? null);
        self::assertSame('burn-39-order-2', $row['order_id'] ?? null);

        // Double-click / retry: no-op success, no second debit.
        $second = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'burn-39-order-2', 'coupon_code' => $code], $this->headers($setup['customer']['access'], 'burn-39-consume-2'));
        self::assertSame(200, $second['status'], (string) json_encode($second['json']));
        self::assertSame(600, $this->balance($setup['profile']));
        self::assertCount(1, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", [$setup['profile']]));
    }

    /**
     * The identity resolution must not open the ownership check: another
     * customer's fallback consume for a user-stamped order is still 422
     * and the reservation stays reserved.
     */
    public function testConsumeFallbackStillRejectsAnotherCustomersUserStampedOrder(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedMember('burn-40', 400, 'burn-cart-40');
        $code = $setup['code'];
        $other = $this->tokenFor('burn-40-other@test.local');
        $this->seedCustomer('burn-40-other', 'burn-40-other@test.local');

        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $code]], JSON_THROW_ON_ERROR);
        $this->settledOrder($setup['user'], 'burn-40-order-1', 50000, 'paid', $evidence);

        $refused = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'burn-40-order-1', 'coupon_code' => $code], $this->headers($other['access'], 'burn-40-consume-1'));
        self::assertSame(422, $refused['status'], (string) json_encode($refused['json']));
        self::assertSame(1000, $this->balance($setup['profile']));
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('reserved', $row['state'] ?? null);
        self::assertCount(0, $this->rows("SELECT * FROM loyalty_ledger WHERE customer_id = ? AND operation = 'redeem'", [$setup['profile']]));
    }

    public function testOrderPlacedWithoutCouponDebitsNothingAndVoidKeepsPoints(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-20', 100000, 50000, 400, 'burn-cart-20');
        $code = $setup['code'];
        $customer = $setup['customer'];

        // Order placed from the same cart WITHOUT the code (no evidence).
        $this->settledOrder('burn-20', 'burn-20-order-1', 50000, 'paid', '[]');
        $this->emitOrderPlaced('burn-20-order-1', 'burn-cart-20', 'burn-20');
        self::assertSame(1000, $this->balance('burn-20'), 'No debit when the coupon was not used');
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('reserved', $row['state'] ?? null);

        // The fallback endpoint also refuses: the coupon was not used.
        $refused = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'burn-20-order-1', 'coupon_code' => $code], $this->headers($customer['access'], 'burn-20-consume-1'));
        self::assertSame(422, $refused['status'], (string) json_encode($refused['json']));
        self::assertSame(1000, $this->balance('burn-20'));

        // Void: coupon disabled, points intact.
        $void = $this->call('POST', '/api/ext/siro/loyalty-points/burn/void', ['coupon_code' => $code], $this->headers($customer['access'], 'burn-20-void-1'));
        self::assertSame(200, $void['status'], (string) json_encode($void['json']));
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('voided', $row['state'] ?? null);
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$code])[0];
        self::assertNotSame('active', $coupon['state'] ?? null);
        self::assertSame(1000, $this->balance('burn-20'));
    }

    public function testCartShrinkVoidAndReissueAtCorrectedValue(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('burn-21', 100000, 5000, 1000, 'burn-cart-21');
        $code = $setup['code'];
        $customer = $setup['customer'];
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame(5000, (int) ($row['value_minor'] ?? 0));

        // The cart shrank to 2000 minor: void the stale reservation and
        // re-issue at the corrected value (the checkout component's
        // re-validation path, §3.2).
        Database::table('cart_lines')->where('cart_id', 'burn-cart-21')->update(['unit_price_minor' => 2000]);
        $void = $this->call('POST', '/api/ext/siro/loyalty-points/burn/void', ['coupon_code' => $code], $this->headers($customer['access'], 'burn-21-void-1'));
        self::assertSame(200, $void['status'], (string) json_encode($void['json']));
        $reissue = $this->burnAs($customer['access'], 'burn-cart-21', 1000, 'burn-21-reissue');
        self::assertSame(201, $reissue['status'], (string) json_encode($reissue['json']));
        self::assertNotSame($code, $reissue['json']['data']['coupon_code'] ?? null);
        self::assertSame(2000, (int) ($reissue['json']['data']['value_minor'] ?? 0));
        self::assertSame(1000, $this->balance('burn-21'), 'Points are never debited on the void/re-issue path');
    }

    public function testGuestCartBurnWithValidTokenSucceeds(): void
    {
        $this->enableLoyalty();
        // Balance: settled order (100000 -> 1000 pts) for the profile id.
        $customer = $this->tokenFor('burn-guest-1@test.local');
        $this->seedCustomer('burn-guest-1', 'burn-guest-1@test.local');
        $this->settledOrder('burn-guest-1', 'burn-guest-1-order', 100000, 'delivered');
        $this->emitPaymentCaptured('burn-guest-1-order');
        self::assertSame(1000, $this->balance('burn-guest-1'));

        // Real guest cart via the API: customer_id is null (unclaimed cart
        // is the production shape — member attribution happens at place
        // time, never on the cart). The cart access token is the ownership
        // proof the burn endpoint requires.
        $cart = $this->call('POST', '/api/carts', ['currency' => 'VND'], $this->publicHeaders());
        self::assertSame(201, $cart['status'], (string) json_encode($cart['json']));
        $cartId = (string) $cart['json']['data']['id'];
        $token = (string) $cart['json']['data']['access_token'];
        $this->seedCartLine($cartId, 'guest-line-1', 50000, 1);

        $burn = $this->burnAs($customer['access'], $cartId, 500, 'burn-guest-1-key', $token);
        self::assertSame(201, $burn['status'], (string) json_encode($burn['json']));
        self::assertNotEmpty($burn['json']['data']['coupon_code'] ?? null);
        self::assertSame(5000, (int) ($burn['json']['data']['value_minor'] ?? 0));
        self::assertSame(1000, $this->balance('burn-guest-1'), 'Balance is untouched at reserve');
    }

    public function testGuestCartBurnWithoutTokenIsRejected(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('burn-guest-2@test.local');
        $this->seedCustomer('burn-guest-2', 'burn-guest-2@test.local');
        $this->settledOrder('burn-guest-2', 'burn-guest-2-order', 100000, 'delivered');
        $this->emitPaymentCaptured('burn-guest-2-order');

        $cart = $this->call('POST', '/api/carts', ['currency' => 'VND'], $this->publicHeaders());
        self::assertSame(201, $cart['status'], (string) json_encode($cart['json']));
        $cartId = (string) $cart['json']['data']['id'];
        $this->seedCartLine($cartId, 'guest-line-2', 50000, 1);

        $burn = $this->burnAs($customer['access'], $cartId, 500, 'burn-guest-2-key');
        self::assertSame(422, $burn['status'], (string) json_encode($burn['json']));
        self::assertSame([], $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE cart_id = ?', [$cartId]));
    }

    public function testCartOwnedByAnotherCustomerIsRejectedEvenWithToken(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('burn-other-1@test.local');
        $this->seedCustomer('burn-other-1', 'burn-other-1@test.local');
        $this->settledOrder('burn-other-1', 'burn-other-1-order', 100000, 'delivered');
        $this->emitPaymentCaptured('burn-other-1-order');
        $this->seedCustomer('burn-other-2', 'burn-other-2@test.local');
        $this->seedCart('burn-cart-other', 'burn-other-2');
        $this->seedCartLine('burn-cart-other', 'burn-cart-other-line', 50000, 1);

        $burn = $this->burnAs($customer['access'], 'burn-cart-other', 500, 'burn-other-1-key', 'any-token');
        self::assertSame(422, $burn['status'], (string) json_encode($burn['json']));
        self::assertSame([], $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE cart_id = ?', ['burn-cart-other']));
    }

    // ------------------------------------------------------------ history + settings (tests 22–23)

    public function testHistoryEndpointReturnsOwnRowsNewestFirst(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('hist-1@test.local');
        $other = $this->tokenFor('hist-2@test.local');
        $this->seedCustomer('hist-1', 'hist-1@test.local');
        $this->seedCustomer('hist-2', 'hist-2@test.local');
        $this->settledOrder('hist-1', 'hist-order-1', 10000, 'delivered');
        $this->emitPaymentCaptured('hist-order-1');
        // Core history() orders by created_at (1-second resolution) with a
        // random-id tiebreak, so same-second rows have no defined order
        // (W0 LoyaltyContractTest pattern): backdate the earn row so the
        // newest-first assertion is deterministic.
        Database::table('loyalty_ledger')->where('customer_id', 'hist-1')->where('operation', 'earn')->update(['created_at' => date('Y-m-d H:i:s', time() - 60)]);
        $this->engagement()->redeem('hist-1', 30, 'hist-redeem-1');

        $page = $this->call('GET', '/api/ext/siro/loyalty-points/history', [], $this->headers($customer['access']), ['limit' => 10, 'offset' => 0]);
        self::assertSame(200, $page['status'], (string) json_encode($page['json']));
        $rows = $page['json']['data']['history'] ?? null;
        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        self::assertSame('redeem', $rows[0]['operation'] ?? null);
        self::assertSame(-30, $rows[0]['points'] ?? null);
        self::assertSame('earn', $rows[1]['operation'] ?? null);
        self::assertSame(100, $rows[1]['points'] ?? null);
        self::assertNotEmpty($rows[1]['expires_at'] ?? null);
        self::assertArrayNotHasKey('idempotency_key', $rows[0]);

        $one = $this->call('GET', '/api/ext/siro/loyalty-points/history', [], $this->headers($customer['access']), ['limit' => 1, 'offset' => 1]);
        self::assertCount(1, $one['json']['data']['history'] ?? []);

        // Another customer's rows are never returned.
        $otherPage = $this->call('GET', '/api/ext/siro/loyalty-points/history', [], $this->headers($other['access']));
        self::assertSame(200, $otherPage['status']);
        self::assertSame([], $otherPage['json']['data']['history'] ?? null);
    }

    public function testSettingsPutValidatesAndTakesEffectAndEarnRateIsReadOnly(): void
    {
        $this->enableLoyalty();
        $admin = $this->adminToken();

        $badValue = $this->call('PUT', '/api/ext/siro/loyalty-points/admin/settings', ['points_value_minor' => 0], $this->headers($admin['access'], 'set-bad-1'));
        self::assertSame(422, $badValue['status'], (string) json_encode($badValue['json']));
        $badDays = $this->call('PUT', '/api/ext/siro/loyalty-points/admin/settings', ['burn_coupon_valid_days' => 31], $this->headers($admin['access'], 'set-bad-2'));
        self::assertSame(422, $badDays['status']);
        // The earn rate is not a writable setting (no dead setting, §11).
        $earnRate = $this->call('PUT', '/api/ext/siro/loyalty-points/admin/settings', ['earn_rate' => 50], $this->headers($admin['access'], 'set-bad-3'));
        self::assertSame(422, $earnRate['status'], (string) json_encode($earnRate['json']));

        $ok = $this->call('PUT', '/api/ext/siro/loyalty-points/admin/settings', ['points_value_minor' => 5, 'min_burn_points' => 200], $this->headers($admin['access'], 'set-ok-1'));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertSame(5, $ok['json']['data']['points_value_minor'] ?? null);
        self::assertSame(200, $ok['json']['data']['min_burn_points'] ?? null);

        $read = $this->call('GET', '/api/ext/siro/loyalty-points/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $read['status']);
        self::assertSame(5, $read['json']['data']['points_value_minor'] ?? null);
        self::assertIsString($read['json']['data']['earn_rate'] ?? null);
        self::assertStringContainsString('core', (string) ($read['json']['data']['earn_rate'] ?? ''));

        // The new settings take effect on the next burn: 150 pts is now
        // below the 200-point minimum.
        $customer = $this->tokenFor('set-1@test.local');
        $this->seedCustomer('set-1', 'set-1@test.local');
        $this->settledOrder('set-1', 'set-order-1', 100000, 'delivered');
        $this->emitPaymentCaptured('set-order-1');
        $this->seedCart('set-cart-1', 'set-1');
        $this->seedCartLine('set-cart-1', 'set-line-1', 50000, 1);
        $rejected = $this->burnAs($customer['access'], 'set-cart-1', 150, 'set-burn-1');
        self::assertSame(422, $rejected['status'], (string) json_encode($rejected['json']));
        $accepted = $this->burnAs($customer['access'], 'set-cart-1', 200, 'set-burn-2');
        self::assertSame(201, $accepted['status'], (string) json_encode($accepted['json']));
        self::assertSame(1000, (int) ($accepted['json']['data']['value_minor'] ?? 0), '200 pts x 5 minor at the new rate');
    }

    // ------------------------------------------------------------ lifecycle (tests 25–26)

    public function testDisableStopsAccrualAndBurnVoidsReservationsKeepsPoints(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('life-25@test.local');
        $this->seedCustomer('life-25', 'life-25@test.local');
        $this->settledOrder('life-25', 'life-25-order', 100000, 'delivered');
        $this->emitPaymentCaptured('life-25-order');
        self::assertSame(1000, $this->balance('life-25'));

        $this->seedCart('life-cart-25', 'life-25');
        $this->seedCartLine('life-cart-25', 'life-25-line', 50000, 1);
        $burn = $this->burnAs($customer['access'], 'life-cart-25', 400, 'life-25-burn');
        self::assertSame(201, $burn['status']);
        $code = (string) ($burn['json']['data']['coupon_code'] ?? '');

        $service = $this->service();
        $service->disable('siro/loyalty-points');
        self::assertSame('disabled', $this->state('siro/loyalty-points'));

        // Accrual stops on capture.
        $this->settledOrder('life-25', 'life-25-order-2', 10000, 'delivered');
        $this->emitPaymentCaptured('life-25-order-2');
        self::assertSame(1000, $this->balance('life-25'));

        // Burn returns 422 (the service gate fails closed on stale routes).
        $blocked = $this->burnAs($customer['access'], 'life-cart-25', 100, 'life-25-burn-2');
        self::assertSame(422, $blocked['status'], (string) json_encode($blocked['json']));

        // The open reservation was voided and its coupon disabled.
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0];
        self::assertSame('voided', $row['state'] ?? null);
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$code])[0];
        self::assertNotSame('active', $coupon['state'] ?? null);

        // Core balance is unchanged and still readable via core endpoint.
        $loyalty = $this->call('GET', '/api/account/loyalty', [], $this->headers($customer['access']));
        self::assertSame(200, $loyalty['status'], (string) json_encode($loyalty['json']));
        self::assertSame(1000, (int) ($loyalty['json']['data']['balance_points'] ?? 0));
    }

    public function testInstallEnableDisableUninstallKeepDataReinstallReusesData(): void
    {
        $this->enableLoyalty();
        self::assertSame('enabled', $this->state('siro/loyalty-points'));
        self::assertTrue($this->tableExists('ext_loyalty_settings'));
        self::assertTrue($this->tableExists('ext_loyalty_redemptions'));

        $customer = $this->tokenFor('life-26@test.local');
        $this->seedCustomer('life-26', 'life-26@test.local');
        $this->plugin()->saveSettings($this->scope(), ['points_value_minor' => 25]);
        $this->settledOrder('life-26', 'life-26-order', 100000, 'delivered');
        $this->emitPaymentCaptured('life-26-order');
        $this->seedCart('life-cart-26', 'life-26');
        $this->seedCartLine('life-cart-26', 'life-26-line', 50000, 1);
        $burn = $this->burnAs($customer['access'], 'life-cart-26', 400, 'life-26-burn');
        self::assertSame(201, $burn['status']);
        $code = (string) ($burn['json']['data']['coupon_code'] ?? '');
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$code])[0] ?? null;
        self::assertNotNull($coupon);
        $evidence = json_encode([['discount_minor' => 10000, 'coupon_id' => (string) ($coupon['id'] ?? ''), 'code' => $code]], JSON_THROW_ON_ERROR);
        Order::create([
            'id' => 'life-26-order-2', 'number' => 'LIFE-26-2', 'customer_id' => 'life-26', 'currency' => 'VND',
            'subtotal_minor' => 50000, 'grand_total_minor' => 40000, 'state' => 'paid',
            'store_id' => 'default', 'channel_id' => 'web',
            'promotion_evidence_json' => $evidence, 'idempotency_key' => 'life-26-order-2-key',
        ]);
        $this->emitOrderPlaced('life-26-order-2', 'life-cart-26', 'life-26');
        self::assertSame(600, $this->balance('life-26'));

        $service = $this->service();
        $service->disable('siro/loyalty-points');
        self::assertSame('disabled', $this->state('siro/loyalty-points'));
        $service->uninstall('siro/loyalty-points', false);
        self::assertSame('disabled', $this->state('siro/loyalty-points'));
        self::assertTrue($this->tableExists('ext_loyalty_settings'));
        self::assertSame(25, $this->plugin()->settings($this->scope())['points_value_minor']);
        self::assertSame('consumed', $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0]['state'] ?? null);

        // Reinstall reuses settings + consumed rows; the listener works again.
        $service->install(ExtensionManifest::fromArray((new LoyaltyPointsExtension())->manifest()));
        $service->enable('siro/loyalty-points');
        self::assertSame('enabled', $this->state('siro/loyalty-points'));
        self::assertSame(25, $this->plugin()->settings($this->scope())['points_value_minor']);
        self::assertSame('consumed', $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$code])[0]['state'] ?? null);
        $this->settledOrder('life-26', 'life-26-order-3', 10000, 'delivered');
        $this->emitPaymentCaptured('life-26-order-3');
        self::assertSame(700, $this->balance('life-26'));
    }

    public function testUninstallRemoveDataDropsTablesKeepsCoreIntact(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('life-27@test.local');
        $this->seedCustomer('life-27', 'life-27@test.local');
        $this->settledOrder('life-27', 'life-27-order', 100000, 'delivered');
        $this->emitPaymentCaptured('life-27-order');
        self::assertSame(1000, $this->balance('life-27'));
        $this->seedCart('life-cart-27', 'life-27');
        $this->seedCartLine('life-cart-27', 'life-27-line', 50000, 1);
        $burn = $this->burnAs($customer['access'], 'life-cart-27', 400, 'life-27-burn');
        self::assertSame(201, $burn['status']);

        $accountsBefore = count($this->rows('SELECT * FROM loyalty_accounts'));
        $ledgerBefore = count($this->rows('SELECT * FROM loyalty_ledger'));
        self::assertSame(1, $accountsBefore);
        self::assertSame(1, $ledgerBefore);

        $service = $this->service();
        $service->uninstall('siro/loyalty-points', true);
        self::assertNull($this->state('siro/loyalty-points'));
        self::assertFalse($this->tableExists('ext_loyalty_settings'));
        self::assertFalse($this->tableExists('ext_loyalty_redemptions'));
        // Core points are never touched by a remove-data uninstall.
        self::assertCount($accountsBefore, $this->rows('SELECT * FROM loyalty_accounts'));
        self::assertCount($ledgerBefore, $this->rows('SELECT * FROM loyalty_ledger'));
        self::assertSame(1000, $this->balance('life-27'));
        self::assertTrue($this->tableExists('carts'));
        self::assertTrue($this->tableExists('customers'));
    }

    // ------------------------------------------------------------ routes / idempotency / listener safety

    public function testRoutesAuthMatrix(): void
    {
        $this->enableLoyalty();
        $admin = $this->adminToken();
        $owner = $this->ownerToken();
        $viewer = $this->tokenFor('loyalty-viewer@test.local', 'viewer');
        $customer = $this->tokenFor('loyalty-cust@test.local');

        $noAuth = $this->call('GET', '/api/ext/siro/loyalty-points/admin/overview');
        self::assertSame(401, $noAuth['status'], (string) json_encode($noAuth['json']));

        $forbidden = $this->call('GET', '/api/ext/siro/loyalty-points/admin/overview', [], $this->headers($viewer['access']));
        self::assertSame(403, $forbidden['status'], (string) json_encode($forbidden['json']));

        // PR #6 review finding 2: the overview shows platform-global core
        // ledger/account totals (no store/channel column to scope by), so a
        // non-owner admin must not see it even though they hold
        // loyalty-points:manage.
        $adminDenied = $this->call('GET', '/api/ext/siro/loyalty-points/admin/overview', [], $this->headers($admin['access']));
        self::assertSame(403, $adminDenied['status'], (string) json_encode($adminDenied['json']));

        $ok = $this->call('GET', '/api/ext/siro/loyalty-points/admin/overview', [], $this->headers($owner['access']));
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        self::assertIsArray($ok['json']['data']['stats'] ?? null);

        $burnNoAuth = $this->call('POST', '/api/ext/siro/loyalty-points/burn', ['cart_id' => 'x', 'points' => 100]);
        self::assertSame(401, $burnNoAuth['status']);

        // The public settings endpoint needs no auth.
        $public = $this->call('GET', '/api/ext/siro/loyalty-points/settings/public', [], $this->publicHeaders());
        self::assertSame(200, $public['status'], (string) json_encode($public['json']));
        self::assertSame(10, $public['json']['data']['points_value_minor'] ?? null);
        self::assertSame(100, $public['json']['data']['min_burn_points'] ?? null);
        self::assertTrue($public['json']['data']['burn_enabled'] ?? false);

        // A signed-in user with no customer profile yet is self-healed
        // into a profile (core accountCustomer behaviour): empty history.
        $history = $this->call('GET', '/api/ext/siro/loyalty-points/history', [], $this->headers($customer['access']));
        self::assertSame(200, $history['status'], (string) json_encode($history['json']));
        self::assertSame([], $history['json']['data']['history'] ?? null);
    }

    public function testIdempotencyKeyRequiredAndReplaySafe(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('idem-1@test.local');
        $this->seedCustomer('idem-1', 'idem-1@test.local');
        $this->settledOrder('idem-1', 'idem-order-1', 100000, 'delivered');
        $this->emitPaymentCaptured('idem-order-1');
        $this->seedCart('idem-cart-1', 'idem-1');
        $this->seedCartLine('idem-cart-1', 'idem-line-1', 50000, 1);

        $noKey = $this->call('POST', '/api/ext/siro/loyalty-points/burn', ['cart_id' => 'idem-cart-1', 'points' => 400], [
            'Authorization' => 'Bearer ' . $customer['access'],
            'X-Store-Id' => 'default', 'X-Channel-Id' => 'web', 'X-Locale' => 'en', 'X-Currency' => 'VND',
        ]);
        self::assertSame(422, $noKey['status'], (string) json_encode($noKey['json']));

        $first = $this->burnAs($customer['access'], 'idem-cart-1', 400, 'idem-burn-1');
        self::assertSame(201, $first['status'], (string) json_encode($first['json']));
        // Replay with the same key: the loader replays the stored response.
        $replay = $this->burnAs($customer['access'], 'idem-cart-1', 400, 'idem-burn-1');
        self::assertSame(201, $replay['status'], (string) json_encode($replay['json']));
        self::assertSame($first['json']['data']['coupon_code'] ?? null, $replay['json']['data']['coupon_code'] ?? null);
        self::assertCount(1, $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE cart_id = ?', ['idem-cart-1']));
    }

    public function testListenerFailureDoesNotBreakCoreFlow(): void
    {
        $this->enableLoyalty();
        // Garbage payloads must not throw.
        Event::emit('payment.captured', ['customer_id' => 'nobody']);
        Event::emit('payment.captured', 'not-an-array');
        Event::emit('order.placed', 'not-an-array');
        Event::emit('order.placed', ['order_id' => 'no-such-order', 'cart_id' => 'no-such-cart', 'customer_id' => 'nobody']);
        self::assertCount(0, $this->rows('SELECT * FROM loyalty_ledger'));
    }

    public function testUpgradeKeepsStateEnabled(): void
    {
        $this->enableLoyalty();
        $service = $this->service();
        $service->disable('siro/loyalty-points');
        self::assertSame('disabled', $this->state('siro/loyalty-points'));
        $service->upgrade(ExtensionManifest::fromArray((new LoyaltyPointsExtension())->manifest()));
        self::assertSame('enabled', $this->state('siro/loyalty-points'));
    }

    public function testAdminPanelsShowOverviewAndRedemptions(): void
    {
        $this->enableLoyalty();
        $admin = $this->adminToken();
        $owner = $this->ownerToken();
        $setup = $this->burnedCustomer('panel-1', 100000, 50000, 400, 'panel-cart-1');
        $this->settledOrder('panel-1', 'panel-order-1', 10000, 'delivered');
        $this->emitPaymentCaptured('panel-order-1');

        // Overview is owner-only (PR #6 review finding 2); the redemptions
        // table stays admin-visible via cap:loyalty-points:manage.
        $overview = $this->call('GET', '/api/ext/siro/loyalty-points/admin/overview', [], $this->headers($owner['access']));
        self::assertSame(200, $overview['status']);
        $byLabel = [];
        foreach ($overview['json']['data']['stats'] ?? [] as $stat) {
            if (is_array($stat)) $byLabel[(string) ($stat['label'] ?? '')] = $stat['value'] ?? null;
        }
        // 1000 issued (order 100000) + 100 issued (order 10000) = 1100.
        self::assertSame(1100, $byLabel['Points issued (core ledger)'] ?? null);
        self::assertSame(1100, $byLabel['Outstanding balance (core accounts)'] ?? null);
        self::assertSame(1, $byLabel['Open burn reservations (plugin redemptions)'] ?? null);

        $redemptions = $this->call('GET', '/api/ext/siro/loyalty-points/admin/redemptions', [], $this->headers($admin['access']), ['state' => 'reserved']);
        self::assertSame(200, $redemptions['status']);
        $rows = $redemptions['json']['data']['table']['rows'] ?? [];
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertSame($setup['code'], $rows[0]['coupon_code'] ?? null);
        self::assertSame('400', $rows[0]['points'] ?? null);

        $filtered = $this->call('GET', '/api/ext/siro/loyalty-points/admin/redemptions', [], $this->headers($admin['access']), ['state' => 'consumed']);
        self::assertSame([], $filtered['json']['data']['table']['rows'] ?? null);
    }

    // ------------------------------------------------------------ QIT

    public function testPackVerifyQitPass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/LoyaltyPoints';
        $installer = new ExtensionPackageInstaller($this->basePath());
        // Explicit temp output: the default pack path is <source>/dist/…
        // inside the repo — never write the zip into the worktree.
        $out = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-loyalty-points-' . bin2hex(random_bytes(4)) . '.zip';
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
