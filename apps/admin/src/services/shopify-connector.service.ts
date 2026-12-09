import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/shopify-connector";

export const SHOPIFY_PROVIDERS = ["fake", "shopify"] as const;
export type ShopifyProvider = (typeof SHOPIFY_PROVIDERS)[number];

export const SHOPIFY_SYNC_TYPES = [
  "product_push",
  "inventory_push",
  "price_push",
  "orders_pull",
  "reconcile",
] as const;
export type ShopifySyncType = (typeof SHOPIFY_SYNC_TYPES)[number];

export type ShopifyAccount = {
  id: string;
  channel: string;
  store_id: string;
  channel_id: string;
  name: string;
  provider: ShopifyProvider;
  sandbox: boolean;
  shop_domain: string;
  access_token: string;
  has_access_token: boolean;
  webhook_secret: string;
  has_webhook_secret: boolean;
  api_version: string;
  currency: string;
  locale: string;
  remote_location_id: string;
  inventory_buffer: number;
  enabled: boolean;
  sync_products: boolean;
  sync_inventory: boolean;
  sync_orders: boolean;
  publish_products: boolean;
  status: string;
  last_error: string;
  consecutive_failures: number;
  rate_budget_per_min: number;
  circuit_open: boolean;
  circuit_open_until: string | null;
  last_sync_at: string | null;
  last_order_pull_at: string | null;
  created_at: string | null;
  updated_at: string | null;
};

export type ShopifyAccountInput = {
  name?: string;
  provider?: ShopifyProvider;
  shop_domain?: string;
  access_token?: string;
  webhook_secret?: string;
  api_version?: string;
  currency?: string;
  locale?: string;
  remote_location_id?: string;
  inventory_buffer?: number;
  enabled?: boolean;
  sync_products?: boolean;
  sync_inventory?: boolean;
  sync_orders?: boolean;
  publish_products?: boolean;
  rate_budget_per_min?: number;
};

export type ShopifyHealth = {
  account: ShopifyAccount;
  jobs: Record<string, number>;
  mappings: Record<string, number>;
  order_imports: Record<string, number>;
  recent_errors: { action: string; message: string; created_at: string | null }[];
};

export type ShopifyLogEntry = {
  id: string;
  direction: string;
  entity_type: string;
  entity_id: string;
  remote_id: string;
  action: string;
  status: string;
  message: string;
  created_at: string | null;
};

export type ShopifyJob = {
  id: string;
  type: string;
  entity_type: string;
  entity_id: string;
  status: string;
  attempts: number;
  last_error: string;
  next_run_at: string | null;
  created_at: string | null;
};

export type ShopifyMapping = {
  id: string;
  entity_type: string;
  local_id: string;
  remote_id: string | null;
  sku: string;
  state: string;
  last_error: string;
  last_synced_at: string | null;
  updated_at: string | null;
};

export type ShopifyCategoryMapping = {
  id: string;
  name: string;
  slug: string;
  shopify_product_type: string;
};

