import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import CommercePage from "@/app/(dashboard)/commerce/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" }, isLoading: false, isAuthenticated: true }) }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const coupon = { id: "c-1", code: "WELCOME10", rules: JSON.stringify({ type: "percent", value: 10, exclusive: false, usage_limit: 5 }), state: "active" };

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

function defaultGet(path: string) {
  if (path === "/api/v2/catalog/product-types") return body([{ id: "pt-1", name: "Physical" }]);
  if (path === "/api/v2/catalog/brands") return body([{ id: "b-1", name: "Acme" }]);
  if (path === "/api/v2/catalog/categories") return body([{ id: "cat-1", name: "Home" }]);
  if (path === "/api/v2/catalog/tags") return body([{ id: "tg-1", name: "New" }]);
  if (path === "/api/admin/coupons") return body([coupon]);
  if (path === "/api/admin/promotion-decisions/audit") return body([{ id: "d-1", code: "WELCOME10", decided_at: "2026-01-01" }]);
  if (path === "/api/admin/coupons/c-1/versions") return body([{ id: "v-1", version: 2 }]);
  if (path === "/api/admin/coupons/c-1/usage") return body({ uses: 3, orders: 2 });
  if (path === "/api/admin/coupons/pnl") return body([{ coupon_id: "c-1", code: "WELCOME10", uses: 3, orders: 2, revenue_minor: 500000, discount_minor: 50000, net_minor: 450000, currency: "VND" }]);
  if (path === "/api/admin/stores") return body([{ id: "st-1", name: "Main store", status: "active" }]);
  if (path === "/api/admin/stores/st-1/channels") return body([{ id: "ch-1", name: "Web" }]);
  if (path === "/api/admin/analytics/events") return body([{ id: "e-1", name: "order.created", created_at: "2026-01-01" }]);
  if (path === "/api/v2/admin/notification-events") return body([{ id: "n-1", event_name: "order.paid", state: "sent", created_at: "2026-01-01" }]);
  if (path === "/api/v2/admin/vendors") return body([{ id: "vendor-1", name: "Acme Supply", status: "active" }]);
  if (path === "/api/v2/admin/commissions") return body([{ id: "com-1", gross_minor: 5000, currency: "USD" }]);
  if (path === "/api/v2/admin/seller-orders") return body([{ id: "so-1", order_id: "o-1", state: "paid" }]);
  if (path === "/api/v2/admin/audit-logs") return body([{ id: "a-1", action: "product.updated", created_at: "2026-01-01", actor: "ada" }]);
  if (path === "/api/v2/admin/products/p-1/versions") return body([{ id: "pv-1", version: 4, status: "draft" }]);
  if (path === "/api/v2/admin/jobs/j-1") return body({ id: "j-1", state: "failed" });
  if (path === "/api/v2/admin/exports/exp-1") return body({ id: "exp-1", state: "completed" });
  return body({});
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => defaultGet(path));
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/admin/coupons") return body({ id: "c-2", code: "NEW10" });
    if (path === "/api/admin/coupons/bulk") return body({ created: 3 });
    if (path === "/api/admin/coupons/c-1/disable") return body(null);
    if (path === "/api/admin/coupons/c-1/enable") return body(null);
    if (path === "/api/promotions/preview") return body({ discount_minor: 10000 });
    if (path === "/api/v2/admin/vendors") return body({ id: "vendor-2" });
    if (path === "/api/v2/admin/jobs") return body({ id: "j-2" });
    if (path === "/api/v2/admin/catalog/imports") return body({ id: "imp-1" });
    if (path === "/api/v2/admin/exports") return body({ id: "exp-1" });
    if (path === "/api/v2/admin/exports/exp-1/retry") return body({ id: "exp-1" });
    if (path === "/api/v2/admin/warehouses/reservations") return body({ id: "rsv-1" });
    return body({ id: "op-1" });
  });
  apiMock.put.mockImplementation((path: string) => {
    if (path === "/api/admin/products/p-1") return body({ id: "p-1", status: "published" });
    return body({ id: "put-1" });
  });
});

afterEach(() => {
  cleanup();
});

