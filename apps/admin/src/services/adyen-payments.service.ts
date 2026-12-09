import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/adyen-payments";

export type AdyenSettings = {
  enabled: boolean;
  mode: "sandbox" | "live";
  configured: boolean;
  webhook_configured: boolean;
  api_key: string;
  api_key_configured: boolean;
  merchant_account: string;
  merchant_account_configured: boolean;
  hmac_key: string;
  hmac_key_configured: boolean;
  client_key: string;
  client_key_configured: boolean;
  live_prefix: string;
  return_url: string;
  currencies: string[];
  countries: string[];
  min_amount_minor: number;
  max_amount_minor: number;
  auto_capture: boolean;
  show_on_checkout: boolean;
};

export type AdyenSettingsInput = {
  enabled: boolean;
  mode: "sandbox" | "live";
  api_key?: string;
  merchant_account?: string;
  hmac_key?: string;
  client_key?: string;
  live_prefix: string;
  return_url: string;
  currencies: string[];
  countries: string[];
  min_amount_minor: number;
  max_amount_minor: number;
  auto_capture: boolean;
  show_on_checkout: boolean;
};

export type AdyenSession = {
  id: string;
  order_id: string;
  reference: string;
  session_id: string;
  psp_reference: string;
  state: string;
  amount_minor: number;
  captured_amount_minor: number;
  refunded_amount_minor: number;
  currency: string;
  mode: string;
  created_at: string | null;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for siro/adyen-payments. Mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware). Credentials are only
 * ever sent on save; reads return them masked. All validation
 * (mode/credential guards, eligibility) is backend-side.
 */
export const adyenService = {
  async settings(): Promise<AdyenSettings> {
    return data(await api.get<{ data: AdyenSettings }>(`${BASE}/admin/settings`));
  },

  async saveSettings(input: AdyenSettingsInput): Promise<AdyenSettings> {
    return data(await api.put<{ data: AdyenSettings }>(`${BASE}/admin/settings`, input, withKey()));
  },

  async sessions(): Promise<AdyenSession[]> {
    const result = data(await api.get<{ data: { sessions: AdyenSession[] } }>(`${BASE}/admin/sessions`));
    return result.sessions;
  },
};
