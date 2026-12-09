import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/pos";

export type PosSettings = {
  store_id: string;
  channel_id: string;
  currency: string;
  enabled: boolean;
  max_discount_percent: number;
  receipt_header: string;
  receipt_footer: string;
};

export type PosProduct = {
  variant_id: string;
  product_id: string;
  name: string;
  sku: string;
  barcode: string | null;
  price_minor: number;
  available: number;
  currency: string;
};

export type PosCustomer = { id: string; name: string; email: string };

export type PosReceiptLine = {
  variant_id: string;
  sku: string;
  name: string;
  qty: number;
  unit_price_minor: number;
  line_total_minor: number;
};

export type PosReceipt = {
  id: string;
  order_id: string;
  order_number: string;
  operator_id: string;
  operator_label: string;
  customer_id: string | null;
  customer_label: string;
  payment_method: "cash" | "card";
  currency: string;
  subtotal_minor: number;
  discount_percent: number;
  discount_minor: number;
  grand_total_minor: number;
  tendered_minor: number | null;
  change_minor: number;
  state: string;
  created_at: string;
  receipt_header: string;
  receipt_footer: string;
  lines: PosReceiptLine[];
};

export type PosTransaction = Omit<PosReceipt, "lines" | "receipt_header" | "receipt_footer" | "tendered_minor" | "state">;

export type PosSummary = {
  date: string;
  currency: string;
  count: number;
  grand_total_minor: number;
  discount_minor: number;
  by_payment_method: Record<"cash" | "card", { count: number; grand_total_minor: number; discount_minor: number }>;
  by_operator: Array<{
    operator_id: string;
    operator_label: string;
    count: number;
    grand_total_minor: number;
    cash_total_minor: number;
    card_total_minor: number;
  }>;
  other_currency_count: number;
};

export type PosBarcode = { id: string; barcode: string; variant_id: string; sku: string; name: string };

export type PosSaleInput = {
  items: Array<{ variant_id: string; qty: number }>;
  discount_percent: number;
  customer_id: string | null;
  payment_method: "cash" | "card";
  tendered_minor: number | null;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Point of sale (siro/pos) admin client. Every route needs the
 * pos:manage permission (owner/admin); mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware). Card tender is
 * recorded only — the backend never processes card payments.
 */
export const posService = {
  async settings() {
    return data(await api.get<{ data: PosSettings }>(`${BASE}/admin/settings`));
  },

  async updateSettings(input: Partial<Omit<PosSettings, "store_id" | "channel_id" | "currency">>) {
    return data(await api.put<{ data: PosSettings }>(`${BASE}/admin/settings`, input, withKey()));
  },

  async products(q: string) {
    return data(
      await api.get<{ data: { currency: string; items: PosProduct[] } }>(`${BASE}/admin/products`, {
        params: { q, limit: 24 },
      }),
    );
  },

  async customers(q: string) {
    return data(
      await api.get<{ data: { items: PosCustomer[] } }>(`${BASE}/admin/customers`, {
        params: { q, limit: 10 },
      }),
    );
  },

  async createSale(input: PosSaleInput, key?: string) {
    // The caller owns the key so a retry of the SAME sale (lost
    // response, operator re-click) replays server-side instead of
    // creating a second order and deducting stock twice.
    return data(
      await api.post<{ data: PosReceipt }>(`${BASE}/admin/sales`, input, {
        headers: { "Idempotency-Key": key ?? idempotencyKey() },
      }),
    );
  },

  async transactions(date?: string) {
    return data(
      await api.get<{ data: { date: string; currency: string; items: PosTransaction[] } }>(
        `${BASE}/admin/transactions`,
        { params: date ? { date } : undefined },
      ),
    );
  },

  async receipt(id: string) {
    return data(await api.get<{ data: PosReceipt }>(`${BASE}/admin/transactions/${encodeURIComponent(id)}`));
  },

  async summary(date?: string) {
    return data(
      await api.get<{ data: PosSummary }>(`${BASE}/admin/summary`, {
        params: date ? { date } : undefined,
      }),
    );
  },

  async barcodes() {
    return data(await api.get<{ data: { items: PosBarcode[] } }>(`${BASE}/admin/barcodes`));
  },

  async saveBarcode(variantId: string, barcode: string) {
    return data(
      await api.put<{ data: { items: PosBarcode[] } }>(
        `${BASE}/admin/barcodes`,
        { variant_id: variantId, barcode },
        withKey(),
      ),
    );
  },

  async deleteBarcode(id: string) {
    return data(
      await api.post<{ data: { items: PosBarcode[] } }>(`${BASE}/admin/barcodes/delete`, { id }, withKey()),
    );
  },
};
