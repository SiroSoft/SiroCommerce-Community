import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { IntlCarriersQuote } from "@/plugins/intl-carriers";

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
        carrier: "usps",
        service: "first_class_package_international",
        service_label: "USPS First-Class Package International",
        amount_minor: 4560,
        currency: "USD",
        eta_days_min: 10,
        eta_days_max: 18,
        zone: "international",
        source: "fake",
      },
      {
        carrier: "dhl",
        service: "express_worldwide",
        service_label: "DHL Express Worldwide",
        amount_minor: 12720,
        currency: "USD",
        eta_days_min: 4,
        eta_days_max: 6,
        zone: "international",
        source: "fake",
      },
    ],
    source: "fake",
    live_verified: false,
  },
};

function submitQuote(destination = "US", weight = "1.5") {
  fireEvent.change(screen.getByTestId("intl-carriers-destination"), { target: { value: destination } });
  fireEvent.change(screen.getByTestId("intl-carriers-weight"), { target: { value: weight } });
  fireEvent.submit(screen.getByTestId("intl-carriers-form"));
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

describe("IntlCarriersQuote", () => {
  it("quotes enabled carriers on submit and labels rates as estimates", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(QUOTED));
    vi.stubGlobal("fetch", fetchMock);
    render(<IntlCarriersQuote locale="en" />);
    expect(screen.getByTestId("intl-carriers-quote")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    submitQuote();

    const results = await screen.findByTestId("intl-carriers-results");
    expect(results).toHaveTextContent("USPS First-Class Package International");
    expect(results).toHaveTextContent("DHL Express Worldwide");
    expect(results).toHaveTextContent("$45.60");
    expect(results).toHaveTextContent("10–18 days");
    expect(screen.getByTestId("intl-carriers-quote")).toHaveTextContent("Estimated rates");

    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe("https://commerce.test/api/ext/siro/intl-carriers/public/quote");
    expect(JSON.parse(String(init.body))).toEqual({ destination_country: "US", weight_g: 1500 });
  });

  it("shows the empty state when no carrier is enabled", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: { rates: [] } })));
    render(<IntlCarriersQuote locale="en" />);
    submitQuote("DE", "2");
    expect(await screen.findByTestId("intl-carriers-empty")).toBeInTheDocument();
  });

  it("shows an error for invalid input without fetching, and on API failure", async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ success: false }, 422));
    vi.stubGlobal("fetch", fetchMock);
    render(<IntlCarriersQuote locale="en" />);

    submitQuote("USA", "1");
    expect(await screen.findByTestId("intl-carriers-error")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    submitQuote("US", "1");
    expect(await screen.findByTestId("intl-carriers-error")).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });
});
