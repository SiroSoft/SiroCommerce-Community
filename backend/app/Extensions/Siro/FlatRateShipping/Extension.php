<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FlatRateShipping;

use App\Contracts\ExtensionInterface;
use App\Contracts\ShippingProviderInterface;
use App\Support\Arr;
use App\Support\CommerceScope;

require_once __DIR__ . '/src/FlatRateSettingsService.php';
require_once __DIR__ . '/src/FlatRateSettingsController.php';

/**
 * Flat-rate shipping with a free-shipping threshold.
 *
 * Honest scope: this extension quotes ONE flat fee (and 0 at/above the
 * configured threshold). It has NO carrier integration — there is no label,
 * no shipment and no live tracking. The four carrier lifecycle methods
 * (createShipment / cancelShipment / track / createReturnLabel) throw a
 * "not supported" RuntimeException instead of returning fabricated
 * tracking states, so no caller can mistake them for a real carrier.
 *
 * Package code lives under src/ (namespace
 * App\Extensions\Siro\FlatRateShipping) per EXTENSION_ECOSYSTEM_SPEC; no
 * core files are required or edited. The provider is exposed to core only
 * through ExtensionRegistry::shippings()['flat'] (see
 * ShippingEstimateService, SHIPPING_PROVIDER=flat).
 */
final class Extension implements ExtensionInterface, ShippingProviderInterface
{
    public const EXTENSION_ID = 'siro/flat-rate-shipping';
    public const VERSION = '1.0.0';

    public const DEFAULT_FLAT_MINOR = 30000;
    public const DEFAULT_FREE_OVER_MINOR = 500000;

    public static function id(): string
    {
        return self::EXTENSION_ID;
    }

    public static function compatibleCore(): string
    {
        return '^1.0';
    }

    public static function compatibleCommerce(): string
    {
        return '^0.3';
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return [
            'id' => self::id(),
            'version' => self::VERSION,
            'requires' => ['core' => self::compatibleCore(), 'commerce' => self::compatibleCommerce()],
            'capabilities' => ['shipping.provider'],
            'permissions' => ['flat-rate:manage'],
            'migrations' => ['migrations/20261130000001_create_ext_flat_rate_settings.php'],
            'routes' => ['routes.php'],
            'config' => self::configDefaults(),
            'admin' => [
                'label' => 'Flat rate shipping',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Flat rate settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'flat-rate:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, int> */
    public static function configDefaults(): array
    {
        return ['flat_minor' => self::DEFAULT_FLAT_MINOR, 'free_over_minor' => self::DEFAULT_FREE_OVER_MINOR];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return self::configDefaults();
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return ['flat' => $this];
    }

    public function boot(): void
    {
        // Registration in ExtensionRegistry already exposes the 'flat'
        // provider; nothing else to register at boot.
    }

    public function shutdown(): void
    {
    }

    /**
     * One flat fee, or 0 at/above the free-shipping threshold.
     * free_over_minor = 0 means "never free".
     *
     * Rate resolution, in order: explicit $ctx overrides
     * (flat_minor / free_over_minor) -> scoped admin settings (when $ctx
     * carries 'scope' metadata) -> shipped manifest config defaults
     * (flat_minor 30000 / free_over_minor 500000, see configDefaults()).
     * Settings lookup is fail-soft: a missing table or row falls back to
     * the defaults instead of breaking the quote.
     *
     * Each returned row also carries the free_over_minor that produced it,
     * so callers (ShippingEstimateService) can report the threshold
     * truthfully instead of guessing it.
     *
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function getRates(array $shipment, array $ctx): array
    {
        $subtotal = max(0, Arr::int($shipment, 'subtotal_minor'));
        $flat = $this->ctxInt($ctx, 'flat_minor');
        $freeOver = $this->ctxInt($ctx, 'free_over_minor');
        if ($flat === null || $freeOver === null) {
            $settings = $this->scopedSettings($ctx);
            $flat ??= $settings['flat_minor'] ?? self::DEFAULT_FLAT_MINOR;
            $freeOver ??= $settings['free_over_minor'] ?? self::DEFAULT_FREE_OVER_MINOR;
        }
        if ($freeOver > 0 && $subtotal >= $freeOver) {
            return [['id' => 'flat-free', 'label' => 'Free shipping', 'amount_minor' => 0, 'free_over_minor' => $freeOver]];
        }
        return [['id' => 'flat-std', 'label' => 'Flat rate', 'amount_minor' => $flat, 'free_over_minor' => $freeOver]];
    }

    /**
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createShipment(array $shipment, array $ctx): array
    {
        throw new \RuntimeException('Flat-rate shipping has no carrier: shipment creation is not supported');
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function cancelShipment(string $shipmentId, array $ctx): array
    {
        throw new \RuntimeException('Flat-rate shipping has no carrier: shipment cancellation is not supported');
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function track(string $shipmentId, array $ctx): array
    {
        throw new \RuntimeException('Flat-rate shipping has no carrier: live tracking is not supported');
    }

    /**
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createReturnLabel(array $shipment, array $ctx): array
    {
        throw new \RuntimeException('Flat-rate shipping has no carrier: return labels are not supported');
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function normalizeStatus(string $providerStatus, array $ctx = []): array
    {
        return ['provider_status' => $providerStatus, 'status' => $providerStatus === 'delivered' ? 'delivered' : 'unknown'];
    }

    /** @param array<string, mixed> $ctx */
    private function ctxInt(array $ctx, string $key): ?int
    {
        if (!array_key_exists($key, $ctx)) {
            return null;
        }
        $value = $ctx[$key];
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array{flat_minor: int, free_over_minor: int}|null
     */
    private function scopedSettings(array $ctx): ?array
    {
        /** @var array<string, mixed>|null $scope */
        $scope = $ctx['scope'] ?? null;
        if (!is_array($scope)) {
            return null;
        }
        $storeId = Arr::str($scope, 'store_id');
        $channelId = Arr::str($scope, 'channel_id');
        if ($storeId === '' || $channelId === '') {
            return null;
        }
        try {
            $settings = (new FlatRateSettingsService())->settings(new CommerceScope(
                $storeId,
                $channelId,
                Arr::str($scope, 'locale', 'en'),
                Arr::str($scope, 'currency', 'VND'),
            ));
        } catch (\Throwable) {
            return null;
        }
        $flat = $settings['flat_minor'] ?? null;
        $freeOver = $settings['free_over_minor'] ?? null;
        if (!is_int($flat) || !is_int($freeOver)) {
            return null;
        }
        return ['flat_minor' => $flat, 'free_over_minor' => $freeOver];
    }
}
