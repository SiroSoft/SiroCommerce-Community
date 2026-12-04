import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { InventoryPage } from "@/modules/merchant/inventory-ui";

const authState = vi.hoisted(() => ({ user: { role: "admin" } as { role: string } | null }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: authState.user }) }));

const inventoryState = vi.hoisted(() => ({
  query: {
    data: undefined as unknown,
    isLoading: false,
    isError: false,
    error: null as unknown,
    refetch: vi.fn(),
  },
}));
const mutationMock = { mutate: vi.fn(), isPending: false, isError: false, error: null, isSuccess: false };
vi.mock("@/hooks/use-merchant", () => ({
  useInventory: () => inventoryState.query,
  useInventoryMutation: () => mutationMock,
}));

const nonRetryable = () => Object.assign(new Error("inventory down"), { status: 404 });
const item = { variant_id: "sku-1", source_id: "main", on_hand: 10, reserved: 2, available: 8 };

function renderPage() {
  return render(<I18nProvider><InventoryPage /></I18nProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  authState.user = { role: "admin" };
  inventoryState.query = { data: undefined, isLoading: false, isError: false, error: null, refetch: vi.fn() };
});

afterEach(() => {
  cleanup();
});

describe("inventory-ui module gaps", () => {
  it("shows the query error and retries it", async () => {
    inventoryState.query = { data: undefined, isLoading: false, isError: true, error: nonRetryable(), refetch: vi.fn() };
    renderPage();
    fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: "sku-1" } });
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(inventoryState.query.refetch).toHaveBeenCalledTimes(1);
  });

  it("types the transfer inputs and shows the read-only state for viewers", async () => {
    inventoryState.query = { data: item, isLoading: false, isError: false, error: null, refetch: vi.fn() };
    authState.user = { role: "viewer" };
    renderPage();
    fireEvent.change(screen.getByRole("textbox", { name: "Variant ID" }), { target: { value: "sku-1" } });
    expect(await screen.findByText("sku-1")).toBeVisible();
    expect(screen.getAllByText(/read-only access/i).length).toBeGreaterThan(0);
    const source = screen.getByLabelText("Source ID") as HTMLInputElement;
    const dest = screen.getByLabelText("Destination source ID") as HTMLInputElement;
    const qty = screen.getByLabelText("Transfer quantity") as HTMLInputElement;
    fireEvent.change(source, { target: { value: "main" } });
    fireEvent.change(dest, { target: { value: "store-2" } });
    fireEvent.change(qty, { target: { value: "3" } });
    expect(source.value).toBe("main");
    expect(dest.value).toBe("store-2");
    expect(qty.value).toBe("3");
    expect(screen.getByRole("button", { name: "Transfer stock" })).toBeDisabled();
  });
});
