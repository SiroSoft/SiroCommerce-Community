<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShippoShipping;

use App\Contracts\ExtensionInterface;
use App\Contracts\ShippingProviderInterface;
use App\Support\Arr;
use App\Support\CommerceScope;

require_once __DIR__ . '/src/SecretBox.php';
require_once __DIR__ . '/src/ShippoTransport.php';
require_once __DIR__ . '/src/FakeShippoTransport.php';
require_once __DIR__ . '/src/HttpShippoTransport.php';
require_once __DIR__ . '/src/ShippoService.php';
require_once __DIR__ . '/src/ShippoController.php';

/**
 * Shippo multi-carrier shipping: one Shippo API token reaches every
 * carrier account connected in the merchant's Shippo dashboard (USPS,
 * UPS, FedEx, DHL Express). Settings with encrypted token, rate quote,
 * label purchase, label refund/cancel, tracking lookup and tracking
 * webhooks behind the ShippoTransport contract.
 *
 * Honest scope: without a token the deterministic fake transport answers
 * (`source: fake`); with a token the HTTP transport talks to
 * api.goshippo.com but has NOT been live-verified against a real Shippo
 * test/live token yet. Core checkout shipping selection is unchanged —
 * this plugin registers its own `shippo` shipping provider key, admin
 * surface, and cart/checkout rate slots.
 */
final class Extension implements ExtensionInterface, ShippingProviderInterface
{
    public const EXTENSION_ID = 'siro/shippo-shipping';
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
            'capabilities' => ['shipping.provider', 'shippo:read', 'shippo:manage'],
            'permissions' => ['shippo:manage'],
            'migrations' => ['migrations/20261208130001_create_ext_shippo_shipping.php'],
            'routes' => ['routes.php'],
            'config' => ['carriers' => ShippoService::CARRIERS, 'transport' => 'fake-or-http', 'live_verified' => false],
            'slots' => [
                'admin' => ['label' => 'Shippo shipping', 'section' => 'Commerce'],
                'storefront' => ['cart', 'checkout'],
            ],
            'admin' => [
                'label' => 'Shippo shipping',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'settings', 'title' => 'Shippo settings', 'type' => 'table', 'endpoint' => 'admin/settings', 'permission' => 'shippo:manage'],
                    ['key' => 'shipments', 'title' => 'Shippo shipments', 'type' => 'table', 'endpoint' => 'admin/shipments', 'permission' => 'shippo:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return ['carriers' => ShippoService::CARRIERS, 'transport' => 'fake-or-http', 'live_verified' => false];
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return ['shippo' => $this];
    }

    public function boot(): void
    {
        // Registration in ExtensionRegistry already exposes the provider.
    }

    public function shutdown(): void
    {
    }

    /**
     * Rates for the scoped store/channel. Without a scope in $ctx (or with
     * Shippo disabled) this returns no rates instead of fabricating a price.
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
            $quote = (new ShippoService())->quote($scope, $shipment, false);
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
     * $ctx and carrier + service (or rate_id) in $shipment.
     *
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createShipment(array $shipment, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            throw new \RuntimeException('shippo shipment creation requires a store/channel scope');
        }
        return (new ShippoService())->purchaseLabel($scope, $shipment);
    }

    /**
     * Shippo label cancellation is a refund of the transaction.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function cancelShipment(string $shipmentId, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            throw new \RuntimeException('shippo cancellation requires a store/channel scope');
        }
        return (new ShippoService())->refundLabel($scope, ['tracking_number' => $shipmentId]);
    }

    /**
     * @param array<string, mixed> $ctx carrier in $ctx['carrier']
     * @return array<string, mixed>
     */
    public function track(string $shipmentId, array $ctx): array
    {
        $scope = $this->scopeFromCtx($ctx);
        if ($scope === null) {
            throw new \RuntimeException('shippo tracking requires a store/channel scope');
        }
        return (new ShippoService())->track($scope, [
            'carrier' => Arr::str($ctx, 'carrier'),
            'tracking_number' => $shipmentId,
        ]);
    }

    /**
     * Return label = a label purchase with the same contract; a live
     * transport would swap origin/destination addresses.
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
        $status = HttpShippoTransport::normalizeTrackingStatus($providerStatus);
        return ['provider_status' => $providerStatus, 'status' => $status];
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
