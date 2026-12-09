import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import SmsNotificationsAdminPage from "@/app/(dashboard)/sms-notifications/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  saveSettings: vi.fn(),
  status: vi.fn(),
  messages: vi.fn(),
  consents: vi.fn(),
  testSend: vi.fn(),
  retryMessage: vi.fn(),
  processRetries: vi.fn(),
  optOut: vi.fn(),
}));
vi.mock("@/services/sms-notifications.service", async (importOriginal) => {
  const original =
    await importOriginal<typeof import("@/services/sms-notifications.service")>();
  return { ...original, smsNotificationsService: serviceMock };
});

const templates = Object.fromEntries(
  ["placed", "paid", "shipped", "delivered", "cancelled", "refunded", "otp", "test"].map(
    (event) => [
      event,
      Object.fromEntries(
        ["en", "vi", "ja", "de", "zh"].map((locale) => [
          locale,
          `${event} template ${locale} {order_number}`,
        ]),
      ),
    ],
  ),
);

const settings = {
  enabled: true,
  provider: "fake",
  sandbox: true,
  sender_id: "SiroShop",
  store_name: "Siro Shop",
  default_country_code: "+84",
  twilio_account_sid: "",
  twilio_auth_token: "••••4321",
  has_twilio_auth_token: true,
  vonage_api_key: "",
  has_vonage_api_key: false,
  vonage_api_secret: "",
  has_vonage_api_secret: false,
  webhook_secret: "••••9876",
  has_webhook_secret: true,
  events: {
    placed: true,
    paid: true,
    shipped: true,
    delivered: true,
    cancelled: true,
    refunded: true,
  },
  templates,
  otp_enabled: true,
  rate_limit_per_hour: 10,
  daily_cap: 1000,
  configured: true,
};

function renderPage() {
  return render(
    <I18nProvider>
      <SmsNotificationsAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({
    user: { role: "admin" } as never,
    isAuthenticated: true,
    isLoading: false,
  });
  serviceMock.settings.mockResolvedValue(settings);
  serviceMock.saveSettings.mockResolvedValue(settings);
  serviceMock.status.mockResolvedValue({
    enabled: true,
    provider: "fake",
    configured: true,
    sandbox: true,
    otp_enabled: true,
    events: settings.events,
    messages: { sent: 3, delivered: 2, failed: 1 },
    consents: { opted_in: 5, opted_out: 1 },
  });
  serviceMock.messages.mockResolvedValue({
    messages: [
      {
        id: "msg-1",
        order_id: "ord1",
        phone: "+84•••••567",
        event_type: "placed",
        locale: "vi",
        provider: "fake",
        status: "failed",
        body: "Siro Shop: Đã nhận đơn SC-ord1.",
        provider_message_id: "fake_abc",
        attempts: 1,
        next_retry_at: "2026-12-07 15:00:00",
        last_error: "twilio send failed with status 500",
        sent_at: null,
        created_at: "2026-12-07 14:00:00",
      },
    ],
    total: 1,
    limit: 50,
    offset: 0,
  });
  serviceMock.consents.mockResolvedValue({
    consents: [
      {
        id: "consent-1",
        phone: "+84•••••567",
        customer_id: "cust-1",
        locale: "vi",
        status: "opted_in",
        source: "checkout",
        consent_at: "2026-12-07 14:00:00",
        opt_out_at: null,
        updated_at: "2026-12-07 14:00:00",
      },
    ],
    total: 1,
    limit: 50,
    offset: 0,
  });
  serviceMock.testSend.mockResolvedValue({ id: "msg-2", status: "sent" });
  serviceMock.retryMessage.mockResolvedValue({ id: "msg-1", status: "sent" });
  serviceMock.processRetries.mockResolvedValue({ processed: 1, sent: 1, failed: 0 });
  serviceMock.optOut.mockResolvedValue({ id: "consent-1", status: "opted_out" });
});

afterEach(() => {
  cleanup();
});

describe("SMS notifications admin", () => {
  it("shows sandbox warning, masked credentials and delivery log", async () => {
    renderPage();
    expect(await screen.findByText(/Sandbox provider/)).toBeInTheDocument();
    expect(screen.getByDisplayValue("••••4321")).toBeInTheDocument();
    expect(screen.queryByDisplayValue(/twilio-token/)).not.toBeInTheDocument();
    expect(await screen.findByText("Siro Shop: Đã nhận đơn SC-ord1.")).toBeInTheDocument();
    expect(screen.getAllByText("+84•••••567").length).toBeGreaterThan(0);
    expect(screen.getByRole("button", { name: "Retry" })).toBeInTheDocument();
  }, 30_000);

  it("saves settings with event toggles and templates", async () => {
    renderPage();
    await screen.findByText("Sandbox provider", { exact: false });
    const shipped = screen
      .getAllByLabelText("Shipped")
      .find((el) => (el as HTMLInputElement).type === "checkbox");
    if (!shipped) throw new Error("shipped toggle missing");
    fireEvent.click(shipped);
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(serviceMock.saveSettings).toHaveBeenCalled());
    const payload = serviceMock.saveSettings.mock.calls[0][0];
    expect(payload.events.shipped).toBe(false);
    expect(payload.provider).toBe("fake");
    expect(payload.templates.placed.en).toContain("{order_number}");
    // Masked credential is sent back as placeholder (backend keeps it).
    expect(payload.twilio_auth_token).toBe("••••4321");
  }, 30_000);

  it("sends a test SMS and retries a failed message", async () => {
    renderPage();
    const phone = await screen.findByLabelText(/Phone \(E\.164/);
    fireEvent.change(phone, { target: { value: "+84901234567" } });
    fireEvent.click(screen.getByRole("button", { name: "Send test" }));
    await waitFor(() =>
      expect(serviceMock.testSend).toHaveBeenCalledWith("+84901234567", "en"),
    );
    fireEvent.click(await screen.findByRole("button", { name: "Retry" }));
    await waitFor(() => expect(serviceMock.retryMessage).toHaveBeenCalledWith("msg-1"));
  }, 30_000);

  it("keeps smsNotifications locale keys in parity across en/vi/de/ja/zh", () => {
    const keys = (locale: typeof en) => Object.keys(locale.smsNotifications).sort();
    const expected = keys(en);
    expect(expected.length).toBeGreaterThan(50);
    expect(keys(viLocale as typeof en)).toEqual(expected);
    expect(keys(de as typeof en)).toEqual(expected);
    expect(keys(ja as typeof en)).toEqual(expected);
    expect(keys(zh as typeof en)).toEqual(expected);
  });
});
