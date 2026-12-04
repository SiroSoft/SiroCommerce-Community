import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import FinancePage from "@/app/(dashboard)/finance/page";

const financialServiceMock = vi.hoisted(() => ({ reconciliation: vi.fn() }));
vi.mock("@/services/financial.service", () => ({ financialService: financialServiceMock }));

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/services/api", () => ({ default: apiMock }));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

const nonRetryable = () => Object.assign(new Error("boom"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

const recon = {
  data: [
    { invoice_id: "inv-1", invoice_number: "INV-001", order_id: "ord-1", state: "issued", currency: "USD", minor_unit: 2, amount_minor: 10000, credited_minor: 2500, reconciliation: "open", evidence_available: true },
    { invoice_id: "inv-2", invoice_number: "INV-002", order_id: "ord-2", state: "issued", currency: "USD", minor_unit: 2, amount_minor: 5000, credited_minor: 6000, reconciliation: "over_credited", evidence_available: false },
  ],
  meta: { page: 1, per_page: 25, total: 2, last_page: 1 },
};

const invoice = {
  id: "inv-1", number: "INV-001", order_id: "ord-1", payment_id: "pay-1", state: "draft",
  currency: "USD", minor_unit: 2, amount_minor: 10000, issued_at: null, created_at: "2026-12-01T00:00:00Z",
};

const payment = {
  id: "pay-1", provider: "bank_transfer", state: "authorized", amount_minor: 10000,
  currency: "USD", proof_reference: "FT123456",
};

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  financialServiceMock.reconciliation.mockResolvedValue(recon);
  apiMock.get.mockImplementation((path: string) => {
    if (path.startsWith("/api/admin/invoices/inv-1/evidence")) return Promise.resolve({ data: { data: { hash: "abc" } } });
    if (path.startsWith("/api/admin/invoices/")) return Promise.resolve({ data: { data: invoice } });
    if (path.startsWith("/api/admin/credit-memos/")) return Promise.resolve({ data: { data: { id: "cm-1", number: "CM-001", state: "issued", currency: "USD", minor_unit: 2, amount_minor: 2500, reason: "Goodwill" } } });
    if (path.startsWith("/api/v2/payments/")) return Promise.resolve({ data: { data: payment } });
    return Promise.resolve({ data: { data: {} } });
  });
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/admin/invoices") return Promise.resolve({ data: { data: { ...invoice, id: "inv-9", number: "INV-009" } } });
    if (path.includes("/issue")) return Promise.resolve({ data: { data: { ...invoice, state: "issued", issued_at: "2026-12-02T00:00:00Z" } } });
    if (path.includes("/credit-memos")) return Promise.resolve({ data: { data: { id: "cm-1", number: "CM-001", state: "issued", currency: "USD", minor_unit: 2, amount_minor: 2500, reason: "Goodwill" } } });
    if (path === "/api/admin/payments/reconcile") return Promise.resolve({ data: { data: { fixed: 1 } } });
    if (path.includes("/capture")) return Promise.resolve({ data: { data: { ...payment, state: "captured" } } });
    if (path.includes("/void")) return Promise.resolve({ data: { data: { ...payment, state: "voided" } } });
    return Promise.resolve({ data: { data: {} } });
  });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

async function confirmDialog() {
  const buttons = screen.getAllByRole("button", { name: "Confirm" });
  fireEvent.click(buttons[buttons.length - 1]);
}

