<?php

declare(strict_types=1);

namespace App\Extensions\Siro\IntlCarriers;

use App\Contracts\ExtensionInterface;
use App\Contracts\ShippingProviderInterface;
use App\Support\Arr;
use App\Support\CommerceScope;

require_once __DIR__ . '/src/CarrierTransport.php';
require_once __DIR__ . '/src/FakeCarrierTransport.php';
require_once __DIR__ . '/src/IntlCarriersService.php';
require_once __DIR__ . '/src/IntlCarriersController.php';

/**
 * International carriers (DHL / FedEx / UPS / USPS): per-carrier settings
 * with masked credentials, rate quote, tracking lookup and label purchase
 * behind the CarrierTransport contract.
 *
 * Honest scope: the shipped transport is deterministic and offline
 * (`source: fake` in every payload). Nothing here has been live-verified
 * against a carrier API; live rates/labels need real merchant carrier
 * accounts and a live transport implementation per carrier. Core's
 * env-configured single-carrier DHL estimate and the flat-rate extension
 * are untouched — this plugin registers its own `intl-carriers` shipping
 * provider key and its own admin/public API surface.
 */
final class Extension implements ExtensionInterface, ShippingProviderInterface
{
    public const EXTENSION_ID = 'siro/intl-carriers';
    public const VERSION = '1.0.0';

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
            'capabilities' => ['shipping.provider', 'intl-carriers:read', 'intl-carriers:manage'],
            'permissions' => ['intl-carriers:manage'],
            'migrations' => ['migrations/20261206000004_create_ext_intl_carriers.php'],
            'routes' => ['routes.php'],
            'config' => ['carriers' => ['dhl', 'fedex', 'ups', 'usps'], 'transport' => 'fake', 'live_verified' => false],
            'slots' => [
                'admin' => ['label' => 'International carriers', 'section' => 'Commerce'],
                'storefront' => ['cart'],
            ],
            'admin' => [
                'label' => 'International carriers',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Carrier settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'intl-carriers:manage'],
                    ['key' => 'shipments', 'title' => 'Carrier shipments', 'type' => 'table', 'endpoint' => 'admin/shipments', 'permission' => 'intl-carriers:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return ['carriers' => ['dhl', 'fedex', 'ups', 'usps'], 'transport' => 'fake', 'live_verified' => false];
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return ['intl-carriers' => $this];
    }

    public function boot(): void
    {
        // Registration in ExtensionRegistry already exposes the provider.
    }

    public function shutdown(): void
    {
    }

    /**
     * Rates from enabled carriers for the scoped store/channel. Without a
     * scope in $ctx (or with no carrier enabled) this returns no rates
     * instead of fabricating a price.
     *
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function getRates(array $shipment, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            return [];
        }
        try {
            $quote = (new IntlCarriersService())->quote($scope, $shipment, false);
        } catch (\Throwable) {
            return [];
        }
        $rates = $quote['rates'] ?? [];
        if (!is_array($rates)) {
            return [];
        }
        $out = [];
        foreach ($rates as $rate) {
            if (!is_array($rate)) {
                continue;
            }
            /** @var array<string, mixed> $row */
            $row = [];
            foreach ($rate as $key => $value) {
                if (is_string($key)) {
                    $row[$key] = $value;
                }
            }
            $row['id'] = Arr::str($row, 'carrier') . ':' . Arr::str($row, 'service');
            $row['label'] = Arr::str($row, 'service_label');
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Label purchase through the transport contract. Requires a scope in
     * $ctx and carrier + service in $shipment.
     *
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createShipment(array $shipment, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            throw new \RuntimeException('intl-carriers shipment creation requires a store/channel scope');
        }
        return (new IntlCarriersService())->purchaseLabel($scope, $shipment);
    }

    /**
     * @param array<string, mixed> $ctx carrier in $ctx['carrier']
     * @return array<string, mixed>
     */
    public function cancelShipment(string $shipmentId, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            throw new \RuntimeException('intl-carriers cancellation requires a store/channel scope');
        }
        return (new IntlCarriersService())->cancelLabel($scope, [
            'carrier' => Arr::str($ctx, 'carrier'),
            'tracking_number' => $shipmentId,
        ]);
    }

    /**
     * @param array<string, mixed> $ctx carrier in $ctx['carrier']
     * @return array<string, mixed>
     */
    public function track(string $shipmentId, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            throw new \RuntimeException('intl-carriers tracking requires a store/channel scope');
        }
        return (new IntlCarriersService())->track($scope, [
            'carrier' => Arr::str($ctx, 'carrier'),
            'tracking_number' => $shipmentId,
        ]);
    }

    /**
     * Return label = a label purchase with the same contract (fake
     * transport); a live transport would swap origin/destination.
     *
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createReturnLabel(array $shipment, array $ctx): array
    {
        return $this->createShipment($shipment, $ctx);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function normalizeStatus(string $providerStatus, array $ctx = []): array
    {
        $map = [
            'created' => 'created',
            'in_transit' => 'in_transit',
            'out_for_delivery' => 'out_for_delivery',
            'delivered' => 'delivered',
            'exception' => 'exception',
            'cancelled' => 'cancelled',
        ];
        return ['provider_status' => $providerStatus, 'status' => $map[$providerStatus] ?? 'unknown'];
    }

    /** @param array<string, mixed> $ctx */
    private function scopeFromCtx(array $ctx): ?CommerceScope
    {
        $scope = $ctx['scope'] ?? null;
        if ($scope instanceof CommerceScope) {
            return $scope;
        }
        if (!is_array($scope)) {
            return null;
        }
        /** @var array<string, mixed> $scopeRow */
        $scopeRow = [];
        foreach ($scope as $key => $value) {
            if (is_string($key)) {
                $scopeRow[$key] = $value;
            }
        }
        $storeId = Arr::str($scopeRow, 'store_id');
        $channelId = Arr::str($scopeRow, 'channel_id');
        if ($storeId === '' || $channelId === '') {
            return null;
        }
        return new CommerceScope(
            $storeId,
            $channelId,
            Arr::str($scopeRow, 'locale', 'en'),
            Arr::str($scopeRow, 'currency', 'USD'),
        );
    }
}
