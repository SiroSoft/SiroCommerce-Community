<?php

declare(strict_types=1);

namespace App\Extensions\Siro\ShippoShipping;

/**
 * Transport contract for siro/shippo-shipping.
 *
 * Shippo is a multi-carrier aggregator: one API token reaches every carrier
 * account connected in the merchant's Shippo dashboard (USPS, UPS, FedEx,
 * DHL Express, ...). Two implementations ship:
 *
 * - FakeShippoTransport: deterministic, offline, `source: fake` in every
 *   payload. Used whenever no API token is configured, so the whole flow is
 *   rig-verifiable without a Shippo account.
 * - HttpShippoTransport: talks to https://api.goshippo.com with the stored
 *   token. It is NOT live-verified — no real Shippo test/live token has been
 *   exercised against it yet; verify against a Shippo test token before
 *   presenting its rates/labels as production truth.
 *
 * Settings rows passed here are the INTERNAL row (decrypted token included);
 * transports must never echo credentials back in a returned payload.
 */
interface ShippoTransport
{
    /**
     * Rate quote across the connected carriers.
     *
     * @param array<string, mixed> $settings internal settings row
     * @param array<string, mixed> $shipment normalized shipment (see ShippoService::normalizeShipment)
     * @return list<array<string, mixed>> rate rows: rate_id, carrier, service,
     *         service_label, amount_minor, currency, eta_days_min,
     *         eta_days_max, zone, billable_weight_g, source, mode
     */
    public function quote(array $settings, array $shipment): array;

    /**
     * Label purchase. $shipment carries a rate_id (from a quote) on its
     * own — carrier/service are then optional hints — or carrier + service
     * (the service resolves those to a rate_id via a fresh quote first).
     * With a rate_id the fake transport resolves carrier/service/amount by
     * matching it in a fresh quote; the HTTP transport buys it directly.
     *
     * @param array<string, mixed> $settings internal settings row
     * @param array<string, mixed> $shipment normalized shipment + rate_id/carrier/service/order_ref
     * @return array<string, mixed> transaction_id, shipment_id, rate_id,
     *         carrier, service, service_label, tracking_number, status,
     *         amount_minor, currency, label_url, label_format, source, mode
     */
    public function purchaseLabel(array $settings, array $shipment): array;

    /**
     * Refund a purchased label (Shippo's label cancellation). Unused labels
     * are refunded by the carrier; Shippo reports PENDING/SUCCESS/ERROR.
     *
     * @param array<string, mixed> $settings internal settings row
     * @param array<string, mixed> $shipmentRow stored shipment row
     * @return array<string, mixed> refund_id, status, source, mode
     */
    public function refund(array $settings, array $shipmentRow): array;

    /**
     * Tracking lookup for one tracking number.
     *
     * @param array<string, mixed> $settings internal settings row
     * @return array<string, mixed> carrier, tracking_number, status
     *         (unknown|pre_transit|transit|delivered|returned|failure),
     *         events (list of {status, description, occurred_at}), source, mode
     */
    public function track(array $settings, string $carrier, string $trackingNumber): array;
}
