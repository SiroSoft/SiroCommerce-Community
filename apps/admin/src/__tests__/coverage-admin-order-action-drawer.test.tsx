import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { OrderActionDrawer } from "@/modules/orders/components/order-action-drawer";

const refundMocks = vi.hoisted(() => ({
  refund: { mutateAsync: vi.fn() },
  refundRemaining: { mutateAsync: vi.fn() },
  refundCredit: { mutateAsync: vi.fn() },
}));
vi.mock("@/hooks/use-orders", () => ({
  useRefundOrder: () => refundMocks.refund,
  useRefundRemaining: () => refundMocks.refundRemaining,
  useRefundToCredit: () => refundMocks.refundCredit,
}));

const apiMock = vi.hoisted(() => ({ post: vi.fn(), get: vi.fn() }));
vi.mock("@/services/api", () => ({ default: apiMock }));

const merchantServiceMock = vi.hoisted(() => ({ allocate: vi.fn() }));
vi.mock("@/services/merchant.service", () => ({
  merchantService: merchantServiceMock,
  idempotencyKey: () => "idem-1",
}));

vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));

const order = {
  id: 42,
  items: [
    { id: 1, product_id: 10, product_name: "Widget", quantity: 2 },
    { id: 2, product_id: 11, product_name: "Gadget", quantity: 1 },
  ],
} as never;

const onChanged = vi.fn();
const onOpenChange = vi.fn();

