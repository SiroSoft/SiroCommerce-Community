<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Ai\Application\AssistantProductFacts;
use PHPUnit\Framework\TestCase;

final class AssistantProductFactsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function product(): array
    {
        return [
            'id' => 'p-1',
            'name' => 'Linen shirt',
            'slug' => 'linen-shirt',
            'description' => str_repeat('soft linen ', 200),
            'status' => 'active',
            'type' => 'variable',
            'is_preorder' => 0,
            'price_minor' => 1250,
            'compare_at_price_minor' => 1500,
            'currency' => 'USD',
            'stock' => 4,
            'allow_backorder' => 0,
            'options' => [
                ['name' => 'Size', 'values' => ['S', 'M', 'M']],
                ['name' => 'Colour', 'values' => ['Sand', 'Ink']],
            ],
            'variant_options' => [
                ['options' => ['Size' => 'S'], 'price_minor' => 1250, 'currency' => 'USD', 'stock' => 2],
                ['options' => ['Size' => 'M'], 'price_minor' => 1350, 'currency' => 'USD', 'stock' => 0],
            ],
        ];
    }

    public function testShopperGetsPriceAvailabilityOptionsAndVariantsWithoutExactStock(): void
    {
        $facts = AssistantProductFacts::fromProduct($this->product());

        self::assertSame('p-1', $facts['id']);
        self::assertSame(1250, $facts['price_minor']);
        self::assertSame(1500, $facts['compare_at_price_minor']);
        self::assertSame('USD', $facts['currency']);
        self::assertSame('active', $facts['availability']);
        self::assertTrue($facts['in_stock']);
        self::assertArrayNotHasKey('stock', $facts);
        self::assertSame([['name' => 'Size', 'values' => ['S', 'M']], ['name' => 'Colour', 'values' => ['Sand', 'Ink']]], $facts['options']);
        self::assertSame([
            ['options' => ['Size' => 'S'], 'price_minor' => 1250, 'currency' => 'USD', 'availability' => 'active'],
            ['options' => ['Size' => 'M'], 'price_minor' => 1350, 'currency' => 'USD', 'availability' => 'out_of_stock'],
        ], $facts['variants']);
        self::assertLessThanOrEqual(1200, mb_strlen($facts['description']));
    }

    public function testStaffCanSeeExactStockAndBackorderDerivation(): void
    {
        $product = $this->product();
        $product['stock'] = 0;
        $product['allow_backorder'] = true;

        $facts = AssistantProductFacts::fromProduct($product, true);

        self::assertSame(0, $facts['stock']);
        self::assertSame('backorder', $facts['availability']);
        self::assertTrue($facts['in_stock']);
        self::assertTrue($facts['allow_backorder']);
    }

    public function testUnknownStockDoesNotInventAvailability(): void
    {
        $facts = AssistantProductFacts::fromProduct([
            'id' => 'p-2',
            'name' => 'Made to order',
            'status' => '',
            'price_minor' => 0,
        ]);

        self::assertSame('unknown', $facts['availability']);
        self::assertFalse($facts['in_stock']);
        self::assertArrayNotHasKey('stock', $facts);
    }
}
