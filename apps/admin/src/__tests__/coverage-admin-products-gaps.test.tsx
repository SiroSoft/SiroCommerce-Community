import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { Toaster } from "@/components/ui/toast";
import ProductsPage from "@/app/(dashboard)/products/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => "/products" }));
vi.mock("@/hooks/use-categories", () => ({
  useCategories: () => ({ categories: [{ id: 1, name: "Shoes" }, { id: 2, name: "Hats" }] }),
}));
vi.mock("@/hooks/use-vendors", () => ({
  useVendors: () => ({ vendors: [{ id: "v-1", name: "North Loom" }] }),
}));
vi.mock("@/hooks/use-subscription-plans", () => ({
  useSubscriptionPlans: () => ({
    plans: [{ id: "plan-1", name: "Monthly care", amount_minor: 1200, currency: "USD", interval_count: 1, interval: "monthly" }],
    isLoading: false,
  }),
}));
// TipTap does not process synthetic input in jsdom; drive the form's
// description through a plain textarea like the post-form test does.
vi.mock("@/components/ui/rich-text-editor", () => ({
  RichTextEditor: ({ value, onChange, disabled }: { value: string; onChange: (html: string) => void; disabled?: boolean }) => (
    <textarea
      aria-label="Description editor"
      value={value === "<p></p>" ? "" : value.replace(/^<p>|<\/p>$/g, "")}
      disabled={disabled}
      onChange={(e) => onChange(e.target.value ? `<p>${e.target.value}</p>` : "<p></p>")}
    />
  ),
}));
const downloadCsvMock = vi.hoisted(() => vi.fn());
vi.mock("@/lib/csv", () => ({ downloadCsv: downloadCsvMock }));
const xlsxMock = vi.hoisted(() => ({
  writeFile: vi.fn(),
  utils: { aoa_to_sheet: vi.fn(() => ({})), book_new: vi.fn(() => ({})), book_append_sheet: vi.fn() },
}));
vi.mock("xlsx", () => ({ default: xlsxMock, ...xlsxMock }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const p1 = { id: 7, name: "Widget", sku: "W-1", price: 100, stock: 5, stock_min: 2, is_active: true, status: "published", created_at: "2026-09-23T10:00:00Z", vendor: { id: "v-1", name: "North Loom" } };
const p2 = { id: 8, name: "Gadget", sku: "G-1", price: 50, stock: 0, stock_min: null, is_active: false, status: "archived", created_at: "2026-09-24T10:00:00Z", vendor: null };
const nonRetryable = () => Object.assign(new Error("products down"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider><Toaster />{ui}</I18nProvider></QueryClientProvider>);
}

function listEnvelope(products: unknown[], page = 1, lastPage = 1) {
  return Promise.resolve({ data: { data: products, meta: { page, per_page: 10, total: products.length, last_page: lastPage } }, status: 200, headers: new Headers() });
}

beforeEach(() => {
  vi.clearAllMocks();
  window.HTMLElement.prototype.scrollIntoView = () => {};
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
    if (path === "/api/admin/products") {
      if (Number(options?.params?.per_page) === 100) return listEnvelope([p1, p2]);
      const page = Number(options?.params?.page ?? 1);
      return listEnvelope(page === 1 ? [p1, p2] : [p2], page, 2);
    }
    if (path === "/api/categories") return ok([{ id: 1, name: "Shoes" }, { id: 2, name: "Hats" }]);
    if (path === "/api/v2/admin/saved-filters") return ok([]);
    return ok({ data: [], meta: {} });
  });
  apiMock.post.mockImplementation((path: string) => {
    if (path.endsWith("/lifecycle")) return ok({ ...p1, status: "archived" });
    return ok({ ...p1, id: 9 });
  });
  apiMock.put.mockResolvedValue(ok(p1));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

async function renderPage() {
  renderWithProviders(<ProductsPage />);
  expect(await screen.findByText("Widget")).toBeVisible();
}

describe("products page gaps", () => {
  it("edits a product through the table and closes the pristine dialog with Escape", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Edit Widget" }));
    const dialog = await screen.findByRole("dialog", { name: "Edit Product" });
    expect(within(dialog).getByLabelText("Name *")).toHaveValue("Widget");
    fireEvent.keyDown(dialog, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Product" })).toBeNull());
  });

  it("deletes a product after confirmation and cancels the dialog too", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Delete Widget" }));
    const dialog = await screen.findByRole("alertdialog");
    fireEvent.keyDown(dialog, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Delete Widget" }));
    const confirmDialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(apiMock.delete).toHaveBeenCalledWith("/api/admin/products/7", expect.objectContaining({ idempotencyKey: expect.any(String) })));
  });

  it("archives a product, reports a failed lifecycle change, and retries it", async () => {
    await renderPage();
    apiMock.post.mockRejectedValueOnce(new Error("lifecycle down"));
    fireEvent.click(screen.getByRole("button", { name: "Archive Widget" }));
    const dialog = await screen.findByRole("dialog", { name: "Archive product" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Archive" }));
    expect(await screen.findByText(/The lifecycle change was not accepted/)).toBeVisible();
    expect(screen.getByRole("button", { name: "Retry lifecycle change" })).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Retry lifecycle change" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(screen.queryByRole("button", { name: "Retry lifecycle change" })).toBeNull());
    expect(await screen.findByText("Product archived")).toBeVisible();
  });

  it("restores an archived product", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Restore Gadget" }));
    const dialog = await screen.findByRole("dialog", { name: "Restore product" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Restore" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/products/8/lifecycle", { state: "draft", version: undefined }, expect.objectContaining({ idempotencyKey: expect.any(String) })));
  });

  it("shows the table error, retries, and restores focus to the region", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/products") return Promise.reject(nonRetryable());
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<ProductsPage />);
    expect(await screen.findByText("products down")).toBeVisible();
    apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
      if (path === "/api/admin/products") return listEnvelope([p1, p2]);
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Widget")).toBeVisible();
    await waitFor(() => expect(document.activeElement?.getAttribute("aria-label")).toBe("Products"));
  });

  it("changes the page size and jumps to page 2", async () => {
    await renderPage();
    fireEvent.change(screen.getByLabelText("Rows per page"), { target: { value: "20" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/products", expect.objectContaining({ params: expect.objectContaining({ per_page: 20, page: 1 }) })));
    fireEvent.change(await screen.findByLabelText("Go to page"), { target: { value: "2" } });
    fireEvent.click(screen.getByRole("button", { name: "Go" }));
    expect(await screen.findByText("Gadget")).toBeVisible();
  });

  it("forwards the status, category and price filters", async () => {
    await renderPage();
    fireEvent.change(screen.getByLabelText("Filter by product lifecycle"), { target: { value: "draft" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/products", expect.objectContaining({ params: expect.objectContaining({ status: "draft" }) })));
    fireEvent.change(screen.getByLabelText("Filter by category"), { target: { value: "1" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/products", expect.objectContaining({ params: expect.objectContaining({ category_id: "1" }) })));
    fireEvent.change(screen.getByLabelText("Minimum price"), { target: { value: "10" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/products", expect.objectContaining({ params: expect.objectContaining({ min_price: 10 }) })));
    fireEvent.change(screen.getByLabelText("Maximum price"), { target: { value: "100" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/products", expect.objectContaining({ params: expect.objectContaining({ max_price: 100 }) })));
  });

  it("opens the create dialog from the empty state", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/products") return listEnvelope([]);
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<ProductsPage />);
    expect(await screen.findByText(/No products match the current filters/)).toBeVisible();
    const buttons = screen.getAllByRole("button", { name: "Create Product" });
    expect(buttons).toHaveLength(2);
    fireEvent.click(buttons[1]!);
    expect(await screen.findByRole("dialog", { name: "Create Product" })).toBeInTheDocument();
  });

  it("creates a product through every form field", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Create Product" }));
    const dialog = await screen.findByRole("dialog", { name: "Create Product" });
    fireEvent.change(within(dialog).getByLabelText("Name *"), { target: { value: "New Widget" } });
    fireEvent.change(within(dialog).getByLabelText("SKU *"), { target: { value: "NW-1" } });
    fireEvent.change(within(dialog).getByLabelText("Price *"), { target: { value: "25" } });
    fireEvent.change(within(dialog).getByLabelText("Description editor"), { target: { value: "A fine widget" } });
    // Radix Select triggers carry no accessible name (placeholder text is
    // not exposed), so address them by DOM order: category, vendor, min tier.
    const combos = within(dialog).getAllByRole("combobox");
    expect(combos).toHaveLength(3);
    fireEvent.click(combos[0]!);
    fireEvent.click(await screen.findByRole("option", { name: "Shoes" }));
    fireEvent.click(combos[1]!);
    fireEvent.click(await screen.findByRole("option", { name: "North Loom" }));
    fireEvent.click(combos[2]!);
    fireEvent.click(await screen.findByRole("option", { name: "bronze+" }));
    const switches = within(dialog).getAllByRole("switch");
    expect(switches).toHaveLength(3);
    switches.forEach((s) => fireEvent.click(s));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/products",
      expect.objectContaining({ name: "New Widget", sku: "NW-1", price: 25, description: "<p>A fine widget</p>", category_id: "1", vendor_id: "v-1", min_tier: "bronze", is_active: false, is_featured: true, is_preorder: true }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Product" })).toBeNull());
  });

  it("guards a dirty form against closing and discards on confirmation", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Create Product" }));
    const dialog = await screen.findByRole("dialog", { name: "Create Product" });
    fireEvent.change(within(dialog).getByLabelText("Name *"), { target: { value: "Dirty" } });
    fireEvent.keyDown(dialog, { key: "Escape" });
    const confirmDialog = await screen.findByRole("dialog", { name: "Discard unsaved changes?" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull());
    expect(screen.getByRole("dialog", { name: "Create Product" })).toBeInTheDocument();
    fireEvent.pointerDown(document.body);
    expect(screen.getByRole("dialog", { name: "Create Product" })).toBeInTheDocument();
    fireEvent.keyDown(dialog, { key: "Escape" });
    const confirmAgain = await screen.findByRole("dialog", { name: "Discard unsaved changes?" });
    fireEvent.click(within(confirmAgain).getByRole("button", { name: "Discard" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Product" })).toBeNull());
  });

  it("reports an XLSX export failure", async () => {
    apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
      if (path === "/api/admin/products") {
        if (Number(options?.params?.per_page) === 100) return Promise.reject(new Error("export down"));
        return listEnvelope([p1, p2]);
      }
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Export XLSX" }));
    expect(await screen.findByText("Export failed")).toBeVisible();
  });

  it("reports an export-selected failure", async () => {
    apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
      if (path === "/api/admin/products") {
        if (Number(options?.params?.per_page) === 100) return Promise.reject(new Error("export down"));
        return listEnvelope([p1, p2]);
      }
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    await renderPage();
    fireEvent.click(screen.getByRole("checkbox", { name: "Select Widget" }));
    expect(await screen.findByText("1 selected")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Export selected" }));
    expect(await screen.findByText("Export failed")).toBeVisible();
  });
});
