<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Checkout\Application\PlaceOrderService;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * End-to-end PlaceOrderService tests through the real checkout ports
 * (cart / order / inventory / promotion / payment / state / snapshot).
 * COD is the offline provider, so authorize never leaves the process.
 */
final class PlaceOrderServiceTest extends TestCase
{
    private PlaceOrderService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceNativeProvider())->register();
        (new CommerceCheckoutProvider())->register();
        $this->service = Container::getInstance()->make(PlaceOrderService::class);
    }

    // ---------------------------------------------------------------- seeds

    private function seedProduct(string $id, string $type = 'simple', string $mode = 'component_sum'): void
    {
        Database::table('products')->insert([
            'id' => $id, 'name' => 'Product ' . $id, 'slug' => 'product-' . $id,
            'status' => 'published', 'type' => $type, 'bundle_pricing_mode' => $mode,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedVariant(string $id, string $productId, int $priceMinor): void
    {
        Database::table('product_variants')->insert([
            'id' => $id, 'product_id' => $productId, 'sku' => 'SKU-' . $id, 'price_minor' => $priceMinor,
        ]);
    }

    private function seedStock(string $variantId, int $onHand): void
    {
        if ($this->countRows('inventory_sources', 'source_id = ?', ['default']) === 0) {
            Database::table('inventory_sources')->insert([
                'id' => Ids::new(), 'source_id' => 'default', 'priority' => 0, 'cost_minor' => 0, 'distance_km' => 0,
            ]);
        }
        Database::table('inventory_items')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'on_hand' => $onHand, 'reserved' => 0, 'low_threshold' => 0,
        ]);
    }

    private function seedCart(string $cartId, string $state = 'open'): void
    {
        Database::table('carts')->insert([
            'id' => $cartId, 'customer_id' => null, 'currency' => 'VND', 'state' => $state,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function seedLine(string $cartId, string $variantId, int $qty, int $priceMinor, array $extra = []): void
    {
        Database::table('cart_lines')->insert(array_merge([
            'id' => Ids::new(), 'cart_id' => $cartId, 'variant_id' => $variantId,
            'qty' => $qty, 'unit_price_minor' => $priceMinor,
        ], $extra));
    }

    /** Seeds a simple product + variant + stock + open cart with one line. Returns [cartId, variantId]. */
    private function seedSimpleCart(string $cartId, int $qty = 2, int $priceMinor = 50000, int $onHand = 10): array
    {
        $productId = Ids::new();
        $variantId = Ids::new();
        $this->seedProduct($productId);
        $this->seedVariant($variantId, $productId, $priceMinor);
        $this->seedStock($variantId, $onHand);
        $this->seedCart($cartId);
        $this->seedLine($cartId, $variantId, $qty, $priceMinor);
        return [$cartId, $variantId];
    }

    private function countRows(string $table, string $where = '', array $params = []): int
    {
        $rows = Database::select('SELECT COUNT(*) AS n FROM ' . $table . ($where !== '' ? ' WHERE ' . $where : ''), $params);
        return (int) ($rows[0]['n'] ?? 0);
    }

    // ---------------------------------------------------------------- tests

    public function testPlaceHappyPathCodGuest(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-happy-1');
        $result = $this->service->place($cartId, 'idem-happy-1', 'guest@example.com');

        // place() returns the persisted order row (plus the guest token).
        self::assertSame(100000, (int) ($result['grand_total_minor'] ?? 0));
        self::assertSame('VND', $result['currency']);
        self::assertSame('awaiting_payment', $result['state']);
        self::assertNotEmpty($result['id']);
        self::assertNotEmpty($result['guest_access_token']);
        $orderId = (string) $result['id'];

        $order = Database::select('SELECT * FROM orders WHERE id = ?', [$orderId]);
        self::assertCount(1, $order);
        self::assertSame('awaiting_payment', $order[0]['state']);
        self::assertSame(100000, (int) $order[0]['grand_total_minor']);
        self::assertSame(100000, (int) $order[0]['subtotal_minor']);

        $payment = Database::select('SELECT * FROM payments WHERE order_id = ?', [$orderId]);
        self::assertCount(1, $payment);
        self::assertSame('authorized', $payment[0]['state']);
        self::assertSame('cod', $payment[0]['provider']);

        $cart = Database::select('SELECT state FROM carts WHERE id = ?', [$cartId]);
        self::assertSame('converted', $cart[0]['state']);

        $reservation = Database::select('SELECT state FROM reservations WHERE cart_id = ?', [$cartId]);
        self::assertNotSame([], $reservation);
        self::assertSame('committed', $reservation[0]['state']);
    }

    public function testPlaceIdempotentReplayReturnsSameOrder(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-replay-1');
        $first = $this->service->place($cartId, 'idem-replay-1');
        $second = $this->service->place($cartId, 'idem-replay-1');

        self::assertSame($first['id'], $second['id']);
        self::assertSame(1, $this->countRows('orders', 'idempotency_key = ?', ['idem-replay-1']));
    }

    public function testPlaceRejectsEmptyIdempotencyKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Idempotency-Key is required');
        $this->service->place('cart-nope', '');
    }

    public function testPlaceRejectsUnsupportedProvider(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-badprov-1');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported payment provider: bogus');
        $this->service->place($cartId, 'idem-badprov-1', null, null, null, 'bogus');
    }

    public function testPlaceCardProviderMapsToCod(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-card-1');
        $result = $this->service->place($cartId, 'idem-card-1', null, null, null, 'card');
        self::assertSame(100000, (int) ($result['grand_total_minor'] ?? 0));
        $payment = Database::select('SELECT provider FROM payments WHERE order_id = ?', [(string) $result['id']]);
        self::assertSame('cod', $payment[0]['provider']);
    }

    public function testPlaceRejectsMissingCart(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cart not available');
        $this->service->place('cart-missing', 'idem-missing-1');
    }

    public function testPlaceRejectsEmptyCart(): void
    {
        $this->seedCart('cart-empty-1');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cart is empty');
        $this->service->place('cart-empty-1', 'idem-empty-1');
    }

    public function testPlaceRejectsClosedCart(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-closed-1');
        Database::table('carts')->where('id', $cartId)->update(['state' => 'converted']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cart not available');
        $this->service->place($cartId, 'idem-closed-1');
    }

    public function testPlaceRejectsInvalidLine(): void
    {
        $cartId = 'cart-badline-1';
        $this->seedCart($cartId);
        $this->seedLine($cartId, Ids::new(), 0, 50000);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cart line');
        $this->service->place($cartId, 'idem-badline-1');
    }

    public function testPlaceOutOfStockRollsBackWithoutOrder(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-oos-1', 2, 50000, 1);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Out of stock');
        try {
            $this->service->place($cartId, 'idem-oos-1');
        } finally {
            self::assertSame(0, $this->countRows('orders', 'idempotency_key = ?', ['idem-oos-1']));
        }
    }

    public function testPlaceBundleComponentSum(): void
    {
        $cartId = 'cart-bundle-1';
        $bundleId = Ids::new();
        $this->seedProduct($bundleId, 'bundle', 'component_sum');
        $bundleVariantId = Ids::new();
        $this->seedVariant($bundleVariantId, $bundleId, 0);

        $comp1Product = Ids::new();
        $comp1Variant = Ids::new();
        $this->seedProduct($comp1Product);
        $this->seedVariant($comp1Variant, $comp1Product, 30000);
        $this->seedStock($comp1Variant, 10);

        $comp2Product = Ids::new();
        $comp2Variant = Ids::new();
        $this->seedProduct($comp2Product);
        $this->seedVariant($comp2Variant, $comp2Product, 20000);
        $this->seedStock($comp2Variant, 10);

        Database::table('product_components')->insert([
            'id' => Ids::new(), 'product_id' => $bundleId, 'component_variant_id' => $comp1Variant, 'qty' => 1,
        ]);
        Database::table('product_components')->insert([
            'id' => Ids::new(), 'product_id' => $bundleId, 'component_variant_id' => $comp2Variant, 'qty' => 2,
        ]);

        $this->seedCart($cartId);
        $this->seedLine($cartId, $bundleVariantId, 1, 0);

        $result = $this->service->place($cartId, 'idem-bundle-1');
        // 1 x 30000 + 2 x 20000 = 70000.
        self::assertSame(70000, (int) ($result['grand_total_minor'] ?? 0));
        $order = Database::select('SELECT * FROM orders WHERE id = ?', [(string) $result['id']]);
        self::assertSame(70000, (int) $order[0]['subtotal_minor']);
        // Both component variants were reserved and committed.
        $reservations = Database::select('SELECT state FROM reservations WHERE cart_id = ?', [$cartId]);
        self::assertCount(2, $reservations);
        foreach ($reservations as $reservation) self::assertSame('committed', $reservation['state']);
    }

    public function testPlaceBookingLineWithoutSlotThrows(): void
    {
        $cartId = 'cart-booking-1';
        $productId = Ids::new();
        $variantId = Ids::new();
        $this->seedProduct($productId, 'booking');
        $this->seedVariant($variantId, $productId, 80000);
        $this->seedCart($cartId);
        $this->seedLine($cartId, $variantId, 1, 80000);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Booking slot_start is required');
        $this->service->place($cartId, 'idem-booking-1');
    }

    public function testPlacePreorderLineSkipsReservation(): void
    {
        $cartId = 'cart-preorder-1';
        $productId = Ids::new();
        $variantId = Ids::new();
        $this->seedProduct($productId);
        $this->seedVariant($variantId, $productId, 60000);
        $this->seedCart($cartId);
        $this->seedLine($cartId, $variantId, 1, 60000, ['is_preorder' => 1]);

        $result = $this->service->place($cartId, 'idem-preorder-1');
        self::assertSame(60000, (int) ($result['grand_total_minor'] ?? 0));
        self::assertSame(0, $this->countRows('reservations', 'cart_id = ?', [$cartId]));
    }

    public function testPlaceRejectsInvalidFulfillmentMethod(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-fulfill-1');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Fulfillment method is invalid');
        // place(cart, key, guest, coupon, scope, provider, member, giftCode, giftCodes, fulfillmentMethod, pickupPoint)
        $this->service->place($cartId, 'idem-fulfill-1', null, null, null, null, null, null, null, 'drone');
    }

    public function testPlacePickupRequiresPoint(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-pickup-1');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Pickup point is required for pickup');
        $this->service->place($cartId, 'idem-pickup-1', null, null, null, null, null, null, null, 'pickup');
    }

    public function testPlacePickupPointWithoutPickupFulfillmentThrows(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-pickup2-1');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Pickup point requires pickup fulfillment');
        $this->service->place($cartId, 'idem-pickup2-1', null, null, null, null, null, null, null, null, 'POINT-1');
    }

    public function testPlaceUnknownGiftCodeThrows(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gift-1');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Gift code is unknown, bound, or inactive');
        $this->service->place($cartId, 'idem-gift-1', null, null, null, null, null, null, ['NOPE-CODE']);
    }
}
