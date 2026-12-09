<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\IntlCarriers\Extension as IntlCarriersExtension;
use App\Extensions\Siro\IntlCarriers\FakeCarrierTransport;
use App\Extensions\Siro\IntlCarriers\IntlCarriersService;
use App\Modules\Auth\Application\AuthService;
use App\Modules\Extension\Application\ExtensionDiscovery;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Application\ExtensionPackageInstaller;
use App\Modules\Extension\Application\ExtensionQualityGate;
use App\Modules\Extension\Application\ExtensionRouteLoader;
use App\Modules\Extension\Domain\ExtensionManifest;
use App\Modules\Platform\Infrastructure\UserStoreAdapter;
use App\Repositories\UserRepository;
use App\Support\CommerceScope;
use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Router;
use Siro\Core\ValidationException;
use Tests\TestCase;

/**
 * siro/intl-carriers: scoped per-carrier settings with masked credentials,
 * deterministic fake quote/tracking/label, auth matrix, scope isolation,
 * packaging and QIT-lite. No carrier API is live-verified.
 */
final class ExtensionIntlCarriersTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(IntlCarriersExtension::class);
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require dirname(__DIR__, 2) . '/routes/api.php';
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        $this->resetMountedRoutes();
        parent::tearDown();
    }

    private function resetMountedRoutes(): void
    {
        $property = (new \ReflectionClass(ExtensionRouteLoader::class))->getProperty('mounted');
        $property->setAccessible(true);
        $property->setValue(null, null);
    }

    private function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = []): array
    {
        $request = new Request($method, $path, [], $headers, $body, '127.0.0.1');
        try {
            $response = $this->router->dispatch($request);
        } catch (ValidationException $exception) {
            $response = $exception->toResponse();
        }
        ob_start();
        $response->send();
        $output = (string) ob_get_clean();
        return ['status' => $response->statusCode(), 'json' => json_decode($output, true)];
    }

    private function lifecycle(): ExtensionLifecycleService
    {
        return new ExtensionLifecycleService(ExtensionDiscovery::classes($this->basePath()));
    }

    private function token(string $role = 'admin'): string
    {
        $email = 'carriers-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'carriers', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
        return $auth->login($email, 'secret123')->access;
    }

    /** @return array<string, string> */
    private function headers(string $access, string $store = 'default', string $channel = 'web', string $locale = 'en'): array
    {
        return [
            'Authorization' => 'Bearer ' . $access,
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => $locale,
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'carriers-' . bin2hex(random_bytes(6)),
        ];
    }

    /** @return array<string, string> */
    private function scopeHeaders(string $store = 'default', string $channel = 'web'): array
    {
        return [
            'X-Store-Id' => $store,
            'X-Channel-Id' => $channel,
            'X-Locale' => 'en',
            'X-Currency' => 'USD',
            'Idempotency-Key' => 'carriers-pub-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableExtension(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new IntlCarriersExtension())->manifest()));
        $service->enable(IntlCarriersExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';
    }

    /** @param array<string, mixed> $json @return array<string, mixed> */
    private function data(array $json): array
    {
        $data = $json['data'] ?? null;
        self::assertIsArray($data);
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $carriers @return array<string, mixed> */
    private function carrierRow(array $carriers, string $carrier): array
    {
        foreach ($carriers as $row) {
            if (($row['carrier'] ?? null) === $carrier) {
                return $row;
            }
        }
        self::fail('carrier row missing: ' . $carrier);
    }

    private function saveDhlAndUps(string $access): void
    {
        $response = $this->call('PUT', '/api/ext/siro/intl-carriers/admin/settings', [
            'carriers' => [
                [
                    'carrier' => 'dhl', 'enabled' => true, 'mode' => 'sandbox',
                    'account_id' => 'DHL-ACC-1', 'api_key' => 'dhl-key-12345678', 'api_secret' => 'dhl-secret-87654321',
                    'origin_country' => 'VN', 'services' => ['express_worldwide', 'economy_select'],
                ],
                ['carrier' => 'ups', 'enabled' => true, 'origin_country' => 'VN'],
            ],
        ], $this->headers($access));
        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
    }

    public function testManifestAndMigrationDeclareIntlCarriers(): void
    {
        self::assertContains(IntlCarriersExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new IntlCarriersExtension())->manifest();
        self::assertSame('siro/intl-carriers', $manifest['id']);
        self::assertSame(['shipping.provider', 'intl-carriers:read', 'intl-carriers:manage'], $manifest['capabilities']);
        self::assertSame(['intl-carriers:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261206000004_create_ext_intl_carriers.php', $manifest['migrations'][0]);
        self::assertSame(['cart'], $manifest['slots']['storefront']);
        self::assertCount(2, $manifest['admin']['panels']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/IntlCarriers/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/intl-carriers', $package['id'] ?? null);
        self::assertSame(['cart'], $package['slots']['storefront'] ?? null);

        $this->enableExtension();
        foreach (['ext_intl_carrier_settings', 'ext_intl_carrier_shipments'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableExtension();
        $noAuth = $this->call('GET', '/api/ext/siro/intl-carriers/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/intl-carriers/admin/settings', [], $this->headers($viewer));
        self::assertSame(403, $denied['status']);
        $quoteDenied = $this->call('POST', '/api/ext/siro/intl-carriers/admin/test-quote', [
            'destination_country' => 'US', 'weight_g' => 1000,
        ], $this->headers($viewer));
        self::assertSame(403, $quoteDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/intl-carriers/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        $data = $this->data($allowed['json']);
        self::assertFalse($data['live_verified']);
        self::assertSame('fake', $data['transport']);
        self::assertIsArray($data['carriers']);
        self::assertCount(4, $data['carriers']);
        self::assertArrayHasKey('table', $data);
    }

    public function testSettingsMaskCredentialsAndScopeIsolation(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveDhlAndUps($admin);

        $settings = $this->call('GET', '/api/ext/siro/intl-carriers/admin/settings', [], $this->headers($admin));
        $data = $this->data($settings['json']);
        /** @var list<array<string, mixed>> $carriers */
        $carriers = $data['carriers'];
        $dhl = $this->carrierRow($carriers, 'dhl');
        self::assertTrue($dhl['enabled']);
        self::assertTrue($dhl['api_key_set']);
        self::assertSame('••••5678', $dhl['api_key_masked']);
        self::assertSame('••••4321', $dhl['api_secret_masked']);
        self::assertArrayNotHasKey('api_key', $dhl);
        self::assertSame(['express_worldwide', 'economy_select'], $dhl['services']);
        $fedex = $this->carrierRow($carriers, 'fedex');
        self::assertFalse($fedex['enabled']);
        self::assertFalse($fedex['api_key_set']);

        // Masked round-trip keeps the stored secret; explicit clear wipes it.
        $roundTrip = $this->call('PUT', '/api/ext/siro/intl-carriers/admin/settings', [
            'carriers' => [['carrier' => 'dhl', 'api_key' => '••••5678', 'mode' => 'live']],
        ], $this->headers($admin));
        self::assertSame(200, $roundTrip['status']);
        $dhlAfter = $this->carrierRow($this->data($roundTrip['json'])['carriers'], 'dhl');
        self::assertTrue($dhlAfter['api_key_set']);
        self::assertSame('live', $dhlAfter['mode']);

        $cleared = $this->call('PUT', '/api/ext/siro/intl-carriers/admin/settings', [
            'carriers' => [['carrier' => 'dhl', 'clear_credentials' => true]],
        ], $this->headers($admin));
        $dhlCleared = $this->carrierRow($this->data($cleared['json'])['carriers'], 'dhl');
        self::assertFalse($dhlCleared['api_key_set']);
        self::assertSame('', $dhlCleared['api_key_masked']);

        // Other scope sees defaults, public payload hides credentials.
        $other = $this->call('GET', '/api/ext/siro/intl-carriers/admin/settings', [], $this->headers($admin, 'store-b'));
        $otherDhl = $this->carrierRow($this->data($other['json'])['carriers'], 'dhl');
        self::assertFalse($otherDhl['enabled']);

        $public = $this->call('GET', '/api/ext/siro/intl-carriers/public', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        $publicData = $this->data($public['json']);
        self::assertTrue($publicData['enabled']);
        self::assertIsArray($publicData['carriers']);
        self::assertCount(2, $publicData['carriers']);
        self::assertStringNotContainsString('dhl-key', (string) json_encode($publicData));
        self::assertStringNotContainsString('DHL-ACC-1', (string) json_encode($publicData));
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $cases = [
            ['carriers' => [['carrier' => 'ghn', 'enabled' => true]]],
            ['carriers' => [['carrier' => 'dhl', 'mode' => 'production']]],
            ['carriers' => [['carrier' => 'dhl', 'services' => ['ground']]]],
            ['carriers' => [['carrier' => 'dhl', 'origin_country' => 'VNM']]],
            ['carriers' => [['carrier' => 'dhl', 'enabled' => 'maybe']]],
            ['carriers' => []],
            [],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/intl-carriers/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }
    }

    public function testQuoteDeterministicZonesAndVolumetricWeight(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveDhlAndUps($admin);

        $input = ['destination_country' => 'US', 'weight_g' => 1000, 'currency' => 'USD'];
        $first = $this->call('POST', '/api/ext/siro/intl-carriers/public/quote', $input, $this->scopeHeaders());
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        $quote = $this->data($first['json']);
        self::assertSame('fake', $quote['source']);
        self::assertFalse($quote['live_verified']);
        self::assertSame('international', $quote['zone']);
        self::assertSame('VN', $quote['origin_country']);
        self::assertSame(['dhl', 'ups'], $quote['carriers_quoted']);
        self::assertIsArray($quote['rates']);
        // DHL limited to 2 services + UPS all 3.
        self::assertCount(5, $quote['rates']);
        $amounts = array_column($quote['rates'], 'amount_minor');
        $sorted = $amounts;
        sort($sorted);
        self::assertSame($sorted, $amounts);
        foreach ($quote['rates'] as $rate) {
            self::assertSame('fake', $rate['source']);
            self::assertTrue($rate['carrier_enabled']);
        }

        $second = $this->call('POST', '/api/ext/siro/intl-carriers/public/quote', $input, $this->scopeHeaders());
        self::assertSame($quote['rates'], $this->data($second['json'])['rates']);

        // Volumetric weight wins: 50x40x30cm = 12kg billable.
        $bulky = $this->call('POST', '/api/ext/siro/intl-carriers/public/quote', [
            'destination_country' => 'SG', 'weight_g' => 500,
            'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30,
        ], $this->scopeHeaders());
        $bulkyQuote = $this->data($bulky['json']);
        self::assertSame(12000, $bulkyQuote['billable_weight_g']);
        self::assertSame('regional', $bulkyQuote['zone']);

        // Admin test-quote can quote a disabled carrier, flagged as such.
        $test = $this->call('POST', '/api/ext/siro/intl-carriers/admin/test-quote', [
            'carrier' => 'fedex', 'origin_country' => 'VN', 'destination_country' => 'DE', 'weight_g' => 2000,
        ], $this->headers($admin));
        self::assertSame(200, $test['status'], (string) json_encode($test['json']));
        $testQuote = $this->data($test['json']);
        self::assertSame(['fedex'], $testQuote['carriers_quoted']);
        self::assertIsArray($testQuote['rates']);
        self::assertFalse($testQuote['rates'][0]['carrier_enabled']);

        // Public quote never includes disabled carriers; invalid input 422.
        $invalid = $this->call('POST', '/api/ext/siro/intl-carriers/public/quote', [
            'destination_country' => 'USA', 'weight_g' => 1000,
        ], $this->scopeHeaders());
        self::assertSame(422, $invalid['status']);
        $noWeight = $this->call('POST', '/api/ext/siro/intl-carriers/public/quote', [
            'destination_country' => 'US',
        ], $this->scopeHeaders());
        self::assertSame(422, $noWeight['status']);
    }

    public function testLabelPurchaseReplayTrackAndCancel(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveDhlAndUps($admin);

        $body = [
            'carrier' => 'dhl', 'service' => 'express_worldwide',
            'destination_country' => 'US', 'destination_postal_code' => '10001',
            'weight_g' => 1500, 'order_ref' => 'ORD-1001', 'currency' => 'USD',
        ];
        $label = $this->call('POST', '/api/ext/siro/intl-carriers/admin/label', $body, $this->headers($admin));
        self::assertSame(200, $label['status'], (string) json_encode($label['json']));
        $shipment = $this->data($label['json']);
        self::assertFalse($shipment['replayed']);
        self::assertSame('created', $shipment['status']);
        self::assertSame('fake', $shipment['source']);
        self::assertMatchesRegularExpression('/^DHL\d{10}$/', (string) $shipment['tracking_number']);
        self::assertGreaterThan(0, $shipment['amount_minor']);

        $replay = $this->call('POST', '/api/ext/siro/intl-carriers/admin/label', $body, $this->headers($admin));
        $replayed = $this->data($replay['json']);
        self::assertTrue($replayed['replayed']);
        self::assertSame($shipment['id'], $replayed['id']);
        self::assertSame($shipment['tracking_number'], $replayed['tracking_number']);

        $list = $this->call('GET', '/api/ext/siro/intl-carriers/admin/shipments', [], $this->headers($admin));
        $listData = $this->data($list['json']);
        self::assertIsArray($listData['shipments']);
        self::assertCount(1, $listData['shipments']);
        self::assertArrayHasKey('table', $listData);

        $trackBody = ['carrier' => 'dhl', 'tracking_number' => $shipment['tracking_number']];
        $track = $this->call('POST', '/api/ext/siro/intl-carriers/admin/track', $trackBody, $this->headers($admin));
        self::assertSame(200, $track['status']);
        $tracking = $this->data($track['json']);
        self::assertContains($tracking['status'], ['created', 'in_transit', 'out_for_delivery', 'delivered']);
        self::assertSame('fake', $tracking['source']);
        $trackAgain = $this->call('POST', '/api/ext/siro/intl-carriers/admin/track', $trackBody, $this->headers($admin));
        self::assertSame($tracking['status'], $this->data($trackAgain['json'])['status']);

        $cancel = $this->call('POST', '/api/ext/siro/intl-carriers/admin/label/cancel', $trackBody, $this->headers($admin));
        self::assertSame('cancelled', $this->data($cancel['json'])['status']);
        $after = $this->call('GET', '/api/ext/siro/intl-carriers/admin/shipments', [], $this->headers($admin));
        self::assertSame('cancelled', $this->data($after['json'])['shipments'][0]['status']);

        $badService = $this->call('POST', '/api/ext/siro/intl-carriers/admin/label', [
            'carrier' => 'dhl', 'service' => 'ground', 'destination_country' => 'US', 'weight_g' => 100,
        ], $this->headers($admin));
        self::assertSame(422, $badService['status']);
    }

    public function testShippingProviderSurfaceAndFakeTransportUnits(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveDhlAndUps($admin);

        $extension = new IntlCarriersExtension();
        self::assertArrayHasKey('intl-carriers', $extension->shippingProviders());
        $rates = $extension->getRates(
            ['destination_country' => 'US', 'weight_g' => 1000, 'currency' => 'USD'],
            ['scope' => ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'USD']],
        );
        self::assertNotSame([], $rates);
        self::assertSame('fake', $rates[0]['source']);
        self::assertArrayHasKey('id', $rates[0]);
        self::assertSame([], $extension->getRates(['destination_country' => 'US', 'weight_g' => 1000], []));
        self::assertSame('delivered', $extension->normalizeStatus('delivered')['status']);
        self::assertSame('unknown', $extension->normalizeStatus('whatever')['status']);

        self::assertSame('domestic', FakeCarrierTransport::zone('VN', 'VN'));
        self::assertSame('regional', FakeCarrierTransport::zone('DE', 'FR'));
        self::assertSame('international', FakeCarrierTransport::zone('VN', 'US'));
        self::assertSame(12000, FakeCarrierTransport::billableWeightGrams([
            'weight_g' => 500, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30,
        ]));
        self::assertSame('••••5678', IntlCarriersService::mask('dhl-key-12345678'));
        self::assertSame('', IntlCarriersService::mask(''));

        $scope = new CommerceScope('default', 'web', 'vi', 'USD');
        $service = new IntlCarriersService();
        self::assertTrue($service->publicData($scope)['enabled']);
        self::assertFalse($service->publicData(new CommerceScope('nope', 'web', 'en', 'USD'))['enabled']);
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $headers = $this->headers($admin);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/intl-carriers/admin/settings', [
            'carriers' => [['carrier' => 'dhl', 'enabled' => true]],
        ], $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/IntlCarriers';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'intl-carriers-' . bin2hex(random_bytes(4)) . '.zip';
        try {
            $pack = (new ExtensionPackageInstaller($this->basePath()))->pack($dir, $zip);
            self::assertTrue($pack['ok']);
            $report = (new ExtensionQualityGate($this->basePath()))->run($zip);
            self::assertTrue($report['ok'], (string) json_encode($report));
            $checks = array_column($report['checks'], 'ok', 'name');
            self::assertTrue($checks['package']);
            self::assertTrue($checks['store-scope']);
            self::assertTrue($checks['route-auth']);
            self::assertTrue($checks['secret-scan']);
            self::assertTrue($checks['php-lint']);
        } finally {
            if (is_file($zip)) {
                @unlink($zip);
            }
        }
    }

    public function testDisableUnplugsRoutesAndUninstallRemovesData(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveDhlAndUps($admin);

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(IntlCarriersExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';

        $gone = $this->call('GET', '/api/ext/siro/intl-carriers/admin/settings', [], $this->headers($admin));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/intl-carriers/public', [], $this->scopeHeaders());
        self::assertSame(404, $publicGone['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(IntlCarriersExtension::id(), true);
        $tables = $this->tableNamesLike('ext_intl_carrier%');
        self::assertSame([], $tables);
        $orders = $this->tableNamesLike('orders');
        self::assertSame(['orders'], $orders);
    }
}
