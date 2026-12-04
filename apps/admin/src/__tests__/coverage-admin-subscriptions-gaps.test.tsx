import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import SubscriptionsPage from "@/app/(dashboard)/subscriptions/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn() }), usePathname: () => "/subscriptions" }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const summary = { active: 2, paused: 1, cancelled: 1, churn_rate: 0.3333, active_recurring_revenue: { USD: 4000 }, renewal_revenue: {}, payment_failure_queue: 1, privacy: { pii: false } };
const listRows = [{ id: "sub-1", plan_id: "plan-a", provider: "test", currency: "USD", amount_minor: 2000, interval: "month", interval_count: 1, state: "active", next_billing_at: "2026-11-01", latest_attempt_state: "failed", customer_ref: "abc123def456" }];
const detail = { id: "sub-1", plan_id: "plan-a", provider: "test", currency: "USD", amount_minor: 2000, interval: "month", interval_count: 1, state: "active", next_billing_at: "2026-11-01", latest_attempt_state: "failed", customer_ref: "abc123def456", renewals: [{ id: "att-1", state: "failed", currency: "USD", amount_minor: 2000, error_code: "payment_failed" }] };
const planRows = [{ id: "plan-1", name: "Monthly care", amount_minor: 1200, currency: "USD", interval: "monthly", interval_count: 1, trial_period: "weekly", trial_period_count: 7, state: "active", provider: "sandbox" }];

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  // isAuthenticated must stay false: useAuth() runs a live session query
  // (authService.me()) when true, and the mocked me() response would
  // overwrite the store user with a role-less object, tripping the
  // CapabilityGate. platform-subscriptions.test.tsx does the same.
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/subscriptions/summary") return ok(summary);
    if (path === "/api/v2/admin/subscription-plans") return ok(planRows);
    if (path === "/api/v2/admin/subscriptions") return Promise.resolve({ data: { data: listRows, meta: { page: 1, per_page: 25, total: 1, last_page: 1 } }, status: 200, headers: new Headers() });
    if (path === "/api/v2/admin/subscriptions/sub-1") return ok(detail);
    return ok({});
  });
  apiMock.post.mockResolvedValue(ok({ attempt_id: "att-1", state: "pending" }));
  apiMock.put.mockResolvedValue(ok(planRows[0]));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
});

async function openDetail() {
  renderWithProviders(<SubscriptionsPage />);
  await screen.findByText("sub-1");
  fireEvent.click(screen.getByRole("button", { name: "View context" }));
  await screen.findByText(/Subscription context: sub-1/);
}

async function openPlans() {
  renderWithProviders(<SubscriptionsPage />);
  fireEvent.click(screen.getByRole("tab", { name: "Plans" }));
  await screen.findByText("Monthly care");
}

describe("subscriptions page gaps", () => {
  it("switches back from the plans tab to the subscriptions tab", async () => {
    await openPlans();
    fireEvent.click(screen.getByRole("tab", { name: "Subscriptions" }));
    expect(await screen.findByText("sub-1")).toBeVisible();
  });

  it("forwards the search text and state filter to the list endpoint", async () => {
    renderWithProviders(<SubscriptionsPage />);
    await screen.findByText("sub-1");
    fireEvent.change(screen.getByLabelText("Search subscriptions"), { target: { value: "sub" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/subscriptions", expect.objectContaining({ params: expect.objectContaining({ q: "sub" }) })));
    fireEvent.change(screen.getByLabelText("Subscription state"), { target: { value: "paused" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/subscriptions", expect.objectContaining({ params: expect.objectContaining({ state: "paused" }) })));
  });

  it("shows a failed retry and retries it from the error state", async () => {
    await openDetail();
    apiMock.post.mockRejectedValueOnce(new Error("retry down"));
    fireEvent.click(screen.getByRole("button", { name: "Queue safe retry" }));
    const dialog = await screen.findByRole("dialog", { name: "Queue safe retry" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Queue retry" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });

  it("forwards the plan state filter to the plans endpoint", async () => {
    await openPlans();
    fireEvent.change(screen.getByLabelText("Plan state filter"), { target: { value: "disabled" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/subscription-plans", expect.objectContaining({ params: expect.objectContaining({ state: "disabled" }) })));
  });

  it("edits a plan through every dialog field and saves the update", async () => {
    await openPlans();
    fireEvent.click(screen.getByRole("button", { name: "Edit" }));
    const dialog = await screen.findByRole("dialog", { name: "Edit plan" });
    expect(within(dialog).getByLabelText("Plan name")).toHaveValue("Monthly care");
    expect(within(dialog).getByLabelText("Amount (minor units)")).toHaveValue(1200);
    fireEvent.change(within(dialog).getByLabelText("Currency"), { target: { value: "eur" } });
    fireEvent.change(within(dialog).getByLabelText("Interval"), { target: { value: "yearly" } });
    fireEvent.change(within(dialog).getByLabelText("Interval count"), { target: { value: "2" } });
    fireEvent.change(within(dialog).getByLabelText("Trial period"), { target: { value: "monthly" } });
    fireEvent.change(within(dialog).getByLabelText("Trial count"), { target: { value: "3" } });
    fireEvent.change(within(dialog).getByLabelText("Plan state"), { target: { value: "disabled" } });
    fireEvent.change(within(dialog).getByLabelText("Provider"), { target: { value: "stripe" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save plan" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/v2/admin/subscription-plans/plan-1",
      { name: "Monthly care", amount_minor: 1200, currency: "EUR", interval: "yearly", interval_count: 2, trial_period: "monthly", trial_period_count: 3, state: "disabled", provider: "stripe" },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit plan" })).toBeNull());
  });

  it("cancels the plan delete dialog without calling the endpoint", async () => {
    await openPlans();
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    const dialog = await screen.findByRole("dialog", { name: "Delete plan" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Delete plan" })).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();
  });
});
