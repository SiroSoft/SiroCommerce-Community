import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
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
  ],
  meta: { page: 1, per_page: 25, total: 1, last_page: 1 },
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
    if (path.startsWith("/api/v2/payments/")) return Promise.resolve({ data: { data: payment } });
    return Promise.resolve({ data: { data: {} } });
  });
  apiMock.post.mockImplementation((path: string) => {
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

async function loadPayment() {
  renderWithProviders(<FinancePage />);
  await screen.findByText("INV-001");
  const paymentInputs = screen.getAllByLabelText("Payment ID");
  fireEvent.change(paymentInputs[1], { target: { value: "pay-1" } });
  fireEvent.click(screen.getByRole("button", { name: "Load payment status" }));
  await screen.findByText("Payment status loaded.");
}

describe("finance page gaps", () => {
  it("retries a failed payment load", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    apiMock.get.mockRejectedValueOnce(nonRetryable());
    const paymentInputs = screen.getAllByLabelText("Payment ID");
    fireEvent.change(paymentInputs[1], { target: { value: "pay-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load payment status" }));
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Payment status loaded.")).toBeVisible();
    // The retry path reloads the payment but does not re-prefill the proof
    // reference (only the explicit load does).
    expect(screen.getByLabelText("Proof reference (bank transfer required)")).toHaveValue("");
  });

  it("shows the error again when the retry load also fails", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    apiMock.get.mockImplementation((path: string) => {
      if (path.startsWith("/api/v2/payments/")) return Promise.reject(nonRetryable());
      if (path.startsWith("/api/admin/invoices/inv-1/evidence")) return Promise.resolve({ data: { data: { hash: "abc" } } });
      if (path.startsWith("/api/admin/invoices/")) return Promise.resolve({ data: { data: invoice } });
      return Promise.resolve({ data: { data: {} } });
    });
    const paymentInputs = screen.getAllByLabelText("Payment ID");
    fireEvent.change(paymentInputs[1], { target: { value: "pay-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load payment status" }));
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(
      apiMock.get.mock.calls.filter(([path]) => String(path).startsWith("/api/v2/payments/")).length,
    ).toBe(2));
    expect(screen.getByText("Not found")).toBeVisible();
  });

  it("retries a failed dry-run reconcile", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    apiMock.post.mockRejectedValueOnce(nonRetryable());
    fireEvent.click(screen.getByRole("button", { name: "Dry-run reconcile" }));
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Reconciliation dry-run complete.")).toBeVisible();
    expect(screen.getByText(/"fixed": 1/)).toBeVisible();
  });

  it("edits the capture amount and proof reference inputs", async () => {
    await loadPayment();
    const amountInput = screen.getByLabelText("Capture amount (minor, optional)");
    fireEvent.change(amountInput, { target: { value: "5000" } });
    expect(amountInput).toHaveValue(5000);
    const proofInput = screen.getByLabelText("Proof reference (bank transfer required)");
    fireEvent.change(proofInput, { target: { value: "FT999999" } });
    expect(proofInput).toHaveValue("FT999999");
    fireEvent.click(screen.getByRole("button", { name: "Capture payment" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(/Capture payment pay-1 with proof FT999999/)).toBeVisible();
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/v2/payments/pay-1/capture",
      { amount_minor: 5000, currency: "USD", proof_reference: "FT999999" },
      { idempotencyKey: "idem-1" },
    ));
    expect(await screen.findByText("Payment pay-1 captured (proof FT999999).")).toBeVisible();
  });

  it("cancels the apply-reconciliation confirmation", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.click(screen.getByRole("button", { name: "Apply reconcile" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(/Apply payment reconciliation fixes/)).toBeVisible();
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/admin/payments/reconcile", expect.anything(), expect.anything());
  });

  it("cancels the issue-credit-memo confirmation", async () => {
    renderWithProviders(<FinancePage />);
    await screen.findByText("INV-001");
    fireEvent.change(screen.getByLabelText("Invoice ID"), { target: { value: "inv-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load invoice" }));
    await screen.findByText("Order ord-1 · Payment pay-1");
    fireEvent.change(screen.getByLabelText("Credit memo amount in minor units"), { target: { value: "2500" } });
    fireEvent.click(screen.getByRole("button", { name: "Issue credit memo" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText(/Issue a credit memo of 2500/)).toBeVisible();
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiMock.post).not.toHaveBeenCalledWith(expect.stringContaining("/credit-memos"), expect.anything(), expect.anything());
  });
});
