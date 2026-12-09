import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import CustomerWalletAdminPage from "@/app/(dashboard)/customer-wallet/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  saveSettings: vi.fn(),
  overview: vi.fn(),
  wallets: vi.fn(),
  wallet: vi.fn(),
  credit: vi.fn(),
  adjust: vi.fn(),
}));
vi.mock("@/services/customer-wallet.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/customer-wallet.service")>();
  return { ...original, customerWalletService: serviceMock };
});

const walletRow = {
  id: "wallet-1",
  customer_id: "customer-1",
  currency: "VND",
  balance_minor: 160000,
  store_id: "default",
  channel_id: "web",
  created_at: "2026-12-07 10:00:00",
  updated_at: "2026-12-07 11:00:00",
};

function renderPage() {
  return render(
    <I18nProvider>
      <CustomerWalletAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  vi.spyOn(window, "confirm").mockReturnValue(true);
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.settings.mockResolvedValue({
    enabled: true,
    allow_partial: true,
    store_id: "default",
    channel_id: "web",
  });
  serviceMock.overview.mockResolvedValue({
    settings: { enabled: true, allow_partial: true, store_id: "default", channel_id: "web" },
    totals: [{ currency: "VND", wallets: 1, liability_minor: 160000 }],
    recent_entries: [],
  });
  serviceMock.wallets.mockResolvedValue({ wallets: [walletRow], total: 1, limit: 50, offset: 0 });
  serviceMock.wallet.mockResolvedValue({
    wallet: walletRow,
    entries: [
      {
        id: "entry-1",
        wallet_id: "wallet-1",
        customer_id: "customer-1",
        currency: "VND",
        kind: "topup_admin",
        delta_minor: 200000,
        balance_after_minor: 200000,
        reason: "Welcome top-up",
        actor_type: "admin",
        actor_id: "admin@test.local",
        order_id: null,
        reference: null,
        created_at: "2026-12-07 10:00:00",
      },
      {
        id: "entry-2",
        wallet_id: "wallet-1",
        customer_id: "customer-1",
        currency: "VND",
        kind: "order_payment",
        delta_minor: -40000,
        balance_after_minor: 160000,
        reason: "Wallet payment for order",
        actor_type: "customer",
        actor_id: "customer-1",
        order_id: "order-1",
        reference: "tender-1",
        created_at: "2026-12-07 11:00:00",
      },
    ],
    ledger_sum_minor: 160000,
    balanced: true,
  });
  serviceMock.credit.mockResolvedValue({ id: "entry-3", balance_after_minor: 210000 });
  serviceMock.adjust.mockResolvedValue({ id: "entry-4", balance_after_minor: 150000 });
  serviceMock.saveSettings.mockResolvedValue({
    enabled: true,
    allow_partial: false,
    store_id: "default",
    channel_id: "web",
  });
});

afterEach(() => {
  cleanup();
});

describe("customer wallet admin", () => {
  it("renders settings, liability overview and wallet list from the backend", async () => {
    renderPage();
    expect(await screen.findByText("Customer wallet")).toBeInTheDocument();
    expect(await screen.findByText("customer-1")).toBeInTheDocument();
    expect(screen.getAllByText(/160[.,]000/).length).toBeGreaterThan(0);
    expect(screen.getByText(/not wired to a payment provider yet/)).toBeInTheDocument();
  });

  it("opens the ledger drill-down with the reconciliation proof", { timeout: 20000 }, async () => {
    renderPage();
    await screen.findByText("customer-1", undefined, { timeout: 8000 });
    const buttons = await screen.findAllByRole("button", { name: "Ledger" });
    await waitFor(() => expect(buttons[buttons.length - 1]).not.toBeDisabled());
    fireEvent.click(buttons[buttons.length - 1]);
    expect(await screen.findByText(/Ledger balanced/, undefined, { timeout: 8000 })).toBeInTheDocument();
    expect(screen.getByText("Admin top-up")).toBeInTheDocument();
    expect(screen.getByText("Order payment")).toBeInTheDocument();
    expect(screen.getByText("Welcome top-up")).toBeInTheDocument();
  });

  it("credits with integer minor units and a mandatory reason", async () => {
    renderPage();
    await screen.findByText("customer-1");
    fireEvent.change(screen.getByLabelText("Customer ID or email"), { target: { value: "customer-1" } });
    fireEvent.change(screen.getByLabelText("Amount"), { target: { value: "50000" } });
    fireEvent.change(screen.getByLabelText("Reason (required)"), { target: { value: "Goodwill" } });
    fireEvent.click(screen.getByRole("button", { name: "Credit wallet" }));
    await waitFor(() => expect(serviceMock.credit).toHaveBeenCalledTimes(1));
    expect(serviceMock.credit).toHaveBeenCalledWith(
      {
        customer_id: "customer-1",
        currency: "VND",
        amount_minor: 50000,
        reason: "Goodwill",
      },
      expect.any(String),
    );
  });

  it("refuses a movement without a reason before calling the API", async () => {
    renderPage();
    await screen.findByText("customer-1");
    fireEvent.change(screen.getByLabelText("Customer ID or email"), { target: { value: "customer-1" } });
    fireEvent.change(screen.getByLabelText("Amount"), { target: { value: "50000" } });
    fireEvent.click(screen.getByRole("button", { name: "Credit wallet" }));
    await waitFor(() => expect(serviceMock.credit).not.toHaveBeenCalled());
  });

  it("refuses a negative credit and parses thousands separators", async () => {
    renderPage();
    await screen.findByText("customer-1");
    fireEvent.change(screen.getByLabelText("Customer ID or email"), { target: { value: "customer-1" } });
    fireEvent.change(screen.getByLabelText("Amount"), { target: { value: "-50000" } });
    fireEvent.change(screen.getByLabelText("Reason (required)"), { target: { value: "Sneaky" } });
    fireEvent.click(screen.getByRole("button", { name: "Credit wallet" }));
    await waitFor(() => expect(serviceMock.credit).not.toHaveBeenCalled());

    fireEvent.change(screen.getByLabelText("Amount"), { target: { value: "500.000" } });
    fireEvent.click(screen.getByRole("button", { name: "Credit wallet" }));
    await waitFor(() => expect(serviceMock.credit).toHaveBeenCalledTimes(1));
    expect(serviceMock.credit.mock.calls[0][0].amount_minor).toBe(500000);
  });

  it("reuses the same idempotency key when a movement is retried", async () => {
    serviceMock.credit.mockRejectedValueOnce(new Error("timeout"));
    renderPage();
    await screen.findByText("customer-1");
    fireEvent.change(screen.getByLabelText("Customer ID or email"), { target: { value: "customer-1" } });
    fireEvent.change(screen.getByLabelText("Amount"), { target: { value: "50000" } });
    fireEvent.change(screen.getByLabelText("Reason (required)"), { target: { value: "Goodwill" } });
    fireEvent.click(screen.getByRole("button", { name: "Credit wallet" }));
    await waitFor(() => expect(serviceMock.credit).toHaveBeenCalledTimes(1));
    fireEvent.click(screen.getByRole("button", { name: "Credit wallet" }));
    await waitFor(() => expect(serviceMock.credit).toHaveBeenCalledTimes(2));
    expect(serviceMock.credit.mock.calls[0][1]).toBe(serviceMock.credit.mock.calls[1][1]);
  });

  it("keeps customerWallet copy keys in parity across five locales", () => {
    const keys = Object.keys(en.customerWallet).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.customerWallet).sort()).toEqual(keys);
    }
  });
});
