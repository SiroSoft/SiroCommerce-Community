import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi, beforeEach, afterEach } from "vitest";
import { ProductFbt } from "@/components/ProductFbt";
import { ReviewRollup } from "@/components/ReviewRollup";
import { trackStorefrontEvent } from "@/services/storefront-events";

vi.mock("@/services/storefront-events", () => ({ trackStorefrontEvent: vi.fn() }));

const tracked = vi.mocked(trackStorefrontEvent);

const API_BASE = "https://api.example.test";

const SETTINGS_ENABLED = { pdp_enabled: true, cart_enabled: true, max_items: 4, cart_fallback: "hide" };

const CREAM = {
  variant_id: "v2", product_id: "p2", name: "Cream", slug: "cream",
  price_minor: 150000, currency: "VND", image: "/cream.jpg", image_alt: "Cream",
  orders: 5, score: 5,
};
const SERUM = {
  variant_id: "v3", product_id: "p3", name: "Serum", slug: "serum",
  price_minor: 200000, currency: "VND", image: "/serum.jpg", image_alt: "Serum",
  orders: 3, score: 3,
};

interface FetchPlan {
  settings?: Record<string, unknown> | null;
  settingsFail?: boolean;
  affinities?: Record<string, unknown>[] | null;
}

function mockFetch(plan: FetchPlan) {
  const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
    if (String(url).includes("/api/ext/siro/frequently-bought-together/public")) {
      if (plan.settingsFail) return { ok: false, json: async () => ({}) };
      return { ok: true, json: async () => ({ success: true, data: plan.settings ?? SETTINGS_ENABLED }) };
    }
    if (String(url).includes("/affinities")) {
      return { ok: true, json: async () => ({ success: true, message: "Frequently bought together", data: plan.affinities ?? [] }) };
    }
    if (String(url).includes("/cart/add")) {
      return { ok: true, json: async () => ({}) };
    }
    return { ok: false, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

describe("smart skills storefront", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    tracked.mockClear();
    vi.unstubAllGlobals();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
  });

  it("product-fbt renders nothing on cold start", async () => {
    mockFetch({ affinities: [] });
    const { container } = render(<ProductFbt variantIds={["p1"]} />);
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
    expect(tracked).not.toHaveBeenCalled();
  });

  it("product-fbt shows mined pairs with add-all and per-item add", async () => {
    mockFetch({ affinities: [CREAM] });
    render(<ProductFbt variantIds={["p1"]} />);
    expect(await screen.findByText("Cream")).toBeVisible();
    expect(screen.getByRole("button", { name: /add all/i })).toBeVisible();
    expect(screen.getByRole("button", { name: /^add to cart$/i })).toBeVisible();
    await waitFor(() => expect(tracked).toHaveBeenCalledWith(
      "recommendation_impression",
      expect.objectContaining({ recommendation_id: "bought-together-p1", product_id: "p2", source: "co-purchase" }),
    ));
    expect(tracked).toHaveBeenCalledTimes(1);
  });

  it("product-fbt add-all posts once per item then redirects to the cart", async () => {
    const fetchMock = mockFetch({ affinities: [CREAM, SERUM] });
    const assign = vi.fn();
    Object.defineProperty(window, "location", { configurable: true, value: { assign } });
    render(<ProductFbt variantIds={["p1"]} />);
    expect(await screen.findByText("Cream")).toBeVisible();
    expect(screen.getByText("Serum")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /add all/i }));
    await waitFor(() => expect(assign).toHaveBeenCalledWith("/cart?added=1"));
    const posts = fetchMock.mock.calls.filter(([url]) => String(url).includes("/cart/add"));
    expect(posts).toHaveLength(2);
    for (const [, init] of posts) {
      expect(init?.method).toBe("POST");
      const form = init?.body as FormData;
      expect(form.get("quantity")).toBe("1");
      expect(["v2", "v3"]).toContain(form.get("product_id"));
    }
  });

  it("product-fbt hides when pdp_enabled is false", async () => {
    mockFetch({ settings: { ...SETTINGS_ENABLED, pdp_enabled: false }, affinities: [CREAM] });
    const { container } = render(<ProductFbt variantIds={["p1"]} />);
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
    expect(tracked).not.toHaveBeenCalled();
  });

  it("product-fbt shows when the settings fetch fails (fail-open)", async () => {
    mockFetch({ settingsFail: true, affinities: [CREAM] });
    render(<ProductFbt variantIds={["p1"]} />);
    expect(await screen.findByText("Cream")).toBeVisible();
  });

  it("product-fbt caps rendered items at max_items", async () => {
    mockFetch({ settings: { ...SETTINGS_ENABLED, max_items: 1 }, affinities: [CREAM, SERUM] });
    render(<ProductFbt variantIds={["p1"]} />);
    expect(await screen.findByText("Cream")).toBeVisible();
    await waitFor(() => expect(screen.queryByText("Serum")).toBeNull());
  });

  it("product-fbt fetches nothing until scrolled near (IntersectionObserver deferral)", async () => {
    const fetchMock = mockFetch({ affinities: [CREAM] });
    const seen: { callback?: (entries: { isIntersecting: boolean }[]) => void } = {};
    const originalIO = globalThis.IntersectionObserver;
    class MockIO {
      constructor(callback: (entries: { isIntersecting: boolean }[]) => void) {
        seen.callback = callback;
      }
      observe() {}
      disconnect() {}
      unobserve() {}
    }
    vi.stubGlobal("IntersectionObserver", MockIO);
    try {
      render(<ProductFbt variantIds={["p1"]} />);
      await new Promise((resolve) => setTimeout(resolve, 50));
      expect(fetchMock).not.toHaveBeenCalled();
      expect(screen.queryByText("Cream")).toBeNull();
      seen.callback?.([{ isIntersecting: true }]);
      expect(await screen.findByText("Cream")).toBeVisible();
      expect(fetchMock).toHaveBeenCalled();
    } finally {
      if (originalIO === undefined) {
        // jsdom has no IntersectionObserver; remove the stub entirely.
        delete (globalThis as Record<string, unknown>).IntersectionObserver;
      } else {
        vi.stubGlobal("IntersectionObserver", originalIO);
      }
    }
  });

  it("review rollup renders counts, aspects and verbatim excerpts", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({
      success: true, message: "ok", data: {
        product_id: "p1", rating_avg: 4.5, rating_count: 2, pos_count: 1, neg_count: 1,
        aspects: { comfort: { pos: 1, neg: 0 } },
        excerpts: { positive: "Beautiful soft linen", negative: null },
      },
    }), { status: 200, headers: { "Content-Type": "application/json" } })));
    render(<ReviewRollup productId="p1" />);
    expect(await screen.findByText(/Beautiful soft linen/)).toBeVisible();
    expect(screen.getByText("comfort")).toBeVisible();
  });

  it("review rollup renders nothing without a summary", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ success: true, message: "ok", data: null }), { status: 200, headers: { "Content-Type": "application/json" } })));
    const { container } = render(<ReviewRollup productId="p-none" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(container.querySelector(".review-rollup")).toBeNull();
  });
});
