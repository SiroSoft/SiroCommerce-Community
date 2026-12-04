<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\ExtensionInterface;
use App\Contracts\ShippingProviderInterface;
use App\Extension\ExtensionRegistry;
use App\Modules\Platform\Infrastructure\ConfiguredShippingProviderRegistry;
use App\Modules\Platform\Infrastructure\DhlCarrier;
use App\Modules\Shipping\Infrastructure\GhnCarrier;
use App\Modules\Platform\Infrastructure\ShippingEvidenceStoreAdapter;
use App\Modules\Platform\Infrastructure\ShippingShipmentStoreAdapter;
use App\Modules\Shipping\Infrastructure\ViettelPostCarrier;
use App\Modules\Shipping\Application\ShippingEstimateService;
use App\Modules\Shipping\Application\ShippingService;
use App\Modules\Shipping\Contracts\DhlTransport;
use App\Support\CommerceScope;
use App\Support\Ids;
use Siro\Core\Database;
use Tests\TestCase;

/**
 * ShippingEstimateService through its public estimate() API:
 * native domestic/international fallback, live DHL (sandbox + a fake
 * transport for ETA mapping), and flat-rate via a fake registered
 * extension provider.
 */
final class ShippingEstimateServiceTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    /** @var array<int, mixed> */
    private array $flatRates = [];

    private const ENV_KEYS = [
        'SHIPPING_PROVIDER', 'SHIPPING_ORIGIN_COUNTRY', 'SHIPPING_ORIGIN_REGION',
        'SHIPPING_ORIGIN_POSTAL_CODE', 'SHIPPING_FLAT_RATE_MINOR', 'SHIPPING_EXPRESS_RATE_MINOR',
        'SHIPPING_INTL_MULTIPLIER', 'SHIPPING_FREE_OVER_MINOR', 'SHIPPING_ETA_MIN_DAYS',
        'SHIPPING_ETA_MAX_DAYS', 'SHIPPING_DEFAULT_WEIGHT_G', 'DHL_MODE', 'APP_ENV',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? getenv($key) ?: null;
        }
        ExtensionRegistry::unregister('test-flat-shipping');
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::unregister('test-flat-shipping');
        foreach (self::ENV_KEYS as $key) {
            if ($this->savedEnv[$key] === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $this->savedEnv[$key];
                putenv($key . '=' . $this->savedEnv[$key]);
            }
        }
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function scope(): CommerceScope
    {
        return new CommerceScope('default', 'web', 'vi', 'VND');
    }

    /** @param array<string, mixed> $dest */
    private function dest(array $dest = []): array
    {
        return array_merge(['country' => 'VN', 'region' => 'HN', 'postal_code' => '100000'], $dest);
    }

    private function seedVariant(string $id, int $weightG = 500, int $priceMinor = 100000): void
    {
        $productId = Ids::new();
        Database::table('products')->insert([
            'id' => $productId, 'name' => 'Widget', 'slug' => 'widget-' . $id,
            'status' => 'published', 'type' => 'simple', 'bundle_pricing_mode' => 'component_sum',
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        Database::table('product_variants')->insert([
            'id' => $id, 'product_id' => $productId, 'sku' => 'SKU-' . $id,
            'price_minor' => $priceMinor, 'weight_g' => $weightG,
        ]);
    }

    // ------------------------------------------------------------ native

    public function testNativeDomesticEstimate(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $result = (new ShippingEstimateService())->estimate($variantId, 2, $this->dest(), $this->scope());

        self::assertTrue($result['estimated']);
        self::assertSame('native', $result['provider']);
        self::assertSame('estimated', $result['disclaimer']);
        self::assertNull($result['fallback_reason']);
        self::assertSame(1500000, $result['free_shipping_threshold_minor']);
        self::assertSame(1000, $result['packages'][0]['weight_g']);
        self::assertCount(2, $result['methods']);
        self::assertSame('standard', $result['methods'][0]['code']);
        self::assertSame(30000, $result['methods'][0]['amount_minor']);
        self::assertSame([2, 4], [$result['methods'][0]['eta_days_min'], $result['methods'][0]['eta_days_max']]);
        self::assertSame('express', $result['methods'][1]['code']);
        self::assertSame(60000, $result['methods'][1]['amount_minor']);
    }

    public function testNativeInternationalEstimateUsesMultiplier(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(['country' => 'US', 'region' => 'CA', 'postal_code' => '90001']), $this->scope());

        self::assertCount(1, $result['methods']);
        self::assertSame(90000, $result['methods'][0]['amount_minor']);
        self::assertSame([5, 10], [$result['methods'][0]['eta_days_min'], $result['methods'][0]['eta_days_max']]);
    }

    public function testEtaEnvSwapIsNormalized(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_ETA_MIN_DAYS', '5');
        $this->setEnv('SHIPPING_ETA_MAX_DAYS', '2');
        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(), $this->scope());
        self::assertSame([2, 5], [$result['methods'][0]['eta_days_min'], $result['methods'][0]['eta_days_max']]);
    }

    public function testFreeThresholdZeroBecomesNull(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_FREE_OVER_MINOR', '0');
        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(), $this->scope());
        self::assertNull($result['free_shipping_threshold_minor']);
    }

    public function testInvalidOriginEnvFallsBackToVn(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_ORIGIN_COUNTRY', 'XX');
        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(), $this->scope());
        self::assertSame('VN', $result['origin']['country']);
        self::assertSame('HN', $result['origin']['region']);
    }

    // ------------------------------------------------------------ validation

    public function testEstimateValidationErrors(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $service = new ShippingEstimateService();

        foreach ([
            ['', 1, 'Variant is required'],
            [str_repeat('x', 65), 1, 'Variant is required'],
            [$variantId, 0, 'Quantity must be between 1 and 99'],
            [$variantId, 100, 'Quantity must be between 1 and 99'],
            ['missing-variant', 1, 'Variant is not available'],
        ] as [$id, $qty, $message]) {
            try {
                $service->estimate($id, $qty, $this->dest(), $this->scope());
                self::fail('Expected exception for variant=' . $id . ' qty=' . $qty);
            } catch (\InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    public function testEstimateRejectsUnsupportedDestinationCountry(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported destination country');
        (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(['country' => 'XX']), $this->scope());
    }

    public function testEstimateRejectsEmptyDestinationRegion(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid destination region');
        (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(['region' => '']), $this->scope());
    }

    // ------------------------------------------------------------ live DHL

    public function testLiveDhlSandboxEstimate(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_PROVIDER', 'dhl');
        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(), $this->scope());

        self::assertFalse($result['estimated']);
        self::assertSame('dhl', $result['provider']);
        self::assertSame('live', $result['disclaimer']);
        self::assertNull($result['fallback_reason']);
        self::assertCount(1, $result['methods']);
        self::assertSame('dhl-express-worldwide', $result['methods'][0]['code']);
        self::assertSame(250000, $result['methods'][0]['amount_minor']);
        self::assertSame([0, 0], [$result['methods'][0]['eta_days_min'], $result['methods'][0]['eta_days_max']]);
    }

    public function testLiveRatesMapEtaVariantsAndSkipInvalidRates(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_PROVIDER', 'dhl');

        // NOTE: mapMethods() also guards against non-array rates and rates
        // with an empty code / non-numeric amount / bad currency, but those
        // can never arrive here: ShippingService::quote() (and the carriers
        // beneath it) reject them first. Those two `continue` guards are
        // defensive-only and are not coverable through estimate().
        $rates = [
            ['code' => 'a', 'name' => 'A', 'amount_minor' => 1000, 'currency' => 'VND', 'eta_days_min' => 2, 'eta_days_max' => 5],
            ['code' => 'b', 'name' => 'B', 'amount_minor' => 2000, 'currency' => 'VND', 'estimated_days' => ['min' => 3, 'max' => 6]],
            ['code' => 'c', 'name' => 'C', 'amount_minor' => 3000, 'currency' => 'VND', 'estimated_days' => 4],
            ['code' => 'd', 'name' => 'D', 'amount_minor' => 4000, 'currency' => 'VND', 'eta_days_min' => 9, 'eta_days_max' => 1],
            ['code' => 'e', 'name' => 'E', 'amount_minor' => 5000, 'currency' => 'VND', 'eta_days_min' => '7'],
            ['code' => 'f', 'name' => 'F', 'amount_minor' => 6000, 'currency' => 'VND', 'eta_days_min' => 2.5, 'eta_days_max' => 400],
        ];
        $service = new ShippingEstimateService($this->shippingServiceWithRates($rates));
        $result = $service->estimate($variantId, 1, $this->dest(), $this->scope());

        self::assertSame('dhl', $result['provider']);
        self::assertCount(6, $result['methods']);
        $etas = array_map(fn (array $m): array => [$m['eta_days_min'], $m['eta_days_max']], $result['methods']);
        self::assertSame([[2, 5], [3, 6], [4, 4], [1, 9], [7, 7], [2, 365]], $etas);
    }

    /** @param array<int, mixed> $rates */
    private function shippingServiceWithRates(array $rates): ShippingService
    {
        $transport = new class($rates) implements DhlTransport {
            /** @param array<int, mixed> $rates */
            public function __construct(private readonly array $rates) {}
            public function request(string $operation, array $payload): array
            {
                return ['rates' => $this->rates];
            }
        };
        return new ShippingService(
            new ConfiguredShippingProviderRegistry(
                new DhlCarrier($transport),
                new GhnCarrier(),
                new ViettelPostCarrier(),
            ),
            new ShippingEvidenceStoreAdapter(),
            new ShippingShipmentStoreAdapter(),
        );
    }

    // ------------------------------------------------------------ flat rate

    public function testFlatProviderFallsBackWhenNotRegistered(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_PROVIDER', 'flat');
        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(), $this->scope());

        self::assertTrue($result['estimated']);
        self::assertSame('native', $result['provider']);
        self::assertSame('provider_unavailable', $result['fallback_reason']);
    }

    public function testFlatProviderEstimate(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId, 500, 200000);
        $this->setEnv('SHIPPING_PROVIDER', 'flat');
        $this->flatRates = [
            ['id' => 'flat-standard', 'label' => 'Flat Standard', 'amount_minor' => 15000, 'free_over_minor' => 500000],
            ['id' => '', 'amount_minor' => 100],
            'not-an-array',
            ['id' => 'bad-amount', 'amount_minor' => 'nope'],
        ];
        $this->registerFlatExtension();

        $result = (new ShippingEstimateService())->estimate($variantId, 2, $this->dest(), $this->scope());

        self::assertTrue($result['estimated']);
        self::assertSame('flat', $result['provider']);
        self::assertSame('estimated', $result['disclaimer']);
        self::assertSame(500000, $result['free_shipping_threshold_minor']);
        self::assertCount(1, $result['methods']);
        self::assertSame('flat-standard', $result['methods'][0]['code']);
        self::assertSame('Flat Standard', $result['methods'][0]['label']);
        self::assertSame(15000, $result['methods'][0]['amount_minor']);
    }

    public function testFlatProviderWithNoRatesFallsBack(): void
    {
        $variantId = Ids::new();
        $this->seedVariant($variantId);
        $this->setEnv('SHIPPING_PROVIDER', 'flat');
        $this->flatRates = [];
        $this->registerFlatExtension();

        $result = (new ShippingEstimateService())->estimate($variantId, 1, $this->dest(), $this->scope());
        self::assertSame('native', $result['provider']);
        self::assertSame('provider_unavailable', $result['fallback_reason']);
    }

    private function registerFlatExtension(): void
    {
        $holder = $this;
        $provider = new class($holder) implements ShippingProviderInterface {
            public function __construct(private readonly ShippingEstimateServiceTest $holder) {}
            public function getRates(array $shipment, array $ctx): array { return $this->holder->flatRates(); }
            public function createShipment(array $shipment, array $ctx): array { return []; }
            public function createReturnLabel(array $shipment, array $ctx): array { return []; }
            public function normalizeStatus(string $providerStatus, array $ctx = []): array { return []; }
            public function cancelShipment(string $shipmentId, array $ctx): array { return []; }
            public function track(string $shipmentId, array $ctx): array { return []; }
        };
        $extension = new class($provider) implements ExtensionInterface {
            public function __construct(private readonly ShippingProviderInterface $provider) {}
            public static function id(): string { return 'test-flat-shipping'; }
            public static function compatibleCore(): string { return '*'; }
            public static function compatibleCommerce(): string { return '*'; }
            public function config(): array { return []; }
            public function boot(): void {}
            public function shutdown(): void {}
            public function paymentGateways(): array { return []; }
            public function shippingProviders(): array { return ['flat' => $this->provider]; }
        };
        ExtensionRegistry::register($extension);
    }

    /** @return array<int, mixed> */
    public function flatRates(): array
    {
        return $this->flatRates;
    }
}
