import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import ReportingPage from "@/app/(dashboard)/reporting/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const insightsInner = {
  authoritative: { orders: 3, sales_minor_by_currency: { USD: 5000 }, refunds_minor_by_currency: { EUR: 100 } },
  funnel_estimate: { counts: { product_view: 10, checkout_start: 4 }, conversion: {} },
  product_performance: { order_lines: [], engagement_signals: [] },
  retention_estimate: { identified_customers: 2, repeat_customers: 1, repeat_rate: 0.5 },
  engagement_estimate: { wishlist_add: 4 },
  recommendation_signals: { status: "ready" },
};
let exportJob: Record<string, unknown> = { id: "exp-1", dataset: "orders", format: "csv", state: "queued", rows_written: 0 };

function mockDefaults() {
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/reports/advanced") return ok({ schema_version: 1, dimension: "insights", data: insightsInner });
    if (path === "/api/v2/admin/reports/failures") return Promise.resolve({ data: { data: [], meta: { page: 1, per_page: 10, total: 0, last_page: 1 } }, status: 200, headers: new Headers() });
    if (path === "/api/v2/admin/reports/contract") return ok({ schema_version: 1, dimensions: ["insights"], export_datasets: ["orders"], max_window_days: 366 });
    if (path === "/api/v2/admin/exports/exp-1") return ok({ ...exportJob });
    return ok({});
  });
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/exports") return ok({ ...exportJob });
    if (path === "/api/v2/admin/exports/exp-1/retry") return ok({ ...exportJob, state: "completed", rows_written: 7, download_url: "https://cdn.test/exp-1.csv" });
    return ok({});
  });
}

beforeEach(() => {
  vi.clearAllMocks();
  exportJob = { id: "exp-1", dataset: "orders", format: "csv", state: "queued", rows_written: 0 };
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  mockDefaults();
});

afterEach(() => {
  cleanup();
});

async function renderPage() {
  render(<I18nProvider><ReportingPage /></I18nProvider>);
  expect(await screen.findByText("Start export")).toBeVisible();
}

describe("reporting export error gaps", () => {
  it("shows the export error and clears it on retry", async () => {
    await renderPage();
    apiMock.post.mockImplementation((path: string) => {
      if (path === "/api/v2/admin/exports") return Promise.reject(Object.assign(new Error("export down"), { status: 500 }));
      return ok({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Start export" }));
    expect(await screen.findByText("Service unavailable")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Service unavailable")).toBeNull());
  });

  it("shows the export error when a retry fails", async () => {
    exportJob = { ...exportJob, state: "failed" };
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Start export" }));
    expect(await screen.findByText("exp-1")).toBeVisible();
    apiMock.post.mockImplementation((path: string) => {
      if (path === "/api/v2/admin/exports/exp-1/retry") return Promise.reject(Object.assign(new Error("retry down"), { status: 500 }));
      return ok({});
    });
    fireEvent.click(screen.getByRole("button", { name: /Retry/ }));
    expect(await screen.findByText("Service unavailable")).toBeVisible();
  });
});
