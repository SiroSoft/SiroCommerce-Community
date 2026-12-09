<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Extension\ExtensionRegistry;
use App\Extensions\Siro\TaxAutomation\Extension as TaxAutomationExtension;
use App\Extensions\Siro\TaxAutomation\EuVatEngine;
use App\Extensions\Siro\TaxAutomation\TaxAutomationService;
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
 * siro/tax-automation: scoped settings with masked credentials, merchant-
 * configured rate table, EU VAT/OSS engine (reverse charge, threshold),
 * Avalara/TaxJar fake transport, auth matrix, packaging and QIT-lite.
 */
final class ExtensionTaxAutomationTest extends TestCase
{
    private Router $router;

    /** @var list<Router> */
    private array $retiredRouters = [];

    protected function setUp(): void
    {
        parent::setUp();
        class_exists(TaxAutomationExtension::class);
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
        $email = 'taxauto-' . bin2hex(random_bytes(4)) . '@test.local';
        $auth = new AuthService(new UserStoreAdapter(new UserRepository()));
        $auth->register(['name' => 'taxauto', 'email' => $email, 'password' => 'secret123', 'role' => $role]);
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
            'Idempotency-Key' => 'taxauto-' . bin2hex(random_bytes(6)),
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
            'Idempotency-Key' => 'taxauto-pub-' . bin2hex(random_bytes(6)),
        ];
    }

    private function enableExtension(): void
    {
        $service = $this->lifecycle();
        $service->discover();
        $service->install(ExtensionManifest::fromArray((new TaxAutomationExtension())->manifest()));
        $service->enable(TaxAutomationExtension::id());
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

    private function configureEuVat(string $access, bool $ossEnabled = true, int $threshold = 1000000): void
    {
        $settings = $this->call('PUT', '/api/ext/siro/tax-automation/admin/settings', [
            'enabled' => true, 'provider' => 'eu_vat', 'mode' => 'sandbox',
            'origin_country' => 'DE', 'oss_enabled' => $ossEnabled,
            'oss_threshold_minor' => $threshold, 'oss_currency' => 'EUR',
            'api_key' => 'tax-key-12345678', 'api_secret' => 'tax-secret-87654321',
        ], $this->headers($access));
        self::assertSame(200, $settings['status'], (string) json_encode($settings['json']));
        foreach ([['DE', 1900], ['FR', 2000], ['NL', 2100]] as [$country, $bp]) {
            $rate = $this->call('POST', '/api/ext/siro/tax-automation/admin/rates', [
                'country' => $country, 'tax_class' => 'standard', 'rate_basis_points' => $bp,
                'source_note' => 'merchant verified fixture',
            ], $this->headers($access));
            self::assertSame(200, $rate['status'], (string) json_encode($rate['json']));
        }
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function calculate(string $access, array $input, bool $admin = true): array
    {
        $path = $admin ? '/api/ext/siro/tax-automation/admin/calculate' : '/api/ext/siro/tax-automation/public/calculate';
        $response = $this->call('POST', $path, $input, $admin ? $this->headers($access) : $this->scopeHeaders());
        self::assertSame(200, $response['status'], (string) json_encode($response['json']));
        return $this->data($response['json']);
    }

    public function testManifestAndMigrationDeclareTaxAutomation(): void
    {
        self::assertContains(TaxAutomationExtension::class, ExtensionDiscovery::classes($this->basePath()));
        $manifest = (new TaxAutomationExtension())->manifest();
        self::assertSame('siro/tax-automation', $manifest['id']);
        self::assertSame(['tax-automation:read', 'tax-automation:manage'], $manifest['capabilities']);
        self::assertSame(['tax-automation:manage'], $manifest['permissions']);
        self::assertSame('migrations/20261206000005_create_ext_tax_automation.php', $manifest['migrations'][0]);
        self::assertCount(3, $manifest['admin']['panels']);
        self::assertArrayNotHasKey('storefront', $manifest['slots']);

        $raw = file_get_contents($this->basePath() . '/app/Extensions/Siro/TaxAutomation/manifest.json');
        self::assertIsString($raw);
        $package = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('siro.extension/2', $package['schema'] ?? null);
        self::assertSame('siro/tax-automation', $package['id'] ?? null);

        $this->enableExtension();
        foreach (['ext_tax_automation_settings', 'ext_tax_automation_rates', 'ext_tax_automation_ledger'] as $table) {
            $statement = Database::connection()->query('SELECT * FROM ' . $table . ' LIMIT 0');
            self::assertNotFalse($statement, $table);
        }
        // No default legal rates are shipped.
        $admin = $this->token();
        $rates = $this->call('GET', '/api/ext/siro/tax-automation/admin/rates', [], $this->headers($admin));
        self::assertSame([], $this->data($rates['json'])['rates']);
    }

    public function testAdminRoutesRequireAuthAndManageCapability(): void
    {
        $this->enableExtension();
        self::assertSame(401, $this->call('GET', '/api/ext/siro/tax-automation/admin/settings', [], $this->scopeHeaders())['status']);
        $viewer = $this->token('viewer');
        self::assertSame(403, $this->call('GET', '/api/ext/siro/tax-automation/admin/settings', [], $this->headers($viewer))['status']);
        self::assertSame(403, $this->call('POST', '/api/ext/siro/tax-automation/admin/calculate', [
            'destination_country' => 'FR', 'amount_minor' => 10000,
        ], $this->headers($viewer))['status']);

        $admin = $this->token();
        $allowed = $this->call('GET', '/api/ext/siro/tax-automation/admin/settings', [], $this->headers($admin));
        self::assertSame(200, $allowed['status']);
        $data = $this->data($allowed['json']);
        self::assertFalse($data['enabled']);
        self::assertSame('eu_vat', $data['provider']);
        self::assertFalse($data['live_verified']);
        self::assertSame(1000000, $data['oss_threshold_minor']);
        self::assertArrayHasKey('table', $data);
        self::assertArrayHasKey('rates_notice', $data);
    }

    public function testSettingsMaskCredentialsAndRatesCrud(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->configureEuVat($admin);

        $settings = $this->data($this->call('GET', '/api/ext/siro/tax-automation/admin/settings', [], $this->headers($admin))['json']);
        self::assertTrue($settings['api_key_set']);
        self::assertSame('••••5678', $settings['api_key_masked']);
        self::assertArrayNotHasKey('api_key', $settings);

        $roundTrip = $this->data($this->call('PUT', '/api/ext/siro/tax-automation/admin/settings', [
            'api_key' => '••••5678',
        ], $this->headers($admin))['json']);
        self::assertTrue($roundTrip['api_key_set']);

        $rates = $this->data($this->call('GET', '/api/ext/siro/tax-automation/admin/rates', [], $this->headers($admin))['json']);
        self::assertIsArray($rates['rates']);
        self::assertCount(3, $rates['rates']);
        self::assertArrayHasKey('table', $rates);

        // Upsert updates in place; delete removes; other scope is isolated.
        $this->call('POST', '/api/ext/siro/tax-automation/admin/rates', [
            'country' => 'FR', 'rate_basis_points' => 2100,
        ], $this->headers($admin));
        $after = $this->data($this->call('GET', '/api/ext/siro/tax-automation/admin/rates', [], $this->headers($admin))['json']);
        self::assertCount(3, $after['rates']);
        $fr = null;
        foreach ($after['rates'] as $rate) {
            if (($rate['country'] ?? null) === 'FR') {
                $fr = $rate;
            }
        }
        self::assertIsArray($fr);
        self::assertSame(2100, $fr['rate_basis_points']);

        $other = $this->data($this->call('GET', '/api/ext/siro/tax-automation/admin/rates', [], $this->headers($admin, 'store-b'))['json']);
        self::assertSame([], $other['rates']);

        $deleted = $this->call('DELETE', '/api/ext/siro/tax-automation/admin/rates/' . $fr['id'], [], $this->headers($admin));
        self::assertSame(200, $deleted['status']);
        $missing = $this->call('DELETE', '/api/ext/siro/tax-automation/admin/rates/' . $fr['id'], [], $this->headers($admin));
        self::assertSame(404, $missing['status']);

        $cleared = $this->data($this->call('PUT', '/api/ext/siro/tax-automation/admin/settings', [
            'clear_credentials' => true,
        ], $this->headers($admin))['json']);
        self::assertFalse($cleared['api_key_set']);
    }

    public function testInvalidSettingsAndRatesReturn422(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $settingsCases = [
            ['provider' => 'stripe_tax'],
            ['mode' => 'production'],
            ['origin_country' => 'DEU'],
            ['oss_threshold_minor' => -1],
            ['oss_currency' => 'EURO'],
            ['enabled' => 'maybe'],
        ];
        foreach ($settingsCases as $body) {
            $response = $this->call('PUT', '/api/ext/siro/tax-automation/admin/settings', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }
        $rateCases = [
            ['country' => 'FRA', 'rate_basis_points' => 2000],
            ['country' => 'FR', 'rate_basis_points' => 10001],
            ['country' => 'FR', 'rate_basis_points' => -5],
            ['country' => 'FR', 'tax_class' => 'luxury', 'rate_basis_points' => 2000],
            ['country' => 'FR'],
        ];
        foreach ($rateCases as $body) {
            $response = $this->call('POST', '/api/ext/siro/tax-automation/admin/rates', $body, $this->headers($admin));
            self::assertSame(422, $response['status'], 'Expected 422 for ' . json_encode($body));
        }
    }

    public function testEuVatCalculationSchemes(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $this->configureEuVat($admin);

        $domestic = $this->calculate($admin, ['destination_country' => 'DE', 'amount_minor' => 10000, 'currency' => 'EUR']);
        self::assertSame('domestic', $domestic['scheme']);
        self::assertSame(1900, $domestic['rate_basis_points']);
        self::assertSame(1900, $domestic['tax_minor']);
        self::assertSame(11900, $domestic['gross_minor']);
        self::assertSame('eu_vat_engine', $domestic['source']);
        self::assertFalse($domestic['live_verified']);

        $oss = $this->calculate($admin, ['destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR']);
        self::assertSame('oss_destination', $oss['scheme']);
        self::assertSame('FR', $oss['rate_country']);
        self::assertSame(2000, $oss['tax_minor']);
        self::assertTrue($oss['oss']['applies']);

        $reverse = $this->calculate($admin, [
            'destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR',
            'customer_type' => 'b2b', 'vat_id' => 'FR40303265045',
        ]);
        self::assertSame('reverse_charge', $reverse['scheme']);
        self::assertTrue($reverse['reverse_charge']);
        self::assertTrue($reverse['vat_id_format_valid']);
        self::assertSame(0, $reverse['tax_minor']);
        self::assertContains('vat_id_format_only_not_vies_verified', $reverse['warnings']);

        $badVat = $this->calculate($admin, [
            'destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR',
            'customer_type' => 'b2b', 'vat_id' => 'FR123',
        ]);
        self::assertFalse($badVat['reverse_charge']);
        self::assertFalse($badVat['vat_id_format_valid']);
        self::assertContains('vat_id_format_invalid', $badVat['warnings']);
        self::assertSame(2000, $badVat['tax_minor']);

        $export = $this->calculate($admin, ['destination_country' => 'US', 'amount_minor' => 10000, 'currency' => 'EUR']);
        self::assertSame('export_outside_eu', $export['scheme']);
        self::assertSame(0, $export['tax_minor']);

        $missingRate = $this->calculate($admin, ['destination_country' => 'IT', 'amount_minor' => 10000, 'currency' => 'EUR']);
        self::assertNull($missingRate['rate_basis_points']);
        self::assertSame(0, $missingRate['tax_minor']);
        self::assertContains('rate_not_configured:IT', $missingRate['warnings']);

        $inclusive = $this->calculate($admin, [
            'destination_country' => 'DE', 'amount_minor' => 11900, 'currency' => 'EUR',
            'prices_include_tax' => true,
        ]);
        self::assertSame(10000, $inclusive['net_minor']);
        self::assertSame(1900, $inclusive['tax_minor']);
        self::assertSame(11900, $inclusive['gross_minor']);

        $public = $this->calculate($admin, ['destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR'], false);
        self::assertSame(2000, $public['tax_minor']);
        self::assertFalse($public['recorded']);
    }

    public function testBelowThresholdOriginAndOssLedgerTracking(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        // OSS not enabled, tiny threshold so the ledger can cross it.
        $this->configureEuVat($admin, false, 15000);

        $below = $this->calculate($admin, ['destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR']);
        self::assertSame('below_threshold_origin', $below['scheme']);
        self::assertSame('DE', $below['rate_country']);
        self::assertSame(1900, $below['tax_minor']);
        self::assertFalse($below['oss']['required']);

        $recorded = $this->calculate($admin, [
            'destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR', 'record_sale' => true,
        ]);
        self::assertTrue($recorded['recorded']);
        self::assertSame(10000, $recorded['oss']['ytd_minor']);
        self::assertSame(5000, $recorded['oss']['remaining_minor']);

        // Next sale crosses the threshold: destination rate + registration warning.
        $crossing = $this->calculate($admin, [
            'destination_country' => 'FR', 'amount_minor' => 10000, 'currency' => 'EUR', 'record_sale' => true,
        ]);
        self::assertSame('oss_destination', $crossing['scheme']);
        self::assertSame(2000, $crossing['tax_minor']);
        self::assertTrue($crossing['oss']['required']);
        self::assertContains('oss_threshold_exceeded_registration_required', $crossing['warnings']);

        $status = $this->data($this->call('GET', '/api/ext/siro/tax-automation/admin/oss', [], $this->headers($admin))['json']);
        self::assertSame(20000, $status['ytd_minor']);
        self::assertSame(15000, $status['threshold_minor']);
        self::assertSame(0, $status['remaining_minor']);
        self::assertTrue($status['exceeded']);
        self::assertSame('EUR', $status['currency']);
        self::assertIsArray($status['by_destination']);
        self::assertSame('FR', $status['by_destination'][0]['destination_country']);
        self::assertSame(2, $status['by_destination'][0]['sales']);
        self::assertArrayHasKey('table', $status);
    }

    public function testProviderFakeTransportAndPublicDisabled(): void
    {
        $this->enableExtension();
        $admin = $this->token();

        // Public calculate while disabled: enabled=false, tax 0, no invention.
        $disabled = $this->calculate($admin, [
            'origin_country' => 'US', 'destination_country' => 'US', 'amount_minor' => 10000,
        ], false);
        self::assertFalse($disabled['enabled']);
        self::assertSame(0, $disabled['tax_minor']);
        self::assertContains('tax_automation_disabled', $disabled['warnings']);

        foreach (['avalara', 'taxjar'] as $provider) {
            $this->call('PUT', '/api/ext/siro/tax-automation/admin/settings', [
                'enabled' => true, 'provider' => $provider, 'origin_country' => 'US',
            ], $this->headers($admin));
            $this->call('POST', '/api/ext/siro/tax-automation/admin/rates', [
                'country' => 'US', 'rate_basis_points' => 800,
            ], $this->headers($admin));
            $result = $this->calculate($admin, ['destination_country' => 'US', 'amount_minor' => 10000, 'currency' => 'USD']);
            self::assertSame($provider, $result['provider']);
            self::assertSame('fake', $result['source']);
            self::assertSame(800, $result['tax_minor']);
            self::assertContains('provider_not_live_verified', $result['warnings']);
            self::assertFalse($result['live_verified']);
        }
    }

    public function testVatIdFormatUnits(): void
    {
        self::assertTrue(EuVatEngine::vatIdFormatValid('DE', 'DE123456789'));
        self::assertTrue(EuVatEngine::vatIdFormatValid('DE', '123456789'));
        self::assertFalse(EuVatEngine::vatIdFormatValid('DE', 'DE12345678'));
        self::assertTrue(EuVatEngine::vatIdFormatValid('GR', 'EL123456789'));
        self::assertTrue(EuVatEngine::vatIdFormatValid('NL', 'NL123456789B01'));
        self::assertFalse(EuVatEngine::vatIdFormatValid('NL', 'NL123456789'));
        self::assertTrue(EuVatEngine::vatIdFormatValid('AT', 'ATU12345678'));
        self::assertFalse(EuVatEngine::vatIdFormatValid('US', 'US123456789'));
        self::assertTrue(EuVatEngine::isEu('FR'));
        self::assertFalse(EuVatEngine::isEu('GB'));
        self::assertSame('••••5678', TaxAutomationService::mask('tax-key-12345678'));

        $this->enableExtension();
        $scope = new CommerceScope('default', 'web', 'en', 'EUR');
        $service = new TaxAutomationService();
        self::assertSame('eu_vat', $service->settings($scope)['provider']);
    }

    public function testMutationRequiresIdempotencyKey(): void
    {
        $this->enableExtension();
        $admin = $this->token();
        $headers = $this->headers($admin);
        unset($headers['Idempotency-Key']);
        $response = $this->call('PUT', '/api/ext/siro/tax-automation/admin/settings', ['enabled' => true], $headers);
        self::assertSame(422, $response['status']);
    }

    public function testPackageAndQitLitePass(): void
    {
        $dir = $this->basePath() . '/app/Extensions/Siro/TaxAutomation';
        $zip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tax-automation-' . bin2hex(random_bytes(4)) . '.zip';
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
        $this->configureEuVat($admin);

        $lifecycle = $this->lifecycle();
        $lifecycle->disable(TaxAutomationExtension::id());
        $this->retiredRouters[] = $this->router;
        $this->router = new Router();
        $app = new \stdClass();
        $app->router = $this->router;
        require $this->basePath() . '/routes/api.php';

        self::assertSame(404, $this->call('GET', '/api/ext/siro/tax-automation/admin/settings', [], $this->headers($admin))['status']);
        self::assertSame(404, $this->call('POST', '/api/ext/siro/tax-automation/public/calculate', [
            'destination_country' => 'FR', 'amount_minor' => 100,
        ], $this->scopeHeaders())['status']);
        self::assertSame(200, $this->call('GET', '/health/live')['status']);

        $lifecycle->uninstall(TaxAutomationExtension::id(), true);
        $tables = $this->tableNamesLike('ext_tax_automation%');
        self::assertSame([], $tables);
        $orders = $this->tableNamesLike('orders');
        self::assertSame(['orders'], $orders);
    }
}
