import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import {
  OrderDownloadPanel,
  OrderPaymentProofPanel,
  OrderRefundLinesPanel,
  OrderReturnPanel,
  OrderTimelinePanel,
} from "@/app/(dashboard)/orders/[id]/panels";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

const authState = vi.hoisted(() => ({ role: "admin" }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: authState.role }, isLoading: false, isAuthenticated: true }) }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

beforeEach(() => {
  vi.clearAllMocks();
  authState.role = "admin";
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/orders/o-1") return body({ id: "o-1", payment_id: "pay-1" });
    if (path === "/api/v2/payments/pay-1/status") return body({ provider: "bank", state: "paid", proof_reference: "REF-1", proof_url: "https://cdn.example.com/receipt.jpg" });
    if (path === "/api/admin/orders/o-1/timeline") return body([{ id: "e1", event_type: "order.created", created_at: "2026-01-01", actor: "system" }]);
    return body({});
  });
  apiMock.post.mockResolvedValue(body({ ok: true }));
});

afterEach(() => {
  cleanup();
});

function renderWithProviders(ui: React.ReactElement) {
  return render(<I18nProvider>{ui}</I18nProvider>);
}

function refundLinesBox() {
  return screen.getByLabelText("Lines JSON", { exact: false });
}

describe("OrderPaymentProofPanel", () => {
  it("shows payment proof with reference, receipt image and provider", async () => {
    renderWithProviders(<OrderPaymentProofPanel orderId={"o-1" as never} />);
    expect(await screen.findByText(/Provider:/)).toBeVisible();
    expect(screen.getByText("bank")).toBeVisible();
    expect(screen.getByText("REF-1")).toBeVisible();
    expect(screen.getByRole("link", { name: "https://cdn.example.com/receipt.jpg" })).toHaveAttribute("href", "https://cdn.example.com/receipt.jpg");
    expect(screen.getByAltText("proof")).toHaveAttribute("src", "https://cdn.example.com/receipt.jpg");
  });

  it("shows the no-payment state when the order has no payment", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/orders/o-1") return body({ id: "o-1" });
      return body({});
    });
    renderWithProviders(<OrderPaymentProofPanel orderId={"o-1" as never} />);
    expect(await screen.findByText("No payment found for this order.")).toBeVisible();
  });

  it("falls back to the timeline proof event when the payment has no reference", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/orders/o-1") return body({ id: "o-1", payment_id: "pay-1" });
      if (path === "/api/v2/payments/pay-1/status") return body({ provider: "cod", state: "pending" });
      if (path === "/api/admin/orders/o-1/timeline") return body([{ id: "e9", event_type: "payment_proof.submitted", reference: "TL-9" }]);
      return body({});
    });
    renderWithProviders(<OrderPaymentProofPanel orderId={"o-1" as never} />);
    expect(await screen.findByText("No proof reference yet (storefront can submit via order detail).")).toBeVisible();
    expect(screen.getByText(/TL-9/)).toBeVisible();
  });

  it("shows the error state and retries when the payment status fails", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/orders/o-1") return body({ id: "o-1", payment_id: "pay-1" });
      if (path === "/api/v2/payments/pay-1/status") return Promise.reject(Object.assign(new Error("status down"), { status: 404 }));
      return body({});
    });
    renderWithProviders(<OrderPaymentProofPanel orderId={"o-1" as never} />);
    expect(await screen.findByText("Not found")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/orders/o-1") return body({ id: "o-1", payment_id: "pay-1" });
      if (path === "/api/v2/payments/pay-1/status") return body({ provider: "bank", state: "paid" });
      return body({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText(/Provider:/)).toBeVisible();
  });

  it("shows the error state when the order load fails", async () => {
    apiMock.get.mockRejectedValueOnce(Object.assign(new Error("order down"), { status: 404 }));
    renderWithProviders(<OrderPaymentProofPanel orderId={"o-1" as never} />);
    expect(await screen.findByText("Not found")).toBeVisible();
  });
});

describe("OrderTimelinePanel", () => {
  it("renders events with type, time and actor", async () => {
    renderWithProviders(<OrderTimelinePanel orderId={"o-1" as never} />);
    expect(await screen.findByText("order.created")).toBeVisible();
    expect(screen.getByText(/2026-01-01/)).toBeVisible();
    expect(screen.getByText(/system/)).toBeVisible();
  });

  it("unwraps the events envelope and shows the empty state", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path.includes("/timeline")) return body({ events: [{ id: "e2", type: "note", occurred_at: "2026-01-02" }] });
      return body({});
    });
    renderWithProviders(<OrderTimelinePanel orderId={"o-1" as never} />);
    expect(await screen.findByText("note")).toBeVisible();

    cleanup();
    apiMock.get.mockImplementation((path: string) => {
      if (path.includes("/timeline")) return body([]);
      return body({});
    });
    renderWithProviders(<OrderTimelinePanel orderId={"o-1" as never} />);
    expect(await screen.findByText("No timeline events recorded for this order.")).toBeVisible();
  });

  it("shows the error state and retries", async () => {
    apiMock.get.mockRejectedValueOnce(Object.assign(new Error("timeline down"), { status: 404 }));
    renderWithProviders(<OrderTimelinePanel orderId={"o-1" as never} />);
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("order.created")).toBeVisible();
  });
});

