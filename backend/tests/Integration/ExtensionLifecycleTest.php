<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Extensions\Siro\FlatRateShipping\Extension as FlatRateShipping;
use App\Models\Extension;
use App\Modules\Extension\Application\ExtensionLifecycleService;
use App\Modules\Extension\Domain\ExtensionManifest;
use Tests\TestCase;

final class ExtensionLifecycleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \App\Extension\ExtensionRegistry::reset();
    }

    public function testDiscoveryAndLifecycleStateArePersisted(): void
    {
        $service = new ExtensionLifecycleService([FlatRateShipping::class]);
        $service->discover();
        self::assertSame('discovered', Extension::find('siro/flat-rate-shipping')?->state);

        $service->enable('siro/flat-rate-shipping');
        self::assertSame('enabled', Extension::find('siro/flat-rate-shipping')?->state);
        self::assertNotNull(\App\Extension\ExtensionRegistry::extension('siro/flat-rate-shipping'));

        $service->disable('siro/flat-rate-shipping');
        self::assertSame('disabled', Extension::find('siro/flat-rate-shipping')?->state);
        self::assertNull(\App\Extension\ExtensionRegistry::extension('siro/flat-rate-shipping'));
    }

    public function testValidationRejectsIncompatibleManifest(): void
    {
        $service = new ExtensionLifecycleService();
        $manifest = new ExtensionManifest('vendor/test', '1.0.0', ['commerce' => '^9.0'], [], []);
        self::assertNotEmpty($service->validate($manifest));
        $this->expectException(\InvalidArgumentException::class);
        $service->install($manifest);
    }

    public function testHealthReportsAvailableExtension(): void
    {
        $service = new ExtensionLifecycleService([FlatRateShipping::class]);
        $service->discover();
        self::assertTrue($service->health('siro/flat-rate-shipping')['ok']);
    }

    public function testExistingRegisteredExtensionIsPreservedOnEnable(): void
    {
        \App\Extension\ExtensionRegistry::register(new FlatRateShipping());
        $service = new ExtensionLifecycleService([FlatRateShipping::class]);
        $service->discover();
        $service->enable('siro/flat-rate-shipping');
        self::assertSame(['siro/flat-rate-shipping'], \App\Extension\ExtensionRegistry::ids());
    }

    public function testManifestMetadataIsPersistedAndRestored(): void
    {
        $service = new ExtensionLifecycleService([FlatRateShipping::class]);
        $service->discover();
        $data = json_decode((string) Extension::find('siro/flat-rate-shipping')?->manifest_json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['shipping.provider'], $data['capabilities']);
        self::assertSame(['flat-rate:manage'], $data['permissions']);
        self::assertSame(['migrations/20261130000001_create_ext_flat_rate_settings.php'], $data['migrations']);
        self::assertSame(['routes.php'], $data['routes']);
    }

    public function testManifestRejectsUnsupportedRuntimeAndUnsafeMetadata(): void
    {
        $service = new ExtensionLifecycleService();
        $manifest = new ExtensionManifest('vendor/test', '1.0.0', ['php' => '*'], ['bad capability'], [], ['../secret'], ['/admin']);
        $errors = $service->validate($manifest);
        self::assertCount(4, $errors);
    }
}
