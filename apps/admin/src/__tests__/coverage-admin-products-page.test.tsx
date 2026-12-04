import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ProductsPage from "@/app/(dashboard)/products/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

const listAllMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/products.service", () => ({
  productsService: {
    listAll: listAllMock,
    // Faithful to the real service: create posts /api/admin/products, update
    // puts /api/products/:id, bulk posts { ids: string[], patch }.
    create: (data: unknown, key: string) => apiMock.post("/api/admin/products", data, { idempotencyKey: key }),
    update: (id: number, data: unknown, key: string) => apiMock.put(`/api/products/${id}`, data, { idempotencyKey: key }),
    bulkUpdate: (ids: Array<string | number>, patch: unknown, key: string) =>
      apiMock.post("/api/admin/products/bulk", { ids: ids.map(String), patch }, { idempotencyKey: key })
        .then((res: { data: { data: unknown } }) => res.data.data),
  },
}));

const downloadCsvMock = vi.hoisted(() => vi.fn());
vi.mock("@/lib/csv", () => ({ downloadCsv: downloadCsvMock }));

const xlsxMock = vi.hoisted(() => ({
  writeFile: vi.fn(),
  utils: {
    aoa_to_sheet: vi.fn(() => ({})),
    book_new: vi.fn(() => ({})),
    book_append_sheet: vi.fn(),
  },
}));
vi.mock("xlsx", () => ({ default: xlsxMock, ...xlsxMock }));

vi.mock("@/hooks/use-categories", () => ({
  useCategories: () => ({ categories: [{ id: 1, name: "Shoes" }, { id: 1, name: "Shoes" }, { id: 2, name: "Hats" }] }),
}));

const tableProduct = { id: 7, name: "Widget", sku: "W-1", price: 100, stock: 5, status: "published" };
vi.mock("@/modules/products/components/product-table", () => ({
  ProductTable: ({ onEdit, onParamsChange, onSelectionChange }: {
    onEdit: (p: unknown) => void; onParamsChange: (p: Record<string, unknown>) => void; onSelectionChange: (ids: number[]) => void;
  }) => (
    <div data-testid="product-table-stub">
      <button type="button" onClick={() => onEdit(tableProduct)}>Edit stub product</button>
      <button type="button" onClick={() => onParamsChange({ page: 2, per_page: 25, sort: "name", order: "asc" })}>Change params</button>
      <button type="button" onClick={() => onSelectionChange([1, 2])}>Select two</button>
    </div>
  ),
}));
vi.mock("@/modules/products/components/product-form-dialog", () => ({
  ProductFormDialog: ({ open, onSubmit, onOpenChange }: {
    open: boolean; onSubmit: (data: unknown) => void; onOpenChange: (open: boolean) => void;
  }) => open ? (
    <div data-testid="product-form-dialog">
      <button type="button" onClick={() => onSubmit({ name: "New", sku: "N-1", price: 10 })}>Submit form</button>
      <button type="button" onClick={() => onOpenChange(false)}>Close form</button>
    </div>
  ) : null,
}));
vi.mock("@/modules/products/components/product-import-dialog", () => ({
  ProductImportDialog: ({ open }: { open: boolean }) => open ? <div data-testid="product-import-dialog">Import</div> : null,
}));
vi.mock("@/modules/products/components/product-bulk-edit-dialog", () => ({
  ProductBulkEditDialog: ({ open, onSubmit }: {
    open: boolean; onSubmit: (patch: unknown) => void;
  }) => open ? (
    <div data-testid="product-bulk-edit-dialog">
      <button type="button" onClick={() => onSubmit({ status: "archived" })}>Submit patch</button>
    </div>
  ) : null,
}));
vi.mock("@/modules/quick-filters/quick-filters", () => ({
  QuickFilters: ({ onApply }: { onApply: (filters: Record<string, unknown>) => void }) => (
    <button type="button" onClick={() => onApply({ search: "hat", status: "published", category_id: "2", min_price: "5", max_price: "50" })}>
      Apply quick filter
    </button>
  ),
}));

const replaceMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: replaceMock }),
  usePathname: () => "/products",
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));