function goToTab(name: string) {
  fireEvent.click(screen.getByRole("tab", { name }));
}

async function openPromotions() {
  renderWithProviders(<CommercePage />);
  await screen.findByText("Physical");
  goToTab("Promotions");
  // WELCOME10 appears both in the coupon list and the promotion-decision audit.
  await screen.findAllByText("WELCOME10");
}

function postedCouponRules() {
  const call = apiMock.post.mock.calls.find((args) => args[0] === "/api/admin/coupons");
  expect(call).toBeDefined();
  return JSON.parse((call![1] as { rules: string }).rules) as Record<string, unknown>;
}

describe("commerce page coverage", () => {
  it("loads coupons from a nested data envelope", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/coupons") return Promise.resolve({ data: { data: { data: [coupon] } }, status: 200, headers: new Headers() });
      return defaultGet(path);
    });
    await openPromotions();
    expect(screen.getAllByText("WELCOME10").length).toBeGreaterThan(0);
  });

  it("clears the coupon list when the payload is unusable", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/coupons") return Promise.resolve({ data: { data: { foo: 1 } }, status: 200, headers: new Headers() });
      return defaultGet(path);
    });
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Promotions");
    expect(await screen.findByText("No coupons found.")).toBeInTheDocument();
  });

  it("fills every coupon form field and creates with item scope and product ids", async () => {
    await openPromotions();
    fireEvent.change(screen.getByLabelText("Code *"), { target: { value: "combo1" } });
    fireEvent.change(screen.getByLabelText("Type"), { target: { value: "buy_x_get_y" } });
    fireEvent.change(screen.getByLabelText("Buy variant IDs (comma-separated) *"), { target: { value: "v1, v2" } });
    fireEvent.change(screen.getByLabelText("Buy qty (X)"), { target: { value: "2" } });
    fireEvent.change(screen.getByLabelText("Gift variant IDs (comma-separated) *"), { target: { value: "v3" } });
    fireEvent.change(screen.getByLabelText("Gift qty (Y)"), { target: { value: "3" } });
    fireEvent.change(screen.getByLabelText("Currency"), { target: { value: "usd" } });
    fireEvent.change(screen.getByLabelText("Scope"), { target: { value: "item" } });
    fireEvent.change(screen.getByLabelText("Product IDs (comma-separated, for item scope)"), { target: { value: "prod_1, prod_2" } });
    fireEvent.change(screen.getByLabelText("Starts at"), { target: { value: "2026-01-01T00:00" } });
    fireEvent.change(screen.getByLabelText("Ends at"), { target: { value: "2026-02-01T00:00" } });
    fireEvent.change(screen.getByLabelText("Rate window (sec)"), { target: { value: "3600" } });
    fireEvent.change(screen.getByLabelText("Rate attempts"), { target: { value: "5" } });
    fireEvent.change(screen.getByLabelText("Pattern"), { target: { value: "BULK{0000}" } });
    fireEvent.change(screen.getByLabelText("Count (1-1000)"), { target: { value: "3" } });
    fireEvent.change(screen.getByLabelText("Start"), { target: { value: "1" } });
    fireEvent.change(screen.getByLabelText("Preview subtotal (minor)"), { target: { value: "250000" } });
    fireEvent.click(screen.getByRole("button", { name: "Create coupon" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/coupons",
      expect.objectContaining({ code: "COMBO1" }),
      expect.any(Object),
    ));
    expect(postedCouponRules()).toMatchObject({
      type: "buy_x_get_y",
      buy_variant_ids: ["v1", "v2"],
      buy_qty: 2,
      get_qty: 3,
      currency: "USD",
      scope: "item",
      product_ids: ["prod_1", "prod_2"],
      rate_limit_window_seconds: 3600,
      rate_limit_attempts: 5,
    });
  });

  it("uses valid advanced JSON instead of the form fields", async () => {
    await openPromotions();
    fireEvent.change(screen.getByLabelText("Code *"), { target: { value: "adv1" } });
    fireEvent.click(screen.getByRole("button", { name: "Advanced JSON" }));
    fireEvent.change(screen.getByLabelText("Advanced rules JSON (overrides form when valid)"), {
      target: { value: '{"type":"percent","value":15,"exclusive":true}' },
    });
    fireEvent.click(screen.getByRole("button", { name: "Create coupon" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/coupons",
      expect.objectContaining({ code: "ADV1" }),
      expect.any(Object),
    ));
    expect(postedCouponRules()).toEqual({ type: "percent", value: 15, exclusive: true });
  });

  it("switches the promotion view to price rules and back", async () => {
    await openPromotions();
    fireEvent.click(screen.getByRole("tab", { name: "Price rules" }));
    expect(await screen.findByRole("button", { name: "New rule" })).toBeInTheDocument();
    expect(screen.queryByText("Coupon form builder")).toBeNull();
    fireEvent.click(screen.getByRole("tab", { name: "Coupons" }));
    expect(await screen.findByText("Coupon form builder")).toBeInTheDocument();
  });

  it("shows the lifecycle error and its retry is a no-op", async () => {
    apiMock.put.mockRejectedValueOnce(new Error("lifecycle down"));
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Lifecycle");
    fireEvent.change(screen.getByLabelText("Product ID"), { target: { value: "p-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Update lifecycle" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(screen.getByText("Something went wrong")).toBeVisible();
  });

  it("sets the default store and channel", async () => {
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Sites");
    await screen.findByText("Main store");
    await screen.findByText("Web");
    const defaults = screen.getAllByRole("button", { name: "Set as default" });
    expect(defaults).toHaveLength(2);
    fireEvent.click(defaults[0]);
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/stores/st-1/default", {}));
    fireEvent.click(screen.getAllByRole("button", { name: "Set as default" })[1]);
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/channels/ch-1/default", {}));
  });

  it("edits reservation fields and cancels the reservation confirmation", async () => {
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Operations");
    expect(await screen.findByText("Reservations and transfers")).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Qty"), { target: { value: "5" } });
    fireEvent.change(screen.getByLabelText("Reservation ID"), { target: { value: "rsv-9" } });
    fireEvent.change(screen.getByLabelText("Variant"), { target: { value: "v-1" } });
    fireEvent.change(screen.getByLabelText("Cart ID"), { target: { value: "cart-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Reserve" }));
    const dialog = await screen.findByRole("dialog", { name: "Create reservation" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create reservation" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith(
      expect.stringContaining("/warehouses/reservations"),
      expect.anything(),
      expect.anything(),
    );
  });

  it("cancels the vendor onboarding confirmation", async () => {
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Vendors");
    await screen.findByText("Acme Supply");
    fireEvent.change(screen.getByLabelText("Code"), { target: { value: "acme-2" } });
    fireEvent.change(screen.getByLabelText("Name"), { target: { value: "Acme Two" } });
    fireEvent.click(screen.getByRole("button", { name: "Onboard" }));
    const dialog = await screen.findByRole("dialog", { name: "Onboard vendor" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Onboard vendor" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/v2/admin/vendors", expect.anything(), expect.anything());
  });

  it("edits job fields and cancels the enqueue confirmation", async () => {
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Jobs");
    expect(await screen.findByText("Enqueue job")).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Job name"), { target: { value: "cleanup" } });
    fireEvent.change(screen.getByLabelText("Job action"), { target: { value: "retry" } });
    fireEvent.click(screen.getByRole("button", { name: "Enqueue" }));
    const dialog = await screen.findByRole("dialog", { name: "Enqueue job" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Enqueue job" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/v2/admin/jobs", expect.anything(), expect.anything());
  });

  it("reports a non-Error job failure with the generic message", async () => {
    apiMock.post.mockRejectedValueOnce("boom");
    renderWithProviders(<CommercePage />);
    await screen.findByText("Physical");
    goToTab("Jobs");
    expect(await screen.findByText("Enqueue job")).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Job name"), { target: { value: "cleanup" } });
    fireEvent.click(screen.getByRole("button", { name: "Enqueue" }));
    const dialog = await screen.findByRole("dialog", { name: "Enqueue job" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("The request was not accepted.")).toBeInTheDocument();
  });
});
