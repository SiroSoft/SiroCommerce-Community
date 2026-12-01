import api from "./api";

export type CustomerGroup = {
  id: string;
  code: string;
  name: string;
  state: "active" | "archived";
  created_at?: string;
};

export type ShopperCustomer = {
  id: string;
  name?: string | null;
  email: string;
  phone?: string | null;
  status?: string | null;
  created_at?: string;
  updated_at?: string | null;
  store_id?: string;
  channel_id?: string;
  group_id?: string | null;
  group?: CustomerGroup | null;
};

export type CustomersResponse = {
  data: ShopperCustomer[];
  meta: { total: number; page: number; per_page: number; last_page: number };
};

/**
 * F1 customers (shoppers, not staff users) + customer groups. Groups are the
 * pricing lever: PricingService already reads customer_group_id when quoting,
 * so assigning a shopper to a group is what makes group pricing apply.
 */
export const customersService = {
  async list(params?: Record<string, unknown>) {
    const res = await api.get<{ data: CustomersResponse }>("/api/admin/customers", { params });
    return res.data.data;
  },

  async get(id: string) {
    const res = await api.get<{ data: ShopperCustomer }>(`/api/admin/customers/${encodeURIComponent(id)}`);
    return res.data.data;
  },

  async assignGroup(id: string, groupId: string | null) {
    const res = await api.post<{ data: ShopperCustomer }>(
      `/api/admin/customers/${encodeURIComponent(id)}/group`,
      { group_id: groupId },
    );
    return res.data.data;
  },

  /**
   * F3 impersonation: issues a one-time token (15 min, single use) that the
   * storefront exchanges for a shopper session. The raw token is returned
   * once — only its hash is stored server-side.
   */
  async impersonate(id: string) {
    const res = await api.post<{ data: { token: string; expires_at: string; customer_id: string } }>(
      `/api/admin/customers/${encodeURIComponent(id)}/impersonate`,
      {},
    );
    return res.data.data;
  },

  async listGroups(state?: string) {
    const res = await api.get<{ data: CustomerGroup[] }>("/api/admin/customer-groups", {
      params: state ? { state } : undefined,
    });
    return res.data.data;
  },

  async createGroup(input: { code: string; name: string }) {
    const res = await api.post<{ data: CustomerGroup }>("/api/admin/customer-groups", input);
    return res.data.data;
  },

  async updateGroup(id: string, input: { name?: string; state?: string }) {
    const res = await api.put<{ data: CustomerGroup }>(
      `/api/admin/customer-groups/${encodeURIComponent(id)}`,
      input,
    );
    return res.data.data;
  },

  async archiveGroup(id: string) {
    const res = await api.post<{ data: CustomerGroup }>(
      `/api/admin/customer-groups/${encodeURIComponent(id)}/archive`,
      {},
    );
    return res.data.data;
  },
};
