<?php

declare(strict_types=1);

namespace App\Extensions\Siro\TableRateShipping;

use App\Contracts\ExtensionInterface;
use App\Contracts\ShippingProviderInterface;
use App\Support\Arr;
use App\Support\CommerceScope;

require_once __DIR__ . '/src/TableRateService.php';
require_once __DIR__ . '/src/TableRateController.php';

/**
 * Table-rate shipping: merchant price tables by zone x condition tier.
 *
 * Honest scope: this extension PRICES shipping from the merchant's own
 * table. It has NO carrier integration — no labels, no shipments, no
 * live tracking; the carrier lifecycle methods throw "not supported"
 * instead of fabricating tracking states.
 *
 * The provider is exposed to core as ExtensionRegistry::shippings()['table']
 * and is selected with SHIPPING_PROVIDER=table (see ConfiguredRateProvider
 * for the checkout quote and ShippingEstimateService for the PDP estimate,
 * mirroring the flat-rate wiring). Amounts are always recomputed from the
 * rate rows at quote time; a shopper's stored selection only picks WHICH
 * applicable rate is charged first.
 */
final class Extension implements ExtensionInterface, ShippingProviderInterface
{
    public const EXTENSION_ID = 'siro/table-rate-shipping';
    public const VERSION = '1.0.0';
    public const PROVIDER_KEY = 'table';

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
            'capabilities' => ['shipping.provider', 'table-rate:read', 'table-rate:manage'],
            'permissions' => ['table-rate:manage'],
            'migrations' => ['migrations/20261207020001_create_ext_table_rate_shipping.php'],
            'routes' => ['routes.php'],
            'config' => [],
            'admin' => [
                'label' => 'Table rate shipping',
                'section' => 'Commerce',
                'panels' => [
                    ['key' => 'status', 'title' => 'Table rate status', 'type' => 'table', 'endpoint' => 'admin/status', 'permission' => 'table-rate:manage'],
                    ['key' => 'zones', 'title' => 'Shipping zones', 'type' => 'table', 'endpoint' => 'admin/zones', 'permission' => 'table-rate:manage'],
                    ['key' => 'rates', 'title' => 'Shipping rates', 'type' => 'table', 'endpoint' => 'admin/rates', 'permission' => 'table-rate:manage'],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\PaymentGatewayInterface> */
    public function paymentGateways(): array
    {
        return [];
    }

    /** @return array<string, \App\Contracts\ShippingProviderInterface> */
    public function shippingProviders(): array
    {
        return [self::PROVIDER_KEY => $this];
    }

    public function boot(): void
    {
        // Registration in ExtensionRegistry already exposes the 'table'
        // provider; nothing else to register at boot.
    }

    public function shutdown(): void
    {
    }

    /**
     * Applicable table rates for one shipment, selected rate first.
     *
     * $shipment: subtotal_minor, weight_g, item_count (or qty),
     * destination {country, region}. $ctx: scope metadata (store /
     * channel / locale / currency / cart_id), currency, and optionally
     * selected_rate_id. Without scope metadata there is no table to
     * price from, so no rates are returned and the caller fails loud
     * instead of charging a guessed amount.
     *
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<int, array<string, mixed>>
     */
    public function getRates(array $shipment, array $ctx): array
    {
        $scopeRow = $this->stringRow(is_array($ctx['scope'] ?? null) ? $ctx['scope'] : []);
        $storeId = Arr::str($scopeRow, 'store_id');
        $channelId = Arr::str($scopeRow, 'channel_id');
        if ($storeId === '' || $channelId === '') {
            return [];
        }
        $currency = strtoupper(Arr::str($ctx, 'currency', Arr::str($scopeRow, 'currency', 'VND')));
        if ($currency === '') {
            $currency = 'VND';
        }
        $scope = new CommerceScope(
            $storeId,
            $channelId,
            Arr::str($scopeRow, 'locale', 'en'),
            $currency,
        );
        $destination = $this->stringRow(is_array($shipment['destination'] ?? null) ? $shipment['destination'] : []);
        $service = new TableRateService();
        $selectedRateId = trim(Arr::str($ctx, 'selected_rate_id'));
        $cartId = Arr::str($scopeRow, 'cart_id');
        if ($selectedRateId === '' && $cartId !== '') {
            $selection = $service->selectionForCart($cartId);
            if ($selection !== null) {
                $selectedRateId = Arr::str($selection, 'rate_id');
                // The shopper picked against a destination; when the
                // quote itself carries none (early cart quote), price
                // against the picked destination so the displayed rate
                // is the one they chose.
                if (Arr::str($destination, 'country') === '' && Arr::str($selection, 'country') !== '') {
                    $destination = [
                        'country' => Arr::str($selection, 'country'),
                        'region' => Arr::str($selection, 'region'),
                    ];
                }
            }
        }
        $itemCount = Arr::int($shipment, 'item_count', Arr::int($shipment, 'qty'));
        return $service->quote(
            $scope,
            $currency,
            Arr::str($destination, 'country'),
            Arr::str($destination, 'region'),
            max(0, Arr::int($shipment, 'subtotal_minor')),
            max(0, Arr::int($shipment, 'weight_g')),
            max(0, $itemCount),
            $selectedRateId,
        );
    }

    /**
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createShipment(array $shipment, array $ctx): array
    {
        throw new \RuntimeException('Table-rate shipping has no carrier: shipment creation is not supported');
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function cancelShipment(string $shipmentId, array $ctx): array
    {
        throw new \RuntimeException('Table-rate shipping has no carrier: shipment cancellation is not supported');
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function track(string $shipmentId, array $ctx): array
    {
        throw new \RuntimeException('Table-rate shipping has no carrier: live tracking is not supported');
    }

    /**
     * @param array<string, mixed> $shipment
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function createReturnLabel(array $shipment, array $ctx): array
    {
        throw new \RuntimeException('Table-rate shipping has no carrier: return labels are not supported');
    }

    /**
     * @param array<mixed> $row
     * @return array<string, mixed>
     */
    private function stringRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function normalizeStatus(string $providerStatus, array $ctx = []): array
    {
        return ['provider_status' => $providerStatus, 'status' => $providerStatus === 'delivered' ? 'delivered' : 'unknown'];
    }
}
