import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { OrderForm } from "@/modules/orders/components/order-form";

const productsMock = vi.hoisted(() => vi.fn());
const usersMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-products", () => ({ useProducts: productsMock }));
vi.mock("@/hooks/use-users", () => ({ useUsers: usersMock }));

const products = [
  { id: 1, name: "Widget", sku: "W-1" },
  { id: 2, name: "Gadget", sku: "G-2" },
];
const users = [{ id: 10, name: "Ada Admin", email: "ada@example.test" }];
const order = { id: 5, status: "pending", shipping_address: "1 Main St", billing_address: "1 Main St", notes: "Fragile" };

beforeEach(() => {
  vi.clearAllMocks();
  productsMock.mockReturnValue({ products });
  usersMock.mockReturnValue({ users });
  window.HTMLElement.prototype.scrollIntoView = () => {};
});

afterEach(() => {
  cleanup();
});

describe("order form gaps", () => {
  it("creates an order with a product, customer and extra item", async () => {
    const onSubmit = vi.fn();
    render(<I18nProvider><OrderForm onSubmit={onSubmit} isPending={false} /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    expect(screen.getAllByLabelText("Remove item 1")).toHaveLength(1);
    expect(screen.getByLabelText("Remove item 2")).toBeVisible();
    fireEvent.click(screen.getAllByRole("combobox")[0]!);
    fireEvent.click(await screen.findByRole("button", { name: "Widget (W-1)" }));
    fireEvent.click(screen.getByLabelText("Remove item 2"));
    await waitFor(() => expect(screen.queryByLabelText("Remove item 2")).toBeNull());
    const comboboxes = screen.getAllByRole("combobox");
    fireEvent.click(comboboxes[comboboxes.length - 1]!);
    fireEvent.click(await screen.findByRole("button", { name: "Ada Admin (ada@example.test)" }));
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledWith(
      expect.objectContaining({ items: [{ product_id: 1, quantity: 1 }], customer_id: 10, status: "pending" }),
      expect.anything(),
    ));
  });

  it("edits an order status and addresses", async () => {
    const onSubmit = vi.fn();
    render(<I18nProvider><OrderForm order={order as never} onSubmit={onSubmit} isPending={false} /></I18nProvider>);
    fireEvent.click(screen.getAllByRole("combobox")[0]!);
    fireEvent.click(await screen.findByRole("option", { name: "Confirmed" }));
    fireEvent.change(screen.getByLabelText("Notes"), { target: { value: "Handle with care" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledWith(
      expect.objectContaining({ status: "confirmed", notes: "Handle with care", shipping_address: "1 Main St" }),
      expect.anything(),
    ));
  });
});
