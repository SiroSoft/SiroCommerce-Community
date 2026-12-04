<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Shipping\Contracts\ShippingTransport;
use App\Modules\Shipping\Infrastructure\GhnCarrier;
use PHPUnit\Framework\TestCase;

final class GhnCarrierTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GHN_SHOP_ID', 'GHN_TOKEN'] as $key) {
            $value = getenv($key);
            $this->envBackup[$key] = $value === false ? null : $value;
            putenv($key);
            unset($_ENV[$key]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    /** @param array<string, array<string, mixed>> $responses */
    private function carrier(array $responses, ?\Throwable $throw = null): GhnCarrier
    {
        return new GhnCarrier(new ScriptedShippingTransport($responses, $throw), 'shop-1', 'tok-1');
    }

    /** @return array<string, mixed> */
    private function context(): array
    {
        return [
            'origin' => ['district_id' => 1442, 'ward_code' => '20103', 'province_id' => 202],
            'destination' => ['district_id' => 1454, 'ward_code' => '20301', 'province_id' => 201],
            'packages' => [['weight_g' => 500], ['weight_g' => 300]],
            'service_type_id' => 2,
        ];
    }

    public function testRatesNormalizesListWithDirectEta(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [
            ['code' => 'fast', 'name' => 'Fast', 'total' => 25000, 'currency' => 'VND', 'eta_days_min' => 1, 'eta_days_max' => 2],
            ['code' => 'slow', 'service_fee' => '15000', 'eta_days_min' => 3, 'eta_days_max' => 3],
        ]]]);
        $rates = $carrier->rates($this->context());
        self::assertCount(2, $rates);
        self::assertSame('fast', $rates[0]['code']);
        self::assertSame(25000, $rates[0]['amount_minor']);
        self::assertSame([1, 2], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);
        self::assertSame('slow', $rates[1]['code']);
        self::assertSame('GHN Standard', $rates[1]['name']);
        self::assertSame(15000, $rates[1]['amount_minor']);
    }

    public function testRatesAcceptsDataListAndSingleObjectAndBareResponse(): void
    {
        $fromDataList = $this->carrier(['rates' => ['data' => [
            ['total' => 10000, 'estimated_days' => ['min' => 2, 'max' => 4]],
        ]]]);
        $rates = $fromDataList->rates($this->context());
        self::assertCount(1, $rates);
        self::assertSame([2, 4], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);

        $fromDataObject = $this->carrier(['rates' => ['data' => ['total' => 12000, 'estimated_days' => 5]]]);
        $rates = $fromDataObject->rates($this->context());
        self::assertSame([5, 5], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);

        $bare = $this->carrier(['rates' => ['total' => 9000, 'leadtime' => 172800]]);
        $rates = $bare->rates($this->context());
        self::assertCount(1, $rates);
        self::assertSame([2, 2], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);
    }

    public function testRatesSkipsNonArrayRowsAndRowsWithoutAmount(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [
            'not-an-array',
            ['code' => 'x'],
            ['total' => 7000.9, 'currency' => 'usd'],
            ['total' => 8000, 'currency' => 'XX', 'eta_days_min' => 5, 'eta_days_max' => 2],
        ]]]);
        $rates = $carrier->rates($this->context());
        self::assertCount(2, $rates);
        self::assertSame(7000, $rates[0]['amount_minor']);
        self::assertSame('USD', $rates[0]['currency']);
        self::assertSame('VND', $rates[1]['currency']);
        // min > max is swapped.
        self::assertSame([2, 5], [$rates[1]['eta_days_min'], $rates[1]['eta_days_max']]);
    }

    public function testRatesWithoutEtaReturnsZeroZero(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [['total' => 5000]]]]);
        $rates = $carrier->rates($this->context());
        self::assertSame([0, 0], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);
    }

    public function testRatesEmptyResponseYieldsEmptyList(): void
    {
        $carrier = $this->carrier(['rates' => ['code' => 200, 'message' => 'ok']]);
        self::assertSame([], $carrier->rates($this->context()));
    }

    public function testQuoteDelegatesToRates(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [['total' => 11000]]]]);
        $rates = $carrier->quote($this->context());
        self::assertCount(1, $rates);
        self::assertSame(11000, $rates[0]['amount_minor']);
    }

    public function testCreateHappyPath(): void
    {
        $carrier = $this->carrier(['create_shipment' => ['data' => [
            'order_code' => 'GHN-123', 'tracking_number' => 'TRK-1', 'status' => 'ready_to_pick',
        ]]]);
        $result = $carrier->create([
            'destination' => ['name' => 'Nguyen Van A', 'phone' => '0900000000', 'address' => '1 Le Loi', 'ward_code' => '20301', 'district_id' => 1454, 'province_id' => 201],
            'packages' => [['weight_g' => 1200]],
            'service_type_id' => 2, 'payment_type_id' => 1,
        ], 'idem-1');
        self::assertSame('GHN-123', $result['provider_reference']);
        self::assertSame('TRK-1', $result['tracking_number']);
        self::assertSame('label_created', $result['status']);
        self::assertSame('ready_to_pick', $result['provider_status']);
        self::assertSame('idem-1', $result['idempotency_key']);
    }

    public function testCreateFallsBackToTopLevelOrderCode(): void
    {
        $carrier = $this->carrier(['create_shipment' => ['data' => ['status' => 'ok'], 'order_code' => 'GHN-999']]);
        $result = $carrier->create(['destination' => []], 'idem-2');
        self::assertSame('GHN-999', $result['provider_reference']);
    }

    public function testCreateWithoutReferenceThrows(): void
    {
        $carrier = $this->carrier(['create_shipment' => ['data' => ['status' => 'ok']]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GHN returned no shipment reference');
        $carrier->create(['destination' => []], 'idem-3');
    }

    public function testCreateReturnLabelFlagsResult(): void
    {
        $carrier = $this->carrier(['create_return_label' => ['data' => ['order_code' => 'GHN-R1']]]);
        $result = $carrier->createReturnLabel(['destination' => []], 'idem-r1');
        self::assertSame('GHN-R1', $result['provider_reference']);
        self::assertTrue($result['return_label']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cancelProvider')]
    public function testCancelBranches(array $response, bool $expected): void
    {
        $carrier = $this->carrier(['cancel' => $response]);
        $result = $carrier->cancel('GHN-1', 'idem-c1');
        self::assertSame($expected, $result['cancelled']);
        self::assertSame('GHN-1', $result['provider_reference']);
        self::assertSame($expected ? 'cancelled' : 'unknown', $result['provider_status']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function cancelProvider(): array
    {
        return [
            'top-level bool true' => [['cancelled' => true], true],
            'top-level bool false' => [['cancelled' => false], false],
            'data bool' => [['data' => true], true],
            'data cancelled' => [['data' => ['cancelled' => true]], true],
            'code 200' => [['code' => 200], true],
            'code 404' => [['code' => 404], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trackProvider')]
    public function testTrackMapsStatuses(string $raw, string $expected): void
    {
        $carrier = $this->carrier(['track' => ['data' => ['status' => $raw, 'order_code' => 'GHN-5']]]);
        $result = $carrier->track('GHN-5');
        self::assertSame($expected, $result['status']);
        self::assertSame($raw, $result['provider_status']);
        self::assertSame('GHN-5', $result['tracking_number']);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function trackProvider(): array
    {
        return [
            'ready_to_pick' => ['ready_to_pick', 'label_created'],
            'picking' => ['picking', 'picked_up'],
            'transporting' => ['transporting', 'in_transit'],
            'delivering' => ['delivering', 'out_for_delivery'],
            'delivered' => ['delivered', 'delivered'],
            'cancel' => ['cancel', 'cancelled'],
            'return' => ['return', 'returned'],
            'lost' => ['lost', 'exception'],
            'unknown status' => ['teleporting', 'unknown'],
        ];
    }

    public function testTrackWithoutDataEnvelopeUsesWholeResponse(): void
    {
        $carrier = $this->carrier(['track' => ['status' => 'delivered', 'tracking_number' => 'TRK-9']]);
        $result = $carrier->track('GHN-9');
        self::assertSame('delivered', $result['status']);
        self::assertSame('TRK-9', $result['tracking_number']);
    }

    public function testMissingConfigThrows(): void
    {
        $carrier = new GhnCarrier(new ScriptedShippingTransport([]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GHN is not configured');
        $carrier->rates($this->context());
    }

    public function testTransportRuntimeExceptionPassesThrough(): void
    {
        $carrier = $this->carrier([], new \RuntimeException('boom'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $carrier->rates($this->context());
    }

    public function testTransportOtherThrowableIsWrapped(): void
    {
        $carrier = $this->carrier([], new \InvalidArgumentException('bad input'));
        try {
            $carrier->rates($this->context());
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertSame('GHN request failed', $e->getMessage());
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }
    }

    public function testEmptyTransportResponseThrows(): void
    {
        $carrier = $this->carrier(['rates' => []]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GHN returned an invalid response');
        $carrier->rates($this->context());
    }

    public function testWeightFallsBackToContextWeight(): void
    {
        $transport = new ScriptedShippingTransport(['rates' => ['rates' => [['total' => 1000]]]]);
        $carrier = new GhnCarrier($transport, 'shop-1', 'tok-1');
        $carrier->rates(['weight_g' => 0]);
        self::assertSame(1, $transport->lastPayload['weight']);
        $carrier->rates(['weight_g' => 2500]);
        self::assertSame(2500, $transport->lastPayload['weight']);
    }
}

/** @internal test double */
final class ScriptedShippingTransport implements ShippingTransport
{
    /** @var array<string, mixed> */
    public array $lastPayload = [];
    public string $lastOperation = '';

    /** @param array<string, array<string, mixed>> $responses */
    public function __construct(private readonly array $responses, private readonly ?\Throwable $throw = null) {}

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function request(string $operation, array $payload): array
    {
        $this->lastOperation = $operation;
        $this->lastPayload = $payload;
        if ($this->throw !== null) throw $this->throw;
        /** @var array<string, mixed> $response */
        $response = $this->responses[$operation] ?? [];
        return $response;
    }
}
