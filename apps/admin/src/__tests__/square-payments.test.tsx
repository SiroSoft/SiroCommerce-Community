import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import SquarePaymentsAdminPage from "@/app/(dashboard)/square-payments/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  saveSettings: vi.fn(),
  payments: vi.fn(),
  capture: vi.fn(),
  refund: vi.fn(),
  void: vi.fn(),
}));
vi.mock("@/services/square-payments.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/square-payments.service")>();
  return { ...original, squarePaymentsService: serviceMock };
});

const settingsRow = {
  gateway: "square",
  label: "Square",
  store_id: "default",
  channel_id: "web",
  enabled: true,
  mode: "sandbox",
  capture_mode: "manual",
  configured: true,
  access_token: "••••1234",
  access_token_configured: true,
  application_id: "••••5678",
  application_id_configured: true,
  location_id: "••••9012",
  location_id_configured: true,
  webhook_signature_key: "••••3456",
  webhook_signature_key_configured: true,
  webhook_notification_url: "https://shop.example.test/api/ext/siro/square-payments/webhook",
  min_amount_minor: 100,
  max_amount_minor: 100000,
  countries: ["US", "CA"],
  currencies: ["USD", "CAD"],
  show_on_checkout: true,
};

const authorizedPayment = {
  id: "sq-pay-1",
  gateway: "square",
  order_id: "ord-1",
  payment_id: "pay-1",
  provider_ref: "sq_fake_1",
  refund_ref: "",
  state: "authorized",
  amount_minor: 12000,
  captured_amount_minor: 0,
  refunded_amount_minor: 0,
  currency: "USD",
  country: "US",
  mode: "sandbox",
  created_at: "2026-12-08 10:00:00",
  updated_at: "2026-12-08 10:00:00",
};

const capturedPayment = {
  ...authorizedPayment,
  id: "sq-pay-2",
  order_id: "ord-2",
  provider_ref: "sq_fake_2",
  state: "captured",
  captured_amount_minor: 12000,
};

function renderPage() {
  return render(
    <I18nProvider>
      <SquarePaymentsAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.settings.mockResolvedValue(settingsRow);
  serviceMock.saveSettings.mockResolvedValue(settingsRow);
  serviceMock.payments.mockResolvedValue([authorizedPayment, capturedPayment]);
  serviceMock.capture.mockResolvedValue({ ...authorizedPayment, state: "captured" });
  serviceMock.refund.mockResolvedValue({ ...capturedPayment, state: "refunded" });
  serviceMock.void.mockResolvedValue({ ...authorizedPayment, state: "cancelled" });
});

afterEach(() => {
  cleanup();
});

describe("square payments admin", () => {
  it("renders masked settings and the payments list", async () => {
    renderPage();
    expect(await screen.findByText("Square Payments")).toBeInTheDocument();
    expect(await screen.findAllByText("ord-1")).not.toHaveLength(0);
    expect(screen.getByDisplayValue("••••1234")).toBeInTheDocument();
    expect(screen.getByDisplayValue("••••5678")).toBeInTheDocument();
    expect(screen.getByDisplayValue("US, CA")).toBeInTheDocument();
    expect(screen.getAllByText("Authorized").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Captured").length).toBeGreaterThan(0);
  });

  it("saves settings with masked credentials unchanged", async () => {
    renderPage();
    await screen.findByText("Square Payments");
    fireEvent.click(await screen.findByText("Save settings"));
    await waitFor(() => expect(serviceMock.saveSettings).toHaveBeenCalled());
    expect(serviceMock.saveSettings).toHaveBeenCalledWith(
      expect.objectContaining({
        enabled: true,
        mode: "sandbox",
        capture_mode: "manual",
        access_token: "••••1234",
        application_id: "••••5678",
        countries: ["US", "CA"],
        currencies: ["USD", "CAD"],
      }),
    );
  });

  it("captures an authorized payment and refunds a captured one", async () => {
    renderPage();
    await screen.findAllByText("ord-1");
    fireEvent.click(screen.getAllByText("Capture")[0]);
    await waitFor(() => expect(serviceMock.capture).toHaveBeenCalledWith("sq-pay-1"));

    fireEvent.click(screen.getAllByText("Refund")[0]);
    await waitFor(() => expect(serviceMock.refund).toHaveBeenCalledWith("sq-pay-2", undefined));
  });

  it("keeps squarePayments copy keys in parity across five locales", () => {
    const keys = Object.keys(en.squarePayments).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.squarePayments).sort()).toEqual(keys);
    }
  });
});
