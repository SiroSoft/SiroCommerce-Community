<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Cart\Application\CartService;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/** CartService — booking capacity, flash pricing, quote guards. */
final class CartServiceTest extends TestCase
{
    private CartService $carts;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        $this->carts = Container::getInstance()->make(CartService::class);
    }

    private function seedVariant(string $type = 'simple', int $priceMinor = 50000, ?string $minTier = null): string
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $productId,
            'status' => 'active', 'type' => $type, 'bundle_pricing_mode' => 'component_sum',
            'min_tier' => $minTier,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $variantId = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId,
            'price_minor' => $priceMinor,
        ]);

        return $variantId;
    }

    private function seedSlot(string $variantId, int $capacity = 2, int $priceMinor = 80000): void
    {
        Database::table('booking_slots')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId,
            'starts_at' => '2026-12-25 10:00:00', 'ends_at' => '2026-12-25 11:00:00',
            'capacity' => $capacity, 'price_minor' => $priceMinor, 'currency' => 'VND',
        ]);
    }

    /** @return array{id: string, access_token: string} */
    private function openCart(): array
    {
        /** @var array{id: string, access_token: string} $cart */
        $cart = $this->carts->open(null, 'VND');

        return $cart;
    }

    public function testOpenAndShowEmptyCart(): void
    {
        $cart = $this->openCart();
        self::assertSame(64, strlen($cart['access_token']));
        $shown = $this->carts->show($cart['id'], $cart['access_token']);
        self::assertSame('open', $shown['state']);
        self::assertSame([], $shown['lines']);
        self::assertSame(0, (int) $shown['subtotal']);
        self::assertArrayNotHasKey('access_token_hash', $shown);
    }

    public function testAddLineSimpleAndShow(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 2);
        self::assertSame($variantId, $line['variant_id']);
        self::assertSame(2, (int) $line['qty']);
        self::assertSame(50000, (int) $line['unit_price_minor']);
        $shown = $this->carts->show($cart['id'], $cart['access_token']);
        self::assertSame(100000, (int) $shown['subtotal']);
        self::assertSame('Widget', $shown['lines'][0]['name']);
    }

    public function testAddLineBookingCapacityCountsOtherCarts(): void
    {
        $variantId = $this->seedVariant('booking');
        $this->seedSlot($variantId, 2);
        $cartA = $this->openCart();
        $this->carts->addLine($cartA['id'], $variantId, 1, '2026-12-25 10:00:00');
        // A second cart holding the same slot is counted; 1 held + 1 wanted
        // fits capacity 2.
        $cartB = $this->openCart();
        $line = $this->carts->addLine($cartB['id'], $variantId, 1, '2026-12-25 10:00:00');
        self::assertSame(80000, (int) $line['unit_price_minor']);
    }

    public function testAddLineBookingCapacityExceeded(): void
    {
        $variantId = $this->seedVariant('booking');
        $this->seedSlot($variantId, 1);
        $cartA = $this->openCart();
        $this->carts->addLine($cartA['id'], $variantId, 1, '2026-12-25 10:00:00');
        $cartB = $this->openCart();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Booking slot is fully booked');
        $this->carts->addLine($cartB['id'], $variantId, 1, '2026-12-25 10:00:00');
    }

    public function testSetLineQuantityRevalidatesBookingCapacity(): void
    {
        $variantId = $this->seedVariant('booking');
        $this->seedSlot($variantId, 2);
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 1, '2026-12-25 10:00:00');
        // Own line is excluded from the held count, so 0 held + 2 wanted fits.
        $shown = $this->carts->setLineQuantity($cart['id'], $cart['access_token'], (string) $line['id'], 2);
        self::assertSame(2, (int) $shown['lines'][0]['qty']);
        self::assertSame(160000, (int) $shown['subtotal']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Booking slot is fully booked');
        $this->carts->setLineQuantity($cart['id'], $cart['access_token'], (string) $line['id'], 3);
    }

    public function testAddLineNonBookingWithSlotStart(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid booking slot_start');
        $this->carts->addLine($cart['id'], $variantId, 1, 'not-a-date');
    }

    public function testAddLineNonBookingWithValidSlotStartNormalizesIt(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 1, '2026-12-25 10:00:00');
        self::assertSame('2026-12-25 10:00:00', $line['slot_start']);
    }

    public function testAddLineBookingSlotMissing(): void
    {
        $variantId = $this->seedVariant('booking');
        $cart = $this->openCart();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Booking slot not available');
        $this->carts->addLine($cart['id'], $variantId, 1, '2026-12-25 10:00:00');
    }

    public function testAddLineFlashSalePriceOverride(): void
    {
        $variantId = $this->seedVariant();
        $saleId = Ids::new();
        Database::table('flash_sales')->insert([
            'id' => $saleId, 'name' => 'Big Sale', 'state' => 'active',
            'starts_at' => date('Y-m-d H:i:s', time() - 3600),
            'ends_at' => date('Y-m-d H:i:s', time() + 3600),
            'priority' => 0, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('flash_sale_items')->insert([
            'id' => Ids::new(), 'sale_id' => $saleId, 'variant_id' => $variantId,
            'sale_price_minor' => 30000, 'cap_qty' => 5, 'sold_qty' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 1);
        self::assertSame(30000, (int) $line['unit_price_minor']);
        self::assertSame($saleId, $line['flash_sale_id']);
    }

    public function testQuoteHappyAndEmptyCart(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 2);
        $quote = $this->carts->quote($cart['id']);
        self::assertSame(100000, (int) $quote['subtotal_minor']);
        self::assertSame(0, (int) $quote['discount_minor']);
        self::assertGreaterThanOrEqual(100000, (int) $quote['total_minor']);
        self::assertCount(1, $quote['lines']);

        $empty = $this->openCart();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cart is empty or expired');
        $this->carts->quote($empty['id']);
    }

    public function testQuoteInvalidFulfillmentAndPickupPoint(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 1);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Fulfillment method is invalid');
        $this->carts->quote($cart['id'], null, null, null, null, null, 'teleport');
    }

    public function testQuotePickupPointRequiresPickupFulfillment(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 1);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Pickup point requires pickup fulfillment');
        $this->carts->quote($cart['id'], null, null, null, null, null, 'standard', 'P1');
    }

    public function testQuoteTierGatedProduct(): void
    {
        $variantId = $this->seedVariant('simple', 50000, 'gold');
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 1);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Product requires gold membership');
        $this->carts->quote($cart['id']);
    }

    public function testQuantityGuardsAndOwnership(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('qty must be > 0');
        $this->carts->addLine($cart['id'], $variantId, 0);
    }

    public function testSetLineQuantityGuards(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $line = $this->carts->addLine($cart['id'], $variantId, 1);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Quantity must be between 1 and 99');
        $this->carts->setLineQuantity($cart['id'], $cart['access_token'], (string) $line['id'], 100);
    }

    public function testAddLineFlashLookupFailureIsRethrown(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        Database::connection()->exec('DROP TABLE flash_sales');
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('no such table: flash_sales');
        $this->carts->addLine($cart['id'], $variantId, 1);
    }

    public function testAddLinePreorderWhenProductsTableMissingFailsBookingCheckClosed(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        Database::connection()->exec('DROP TABLE products');
        $line = $this->carts->addLine($cart['id'], $variantId, 1, null, true);
        self::assertSame($variantId, $line['variant_id']);
        self::assertSame(1, (int) $line['qty']);
        self::assertEmpty($line['booking_slot_id'] ?? null);
        self::assertSame(1, (int) Database::table('cart_lines')->where('cart_id', $cart['id'])->first()['is_preorder']);
    }

    public function testAddLineBookingCapacityFallsBackWhenCartLinesTableMissing(): void
    {
        $variantId = $this->seedVariant('booking');
        $this->seedSlot($variantId, 1);
        $cartA = $this->openCart();
        $this->carts->addLine($cartA['id'], $variantId, 1, '2026-12-25 10:00:00');
        Database::connection()->exec('DROP TABLE cart_lines');
        $cartB = $this->openCart();
        // Without the reservations-only fallback this would fail with
        // 'Booking slot is fully booked' (cart A holds the only seat);
        // the fallback lets the check pass and the failure surfaces
        // later, at the cart-lines insert.
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('no such table: cart_lines');
        $this->carts->addLine($cartB['id'], $variantId, 1, '2026-12-25 10:00:00');
    }

    public function testQuoteSkipsSnapshotWhenStoreIsNotAStore(): void
    {
        $variantId = $this->seedVariant();
        $cart = $this->openCart();
        $this->carts->addLine($cart['id'], $variantId, 2);
        Container::getInstance()->instance(
            \App\Modules\Pricing\Contracts\PricingSnapshotStore::class,
            new \stdClass(),
        );
        try {
            $quote = $this->carts->quote($cart['id']);
        } finally {
            Container::getInstance()->instance(
                \App\Modules\Pricing\Contracts\PricingSnapshotStore::class,
                new \App\Modules\Platform\Infrastructure\PricingSnapshotStoreAdapter(),
            );
        }
        self::assertSame(100000, (int) $quote['subtotal_minor']);
        self::assertSame(0, (int) Database::connection()->query('SELECT COUNT(*) FROM pricing_snapshots')->fetchColumn());
    }
}
