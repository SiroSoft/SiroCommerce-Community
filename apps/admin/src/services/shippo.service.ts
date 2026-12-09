import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/shippo-shipping";

export const SHIPPO_CARRIERS = ["usps", "ups", "fedex", "dhl_express"] as const;
export type ShippoCarrier = (typeof SHIPPO_CARRIERS)[number];

export const SHIPPO_LABEL_FILE_TYPES = ["PDF", "PDF_4X6", "PNG", "ZPLII"] as const;

export type ShippoSettings = {
  enabled: boolean;
  mode: "test" | "live";
  api_token_masked: string;
  api_token_set: boolean;
  webhook_secret_masked: string;
  webhook_secret_set: boolean;
  origin_name: string;
  origin_street1: string;
  origin_city: string;
  origin_state: string;
  origin_postal_code: string;
  origin_country: string;
  origin_phone: string;
  origin_email: string;
  carriers: string[];
  label_file_type: string;
  live_verified: boolean;
  transport: string;
  available_carriers: { code: string; label: string; selected: boolean }[];
  webhook_path: string;
};

export type ShippoSettingsInput = {
  enabled: boolean;
  mode: "test" | "live";
  api_token?: string;
  webhook_secret?: string;
  clear_credentials?: boolean;
  origin_name: string;
  origin_street1: string;
  origin_city: string;
  origin_state: string;
  origin_postal_code: string;
  origin_country: string;
  origin_phone: string;
  origin_email: string;
  carriers: string[];
  label_file_type: string;
};

export type ShippoRate = {
  rate_id: string;
  carrier: string;
  service: string;
  service_label: string;
  amount_minor: number;
  currency: string;
  eta_days_min: number;
  eta_days_max: number;
  zone: string;
  source: string;
  mode: string;
  shippo_enabled: boolean;
};

export type ShippoQuote = {
  rates: ShippoRate[];
  shippo_enabled: boolean;
  source: string;
  mode?: string;
  live_verified: boolean;
};

export type ShippoShipment = {
  id: string;
  order_ref: string;
  carrier: string;
  carrier_label: string;
  service: string;
  service_label: string;
  tracking_number: string;
  tracking_status: string;
  label_url: string;
  destination_country: string;
  status: string;
  refund_status: string;
  amount_minor: number;
  currency: string;
  source: string;
  mode: string;
  created_at: string | null;
};

export type ShippoTracking = {
  carrier: string;
  tracking_number: string;
  status: string;
  events: { status: string; description: string; occurred_at: string | null }[];
  source: string;
  mode: string;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for siro/shippo-shipping. Mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware). The API token is
 * only ever sent on save; reads return it masked. All validation
 * (mode/token guard, pricing) is backend-side.
 */
export const shippoService = {
  async settings(): Promise<ShippoSettings> {
    return data(await api.get<{ data: ShippoSettings }>(`${BASE}/admin/settings`));
  },

  async saveSettings(input: ShippoSettingsInput): Promise<ShippoSettings> {
    return data(await api.put<{ data: ShippoSettings }>(`${BASE}/admin/settings`, input, withKey()));
  },

  async testQuote(destinationCountry: string, weightG: number): Promise<ShippoQuote> {
    return data(
      await api.post<{ data: ShippoQuote }>(
        `${BASE}/admin/test-quote`,
        { destination_country: destinationCountry, weight_g: weightG },
        withKey(),
      ),
    );
  },

  async shipments(): Promise<ShippoShipment[]> {
    const result = data(await api.get<{ data: { shipments: ShippoShipment[] } }>(`${BASE}/admin/shipments`));
    return result.shipments;
  },

  async refundLabel(shipmentId: string): Promise<ShippoShipment> {
    return data(
      await api.post<{ data: ShippoShipment }>(`${BASE}/admin/label/refund`, { shipment_id: shipmentId }, withKey()),
    );
  },

  async track(carrier: string, trackingNumber: string): Promise<ShippoTracking> {
    return data(
      await api.post<{ data: ShippoTracking }>(
        `${BASE}/admin/track`,
        { carrier, tracking_number: trackingNumber },
        withKey(),
      ),
    );
  },
};
