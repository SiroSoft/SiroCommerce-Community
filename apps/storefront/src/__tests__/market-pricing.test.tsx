import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { MarketPricingPdp } from "@/plugins/market-pricing";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const MARKETS = {
  success: true,
  data: {
    enabled: true,
    base_currency: "USD",
    markets: [
      { market_code: "eu", name: "Europe", currency: "EUR", enabled: true },
      { market_code: "jp", name: "Japan", currency: "JPY", enabled: true },
    ],
  },
};

function pricesFor(marketCode: string) {
  if (marketCode === "jp") {
    return {
      success: true,
      data: {
        market_code: "jp",
        prices: [
          {
            variant_id: "var-1",
            market_code: "jp",
            price_minor: 15599,
            compare_price_minor: null,
            currency: "JPY",
            source: "converted",
            base_price_minor: 10000,
            base_currency: "USD",
          },
        ],
      },
    };
  }
  return {
    success: true,
    data: {
      market_code: "eu",
      prices: [
        {
          variant_id: "var-1",
          market_code: "eu",
          price_minor: 9299,
          compare_price_minor: 11099,
          currency: "EUR",
          source: "converted",
          base_price_minor: 10000,
          base_currency: "USD",
        },
      ],
    },
  };
}

function stubFetch(prices: (marketCode: string) => unknown = pricesFor) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input));
    if (url.pathname.endsWith("/public/markets")) return jsonResponse(MARKETS);
    const body = JSON.parse(String(init?.body ?? "{}")) as { market_code?: string };
    return jsonResponse(prices(body.market_code ?? "eu"));
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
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

describe("MarketPricingPdp", () => {
  it("renders the converted market price with compare price and market selector", async () => {
    const fetchMock = stubFetch();
    render(<MarketPricingPdp locale="en" data={{ productId: "prod-1" }} />);

    expect(await screen.findByTestId("market-pricing-pdp")).toHaveTextContent("Price in Europe:");
    expect(screen.getByTestId("market-pricing-price")).toHaveTextContent("€92.99");
    expect(screen.getByTestId("market-pricing-compare")).toHaveTextContent("€110.99");
    expect(screen.getByTestId("market-pricing-select")).toBeInTheDocument();
    expect(screen.queryByTestId("market-pricing-fallback-note")).not.toBeInTheDocument();

    const marketsCall = fetchMock.mock.calls.find(([url]) =>
      new URL(String(url)).pathname.endsWith("/public/markets"),
    );
    expect(marketsCall).toBeDefined();
    const headers = new Headers(marketsCall?.[1]?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
  });

  it("switches market and re-resolves prices in that currency", async () => {
    stubFetch();
    render(<MarketPricingPdp locale="en" data={{ productId: "prod-1" }} />);
    expect(await screen.findByTestId("market-pricing-price")).toHaveTextContent("€92.99");

    fireEvent.change(screen.getByTestId("market-pricing-select"), { target: { value: "jp" } });
    expect(await screen.findByTestId("market-pricing-price")).toHaveTextContent("¥15,599");
    expect(screen.getByTestId("market-pricing-pdp")).toHaveTextContent("Price in Japan:");
  });

  it("shows the fallback note for base-currency fallback prices", async () => {
    stubFetch(() => ({
      success: true,
      data: {
        market_code: "eu",
        prices: [
          {
            variant_id: "var-1",
            market_code: "eu",
            price_minor: 10000,
            compare_price_minor: null,
            currency: "USD",
            source: "base_fallback",
            base_price_minor: 10000,
            base_currency: "USD",
          },
        ],
      },
    }));
    render(<MarketPricingPdp locale="en" data={{ productId: "prod-1" }} />);
    expect(await screen.findByTestId("market-pricing-price")).toHaveTextContent("$100.00");
    expect(screen.getByTestId("market-pricing-fallback-note")).toHaveTextContent("base currency");
  });

  it("hides unavailable prices and renders nothing when disabled", async () => {
    stubFetch(() => ({
      success: true,
      data: {
        market_code: "eu",
        prices: [
          {
            variant_id: "var-1",
            market_code: "eu",
            price_minor: 10000,
            compare_price_minor: null,
            currency: "USD",
            source: "unavailable",
            base_price_minor: 10000,
            base_currency: "USD",
          },
        ],
      },
    }));
    const unavailable = render(<MarketPricingPdp locale="en" data={{ productId: "prod-1" }} />);
    await vi.waitFor(() => expect(unavailable.container).toBeEmptyDOMElement());

    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({ success: true, data: { enabled: false, base_currency: "USD", markets: [] } }),
      ),
    );
    const disabled = render(<MarketPricingPdp locale="en" data={{ productId: "prod-1" }} />);
    await vi.waitFor(() => expect(disabled.container).toBeEmptyDOMElement());
  });
});
