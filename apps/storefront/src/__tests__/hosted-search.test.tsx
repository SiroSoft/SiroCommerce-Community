import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { HostedSearchBox } from "@/plugins/hosted-search";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const FOUND = {
  success: true,
  data: {
    query: "runner",
    provider: "algolia",
    fallback: false,
    total: 1,
    ids: ["prod-1"],
    items: [
      {
        id: "prod-1",
        name: "Runner Shoes",
        slug: "runner-shoes",
        price_minor: 4999,
        currency: "USD",
        in_stock: true,
      },
    ],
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

describe("hosted search header box", () => {
  it("renders localized copy and fetches nothing until two characters", () => {
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    render(<HostedSearchBox locale="en" />);
    expect(screen.getByTestId("hosted-search-input")).toHaveAttribute("placeholder", "Search products…");
    expect(screen.getByTestId("hosted-search-submit")).toHaveTextContent("Search");
    fireEvent.change(screen.getByTestId("hosted-search-input"), { target: { value: "r" } });
    expect(fetchMock).not.toHaveBeenCalled();
    expect(screen.queryByTestId("hosted-search-panel")).not.toBeInTheDocument();
  });

  it("shows provider results linking to the product page", async () => {
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse(FOUND));
    vi.stubGlobal("fetch", fetchMock);
    render(<HostedSearchBox locale="en" />);
    fireEvent.change(screen.getByTestId("hosted-search-input"), { target: { value: "runner" } });

    const item = await screen.findByTestId("hosted-search-item", {}, { timeout: 3000 });
    expect(item).toHaveAttribute("href", "/product/runner-shoes");
    expect(item).toHaveTextContent("Runner Shoes");
    expect(item).toHaveTextContent("In stock");
    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toContain("https://commerce.test/api/ext/siro/hosted-search/search?q=runner");
    expect((init.headers as Record<string, string>)["X-Store-Id"]).toBe("store-1");
  });

  it("shows the empty state for no hits", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn().mockResolvedValue(
        jsonResponse({ success: true, data: { query: "zzz", provider: "native", fallback: true, total: 0, ids: [], items: [] } }),
      ),
    );
    render(<HostedSearchBox locale="en" />);
    fireEvent.change(screen.getByTestId("hosted-search-input"), { target: { value: "zzz" } });
    expect(await screen.findByText(/No products found/, {}, { timeout: 3000 })).toBeInTheDocument();
  });

  it("shows the error state when the search endpoint fails", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue(jsonResponse({ success: false }, 500)));
    render(<HostedSearchBox locale="en" />);
    fireEvent.change(screen.getByTestId("hosted-search-input"), { target: { value: "runner" } });
    expect(await screen.findByRole("alert", {}, { timeout: 3000 })).toHaveTextContent(/Search is unavailable/);
  });
});