function renderDrawer(props: Record<string, unknown> = {}) {
  return render(
    <OrderActionDrawer
      order={order}
      paymentId="pay-1"
      open
      onOpenChange={onOpenChange}
      canOperate
      canRefund
      onChanged={onChanged}
      {...props}
    />,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  refundMocks.refund.mutateAsync.mockResolvedValue({});
  refundMocks.refundRemaining.mutateAsync.mockResolvedValue({});
  refundMocks.refundCredit.mutateAsync.mockResolvedValue({});
  merchantServiceMock.allocate.mockResolvedValue({});
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/admin/invoices") return Promise.resolve({ data: { data: { id: "inv-1" } } });
    if (path.includes("/issue")) return Promise.resolve({ data: { data: { id: "inv-1" } } });
    if (path === "/api/v2/shipments") return Promise.resolve({ data: { data: { shipment_id: "sh-1", tracking_number: "TRK1" } } });
    return Promise.resolve({ data: { data: {} } });
  });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("OrderActionDrawer", () => {
  it("creates and issues an invoice from the invoice tab", async () => {
    renderDrawer();
    expect(screen.getByLabelText("Payment ID")).toHaveValue("pay-1");
    fireEvent.click(screen.getByRole("button", { name: "Create & issue invoice" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/invoices",
      { order_id: "42", payment_id: "pay-1" },
      { idempotencyKey: "idem-1" },
    ));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/invoices/inv-1/issue",
      undefined,
      { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Invoice inv-1 created and issued.")).toBeVisible();
    expect(screen.getByText("Created invoice: inv-1")).toBeVisible();
    expect(onChanged).toHaveBeenCalled();
  });

  it("shows an error when invoice creation fails", async () => {
    apiMock.post.mockRejectedValue(new Error("nope"));
    renderDrawer();
    fireEvent.click(screen.getByRole("button", { name: "Create & issue invoice" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/could not be completed/);
  });

  it("disables invoice creation when the operator cannot operate", () => {
    renderDrawer({ canOperate: false });
    expect(screen.getByRole("button", { name: "Create & issue invoice" })).toBeDisabled();
  });

  it("allocates fulfillment per line from the fulfillment tab", async () => {
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Fulfillment" }));
    const variantInputs = screen.getAllByLabelText("Variant ID");
    fireEvent.change(variantInputs[0], { target: { value: "v-10" } });
    fireEvent.change(variantInputs[1], { target: { value: "v-11" } });
    fireEvent.click(screen.getByRole("button", { name: "Allocate fulfillment" }));
    await waitFor(() => expect(merchantServiceMock.allocate).toHaveBeenCalledWith(
      { order_id: "42", lines: [{ variant_id: "v-10", qty: 2 }, { variant_id: "v-11", qty: 1 }] },
      "idem-1",
    ));
    expect(await screen.findByText(/Fulfillment allocated/)).toBeVisible();
  });

  it("rejects allocation without a variant id and with a bad quantity", async () => {
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Fulfillment" }));
    fireEvent.click(screen.getByRole("button", { name: "Allocate fulfillment" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/could not be completed/);

    cleanup();
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Fulfillment" }));
    fireEvent.change(screen.getAllByLabelText("Variant ID")[0], { target: { value: "v-10" } });
    fireEvent.change(screen.getAllByLabelText("Qty")[0], { target: { value: "0" } });
    fireEvent.click(screen.getByRole("button", { name: "Allocate fulfillment" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/could not be completed/);
    expect(merchantServiceMock.allocate).not.toHaveBeenCalled();
  });

  it("shows the empty-lines message for an order without items", async () => {
    renderDrawer({ order: { id: 43, items: [] } as never });
    fireEvent.click(screen.getByRole("tab", { name: "Fulfillment" }));
    expect(await screen.findByText("No line items on this order.")).toBeVisible();
    expect(screen.getByRole("button", { name: "Allocate fulfillment" })).toBeDisabled();
  });

  it("creates a carrier shipment with destination details", async () => {
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Shipment" }));
    fireEvent.change(screen.getByLabelText("Destination address"), { target: { value: "1 Le Loi" } });
    fireEvent.change(screen.getByLabelText("City"), { target: { value: "Ho Chi Minh City" } });
    fireEvent.change(screen.getByLabelText("Postal code"), { target: { value: "700000" } });
    fireEvent.change(screen.getByLabelText("Recipient name"), { target: { value: "Nguyen Van A" } });
    fireEvent.change(screen.getByLabelText("Phone"), { target: { value: "0901234567" } });
    fireEvent.change(screen.getByLabelText("Fulfillment ID (optional)"), { target: { value: "ful-1" } });
    fireEvent.change(screen.getByLabelText("Carrier"), { target: { value: "ghn" } });
    fireEvent.click(screen.getByRole("button", { name: "Create shipment" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/v2/shipments",
      expect.objectContaining({
        shipment: expect.objectContaining({
          provider: "ghn",
          order_id: "42",
          fulfillment_id: "ful-1",
          destination: expect.objectContaining({ country: "VN", address: "1 Le Loi", city: "Ho Chi Minh City", postal_code: "700000", name: "Nguyen Van A", phone: "0901234567" }),
        }),
      }),
      { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Shipment sh-1 created. Tracking TRK1.")).toBeVisible();
    expect(screen.getByText("Created shipment: sh-1")).toBeVisible();
  });

  it("rejects a shipment without a destination and with a bad weight", async () => {
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Shipment" }));
    fireEvent.click(screen.getByRole("button", { name: "Create shipment" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/could not be completed/);

    cleanup();
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Shipment" }));
    fireEvent.change(screen.getByLabelText("Destination address"), { target: { value: "1 Le Loi" } });
    fireEvent.change(screen.getByLabelText("Weight (g)"), { target: { value: "0" } });
    fireEvent.click(screen.getByRole("button", { name: "Create shipment" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/could not be completed/);
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("refunds a partial amount, the remaining balance, and to store credit", async () => {
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Refund" }));
    fireEvent.change(screen.getByLabelText("Refund amount (minor units)"), { target: { value: "1500" } });
    fireEvent.click(screen.getByRole("button", { name: "Refund amount" }));
    await waitFor(() => expect(refundMocks.refund.mutateAsync).toHaveBeenCalledWith({ amount_minor: 1500 }));
    expect(await screen.findByText("Refunded 1500 minor units.")).toBeVisible();

    fireEvent.click(screen.getByRole("button", { name: "Refund remaining" }));
    await waitFor(() => expect(refundMocks.refundRemaining.mutateAsync).toHaveBeenCalledWith(undefined));
    expect(await screen.findByText("Remaining balance refunded.")).toBeVisible();

    fireEvent.click(screen.getByRole("button", { name: "Refund to store credit" }));
    await waitFor(() => expect(refundMocks.refundCredit.mutateAsync).toHaveBeenCalledWith(undefined));
    expect(await screen.findByText("Remaining balance refunded to store credit.")).toBeVisible();
  });

  it("disables refund actions without refund permission and explains why", () => {
    renderDrawer({ canRefund: false });
    fireEvent.click(screen.getByRole("tab", { name: "Refund" }));
    expect(screen.getByRole("button", { name: "Refund remaining" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Refund to store credit" })).toBeDisabled();
    expect(screen.getByText(/Owner, admin or finance permission is required/)).toBeVisible();
  });

  it("shows an error when a refund fails", async () => {
    refundMocks.refund.mutateAsync.mockRejectedValue(new Error("nope"));
    renderDrawer();
    fireEvent.click(screen.getByRole("tab", { name: "Refund" }));
    fireEvent.change(screen.getByLabelText("Refund amount (minor units)"), { target: { value: "100" } });
    fireEvent.click(screen.getByRole("button", { name: "Refund amount" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/could not be completed/);
  });
});
