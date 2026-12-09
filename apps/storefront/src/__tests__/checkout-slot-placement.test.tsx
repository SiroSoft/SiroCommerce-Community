import "@testing-library/jest-dom/vitest";
import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { CheckoutStep } from "@/components/purchase/CheckoutStep";
import { OrderReviewPanel } from "@/components/purchase/OrderReviewPanel";
import type { PurchaseController } from "@/components/purchase/usePurchaseFlow";
import { SlotProvider, createSlotRegistry } from "@/slots";
import type { SlotComponent } from "@/slots";
import { quoteBreakdown } from "@/purchase/checkout-ux";
import en from "@/locales/en/common.json";

const Marker: SlotComponent = function Marker() {
  return <div data-testid="checkout-slot-marker">Shipping method picker</div>;
};

function flowStub(overrides: Record<string, unknown> = {}): PurchaseController {
  return {
    copy: en,
    address: { name: "Nguyen Van A", line1: "1 Main St", city: "Hanoi", country: "VN", postal_code: "100000" },
    navigate: vi.fn(),
    email: "buyer@example.com",
    setEmail: vi.fn(),
    fieldErrors: {},
    error: "",
    quoteStepEnabled: true,
    commerceContext: undefined,
    paymentMethod: "cash_on_delivery",
    setPaymentMethod: vi.fn(),
    liveMode: false,
    submitting: false,
    placeOrder: vi.fn(),
    checkoutUnavailable: false,
    showRetry: false,
    authState: "",
    history: [],
    bankTransferInstructions: "",
    supportEmail: "",
    cart: { lines: [] },
    money: (amount: number | undefined, currency = "VND") =>
      amount === undefined ? "—" : `${amount.toLocaleString("en-US")} ${currency}`,
    breakdown: quoteBreakdown(undefined, { subtotal: 100000 }),
    currency: "VND",
    step: "checkout",
    quote: undefined,
    ...overrides,
  } as unknown as PurchaseController;
}

describe("checkout slot placement", () => {
  it("renders checkout-slot plugins before the place-order button", () => {
    const registry = createSlotRegistry({
      checkout: [{ id: "marker", priority: 10, component: Marker }],
    });
    render(
      <SlotProvider registry={registry}>
        <CheckoutStep flow={flowStub()} />
      </SlotProvider>,
    );
    const marker = screen.getByTestId("checkout-slot-marker");
    const placeOrder = screen.getByRole("button", { name: en.purchase.placeOrder });
    expect(
      marker.compareDocumentPosition(placeOrder) & Node.DOCUMENT_POSITION_FOLLOWING,
    ).toBeTruthy();
  });

  it("names the picked rate and its fee in the order summary before a quote", () => {
    const breakdown = quoteBreakdown(undefined, {
      subtotal: 100000,
      selectedShipping: { label: "Express", amount_minor: 80000, currency: "VND" },
    });
    render(<OrderReviewPanel flow={flowStub({ breakdown })} />);
    expect(screen.getByTestId("summary-shipping-rate")).toHaveTextContent("Express");
    expect(screen.getByTestId("summary-shipping-amount")).toHaveTextContent("80,000 VND");
    expect(screen.getByTestId("summary-shipping-amount")).not.toHaveTextContent(
      en.purchase.shippingCalc,
    );
  });
});