describe("finance page", () => {
  it("shows the reconciliation table with over-credited badge", async () => {
    renderWithProviders(<FinancePage />);
    expect(await screen.findByText("INV-001")).toBeVisible();
    expect(screen.getByText("INV-002")).toBeVisible();
    expect(screen.getByText("issued · over_credited")).toBeVisible();
    expect(screen.getByText("Unavailable")).toBeVisible();
  });

  it("shows loading, error and empty states for reconciliation", async () => {
    financialServiceMock.reconciliation.mockReturnValue(new Promise(() => {}));
    renderWithProviders(<FinancePage />);
    expect(screen.getByRole("status")).toHaveTextContent(/Loading financial reconciliation/);
    cleanup();
    financialServiceMock.reconciliation.mockRejectedValue(nonRetryable());
    renderWithProviders(<FinancePage />);
    expect(await screen.findByText("Financial reconciliation is unavailable.")).toBeVisible();
    cleanup();
    financialServiceMock.reconciliation.mockResolvedValue({ data: [], meta: { page: 1, per_page: 25, total: 0, last_page: 1 } });
    renderWithProviders(<FinancePage />);
    expect(await screen.findByText("No invoices are available in this scope.")).toBeVisible();
  });

  it("looks up an invoice, loads evidence and issues it", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getByLabelText("Invoice ID"), { target: { value: "inv-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load invoice" }));
    expect(await screen.findByText(/Order ord-1/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Load evidence" }));
    expect(await screen.findByText(/"hash": "abc"/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Issue invoice" }));
    await confirmDialog();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/invoices/inv-1/issue", undefined, { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Invoice issued.")).toBeVisible();
  });

  it("creates an invoice from order and payment ids", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getByLabelText("Order ID"), { target: { value: "ord-9" } });
    fireEvent.change(screen.getAllByLabelText("Payment ID")[0], { target: { value: "pay-9" } });
    fireEvent.click(screen.getByRole("button", { name: "Create invoice" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/invoices", { order_id: "ord-9", payment_id: "pay-9" }, { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Invoice created.")).toBeVisible();
  });

  it("issues and looks up a credit memo", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getByLabelText("Invoice ID"), { target: { value: "inv-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load invoice" }));
    await screen.findByText(/Order ord-1/);
    fireEvent.change(screen.getByLabelText("Credit memo amount in minor units"), { target: { value: "2500" } });
    fireEvent.change(screen.getByLabelText("Credit memo reason"), { target: { value: "Goodwill" } });
    fireEvent.click(screen.getByRole("button", { name: "Issue credit memo" }));
    await confirmDialog();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/invoices/inv-1/credit-memos",
      { amount_minor: 2500, reason: "Goodwill" },
      { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Credit memo issued.")).toBeVisible();
    expect(screen.getByText("Reason: Goodwill")).toBeVisible();

    fireEvent.change(screen.getByLabelText("Credit memo ID"), { target: { value: "cm-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load credit memo" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/credit-memos/cm-1"));
  });

  it("shows the invoice error state and retries the last action", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    apiMock.get.mockRejectedValueOnce(nonRetryable());
    fireEvent.change(screen.getByLabelText("Invoice ID"), { target: { value: "inv-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load invoice" }));
    const retry = await screen.findByRole("button", { name: "Try again" });
    fireEvent.click(retry);
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledTimes(2));
  });

  it("loads a bank-transfer payment, prefills the proof, and captures it", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getAllByLabelText("Payment ID")[1], { target: { value: "pay-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load payment status" }));
    expect(await screen.findByText(/Bank transfer/)).toBeVisible();
    expect((screen.getByLabelText(/Proof reference/) as HTMLInputElement).value).toBe("FT123456");
    fireEvent.click(screen.getByRole("button", { name: "Capture payment" }));
    await confirmDialog();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/v2/payments/pay-1/capture",
      expect.objectContaining({ amount_minor: 10000, proof_reference: "FT123456" }),
      { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText(/Payment pay-1 captured/)).toBeVisible();
  });

  it("requires a proof reference for COD capture", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path.startsWith("/api/v2/payments/")) return Promise.resolve({ data: { data: { ...payment, provider: "cod", proof_reference: "" } } });
      return Promise.resolve({ data: { data: {} } });
    });
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getAllByLabelText("Payment ID")[1], { target: { value: "pay-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load payment status" }));
    expect(await screen.findByText(/COD · capture confirms/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Capture payment" }));
    // The proof-required error renders through ApiState's generic copy.
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("dry-runs and applies reconciliation, and voids a payment", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getAllByLabelText("Payment ID")[1], { target: { value: "pay-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load payment status" }));
    await screen.findByText(/Bank transfer/);
    fireEvent.click(screen.getByRole("button", { name: "Dry-run reconcile" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/payments/reconcile", { apply: false }, { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Reconciliation dry-run complete.")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Apply reconcile" }));
    await confirmDialog();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/payments/reconcile", { apply: true }, { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Reconciliation applied.")).toBeVisible();

    fireEvent.click(screen.getByRole("button", { name: "Void" }));
    await confirmDialog();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/v2/payments/pay-1/void", {}, { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Payment pay-1 voided.")).toBeVisible();
  });
});
