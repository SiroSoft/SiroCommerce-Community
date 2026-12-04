<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\LoyaltyPoints\Extension as LoyaltyPointsExtension;
use App\Extensions\Siro\LoyaltyPoints\LoyaltyPointsController;
use App\Extensions\Siro\LoyaltyPoints\LoyaltyPointsService;
use App\Models\Customer;
use App\Models\Extension;
use App\Models\Order;
use App\Models\Payment;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Cart\Application\CartService;
use App\Modules\Coupon\Application\CouponService;
use App\Modules\Customer\Application\CustomerCommerceService;
use App\Modules\Customer\Application\CustomerService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\CouponStoreAdapter;
use App\Modules\Platform\Infrastructure\CustomerEngagementService;
use App\Repositories\CouponRepository;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Event;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * Coverage lane B — LoyaltyPoints (siro/loyalty-points).
 *
 * Targets the lines left uncovered by the baseline + the existing
 * ExtensionLoyaltyPointsTest: service error/race branches, the controller
 * catch branches, and Extension::config(). Harness copied from
 * ExtensionLoyaltyPointsTest (same Router + routes/api.php + helpers).
 */
final class ExtensionLoyaltyPointsCoverageTest extends TestCase
{
    private Router $router;

    /** @var list<Router> Keep retired routers alive so spl_object_id is not reused by the loader. */
    private array $retiredRouters = [];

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
        Container::setInstance(new Container());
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
        return $this->tokenFor('loyalty-cov-admin-' . bin2hex(random_bytes(4)) . '@test.local', 'admin');
    }

    /** @return array{access: string, email: string} */
    private function ownerToken(): array
    {
        return $this->tokenFor('loyalty-cov-owner-' . bin2hex(random_bytes(4)) . '@test.local', 'owner');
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
            'Idempotency-Key' => $idempotencyKey ?? ('loyalty-cov-' . bin2hex(random_bytes(6))),
        ];
    }

    /** @return array<string, string> Scope headers only — no auth, no Idempotency-Key. */
    private function publicHeaders(): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
        ];
    }

    /** @return array<string, string> Auth + Idempotency-Key, but NO scope headers. */
    private function noScopeHeaders(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'Idempotency-Key' => 'loyalty-cov-noscope-' . bin2hex(random_bytes(6)),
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

    private function settledOrder(string $customer, string $orderId, int $totalMinor, string $state = 'delivered', ?string $evidenceJson = null, string $currency = 'VND'): void
    {
        Order::create([
            'id' => $orderId, 'number' => strtoupper($orderId), 'customer_id' => $customer, 'currency' => $currency,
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

    /** @return array{status: int, json: mixed} */
    private function burnAs(string $access, string $cartId, int $points, ?string $key = null, ?string $cartToken = null): array
    {
        $headers = $this->headers($access, $key);
        if ($cartToken !== null && $cartToken !== '') $headers['X-Cart-Token'] = $cartToken;
        return $this->call('POST', '/api/ext/siro/loyalty-points/burn', ['cart_id' => $cartId, 'points' => $points], $headers);
    }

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

    private function coupons(): CouponService
    {
        return new CouponService(new CouponStoreAdapter(new CouponRepository()));
    }

    private function dropTable(string $table): void
    {
        Database::connection()->exec('DROP TABLE IF EXISTS ' . $table);
    }

    private function abortTrigger(string $name, string $table, string $when): void
    {
        Database::connection()->exec(
            'CREATE TRIGGER ' . $name . ' ' . $when . ' ON ' . $table . " BEGIN SELECT RAISE(ABORT, 'cov-abort'); END;"
        );
    }

    private function dropTrigger(string $name): void
    {
        Database::connection()->exec('DROP TRIGGER IF EXISTS ' . $name);
    }

    /**
     * Seed one redemption row directly (bypasses burn) so failure branches
     * can be staged without a coupon.
     * @param array<string, mixed> $overrides
     * @return array<string, mixed> The seeded row.
     */
    private function seedRedemption(array $overrides = []): array
    {
        $now = date('Y-m-d H:i:s');
        $row = array_merge([
            'id' => 'cov-red-' . bin2hex(random_bytes(6)),
            'store_id' => 'default', 'channel_id' => 'web',
            'customer_id' => 'cov-cust', 'cart_id' => 'cov-cart',
            'coupon_id' => null, 'coupon_code' => 'COV-' . strtoupper(bin2hex(random_bytes(5))),
            'points' => 400, 'value_minor' => 4000, 'currency' => 'VND',
            'state' => 'reserved', 'order_id' => null,
            'core_redeem_key' => 'loyalty-redeem:cov-' . bin2hex(random_bytes(4)),
            'created_at' => $now, 'consumed_at' => null,
        ], $overrides);
        Database::table('ext_loyalty_redemptions')->insert($row);
        return $row;
    }

    /**
     * Call the controller directly (bypasses routing) so the history()
     * catch branches can be staged: the extension row can be flipped to
     * 'disabled' and container bindings rebound without the route layer
     * rejecting the request first.
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $user
     * @return array{status: int, json: mixed}
     */
    private function callHistoryDirectly(array $query = [], ?array $user = null): array
    {
        $request = new Request('GET', '/api/ext/siro/loyalty-points/history', $query, [], [], '127.0.0.1');
        if ($user !== null) $request->setUser($user);
        $response = (new LoyaltyPointsController())->history($request);
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    // ------------------------------------------------------------ settings (125, 173)

    public function testSaveSettingsRejectsUnknownKey(): void
    {
        $this->enableLoyalty();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown loyalty setting');
        $this->plugin()->saveSettings($this->scope(), ['earn_rate' => 5]);
    }

    public function testSaveSettingsMaxBurnArm(): void
    {
        $this->enableLoyalty();
        $saved = $this->plugin()->saveSettings($this->scope(), ['max_burn_points_per_order' => 500]);
        self::assertSame(500, $saved['max_burn_points_per_order'] ?? null);
        self::assertSame(10, $saved['points_value_minor'] ?? null);
    }

    // ------------------------------------------------------------ listeners (193-194, 378-379)

    public function testOnPaymentCapturedFailureIsSwallowed(): void
    {
        $this->enableLoyalty();
        $this->dropTable('orders');
        // Must not throw: the accrual failure is logged, core flow continues.
        $this->plugin()->onPaymentCaptured(['order_id' => 'cov-o1']);
        $this->addToAssertionCount(1);
    }

    public function testOnOrderPlacedFailureIsSwallowed(): void
    {
        $this->enableLoyalty();
        $this->dropTable('orders');
        $this->plugin()->onOrderPlaced(['order_id' => 'cov-o1', 'cart_id' => 'cov-c1']);
        $this->addToAssertionCount(1);
    }

    // ------------------------------------------------------------ burn (252, 302-303, 325, 329)

    public function testBurnExceedsMaxPointsPerOrder(): void
    {
        $this->enableLoyalty();
        $this->plugin()->saveSettings($this->scope(), ['max_burn_points_per_order' => 500]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the per-order maximum');
        $this->plugin()->burn($this->scope(), 'cov-cust', 'cov-cart', 600);
    }

    public function testBurnCouponCreateFailure(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('cov-bcf@test.local');
        $this->seedCustomer('cov-bcf', 'cov-bcf@test.local');
        $this->settledOrder('cov-bcf', 'cov-bcf-order', 100000, 'delivered');
        $this->emitPaymentCaptured('cov-bcf-order');
        self::assertSame(1000, $this->balance('cov-bcf'));
        $this->seedCart('cov-bcf-cart', 'cov-bcf');
        $this->seedCartLine('cov-bcf-cart', 'cov-bcf-line', 50000, 1);

        Container::getInstance()->clear();
        Container::getInstance()->bind(CouponService::class, static function (): never {
            throw new \RuntimeException('cov coupon down');
        });
        try {
            $this->plugin()->burn($this->scope(), 'cov-bcf', 'cov-bcf-cart', 400);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('could not be created', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
        self::assertSame([], $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE customer_id = ?', ['cov-bcf']));
    }

    public function testBurnRedemptionInsertRaceThrows(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-brr', 100000, 50000, 400, 'cov-brr-cart-1');
        self::assertSame(1000, $this->balance('cov-brr'));
        $this->seedCart('cov-brr-cart-2', 'cov-brr');
        $this->seedCartLine('cov-brr-cart-2', 'cov-brr-line-2', 50000, 1);
        $this->abortTrigger('cov_trg_red_insert', 'ext_loyalty_redemptions', 'BEFORE INSERT');
        try {
            $this->plugin()->burn($this->scope(), 'cov-brr', 'cov-brr-cart-2', 400);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('could not be recorded', $exception->getMessage());
        } finally {
            $this->dropTrigger('cov_trg_red_insert');
        }
        // The coupon was created before the redemption insert failed, so the
        // code exists as a coupon but no second redemption row was recorded.
        self::assertCount(1, $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE customer_id = ?', ['cov-brr']));
    }

    // ------------------------------------------------------------ voidBurn (350, 357-358)

    public function testVoidBurnNotReservedThrows(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-cust', 'cov-cust@test.local');
        $row = $this->seedRedemption(['state' => 'consumed', 'order_id' => 'cov-order-x']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no longer open');
        $this->plugin()->voidBurn($this->scope(), 'cov-cust', (string) $row['coupon_code']);
    }

    public function testVoidBurnCouponDisableFailureIsSwallowed(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-cust', 'cov-cust@test.local');
        $row = $this->seedRedemption(['coupon_id' => 'cov-coupon-missing']);
        $this->dropTable('coupons');
        $response = $this->plugin()->voidBurn($this->scope(), 'cov-cust', (string) $row['coupon_code']);
        self::assertSame('voided', $response['state'] ?? null);
        $db = $this->rows('SELECT state FROM ext_loyalty_redemptions WHERE id = ?', [$row['id']])[0] ?? null;
        self::assertSame('voided', $db['state'] ?? null);
    }

    // ------------------------------------------------------------ consumeForOrder (408-410, 416-417)

    public function testConsumeForOrderUnresolvableCustomerReturnsNull(): void
    {
        $this->enableLoyalty();
        $this->settledOrder('ghost-123', 'cov-ghost-order', 100000, 'paid');
        self::assertNull($this->plugin()->consumeForOrder(['order_id' => 'cov-ghost-order', 'cart_id' => 'cov-cart']));
    }

    public function testConsumeForOrderCurrencyMismatchReturnsNull(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-cur', 100000, 50000, 400, 'cov-cur-cart');
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $setup['code']]], JSON_THROW_ON_ERROR);
        $this->settledOrder('cov-cur', 'cov-cur-order-2', 50000, 'paid', $evidence, 'USD');
        self::assertNull($this->plugin()->consumeForOrder(['order_id' => 'cov-cur-order-2', 'cart_id' => 'cov-cur-cart']));
        self::assertSame(1000, $this->balance('cov-cur'), 'No points debited on currency mismatch');
    }

    // ------------------------------------------------------------ consume (449-450, 460, 465, 471)

    public function testConsumeResolveFailureThrows(): void
    {
        $this->enableLoyalty();
        // Member-stamped order: the stamp is the auth user id, but the user
        // has no customer profile, so resolveCustomerId() throws and consume()
        // converts it to "does not belong to this customer".
        $user = $this->tokenFor('cov-cons-noprofile@test.local');
        $userRow = $this->rows('SELECT id FROM users WHERE email = ?', [$user['email']])[0] ?? null;
        self::assertNotNull($userRow, 'Auth user must exist');
        $this->settledOrder((string) $userRow['id'], 'cov-cons-order', 50000, 'paid');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not belong to this customer');
        $this->plugin()->consume($this->scope(), 'cov-cust', 'cov-cons-order', 'COV-ANY');
    }

    public function testConsumeAlreadyConsumedByAnotherOrderThrows(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-cust', 'cov-cust@test.local');
        $this->settledOrder('cov-cust', 'cov-cons-order-1', 50000, 'paid');
        $row = $this->seedRedemption(['state' => 'consumed', 'order_id' => 'cov-cons-order-other']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already consumed by another order');
        $this->plugin()->consume($this->scope(), 'cov-cust', 'cov-cons-order-1', (string) $row['coupon_code']);
    }

    public function testConsumeLinkedToAnotherOrderThrows(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-cust', 'cov-cust@test.local');
        $this->settledOrder('cov-cust', 'cov-cons-order-1', 50000, 'paid');
        $row = $this->seedRedemption(['state' => 'reserved', 'order_id' => 'cov-cons-order-other']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('belongs to another order');
        $this->plugin()->consume($this->scope(), 'cov-cust', 'cov-cons-order-1', (string) $row['coupon_code']);
    }

    public function testConsumeCurrencyMismatchThrows(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-cust', 'cov-cust@test.local');
        $this->seedRedemption(['state' => 'reserved', 'currency' => 'VND']);
        $row = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE customer_id = ?', ['cov-cust'])[0];
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $row['coupon_id'], 'code' => $row['coupon_code']]], JSON_THROW_ON_ERROR);
        $this->settledOrder('cov-cust', 'cov-cons-order-usd', 50000, 'paid', $evidence, 'USD');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('currency');
        $this->plugin()->consume($this->scope(), 'cov-cust', 'cov-cons-order-usd', (string) $row['coupon_code']);
    }

    // ------------------------------------------------------------ consumeRedemption (513-521)

    public function testConsumeRedeemFailureRollsBackToReserved(): void
    {
        $this->enableLoyalty();
        $first = $this->burnedCustomer('cov-rb', 100000, 50000, 600, 'cov-rb-cart-1');
        $this->seedCart('cov-rb-cart-2', 'cov-rb');
        $this->seedCartLine('cov-rb-cart-2', 'cov-rb-line-2', 50000, 1);
        $second = $this->burnAs($first['customer']['access'], 'cov-rb-cart-2', 600, 'cov-rb-burn-2');
        self::assertSame(201, $second['status'], (string) json_encode($second['json']));
        $codeB = (string) ($second['json']['data']['coupon_code'] ?? '');
        $couponB = $this->rows('SELECT * FROM coupons WHERE code = ?', [$codeB])[0] ?? null;
        self::assertNotNull($couponB);

        // Consume the first burn: balance drops 1000 -> 400.
        $evidenceA = json_encode([['discount_minor' => 6000, 'coupon_id' => $first['couponId'], 'code' => $first['code']]], JSON_THROW_ON_ERROR);
        $this->settledOrder('cov-rb', 'cov-rb-order-a', 50000, 'paid', $evidenceA);
        $this->emitOrderPlaced('cov-rb-order-a', 'cov-rb-cart-1', 'cov-rb');
        self::assertSame(400, $this->balance('cov-rb'));

        // Consuming the second burn debits 600 against a 400 balance: core
        // redeem throws, the CAS consume is rolled back to reserved.
        $evidenceB = json_encode([['discount_minor' => 6000, 'coupon_id' => $couponB['id'], 'code' => $codeB]], JSON_THROW_ON_ERROR);
        $this->settledOrder('cov-rb', 'cov-rb-order-b', 50000, 'paid', $evidenceB);
        try {
            $this->plugin()->consume($this->scope(), 'cov-rb', 'cov-rb-order-b', $codeB);
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('could not be debited', $exception->getMessage());
        }
        $rowB = $this->rows('SELECT * FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$codeB])[0] ?? null;
        self::assertNotNull($rowB);
        self::assertSame('reserved', $rowB['state'] ?? null, 'CAS consume rolled back to reserved');
        self::assertSame(400, $this->balance('cov-rb'), 'Balance unchanged by the failed consume');
    }

    // ------------------------------------------------------------ balance (532)

    public function testBalanceReturnsCoreAccount(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-bal', 'cov-bal@test.local');
        $this->settledOrder('cov-bal', 'cov-bal-order', 100000, 'delivered');
        $this->emitPaymentCaptured('cov-bal-order');
        $account = $this->plugin()->balance('cov-bal');
        self::assertSame(1000, (int) ($account['balance_points'] ?? 0));
    }

    // ------------------------------------------------------------ redemptionsTable / expiry (612, 835-836)

    public function testRedemptionsTableMarksStaleReserved(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-stale', 100000, 50000, 400, 'cov-stale-cart');
        $old = date('Y-m-d H:i:s', time() - 30 * 86400);
        Database::table('ext_loyalty_redemptions')->where('coupon_code', $setup['code'])->update(['created_at' => $old]);
        $table = $this->plugin()->redemptionsTable($this->scope());
        $rows = $table['table']['rows'] ?? null;
        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertSame('reserved (stale — check expiry)', $rows[0]['state'] ?? null);
        self::assertSame($setup['code'], $rows[0]['coupon_code'] ?? null);
    }

    public function testExpireIfCouponExpiredFlipsReserved(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-exp', 100000, 50000, 400, 'cov-exp-cart');
        $coupon = $this->rows('SELECT * FROM coupons WHERE code = ?', [$setup['code']])[0];
        $rules = json_decode((string) ($coupon['rules'] ?? '{}'), true);
        $rules['ends_at'] = date('Y-m-d H:i:s', time() - 86400);
        Database::table('coupons')->where('id', $coupon['id'])->update(['rules' => json_encode($rules, JSON_THROW_ON_ERROR)]);
        $table = $this->plugin()->redemptionsTable($this->scope());
        self::assertSame([], $table['table']['rows'] ?? null, 'Expired reservation is flipped and skipped');
        $row = $this->rows('SELECT state FROM ext_loyalty_redemptions WHERE coupon_code = ?', [$setup['code']])[0] ?? null;
        self::assertSame('expired', $row['state'] ?? null);
    }

    // ------------------------------------------------------------ voidAllReserved (653-654, 669-670)

    public function testVoidAllReservedSelectFailureReturnsZero(): void
    {
        $this->enableLoyalty();
        $this->dropTable('ext_loyalty_redemptions');
        self::assertSame(0, $this->plugin()->voidAllReserved());
    }

    public function testVoidAllReservedRowFailureIsSwallowed(): void
    {
        $this->enableLoyalty();
        $row = $this->seedRedemption(['coupon_id' => 'cov-void-coupon']);
        $this->dropTable('coupons');
        self::assertSame(0, $this->plugin()->voidAllReserved(), 'Coupon disable failure keeps the void count at 0');
        $db = $this->rows('SELECT state FROM ext_loyalty_redemptions WHERE id = ?', [$row['id']])[0] ?? null;
        self::assertSame('voided', $db['state'] ?? null, 'Row was still transitioned to voided');
    }

    // ------------------------------------------------------------ customerForUser / isEnabled (699, 702, 720-721, 962-964)

    public function testCustomerForUserRegisterFailureReturnsNull(): void
    {
        $this->enableLoyalty();
        // No Container::clear() here: clearing wipes the provider-registered
        // CustomerReader binding that customerCommerce() needs to resolve
        // first. Binding CustomerService alone is enough — it has not been
        // resolved yet in this test, so the throwing closure wins.
        Container::getInstance()->bind(CustomerService::class, static function (): never {
            throw new \RuntimeException('cov customer down');
        });
        try {
            self::assertNull($this->plugin()->customerForUser(['email' => 'cov-unknown@test.local', 'name' => 'Unknown']));
        } finally {
            Container::setInstance(new Container());
        }
    }

    public function testIsEnabledReturnsTrueWhenLookupFails(): void
    {
        $this->enableLoyalty();
        $this->dropTable('extensions');
        \Siro\Core\Model::clearIdentityMap();
        $settings = $this->plugin()->publicSettings($this->scope());
        self::assertTrue($settings['burn_enabled'] ?? false, 'Fail-open: lookup failure means enabled');
    }

    public function testCustomerCommerceUnavailableThrows(): void
    {
        $this->enableLoyalty();
        // instance() a non-service object: make() returns it, the resolver's
        // instanceof guard throws 'Customer commerce service is unavailable'.
        Container::getInstance()->instance(CustomerCommerceService::class, new \stdClass());
        try {
            $this->plugin()->customerForUser(['email' => 'cov-x@test.local', 'name' => 'X']);
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Customer commerce service is unavailable', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    // ------------------------------------------------------------ redemptionResponse (891)

    public function testRedemptionResponseExpiresAtNullWhenCreatedAtMissing(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-cust', 'cov-cust@test.local');
        $row = $this->seedRedemption(['created_at' => null, 'coupon_id' => null]);
        $response = $this->plugin()->voidBurn($this->scope(), 'cov-cust', (string) $row['coupon_code']);
        self::assertSame('voided', $response['state'] ?? null);
        self::assertArrayHasKey('expires_at', $response);
        self::assertNull($response['expires_at']);
    }

    // ------------------------------------------------------------ carts() resolver (970-972)

    public function testBurnWithUnavailableCartServiceThrows(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-carts', 'cov-carts@test.local');
        $this->settledOrder('cov-carts', 'cov-carts-order', 100000, 'delivered');
        $this->emitPaymentCaptured('cov-carts-order');
        self::assertSame(1000, $this->balance('cov-carts'));
        // Guest cart (no owner): the burn must consult CartService::owns().
        $this->seedCart('cov-guest-cart', '');
        $this->seedCartLine('cov-guest-cart', 'cov-guest-line', 50000, 1);

        Container::getInstance()->instance(CartService::class, new \stdClass());
        try {
            $this->plugin()->burn($this->scope(), 'cov-carts', 'cov-guest-cart', 400, 'cov-token');
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Cart service is unavailable', $exception->getMessage());
        } finally {
            Container::setInstance(new Container());
        }
    }

    // ------------------------------------------------------------ controller: history catches (33-36)

    public function testHistoryDisabledReturns422(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-hist', 'cov-hist@test.local');
        Database::table('extensions')->where('id', LoyaltyPointsExtension::id())->update(['state' => 'disabled']);
        \Siro\Core\Model::clearIdentityMap();
        $result = $this->callHistoryDirectly([], ['email' => 'cov-hist@test.local', 'name' => 'H']);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testHistoryEngagementFailureReturns404(): void
    {
        $this->enableLoyalty();
        $this->seedCustomer('cov-hist', 'cov-hist@test.local');
        Container::getInstance()->instance(CustomerEngagementService::class, new \stdClass());
        $result = $this->callHistoryDirectly([], ['email' => 'cov-hist@test.local', 'name' => 'H']);
        self::assertSame(404, $result['status'], (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ controller: scope 400s (45-46, 57-58, 85-86, 107-108, 134-135, 144-145, 159-160, 172-173)

    public function testScopeMissingReturns400ForEveryEndpoint(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('cov-scope@test.local');
        $admin = $this->adminToken();
        $owner = $this->ownerToken();

        $public = $this->call('GET', '/api/ext/siro/loyalty-points/settings/public', [], []);
        self::assertSame(400, $public['status'], (string) json_encode($public['json']));

        $burn = $this->call('POST', '/api/ext/siro/loyalty-points/burn', ['cart_id' => 'cov-cart', 'points' => 100], $this->noScopeHeaders($customer['access']));
        self::assertSame(400, $burn['status'], (string) json_encode($burn['json']));

        $void = $this->call('POST', '/api/ext/siro/loyalty-points/burn/void', ['coupon_code' => 'COV-X'], $this->noScopeHeaders($customer['access']));
        self::assertSame(400, $void['status'], (string) json_encode($void['json']));

        $consume = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'cov-o', 'coupon_code' => 'COV-X'], $this->noScopeHeaders($customer['access']));
        self::assertSame(400, $consume['status'], (string) json_encode($consume['json']));

        $overview = $this->call('GET', '/api/ext/siro/loyalty-points/admin/overview', [], $this->noScopeHeaders($owner['access']));
        self::assertSame(400, $overview['status'], (string) json_encode($overview['json']));

        $redemptions = $this->call('GET', '/api/ext/siro/loyalty-points/admin/redemptions', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $redemptions['status'], (string) json_encode($redemptions['json']));

        $settings = $this->call('GET', '/api/ext/siro/loyalty-points/admin/settings', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $settings['status'], (string) json_encode($settings['json']));

        $update = $this->call('PUT', '/api/ext/siro/loyalty-points/admin/settings', [], $this->noScopeHeaders($admin['access']));
        self::assertSame(400, $update['status'], (string) json_encode($update['json']));
    }

    // ------------------------------------------------------------ controller: burn/void/consume catches (72-74, 92-96, 119-120, 150)
    // NOTE: controller 121-123 (consume's generic Throwable catch) is
    // unreachable — see testConsumeReplaySettingsFailureReturns404.

    public function testBurnInsertFailureReturns422(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-bif', 100000, 50000, 400, 'cov-bif-cart-1');
        $this->seedCart('cov-bif-cart-2', 'cov-bif');
        $this->seedCartLine('cov-bif-cart-2', 'cov-bif-line-2', 50000, 1);
        $this->abortTrigger('cov_trg_burn_insert', 'ext_loyalty_redemptions', 'BEFORE INSERT');
        try {
            $result = $this->burnAs($setup['customer']['access'], 'cov-bif-cart-2', 400, 'cov-bif-key-2');
        } finally {
            $this->dropTrigger('cov_trg_burn_insert');
        }
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('Points burn failed', (string) json_encode($result['json']));
    }

    public function testVoidBurnUnknownCodeReturns422(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('cov-vbu@test.local');
        $result = $this->call('POST', '/api/ext/siro/loyalty-points/burn/void', ['coupon_code' => 'COV-NOPE'], $this->headers($customer['access'], 'cov-vbu-key'));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
    }

    public function testVoidBurnSettingsFailureReturns422(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-vb', 100000, 50000, 400, 'cov-vb-cart');
        $this->dropTable('ext_loyalty_settings');
        $result = $this->call('POST', '/api/ext/siro/loyalty-points/burn/void', ['coupon_code' => $setup['code']], $this->headers($setup['customer']['access'], 'cov-vb-void-key'));
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('Points burn could not be voided', (string) json_encode($result['json']));
    }

    public function testConsumeUnknownOrderReturns404(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('cov-cuo@test.local');
        $result = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'cov-no-order', 'coupon_code' => 'COV-NOPE'], $this->headers($customer['access'], 'cov-cuo-key'));
        self::assertSame(404, $result['status'], (string) json_encode($result['json']));
    }

    /**
     * Replay after the settings table is dropped: the replay path calls
     * settings() inside redemptionResponse(), which throws a PDOException —
     * and PDOException extends RuntimeException, so the controller's
     * RuntimeException catch (404) fires, NOT the generic Throwable catch
     * (422). That generic catch (controller 121-123) is therefore
     * unreachable: every throwable consume() can produce is an
     * InvalidArgumentException or a RuntimeException.
     */
    public function testConsumeReplaySettingsFailureReturns404(): void
    {
        $this->enableLoyalty();
        $setup = $this->burnedCustomer('cov-cr', 100000, 50000, 400, 'cov-cr-cart');
        $evidence = json_encode([['discount_minor' => 4000, 'coupon_id' => $setup['couponId'], 'code' => $setup['code']]], JSON_THROW_ON_ERROR);
        $this->settledOrder('cov-cr', 'cov-cr-order-2', 50000, 'paid', $evidence);
        $first = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'cov-cr-order-2', 'coupon_code' => $setup['code']], $this->headers($setup['customer']['access'], 'cov-cr-key-1'));
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        self::assertSame(600, $this->balance('cov-cr'));

        $this->dropTable('ext_loyalty_settings');
        $replay = $this->call('POST', '/api/ext/siro/loyalty-points/consume', ['order_id' => 'cov-cr-order-2', 'coupon_code' => $setup['code']], $this->headers($setup['customer']['access'], 'cov-cr-key-2'));
        self::assertSame(404, $replay['status'], (string) json_encode($replay['json']));
        self::assertStringContainsString('no such table: ext_loyalty_settings', (string) json_encode($replay['json']));
        self::assertSame(600, $this->balance('cov-cr'), 'Failed replay debits nothing');
    }

    public function testRedemptionsUnknownStateReturns422(): void
    {
        $this->enableLoyalty();
        $admin = $this->adminToken();
        $result = $this->call('GET', '/api/ext/siro/loyalty-points/admin/redemptions', [], $this->headers($admin['access'], 'cov-red-state-key'), ['state' => 'bogus']);
        self::assertSame(422, $result['status'], (string) json_encode($result['json']));
        self::assertStringContainsString('Unknown redemption state', (string) json_encode($result['json']));
    }

    // ------------------------------------------------------------ extension (101)

    public function testExtensionConfigReturnsManifestConfig(): void
    {
        self::assertSame([
            'points_value_minor' => 10,
            'min_burn_points' => 100,
            'max_burn_points_per_order' => 0,
            'burn_coupon_valid_days' => 7,
            'auto_accrual_enabled' => 1,
            'burn_enabled' => 1,
        ], (new LoyaltyPointsExtension())->config());
    }

    public function testBurnGuestCartResolvesCartServiceDirectly(): void
    {
        $this->enableLoyalty();
        $customer = $this->tokenFor('cov-carts2@test.local');
        $this->seedCustomer('cov-carts2', 'cov-carts2@test.local');
        $this->settledOrder('cov-carts2', 'cov-carts2-order', 100000, 'delivered');
        $this->emitPaymentCaptured('cov-carts2-order');
        self::assertSame(1000, $this->balance('cov-carts2'));

        // Real guest cart via the API so it carries a valid access token.
        // The direct service call (no constructor injection) forces the
        // carts() resolver to make() the real CartService and return it
        // (service line 972 — the HTTP path autowires CartService into the
        // constructor, so the resolver's return never runs there).
        $cart = $this->call('POST', '/api/carts', ['currency' => 'VND'], $this->publicHeaders());
        self::assertSame(201, $cart['status'], (string) json_encode($cart['json']));
        $cartId = (string) $cart['json']['data']['id'];
        $token = (string) $cart['json']['data']['access_token'];
        $this->seedCartLine($cartId, 'cov-guest-line-2', 50000, 1);

        $redemption = $this->plugin()->burn($this->scope(), 'cov-carts2', $cartId, 400, $token);
        self::assertSame('reserved', $redemption['state'] ?? null);
        self::assertSame(4000, (int) ($redemption['value_minor'] ?? 0));
    }
}
