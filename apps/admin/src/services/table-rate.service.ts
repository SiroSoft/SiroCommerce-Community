import api, { fetchWithAuth } from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/table-rate-shipping";

export const CONDITION_TYPES = ["weight", "subtotal", "item_count"] as const;
export type ConditionType = (typeof CONDITION_TYPES)[number];

export type TableRateStatus = {
  zones_total: number;
  zones_enabled: number;
  rates_total: number;
  rates_enabled: number;
  shipping_provider: string;
  provider_active: boolean;
  currency: string;
  condition_types: string[];
};

export type ShippingZone = {
  id: string;
  name: string;
  countries: string;
  regions: string;
  priority: number;
  enabled: boolean;
  created_at: string | null;
  updated_at: string | null;
};

export type ShippingRate = {
  id: string;
  zone_id: string;
  label: string;
  condition_type: ConditionType;
  min_value: number;
  max_value: number | null;
  price_minor: number;
  per_unit_minor: number;
  per_unit_step: number;
  free_over_minor: number;
  currency: string;
  priority: number;
  enabled: boolean;
  created_at: string | null;
  updated_at: string | null;
};

export type ZoneInput = {
  id?: string;
  name: string;
  countries: string;
  regions: string;
  priority: number;
  enabled: boolean;
};

export type RateInput = {
  id?: string;
  zone_id: string;
  label: string;
  condition_type: ConditionType;
  min_value: number;
  max_value: number | null;
  price_minor: number;
  per_unit_minor: number;
  per_unit_step: number;
  free_over_minor: number;
  currency: string;
  priority: number;
  enabled: boolean;
};

export type PreviewRate = {
  id: string;
  rate_id: string;
  label: string;
  amount_minor: number;
  currency: string;
  zone_name: string;
  condition_type: string;
  condition_value: number;
  free: boolean;
};

export type ImportResult = {
  created: number;
  updated: number;
  failed: number;
  errors: { line: number; message: string }[];
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for siro/table-rate-shipping. Mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware). All pricing and
 * validation (overlap, zone matching) is backend-side; this service
 * only transports.
 */
export const tableRateService = {
  async status(): Promise<TableRateStatus> {
    return data(await api.get<{ data: TableRateStatus }>(`${BASE}/admin/status`));
  },

  async zones(): Promise<ShippingZone[]> {
    const result = data(await api.get<{ data: { zones: ShippingZone[] } }>(`${BASE}/admin/zones`));
    return result.zones;
  },

  async saveZone(input: ZoneInput): Promise<ShippingZone> {
    const result = data(
      await api.put<{ data: { zone: ShippingZone } }>(`${BASE}/admin/zones`, input, withKey()),
    );
    return result.zone;
  },

  async deleteZone(id: string): Promise<{ id: string; deleted: boolean; rates_deleted: number }> {
    return data(
      await api.post<{ data: { id: string; deleted: boolean; rates_deleted: number } }>(
        `${BASE}/admin/zones/delete`,
        { id },
        withKey(),
      ),
    );
  },

  async rates(): Promise<ShippingRate[]> {
    const result = data(await api.get<{ data: { rates: ShippingRate[] } }>(`${BASE}/admin/rates`));
    return result.rates;
  },

  async saveRate(input: RateInput): Promise<ShippingRate> {
    const result = data(
      await api.put<{ data: { rate: ShippingRate } }>(`${BASE}/admin/rates`, input, withKey()),
    );
    return result.rate;
  },

  async deleteRate(id: string): Promise<{ id: string; deleted: boolean }> {
    return data(
      await api.post<{ data: { id: string; deleted: boolean } }>(
        `${BASE}/admin/rates/delete`,
        { id },
        withKey(),
      ),
    );
  },

  async preview(input: {
    country: string;
    region: string;
    subtotal_minor: number;
    weight_g: number;
    item_count: number;
    currency: string;
  }): Promise<PreviewRate[]> {
    const result = data(
      await api.post<{ data: { rates: PreviewRate[] } }>(`${BASE}/admin/preview`, input, withKey()),
    );
    return result.rates;
  },

  async importCsv(csv: string): Promise<ImportResult> {
    return data(await api.post<{ data: ImportResult }>(`${BASE}/admin/import`, { csv }, withKey()));
  },

  async exportCsv(): Promise<{ blob: Blob; filename: string }> {
    const response = await fetchWithAuth(`${BASE}/admin/export`, { method: "GET" });
    if (!response.ok) {
      const body = (await response.json().catch(() => null)) as { message?: string } | null;
      throw new Error(body?.message ?? `Download failed (${response.status})`);
    }
    const disposition = response.headers.get("Content-Disposition") ?? "";
    const match = /filename="?([^";]+)"?/i.exec(disposition);
    return { blob: await response.blob(), filename: match?.[1] ?? "table-rate-shipping.csv" };
  },
};
