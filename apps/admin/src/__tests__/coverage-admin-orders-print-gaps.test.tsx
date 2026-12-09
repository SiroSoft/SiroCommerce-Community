import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import OrderPrintPage from "@/app/(dashboard)/orders/print/page";

const searchParamsMock = vi.hoisted(() => new URLSearchParams());
vi.mock("next/navigation", () => ({ useSearchParams: () => searchParamsMock }));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));
const getMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/orders.service", () => ({ ordersService: { get: getMock } }));

const order1 = {
  id: 1,
  order_number: "ORD-1",
  customer_email: "ada@example.test",
  status: "paid",
  currency: "USD",
  total: 5000,
  created_at: "2026-09-23T10:00:00Z",
  items: [{ product_id: 7, quantity: 2, unit_price: 2500 }],
  payments: [{ provider: "stripe", state: "paid", amount: 5000 }],
};
const order2 = {
  id: 2,
  order_number: "ORD-2",
  user_name: "Bob Builder",
  status: "processing",
  total: 1200,
  created_at: "2026-09-24T10:00:00Z",
  shipping_address: "1 Main St, Ho Chi Minh City",
  items: [{ id: 9, product_name: "Widget", quantity: 1, subtotal: 1200 }],
};

beforeEach(() => {
  vi.clearAllMocks();
  searchParamsMock.delete("type");
  searchParamsMock.delete("ids");
  getMock.mockImplementation((id: string) => (id === "1" ? Promise.resolve(order1) : Promise.reject(new Error("gone"))));
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe("orders print page gaps", () => {
  it("shows the empty state when no ids are given", async () => {
    render(<I18nProvider><OrderPrintPage /></I18nProvider>);
    expect(await screen.findByText("No orders selected. Select orders in the list first.")).toBeVisible();
    expect(screen.getByRole("button", { name: "Print" })).toBeDisabled();
    expect(getMock).not.toHaveBeenCalled();
  });

  it("renders an invoice with payment info and item fallbacks, then prints", async () => {
    const printMock = vi.fn();
    vi.stubGlobal("print", printMock);
    searchParamsMock.set("type", "invoice");
    searchParamsMock.set("ids", "1");
    render(<I18nProvider><OrderPrintPage /></I18nProvider>);
    expect(await screen.findByText("Paid via stripe: $5,000.00")).toBeVisible();
    expect(screen.getByText("Product #7")).toBeVisible();
    expect(screen.getByRole("heading", { name: "Invoices (1)" })).toBeVisible();
    const printButton = screen.getByRole("button", { name: "Print" });
    expect(printButton).toBeEnabled();
    fireEvent.click(printButton);
    expect(printMock).toHaveBeenCalledTimes(1);
  });

  it("renders packing slips and drops orders that fail to load", async () => {
    getMock.mockImplementation((id: string) => (id === "2" ? Promise.resolve(order2) : Promise.reject(new Error("gone"))));
    searchParamsMock.set("ids", "2,3");
    render(<I18nProvider><OrderPrintPage /></I18nProvider>);
    expect(await screen.findByText("1 Main St, Ho Chi Minh City")).toBeVisible();
    expect(screen.getByText("Widget")).toBeVisible();
    expect(screen.getByRole("heading", { name: "Packing slips (1)" })).toBeVisible();
    expect(screen.queryByText("Customer unavailable")).not.toBeInTheDocument();
  });
});
