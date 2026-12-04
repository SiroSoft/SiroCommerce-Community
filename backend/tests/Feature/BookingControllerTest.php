<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\BookingController;
use App\Support\Ids;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * BookingController coverage: slot listing, quote validation / variant
 * fallback / remaining math / price fallbacks, and slot creation guards.
 */
final class BookingControllerTest extends TestCase
{
    private BookingController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->controller = new BookingController();
    }

    // ------------------------------------------------------------------ seeds

    /** @return array{0: string, 1: string} */
    private function seedProductVariant(string $productId, int $priceMinor = 80000): array
    {
        $variantId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Product ' . $productId, 'slug' => 'product-' . $productId,
            'status' => 'published', 'type' => 'booking', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('product_variants')->insert([
            'id' => $variantId, 'product_id' => $productId, 'sku' => 'SKU-' . $variantId, 'price_minor' => $priceMinor,
        ]);
        return [$productId, $variantId];
    }

    private function seedSlot(string $variantId, string $startsAt, string $endsAt, int $capacity = 5, ?int $priceMinor = 80000, ?string $currency = 'VND'): string
    {
        $id = Ids::new();
        Database::table('booking_slots')->insert([
            'id' => $id, 'variant_id' => $variantId, 'starts_at' => $startsAt,
            'ends_at' => $endsAt, 'capacity' => $capacity, 'price_minor' => $priceMinor, 'currency' => $currency,
        ]);
        return $id;
    }

    private function seedReservation(string $variantId, string $slotStart, int $qty, string $state = 'reserved'): void
    {
        Database::table('booking_reservations')->insert([
            'id' => Ids::new(), 'variant_id' => $variantId, 'slot_start' => $slotStart,
            'order_id' => Ids::new(), 'qty' => $qty, 'state' => $state,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @param array<string, mixed> $params */
    private function request(string $method, string $path, array $params = [], array $query = [], array $body = []): Request
    {
        $request = new Request($method, $path, $query, [], $body);
        if ($params !== []) {
            $request->setParams($params);
        }
        return $request;
    }

    // ------------------------------------------------------------------ slots

    public function testSlotsListsSlotsInOrder(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $this->seedSlot($variantId, '2026-12-25 11:00:00', '2026-12-25 12:00:00');
        $this->seedSlot($variantId, '2026-12-25 10:00:00', '2026-12-25 11:00:00');

        $response = $this->controller->slots($this->request('GET', '/booking/slots', ['id' => $variantId]));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertCount(2, $data);
        self::assertSame('2026-12-25 10:00:00', $data[0]['starts_at']);
        self::assertSame('2026-12-25 11:00:00', $data[1]['starts_at']);
    }

    public function testSlotsEmptyForUnknownVariant(): void
    {
        $response = $this->controller->slots($this->request('GET', '/booking/slots', ['id' => Ids::new()]));
        self::assertSame(200, $response->statusCode());
        self::assertSame([], $response->payload()['data']);
    }

    public function testSlotsRequiresIdParam(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing route param: id');
        $this->controller->slots($this->request('GET', '/booking/slots'));
    }

    // ------------------------------------------------------------------ quote

    public function testQuoteRequiresSlotStart(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $variantId]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('slot_start is required', (string) json_encode($response->payload()));
    }

    public function testQuoteRejectsBadSlotStart(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $variantId], ['slot_start' => 'not-a-date']));
        self::assertSame(422, $response->statusCode());
    }

    public function testQuoteVariantNotFound(): void
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Lonely', 'slug' => 'lonely-' . $productId,
            'status' => 'published', 'type' => 'booking', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $productId], ['slot_start' => '2026-12-25T10:00:00+07:00']));
        self::assertSame(404, $response->statusCode());
        self::assertStringContainsString('Product variant not found', (string) json_encode($response->payload()));
    }

    public function testQuoteSlotNotFound(): void
    {
        [$productId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $productId], ['slot_start' => '2026-12-25 10:00:00']));
        self::assertSame(404, $response->statusCode());
        self::assertStringContainsString('Booking slot not found', (string) json_encode($response->payload()));
    }

    public function testQuoteSuccessWithReservedSeats(): void
    {
        [$productId, $variantId] = $this->seedProductVariant(Ids::new());
        $this->seedSlot($variantId, '2026-12-25 10:00:00', '2026-12-25 11:00:00', 5, 80000, 'VND');
        $this->seedReservation($variantId, '2026-12-25 10:00:00', 2, 'reserved');
        $this->seedReservation($variantId, '2026-12-25 10:00:00', 1, 'committed');
        $this->seedReservation($variantId, '2026-12-25 10:00:00', 4, 'rolled_back');

        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $productId], ['slot_start' => '2026-12-25 10:00:00']));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame($variantId, $data['variant_id']);
        self::assertSame(5, $data['capacity']);
        self::assertSame(3, $data['reserved']);
        self::assertSame(2, $data['remaining']);
        self::assertSame(80000, $data['price_minor']);
        self::assertSame('VND', $data['currency']);
    }

    public function testQuoteFallsBackToVariantPriceAndCurrency(): void
    {
        [$productId, $variantId] = $this->seedProductVariant(Ids::new(), 75000);
        $this->seedSlot($variantId, '2026-12-25 10:00:00', '2026-12-25 11:00:00', 5, null, null);

        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $productId], ['slot_start' => '2026-12-25 10:00:00']));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame(75000, $data['price_minor']);
        self::assertSame('VND', $data['currency']);
    }

    public function testQuoteFindsSlotOnAnotherVariant(): void
    {
        $productId = Ids::new();
        [, $firstVariant] = $this->seedProductVariant($productId);
        // Second variant of the same product carries the slot.
        $secondVariant = Ids::new();
        Database::table('product_variants')->insert([
            'id' => $secondVariant, 'product_id' => $productId, 'sku' => 'SKU-' . $secondVariant, 'price_minor' => 90000,
        ]);
        $this->seedSlot($secondVariant, '2026-12-25 10:00:00', '2026-12-25 11:00:00', 4, 90000, 'USD');
        self::assertNotSame($firstVariant, $secondVariant);

        $response = $this->controller->quote($this->request('GET', '/booking/quote', ['id' => $productId], ['slot_start' => '2026-12-25 10:00:00']));
        self::assertSame(200, $response->statusCode());
        $data = $response->payload()['data'];
        self::assertSame($secondVariant, $data['variant_id']);
        self::assertSame(90000, $data['price_minor']);
        self::assertSame('USD', $data['currency']);
    }

    // -------------------------------------------------------------- storeSlot

    public function testStoreSlotSuccess(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
            'starts_at' => '2026-12-26 10:00:00', 'ends_at' => '2026-12-26 11:00:00',
            'capacity' => 5, 'price_minor' => 80000, 'currency' => 'vnd',
        ]));
        self::assertSame(201, $response->statusCode(), (string) json_encode($response->payload()));
        $data = $response->payload()['data'];
        self::assertSame($variantId, $data['variant_id']);
        self::assertSame(5, (int) $data['capacity']);
        self::assertSame('VND', $data['currency']);
        self::assertSame(1, count(Database::select('SELECT id FROM booking_slots WHERE variant_id = ?', [$variantId])));
    }

    public function testStoreSlotInvalidWindow(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
            'starts_at' => '2026-12-26 11:00:00', 'ends_at' => '2026-12-26 10:00:00', 'capacity' => 5,
        ]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid slot window', (string) json_encode($response->payload()));
    }

    public function testStoreSlotCapacityBounds(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        foreach ([0, 1001] as $capacity) {
            $response = $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
                'starts_at' => '2026-12-26 10:00:00', 'ends_at' => '2026-12-26 11:00:00', 'capacity' => $capacity,
            ]));
            self::assertSame(422, $response->statusCode());
            self::assertStringContainsString('Capacity must be 1-1000', (string) json_encode($response->payload()));
        }
    }

    public function testStoreSlotOverlap(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $this->seedSlot($variantId, '2026-12-26 10:00:00', '2026-12-26 11:00:00');
        $response = $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
            'starts_at' => '2026-12-26 10:30:00', 'ends_at' => '2026-12-26 11:30:00', 'capacity' => 5,
        ]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Slot overlaps existing', (string) json_encode($response->payload()));
    }

    public function testStoreSlotInvalidPrice(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
            'starts_at' => '2026-12-26 10:00:00', 'ends_at' => '2026-12-26 11:00:00',
            'capacity' => 5, 'price_minor' => -5,
        ]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid price', (string) json_encode($response->payload()));
    }

    public function testStoreSlotInvalidCurrency(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $response = $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
            'starts_at' => '2026-12-26 10:00:00', 'ends_at' => '2026-12-26 11:00:00',
            'capacity' => 5, 'currency' => 'USDD',
        ]));
        self::assertSame(422, $response->statusCode());
        self::assertStringContainsString('Invalid currency', (string) json_encode($response->payload()));
    }

    public function testStoreSlotValidationFailure(): void
    {
        [, $variantId] = $this->seedProductVariant(Ids::new());
        $this->expectException(ValidationException::class);
        $this->controller->storeSlot($this->request('POST', '/booking/slots', ['id' => $variantId], [], [
            'starts_at' => '2026-12-26 10:00:00',
        ]));
    }
}
