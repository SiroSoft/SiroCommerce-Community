<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\ExtensionInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\ProviderHealthInterface;
use App\Contracts\ShippingProviderInterface;
use App\Extension\ExtensionRegistry;
use App\Models\Extension;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Contracts\ExtensionHealth;
use App\Modules\Extension\Domain\ExtensionManifest;
use Tests\TestCase;

/**
 * Lane-A round 21: coverage for ExtensionLifecycleService + ExtensionRegistry
 * validation / failure arms. Stub extensions are defined below the test class.
 */
final class ExtensionLifecycleCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ExtensionRegistry::reset();
    }

    protected function tearDown(): void
    {
        ExtensionRegistry::reset();
        parent::tearDown();
    }

    // ---- validate() ----

    public function testValidateRejectsBadIdAndVersion(): void
    {
        $service = new ExtensionLifecycleService([]);
        $errors = $service->validate(new ExtensionManifest('Bad ID!', '1.0.0', [], [], []));
        self::assertContains('Extension id must be a lowercase vendor/name identifier', $errors);
        $errors = $service->validate(new ExtensionManifest('cov/ok', 'not-a-version', [], [], []));
        self::assertContains('Extension version must use major.minor.patch format', $errors);
        $errors = $service->validate(new ExtensionManifest('cov/ok', '1.0.0', [], [], []));
        self::assertSame([], $errors);
    }

    // ---- discover() / manifestFor() ----

    public function testDiscoverRegistersManifestAndFallsBackWithoutManifestMethod(): void
    {
        $service = new ExtensionLifecycleService([]);
        $manifests = $service->discover([CovLifecycleValidExtension::class, CovLifecycleNoManifestExtension::class]);
        self::assertCount(2, $manifests);
        $row = Extension::query()->where('id', 'cov/lifecycle-valid')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('discovered', $row->toArray()['state']);
        // Fallback manifest uses id() + compatibleCore/Commerce, version 1.0.0.
        $row = Extension::query()->where('id', 'cov/lifecycle-nomanifest')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('1.0.0', $row->toArray()['version']);
    }

    public function testDiscoverRejectsNonArrayManifest(): void
    {
        $service = new ExtensionLifecycleService([]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Extension manifest must be an array');
        $service->discover([CovLifecycleNonArrayManifestExtension::class]);
    }

    // ---- enable() / disable() / uninstall() failure arms ----

    public function testEnableFailsWhenBootThrowsAndMarksFailed(): void
    {
        $service = new ExtensionLifecycleService([CovLifecycleBootBoomExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-bootboom', '1.0.0', [], [], []));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Extension enable failed: boom in boot');
        try {
            $service->enable('cov/lifecycle-bootboom');
        } finally {
            $row = Extension::query()->where('id', 'cov/lifecycle-bootboom')->first();
            self::assertInstanceOf(Extension::class, $row);
            self::assertSame('failed', $row->toArray()['state']);
            self::assertStringContainsString('boom in boot', (string) ($row->toArray()['last_error'] ?? ''));
        }
    }

    public function testEnableSucceedsForHealthyExtension(): void
    {
        $service = new ExtensionLifecycleService([CovLifecycleValidExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-valid', '1.0.0', [], [], []));
        $service->enable('cov/lifecycle-valid');
        $row = Extension::query()->where('id', 'cov/lifecycle-valid')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('enabled', $row->toArray()['state']);
    }

    public function testDisableSurvivesThrowingShutdown(): void
    {
        ExtensionRegistry::register(new CovLifecycleShutdownBoomExtension());
        $service = new ExtensionLifecycleService([CovLifecycleShutdownBoomExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-shutdownboom', '1.0.0', [], [], []));
        $service->enable('cov/lifecycle-shutdownboom');
        $service->disable('cov/lifecycle-shutdownboom');
        $row = Extension::query()->where('id', 'cov/lifecycle-shutdownboom')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('disabled', $row->toArray()['state']);
        self::assertNull(ExtensionRegistry::extension('cov/lifecycle-shutdownboom'));
    }

    public function testUninstallSurvivesThrowingShutdown(): void
    {
        ExtensionRegistry::register(new CovLifecycleShutdownBoomExtension());
        $service = new ExtensionLifecycleService([CovLifecycleShutdownBoomExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-shutdownboom', '1.0.0', [], [], []));
        $service->enable('cov/lifecycle-shutdownboom');
        $service->uninstall('cov/lifecycle-shutdownboom', false);
        $row = Extension::query()->where('id', 'cov/lifecycle-shutdownboom')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('disabled', $row->toArray()['state']);
    }

    // ---- health() arms ----

    public function testHealthReportsUnavailableWithoutImplementation(): void
    {
        $service = new ExtensionLifecycleService([]);
        Extension::create([
            'id' => 'cov/lifecycle-ghost',
            'version' => '1.0.0',
            'state' => 'discovered',
            'manifest_json' => (string) json_encode([
                'id' => 'cov/lifecycle-ghost', 'version' => '1.0.0',
                'requires' => [], 'capabilities' => [], 'permissions' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        $result = $service->health('cov/lifecycle-ghost');
        self::assertFalse($result['ok']);
        self::assertSame('Extension implementation is unavailable', $result['message']);
    }

    public function testHealthReturnsExtensionHealthResult(): void
    {
        $service = new ExtensionLifecycleService([CovLifecycleSickExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-sick', '1.0.0', [], [], []));
        $result = $service->health('cov/lifecycle-sick');
        self::assertFalse($result['ok']);
        self::assertSame('sick on purpose', $result['message']);
        $row = Extension::query()->where('id', 'cov/lifecycle-sick')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('failed', $row->toArray()['state']);
    }

    public function testHealthCatchesThrowingHealthCheck(): void
    {
        $service = new ExtensionLifecycleService([CovLifecycleHealthBoomExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-healthboom', '1.0.0', [], [], []));
        $result = $service->health('cov/lifecycle-healthboom');
        self::assertFalse($result['ok']);
        self::assertSame('Extension health check failed', $result['message']);
        $row = Extension::query()->where('id', 'cov/lifecycle-healthboom')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('failed', $row->toArray()['state']);
    }

    public function testHealthOkForPlainExtension(): void
    {
        $service = new ExtensionLifecycleService([CovLifecycleValidExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-valid', '1.0.0', [], [], []));
        $result = $service->health('cov/lifecycle-valid');
        self::assertTrue($result['ok']);
    }

    // ---- syncBundledManifest() state fallback ----

    public function testSyncBundledManifestFallsBackToInstalledState(): void
    {
        $service = new ExtensionLifecycleService([]);
        Extension::create([
            'id' => 'cov/lifecycle-sync',
            'version' => '0.9.0',
            'state' => '',
            'manifest_json' => '{}',
        ]);
        $state = $service->syncBundledManifest(new ExtensionManifest('cov/lifecycle-sync', '1.0.0', [], [], []));
        self::assertSame('installed', $state);
        $row = Extension::query()->where('id', 'cov/lifecycle-sync')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('1.0.0', $row->toArray()['version']);
    }

    // ---- enabledDependents() corrupt-manifest arms ----

    public function testDisableSkipsCorruptAndInvalidDependentManifests(): void
    {
        $service = new ExtensionLifecycleService([CovLifecycleValidExtension::class]);
        $service->install(new ExtensionManifest('cov/lifecycle-valid', '1.0.0', [], [], []));
        $service->enable('cov/lifecycle-valid');
        // Enabled row with unparseable manifest JSON.
        Extension::create([
            'id' => 'cov/lifecycle-corrupt',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{bad json',
        ]);
        // Enabled row with valid JSON that is not a valid manifest.
        Extension::create([
            'id' => 'cov/lifecycle-badmanifest',
            'version' => '1.0.0',
            'state' => 'enabled',
            'manifest_json' => '{"id": "x"}',
        ]);
        // Neither corrupt row blocks disabling the healthy extension.
        $service->disable('cov/lifecycle-valid');
        $row = Extension::query()->where('id', 'cov/lifecycle-valid')->first();
        self::assertInstanceOf(Extension::class, $row);
        self::assertSame('disabled', $row->toArray()['state']);
    }

    // ---- payload() invalid stored manifest ----

    public function testEnableFailsOnNonArrayStoredManifest(): void
    {
        $service = new ExtensionLifecycleService([]);
        Extension::create([
            'id' => 'cov/lifecycle-strmanifest',
            'version' => '1.0.0',
            'state' => 'discovered',
            'manifest_json' => '"just-a-string"',
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stored extension manifest is invalid');
        $service->enable('cov/lifecycle-strmanifest');
    }

    // ---- ExtensionRegistry arms ----

    public function testRegistryRejectsCoreAndCommerceMismatch(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires core ^99.0');
        ExtensionRegistry::register(new CovRegistryCoreMismatchExtension());
    }

    public function testRegistryRejectsCommerceMismatch(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires commerce ^99.0');
        ExtensionRegistry::register(new CovRegistryCommerceMismatchExtension());
    }

    public function testRegistryRejectsDuplicatePaymentAndShippingProviders(): void
    {
        ExtensionRegistry::register(new CovRegistryGatewayExtension());
        // Duplicate payment gateway id.
        try {
            ExtensionRegistry::register(new CovRegistryGatewayDupExtension());
            self::fail('expected duplicate payment gateway to throw');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Payment gateway already registered: cov-gw', $e->getMessage());
        }
        // Duplicate shipping provider id.
        ExtensionRegistry::register(new CovRegistryShipExtension());
        try {
            ExtensionRegistry::register(new CovRegistryShipDupExtension());
            self::fail('expected duplicate shipping provider to throw');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Shipping provider already registered: cov-ship', $e->getMessage());
        }
    }

    public function testRegistryPaymentsAndProviders(): void
    {
        ExtensionRegistry::register(new CovRegistryGatewayExtension());
        $payments = ExtensionRegistry::payments();
        self::assertArrayHasKey('cov-gw', $payments);
        self::assertInstanceOf(CovRegistryGateway::class, $payments['cov-gw']);
        self::assertSame($payments, ExtensionRegistry::providers('payment.provider'));
        self::assertSame([], ExtensionRegistry::providers('nope'));
        $health = ExtensionRegistry::providerHealth('payment.provider');
        self::assertArrayHasKey('cov-gw', $health);
        self::assertTrue($health['cov-gw']['ok']);
        self::assertSame('healthy gateway', $health['cov-gw']['message']);
    }

    public function testRegistryUnregisterRemovesProviders(): void
    {
        ExtensionRegistry::register(new CovRegistryGatewayExtension());
        ExtensionRegistry::register(new CovRegistryShipExtension());
        ExtensionRegistry::unregister('cov/registry-gw');
        self::assertSame([], ExtensionRegistry::payments());
        self::assertArrayHasKey('cov-ship', ExtensionRegistry::shippings());
        ExtensionRegistry::unregister('cov/registry-ship');
        self::assertSame([], ExtensionRegistry::shippings());
        // Unregistering an unknown id is a no-op.
        ExtensionRegistry::unregister('cov/registry-ghost');
    }

    public function testRegistryBootFromConfigSkipsAlreadyRegistered(): void
    {
        ExtensionRegistry::bootFromConfig([CovLifecycleValidExtension::class, CovLifecycleValidExtension::class]);
        self::assertContains('cov/lifecycle-valid', ExtensionRegistry::ids());
    }

    public function testRegistrySwallowsThrowingManifest(): void
    {
        // manifest() throws; registration still succeeds (permissions skipped).
        ExtensionRegistry::register(new CovLifecycleBadManifestExtension());
        self::assertContains('cov/lifecycle-badmanifest', ExtensionRegistry::ids());
        self::assertFalse(ExtensionRegistry::grants('owner', 'cov/perm'));
        self::assertFalse(ExtensionRegistry::grants('staff', 'cov/perm'));
    }

    public function testRegistryGrantsManifestPermissionsToOwnerAndAdmin(): void
    {
        ExtensionRegistry::register(new CovLifecycleValidExtension());
        self::assertTrue(ExtensionRegistry::grants('owner', 'cov/test-perm'));
        self::assertTrue(ExtensionRegistry::grants('admin', 'cov/test-perm'));
        self::assertFalse(ExtensionRegistry::grants('staff', 'cov/test-perm'));
    }
}

// ---- stub extensions (test-only) ----

abstract class CovLifecycleBaseExtension implements ExtensionInterface
{
    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    public function config(): array
    {
        return [];
    }

    public function boot(): void
    {
    }

    public function shutdown(): void
    {
    }

    public function paymentGateways(): array
    {
        return [];
    }

    public function shippingProviders(): array
    {
        return [];
    }
}

final class CovLifecycleValidExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/lifecycle-valid';
    }

    public function manifest(): array
    {
        return [
            'id' => 'cov/lifecycle-valid',
            'version' => '1.0.0',
            'requires' => ['core' => '^1.0', 'commerce' => '^0.3'],
            'capabilities' => [],
            'permissions' => ['cov/test-perm'],
        ];
    }
}

final class CovLifecycleNoManifestExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/lifecycle-nomanifest';
    }
}

final class CovLifecycleBadManifestExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/lifecycle-badmanifest';
    }

    public function manifest(): array
    {
        throw new \RuntimeException('manifest exploded');
    }
}

final class CovLifecycleNonArrayManifestExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/lifecycle-nonarraymanifest';
    }

    /** @return mixed */
    public function manifest(): mixed
    {
        return 'not-an-array';
    }
}

final class CovLifecycleBootBoomExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/lifecycle-bootboom';
    }

    public function boot(): void
    {
        throw new \RuntimeException('boom in boot');
    }
}

final class CovLifecycleShutdownBoomExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/lifecycle-shutdownboom';
    }

    public function shutdown(): void
    {
        throw new \RuntimeException('boom in shutdown');
    }
}

final class CovLifecycleSickExtension extends CovLifecycleBaseExtension implements ExtensionHealth
{
    public static function id(): string
    {
        return 'cov/lifecycle-sick';
    }

    public function health(): array
    {
        return ['ok' => false, 'message' => 'sick on purpose', 'details' => []];
    }
}

final class CovLifecycleHealthBoomExtension extends CovLifecycleBaseExtension implements ExtensionHealth
{
    public static function id(): string
    {
        return 'cov/lifecycle-healthboom';
    }

    public function health(): array
    {
        throw new \RuntimeException('boom in health');
    }
}

final class CovRegistryCoreMismatchExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/registry-coremismatch';
    }

    public static function compatibleCore(): string
    {
        return '^99.0';
    }
}

final class CovRegistryCommerceMismatchExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/registry-commercemismatch';
    }

    public static function compatibleCommerce(): string
    {
        return '^99.0';
    }
}

final class CovRegistryGateway implements PaymentGatewayInterface, ProviderHealthInterface
{
    public function authorize(array $order, array $ctx): array
    {
        return ['ok' => true];
    }

    public function capture(string $paymentId, array $ctx): array
    {
        return ['ok' => true];
    }

    public function refund(string $paymentId, int $amountMinor, array $ctx): array
    {
        return ['ok' => true];
    }

    public function cancel(string $paymentId, array $ctx): array
    {
        return ['ok' => true];
    }

    public function verifyWebhook(string $rawBody, array $headers): bool
    {
        return true;
    }

    public function health(): array
    {
        return ['ok' => true, 'message' => 'healthy gateway', 'details' => []];
    }
}

final class CovRegistryGatewayExtension extends CovLifecycleBaseExtension
{
    private CovRegistryGateway $gateway;

    public function __construct()
    {
        $this->gateway = new CovRegistryGateway();
    }

    public static function id(): string
    {
        return 'cov/registry-gw';
    }

    public function paymentGateways(): array
    {
        // Unregister removes a provider only when the extension returns the
        // SAME instance it registered, so hold one instance.
        return ['cov-gw' => $this->gateway];
    }
}

final class CovRegistryGatewayDupExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/registry-gw-dup';
    }

    public function paymentGateways(): array
    {
        return ['cov-gw' => new CovRegistryGateway()];
    }
}

final class CovRegistryShipProvider implements ShippingProviderInterface
{
    public function getRates(array $shipment, array $ctx): array
    {
        return [];
    }

    public function createShipment(array $shipment, array $ctx): array
    {
        return [];
    }

    public function createReturnLabel(array $shipment, array $ctx): array
    {
        return [];
    }

    public function normalizeStatus(string $providerStatus, array $ctx = []): array
    {
        return [];
    }

    public function cancelShipment(string $shipmentId, array $ctx): array
    {
        return [];
    }

    public function track(string $shipmentId, array $ctx): array
    {
        return [];
    }
}

final class CovRegistryShipExtension extends CovLifecycleBaseExtension
{
    private CovRegistryShipProvider $provider;

    public function __construct()
    {
        $this->provider = new CovRegistryShipProvider();
    }

    public static function id(): string
    {
        return 'cov/registry-ship';
    }

    public function shippingProviders(): array
    {
        return ['cov-ship' => $this->provider];
    }
}

final class CovRegistryShipDupExtension extends CovLifecycleBaseExtension
{
    public static function id(): string
    {
        return 'cov/registry-ship-dup';
    }

    public function shippingProviders(): array
    {
        return ['cov-ship' => new CovRegistryShipProvider()];
    }
}
