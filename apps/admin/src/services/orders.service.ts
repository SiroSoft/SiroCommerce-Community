import api from "./api";
import type { components } from "@/types/api";
import type { OrderId } from "@/types/api-compat";
import { collectAllPages } from "./paginated";
import type { OrderTransitionRequest } from "@sirocommerce/api-client/generated";

export interface OrderCancelRequest { reason?: string; }
export interface OrderRefundRequest { amount_minor: number; reason?: string; }
/** D2 edit patch — line qty 0 removes the line; totals recompute server-side. */
export interface OrderEditPatch {
  lines?: { id: string; qty: number }[];
  shipping_minor?: number;
  discount_minor?: number;
  admin_note?: string | null;
  reason?: string;
}
export interface OrderAdminLine { id: string; sku?: string; name?: string; qty: number; unit_price_minor: number; }
export interface OrderAdminDetail {
  id: string | number;
  state?: string;
  currency?: string;
  lines?: OrderAdminLine[];
  subtotal_minor?: number;
  discount_minor?: number;
  shipping_minor?: number;
  tax_minor?: number;
  grand_total_minor?: number;
  admin_note?: string | null;
}
export interface BulkOrderFailure { id: string; message: string; }
export interface BulkOrderResult { succeeded: unknown[]; failed: BulkOrderFailure[]; }

type Order = components["schemas"]["Order"];
type PaginationMeta = components["schemas"]["PaginationMeta"];

export interface OrdersResponse {
  data: Order[];
  meta: PaginationMeta;
}

export const ordersService = {
  async list(params?: Record<string, unknown>) {
    const res = await api.get<OrdersResponse>("/api/orders", { params });
    return res.data;
  },

  async listAll(params: Record<string, unknown> = {}) {
    return collectAllPages((page) => this.list({ ...params, page, per_page: 100 }));
  },

  async get(id: OrderId) {
    const res = await api.get<components["schemas"]["SuccessResponse_Order"]>(`/api/orders/${encodeURIComponent(String(id))}`);
    return res.data.data;
  },

  async create(data: components["schemas"]["CreateOrderRequest"]) {
    const res = await api.post<components["schemas"]["SuccessResponse_Order"]>("/api/orders", data);
    return res.data.data;
  },

  /** D2: admin order detail (line ids + minor-unit totals + admin note). */
  async getAdmin(id: OrderId) {
    const res = await api.get<{ data: OrderAdminDetail }>(`/api/admin/orders/${encodeURIComponent(String(id))}`);
    return res.data.data;
  },

  /**
   * D2: edit a pending order (line quantities, shipping/discount, admin
   * note). PUT is idempotent by method semantics, so no Idempotency-Key:
   * re-sending the same patch recomputes the same totals server-side.
   */
  async update(id: OrderId, data: OrderEditPatch) {
    const res = await api.put<components["schemas"]["SuccessResponse_Order"]>(`/api/admin/orders/${encodeURIComponent(String(id))}`, data);
    return res.data.data;
  },

  async delete(id: OrderId) {
    await api.delete(`/api/orders/${encodeURIComponent(String(id))}`);
  },

  async bulkTransition(input: { ids: string[]; to: string; reason?: string }, idempotencyKey: string) {
    const res = await api.post<{ data: BulkOrderResult }>("/api/v2/admin/workbench/bulk-orders", input, { idempotencyKey });
    return res.data.data;
  },

  async transition(id: OrderId, data: OrderTransitionRequest, idempotencyKey: string) {
    const res = await api.post<components["schemas"]["SuccessResponse_Order"]>(`/api/admin/orders/${encodeURIComponent(String(id))}/transition`, data, { idempotencyKey });
    return res.data.data;
  },

  async cancel(id: OrderId, data: OrderCancelRequest = {}, idempotencyKey: string) {
    const res = await api.post<{ data: { id?: string; state?: string; status?: string; message?: string } }>(`/api/admin/orders/${encodeURIComponent(String(id))}/cancel`, data, { idempotencyKey });
    return res.data.data;
  },

  async refund(id: OrderId, data: OrderRefundRequest, idempotencyKey: string) {
    if (!Number.isInteger(data.amount_minor) || data.amount_minor <= 0) throw new Error("Refund amount must be a positive integer in minor units.");
    const res = await api.post<{ data: { id?: string; state?: string; status?: string; message?: string } }>(`/api/admin/orders/${encodeURIComponent(String(id))}/refund`, data, { idempotencyKey });
    return res.data.data;
  },

  async refundRemaining(id: OrderId, reason: string | undefined, idempotencyKey: string) {
    const res = await api.post<{ data: { id?: string; state?: string; status?: string; message?: string } }>(`/api/admin/orders/${encodeURIComponent(String(id))}/refund-remaining`, reason ? { reason } : {}, { idempotencyKey });
    return res.data.data;
  },

  async refundToCredit(id: OrderId, reason: string | undefined, idempotencyKey: string) {
    const res = await api.post<{ data: { order?: { id?: string; state?: string }; credit?: { id?: string; code?: string; balance_minor?: number } } }>(`/api/admin/orders/${encodeURIComponent(String(id))}/refund-to-credit`, reason ? { reason } : {}, { idempotencyKey });
    return res.data.data;
  },

  async reconcilePayments(apply = false, idempotencyKey: string) {
    const res = await api.post<{ data: { inspected: number; resolved: number; unknown: number } }>('/api/admin/payments/reconcile', { apply }, { idempotencyKey });
    return res.data.data;
  },
};
