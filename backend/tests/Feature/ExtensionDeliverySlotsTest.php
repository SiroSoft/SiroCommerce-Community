<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\DeliverySlots\DeliverySlotsService;
use App\Extensions\Siro\DeliverySlots\Extension as DeliverySlotsExtension;
use App\Models\Product;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Cart\Application\CartService;
use App\Modules\Checkout\Application\CheckoutService;
use App\Modules\Checkout\Application\QuoteService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Order\Application\OrderAdminService;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Modules\Shipping\Application\ShippingFeeAdjusterRegistry;
use App\Providers\CommerceServiceProvider;
use App\Repositories\CartRepository;
use App\Repositories\InventoryRepository;
use App\Repositories\UserRepository;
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
 * siro/delivery-slots: weekday windows with capacity, cutoff,
 * blackouts, optional fee, atomic anti-overbooking holds, order
 * attach on order.placed, seat release on cancel, auth matrix,
 * packaging and QIT-lite.
 */
final class ExtensionDeliverySlotsTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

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
        class_exists(DeliverySlotsExtension::class);
        ExtensionRegistry::reset();
        Event::flush();
        ShippingFeeAdjusterRegistry::reset();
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
        ShippingFeeAdjusterRegistry::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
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
     * @param array<string, string> $query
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

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    /** @return array{access: string, role: string} */
    private function token(string $role = 'viewer'): array
    {
        $email = 'delivery-slots-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'delivery-slots', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        $tokens = $auth->login($email, 'secret123');
        return ['access' => $tokens->access, 'role' => $role];
    }

    /** @return array<string, string> */
    private function headers(string $access): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'delivery-slots-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(): array
    {
        return [
            'X-Store-Id' => 'default',
            'X-Channel-Id' => 'web',
            'X-Locale' => 'en',
            'X-Currency' => 'VND',
            'Idempotency-Key' => 'delivery-slots-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enablePlugin(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new DeliverySlotsExtension())->manifest()));
        $service->enable(DeliverySlotsExtension::id());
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

    /** Date $offset days ahead in the store timezone + its ISO weekday. @return array{date: string, weekday: int} */
    private function futureDate(int $offset): array
    {
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        $date = (new \DateTimeImmutable('now', $tz))->modify('+' . $offset . ' days');
        return ['date' => $date->format('Y-m-d'), 'weekday' => (int) $date->format('N')];
    }

    /**
     * Enable the plugin with one window on the weekday of
     * today+$offset. Returns [service, window, date].
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $window
     * @return array{0: DeliverySlotsService, 1: array<string, mixed>, 2: string}
     */
    private function configured(int $offset = 2, array $settings = [], array $window = []): array
    {
        $this->enablePlugin();
        $service = new DeliverySlotsService();
        $service->save($this->scope(), $settings + [
            'enabled' => true,
            'timezone' => 'Asia/Ho_Chi_Minh',
            'cutoff_hours' => 0,
            'booking_window_days' => 14,
            'hold_minutes' => 30,
        ]);
        $future = $this->futureDate($offset);
        $saved = $service->saveWindow($this->scope(), $window + [
            'weekday' => $future['weekday'],
            'start_time' => '09:00',
            'end_time' => '11:00',
            'capacity' => 2,
            'fee_minor' => 0,
            'currency' => 'VND',
        ]);
        return [$service, $saved, $future['date']];
    }

    private ?string $variantId = null;

    private function variantId(): string
    {
        if ($this->variantId !== null) {
            return $this->variantId;
        }
        $productId = Ids::new();
        $this->variantId = Ids::new();
        Product::create([
            'id' => $productId, 'name' => 'Widget ' . $productId, 'slug' => 'widget-' . $productId,
            'type' => 'simple', 'status' => 'active', 'store_id' => 'default', 'channel_id' => 'web',
            'locale' => 'en', 'currency' => 'VND',
        ]);
        (new CartRepository())->createVariant([
            'id' => $this->variantId, 'product_id' => $productId,
            'sku' => 'DS-' . $this->variantId, 'price_minor' => 100000,
        ]);
        (new InventoryRepository())->setOnHand($this->variantId, 100, 'test');
        return $this->variantId;
    }

    /** Cart with one line: an empty cart may not hold a delivery seat. @return array{cart_id: string, cart_token: string} */
    private function openCart(string $currency = 'VND'): array
    {
        $cart = $this->carts->open(null, $currency);
        $cartId = (string) ($cart['id'] ?? '');
        $this->carts->addLine($cartId, $this->variantId(), 1);
        return [
            'cart_id' => $cartId,
            'cart_token' => (string) ($cart['access_token'] ?? ''),
        ];
    }

    public function testManifestAndMigrationDeclareScopedDeliverySlots(): void
    {
        self::assertContains(DeliverySlotsExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new DeliverySlotsExtension())->manifest();
        self::assertSame('siro/delivery-slots', $manifest['id']);
        self::assertSame(['delivery-slots:read', 'delivery-slots:manage'], $manifest['capabilities']);
        self::assertSame('migrations/20261206220001_create_ext_delivery_slots.php', $manifest['migrations'][0]);
        self::assertSame(['checkout'], $manifest['slots']['storefront']);
        self::assertSame('admin/settings', $manifest['admin']['panels'][0]['endpoint']);
        self::assertSame('admin/bookings', $manifest['admin']['panels'][3]['endpoint']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/DeliverySlots/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/delivery-slots', $package['id'] ?? null);
        self::assertSame(['checkout'], $package['slots']['storefront'] ?? null);

        $this->enablePlugin();
        foreach ([
            'ext_delivery_slots', 'ext_delivery_slot_windows', 'ext_delivery_slot_blackouts',
            'ext_delivery_slot_occupancy', 'ext_delivery_slot_bookings',
        ] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enablePlugin();
        $noAuth = $this->call('GET', '/api/ext/siro/delivery-slots/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/delivery-slots/admin/windows', [], $this->headers($viewer['access']));
        self::assertSame(403, $denied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/delivery-slots/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(200, $allowed['status']);
        self::assertIsArray($allowed['json']);
        self::assertFalse($allowed['json']['data']['enabled']);
        self::assertArrayHasKey('resolved_timezone', $allowed['json']['data']);
        self::assertArrayHasKey('table', $allowed['json']['data']);

        // Public availability works without auth, empty while disabled.
        $public = $this->call('GET', '/api/ext/siro/delivery-slots/public/availability', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        self::assertIsArray($public['json']);
        self::assertFalse($public['json']['data']['enabled']);
        self::assertSame([], $public['json']['data']['days']);
        self::assertNotSame('', (string) $public['json']['data']['timezone']);
    }

    public function testAvailabilityHonoursBlackoutCutoffAndCapacity(): void
    {
        [$service, $window, $date] = $this->configured(2, [], ['capacity' => 1]);
        $availability = $service->availability($this->scope());
        self::assertTrue($availability['enabled']);
        self::assertSame('Asia/Ho_Chi_Minh', $availability['timezone']);
        $day = $this->dayFor($availability, $date);
        self::assertNotNull($day);
        self::assertCount(1, $day['slots']);
        self::assertTrue($day['slots'][0]['available']);
        self::assertSame(1, $day['slots'][0]['remaining']);

        // Blackout closes the day.
        $service->saveBlackout($this->scope(), ['blackout_date' => $date, 'reason' => 'Tet holiday']);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertTrue($day['blackout']);
        self::assertFalse($day['slots'][0]['available']);
        self::assertSame('blackout', $day['slots'][0]['unavailable_reason']);
        $cart = $this->openCart();
        try {
            $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $date, (string) $window['id']);
            self::fail('blackout select must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('unavailable', $exception->getMessage());
        }
        $service->deleteBlackout($this->scope(), $date);

        // A cutoff longer than the lead time closes the slot.
        $service->save($this->scope(), ['cutoff_hours' => 24 * 10]);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame('cutoff', $day['slots'][0]['unavailable_reason']);
        $service->save($this->scope(), ['cutoff_hours' => 0]);

        // Capacity 1: first hold takes the seat, second cart is refused.
        $first = $this->openCart();
        $held = $service->select($this->scope(), $first['cart_id'], $first['cart_token'], $date, (string) $window['id']);
        self::assertSame('held', $held['state']);
        self::assertSame($date, $held['slot_date']);
        self::assertSame('Asia/Ho_Chi_Minh', $held['timezone']);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(0, $day['slots'][0]['remaining']);
        self::assertSame('full', $day['slots'][0]['unavailable_reason']);

        $second = $this->openCart();
        try {
            $service->select($this->scope(), $second['cart_id'], $second['cart_token'], $date, (string) $window['id']);
            self::fail('overbook select must throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('fully booked', $exception->getMessage());
        }

        // Re-selecting the same slot extends the same hold, no double seat.
        $again = $service->select($this->scope(), $first['cart_id'], $first['cart_token'], $date, (string) $window['id']);
        self::assertSame($held['id'], $again['id']);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(1, $day['slots'][0]['booked']);

        // Release returns the seat.
        self::assertTrue($service->releaseSelection($first['cart_id'], $first['cart_token'])['released']);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(1, $day['slots'][0]['remaining']);
    }

    public function testExpiredHoldIsSweptAndSeatReusable(): void
    {
        [$service, $window, $date] = $this->configured(2, [], ['capacity' => 1]);
        $first = $this->openCart();
        $held = $service->select($this->scope(), $first['cart_id'], $first['cart_token'], $date, (string) $window['id']);
        // Force the hold stale.
        $stmt = Database::connection()->prepare(
            'UPDATE ext_delivery_slot_bookings SET expires_at = ? WHERE id = ?'
        );
        self::assertInstanceOf(\PDOStatement::class, $stmt);
        $stmt->execute([date('Y-m-d H:i:s', time() - 60), $held['id']]);

        self::assertNull($service->selectionForCart($first['cart_id'], $first['cart_token']));
        $second = $this->openCart();
        $reheld = $service->select($this->scope(), $second['cart_id'], $second['cart_token'], $date, (string) $window['id']);
        self::assertSame('held', $reheld['state']);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(1, $day['slots'][0]['booked']);
    }

    public function testSelectRejectsBadTokenWrongWeekdayAndOutsideWindow(): void
    {
        [$service, $window, $date] = $this->configured(2);
        $cart = $this->openCart();
        try {
            $service->select($this->scope(), $cart['cart_id'], str_repeat('a', 64), $date, (string) $window['id']);
            self::fail('bad token must throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('not authorized', $exception->getMessage());
        }
        // Same weekday next week is inside the 14-day window; +20 days is not.
        $far = $this->futureDate(20);
        try {
            $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $far['date'], (string) $window['id']);
            self::fail('outside booking window must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('booking window', $exception->getMessage());
        }
        $wrongDay = $this->futureDate(3);
        try {
            $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $wrongDay['date'], (string) $window['id']);
            self::fail('wrong weekday must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('does not run', $exception->getMessage());
        }
    }

    public function testOrderPlacedAttachesBookingFeeChargedAndCancelReleases(): void
    {
        [$service, $window, $date] = $this->configured(2, [], [
            'capacity' => 1,
            'fee_minor' => 30000,
            'currency' => 'VND',
        ]);
        $cart = $this->openCart();
        $held = $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $date, (string) $window['id']);
        self::assertSame(30000, $held['fee_minor']);

        // The fee adjuster prices the held slot into the quote.
        $quote = $this->quotes->quote($cart['cart_id']);
        self::assertSame(30000, (int) ($quote['shipping_minor'] ?? -1), (string) json_encode($quote));

        $placed = $this->checkout->place(
            $cart['cart_id'],
            'delivery-slots-' . bin2hex(random_bytes(6)),
            'buyer@example.com',
            null,
            ['store_id' => 'default', 'channel_id' => 'web']
        );
        $orderId = (string) ($placed['id'] ?? '');
        self::assertNotSame('', $orderId);
        self::assertSame(130000, (int) ($placed['grand_total_minor'] ?? 0));

        $booking = $service->bookingForOrder($orderId);
        self::assertNotNull($booking);
        self::assertSame('booked', $booking['state']);
        self::assertSame($date, $booking['slot_date']);
        self::assertSame('09:00', $booking['start_time']);

        // Admin sees the order by slot/day.
        $adminRows = $service->bookings($this->scope(), $date, 'booked');
        self::assertCount(1, $adminRows);
        self::assertSame((string) ($placed['number'] ?? ''), (string) $adminRows[0]['order_number']);

        // Slot is full for the next shopper...
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(0, $day['slots'][0]['remaining']);

        // ...until the order is cancelled, which releases the seat once.
        /** @var OrderAdminService $orderAdmin */
        $orderAdmin = Container::getInstance()->make(OrderAdminService::class);
        $orderAdmin->transition($orderId, 'cancelled', 'test-admin', 'customer cancelled');
        $booking = $service->bookingForOrder($orderId);
        self::assertNotNull($booking);
        self::assertSame('cancelled', $booking['state']);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(1, $day['slots'][0]['remaining']);
        self::assertSame(0, $day['slots'][0]['booked']);
    }

    public function testHttpPublicContractAndAdminPanels(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $future = $this->futureDate(2);

        $saved = $this->call('PUT', '/api/ext/siro/delivery-slots/admin/settings', [
            'enabled' => true, 'timezone' => 'Asia/Ho_Chi_Minh', 'cutoff_hours' => 0,
            'booking_window_days' => 14, 'hold_minutes' => 30,
        ], $this->headers($admin['access']));
        self::assertSame(200, $saved['status'], (string) json_encode($saved['json']));

        $window = $this->call('PUT', '/api/ext/siro/delivery-slots/admin/windows', [
            'weekday' => $future['weekday'], 'start_time' => '13:00', 'end_time' => '15:00',
            'capacity' => 3, 'fee_minor' => 15000, 'currency' => 'VND', 'label' => 'Afternoon',
        ], $this->headers($admin['access']));
        self::assertSame(200, $window['status'], (string) json_encode($window['json']));
        self::assertIsArray($window['json']);
        $windowId = (string) $window['json']['data']['id'];

        $availability = $this->call('GET', '/api/ext/siro/delivery-slots/public/availability', [], $this->scopeHeaders());
        self::assertSame(200, $availability['status']);
        self::assertIsArray($availability['json']);
        self::assertTrue($availability['json']['data']['enabled']);
        self::assertSame('Asia/Ho_Chi_Minh', $availability['json']['data']['timezone']);

        $cart = $this->openCart();
        $select = $this->call('POST', '/api/ext/siro/delivery-slots/public/select', [
            'cart_id' => $cart['cart_id'], 'cart_token' => $cart['cart_token'],
            'date' => $future['date'], 'window_id' => $windowId,
        ], $this->scopeHeaders());
        self::assertSame(200, $select['status'], (string) json_encode($select['json']));
        self::assertIsArray($select['json']);
        self::assertSame('held', $select['json']['data']['selection']['state']);

        $selection = $this->call('GET', '/api/ext/siro/delivery-slots/public/selection', [], $this->scopeHeaders(), [
            'cart_id' => $cart['cart_id'], 'cart_token' => $cart['cart_token'],
        ]);
        self::assertSame(200, $selection['status']);
        self::assertIsArray($selection['json']);
        self::assertSame($future['date'], $selection['json']['data']['selection']['slot_date']);

        foreach (['settings', 'windows', 'blackouts', 'bookings', 'status'] as $panel) {
            $response = $this->call('GET', '/api/ext/siro/delivery-slots/admin/' . $panel, [], $this->headers($admin['access']));
            self::assertSame(200, $response['status'], $panel);
            self::assertIsArray($response['json']);
            self::assertArrayHasKey('table', $response['json']['data'], $panel);
        }

        $invalid = $this->call('PUT', '/api/ext/siro/delivery-slots/admin/windows', [
            'weekday' => 9, 'start_time' => '25:00', 'end_time' => '26:00',
        ], $this->headers($admin['access']));
        self::assertSame(422, $invalid['status']);
    }

    public function testScopeIsolation(): void
    {
        [$service, $window, $date] = $this->configured(2, [], ['capacity' => 1]);
        $other = new CommerceScope('other-store', 'web', 'en', 'VND');
        self::assertFalse($service->availability($other)['enabled']);
        self::assertSame([], $service->windows($other));
        $cart = $this->openCart();
        $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $date, (string) $window['id']);
        self::assertSame([], $service->bookings($other));
        self::assertCount(1, $service->bookings($this->scope(), $date));
    }

    public function testRequireSlotVetoesPlaceWithoutHoldAndEmptyCartCannotHold(): void
    {
        [$service, $window, $date] = $this->configured(2, ['require_slot' => true], ['capacity' => 2]);

        // Empty cart cannot squat a seat.
        $empty = $this->carts->open(null, 'VND');
        try {
            $service->select(
                $this->scope(),
                (string) ($empty['id'] ?? ''),
                (string) ($empty['access_token'] ?? ''),
                $date,
                (string) $window['id']
            );
            self::fail('empty cart select must throw');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Add items', $exception->getMessage());
        }

        // require_slot: placing without a held slot is vetoed pre-order.
        $cart = $this->openCart();
        try {
            $this->checkout->place(
                $cart['cart_id'],
                'delivery-slots-' . bin2hex(random_bytes(6)),
                'buyer@example.com',
                null,
                ['store_id' => 'default', 'channel_id' => 'web', 'currency' => 'VND']
            );
            self::fail('place without required slot must be vetoed');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('delivery window', $exception->getMessage());
        }

        // With a hold the same cart places and the booking attaches.
        $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $date, (string) $window['id']);
        $placed = $this->checkout->place(
            $cart['cart_id'],
            'delivery-slots-' . bin2hex(random_bytes(6)),
            'buyer@example.com',
            null,
            ['store_id' => 'default', 'channel_id' => 'web', 'currency' => 'VND']
        );
        $booking = $service->bookingForOrder((string) ($placed['id'] ?? ''));
        self::assertNotNull($booking);
        self::assertSame('booked', $booking['state']);
    }

    public function testRefundedOrderReleasesSeatAndDeleteWindowGuarded(): void
    {
        [$service, $window, $date] = $this->configured(2, [], [
            'capacity' => 1, 'fee_minor' => 30000, 'currency' => 'VND',
        ]);
        $cart = $this->openCart();
        $held = $service->select($this->scope(), $cart['cart_id'], $cart['cart_token'], $date, (string) $window['id']);
        self::assertSame(30000, $service->heldFeeForCart($cart['cart_id'], 'VND', $this->scope()));

        // Disabling the settings stops the fee (picker is gone too).
        $service->save($this->scope(), ['enabled' => false]);
        self::assertSame(0, $service->heldFeeForCart($cart['cart_id'], 'VND', $this->scope()));
        $service->save($this->scope(), ['enabled' => true]);

        // A window with a live future hold cannot be deleted.
        try {
            $service->deleteWindow($this->scope(), (string) $window['id']);
            self::fail('deleteWindow with live hold must throw');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('disable it instead', $exception->getMessage());
        }

        // Full refund releases the seat exactly like a cancellation.
        $placed = $this->checkout->place(
            $cart['cart_id'],
            'delivery-slots-' . bin2hex(random_bytes(6)),
            'buyer@example.com',
            null,
            ['store_id' => 'default', 'channel_id' => 'web', 'currency' => 'VND']
        );
        $orderId = (string) ($placed['id'] ?? '');
        self::assertSame('booked', $service->bookingForOrder($orderId)['state'] ?? null);
        $service->onOrderTransitioned(['order_id' => $orderId, 'from' => 'paid', 'to' => 'refunded']);
        self::assertSame('cancelled', $service->bookingForOrder($orderId)['state'] ?? null);
        $day = $this->dayFor($service->availability($this->scope()), $date);
        self::assertNotNull($day);
        self::assertSame(1, $day['slots'][0]['remaining']);
        self::assertSame($held['id'], $service->bookingForOrder($orderId)['id'] ?? null);
    }

    public function testPublicSelectBadTokenIs403(): void
    {
        [$service, $window, $date] = $this->configured(2);
        $cart = $this->openCart();
        $response = $this->call('POST', '/api/ext/siro/delivery-slots/public/select', [
            'cart_id' => $cart['cart_id'], 'cart_token' => str_repeat('b', 64),
            'date' => $date, 'window_id' => (string) $window['id'],
        ], $this->scopeHeaders());
        self::assertSame(403, $response['status'], (string) json_encode($response['json']));
        self::assertNotNull($service);
    }

    public function testPackageAndQitLitePass(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ext-zip unavailable in this PHP build');
        }
        $dir = $this->basePath() . '/app/Extensions/Siro/DeliverySlots';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'delivery-slots-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enablePlugin();
        $admin = $this->token('admin');
        $this->call('PUT', '/api/ext/siro/delivery-slots/admin/settings', [
            'enabled' => true,
        ], $this->headers($admin['access']));

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(DeliverySlotsExtension::id());
        $this->remountRoutes();
        $gone = $this->call('GET', '/api/ext/siro/delivery-slots/admin/settings', [], $this->headers($admin['access']));
        self::assertSame(404, $gone['status']);
        self::assertFalse(ShippingFeeAdjusterRegistry::has());

        $lifecycle->uninstall(DeliverySlotsExtension::id(), true);
        foreach ([
            'ext_delivery_slots', 'ext_delivery_slot_windows', 'ext_delivery_slot_blackouts',
            'ext_delivery_slot_occupancy', 'ext_delivery_slot_bookings',
        ] as $table) {
            self::assertSame([], $this->tableNamesLike($table), $table);
        }
    }

    /**
     * @param array<string, mixed> $availability
     * @return array<string, mixed>|null
     */
    private function dayFor(array $availability, string $date): ?array
    {
        $days = $availability['days'] ?? [];
        if (!is_array($days)) {
            return null;
        }
        foreach ($days as $day) {
            if (is_array($day) && ($day['date'] ?? null) === $date) {
                return $day;
            }
        }
        return null;
    }
}
