import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { ProductBulkEditDialog } from "@/modules/products/components/product-bulk-edit-dialog";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockImplementation((path: string) => {
    if (path.includes("/vendors")) return Promise.resolve({ data: { data: [{ id: 7, name: "Acme", slug: "acme" }, { id: 8, name: "Beta", slug: "beta" }] } });
    return Promise.resolve({ data: { data: [] } });
  });
});

afterEach(() => {
  cleanup();
});

function renderDialog(props: Partial<React.ComponentProps<typeof ProductBulkEditDialog>> = {}) {
  const onOpenChange = vi.fn();
  const onSubmit = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <I18nProvider>
        <ProductBulkEditDialog open selectedCount={3} onOpenChange={onOpenChange} onSubmit={onSubmit} isPending={false} {...props} />
      </I18nProvider>
    </QueryClientProvider>,
  );
  return { onOpenChange, onSubmit };
}

describe("ProductBulkEditDialog", () => {
  it("renders the title and all fields, with Apply disabled until a change", async () => {
    renderDialog();
    expect(await screen.findByText("Bulk edit 3 products")).toBeVisible();
    expect(screen.getByLabelText("Status")).toBeInTheDocument();
    expect(screen.getByLabelText("Vendor")).toBeInTheDocument();
    expect(screen.getByLabelText("Price (USD)")).toBeInTheDocument();
    expect(screen.getByLabelText("Compare-at price (USD)")).toBeInTheDocument();
    expect(screen.getByLabelText("Stock")).toBeInTheDocument();
    expect(screen.getByLabelText("Minimum tier")).toBeInTheDocument();
    expect(screen.getByLabelText("Pre-order")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Apply to 3 products" })).toBeDisabled();
  });

  it("submits a full patch with prices converted to minor units", async () => {
    const { onSubmit } = renderDialog();
    await screen.findByText("Acme");
    fireEvent.change(screen.getByLabelText("Status"), { target: { value: "draft" } });
    fireEvent.change(screen.getByLabelText("Vendor"), { target: { value: "7" } });
    fireEvent.change(screen.getByLabelText("Price (USD)"), { target: { value: "10.50" } });
    fireEvent.change(screen.getByLabelText("Compare-at price (USD)"), { target: { value: "12.00" } });
    fireEvent.change(screen.getByLabelText("Stock"), { target: { value: "4" } });
    fireEvent.change(screen.getByLabelText("Minimum tier"), { target: { value: "gold" } });
    fireEvent.change(screen.getByLabelText("Pre-order"), { target: { value: "yes" } });
    fireEvent.click(screen.getByRole("button", { name: "Apply to 3 products" }));
    expect(onSubmit).toHaveBeenCalledWith({
      status: "draft",
      vendor_id: "7",
      min_tier: "gold",
      is_preorder: true,
      price_minor: 1050,
      compare_price_minor: 1200,
      stock: 4,
    });
  });

  it("submits only the changed fields and maps pre-order no to false", async () => {
    const { onSubmit } = renderDialog();
    await screen.findByText("Acme");
    fireEvent.change(screen.getByLabelText("Pre-order"), { target: { value: "no" } });
    fireEvent.click(screen.getByRole("button", { name: "Apply to 3 products" }));
    expect(onSubmit).toHaveBeenCalledWith({ is_preorder: false });
  });

  it("blocks a compare-at price below the price and shows the error", async () => {
    const { onSubmit } = renderDialog();
    await screen.findByText("Acme");
    fireEvent.change(screen.getByLabelText("Price (USD)"), { target: { value: "20" } });
    fireEvent.change(screen.getByLabelText("Compare-at price (USD)"), { target: { value: "5" } });
    expect(screen.getByRole("alert")).toHaveTextContent("Compare-at price must be greater than or equal to price.");
    const apply = screen.getByRole("button", { name: "Apply to 3 products" });
    expect(apply).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Compare-at price (USD)"), { target: { value: "20" } });
    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
    fireEvent.click(apply);
    expect(onSubmit).toHaveBeenCalledWith({ price_minor: 2000, compare_price_minor: 2000 });
  });

  it("does not submit with no changes, cancels, and respects pending", async () => {
    const { onOpenChange, onSubmit } = renderDialog();
    await screen.findByText("Acme");
    fireEvent.click(screen.getByRole("button", { name: "Apply to 3 products" }));
    expect(onSubmit).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(onOpenChange).toHaveBeenCalledWith(false);

    cleanup();
    const pending = renderDialog({ isPending: true });
    await screen.findByText("Acme");
    expect(screen.getByRole("button", { name: "Applying..." })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Cancel" })).toBeDisabled();
    expect(pending.onSubmit).not.toHaveBeenCalled();
  });

  it("uses the singular form for one selected product", async () => {
    renderDialog({ selectedCount: 1 });
    expect(await screen.findByText("Bulk edit 1 product")).toBeVisible();
    expect(screen.getByRole("button", { name: "Apply to 1 product" })).toBeInTheDocument();
  });
});
