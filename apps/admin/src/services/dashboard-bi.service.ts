import api from "./api";
import { AdminApiError } from "./api-errors";
import type { DashboardBi, DashboardBiCompare, DashboardBiRange, DashboardBiSalesBlock, DashboardBiSelection } from "@/types/dashboard";

export const DASHBOARD_BI_RANGES: ReadonlyArray<{ value: DashboardBiRange; label: string }> = [
  { value: "today", label: "Today" },
  { value: "week", label: "This week" },
  { value: "month", label: "This month" },
  { value: "year", label: "This year" },
  { value: "7d", label: "Last 7 days" },
  { value: "30d", label: "Last 30 days" },
  { value: "90d", label: "Last 90 days" },
  { value: "custom", label: "Custom" },
];

export const DASHBOARD_BI_COMPARES: ReadonlyArray<{ value: DashboardBiCompare; label: string }> = [
  { value: "previous_period", label: "vs previous period" },
  { value: "previous_year", label: "vs last year" },
];

/** Sales are a single block for one currency and a list for multi-currency stores. */
export function normalizeSalesBlocks(sales: DashboardBi["sales"] | undefined): DashboardBiSalesBlock[] {
  if (!sales) return [];
  return Array.isArray(sales) ? sales : [sales];
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function asArray<T>(value: unknown): T[] {
  return Array.isArray(value) ? (value as T[]) : [];
}

/**
 * Validate the BI payload before it reaches BusinessPulse. A degraded
 * backend (or a 200 with `data: []`) used to flow straight into the
 * component, where `data.funnel` / `data.ops` property reads threw and the
 * error boundary replaced the whole dashboard with "Something went wrong!".
 * A malformed payload is a client-visible validation failure, not a
 * retryable server error, so it surfaces the existing "Business pulse
 * unavailable" empty state with Retry instead of crashing the page.
 */
export function normalizeDashboardBi(data: unknown): DashboardBi {
  if (!isRecord(data) || !isRecord(data.funnel) || !isRecord(data.ops)) {
    throw new AdminApiError({
      message: "Dashboard analytics returned an unexpected shape.",
      kind: "validation",
    });
  }
  return {
    ...(data as DashboardBi),
    top_products: asArray(data.top_products),
    low_stock: asArray(data.low_stock),
    today_orders: asArray(data.today_orders),
    top_customers: asArray(data.top_customers),
  };
}

export const dashboardBiService = {
  async getBi(selection: DashboardBiSelection): Promise<DashboardBi> {
    const params: Record<string, string> = { range: selection.range, compare: selection.compare };
    if (selection.from) params.from = selection.from;
    if (selection.to) params.to = selection.to;
    const response = await api.get<{ success: boolean; data: DashboardBi }>("/api/v2/admin/dashboard/bi", { params });
    return normalizeDashboardBi(response.data.data);
  },
};
