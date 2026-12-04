<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CurrencyRate;
use App\Models\CustomerGroupPrice;
use App\Models\PriceList;
use App\Models\PriceListPrice;
use App\Models\ProductVariant;
use App\Modules\Platform\Infrastructure\PricingBreadthAdapter;
use App\Modules\Promotion\Contracts\PromotionDecisionAudit;
use App\Support\Ids;
use Tests\TestCase;

/** PricingBreadthAdapter — price resolution precedence + currency conversion. */
final class PricingBreadthAdapterTest extends TestCase
{
    private function variant(int $priceMinor, string $currency = 'VND', string $status = 'active'): string
    {
        $id = Ids::new();
        ProductVariant::create([
            'id' => $id, 'product_id' => Ids::new(), 'sku' => 'SKU-' . $id,
            'price_minor' => $priceMinor, 'currency' => $currency, 'status' => $status,
        ]);

        return $id;
    }

    private function priceList(int $priority, ?string $groupId, string $currency = 'VND', string $state = 'active'): string
    {
        $id = Ids::new();

        return PriceList::create([
            'id' => $id, 'code' => 'PL-' . $id, 'name' => 'List ' . $id,
            'currency' => $currency, 'customer_group_id' => $groupId,
            'priority' => $priority, 'state' => $state,
        ])->getAttribute('id');
    }

    private function listPrice(string $listId, string $variantId, int $priceMinor): void
    {
        PriceListPrice::create([
            'id' => Ids::new(), 'price_list_id' => $listId,
            'variant_id' => $variantId, 'unit_price_minor' => $priceMinor,
        ]);
    }

    public function testGroupPriceWinsOverEverything(): void
    {
        $variantId = $this->variant(12000);
        $groupId = Ids::new();
        CustomerGroupPrice::create([
            'id' => Ids::new(), 'customer_group_id' => $groupId, 'variant_id' => $variantId,
            'currency' => 'USD', 'unit_price_minor' => 900,
        ]);
        $listId = $this->priceList(10, null);
        $this->listPrice($listId, $variantId, 800);

        $audit = new RecordingAudit();
        $adapter = new PricingBreadthAdapter($audit);
        $price = $adapter->resolve($variantId, $groupId);
        self::assertSame(['unit_price_minor' => 900, 'currency' => 'USD', 'source' => 'customer_group'], $price);
        self::assertCount(1, $audit->records);
        self::assertSame(hash('sha256', $variantId), $audit->records[0]['code_hash']);
        self::assertSame('price_selected', $audit->records[0]['decision']);
        self::assertSame('customer_group', $audit->records[0]['reason']);
        self::assertSame(900, $audit->records[0]['subtotal_minor']);
        self::assertSame(0, $audit->records[0]['discount_minor']);
        self::assertSame(['variant_id' => $variantId], $audit->records[0]['context']);
    }

    public function testGroupListBeatsGenericFallbackAndPriorityOrdersFallbacks(): void
    {
        $variantId = $this->variant(12000);
        $groupId = Ids::new();
        // Higher-priority generic list sets the fallback; lower-priority
        // generic list must not overwrite it.
        $genericHigh = $this->priceList(10, null);
        $this->listPrice($genericHigh, $variantId, 1000);
        $genericLow = $this->priceList(1, null);
        $this->listPrice($genericLow, $variantId, 700);
        // A list for a DIFFERENT group is skipped entirely.
        $otherGroup = $this->priceList(99, Ids::new());
        $this->listPrice($otherGroup, $variantId, 100);

        $adapter = new PricingBreadthAdapter();
        self::assertSame(
            ['unit_price_minor' => 1000, 'currency' => 'VND', 'source' => 'price_list'],
            $adapter->resolve($variantId, $groupId),
        );

        // A list for THIS group returns immediately, even at low priority.
        $ownGroup = $this->priceList(0, $groupId);
        $this->listPrice($ownGroup, $variantId, 550);
        self::assertSame(
            ['unit_price_minor' => 550, 'currency' => 'VND', 'source' => 'price_list'],
            $adapter->resolve($variantId, $groupId),
        );
    }

