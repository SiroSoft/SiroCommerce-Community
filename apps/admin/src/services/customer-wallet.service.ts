import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/customer-wallet";

export type WalletSettings = {
  enabled: boolean;
  allow_partial: boolean;
  store_id: string;
  channel_id: string;
};

export type WalletTotal = {
  currency: string;
  wallets: number;
  liability_minor: number;
};

export type WalletRow = {
  id: string;
  customer_id: string;
  customer_email: string | null;
  customer_name: string | null;
  currency: string;
  balance_minor: number;
  store_id: string;
  channel_id: string;
  created_at: string | null;
  updated_at: string | null;
};

export type WalletEntry = {
  id: string;
  wallet_id: string;
  customer_id: string;
  currency: string;
  kind: string;
  delta_minor: number;
  balance_after_minor: number;
  reason: string;
  actor_type: string;
  actor_id: string | null;
  order_id: string | null;
  reference: string | null;
  created_at: string | null;
};

export type WalletOverview = {
  settings: WalletSettings;
  totals: WalletTotal[];
  recent_entries: WalletEntry[];
};

export type WalletDetail = {
  wallet: WalletRow;
  entries: WalletEntry[];
  ledger_sum_minor: number;
  balanced: boolean;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = (key?: string) => ({ headers: { "Idempotency-Key": key ?? idempotencyKey() } });

/**
 * Admin client for siro/customer-wallet. Money mutations always send a
 * stable Idempotency-Key per form intent (retries replay, never
 * double-credit) and a mandatory reason; the backend ledger is
 * the source of truth and entries are immutable. Amounts are integer
 * minor units — the UI converts the typed major amount before sending
 * and never re-computes balances.
 */
export const customerWalletService = {
  async settings(): Promise<WalletSettings> {
    return data(await api.get<{ data: WalletSettings }>(`${BASE}/admin/settings`));
  },

  async saveSettings(settings: { enabled: boolean; allow_partial: boolean }): Promise<WalletSettings> {
    return data(
      await api.put<{ data: WalletSettings }>(`${BASE}/admin/settings`, settings, withKey()),
    );
  },

  async overview(): Promise<WalletOverview> {
    return data(await api.get<{ data: WalletOverview }>(`${BASE}/admin/overview`));
  },

  async wallets(
    search = "",
    limit = 50,
    offset = 0,
  ): Promise<{ wallets: WalletRow[]; total: number; limit: number; offset: number }> {
    return data(
      await api.get<{
        data: { wallets: WalletRow[]; total: number; limit: number; offset: number };
      }>(`${BASE}/admin/wallets`, {
        params: { search, limit: String(limit), offset: String(offset) },
      }),
    );
  },

  async wallet(id: string, limit = 50, offset = 0): Promise<WalletDetail> {
    return data(
      await api.get<{ data: WalletDetail }>(`${BASE}/admin/wallets/${encodeURIComponent(id)}`, {
        params: { limit: String(limit), offset: String(offset) },
      }),
    );
  },

  async credit(
    input: {
      customer_id: string;
      currency: string;
      amount_minor: number;
      reason: string;
    },
    key?: string,
  ): Promise<WalletEntry> {
    return data(await api.post<{ data: WalletEntry }>(`${BASE}/admin/credit`, input, withKey(key)));
  },

  async adjust(
    input: {
      customer_id: string;
      currency: string;
      amount_minor: number;
      reason: string;
    },
    key?: string,
  ): Promise<WalletEntry> {
    return data(await api.post<{ data: WalletEntry }>(`${BASE}/admin/adjust`, input, withKey(key)));
  },
};
