import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { OrderEditDialog } from "@/modules/merchant/order-edit-dialog";

const state = vi.hoisted(() => ({
  detail: undefined as unknown,
  detailLoading: false,
  detailError: false,
  updateMutate: vi.fn(),
  updatePending: false,
  updateError: false,
}));

vi.mock("@/hooks/use-orders", () => ({
  useAdminOrder: () => ({ data: state.detail, isLoading: state.detailLoading, isError: state.detailError }),
  useUpdateOrder: () => ({ mutate: state.updateMutate, isPending: state.updatePending, isError: state.updateError }),
}));

const order = {
  id: 42,
  lines: [
    { id: "l1", name: "Widget", sku: "W-1", qty: 2, unit_price_minor: 1500 },
    { id: "l2", name: "Gadget", sku: "G-2", qty: 1, unit_price_minor: 2500 },
  ],
  shipping_minor: 500,
  discount_minor: 0,
  admin_note: "orig note",
  tax_minor: 100,
};

function renderDialog() {
  const onOpenChange = vi.fn();
  const onSaved = vi.fn();
  const utils = render(<OrderEditDialog orderId={42} open onOpenChange={onOpenChange} onSaved={onSaved} />);
  return { ...utils, onOpenChange, onSaved };
}

beforeEach(() => {
  state.detail = order;
  state.detailLoading = false;
  state.detailError = false;
  state.updatePending = false;
  state.updateError = false;
  state.updateMutate.mockReset();
  localStorage.removeItem("siro_currency");
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("order edit dialog", () => {
  it("initializes quantities, shipping, discount and note from the order", () => {
    renderDialog();
    expect(screen.getByRole("dialog", { name: "Edit order #42" })).toBeInTheDocument();
    expect(screen.getByLabelText("Shipping (USD)")).toHaveValue(5);
    expect(screen.getByLabelText("Discount (USD)")).toHaveValue(0);
    expect(screen.getByLabelText("Admin note")).toHaveValue("orig note");
    expect(screen.getByLabelText("Quantity of Widget")).toHaveTextContent("2");
    expect(screen.getByLabelText("Quantity of Gadget")).toHaveTextContent("1");
    expect(screen.getByText(/Projected subtotal:/)).toHaveTextContent("$55.00");
  });

  it("increases, decreases and removes line quantities", () => {
    renderDialog();
    fireEvent.click(screen.getByRole("button", { name: "Increase quantity of Widget" }));
    expect(screen.getByLabelText("Quantity of Widget")).toHaveTextContent("3");
    expect(screen.getByText(/Projected subtotal:/)).toHaveTextContent("$70.00");
    fireEvent.click(screen.getByRole("button", { name: "Decrease quantity of Widget" }));
    expect(screen.getByLabelText("Quantity of Widget")).toHaveTextContent("2");
    fireEvent.click(screen.getAllByRole("button", { name: "Remove" })[1]);
    expect(screen.getByLabelText("Quantity of Gadget")).toHaveTextContent("0");
    expect(screen.getByText(/Projected subtotal:/)).toHaveTextContent("$30.00");
  });

  it("saves shipping, discount, note and reason as a patch and closes on success", async () => {
    state.updateMutate.mockImplementation((_patch: unknown, options?: { onSuccess?: () => void }) => options?.onSuccess?.());
    const { onOpenChange, onSaved } = renderDialog();
    fireEvent.change(screen.getByLabelText("Shipping (USD)"), { target: { value: "7" } });
    fireEvent.change(screen.getByLabelText("Discount (USD)"), { target: { value: "1" } });
    fireEvent.change(screen.getByLabelText("Admin note"), { target: { value: "new note" } });
    fireEvent.change(screen.getByLabelText("Reason for the edit"), { target: { value: "customer asked" } });
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() =>
      expect(state.updateMutate).toHaveBeenCalledWith(
        { shipping_minor: 700, discount_minor: 100, admin_note: "new note", reason: "customer asked" },
        expect.any(Object),
      ),
    );
    expect(onOpenChange).toHaveBeenCalledWith(false);
    expect(onSaved).toHaveBeenCalled();
  });

  it("saves changed line quantities", async () => {
    const { onOpenChange, onSaved } = renderDialog();
    fireEvent.click(screen.getByRole("button", { name: "Increase quantity of Widget" }));
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() =>
      expect(state.updateMutate).toHaveBeenCalledWith({ lines: [{ id: "l1", qty: 3 }] }, expect.any(Object)),
    );
    expect(onOpenChange).not.toHaveBeenCalled();
    expect(onSaved).not.toHaveBeenCalled();
  });

  it("blocks saving when the discount exceeds the subtotal", () => {
    renderDialog();
    fireEvent.change(screen.getByLabelText("Discount (USD)"), { target: { value: "100" } });
    expect(screen.getByRole("alert")).toHaveTextContent("Discount cannot exceed the order subtotal.");
    expect(screen.getByRole("button", { name: "Save changes" })).toBeDisabled();
    expect(state.updateMutate).not.toHaveBeenCalled();
  });

  it("cancels without saving", () => {
    const { onOpenChange } = renderDialog();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(onOpenChange).toHaveBeenCalledWith(false);
    expect(state.updateMutate).not.toHaveBeenCalled();
  });

  it("shows the load error state when the order fails to load", () => {
    state.detail = undefined;
    state.detailError = true;
    renderDialog();
    expect(screen.getByRole("alert")).toHaveTextContent("Could not load the order for editing.");
  });

  it("shows the update error state when the save fails", () => {
    state.updateError = true;
    renderDialog();
    expect(screen.getByRole("alert")).toHaveTextContent("The order was not updated. Check the values and try again.");
  });
});