export type ShopifyOrderImport = {
  id: string;
  remote_order_id: string;
  remote_order_number: string;
  local_order_id: string | null;
  state: string;
  currency: string;
  grand_total_minor: number;
  last_error: string;
  created_at: string | null;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for the siro/shopify-connector extension. Mutations
 * REQUIRE an Idempotency-Key (ExtensionIdempotencyMiddleware).
 * Credentials are only ever received masked from the backend; sending
 * the masked placeholder back keeps the stored value.
 */
export const shopifyConnectorService = {
  async accounts(): Promise<ShopifyAccount[]> {
    const result = data(await api.get<{ data: { accounts: ShopifyAccount[] } }>(`${BASE}/admin/accounts`));
    return result.accounts;
  },

  async createAccount(input: ShopifyAccountInput): Promise<ShopifyAccount> {
    return data(await api.post<{ data: ShopifyAccount }>(`${BASE}/admin/accounts`, input, withKey()));
  },

  async updateAccount(id: string, input: ShopifyAccountInput): Promise<ShopifyAccount> {
    return data(await api.put<{ data: ShopifyAccount }>(`${BASE}/admin/accounts/${id}`, input, withKey()));
  },

  async deleteAccount(id: string): Promise<{ deleted: boolean }> {
    return data(await api.delete<{ data: { deleted: boolean } }>(`${BASE}/admin/accounts/${id}`, withKey()));
  },

  async testConnection(id: string): Promise<{
    connected: boolean;
    sandbox: boolean;
    shop_name: string;
    currency: string;
    location_id: string;
    account: ShopifyAccount;
  }> {
    return data(await api.post(`${BASE}/admin/accounts/${id}/test-connection`, {}, withKey()));
  },

  async registerWebhooks(id: string, callbackUrl: string): Promise<{ registered: { topic: string; id: string }[] }> {
    return data(
      await api.post(`${BASE}/admin/accounts/${id}/register-webhooks`, { callback_url: callbackUrl }, withKey()),
    );
  },

  async health(id: string): Promise<ShopifyHealth> {
    return data(await api.get<{ data: ShopifyHealth }>(`${BASE}/admin/accounts/${id}/health`));
  },

  async syncLog(id: string): Promise<ShopifyLogEntry[]> {
    const result = data(await api.get<{ data: { log: ShopifyLogEntry[] } }>(`${BASE}/admin/accounts/${id}/log?limit=50`));
    return result.log;
  },

  async jobs(id: string): Promise<ShopifyJob[]> {
    const result = data(await api.get<{ data: { jobs: ShopifyJob[] } }>(`${BASE}/admin/accounts/${id}/jobs?limit=50`));
    return result.jobs;
  },

  async retryJob(id: string, jobId: string): Promise<{ retried: boolean }> {
    return data(await api.post(`${BASE}/admin/accounts/${id}/jobs/retry`, { job_id: jobId }, withKey()));
  },

  async mappings(id: string): Promise<ShopifyMapping[]> {
    const result = data(
      await api.get<{ data: { mappings: ShopifyMapping[] } }>(`${BASE}/admin/accounts/${id}/mappings?limit=100`),
    );
    return result.mappings;
  },

  async categoryMappings(id: string): Promise<ShopifyCategoryMapping[]> {
    const result = data(
      await api.get<{ data: { categories: ShopifyCategoryMapping[] } }>(
        `${BASE}/admin/accounts/${id}/category-mappings`,
      ),
    );
    return result.categories;
  },

  async saveCategoryMapping(
    id: string,
    categoryId: string,
    productType: string,
  ): Promise<{ category_id: string; shopify_product_type: string; state: string }> {
    return data(
      await api.put(
        `${BASE}/admin/accounts/${id}/category-mappings`,
        { category_id: categoryId, shopify_product_type: productType },
        withKey(),
      ),
    );
  },

  async orderImports(id: string): Promise<ShopifyOrderImport[]> {
    const result = data(
      await api.get<{ data: { orders: ShopifyOrderImport[] } }>(`${BASE}/admin/accounts/${id}/order-imports?limit=50`),
    );
    return result.orders;
  },

  async enqueueSync(id: string, type: ShopifySyncType, entityId: string): Promise<{ queued: boolean; job_id: string }> {
    return data(await api.post(`${BASE}/admin/accounts/${id}/sync`, { type, entity_id: entityId }, withKey()));
  },

  async processQueue(): Promise<{ processed: number; done: number; retried: number; dead: number }> {
    return data(await api.post(`${BASE}/admin/process-queue`, {}, withKey()));
  },

  async simulateOrder(id: string): Promise<{ state: string; local_order_id: string }> {
    return data(await api.post(`${BASE}/admin/accounts/${id}/simulate-order`, {}, withKey()));
  },

  async pushFulfillment(
    id: string,
    localOrderId: string,
    trackingNumber: string,
    carrier: string,
    trackingUrl: string,
  ): Promise<{ status: string; fulfillment_id: string }> {
    return data(
      await api.post(
        `${BASE}/admin/accounts/${id}/fulfillment`,
        {
          local_order_id: localOrderId,
          tracking_number: trackingNumber,
          carrier,
          tracking_url: trackingUrl,
        },
        withKey(),
      ),
    );
  },
};
