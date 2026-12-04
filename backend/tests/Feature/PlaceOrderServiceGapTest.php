<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Checkout\Application\PlaceOrderService;
use App\Modules\Checkout\Contracts\CartPort;
use App\Modules\Checkout\Contracts\InventoryPort;
use App\Modules\Checkout\Contracts\OrderPort;
use App\Modules\Checkout\Contracts\OrderStatePort;
use App\Modules\Checkout\Contracts\PromotionPort;
use App\Modules\Payment\Application\PaymentOperationService;
use App\Modules\Payment\Contracts\PaymentProvider;
use App\Modules\Payment\Domain\PaymentOperation;
use App\Modules\Pricing\Contracts\PricingSnapshotStore;
use App\Modules\Promotion\Application\PromotionRuleService;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * PlaceOrderService gap coverage: member-discount catch, tier gate,
 * coupon-preview error, booking slot reservation, snapshot + promotion
 * rule evidence, concurrent idempotency replay, and the payment
 * authorize failure / unknown / redirect branches.
 */
final class PlaceOrderServiceGapTest extends TestCase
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

    // ------------------------------------------------------------------ seeds

    /** @param array<string, mixed> $extra */
    private function seedProduct(string $id, string $type = 'simple', string $mode = 'component_sum', array $extra = []): void
    {
        Database::table('products')->insert(array_merge([
            'id' => $id, 'name' => 'Product ' . $id, 'slug' => 'product-' . $id,
            'status' => 'published', 'type' => $type, 'bundle_pricing_mode' => $mode,
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ], $extra));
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

    /** @return array{0: string, 1: string} */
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

    /** @param array<int, array<string, mixed>> $lines */
    private function seedSnapshot(string $cartId, array $lines, int $subtotalMinor, int $discountMinor = 0): void
    {
        Database::table('pricing_snapshots')->insert([
            'id' => Ids::new(), 'owner_type' => 'cart', 'owner_id' => $cartId,
            'currency' => 'VND', 'engine_version' => '1',
            'lines_json' => json_encode($lines, JSON_THROW_ON_ERROR),
            'promotion_evidence_json' => '[]',
            'subtotal_minor' => $subtotalMinor, 'discount_minor' => $discountMinor,
            'shipping_minor' => 0, 'tax_minor' => 0, 'grand_total_minor' => $subtotalMinor - $discountMinor,
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function seedPercentRule(int $value = 10): string
    {
        $id = Ids::new();
        Database::table('promotion_rules')->insert([
            'id' => $id, 'name' => 'Gap percent rule', 'kind' => 'cart_percent', 'value' => $value,
            'min_subtotal_minor' => null, 'category_slugs_json' => null,
            'starts_at' => null, 'ends_at' => null, 'max_uses' => null, 'uses' => 0, 'state' => 'active',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $id;
    }

    private function countRows(string $table, string $where = '', array $params = []): int
    {
        $rows = Database::select('SELECT COUNT(*) AS n FROM ' . $table . ($where !== '' ? ' WHERE ' . $where : ''), $params);
        return (int) ($rows[0]['n'] ?? 0);
    }

    private function serviceWith(?CartPort $carts = null, ?OrderPort $orders = null, ?PaymentProvider $provider = null): PlaceOrderService
    {
        $c = Container::getInstance();
        return new PlaceOrderService(
            $carts ?? $c->make(CartPort::class),
            $orders ?? $c->make(OrderPort::class),
            $c->make(InventoryPort::class),
            $c->make(PromotionPort::class),
            $c->make(PaymentOperationService::class),
            $provider ?? $c->make(PaymentProvider::class),
            $c->make(OrderStatePort::class),
            $c->make(PricingSnapshotStore::class),
            new PromotionRuleService(),
        );
    }

    /** @param array<string, mixed> $result */
    private function stubProvider(array $result): PaymentProvider
    {
        return new class ($result) implements PaymentProvider {
            /** @param array<string, mixed> $result */
            public function __construct(private readonly array $result) {}
            /** @param array<string, mixed> $context @return array<string, mixed> */
            public function execute(PaymentOperation $operation, array $context): array { return $this->result; }
            /** @param array<string, string> $headers */
            public function verifyWebhook(string $rawBody, array $headers): bool { return false; }
        };
    }

    // ------------------------------------------------------------------ tests

    public function testMemberDiscountCatchOnMalformedLine(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gap-member-1');
        $real = Container::getInstance()->make(CartPort::class);
        // A line with no variant_id: the member-discount block throws at
        // Arr::requiredStr, the catch resets member pricing to zero, and
        // the flow then fails at the tier recheck (member id unset).
        $malformed = new class ($real, $cartId) implements CartPort {
            public function __construct(private readonly CartPort $inner, private readonly string $cartId) {}
            /** @return array<string, mixed>|null */
            public function find(string $id): ?array { return $this->inner->find($id); }
            /** @return array<int, array<string, mixed>> */
            public function lines(string $id): array
            {
                return [['id' => 'line-malformed', 'cart_id' => $this->cartId, 'qty' => 2, 'unit_price_minor' => 50000]];
            }
            public function converted(string $id): void { $this->inner->converted($id); }
        };
        $service = $this->serviceWith(carts: $malformed);
        try {
            $service->place($cartId, 'idem-gap-member-1');
            self::fail('place() should have thrown for the malformed line');
        } catch (\Throwable $e) {
            // Past the member catch: the failure is the unset member id at
            // the tier recheck, not the variant_id complaint itself.
            self::assertStringNotContainsString('variant_id', $e->getMessage());
            self::assertTrue(
                str_contains($e->getMessage(), 'memberId') || str_contains($e->getMessage(), 'must be of type string'),
                'unexpected failure: ' . get_class($e) . ': ' . $e->getMessage(),
            );
        }
    }

    public function testTierGatedProductRejected(): void
    {
        $productId = Ids::new();
        $variantId = Ids::new();
        $this->seedProduct($productId, 'simple', 'component_sum', ['min_tier' => 'gold']);
        $this->seedVariant($variantId, $productId, 50000);
        $this->seedStock($variantId, 10);
        $this->seedCart('cart-gap-tier-1');
        $this->seedLine('cart-gap-tier-1', $variantId, 1, 50000);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Product requires gold membership');
        $this->service->place('cart-gap-tier-1', 'idem-gap-tier-1');
    }

    public function testUnknownCouponPreviewError(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gap-coupon-1');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Coupon not found or inactive');
        $this->service->place($cartId, 'idem-gap-coupon-1', null, 'NOPE-UNKNOWN');
    }

    public function testBookingSlotReserved(): void
    {
        $cartId = 'cart-gap-booking-1';
        $productId = Ids::new();
        $variantId = Ids::new();
        $this->seedProduct($productId, 'booking');
        $this->seedVariant($variantId, $productId, 80000);
        $this->seedCart($cartId);
        $slotStart = '2026-12-25 10:00:00';
        Database::table('booking_slots')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'starts_at' => $slotStart,
            'ends_at' => '2026-12-25 11:00:00', 'capacity' => 5, 'price_minor' => 80000, 'currency' => 'VND',
        ]);
        $this->seedLine($cartId, $variantId, 1, 80000, ['slot_start' => $slotStart]);

        $result = $this->service->place($cartId, 'idem-gap-booking-1');
        self::assertSame(80000, (int) ($result['grand_total_minor'] ?? 0));
        // place() returns the persisted order row (no booking_reservations
        // key); the reservation itself is verified below.
        $rows = Database::select('SELECT * FROM booking_reservations WHERE variant_id = ?', [$variantId]);
        self::assertCount(1, $rows);
        self::assertSame('committed', $rows[0]['state']);
        self::assertSame($slotStart, $rows[0]['slot_start']);
        self::assertSame((string) $result['id'], $rows[0]['order_id']);
        // Booking lines reserve no inventory.
        self::assertSame(0, $this->countRows('reservations', 'cart_id = ?', [$cartId]));
    }

    public function testSnapshotWithPromotionRuleAppendsRuleEvidence(): void
    {
        [$cartId, $variantId] = $this->seedSimpleCart('cart-gap-snaprule-1');
        $this->seedPercentRule(10);
        $this->seedSnapshot($cartId, [['variant_id' => $variantId, 'qty' => 2, 'unit_price_minor' => 50000]], 100000);

        $result = $this->service->place($cartId, 'idem-gap-snaprule-1');
        // Snapshot path: 100000 subtotal - 10000 (10% rule) = 90000.
        self::assertSame(90000, (int) ($result['grand_total_minor'] ?? 0));
        $order = Database::select('SELECT promotion_evidence_json FROM orders WHERE id = ?', [(string) $result['id']]);
        self::assertStringContainsString('promotion_rule', (string) ($order[0]['promotion_evidence_json'] ?? ''));
    }

    public function testBundleSnapshotMatch(): void
    {
        $cartId = 'cart-gap-bundlesnap-1';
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
        $this->seedSnapshot($cartId, [['variant_id' => $bundleVariantId, 'qty' => 1, 'unit_price_minor' => 0, 'product_type' => 'bundle']], 70000);

        $result = $this->service->place($cartId, 'idem-gap-bundlesnap-1');
        self::assertSame(70000, (int) ($result['grand_total_minor'] ?? 0));
    }

    public function testConcurrentIdempotencyReplayReturnsExistingOrder(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gap-race-1');
        $winnerId = Ids::new();
        Database::table('orders')->insert([
            'id' => $winnerId, 'number' => Ids::orderNumber(), 'customer_id' => null,
            'currency' => 'VND', 'subtotal_minor' => 100000, 'grand_total_minor' => 100000,
            'state' => 'pending', 'idempotency_key' => 'idem-gap-race-1',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $real = Container::getInstance()->make(OrderPort::class);
        // Hide the winner from the two pre-transaction lookups so the
        // order insert hits the unique key; the catch then finds it.
        $racing = new class ($real) implements OrderPort {
            private int $calls = 0;
            public function __construct(private readonly OrderPort $inner) {}
            /** @return array<string, mixed>|null */
            public function byIdempotency(string $key): ?array
            {
                $this->calls++;
                if ($this->calls <= 2) return null;
                return $this->inner->byIdempotency($key);
            }
            /** @param array<string, mixed> $data */
            public function create(array $data): void { $this->inner->create($data); }
            /** @param array<string, mixed> $data */
            public function addLine(array $data): void { $this->inner->addLine($data); }
            /** @param array<string, mixed> $data */
            public function payment(array $data): void { $this->inner->payment($data); }
            public function updatePayment(string $id, string $state, ?string $providerRef = null): void { $this->inner->updatePayment($id, $state, $providerRef); }
            /** @return array<string, mixed>|null */
            public function find(string $id): ?array { return $this->inner->find($id); }
        };
        $service = $this->serviceWith(orders: $racing);
        $result = $service->place($cartId, 'idem-gap-race-1');
        self::assertSame($winnerId, (string) ($result['id'] ?? ''));
        self::assertSame(100000, (int) ($result['grand_total_minor'] ?? 0));
        self::assertArrayNotHasKey('payment_id', $result);
        // No second order was created for the key.
        self::assertSame(1, $this->countRows('orders', 'idempotency_key = ?', ['idem-gap-race-1']));
    }

    public function testPaymentAuthorizationFailureRollsBack(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gap-authfail-1');
        $service = $this->serviceWith(provider: $this->stubProvider(['state' => 'failed', 'error' => 'Card declined']));
        try {
            $service->place($cartId, 'idem-gap-authfail-1');
            self::fail('place() should have thrown on authorization failure');
        } catch (\RuntimeException $e) {
            self::assertSame('Card declined', $e->getMessage());
        }
        $order = Database::select('SELECT * FROM orders WHERE idempotency_key = ?', ['idem-gap-authfail-1']);
        self::assertCount(1, $order);
        self::assertSame('pending', $order[0]['state']);
        $reservations = Database::select('SELECT state FROM reservations WHERE cart_id = ?', [$cartId]);
        self::assertCount(1, $reservations);
        self::assertSame('released', $reservations[0]['state']);
    }

    public function testUnknownPaymentOperationReturnsOrder(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gap-unknown-1');
        Database::table('payment_operations')->insert([
            'id' => Ids::new(), 'payment_id' => 'pay-dummy-1', 'type' => 'authorize',
            'amount_minor' => 100000, 'currency' => 'VND',
            'idempotency_key' => 'idem-gap-unknown-1:pay', 'state' => 'unknown',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $result = $this->service->place($cartId, 'idem-gap-unknown-1');
        self::assertNotEmpty($result['id']);
        self::assertSame('pending', $result['state']);
        self::assertSame(100000, (int) ($result['grand_total_minor'] ?? 0));
    }

    public function testPaymentRedirectUrlSurfaced(): void
    {
        [$cartId] = $this->seedSimpleCart('cart-gap-redirect-1');
        $service = $this->serviceWith(provider: $this->stubProvider([
            'state' => 'authorized', 'provider_ref' => 'ref-1',
            'redirect_url' => 'https://pay.example/checkout/abc',
        ]));
        $result = $service->place($cartId, 'idem-gap-redirect-1');
        self::assertSame('awaiting_payment', $result['state']);
        self::assertSame('https://pay.example/checkout/abc', $result['payment_redirect_url'] ?? null);
    }
}
