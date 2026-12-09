import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import AdyenPaymentsPage from "@/app/(dashboard)/adyen-payments/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  saveSettings: vi.fn(),
  sessions: vi.fn(),
}));
vi.mock("@/services/adyen-payments.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/adyen-payments.service")>();
  return { ...original, adyenService: serviceMock };
});

const settings = {
  enabled: true,
  mode: "sandbox" as const,
  configured: true,
  webhook_configured: true,
  api_key: "••••1234",
  api_key_configured: true,
  merchant_account: "••••hant",
  merchant_account_configured: true,
  hmac_key: "••••eeff",
  hmac_key_configured: true,
  client_key: "••••1234",
  client_key_configured: true,
  live_prefix: "",
  return_url: "https://shop.example/checkout/adyen-return",
  currencies: ["EUR", "USD"],
  countries: ["NL", "DE"],
  min_amount_minor: 0,
  max_amount_minor: 100000,
  auto_capture: true,
  show_on_checkout: true,
};

const session = {
  id: "ses-1",
  order_id: "ord-1",
  reference: "SC-ADY-1",
  session_id: "CS_fake_abc123",
  psp_reference: "psp_test_123",
  state: "captured",
  amount_minor: 12000,
  captured_amount_minor: 12000,
  refunded_amount_minor: 0,
  currency: "EUR",
  mode: "sandbox",
  created_at: "2026-12-08 15:00:00",
};

function renderPage() {
  return render(
    <I18nProvider>
      <AdyenPaymentsPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.settings.mockResolvedValue(settings);
  serviceMock.sessions.mockResolvedValue([session]);
  serviceMock.saveSettings.mockResolvedValue(settings);
});

afterEach(() => {
  cleanup();
});

describe("adyen payments admin", () => {
  it("renders settings with masked credentials, fake note and sessions", async () => {
    renderPage();
    expect(await screen.findByTestId("adyen-fake-note")).toBeInTheDocument();
    expect(screen.getByText("Adyen payments")).toBeInTheDocument();
    expect(screen.getByTestId("adyen-api-key")).toHaveAttribute("placeholder", "••••1234");
    expect(screen.getByTestId("adyen-currencies")).toHaveValue("EUR, USD");
    expect(await screen.findByText("SC-ADY-1")).toBeInTheDocument();
    expect(screen.getByText("captured")).toBeInTheDocument();
  });

  it("saves settings without resending blank credentials", async () => {
    renderPage();
    await screen.findByTestId("adyen-save");
    fireEvent.change(screen.getByTestId("adyen-currencies"), { target: { value: "EUR, GBP" } });
    fireEvent.click(screen.getByTestId("adyen-save"));
    await waitFor(() => expect(serviceMock.saveSettings).toHaveBeenCalledTimes(1));
    const input = serviceMock.saveSettings.mock.calls[0][0] as Record<string, unknown>;
    expect(input.currencies).toEqual(["EUR", "GBP"]);
    expect(input).not.toHaveProperty("api_key");
    expect(input).not.toHaveProperty("hmac_key");
  });

  it("shows the load error when the extension is not enabled", async () => {
    serviceMock.settings.mockRejectedValue(new Error("404"));
    renderPage();
    expect(await screen.findByRole("alert")).toHaveTextContent(/Adyen Payments extension/);
  });

  it("has adyen copy in all five locales with identical keys", () => {
    const keys = Object.keys(en.adyen).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.adyen).sort()).toEqual(keys);
      for (const value of Object.values(locale.adyen)) {
        expect(value.length).toBeGreaterThan(0);
      }
    }
  });
});
