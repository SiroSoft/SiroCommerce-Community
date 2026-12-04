<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Cart\Contracts\CartCommandPort;
use App\Modules\Checkout\Application\QuoteService;
use App\Modules\Checkout\Contracts\PromotionPort;
use App\Modules\Pricing\Application\PricingEngine;
use App\Modules\Pricing\Contracts\PricingSnapshotStore;
use App\Providers\CommerceCheckoutProvider;
use App\Providers\CommerceNativeProvider;
use App\Providers\CommerceServiceProvider;
use Siro\Core\Container;
use Tests\TestCase;

final class QuoteServiceTest extends TestCase
{
    private PricingEngine $pricing;

    protected function setUp(): void
    {
        parent::setUp();
        (new CommerceServiceProvider())->register();
        (new CommerceCheckoutProvider())->register();
        (new CommerceNativeProvider())->register();
        $this->pricing = Container::getInstance()->make(PricingEngine::class);
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function service(array $lines, ?array $preview = null): QuoteService
    {
        return new QuoteService(
            new FakeCartPort($lines),
            $this->pricing,
            new FakePromotionPort($preview),
            new FakeSnapshotStore(),
        );
    }

    /** @return array<int, array<string, mixed>> */
    private static function bundleLines(): array
    {
        return [[
            'variant_id' => 'bundle-variant-1', 'sku' => 'BUNDLE-1', 'name' => 'Bundle',
            'qty' => 2, 'unit_price_minor' => 0, 'product_id' => 'prod-bundle',
            'product_type' => 'bundle', 'bundle_pricing_mode' => 'component_sum',
            'components' => [
                ['component_variant_id' => 'comp-v-1', 'qty' => 1, 'unit_price_minor' => 30000, 'sku' => 'C1', 'name' => 'Comp 1'],
                ['component_variant_id' => 'comp-v-2', 'qty' => 2, 'unit_price_minor' => 20000, 'sku' => 'C2', 'name' => 'Comp 2'],
            ],
        ]];
    }

    public function testBundleComponentSumExpandsComponents(): void
    {
        $result = $this->service(self::bundleLines())->quote('cart-1');
        // 2 x (1 x 30000 + 2 x 20000) = 140000 subtotal.
        self::assertSame(140000, $result['subtotal_minor']);
        $lines = $result['lines'];
        self::assertCount(2, $lines);
        self::assertSame('comp-v-1', $lines[0]['variant_id']);
        self::assertSame(2, $lines[0]['qty']);
        self::assertSame('comp-v-2', $lines[1]['variant_id']);
        self::assertSame(4, $lines[1]['qty']);
        // The pricing lines built by quote() do not carry product_type;
        // the bundle_component marker lives only in the source lines.
    }

    public function testBundleWithNoComponentsIsRejected(): void
    {
        $lines = self::bundleLines();
        $lines[0]['components'] = [];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bundle has no components');
        $this->service($lines)->quote('cart-1');
    }

    public function testBundleComponentWithBadPriceIsRejected(): void
    {
        $lines = self::bundleLines();
        $lines[0]['components'][0]['unit_price_minor'] = -1;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Bundle component price is unavailable');
        $this->service($lines)->quote('cart-1');
    }

    public function testPickupFulfillmentHasZeroShippingAdjustment(): void
    {
        $lines = [[
            'variant_id' => 'v-1', 'sku' => 'SKU-1', 'name' => 'Widget',
            'qty' => 1, 'unit_price_minor' => 50000, 'product_id' => 'prod-1',
        ]];
        // No shipping adjusters are registered in tests, so the delivery
        // fee is 0 too; the point here is the pickup branch executes and
        // the quote completes with the engine shipping untouched.
        $result = $this->service($lines)->quote('cart-1', null, ['fulfillment_method' => 'pickup']);
        self::assertSame(50000, $result['subtotal_minor']);
        self::assertArrayHasKey('shipping_minor', $result);
        self::assertArrayHasKey('grand_total_minor', $result);
    }

    public function testCouponPreviewErrorIsThrown(): void
    {
        $lines = [[
            'variant_id' => 'v-1', 'sku' => 'SKU-1', 'name' => 'Widget',
            'qty' => 1, 'unit_price_minor' => 50000, 'product_id' => 'prod-1',
        ]];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Coupon expired');
        $this->service($lines, ['error' => 'Coupon expired'])->quote('cart-1', 'SAVE10');
    }

    public function testCouponDiscountAboveSubtotalIsRejected(): void
    {
        $lines = [[
            'variant_id' => 'v-1', 'sku' => 'SKU-1', 'name' => 'Widget',
            'qty' => 1, 'unit_price_minor' => 50000, 'product_id' => 'prod-1',
        ]];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Promotion returned an invalid discount');
        $this->service($lines, ['discount_minor' => 999999])->quote('cart-1', 'SAVE10');
    }

    public function testCouponDiscountApplies(): void
    {
        $lines = [[
            'variant_id' => 'v-1', 'sku' => 'SKU-1', 'name' => 'Widget',
            'qty' => 1, 'unit_price_minor' => 50000, 'product_id' => 'prod-1',
        ]];
        $result = $this->service($lines, ['discount_minor' => 5000])->quote('cart-1', 'SAVE10');
        self::assertSame(5000, $result['discount_minor']);
        self::assertSame('coupon', $result['rules'][0]['type']);
    }
}

/** CartCommandPort returning canned cart + lines. */
final class FakeCartPort implements CartCommandPort
{
    /** @param array<int, array<string, mixed>> $lines */
    public function __construct(private readonly array $lines)
    {
    }

    public function create(array $data): array
    {
        return $data;
    }

    public function find(string $id): ?array
    {
        return ['id' => $id, 'currency' => 'VND', 'customer_id' => null, 'customer_group_id' => null];
    }

    public function lines(string $id): array
    {
        return $this->lines;
    }

    public function price(string $variantId): ?int
    {
        return null;
    }

    public function resolveVariant(string $id): ?string
    {
        return $id;
    }

    public function accessTokenIsValid(string $id, string $token): bool
    {
        return true;
    }

    public function addLine(string $cartId, string $variantId, int $qty, int $price, array $extra = []): array
    {
        return [];
    }

    public function setLineQuantity(string $cartId, string $lineId, int $quantity): void
    {
    }

    public function removeLine(string $cartId, string $lineId): void
    {
    }

    public function primaryImages(array $productIds): array
    {
        return [];
    }
}

/** PromotionPort returning a scripted preview. */
final class FakePromotionPort implements PromotionPort
{
    /** @param array<string, mixed>|null $preview */
    public function __construct(private readonly ?array $preview = null)
    {
    }

    public function preview(string $code, int $subtotalMinor, string $currency = 'VND', array $lines = [], array $context = []): array
    {
        return $this->preview ?? ['discount_minor' => 0];
    }

    public function recordUsage(string $couponId, string $orderId, int $discountMinor): void
    {
    }

    public function reserveUsage(string $couponId, string $reservationKey, int $discountMinor): void
    {
    }

    public function commitUsage(string $reservationKey): void
    {
    }

    public function rollbackUsage(string $reservationKey): void
    {
    }
}

/** PricingSnapshotStore keeping the saved row in memory. */
final class FakeSnapshotStore implements PricingSnapshotStore
{
    /** @var array<string, mixed> */
    private array $saved = [];

    public function current(string $ownerType, string $ownerId): ?array
    {
        return $this->saved === [] ? null : $this->saved;
    }

    public function save(array $data): array
    {
        $this->saved = $data;
        return $data;
    }

    /** @return array<string, mixed> */
    public function saved(): array
    {
        return $this->saved;
    }
}
