import "@testing-library/jest-dom/vitest";
import { useState } from "react";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { ProductImportDialog } from "@/modules/products/components/product-import-dialog";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

const importResult = { dry_run: true, created: 1, updated: 0, skipped: 0, errors: [] };

function Wrapper() {
  const [open, setOpen] = useState(false);
  return (
    <div>
      <button type="button" onClick={() => setOpen(true)}>Open import</button>
      <ProductImportDialog open={open} onOpenChange={setOpen} />
    </div>
  );
}

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.post.mockResolvedValue({ data: { data: importResult }, status: 200, headers: new Headers() });
});

afterEach(() => {
  cleanup();
});

async function openDialog() {
  renderWithProviders(<Wrapper />);
  fireEvent.click(screen.getByRole("button", { name: "Open import" }));
  return screen.findByRole("dialog", { name: "Import products from CSV" });
}

describe("product import dialog gaps", () => {
  it("runs a dry run for a chosen CSV file and shows the summary", async () => {
    const dialog = await openDialog();
    const file = new File(["sku,name\nW-1,Widget\n"], "products.csv", { type: "text/csv" });
    fireEvent.change(within(await dialog).getByLabelText("Product CSV file"), { target: { files: [file] } });
    expect(within(await dialog).getByText("products.csv")).toBeVisible();
    fireEvent.click(within(await dialog).getByRole("button", { name: "Dry run" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/products/import",
      expect.any(FormData),
      expect.objectContaining({ idempotencyKey: expect.any(String), params: { dry_run: 1 } }),
    ));
    expect(await within(await dialog).findByText("Dry run result")).toBeVisible();
    expect(screen.getByText("1 created")).toBeVisible();
  });

  it("resets the chosen file when closed and reopened", async () => {
    const dialog = await openDialog();
    const form = await dialog;
    const file = new File(["sku,name\nW-1,Widget\n"], "products.csv", { type: "text/csv" });
    fireEvent.change(within(form).getByLabelText("Product CSV file"), { target: { files: [file] } });
    expect(within(form).getByText("products.csv")).toBeVisible();
    fireEvent.click(within(form).getByRole("button", { name: "Close" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Import products from CSV" })).toBeNull());
    fireEvent.click(screen.getByRole("button", { name: "Open import" }));
    const reopened = await screen.findByRole("dialog", { name: "Import products from CSV" });
    expect(within(reopened).getByText("Choose a CSV file")).toBeVisible();
  });

  it("rejects an oversized file on selection", async () => {
    const dialog = await openDialog();
    const big = new File([new ArrayBuffer(2 * 1024 * 1024 + 1)], "big.csv", { type: "text/csv" });
    fireEvent.change(within(await dialog).getByLabelText("Product CSV file"), { target: { files: [big] } });
    expect(await within(await dialog).findByText("CSV file must be 2MB or smaller.")).toBeVisible();
  });
});
