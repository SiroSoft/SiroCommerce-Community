import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import InventoryRoute from "@/app/(dashboard)/inventory/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" }, login: vi.fn(), isLoginPending: false, loginError: null, isLoading: false }) }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const inventory = { variant_id: "sku-1", source_id: "main", on_hand: 10, reserved: 2, available: 8 };
const sources = [
  { source_id: "main", on_hand: 10, reserved: 2, available: 8 },
  { source_id: "store-2", on_hand: 4, reserved: 0, available: 4 },
];
const nonRetryable = () => Object.assign(new Error("inventory down"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" }, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/inventory/sku-1") return ok(inventory);
    if (path === "/api/admin/inventory/sku-1/sources") return ok(sources);
    if (path === "/api/admin/stock-alerts") return ok([{ id: "a-1", product_id: "prod-1", type: "back_in_stock", target_price_minor: 1999, state: "active" }]);
    if (path === "/api/admin/replenishment-hints?low_only=1") return ok([{ variant_id: "sku-1", sold_7: 3, sold_30: 10, available: 2, days_of_cover: 4, suggested_qty: 5 }]);
    return ok({ data: [], meta: {} });
  });
  apiMock.put.mockImplementation(() => ok(inventory));
  apiMock.post.mockImplementation(() => ok({ ok: true }));
});

afterEach(() => {
  cleanup();
});

async function loadVariant(variant = "sku-1") {
  renderWithProviders(<InventoryRoute />);
  fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: variant } });
  await screen.findByText("sku-1");
}

describe("inventory page gaps", () => {
  it("shows the invariant alert when available disagrees with on-hand minus reserved", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return ok({ ...inventory, available: 5 });
      if (path === "/api/admin/inventory/sku-1/sources") return ok(sources);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<InventoryRoute />);
    fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: "sku-1" } });
    expect(await screen.findByText(/violates the on-hand and reserved invariant/i)).toBeVisible();
  });

  it("shows the inventory error state and retries", async () => {
    renderWithProviders(<InventoryRoute />);
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return Promise.reject(nonRetryable());
      if (path === "/api/admin/inventory/sku-1/sources") return ok(sources);
      return ok({ data: [], meta: {} });
    });
    fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: "sku-1" } });
    expect(await screen.findByText("Not found")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return ok(inventory);
      if (path === "/api/admin/inventory/sku-1/sources") return ok(sources);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("sku-1")).toBeVisible();
  });

  it("shows the sources error state and the empty sources state", async () => {
    renderWithProviders(<InventoryRoute />);
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return ok(inventory);
      if (path === "/api/admin/inventory/sku-1/sources") return Promise.reject(nonRetryable());
      return ok({ data: [], meta: {} });
    });
    fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: "sku-1" } });
    await screen.findByText("sku-1");
    expect(await screen.findByText("Not found")).toBeVisible();

    cleanup();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return ok(inventory);
      if (path === "/api/admin/inventory/sku-1/sources") return ok([]);
      return ok({ data: [], meta: {} });
    });
    await loadVariant();
    expect(await screen.findByText(/No stock rows for this variant/)).toBeVisible();
  });

  it("retries the sources load after an error", async () => {
    renderWithProviders(<InventoryRoute />);
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return ok(inventory);
      if (path === "/api/admin/inventory/sku-1/sources") return Promise.reject(nonRetryable());
      return ok({ data: [], meta: {} });
    });
    fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: "sku-1" } });
    await screen.findByText("sku-1");
    expect(await screen.findByText("Not found")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/inventory/sku-1") return ok(inventory);
      if (path === "/api/admin/inventory/sku-1/sources") return ok(sources);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("store-2")).toBeVisible();
  });

  it("transfers stock after confirmation and reports success", async () => {
    await loadVariant();
    expect(screen.getByText("store-2")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Source ID"), { target: { value: "main" } });
    fireEvent.change(screen.getByLabelText("Destination source ID"), { target: { value: "store-2" } });
    fireEvent.change(screen.getByLabelText("Transfer quantity"), { target: { value: "3" } });
    fireEvent.click(screen.getByRole("button", { name: "Transfer stock" }));
    const dialog = await screen.findByRole("dialog", { name: "Transfer inventory" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/inventory/sku-1/transfer",
      { from_source_id: "main", to_source_id: "store-2", qty: 3 },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    expect(await screen.findByText(/Transfer accepted/)).toBeVisible();
  });

  it("reports a failed transfer and retries it", async () => {
    await loadVariant();
    apiMock.post.mockRejectedValueOnce(nonRetryable());
    fireEvent.change(screen.getByLabelText("Source ID"), { target: { value: "main" } });
    fireEvent.change(screen.getByLabelText("Destination source ID"), { target: { value: "store-2" } });
    fireEvent.change(screen.getByLabelText("Transfer quantity"), { target: { value: "2" } });
    fireEvent.click(screen.getByRole("button", { name: "Transfer stock" }));
    const dialog = await screen.findByRole("dialog", { name: "Transfer inventory" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    expect(await screen.findByText(/Transfer accepted/)).toBeVisible();
  });

  it("loads stock alerts with rows, and recovers from an error", async () => {
    renderWithProviders(<InventoryRoute />);
    fireEvent.click(screen.getByRole("button", { name: "Load alerts" }));
    expect(await screen.findByText(/prod-1 · back in stock ≤ 19.99/)).toBeVisible();
    expect(screen.getByText("Product alerts (1)")).toBeVisible();

    cleanup();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/stock-alerts") return Promise.reject(new Error("alerts down"));
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<InventoryRoute />);
    fireEvent.click(screen.getByRole("button", { name: "Load alerts" }));
    expect(await screen.findByText("Unavailable.")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/stock-alerts") return ok([]);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Retry" }));
    expect(await screen.findByText("No alerts yet.")).toBeVisible();
  });

  it("loads replenishment hints with rows, and recovers from an error", async () => {
    renderWithProviders(<InventoryRoute />);
    fireEvent.click(screen.getByRole("button", { name: "Load hints" }));
    expect(await screen.findByText(/sku-1 · 10\/30d · 4d cover/)).toBeVisible();
    expect(screen.getByText("+5")).toBeVisible();

    cleanup();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/replenishment-hints?low_only=1") return Promise.reject(new Error("hints down"));
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<InventoryRoute />);
    fireEvent.click(screen.getByRole("button", { name: "Load hints" }));
    expect(await screen.findByText("Unavailable.")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/replenishment-hints?low_only=1") return ok([]);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Retry" }));
    expect(await screen.findByText(/Stock covers demand/)).toBeVisible();
  });

  it("cancels an inventory transfer without posting", async () => {
    await loadVariant();
    expect(screen.getByText("store-2")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Source ID"), { target: { value: "main" } });
    fireEvent.change(screen.getByLabelText("Destination source ID"), { target: { value: "store-2" } });
    fireEvent.change(screen.getByLabelText("Transfer quantity"), { target: { value: "3" } });
    fireEvent.click(screen.getByRole("button", { name: "Transfer stock" }));
    const dialog = await screen.findByRole("dialog", { name: "Transfer inventory" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Transfer inventory" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalled();
  });
});
