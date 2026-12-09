import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ShippoShippingQuote } from "@/plugins/shippo-shipping";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const QUOTED = {
  success: true,
  data: {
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
      },
      {
        rate_id: "fake-rate-2",
        carrier: "ups",
        service: "ups_ground",
        service_label: "UPS Ground",
        amount_minor: 4128,
        currency: "USD",
        eta_days_min: 3,
        eta_days_max: 7,
        zone: "international",
        source: "fake",
      },
    ],
    source: "fake",
    live_verified: false,
  },
};

function submitQuote(destination = "US", weight = "1.5") {
  fireEvent.change(screen.getByTestId("shippo-shipping-destination"), { target: { value: destination } });
  fireEvent.change(screen.getByTestId("shippo-shipping-weight"), { target: { value: weight } });
  fireEvent.submit(screen.getByTestId("shippo-shipping-form"));
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "USD");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("ShippoShippingQuote", () => {
  it("quotes carriers on submit and labels rates as estimates", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(QUOTED));
    vi.stubGlobal("fetch", fetchMock);
    render(<ShippoShippingQuote locale="en" />);
    expect(screen.getByTestId("shippo-shipping-quote")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    submitQuote();

    const results = await screen.findByTestId("shippo-shipping-results");
    expect(results).toHaveTextContent("USPS Ground Advantage");
    expect(results).toHaveTextContent("UPS Ground");
    expect(results).toHaveTextContent("$30.60");
    expect(results).toHaveTextContent("4–7 days");
    expect(screen.getByTestId("shippo-shipping-quote")).toHaveTextContent("Estimated rates");

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe("https://commerce.test/api/ext/siro/shippo-shipping/public/quote");
    expect(JSON.parse(String(init.body))).toEqual({ destination_country: "US", weight_g: 1500 });
  });

  it("shows the empty state when Shippo is disabled", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: { rates: [] } })));
    render(<ShippoShippingQuote locale="en" />);
    submitQuote("DE", "2");
    expect(await screen.findByTestId("shippo-shipping-empty")).toBeInTheDocument();
  });

  it("shows an error for invalid input without fetching, and on API failure", async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ success: false }, 422));
    vi.stubGlobal("fetch", fetchMock);
    render(<ShippoShippingQuote locale="en" />);

    submitQuote("USA", "1");
    expect(await screen.findByTestId("shippo-shipping-error")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    submitQuote("US", "1");
    expect(await screen.findByTestId("shippo-shipping-error")).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });
});
