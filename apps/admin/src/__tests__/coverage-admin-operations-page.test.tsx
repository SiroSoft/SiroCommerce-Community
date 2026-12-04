import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import OperationsPage from "@/app/(dashboard)/operations/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" }, isLoading: false, isAuthenticated: true }) }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

const operationRows = [
  { id: "job-1", kind: "job", label: "Export job", state: "failed", attempts: 2, last_error: "timeout", order_id: null, created_at: "2026-01-01" },
  { id: "notif-1", kind: "notification", label: "Payment email", state: "sending", attempts: 1, last_error: null, order_id: "o-1", created_at: "2026-01-01" },
  { id: "pay-1", kind: "payment", label: "Card capture", state: "succeeded", attempts: 1, last_error: null, order_id: "o-2", created_at: "2026-01-01" },
];

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/operations") return Promise.resolve({ data: { data: operationRows, meta: { page: 1, per_page: 25, total: 3, last_page: 1 } }, status: 200, headers: new Headers() });
    if (path === "/api/admin/ops-alerts") return body([{ kind: "refund_failures", state: "open", window_hours: 24, observed: 8, baseline_x100: 100, ratio_x100: 800, last_seen_at: "2026-01-01" }]);
    if (path === "/api/admin/ops/scheduled/run") return body({ expired_promotions: 2 });
    return body({});
  });
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/operations/job-1/retry") return body({ id: "job-1", state: "queued" });
    if (path === "/api/v2/admin/operations/notif-1/replay-notification") return body({ id: "notif-1", state: "queued" });
    if (path === "/api/admin/payments/reconcile") return body({ inspected: 3, resolved: 2, unknown: 0 });
    if (path === "/api/admin/ops/scheduled/run?apply=true") return body({ expired_promotions: 2 });
    if (path === "/api/admin/ops-alerts/refund_failures/ack") return body({ ok: true });
    return body({});
  });
});

afterEach(() => {
  cleanup();
});

function operationsListCalls() {
  return apiMock.get.mock.calls.filter((args) => args[0] === "/api/v2/admin/operations").length;
}

async function openRetryConfirm() {
  renderWithProviders(<OperationsPage />);
  await screen.findByText("Export job");
  fireEvent.click(screen.getByRole("button", { name: /Retry/ }));
  return screen.findByRole("dialog", { name: "Retry operation job" });
}

describe("operations page coverage", () => {
  it("reports a failed job retry and retries the list from the mutation error", async () => {
    const dialog = await openRetryConfirm();
    apiMock.post.mockRejectedValueOnce(new Error("retry down"));
    fireEvent.click(within(await dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("Retry was not accepted. Refresh before retrying.")).toBeVisible();
    // The mutation-error ApiState offers a list retry.
    const before = operationsListCalls();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(operationsListCalls()).toBeGreaterThan(before));
    expect(await screen.findByText("Export job")).toBeVisible();
  });

  it("reports a failed notification replay", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Payment email");
    fireEvent.click(screen.getByRole("button", { name: /Replay/ }));
    const dialog = await screen.findByRole("dialog", { name: "Replay notification" });
    apiMock.post.mockRejectedValueOnce(new Error("replay down"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("Replay was not accepted. Refresh before retrying.")).toBeVisible();
  });

  it("reports a non-Error reconciliation failure with the generic message", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Export job");
    apiMock.post.mockRejectedValueOnce("nope");
    fireEvent.click(screen.getByRole("button", { name: "Inspect payments" }));
    expect(await screen.findByText("Reconciliation was not accepted.")).toBeVisible();
  });

  it("reports a non-Error scheduled dry-run failure with the generic message", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Export job");
    apiMock.get.mockRejectedValueOnce("boom");
    fireEvent.click(screen.getByRole("button", { name: "Dry-run" }));
    expect(await screen.findByText("Scheduled run failed")).toBeVisible();
  });

  it("filters by search, kind and state", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Export job");
    fireEvent.change(screen.getByLabelText("Search operations"), { target: { value: "job" } });
    expect(screen.getByLabelText("Search operations")).toHaveValue("job");
    fireEvent.change(screen.getByLabelText("Operation kind"), { target: { value: "job" } });
    expect(screen.getByLabelText("Operation kind")).toHaveValue("job");
    fireEvent.change(screen.getByLabelText("Operation state"), { target: { value: "failed" } });
    expect(screen.getByLabelText("Operation state")).toHaveValue("failed");
    await waitFor(() => expect(operationsListCalls()).toBeGreaterThan(1));
    expect(await screen.findByText("Export job")).toBeInTheDocument();
  });

  it("retries the list load from the query error state", async () => {
    apiMock.get.mockRejectedValueOnce(new Error("list down"));
    renderWithProviders(<OperationsPage />);
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Export job")).toBeVisible();
  });

  it("cancels the retry confirmation without retrying", async () => {
    const dialog = await openRetryConfirm();
    fireEvent.click(within(await dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Retry operation job" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith(
      "/api/v2/admin/operations/job-1/retry",
      expect.anything(),
      expect.anything(),
    );
  });

  it("shows the alerts error state and recovers on retry", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Export job");
    apiMock.get.mockRejectedValueOnce(new Error("alerts down"));
    fireEvent.click(screen.getByRole("button", { name: "Load alerts" }));
    expect(await screen.findByText("Unavailable.")).toBeVisible();
    // The alerts card renders above the table, so its Retry is first.
    fireEvent.click(screen.getAllByRole("button", { name: "Retry" })[0]);
    expect(await screen.findByText(/refund failures/)).toBeVisible();
  });

  it("reports a failed alert acknowledgement", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Export job");
    fireEvent.click(screen.getByRole("button", { name: "Load alerts" }));
    expect(await screen.findByText(/refund failures/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Acknowledge" }));
    const dialog = await screen.findByRole("dialog", { name: "Acknowledge anomaly alert" });
    apiMock.post.mockRejectedValueOnce(new Error("ack down"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("Unavailable.")).toBeVisible();
  });

  it("cancels the alert acknowledgement without acknowledging", async () => {
    renderWithProviders(<OperationsPage />);
    await screen.findByText("Export job");
    fireEvent.click(screen.getByRole("button", { name: "Load alerts" }));
    expect(await screen.findByText(/refund failures/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Acknowledge" }));
    const dialog = await screen.findByRole("dialog", { name: "Acknowledge anomaly alert" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Acknowledge anomaly alert" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith(
      "/api/admin/ops-alerts/refund_failures/ack",
      expect.anything(),
    );
  });
});