const rows = [
  { id: 1, name: "Alpha", sku: "A-1", price: 100, stock: 5, status: "published" },
  { id: 2, name: "Beta", sku: "B-2", price: 200, stock: 0, status: "draft" },
];

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  listAllMock.mockResolvedValue(rows);
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/admin/products/bulk") return Promise.resolve({ data: { data: { succeeded: [{ id: "1" }, { id: "2" }], failed: [] } } });
    return Promise.resolve({ data: { data: { id: 99 } } });
  });
  apiMock.put.mockResolvedValue({ data: { data: { id: 7 } } });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("products page", () => {
  it("renders filters and syncs search to the URL", async () => {
    renderWithProviders(<ProductsPage />);
    expect(await screen.findByTestId("product-table-stub")).toBeVisible();
    fireEvent.change(screen.getByPlaceholderText(/Search Products/i), { target: { value: "widget" } });
    await waitFor(() => expect(replaceMock).toHaveBeenCalledWith("/products?search=widget", { scroll: false }));
  });

  it("applies quick filters and changes table params", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Apply quick filter" }));
    expect((screen.getByPlaceholderText(/Search Products/i) as HTMLInputElement).value).toBe("hat");
    fireEvent.click(screen.getByRole("button", { name: "Change params" }));
    await waitFor(() => expect(replaceMock).toHaveBeenCalledWith(
      expect.stringContaining("page=2"), { scroll: false },
    ));
  });

  it("exports all filtered products to CSV and XLSX", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Export CSV" }));
    await waitFor(() => expect(downloadCsvMock).toHaveBeenCalledWith(
      expect.stringMatching(/^products-\d{4}-\d{2}-\d{2}\.csv$/),
      expect.arrayContaining([["ID", "Name", "SKU", "Price", "Stock", "Status"], [1, "Alpha", "A-1", 100, 5, "published"]]),
    ));
    fireEvent.click(screen.getByRole("button", { name: "Export XLSX" }));
    await waitFor(() => expect(xlsxMock.writeFile).toHaveBeenCalledWith(
      expect.anything(), expect.stringMatching(/^products-\d{4}-\d{2}-\d{2}\.xlsx$/),
    ));
  });

  it("shows an export failure without crashing", async () => {
    listAllMock.mockRejectedValue(new Error("network down"));
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Export CSV" }));
    await waitFor(() => expect(listAllMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.getByRole("button", { name: "Export CSV" })).not.toBeDisabled());
    expect(downloadCsvMock).not.toHaveBeenCalled();
  });

  it("exports only the selected products and clears the selection", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Select two" }));
    expect(await screen.findByText("2 selected")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Export selected" }));
    await waitFor(() => expect(downloadCsvMock).toHaveBeenCalledWith(
      expect.stringContaining("products-selected-"),
      expect.arrayContaining([[1, "Alpha", "A-1", 100, 5, "published"], [2, "Beta", "B-2", 200, 0, "draft"]]),
    ));
    fireEvent.click(screen.getByRole("button", { name: "Clear" }));
    expect(screen.queryByText("2 selected")).not.toBeInTheDocument();
  });

  it("bulk-edits the selection and clears it on success", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Select two" }));
    fireEvent.click(screen.getByRole("button", { name: "Bulk edit" }));
    fireEvent.click(screen.getByRole("button", { name: "Submit patch" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/products/bulk",
      expect.objectContaining({ ids: ["1", "2"], patch: { status: "archived" } }),
      expect.anything(),
    ));
    await waitFor(() => expect(screen.queryByTestId("product-bulk-edit-dialog")).not.toBeInTheDocument());
    expect(screen.queryByText("2 selected")).not.toBeInTheDocument();
  });

  it("creates a product through the create dialog", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Create Product" }));
    expect(await screen.findByTestId("product-form-dialog")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Submit form" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/products",
      expect.objectContaining({ name: "New" }),
      expect.anything(),
    ));
    await waitFor(() => expect(screen.queryByTestId("product-form-dialog")).not.toBeInTheDocument());
  });

  it("edits a product through the edit dialog", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Edit stub product" }));
    expect(await screen.findByTestId("product-form-dialog")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Submit form" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/products/7",
      expect.objectContaining({ name: "New" }),
      expect.anything(),
    ));
    await waitFor(() => expect(screen.queryByTestId("product-form-dialog")).not.toBeInTheDocument());
  });

  it("opens the import dialog", async () => {
    renderWithProviders(<ProductsPage />);
    await screen.findByTestId("product-table-stub");
    fireEvent.click(screen.getByRole("button", { name: "Import CSV" }));
    expect(await screen.findByTestId("product-import-dialog")).toBeVisible();
  });
});
