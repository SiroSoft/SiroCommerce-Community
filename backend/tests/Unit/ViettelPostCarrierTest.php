<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Shipping\Contracts\ShippingTransport;
use App\Modules\Shipping\Infrastructure\ViettelPostCarrier;
use PHPUnit\Framework\TestCase;

final class ViettelPostCarrierTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['VIETTELPOST_API_URL', 'VIETTELPOST_USERNAME', 'VIETTELPOST_PASSWORD'] as $key) {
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
    private function carrier(array $responses, ?\Throwable $throw = null): ViettelPostCarrier
    {
        return new ViettelPostCarrier(new ScriptedShippingTransportVtp($responses, $throw), null, 'user-1', 'pass-1');
    }

    /** @return array<string, mixed> */
    private function context(): array
    {
        return [
            'origin' => ['district_id' => 1442, 'ward_code' => '20103', 'province_id' => 202],
            'destination' => ['district_id' => 1454, 'ward_code' => '20301', 'province_id' => 201],
            'packages' => [['weight_g' => 500], ['weight_g' => 300]],
        ];
    }

    public function testRatesNormalizesListWithDirectEta(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [
            ['MA_DV' => 'LCOD', 'TEN_DV' => 'Chuyen phat nhanh', 'GIA_CUOC' => 30000, 'currency' => 'VND', 'eta_days_min' => 1, 'eta_days_max' => 2],
            ['MONEY_FEE' => '18000', 'THOI_GIAN' => '3 - 5 ngay'],
        ]]]);
        $rates = $carrier->rates($this->context());
        self::assertCount(2, $rates);
        self::assertSame('LCOD', $rates[0]['code']);
        self::assertSame('Chuyen phat nhanh', $rates[0]['name']);
        self::assertSame(30000, $rates[0]['amount_minor']);
        self::assertSame([1, 2], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);
        self::assertSame('viettelpost-standard', $rates[1]['code']);
        self::assertSame('ViettelPost Standard', $rates[1]['name']);
        self::assertSame(18000, $rates[1]['amount_minor']);
        self::assertSame([3, 5], [$rates[1]['eta_days_min'], $rates[1]['eta_days_max']]);
    }

    public function testRatesAcceptsDataListAndSingleObject(): void
    {
        $fromDataList = $this->carrier(['rates' => ['data' => [
            ['price' => 10000, 'estimated_days' => ['min' => 2, 'max' => 4]],
        ]]]);
        $rates = $fromDataList->rates($this->context());
        self::assertSame([2, 4], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);

        $fromDataObject = $this->carrier(['rates' => ['data' => ['price' => 12000, 'estimated_days' => 5]]]);
        $rates = $fromDataObject->rates($this->context());
        self::assertSame([5, 5], [$rates[0]['eta_days_min'], $rates[0]['eta_days_max']]);
    }

    public function testRatesSkipsNonArrayRowsAndRowsWithoutAmount(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [
            'not-an-array',
            ['code' => 'x'],
            ['price' => 7000.9, 'currency' => 'usd'],
            ['price' => 8000, 'currency' => 'XX', 'eta_days_min' => 5, 'eta_days_max' => 2],
        ]]]);
        $rates = $carrier->rates($this->context());
        self::assertCount(2, $rates);
        self::assertSame(7000, $rates[0]['amount_minor']);
        self::assertSame('USD', $rates[0]['currency']);
        self::assertSame('VND', $rates[1]['currency']);
        self::assertSame([2, 5], [$rates[1]['eta_days_min'], $rates[1]['eta_days_max']]);
    }

    public function testRatesWithoutEtaReturnsZeroZero(): void
    {
        $carrier = $this->carrier(['rates' => ['rates' => [['price' => 5000]]]]);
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
        $carrier = $this->carrier(['rates' => ['rates' => [['price' => 11000]]]]);
        $rates = $carrier->quote($this->context());
        self::assertCount(1, $rates);
        self::assertSame(11000, $rates[0]['amount_minor']);
    }

    public function testCreateHappyPath(): void
    {
        $carrier = $this->carrier(['create_shipment' => ['data' => [
            'ORDER_NUMBER' => 'VTP-123', 'STATUS' => 'ready_to_pick',
        ]]]);
        $result = $carrier->create([
            'destination' => ['name' => 'Nguyen Van A', 'phone' => '0900000000', 'address' => '1 Le Loi', 'ward_code' => '20301', 'district_id' => 1454, 'province_id' => 201],
            'packages' => [['weight_g' => 1200]],
        ], 'idem-1');
        self::assertSame('VTP-123', $result['provider_reference']);
        self::assertSame('VTP-123', $result['tracking_number']);
        self::assertSame('label_created', $result['status']);
        self::assertSame('ready_to_pick', $result['provider_status']);
        self::assertSame('idem-1', $result['idempotency_key']);
    }

    public function testCreateFallsBackToTopLevelOrderNumber(): void
    {
        $carrier = $this->carrier(['create_shipment' => ['data' => ['status' => 'ok'], 'ORDER_NUMBER' => 'VTP-999']]);
        $result = $carrier->create(['destination' => []], 'idem-2');
        self::assertSame('VTP-999', $result['provider_reference']);
    }

    public function testCreateWithoutReferenceThrows(): void
    {
        $carrier = $this->carrier(['create_shipment' => ['data' => ['status' => 'ok']]]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ViettelPost returned no shipment reference');
        $carrier->create(['destination' => []], 'idem-3');
    }

    public function testCreateReturnLabelFlagsResult(): void
    {
        $carrier = $this->carrier(['create_return_label' => ['data' => ['ORDER_NUMBER' => 'VTP-R1']]]);
        $result = $carrier->createReturnLabel(['destination' => []], 'idem-r1');
        self::assertSame('VTP-R1', $result['provider_reference']);
        self::assertTrue($result['return_label']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cancelProvider')]
    public function testCancelBranches(array $response, bool $expected): void
    {
        $carrier = $this->carrier(['cancel' => $response]);
        $result = $carrier->cancel('VTP-1', 'idem-c1');
        self::assertSame($expected, $result['cancelled']);
        self::assertSame('VTP-1', $result['provider_reference']);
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
            'error false' => [['error' => false], true],
            'error true' => [['error' => true], false],
            'code 200' => [['code' => 200], true],
            'status 404' => [['status' => 404], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('trackProvider')]
    public function testTrackMapsStatuses(array $response, string $expected): void
    {
        $carrier = $this->carrier(['track' => $response]);
        $result = $carrier->track('VTP-5');
        self::assertSame($expected, $result['status']);
        self::assertSame('VTP-5', $result['tracking_number']);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function trackProvider(): array
    {
        return [
            'numeric 100' => [['data' => ['STATUS' => '100', 'ORDER_NUMBER' => 'VTP-5']], 'picked_up'],
            'numeric 101' => [['data' => ['STATUS' => '101']], 'exception'],
            'numeric 104' => [['data' => ['STATUS' => '104']], 'in_transit'],
            'numeric 200' => [['data' => ['STATUS' => '200']], 'out_for_delivery'],
            'numeric 201' => [['data' => ['STATUS' => '201']], 'delivered'],
            'numeric 202' => [['data' => ['STATUS' => '202']], 'returned'],
            'numeric 400' => [['data' => ['STATUS' => '400']], 'cancelled'],
            'numeric 500' => [['data' => ['STATUS' => '500']], 'exception'],
            'numeric 999' => [['data' => ['STATUS' => '999']], 'unknown'],
            'string delivering' => [['data' => ['STATUS' => 'delivering']], 'out_for_delivery'],
            'string failed' => [['data' => ['STATUS' => 'failed']], 'exception'],
            'data list first record' => [['data' => [['STATUS' => '201', 'ORDER_NUMBER' => 'VTP-5']]], 'delivered'],
            'no data envelope' => [['STATUS' => 'delivered'], 'delivered'],
        ];
    }

    public function testMissingConfigThrows(): void
    {
        $carrier = new ViettelPostCarrier(new ScriptedShippingTransportVtp([]), null, null, null);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ViettelPost is not configured');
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
            self::assertSame('ViettelPost request failed', $e->getMessage());
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }
    }

    public function testEmptyTransportResponseThrows(): void
    {
        $carrier = $this->carrier(['rates' => []]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ViettelPost returned an invalid response');
        $carrier->rates($this->context());
    }

    public function testWeightFallsBackToContextWeight(): void
    {
        $transport = new ScriptedShippingTransportVtp(['rates' => ['rates' => [['price' => 1000]]]]);
        $carrier = new ViettelPostCarrier($transport, null, 'user-1', 'pass-1');
        $carrier->rates(['weight_g' => 0]);
        self::assertSame(1, $transport->lastPayload['PRODUCT_WEIGHT']);
        $carrier->rates(['weight_g' => 2500]);
        self::assertSame(2500, $transport->lastPayload['PRODUCT_WEIGHT']);
    }
}

/** @internal test double */
final class ScriptedShippingTransportVtp implements ShippingTransport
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
