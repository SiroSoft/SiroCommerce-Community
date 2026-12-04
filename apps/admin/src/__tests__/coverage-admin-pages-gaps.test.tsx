import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import UsersPage from "@/app/(dashboard)/users/page";
import NewUserPage from "@/app/(dashboard)/users/new/page";
import VendorsPage from "@/app/(dashboard)/vendors/page";
import ThemeCatalogPage from "@/app/(dashboard)/storefront/themes/page";
import SubscriptionsPage from "@/app/(dashboard)/subscriptions/page";
import { OrderActionDrawer } from "@/modules/orders/components/order-action-drawer";
import type { EcosystemCatalogItem } from "@/services/storefront-theme.service";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
  useParams: () => ({ id: "1" }),
  usePathname: () => "/users",
}));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" }, login: vi.fn(), isLoginPending: false, loginError: null, isLoading: false }) }));
vi.mock("@/services/extensions.service", () => ({
  extensionsService: { views: vi.fn().mockResolvedValue([]) },
}));

const refundMocks = vi.hoisted(() => ({
  refund: { mutateAsync: vi.fn(async () => ({})) },
  refundRemaining: { mutateAsync: vi.fn(async () => ({})) },
  refundCredit: { mutateAsync: vi.fn(async () => ({})) },
}));
vi.mock("@/hooks/use-orders", () => ({
  useRefundOrder: () => refundMocks.refund,
  useRefundRemaining: () => refundMocks.refundRemaining,
  useRefundToCredit: () => refundMocks.refundCredit,
}));
const merchantServiceMock = vi.hoisted(() => ({ allocate: vi.fn(async () => ({})) }));
vi.mock("@/services/merchant.service", () => ({
  merchantService: merchantServiceMock,
  idempotencyKey: () => "idem-1",
}));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const envelope = (body: unknown) => Promise.resolve({ data: body, status: 200, headers: new Headers() });

const user = { id: 1, name: "Ada Admin", email: "ada@example.test", role: "admin", status: "active", created_at: "2026-09-23T10:00:00Z" };
const vendor = { id: "v-1", name: "North Loom", slug: "north-loom", status: "active", commission_bps: 500, contact_email: null, description: "Independent studio", products_count: 2, created_at: "2026-09-23T10:00:00Z" };
const inventory = { variant_id: "sku-1", source_id: "main", on_hand: 10, reserved: 2, available: 8 };
const sources = [
  { source_id: "main", on_hand: 10, reserved: 2, available: 8 },
  { source_id: "store-2", on_hand: 4, reserved: 0, available: 4 },
];
const summary = { active: 2, paused: 1, cancelled: 1, churn_rate: 0.3333, active_recurring_revenue: { USD: 4000 }, renewal_revenue: {}, payment_failure_queue: 1, privacy: { pii: false } };
const planRows = [{ id: "plan-1", name: "Monthly care", amount_minor: 1200, currency: "USD", interval: "monthly", interval_count: 1, trial_period: "weekly", trial_period_count: 7, state: "active", provider: "test" }];
const listRows = [{ id: "sub-1", plan_id: "plan-a", provider: "test", currency: "USD", amount_minor: 2000, interval: "month", interval_count: 1, state: "active", next_billing_at: "2026-11-01", latest_attempt_id: null, cancel_at_period_end: false }];

const catalogResponse = (items: EcosystemCatalogItem[]) => ({
  data: { data: { schema: "siro.ecosystem-catalog/1", generated_at: "2026-11-24T00:00:00Z", items } },
});
const updatesResponse = (items: EcosystemCatalogItem[]) => ({ data: { data: { items } } });
function themeItem(overrides: Partial<EcosystemCatalogItem> = {}): EcosystemCatalogItem {
  return {
    id: "siro/aurora", type: "theme", name: "Aurora", description: "Editorial theme for mixed catalogs.",
    vendor: "Siro", edition: "free", status: "published", latest_version: "1.0.0", installed_version: null,
    installed_state: "available", update_available: false, compatible: true, min_core: "^1.0",
    min_commerce: "^0.1", license_required: false, license_sku: null, license_status: "not_required",
    artifact_url: null, sha256: null, preview_url: "/themes/aurora/preview",
    changelog_url: "https://example.com/changelog", changelog: "Initial theme release.", tags: ["editorial"],
    ...overrides,
  } as EcosystemCatalogItem;
}

