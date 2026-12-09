<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\ShippoShipping\Extension as ShippoExtension;
use App\Extensions\Siro\ShippoShipping\FakeShippoTransport;
use App\Extensions\Siro\ShippoShipping\HttpShippoTransport;
use App\Extensions\Siro\ShippoShipping\SecretBox;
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
 * siro/shippo-shipping: scoped settings with encrypted token, test/live
 * mode guard, deterministic fake quote/label/refund/tracking, webhook
 * secret + idempotency, HTTP transport mapping (injected callable, no
 * network), auth matrix, scope isolation, packaging and QIT-lite.
 * No Shippo API is live-verified.
 */
final class ExtensionShippoShippingTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(ShippoExtension::class);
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
     * @param array<string, mixed> $query
     * @return array{status: int, json: mixed}
     */
    private function call(string $method, string $path, array $body = [], array $headers = [], array $query = []): array
    {
        $request = new Request($method, $path, $query, $headers, $body, '127.0.0.1');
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
        $email = 'shippo-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'shippo', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'shippo-' . bin2hex(random_bytes(6)),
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
            'Idempotency-Key' => 'shippo-pub-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableExtension(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new ShippoExtension())->manifest()));
        $service->enable(ShippoExtension::id());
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

    private function saveSettings(string $access, array $overrides = []): array
    {
        $response = $this->call('PUT', '/api/ext/siro/shippo-shipping/admin/settings', array_merge([
            'enabled' => true,
            'mode' => 'test',
            'origin_name' => 'Siro Store',
            'origin_street1' => '1 Le Loi',
            'origin_city' => 'Ho Chi Minh City',
            'origin_postal_code' => '700000',
            'origin_country' => 'VN',
            'carriers' => ['usps', 'ups'],
            'label_file_type' => 'PDF',
        ], $overrides), $this->headers($access));
        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
        return $this->data($response['json']);
    }

    public function testManifestAndMigrationDeclareShippo(): void
    {
        self::assertContains(ShippoExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new ShippoExtension())->manifest();
        self::assertSame('siro/shippo-shipping', $manifest['id']);
        self::assertSame(['shipping.provider', 'shippo:read', 'shippo:manage'], $manifest['capabilities']);
        self::assertSame(['shippo:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261208130001_create_ext_shippo_shipping.php', $manifest['migrations'][0]);
        self::assertSame(['cart', 'checkout'], $manifest['slots']['storefront']);
        self::assertCount(2, $manifest['admin']['panels']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/ShippoShipping/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/shippo-shipping', $package['id'] ?? null);
        self::assertSame(['cart', 'checkout'], $package['slots']['storefront'] ?? null);

        $this->enableExtension();
        foreach (['ext_shippo_settings', 'ext_shippo_shipments', 'ext_shippo_webhook_events'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableExtension();
        $noAuth = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/settings', [], $this->scopeHeaders());
        self::assertSame(401, $noAuth['status']);

        $viewer = $this->token('viewer');
        $denied = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/settings', [], $this->headers($viewer));
        self::assertSame(403, $denied['status']);
        $quoteDenied = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/test-quote', [
            'destination_country' => 'US', 'weight_g' => 1000,
        ], $this->headers($viewer));
        self::assertSame(403, $quoteDenied['status']);

        $admin = $this->token('admin');
        $allowed = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        $data = $this->data($allowed['json']);
        self::assertFalse($data['live_verified']);
        self::assertSame('fake', $data['transport']);
        self::assertFalse($data['enabled']);
        self::assertFalse($data['api_token_set']);
        self::assertArrayHasKey('table', $data);
        self::assertSame('/api/ext/siro/shippo-shipping/webhook/default/web', $data['webhook_path']);
    }

    public function testSettingsEncryptTokenMaskAndModeGuard(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $saved = $this->saveSettings($admin, [
            'api_token' => 'shippo_test_abcdef12345678',
            'webhook_secret' => 'whsec-98765432',
        ]);
        self::assertTrue($saved['api_token_set']);
        self::assertSame('••••5678', $saved['api_token_masked']);
        self::assertSame('••••5432', $saved['webhook_secret_masked']);
        self::assertArrayNotHasKey('api_token', $saved);
        self::assertSame('http', $saved['transport']);

        // Plaintext never reaches the database.
        $stmt = Database::connection()->query('SELECT api_token_enc, webhook_secret_enc FROM ext_shippo_settings LIMIT 1');
        self::assertNotFalse($stmt);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertStringStartsWith('enc:v1:', (string) $row['api_token_enc']);
        self::assertStringNotContainsString('shippo_test_', (string) $row['api_token_enc']);
        self::assertStringNotContainsString('whsec-', (string) $row['webhook_secret_enc']);
        self::assertSame('shippo_test_abcdef12345678', SecretBox::decrypt((string) $row['api_token_enc']));

        // Masked round-trip keeps the stored token.
        $roundTrip = $this->saveSettings($admin, ['api_token' => '••••5678']);
        self::assertTrue($roundTrip['api_token_set']);
        self::assertSame('••••5678', $roundTrip['api_token_masked']);

        // Mode guard: live token in test mode and test token in live mode.
        $liveInTest = $this->call('PUT', '/api/ext/siro/shippo-shipping/admin/settings', [
            'mode' => 'test', 'api_token' => 'shippo_live_abcdef12345678',
        ], $this->headers($admin));
        self::assertSame(422, $liveInTest['status']);
        $testInLive = $this->call('PUT', '/api/ext/siro/shippo-shipping/admin/settings', [
            'mode' => 'live',
        ], $this->headers($admin));
        self::assertSame(422, $testInLive['status']);

        // Clear wipes both credentials and falls back to the fake transport.
        $cleared = $this->saveSettings($admin, ['clear_credentials' => true]);
        self::assertFalse($cleared['api_token_set']);
        self::assertFalse($cleared['webhook_secret_set']);
        self::assertSame('fake', $cleared['transport']);

        // Other scope sees defaults; public payload hides credentials.
        $other = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/settings', [], $this->headers($admin, 'store-b'));
        self::assertFalse($this->data($other['json'])['enabled']);
        $public = $this->call('GET', '/api/ext/siro/shippo-shipping/public', [], $this->scopeHeaders());
        self::assertSame(200, $public['status']);
        $publicData = $this->data($public['json']);
        self::assertTrue($publicData['enabled']);
        self::assertCount(2, $publicData['carriers']);
        self::assertStringNotContainsString('shippo_test_', (string) json_encode($publicData));
        self::assertStringNotContainsString('Le Loi', (string) json_encode($publicData));
    }

    public function testInvalidSettingsReturn422(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $cases = [
            ['mode' => 'production'],
            ['carriers' => ['ghn']],
            ['origin_country' => 'VNM'],
            ['enabled' => 'maybe'],
            ['label_file_type' => 'GIF'],
            ['origin_email' => 'not-an-email'],
        ];
        foreach ($cases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/shippo-shipping/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }
    }

    public function testQuoteDeterministicZonesVolumetricAndDisabled(): void
    {
        $this->enableExtension();
        $admin = $this->token();

        // Disabled: public quote empty, admin test-quote still answers.
        $disabledPublic = $this->call('POST', '/api/ext/siro/shippo-shipping/public/quote', [
            'origin_country' => 'VN', 'destination_country' => 'US', 'weight_g' => 1000,
        ], $this->scopeHeaders());
        self::assertSame([], $this->data($disabledPublic['json'])['rates']);
        $disabledTest = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/test-quote', [
            'origin_country' => 'VN', 'destination_country' => 'US', 'weight_g' => 1000,
        ], $this->headers($admin));
        $disabledQuote = $this->data($disabledTest['json']);
        self::assertFalse($disabledQuote['shippo_enabled']);
        self::assertNotSame([], $disabledQuote['rates']);
        self::assertFalse($disabledQuote['rates'][0]['shippo_enabled']);

        $this->saveSettings($admin);
        $input = ['destination_country' => 'US', 'weight_g' => 1000, 'currency' => 'USD'];
        $first = $this->call('POST', '/api/ext/siro/shippo-shipping/public/quote', $input, $this->scopeHeaders());
        self::assertSame(200, $first['status'], (string) json_encode($first['json']));
        $quote = $this->data($first['json']);
        self::assertSame('fake', $quote['source']);
        self::assertFalse($quote['live_verified']);
        self::assertSame('international', $quote['zone']);
        self::assertSame('VN', $quote['origin_country']);
        // Only usps (3 services) + ups (3 services) are selected.
        self::assertCount(6, $quote['rates']);
        $amounts = array_column($quote['rates'], 'amount_minor');
        $sorted = $amounts;
        sort($sorted);
        self::assertSame($sorted, $amounts);
        foreach ($quote['rates'] as $rate) {
            self::assertSame('fake', $rate['source']);
            self::assertTrue($rate['shippo_enabled']);
            self::assertStringStartsWith('fake-rate-', (string) $rate['rate_id']);
        }

        $second = $this->call('POST', '/api/ext/siro/shippo-shipping/public/quote', $input, $this->scopeHeaders());
        self::assertSame($quote['rates'], $this->data($second['json'])['rates']);

        // Volumetric weight wins: 50x40x30cm = 12kg billable, regional zone.
        $bulky = $this->call('POST', '/api/ext/siro/shippo-shipping/public/quote', [
            'destination_country' => 'SG', 'weight_g' => 500,
            'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30,
        ], $this->scopeHeaders());
        $bulkyQuote = $this->data($bulky['json']);
        self::assertSame(12000, $bulkyQuote['billable_weight_g']);
        self::assertSame('regional', $bulkyQuote['zone']);

        $invalid = $this->call('POST', '/api/ext/siro/shippo-shipping/public/quote', [
            'destination_country' => 'USA', 'weight_g' => 1000,
        ], $this->scopeHeaders());
        self::assertSame(422, $invalid['status']);
        $noWeight = $this->call('POST', '/api/ext/siro/shippo-shipping/public/quote', [
            'destination_country' => 'US',
        ], $this->scopeHeaders());
        self::assertSame(422, $noWeight['status']);
    }

    public function testLabelPurchaseReplayRefundTrackAndCancel(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveSettings($admin);

        $body = [
            'carrier' => 'usps', 'service' => 'usps_priority',
            'destination_country' => 'US', 'destination_postal_code' => '10001',
            'weight_g' => 1500, 'order_ref' => 'ORD-2001', 'currency' => 'USD',
        ];
        $label = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', $body, $this->headers($admin));
        self::assertSame(200, $label['status'], (string) json_encode($label['json']));
        $shipment = $this->data($label['json']);
        self::assertFalse($shipment['replayed']);
        self::assertSame('label_purchased', $shipment['status']);
        self::assertSame('pre_transit', $shipment['tracking_status']);
        self::assertSame('fake', $shipment['source']);
        self::assertMatchesRegularExpression('/^9400\d{10}$/', (string) $shipment['tracking_number']);
        self::assertGreaterThan(0, $shipment['amount_minor']);
        self::assertStringStartsWith('fake-txn-', (string) $shipment['shippo_transaction_id']);

        $replay = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', $body, $this->headers($admin));
        $replayed = $this->data($replay['json']);
        self::assertTrue($replayed['replayed']);
        self::assertSame($shipment['id'], $replayed['id']);
        self::assertSame($shipment['tracking_number'], $replayed['tracking_number']);

        $list = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/shipments', [], $this->headers($admin));
        $listData = $this->data($list['json']);
        self::assertIsArray($listData['shipments']);
        self::assertCount(1, $listData['shipments']);
        self::assertArrayHasKey('table', $listData);

        $trackBody = ['carrier' => 'usps', 'tracking_number' => $shipment['tracking_number']];
        $track = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/track', $trackBody, $this->headers($admin));
        self::assertSame(200, $track['status']);
        $tracking = $this->data($track['json']);
        self::assertContains($tracking['status'], ['pre_transit', 'transit', 'delivered']);
        self::assertSame('fake', $tracking['source']);

        // Refund, then replay refund without a second call.
        $refund = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label/refund', [
            'tracking_number' => $shipment['tracking_number'],
        ], $this->headers($admin));
        self::assertSame(200, $refund['status'], (string) json_encode($refund['json']));
        $refunded = $this->data($refund['json']);
        self::assertSame('refunded', $refunded['status']);
        self::assertSame('SUCCESS', $refunded['refund_status']);
        self::assertFalse($refunded['replayed']);
        $refundReplay = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label/cancel', [
            'shipment_id' => $shipment['id'],
        ], $this->headers($admin));
        self::assertTrue($this->data($refundReplay['json'])['replayed']);

        $badService = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', [
            'carrier' => 'usps', 'service' => 'ups_ground', 'destination_country' => 'US', 'weight_g' => 100,
        ], $this->headers($admin));
        self::assertSame(422, $badService['status']);
        $missing = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label/refund', [
            'tracking_number' => '94000000000000',
        ], $this->headers($admin));
        self::assertSame(422, $missing['status']);
    }

    public function testLabelPurchaseByRateIdOnlyResolvesCarrierServiceAmount(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveSettings($admin);

        $shipmentFields = [
            'destination_country' => 'US', 'destination_postal_code' => '10001',
            'weight_g' => 1500, 'currency' => 'USD',
        ];
        $quote = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/test-quote', $shipmentFields, $this->headers($admin));
        self::assertSame(200, $quote['status'], (string) json_encode($quote['json']));
        $rate = null;
        foreach ($this->data($quote['json'])['rates'] as $candidate) {
            if (($candidate['carrier'] ?? null) === 'ups' && ($candidate['service'] ?? null) === 'ups_ground') {
                $rate = $candidate;
                break;
            }
        }
        self::assertIsArray($rate);

        // rate_id alone (no carrier/service) buys the quoted rate and
        // resolves carrier/service/label/amount from it.
        $label = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', $shipmentFields + [
            'rate_id' => $rate['rate_id'], 'order_ref' => 'ORD-RATE-ONLY',
        ], $this->headers($admin));
        self::assertSame(200, $label['status'], (string) json_encode($label['json']));
        $shipment = $this->data($label['json']);
        self::assertFalse($shipment['replayed']);
        self::assertSame('ups', $shipment['carrier']);
        self::assertSame('ups_ground', $shipment['service']);
        self::assertSame($rate['service_label'], $shipment['service_label']);
        self::assertSame($rate['amount_minor'], $shipment['amount_minor']);
        self::assertSame($rate['rate_id'], $shipment['shippo_rate_id']);
        self::assertMatchesRegularExpression('/^1Z\d{10}$/', (string) $shipment['tracking_number']);

        // Unknown rate_id and a rate_id contradicting carrier/service 422.
        $unknown = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', $shipmentFields + [
            'rate_id' => 'fake-rate-doesnotexist', 'order_ref' => 'ORD-RATE-UNKNOWN',
        ], $this->headers($admin));
        self::assertSame(422, $unknown['status']);
        $mismatch = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', $shipmentFields + [
            'rate_id' => $rate['rate_id'], 'carrier' => 'usps', 'service' => 'usps_priority',
            'order_ref' => 'ORD-RATE-MISMATCH',
        ], $this->headers($admin));
        self::assertSame(422, $mismatch['status']);

        // Unique scope+order_ref at the DB level, while absent order_refs
        // (stored NULL) never collide with each other.
        $stmt = Database::connection()->query('SELECT * FROM ext_shippo_shipments LIMIT 1');
        self::assertNotFalse($stmt);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        $row['id'] = 'dup' . bin2hex(random_bytes(8));
        $duplicateThrew = false;
        try {
            Database::table('ext_shippo_shipments')->insert($row);
        } catch (\Throwable) {
            $duplicateThrew = true;
        }
        self::assertTrue($duplicateThrew, 'duplicate scope+order_ref must violate the unique index');
        foreach ([1, 2] as $attempt) {
            $noRef = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', $shipmentFields + [
                'rate_id' => $rate['rate_id'],
            ], $this->headers($admin));
            self::assertSame(200, $noRef['status'], 'no-order_ref purchase #' . $attempt . ': ' . (string) json_encode($noRef['json']));
            self::assertSame('', $this->data($noRef['json'])['order_ref']);
        }
    }

    public function testWebhookSecretIdempotencyAndStatusUpdate(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveSettings($admin, ['webhook_secret' => 'whsec-98765432']);

        $label = $this->call('POST', '/api/ext/siro/shippo-shipping/admin/label', [
            'carrier' => 'ups', 'service' => 'ups_ground',
            'destination_country' => 'US', 'weight_g' => 800, 'order_ref' => 'ORD-2002',
        ], $this->headers($admin));
        $shipment = $this->data($label['json']);

        $payload = [
            'event' => 'track_updated',
            'test' => true,
            'data' => [
                'carrier' => 'ups',
                'tracking_number' => $shipment['tracking_number'],
                'tracking_status' => [
                    'status' => 'TRANSIT',
                    'status_details' => 'Departed facility',
                    'status_date' => '2026-12-08T10:00:00Z',
                ],
            ],
        ];
        $path = '/api/ext/siro/shippo-shipping/webhook/default/web';

        $noSecret = $this->call('POST', $path, $payload, $this->scopeHeaders());
        self::assertSame(401, $noSecret['status']);
        $badSecret = $this->call('POST', $path, $payload, $this->scopeHeaders(), ['secret' => 'wrong']);
        self::assertSame(401, $badSecret['status']);

        $ok = $this->call('POST', $path, $payload, $this->scopeHeaders(), ['secret' => 'whsec-98765432']);
        self::assertSame(200, $ok['status'], (string) json_encode($ok['json']));
        $event = $this->data($ok['json']);
        self::assertFalse($event['duplicate']);
        self::assertSame('transit', $event['status']);
        self::assertTrue($event['shipment_updated']);

        $replay = $this->call('POST', $path, $payload, $this->scopeHeaders(), ['secret' => 'whsec-98765432']);
        self::assertTrue($this->data($replay['json'])['duplicate']);

        $list = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/shipments', [], $this->headers($admin));
        self::assertSame('transit', $this->data($list['json'])['shipments'][0]['tracking_status']);

        // A later status with a new date is a new event, not a duplicate.
        $delivered = $payload;
        $delivered['data']['tracking_status'] = [
            'status' => 'DELIVERED', 'status_details' => 'Delivered', 'status_date' => '2026-12-10T10:00:00Z',
        ];
        $second = $this->call('POST', $path, $delivered, $this->scopeHeaders(), ['secret' => 'whsec-98765432']);
        self::assertFalse($this->data($second['json'])['duplicate']);
        $listAfter = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/shipments', [], $this->headers($admin));
        self::assertSame('delivered', $this->data($listAfter['json'])['shipments'][0]['tracking_status']);

        // Scope isolation: another store has no secret configured, fails closed.
        $otherScope = $this->call('POST', '/api/ext/siro/shippo-shipping/webhook/store-b/web', $payload, $this->scopeHeaders('store-b'), ['secret' => 'whsec-98765432']);
        self::assertSame(401, $otherScope['status']);

        // A non-duplicate DB failure is NOT acked as duplicate: it surfaces
        // as 500 so Shippo retries instead of the event being lost.
        Database::connection()->exec('DROP TABLE ext_shippo_webhook_events');
        $broken = $this->call('POST', $path, $payload, $this->scopeHeaders(), ['secret' => 'whsec-98765432']);
        self::assertSame(500, $broken['status'], (string) json_encode($broken['json']));
    }

    public function testHttpTransportMappingWithInjectedCallable(): void
    {
        $calls = [];
        $http = static function (string $method, string $url, array $headers, ?array $body) use (&$calls): array {
            $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
            if (str_ends_with($url, '/shipments/')) {
                return ['status' => 201, 'body' => [
                    'object_id' => 'shp_123',
                    'rates' => [[
                        'object_id' => 'rate_123', 'provider' => 'USPS', 'amount' => '12.34', 'currency' => 'USD',
                        'estimated_days' => 3,
                        'servicelevel' => ['token' => 'usps_priority', 'name' => 'Priority Mail'],
                    ], [
                        'object_id' => 'rate_456', 'provider' => 'FedEx', 'amount' => '20.00', 'currency' => 'USD',
                        'estimated_days' => 2,
                        'servicelevel' => ['token' => 'fedex_2_day', 'name' => 'FedEx 2Day'],
                    ]],
                ]];
            }
            if (str_ends_with($url, '/transactions/')) {
                return ['status' => 201, 'body' => [
                    'object_id' => 'txn_123', 'status' => 'SUCCESS',
                    'tracking_number' => '9400111899562537622299',
                    'label_url' => 'https://example.test/label.pdf',
                    'rate' => [
                        'provider' => 'USPS', 'amount' => '12.34', 'currency' => 'USD',
                        'servicelevel' => ['token' => 'usps_priority', 'name' => 'Priority Mail'],
                    ],
                ]];
            }
            if (str_ends_with($url, '/refunds/')) {
                return ['status' => 201, 'body' => ['object_id' => 'ref_123', 'status' => 'PENDING']];
            }
            return ['status' => 200, 'body' => [
                'tracking_status' => ['status' => 'TRANSIT', 'status_details' => 'In transit', 'status_date' => '2026-12-08T10:00:00Z'],
                'tracking_history' => [
                    ['status' => 'PRE_TRANSIT', 'status_details' => 'Label created', 'status_date' => '2026-12-07T10:00:00Z'],
                    ['status' => 'TRANSIT', 'status_details' => 'In transit', 'status_date' => '2026-12-08T10:00:00Z'],
                ],
            ]];
        };
        $transport = new HttpShippoTransport($http);
        $settings = [
            'mode' => 'test', 'api_token' => 'shippo_test_abcdef12345678',
            'origin_name' => 'Siro Store', 'origin_country' => 'VN', 'origin_city' => 'HCMC',
            'origin_postal_code' => '700000', 'carriers' => ['usps'], 'label_file_type' => 'PDF',
        ];
        $shipment = [
            'origin_country' => 'VN', 'destination_country' => 'US', 'destination_postal_code' => '10001',
            'weight_g' => 1000, 'length_cm' => 20.0, 'width_cm' => 15.0, 'height_cm' => 10.0, 'currency' => 'USD',
        ];

        $rates = $transport->quote($settings, $shipment);
        self::assertCount(1, $rates); // fedex filtered out by carrier selection
        self::assertSame('rate_123', $rates[0]['rate_id']);
        self::assertSame('usps', $rates[0]['carrier']);
        self::assertSame(1234, $rates[0]['amount_minor']);
        self::assertSame('shippo', $rates[0]['source']);
        self::assertSame('ShippoToken shippo_test_abcdef12345678', $calls[0]['headers']['Authorization']);
        self::assertSame(false, $calls[0]['body']['async']);
        self::assertSame('g', $calls[0]['body']['parcels'][0]['mass_unit']);

        $label = $transport->purchaseLabel($settings, $shipment + [
            'rate_id' => 'rate_123', 'carrier' => 'usps', 'service' => 'usps_priority',
        ]);
        self::assertSame('txn_123', $label['transaction_id']);
        self::assertSame('label_purchased', $label['status']);
        self::assertSame(1234, $label['amount_minor']);

        // rate_id alone: bought directly (no fresh quote, which would mint
        // different rate ids); carrier/service/amount come from the
        // transaction's rate object.
        $callsBefore = count($calls);
        $labelByRateOnly = $transport->purchaseLabel($settings, $shipment + ['rate_id' => 'rate_123']);
        self::assertSame($callsBefore + 1, count($calls));
        self::assertStringEndsWith('/transactions/', $calls[$callsBefore]['url']);
        self::assertSame('rate_123', $calls[$callsBefore]['body']['rate']);
        self::assertSame('usps', $labelByRateOnly['carrier']);
        self::assertSame('usps_priority', $labelByRateOnly['service']);
        self::assertSame('Priority Mail', $labelByRateOnly['service_label']);
        self::assertSame(1234, $labelByRateOnly['amount_minor']);

        $refund = $transport->refund($settings, ['shippo_transaction_id' => 'txn_123']);
        self::assertSame('PENDING', $refund['status']);

        $tracking = $transport->track($settings, 'usps', '9400111899562537622299');
        self::assertSame('transit', $tracking['status']);
        self::assertCount(2, $tracking['events']);
        self::assertSame('pre_transit', $tracking['events'][0]['status']);

        self::assertSame(1234, HttpShippoTransport::amountToMinor('12.34'));
        self::assertSame('delivered', HttpShippoTransport::normalizeTrackingStatus('DELIVERED'));
        self::assertSame('unknown', HttpShippoTransport::normalizeTrackingStatus('WHATEVER'));
    }

    public function testShippingProviderSurfaceAndFakeUnits(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->saveSettings($admin);

        $extension = new ShippoExtension();
        self::assertArrayHasKey('shippo', $extension->shippingProviders());
        $rates = $extension->getRates(
            ['destination_country' => 'US', 'weight_g' => 1000, 'currency' => 'USD'],
            ['scope' => ['store_id' => 'default', 'channel_id' => 'web', 'locale' => 'en', 'currency' => 'USD']],
        );
        self::assertNotSame([], $rates);
        self::assertSame('fake', $rates[0]['source']);
        self::assertArrayHasKey('id', $rates[0]);
        self::assertSame([], $extension->getRates(['destination_country' => 'US', 'weight_g' => 1000], []));
        self::assertSame('delivered', $extension->normalizeStatus('DELIVERED')['status']);
        self::assertSame('unknown', $extension->normalizeStatus('whatever')['status']);

        self::assertSame('domestic', FakeShippoTransport::zone('VN', 'VN'));
        self::assertSame('regional', FakeShippoTransport::zone('DE', 'FR'));
        self::assertSame('international', FakeShippoTransport::zone('VN', 'US'));
        self::assertSame(12000, FakeShippoTransport::billableWeightGrams([
            'weight_g' => 500, 'length_cm' => 50, 'width_cm' => 40, 'height_cm' => 30,
        ]));

        $scope = new CommerceScope('default', 'web', 'vi', 'USD');
        $service = new \App\Extensions\Siro\ShippoShipping\ShippoService();
        self::assertTrue($service->publicData($scope)['enabled']);
        self::assertFalse($service->publicData(new CommerceScope('nope', 'web', 'en', 'USD'))['enabled']);
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $headers = $this->headers($admin);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/shippo-shipping/admin/settings', [
            'enabled' => true,
        ], $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/ShippoShipping';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shippo-shipping-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->saveSettings($admin);

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(ShippoExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';

        $gone = $this->call('GET', '/api/ext/siro/shippo-shipping/admin/settings', [], $this->headers($admin));
        self::assertSame(404, $gone['status']);
        $publicGone = $this->call('GET', '/api/ext/siro/shippo-shipping/public', [], $this->scopeHeaders());
        self::assertSame(404, $publicGone['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(ShippoExtension::id(), true);
        self::assertSame([], $this->tableNamesLike('ext_shippo%'));
        self::assertSame(['orders'], $this->tableNamesLike('orders'));
    }
}
