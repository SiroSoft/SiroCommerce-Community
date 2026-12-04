import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import DashboardPage from "@/app/(dashboard)/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { name: "Ada Admin", role: "admin" }, isLoading: false, isAuthenticated: true }) }));
vi.mock("@/modules/dashboard/business-pulse", () => ({ BusinessPulse: () => <div>Business pulse</div> }));
// Recharts' ResponsiveContainer renders nothing at jsdom's zero width, so the
// chart (and its Tooltip) never mounts in tests. Mock the chart shell so the
// Tooltip formatter — a real formatting function — is exercised.
vi.mock("recharts", async (importOriginal) => {
  const actual = await importOriginal<typeof import("recharts")>();
  return {
    ...actual,
    ResponsiveContainer: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
    BarChart: ({ children }: { children: React.ReactNode }) => <div>{children}</div>,
    CartesianGrid: () => null,
    XAxis: () => null,
    YAxis: () => null,
    Bar: () => null,
    Tooltip: ({ formatter }: { formatter?: (value: unknown) => string }) => (
      <div>{formatter ? formatter(1000) : null}</div>
    ),
  };
});

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const stats = {
  total_users: 1200,
  active_users: 900,
  total_orders: 345,
  total_products: 67,
  total_revenue: 1250000,
  recent_activity: [],
  api_status: { status: "up", version: "2.4.0", uptime: 7200, response_time: 42 },
  monthly_revenue: [{ month: "Jan", revenue: 100000 }, { month: "Feb", revenue: 200000 }],
  orders_by_status: { pending: 3, paid: 8 },
  scope: { store_id: "s-1", channel_id: "c-1", currency: "USD" },
  freshness: { generated_at: "2026-06-01T10:00:00Z", max_age_seconds: 3600, status: "stale" as const },
  ranges: {
    today: { orders: 2, completed_orders: 1, revenue_minor: 500000, refunds_minor: 0, net_minor: 500000, aov_minor: 250000 },
    week: { orders: 12, completed_orders: 10, revenue_minor: 4200000, refunds_minor: 200000, net_minor: 4000000, aov_minor: 350000 },
  },
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

function goodImpl(path: string) {
  if (path === "/api/dashboard/stats") return body(stats);
  if (path === "/api/v2/admin/audit-logs") return body([]);
  return body({});
}

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  apiMock.get.mockImplementation(goodImpl);
});

afterEach(() => {
  cleanup();
});

describe("dashboard page gaps", () => {
  it("retries the dashboard after a stats error", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/dashboard/stats") return Promise.reject(Object.assign(new Error("down"), { status: 422 }));
      return goodImpl(path);
    });
    renderWithProviders(<DashboardPage />);
    expect(await screen.findByRole("alert")).toBeVisible();
    apiMock.get.mockImplementation(goodImpl);
    fireEvent.click(screen.getByRole("button", { name: /Try again/ }));
    expect(await screen.findByText("1,200")).toBeVisible();
    expect(screen.getByText("$12,500.00")).toBeVisible();
  });

  it("formats the monthly revenue tooltip value", async () => {
    renderWithProviders(<DashboardPage />);
    expect(await screen.findByText("1,200")).toBeVisible();
    // The mocked Tooltip invokes the formatter with Jan's converted revenue
    // (100000 minor -> 1000 major); the formatter must render $1,000.00.
    expect(await screen.findByText("$1,000.00")).toBeVisible();
  });
});