const order = {
  id: 42,
  items: [
    { id: 1, product_id: 10, product_name: "Widget", quantity: 2 },
    { id: 2, product_id: 11, product_name: "Gadget", quantity: 1 },
  ],
} as never;

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/users") return envelope({ data: [user], meta: { page: 1, per_page: 10, total: 1, last_page: 1 } });
    if (path === "/api/users/1") return ok(user);
    if (path === "/api/admin/vendors") return envelope({ data: [vendor], meta: { page: 1, per_page: 20, total: 1, last_page: 1 } });
    if (path === "/api/v2/admin/saved-filters") return ok([]);
    if (path === "/api/admin/ecosystem/updates") return Promise.resolve(updatesResponse([themeItem({ update_available: true, installed_version: "1.0.0", latest_version: "2.0.0" })]));
    if (path === "/api/admin/ecosystem/catalog") return Promise.resolve(catalogResponse([themeItem()]));
    if (path === "/api/v2/admin/subscriptions/summary") return ok(summary);
    if (path === "/api/v2/admin/subscription-plans") return ok(planRows);
    if (path === "/api/v2/admin/subscriptions") return Promise.resolve({ data: { data: listRows, meta: { page: 1, per_page: 25, total: 1, last_page: 1 } }, status: 200, headers: new Headers() });
    if (path === "/api/admin/inventory/sku-1") return ok(inventory);
    if (path === "/api/admin/inventory/sku-1/sources") return ok(sources);
    if (path === "/api/admin/stock-alerts") return ok([]);
    if (path === "/api/admin/replenishment-hints?low_only=1") return ok([]);
    return ok({});
  });
  apiMock.post.mockResolvedValue(ok({ id: "created" }));
  apiMock.put.mockResolvedValue(ok(user));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

describe("page gaps batch 2", () => {
  it("opens the create dialog from the users table", async () => {
    renderWithProviders(<UsersPage />);
    expect(await screen.findByText("Ada Admin")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Create User" }));
    expect(await screen.findByRole("dialog", { name: "Create User" })).toBeVisible();
  });

  it("cancels the new-user form and returns to the list", async () => {
    renderWithProviders(<NewUserPage />);
    expect(await screen.findByLabelText(/^Name/, { selector: "input" })).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(pushMock).toHaveBeenCalledWith("/users");
  });

  it("closes the vendor edit dialog with Escape without saving", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Edit North Loom" }));
    expect(await screen.findByRole("dialog")).toBeVisible();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
  });

  it("closes the vendor payouts dialog with Escape", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Manage payouts North Loom" }));
    expect(await screen.findByRole("dialog", { name: /payout/i })).toBeVisible();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: /payout/i })).toBeNull());
  });

  it("closes the updates-tab theme detail dialog with Escape", async () => {
    renderWithProviders(<ThemeCatalogPage />);
    await screen.findByText("Aurora");
    fireEvent.click(screen.getByRole("tab", { name: "Updates" }));
    const panel = await screen.findByRole("tabpanel", { name: "Updates" });
    expect(await within(panel).findByText("Aurora")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Aurora" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Aurora")).toBeInTheDocument();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(panel).toBeInTheDocument();
  });

  it("cancels plan editing without saving", async () => {
    renderWithProviders(<SubscriptionsPage />);
    fireEvent.click(screen.getByRole("tab", { name: "Plans" }));
    await screen.findByText("Monthly care");
    fireEvent.click(screen.getByRole("button", { name: "Edit" }));
    const dialog = await screen.findByRole("dialog", { name: "Edit plan" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit plan" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
  });

  it("types the invoice payment id and the shipment country in the order drawer", async () => {
    render(
      <OrderActionDrawer
        order={order} paymentId="pay-1" open onOpenChange={vi.fn()}
        canOperate canRefund onChanged={vi.fn()}
      />,
    );
    const paymentInput = screen.getByLabelText("Payment ID") as HTMLInputElement;
    fireEvent.change(paymentInput, { target: { value: "pay-9" } });
    expect(paymentInput.value).toBe("pay-9");
    fireEvent.click(screen.getByRole("tab", { name: "Shipment" }));
    const countryInput = screen.getByLabelText("Country") as HTMLInputElement;
    fireEvent.change(countryInput, { target: { value: "US" } });
    expect(countryInput.value).toBe("US");
  });
});