    public function testResolveFallsBackToVariantAndGuards(): void
    {
        $adapter = new PricingBreadthAdapter();

        $variantId = $this->variant(12345, 'USD');
        self::assertSame(
            ['unit_price_minor' => 12345, 'currency' => 'USD', 'source' => 'variant'],
            $adapter->resolve($variantId),
        );

        // Unknown variant → null.
        self::assertNull($adapter->resolve(Ids::new()));

        // Inactive variant → null.
        $inactive = $this->variant(1000, 'VND', 'archived');
        self::assertNull($adapter->resolve($inactive));

        // Negative price / bad currency → exceptions.
        $negative = $this->variant(-5);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Variant price cannot be negative');
        $adapter->resolve($negative);
    }

    public function testResolveBadCurrencyThrows(): void
    {
        $variantId = $this->variant(1000, 'US');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Variant currency must be ISO-4217');
        (new PricingBreadthAdapter())->resolve($variantId);
    }

    public function testInactivePriceListIsIgnored(): void
    {
        $variantId = $this->variant(12000);
        $listId = $this->priceList(10, null, 'VND', 'draft');
        $this->listPrice($listId, $variantId, 800);
        self::assertSame(
            ['unit_price_minor' => 12000, 'currency' => 'VND', 'source' => 'variant'],
            (new PricingBreadthAdapter())->resolve($variantId),
        );
    }

    public function testFailingAuditDoesNotBreakPricing(): void
    {
        $variantId = $this->variant(12000);
        $audit = new ThrowingAudit();
        $price = (new PricingBreadthAdapter($audit))->resolve($variantId);
        self::assertSame(['unit_price_minor' => 12000, 'currency' => 'VND', 'source' => 'variant'], $price);
    }

    // ------------------------------------------------------------ convert

    private function rate(string $base, string $quote, int $numerator, int $denominator, string $state = 'active'): void
    {
        CurrencyRate::create([
            'id' => Ids::new(), 'base_currency' => $base, 'quote_currency' => $quote,
            'rate_numerator' => $numerator, 'rate_denominator' => $denominator, 'state' => $state,
        ]);
    }

    public function testConvertSameCurrencyIsIdentity(): void
    {
        self::assertSame(4242, (new PricingBreadthAdapter())->convert(4242, 'VND', 'VND'));
    }

    public function testConvertDirectRateWithRounding(): void
    {
        $adapter = new PricingBreadthAdapter();
        $this->rate('USD', 'VND', 25000, 1);
        self::assertSame(2500000, $adapter->convert(100, 'USD', 'VND'));
        // Half-up rounding: (101 * 3 + 1) / 2 = 152.
        $this->rate('EUR', 'VND', 3, 2);
        self::assertSame(152, $adapter->convert(101, 'EUR', 'VND'));
    }

    public function testConvertInverseRate(): void
    {
        $adapter = new PricingBreadthAdapter();
        // Only VND->USD exists (2 VND = 1 USD in numerator/denominator
        // terms as 1/2); USD->VND must invert it to 2/1.
        $this->rate('VND', 'USD', 1, 2);
        self::assertSame(200, $adapter->convert(100, 'USD', 'VND'));
    }

    public function testConvertMissingOrBadRateThrows(): void
    {
        $adapter = new PricingBreadthAdapter();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No currency conversion rate available');
        $adapter->convert(100, 'USD', 'JPY');
    }

    public function testConvertNonPositiveRateThrows(): void
    {
        $adapter = new PricingBreadthAdapter();
        $this->rate('USD', 'VND', 0, 1);
        try {
            $adapter->convert(100, 'USD', 'VND');
            self::fail('Expected InvalidArgumentException for a zero rate');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Currency conversion rate must be positive', $e->getMessage());
        }

        $this->rate('EUR', 'VND', 3, 0);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Currency conversion rate must be positive');
        $adapter->convert(100, 'EUR', 'VND');
    }

    public function testConvertIgnoresInactiveRates(): void
    {
        $adapter = new PricingBreadthAdapter();
        $this->rate('USD', 'VND', 25000, 1, 'draft');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No currency conversion rate available');
        $adapter->convert(100, 'USD', 'VND');
    }
}

/** @implements PromotionDecisionAudit */
final class RecordingAudit implements PromotionDecisionAudit
{
    /** @var array<int, array<string, mixed>> */
    public array $records = [];

    /** @param array<string, mixed> $decision */
    public function record(array $decision): void
    {
        $this->records[] = $decision;
    }
}

final class ThrowingAudit implements PromotionDecisionAudit
{
    /** @param array<string, mixed> $decision */
    public function record(array $decision): void
    {
        throw new \RuntimeException('evidence store down');
    }
}
