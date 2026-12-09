import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ShippoAdminPage from "@/app/(dashboard)/shippo-shipping/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  saveSettings: vi.fn(),
  testQuote: vi.fn(),
  shipments: vi.fn(),
  refundLabel: vi.fn(),
  track: vi.fn(),
}));
vi.mock("@/services/shippo.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/shippo.service")>();
  return { ...original, shippoService: serviceMock };
});

const settings = {
  enabled: true,
  mode: "test" as const,
  api_token_masked: "",
  api_token_set: false,
  webhook_secret_masked: "",
  webhook_secret_set: false,
  origin_name: "Siro Store",
  origin_street1: "1 Le Loi",
  origin_city: "Ho Chi Minh City",
  origin_state: "",
  origin_postal_code: "700000",
  origin_country: "VN",
  origin_phone: "",
  origin_email: "",
  carriers: ["usps", "ups"],
  label_file_type: "PDF",
  live_verified: false,
  transport: "fake",
  available_carriers: [
    { code: "usps", label: "USPS", selected: true },
    { code: "ups", label: "UPS", selected: true },
    { code: "fedex", label: "FedEx", selected: false },
    { code: "dhl_express", label: "DHL Express", selected: false },
  ],
  webhook_path: "/api/ext/siro/shippo-shipping/webhook/default/web",
};

const shipment = {
  id: "shp-1",
  order_ref: "ORD-2001",
  carrier: "usps",
  carrier_label: "USPS",
  service: "usps_priority",
  service_label: "USPS Priority Mail",
  tracking_number: "94001234567890",
  tracking_status: "pre_transit",
  label_url: "fake-label:94001234567890",
  destination_country: "US",
  status: "label_purchased",
  refund_status: "",
  amount_minor: 4128,
  currency: "USD",
  source: "fake",
  mode: "test",
  created_at: null,
};

function renderPage() {
  return render(
    <I18nProvider>
      <ShippoAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.settings.mockResolvedValue(settings);
  serviceMock.shipments.mockResolvedValue([shipment]);
  serviceMock.saveSettings.mockResolvedValue(settings);
  serviceMock.testQuote.mockResolvedValue({
    rates: [
      {
        rate_id: "fake-rate-1",
        carrier: "usps",
        service: "usps_ground_advantage",
        service_label: "USPS Ground Advantage",
        amount_minor: 3060,
        currency: "USD",
        eta_days_min: 4,
        eta_days_max: 7,
        zone: "international",
        source: "fake",
        mode: "test",
        shippo_enabled: true,
      },
    ],
    shippo_enabled: true,
    source: "fake",
    live_verified: false,
  });
  serviceMock.track.mockResolvedValue({
    carrier: "usps",
    tracking_number: shipment.tracking_number,
    status: "transit",
    events: [],
    source: "fake",
    mode: "test",
  });
  serviceMock.refundLabel.mockResolvedValue({ ...shipment, status: "refunded", refund_status: "SUCCESS" });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("Shippo admin page", () => {
  it("renders settings, fake note, webhook path and shipments", async () => {
    renderPage();
    expect(await screen.findByTestId("shippo-fake-note")).toHaveTextContent("fake transport");
    expect(screen.getByText(/webhook\/default\/web/)).toBeInTheDocument();
    expect(screen.getAllByText("94001234567890").length).toBeGreaterThan(0);
    expect(screen.getAllByText("USPS Priority Mail").length).toBeGreaterThan(0);
    expect(screen.getByTestId("shippo-api-token")).toHaveValue("");
  });

  it("saves settings without sending an empty token", async () => {
    renderPage();
    await screen.findByTestId("shippo-save");
    fireEvent.click(screen.getByTestId("shippo-save"));
    await waitFor(() => expect(serviceMock.saveSettings).toHaveBeenCalledTimes(1));
    const input = serviceMock.saveSettings.mock.calls[0][0] as Record<string, unknown>;
    expect(input.api_token).toBeUndefined();
    expect(input.webhook_secret).toBeUndefined();
    expect(input.mode).toBe("test");
    expect(input.carriers).toEqual(["usps", "ups"]);
  });

  it("runs a test quote and shows rates", async () => {
    renderPage();
    await screen.findByTestId("shippo-run-quote");
    fireEvent.click(screen.getByTestId("shippo-run-quote"));
    const results = await screen.findByTestId("shippo-quote-results");
    expect(results).toHaveTextContent("USPS Ground Advantage");
    expect(serviceMock.testQuote).toHaveBeenCalledWith("US", 1000);
  });

  it("tracks and refunds a shipment", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    renderPage();
    const trackButtons = await screen.findAllByTestId("shippo-track-shp-1");
    fireEvent.click(trackButtons[0]);
    await waitFor(() => expect(serviceMock.track).toHaveBeenCalledWith("usps", "94001234567890"));
    expect(await screen.findAllByText("transit")).not.toHaveLength(0);

    fireEvent.click(screen.getAllByTestId("shippo-refund-shp-1")[0]);
    await waitFor(() => expect(serviceMock.refundLabel).toHaveBeenCalledWith("shp-1"));
  });

  it("ships shippo copy in all five locales with identical keys", () => {
    const keys = Object.keys(en.shippo).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.shippo).sort()).toEqual(keys);
      for (const value of Object.values(locale.shippo)) {
        expect(value.length).toBeGreaterThan(0);
      }
    }
  });
});
