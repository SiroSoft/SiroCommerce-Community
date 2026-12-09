<?php

declare(strict_types=1);

namespace App\Extensions\Siro\IntlCarriers;

/**
 * Carrier transport contract for siro/intl-carriers.
 *
 * One implementation talks to one carrier API family (DHL / FedEx / UPS /
 * USPS). The shipped implementation is FakeCarrierTransport: deterministic,
 * offline, and clearly labelled `source: fake` in every payload. A live
 * implementation must be added per carrier with real merchant credentials
 * and verified against that carrier's sandbox before it may replace the
 * fake — nothing in this package has been live-verified against a carrier.
 *
 * Settings rows passed here are the INTERNAL row (credentials included);
 * transports must never echo credentials back in a returned payload.
 */
interface CarrierTransport
{
    /**
     * Rate quote for one carrier.
     *
     * @param array<string, mixed> $settings internal settings row for the carrier
     * @param array<string, mixed> $shipment normalized shipment (see IntlCarriersService::normalizeShipment)
     * @return list<array<string, mixed>> rate rows: carrier, service, service_label,
     *         amount_minor, currency, eta_days_min, eta_days_max, zone,
     *         billable_weight_g, source, mode
     */
    public function quote(string $carrier, array $settings, array $shipment): array;

    /**
     * Tracking lookup for one tracking number.
     *
     * @param array<string, mixed> $settings internal settings row for the carrier
     * @return array<string, mixed> carrier, tracking_number, status
     *         (created|in_transit|out_for_delivery|delivered|exception),
     *         events (list of {status, description, occurred_at}), source, mode
     */
    public function track(string $carrier, array $settings, string $trackingNumber): array;

    /**
     * Label purchase for one shipment.
     *
     * @param array<string, mixed> $settings internal settings row for the carrier
     * @param array<string, mixed> $shipment normalized shipment + service + order_ref
     * @return array<string, mixed> carrier, service, tracking_number, status,
     *         amount_minor, currency, label_format, label_ref, source, mode
     */
    public function purchaseLabel(string $carrier, array $settings, array $shipment): array;

    /**
     * Cancel a purchased label / shipment.
     *
     * @param array<string, mixed> $settings internal settings row for the carrier
     * @return array<string, mixed> carrier, tracking_number, status, source, mode
     */
    public function cancel(string $carrier, array $settings, string $trackingNumber): array;
}
