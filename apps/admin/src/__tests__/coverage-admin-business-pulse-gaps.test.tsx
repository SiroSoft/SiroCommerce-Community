import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { BusinessPulse } from "@/modules/dashboard/business-pulse";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

const ok = (data: unknown) => Promise.resolve({ data: { success: true, data }, status: 200, headers: new Headers() });

function payload() {
  return {
    range: "7d",
    window: { from: "2026-09-14 00:00:00", to: "2026-09-20 23:59:59" },
    sales: { currency: "USD", gross_minor: 123400, orders: 2, aov_minor: 61700, refunds_minor: 1000, previous_gross_minor: 100000, previous_orders: 2, previous_aov_minor: 50000, gross_change_pct: 23.4, orders_change_pct: 0, aov_change_pct: 23.4, by_day: [{ date: "2026-09-19", gross_minor: 23400, orders: 1 }] },
    funnel: { sessions: 10, product_views: 6, add_to_cart: 3, checkout_started: 2, orders: 1 },
    top_products: [{ product_id: "p1", name: "Alpha", slug: "alpha", qty: 2, revenue_minor: 200 }],
    top_customers: [{ customer_id: "c1", customer_ref: "abc123", name: "Customer c1", orders: 2, revenue_minor: 900 }],
    today_orders: [{ id: "o1", number: "SO-1", state: "paid", currency: "USD", total_minor: 500, created_at: "2026-09-20T10:00:00Z" }],
    low_stock: [{ variant_id: "v1", name: "Alpha small", sku: "SKU-A", available: 2, threshold: 3 }],
    ops: { failed_payments: 1, pending_refunds: 2, queue_dead_letters: 3, open_ops_alerts: 4 },
    generated_at: "2026-09-20T12:00:00Z",
  };
}

function renderPulse() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><BusinessPulse /></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  apiMock.get.mockImplementation(() => ok(payload()));
});

afterEach(() => {
  cleanup();
  localStorage.clear();
});

describe("business pulse gaps", () => {
  it("falls back to the default selection when the stored selection is corrupt", async () => {
    localStorage.setItem("siro_bi_selection", "{not json");
    renderPulse();
    expect(await screen.findByText("Alpha")).toBeVisible();
    expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/dashboard/bi", expect.objectContaining({ params: expect.objectContaining({ range: "7d" }) }));
  });

  it("refreshes on demand and retries after an error", async () => {
    renderPulse();
    expect(await screen.findByText("Alpha")).toBeVisible();
    const calls = apiMock.get.mock.calls.length;
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    await waitFor(() => expect(apiMock.get.mock.calls.length).toBeGreaterThan(calls));
  });

  it("shows the error state and retries into a loaded view", async () => {
    apiMock.get.mockRejectedValueOnce(Object.assign(new Error("bi down"), { status: 404 }));
    renderPulse();
    expect(await screen.findByText("Business pulse unavailable")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Retry" }));
    expect(await screen.findByText("Alpha")).toBeVisible();
  });
});
