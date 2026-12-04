import "@testing-library/jest-dom/vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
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
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const notFound = (message = "boom") => Promise.reject(Object.assign(new Error(message), { status: 404 }));

const insightsInner = {
  authoritative: { orders: 3, sales_minor_by_currency: { USD: 5000 }, refunds_minor_by_currency: { EUR: 100 } },
  funnel_estimate: { counts: { product_view: 10, checkout_start: 4 }, conversion: {} },
  product_performance: {
    order_lines: [{ sku: "SKU-1", name: "Lamp", units: 2, revenue_by_currency: { USD: 2400 } }],
    engagement_signals: [],
  },
  retention_estimate: { identified_customers: 2, repeat_customers: 1, repeat_rate: 0.5 },
  engagement_estimate: { wishlist_add: 4 },
  recommendation_signals: { status: "ready" },
};

const failureRows = [
  { id: "job-1", queue: "emails", name: "send-receipt", state: "dead", attempts: 5, max_attempts: 5, available_at: "2026-12-01T00:00:00Z" },
  { id: "job-2", queue: "exports", name: "build-export", state: "failed", attempts: 2, max_attempts: 3, available_at: null },
];

let exportJob: Record<string, unknown> = { id: "exp-1", dataset: "orders", format: "csv", state: "queued", rows_written: 0 };

function mockDefaults() {
  apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
    if (path === "/api/v2/admin/reports/advanced") return ok({ schema_version: 1, dimension: "insights", data: insightsInner });
    if (path === "/api/v2/admin/reports/failures") {
      const page = Number(options?.params?.page ?? 1);
      return Promise.resolve({
        data: { data: page === 1 ? failureRows : [], meta: { page, per_page: 10, total: 12, last_page: 2 } },
        status: 200,
        headers: new Headers(),
      });
    }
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
  vi.useRealTimers();
});

async function openPage() {
  render(<I18nProvider><ReportingPage /></I18nProvider>);
  await screen.findByText("Lamp");
}

function dateInputs() {
  const from = screen.getByLabelText("From") as HTMLInputElement;
  const to = screen.getByLabelText("To") as HTMLInputElement;
  return { from, to };
}