describe("OrderRefundLinesPanel", () => {
  it("refunds lines after confirmation, including the reason", async () => {
    renderWithProviders(<OrderRefundLinesPanel orderId={"o-1" as never} />);
    fireEvent.change(refundLinesBox(), { target: { value: '[{"line_id":"l1","qty":2}]' } });
    fireEvent.change(screen.getByLabelText("Reason (optional)"), { target: { value: "Damaged" } });
    fireEvent.click(screen.getByRole("button", { name: "Refund lines" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Refund 1 line(s) on order o-1?")).toBeVisible();
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/orders/o-1/refund-lines",
      { lines: [{ line_id: "l1", qty: 2 }], reason: "Damaged" },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    expect(await screen.findByText("Order lines refunded.")).toBeVisible();
  });

  it("validates JSON and non-empty lines, and cancels the confirmation", async () => {
    renderWithProviders(<OrderRefundLinesPanel orderId={"o-1" as never} />);
    fireEvent.change(refundLinesBox(), { target: { value: "{not json" } });
    fireEvent.click(screen.getByRole("button", { name: "Refund lines" }));
    expect(await screen.findByText("Lines must be valid JSON.")).toBeVisible();
    fireEvent.change(refundLinesBox(), { target: { value: "[]" } });
    fireEvent.click(screen.getByRole("button", { name: "Refund lines" }));
    expect(await screen.findByText("Provide at least one line with line_id and qty.")).toBeVisible();
    fireEvent.change(refundLinesBox(), { target: { value: '[{"line_id":"l1","qty":1}]' } });
    fireEvent.click(screen.getByRole("button", { name: "Refund lines" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(apiMock.post).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  });

  it("reports a rejected refund", async () => {
    apiMock.post.mockRejectedValueOnce(Object.assign(new Error("refund refused"), { status: 422 }));
    renderWithProviders(<OrderRefundLinesPanel orderId={"o-1" as never} />);
    fireEvent.click(screen.getByRole("button", { name: "Refund lines" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("Refund was not accepted. Refresh before retrying.")).toBeVisible();
    expect(screen.getByText("Validation failed")).toBeVisible();
  });

  it("blocks the panel for roles without refund permission", () => {
    authState.role = "viewer";
    renderWithProviders(<OrderRefundLinesPanel orderId={"o-1" as never} />);
    expect(screen.getByRole("button", { name: "Refund lines" })).toBeDisabled();
    expect(screen.getByText(/read-only access to merchant operations/i)).toBeVisible();
  });
});

describe("OrderReturnPanel", () => {
  it("requests a return after confirmation", async () => {
    renderWithProviders(<OrderReturnPanel orderId={"o-1" as never} />);
    fireEvent.change(screen.getByLabelText("Fulfillment ID"), { target: { value: "f-1" } });
    fireEvent.change(screen.getByLabelText("Lines JSON"), { target: { value: '[{"line_id":"l1","qty":1}]' } });
    fireEvent.click(screen.getByRole("button", { name: "Request return" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/returns",
      { order_id: "o-1", fulfillment_id: "f-1", lines: [{ line_id: "l1", qty: 1 }] },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    expect(await screen.findByText("Return requested. Manage it from Fulfillment.")).toBeVisible();
  });

  it("requires a fulfillment id and valid JSON, and reports a failed return", async () => {
    renderWithProviders(<OrderReturnPanel orderId={"o-1" as never} />);
    fireEvent.click(screen.getByRole("button", { name: "Request return" }));
    expect(await screen.findByText("Fulfillment ID and at least one line are required.")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Fulfillment ID"), { target: { value: "f-1" } });
    fireEvent.change(screen.getByLabelText("Lines JSON"), { target: { value: "nope" } });
    fireEvent.click(screen.getByRole("button", { name: "Request return" }));
    expect(await screen.findByText("Lines must be valid JSON.")).toBeVisible();

    apiMock.post.mockRejectedValueOnce(new Error("return refused"));
    fireEvent.change(screen.getByLabelText("Lines JSON"), { target: { value: '[{"line_id":"l1","qty":1}]' } });
    fireEvent.click(screen.getByRole("button", { name: "Request return" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("return refused")).toBeVisible();
  });

  it("blocks the panel for the finance role", () => {
    authState.role = "finance";
    renderWithProviders(<OrderReturnPanel orderId={"o-1" as never} />);
    expect(screen.getByRole("button", { name: "Request return" })).toBeDisabled();
  });
});

describe("OrderDownloadPanel", () => {
  it("issues a download after confirmation", async () => {
    renderWithProviders(<OrderDownloadPanel orderId={"o-1" as never} />);
    fireEvent.click(screen.getByRole("button", { name: "Issue download" }));
    expect(await screen.findByText("Asset ID is required.")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Asset ID"), { target: { value: "a-9" } });
    fireEvent.click(screen.getByRole("button", { name: "Issue download" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/orders/o-1/downloads",
      { asset_id: "a-9", order_id: "o-1" },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    expect(await screen.findByText("Download issued.")).toBeVisible();
  });

  it("reports a failed download", async () => {
    apiMock.post.mockRejectedValueOnce(new Error("download refused"));
    renderWithProviders(<OrderDownloadPanel orderId={"o-1" as never} />);
    fireEvent.change(screen.getByLabelText("Asset ID"), { target: { value: "a-9" } });
    fireEvent.click(screen.getByRole("button", { name: "Issue download" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("download refused")).toBeVisible();
  });

  it("blocks the panel for roles without the orders capability", () => {
    authState.role = "marketer";
    renderWithProviders(<OrderDownloadPanel orderId={"o-1" as never} />);
    expect(screen.getByRole("button", { name: "Issue download" })).toBeDisabled();
  });
});
