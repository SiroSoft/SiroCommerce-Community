import "@testing-library/jest-dom/vitest";
import { render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AdyenCheckout } from "@/plugins/adyen-payments";
import { fetchAdyenPublic } from "@/plugins/adyen-payments/api";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const PUBLIC_ENABLED = {
  success: true,
  data: {
    provider: "adyen",
    gateway: "adyen",
    label: "Adyen",
    enabled: true,
    mode: "sandbox",
    configured: true,
    client_key: "test_clientkey1234",
    currencies: ["EUR", "USD"],
    countries: ["NL", "DE"],
    min_amount_minor: 0,
    max_amount_minor: 100000,
    auto_capture: true,
    show_on_checkout: true,
  },
};

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "USD");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
});

describe("adyen payments checkout slot", () => {
  it("renders checkout messaging with currencies and test note when enabled", async () => {
    const fetchMock = vi.fn(async () => jsonResponse(PUBLIC_ENABLED));
    vi.stubGlobal("fetch", fetchMock);
    render(<AdyenCheckout />);
    expect(await screen.findByTestId("adyen-checkout")).toBeInTheDocument();
    expect(screen.getByText("Pay with Adyen")).toBeInTheDocument();
    expect(screen.getByTestId("adyen-currencies")).toHaveTextContent("EUR, USD");
    expect(screen.getByTestId("adyen-sandbox-note")).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledWith(
      "https://commerce.test/api/ext/siro/adyen-payments/public",
      expect.objectContaining({ method: "GET" }),
    );
  });

  it("renders nothing when disabled or hidden on checkout", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({ success: true, data: { ...PUBLIC_ENABLED.data, enabled: false, client_key: "" } }),
      ),
    );
    const { container } = render(<AdyenCheckout />);
    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it("api client parses the public payload and never exposes secrets", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(PUBLIC_ENABLED)));
    const data = await fetchAdyenPublic();
    expect(data?.enabled).toBe(true);
    expect(data?.client_key).toBe("test_clientkey1234");
    expect(data?.currencies).toEqual(["EUR", "USD"]);
    expect(JSON.stringify(data)).not.toContain("secret");
  });
});
