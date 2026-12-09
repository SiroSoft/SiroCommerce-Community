import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/square-payments";

export type SquareSettings = {
  gateway: string;
  label: string;
  store_id: string;
  channel_id: string;
  enabled: boolean;
  mode: string;
  capture_mode: string;
  configured: boolean;
  access_token: string;
  access_token_configured: boolean;
  application_id: string;
  application_id_configured: boolean;
  location_id: string;
  location_id_configured: boolean;
  webhook_signature_key: string;
  webhook_signature_key_configured: boolean;
  webhook_notification_url: string;
  min_amount_minor: number;
  max_amount_minor: number;
  countries: string[];
  currencies: string[];
  show_on_checkout: boolean;
};

export type SquareSettingsInput = {
  enabled: boolean;
  mode: string;
  capture_mode: string;
  access_token: string;
  application_id: string;
  location_id: string;
  webhook_signature_key: string;
  webhook_notification_url: string;
  min_amount_minor: number;
  max_amount_minor: number;
  countries: string[];
  currencies: string[];
  show_on_checkout: boolean;
};

export type SquarePayment = {
  id: string;
  gateway: string;
  order_id: string;
  payment_id: string;
  provider_ref: string;
  refund_ref: string;
  state: string;
  amount_minor: number;
  captured_amount_minor: number;
  refunded_amount_minor: number;
  currency: string;
  country: string;
  mode: string;
  created_at: string | null;
  updated_at: string | null;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = (key?: string) => ({ headers: { "Idempotency-Key": key ?? idempotencyKey() } });

/**
 * Admin client for siro/square-payments. Credentials are only ever
 * returned masked; sending a masked value back keeps the stored secret,
 * an empty string clears it. Money actions send an Idempotency-Key per
 * intent so retries replay instead of double-refunding.
 */
export const squarePaymentsService = {
  async settings(): Promise<SquareSettings> {
    return data(await api.get<{ data: SquareSettings }>(`${BASE}/admin/settings`));
  },

  async saveSettings(settings: SquareSettingsInput): Promise<SquareSettings> {
    return data(
      await api.put<{ data: SquareSettings }>(`${BASE}/admin/settings`, settings, withKey()),
    );
  },

  async payments(): Promise<SquarePayment[]> {
    const payload = data(
      await api.get<{ data: { payments: SquarePayment[] } }>(`${BASE}/admin/payments`),
    );
    return payload.payments;
  },

  async capture(id: string, key?: string): Promise<SquarePayment> {
    return data(
      await api.post<{ data: SquarePayment }>(
        `${BASE}/admin/payments/${encodeURIComponent(id)}/capture`,
        {},
        withKey(key),
      ),
    );
  },

  async refund(id: string, amountMinor?: number, key?: string): Promise<SquarePayment> {
    return data(
      await api.post<{ data: SquarePayment }>(
        `${BASE}/admin/payments/${encodeURIComponent(id)}/refund`,
        amountMinor !== undefined && amountMinor > 0 ? { amount_minor: amountMinor } : {},
        withKey(key),
      ),
    );
  },

  async void(id: string, key?: string): Promise<SquarePayment> {
    return data(
      await api.post<{ data: SquarePayment }>(
        `${BASE}/admin/payments/${encodeURIComponent(id)}/void`,
        {},
        withKey(key),
      ),
    );
  },
};