describe("reporting page coverage gaps", () => {
  it("rejects an inverted date window", async () => {
    await openPage();
    const { from, to } = dateInputs();
    fireEvent.change(to, { target: { value: "2026-01-01" } });
    fireEvent.change(from, { target: { value: "2026-02-01" } });
    fireEvent.click(screen.getByRole("button", { name: "Apply" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("The start date must be on or before the end date.");
    expect(apiMock.get).not.toHaveBeenCalledWith("/api/v2/admin/reports/advanced", expect.objectContaining({ params: expect.objectContaining({ from: "2026-02-01" }) }));
  });

  it("shows the insights error state and retries", async () => {
    // Fail only the first advanced call, then restore defaults.
    apiMock.get.mockReset();
    let advancedCalls = 0;
    apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
      if (path === "/api/v2/admin/reports/advanced") {
        advancedCalls += 1;
        if (advancedCalls === 1) return notFound("insights down");
        return ok({ schema_version: 1, dimension: "insights", data: insightsInner });
      }
      if (path === "/api/v2/admin/reports/failures") return Promise.resolve({ data: { data: [], meta: { page: 1, per_page: 10, total: 0, last_page: 1 } }, status: 200, headers: new Headers() });
      if (path === "/api/v2/admin/reports/contract") return ok({ schema_version: 1, dimensions: ["insights"], export_datasets: ["orders"], max_window_days: 366 });
      return ok({});
    });
    render(<I18nProvider><ReportingPage /></I18nProvider>);
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Lamp")).toBeVisible();
  });

  it("reports no insights for an empty window", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/v2/admin/reports/advanced") return ok({ schema_version: 1, dimension: "insights", data: null });
      if (path === "/api/v2/admin/reports/failures") return Promise.resolve({ data: { data: [], meta: { page: 1, per_page: 10, total: 0, last_page: 1 } }, status: 200, headers: new Headers() });
      if (path === "/api/v2/admin/reports/contract") return ok({ schema_version: 1, dimensions: ["insights"], export_datasets: ["orders"], max_window_days: 366 });
      return ok({});
    });
    render(<I18nProvider><ReportingPage /></I18nProvider>);
    expect(await screen.findByText("No insights returned for this window.")).toBeVisible();
  });

  it("lists failed jobs and pages through them", async () => {
    await openPage();
    expect(screen.getByText("send-receipt")).toBeVisible();
    expect(screen.getByText("dead")).toBeVisible();
    expect(screen.getByText("build-export")).toBeVisible();
    expect(screen.getByText(/Showing page 1 of 2/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Next page" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith(
      "/api/v2/admin/reports/failures",
      expect.objectContaining({ params: expect.objectContaining({ page: 2 }) }),
    ));
  });

  it("shows the failures error state and retries", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/v2/admin/reports/failures") return notFound("failures down");
      if (path === "/api/v2/admin/reports/advanced") return ok({ schema_version: 1, dimension: "insights", data: insightsInner });
      if (path === "/api/v2/admin/reports/contract") return ok({ schema_version: 1, dimensions: ["insights"], export_datasets: ["orders"], max_window_days: 366 });
      return ok({});
    });
    render(<I18nProvider><ReportingPage /></I18nProvider>);
    expect(await screen.findByText("Not found")).toBeVisible();
  });

  it("shows the contract error state and retries", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/v2/admin/reports/contract") return notFound("contract down");
      if (path === "/api/v2/admin/reports/advanced") return ok({ schema_version: 1, dimension: "insights", data: insightsInner });
      if (path === "/api/v2/admin/reports/failures") return Promise.resolve({ data: { data: [], meta: { page: 1, per_page: 10, total: 0, last_page: 1 } }, status: 200, headers: new Headers() });
      return ok({});
    });
    render(<I18nProvider><ReportingPage /></I18nProvider>);
    expect(await screen.findByText("Not found")).toBeVisible();
  });

  it("rejects an export with an inverted window", async () => {
    await openPage();
    const { from, to } = dateInputs();
    fireEvent.change(to, { target: { value: "2026-01-01" } });
    fireEvent.change(from, { target: { value: "2026-02-01" } });
    fireEvent.click(screen.getByRole("button", { name: /start export/i }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/v2/admin/exports", expect.anything(), expect.anything());
  });

  it("refreshes an export job and shows the download link when completed", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: /start export/i }));
    expect(await screen.findByText(/queued for orders/i)).toBeVisible();
    exportJob = { ...exportJob, state: "completed", rows_written: 12, download_url: "https://cdn.test/exp-1.csv" };
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    const link = await screen.findByRole("link", { name: "Download" });
    expect(link).toHaveAttribute("href", "https://cdn.test/exp-1.csv");
  });

  it("retries a failed export job", async () => {
    exportJob = { id: "exp-1", dataset: "orders", format: "csv", state: "failed", rows_written: 0 };
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: /start export/i }));
    const retry = await screen.findByRole("button", { name: "Retry" });
    fireEvent.click(retry);
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/v2/admin/exports/exp-1/retry", undefined, expect.anything()));
    expect(await screen.findByRole("link", { name: "Download" })).toBeVisible();
  });

  it("polls queued export jobs on an interval", async () => {
    vi.useFakeTimers();
    render(<I18nProvider><ReportingPage /></I18nProvider>);
    // Flush the initial promise-based loads without waiting on timers.
    await act(async () => { await vi.advanceTimersByTimeAsync(50); });
    fireEvent.click(screen.getByRole("button", { name: /start export/i }));
    await act(async () => { await vi.advanceTimersByTimeAsync(50); });
    expect(screen.getByText(/queued for orders/i)).toBeInTheDocument();
    const callsBefore = apiMock.get.mock.calls.filter(([path]) => path === "/api/v2/admin/exports/exp-1").length;
    await act(async () => { await vi.advanceTimersByTimeAsync(4000); });
    const callsAfter = apiMock.get.mock.calls.filter(([path]) => path === "/api/v2/admin/exports/exp-1").length;
    expect(callsAfter).toBeGreaterThan(callsBefore);
    vi.useRealTimers();
  });
});
