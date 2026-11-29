import "@testing-library/jest-dom/vitest";
import { render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi, beforeEach, afterEach } from "vitest";
import { FbtCartBlock } from "@/plugins/frequently-bought-together/FbtCartBlock";
import { trackStorefrontEvent } from "@/services/storefront-events";

vi.mock("@/services/storefront-events", () => ({ trackStorefrontEvent: vi.fn() }));

const tracked = vi.mocked(trackStorefrontEvent);

const API_BASE = "https://api.example.test";

const SETTINGS_ENABLED = { pdp_enabled: true, cart_enabled: true, max_items: 4, cart_fallback: "hide" };

function item(variantId: string, productId: string, name: string, slug: string, score: number, orders = score) {
  return {
    variant_id: variantId, product_id: productId, name, slug,
    price_minor: 100000, currency: "VND", image: `/${slug}.jpg`, image_alt: name,
    orders, score,
  };
}

interface FetchPlan {
  settings?: Record<string, unknown> | null;
  settingsFail?: boolean;
  affinities?: Record<string, Record<string, unknown>[]>;
}

function mockFetch(plan: FetchPlan) {
  const fetchMock = vi.fn(async (url: string) => {
    if (String(url).includes("/api/ext/siro/frequently-bought-together/public")) {
      if (plan.settingsFail) return { ok: false, json: async () => ({}) };
      return { ok: true, json: async () => ({ success: true, data: plan.settings ?? SETTINGS_ENABLED }) };
    }
    const match = String(url).match(/\/api\/products\/([^/]+)\/affinities/);
    if (match) {
      return {
        ok: true,
        json: async () => ({ success: true, message: "Frequently bought together", data: plan.affinities?.[match[1]!] ?? [] }),
      };
    }
    return { ok: false, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

function renderBlock(data: Record<string, unknown>, plan: FetchPlan) {
  const fetchMock = mockFetch(plan);
  const utils = render(<FbtCartBlock locale="en" data={data} />);
  return { ...utils, fetchMock };
}

describe("frequently-bought-together cart block", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    tracked.mockClear();
    vi.unstubAllGlobals();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
  });

  it("merges affinities across line variants, dedupes, excludes in-cart items, sorts by score", async () => {
    renderBlock(
      { lineVariantIds: ["v-a", "v-b"], lineProductIds: ["p-a", "p-b"] },
      {
        affinities: {
          "v-a": [item("v-c", "p-c", "Cream", "cream", 5), item("v-d", "p-d", "Toner", "toner", 3), item("v-a", "p-a", "Serum", "serum", 9)],
          "v-b": [item("v-c", "p-c", "Cream", "cream", 5), item("v-e", "p-e", "Mask", "mask", 8)],
        },
      },
    );
    expect(await screen.findByText("Mask")).toBeVisible();
    expect(screen.getByText("Cream")).toBeVisible();
    expect(screen.getByText("Toner")).toBeVisible();
    // In-cart item never renders, even with the highest score.
    expect(screen.queryByText("Serum")).toBeNull();
    // Dedupe: Cream appears once despite two sources.
    expect(screen.getAllByText("Cream")).toHaveLength(1);
    // Sort: Mask (8) before Cream (5) before Toner (3).
    const names = screen.getAllByRole("link").map((link) => link.textContent ?? "");
    const order = ["Mask", "Cream", "Toner"].map((name) => names.findIndex((text) => text.includes(name)));
    expect(order[0]).toBeLessThan(order[1]!);
    expect(order[1]).toBeLessThan(order[2]!);
    // Per-item Add posts the variant id, not the product id.
    const form = screen.getByText("Cream").closest("li")?.querySelector("form");
    expect(form?.getAttribute("action")).toBe("/cart/add");
    expect(form?.querySelector('input[name="product_id"]')?.getAttribute("value")).toBe("v-c");
    await waitFor(() => expect(tracked).toHaveBeenCalledWith(
      "recommendation_impression",
      expect.objectContaining({ recommendation_id: "fbt-cart-v-e", product_id: "p-e", source: "co-purchase" }),
    ));
    expect(tracked).toHaveBeenCalledTimes(1);
  });

  it("caps rendered items at max_items", async () => {
    renderBlock(
      { lineVariantIds: ["v-a"], lineProductIds: ["p-a"] },
      {
        settings: { ...SETTINGS_ENABLED, max_items: 1 },
        affinities: { "v-a": [item("v-c", "p-c", "Cream", "cream", 5), item("v-d", "p-d", "Toner", "toner", 3)] },
      },
    );
    expect(await screen.findByText("Cream")).toBeVisible();
    await waitFor(() => expect(screen.queryByText("Toner")).toBeNull());
  });

  it("renders nothing when affinities are empty", async () => {
    const { container } = renderBlock(
      { lineVariantIds: ["v-a"], lineProductIds: ["p-a"] },
      { affinities: { "v-a": [] } },
    );
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
    expect(tracked).not.toHaveBeenCalled();
  });

  it("renders nothing when cart_enabled is false", async () => {
    const { container } = renderBlock(
      { lineVariantIds: ["v-a"], lineProductIds: ["p-a"] },
      { settings: { ...SETTINGS_ENABLED, cart_enabled: false }, affinities: { "v-a": [item("v-c", "p-c", "Cream", "cream", 5)] } },
    );
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
  });

  it("renders nothing when the settings fetch fails (fail-closed)", async () => {
    const { container } = renderBlock(
      { lineVariantIds: ["v-a"], lineProductIds: ["p-a"] },
      { settingsFail: true, affinities: { "v-a": [item("v-c", "p-c", "Cream", "cream", 5)] } },
    );
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
  });

  it("renders nothing without line variant ids", async () => {
    const { container, fetchMock } = renderBlock({ lineVariantIds: [], lineProductIds: [] }, {});
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("fetches at most 4 distinct line variants", async () => {
    const { container, fetchMock } = renderBlock(
      { lineVariantIds: ["v-1", "v-2", "v-3", "v-4", "v-5", "v-6"], lineProductIds: [] },
      { affinities: {} },
    );
    await waitFor(() => {
      const affinityCalls = fetchMock.mock.calls
        .map(([url]) => String(url))
        .filter((url) => url.includes("/affinities"));
      expect(affinityCalls).toHaveLength(4);
    });
    const affinityCalls = fetchMock.mock.calls
      .map(([url]) => String(url))
      .filter((url) => url.includes("/affinities"));
    expect(affinityCalls.map((url) => url.match(/\/products\/([^/]+)\/affinities/)?.[1])).toEqual(["v-1", "v-2", "v-3", "v-4"]);
    await waitFor(() => expect(container.querySelector(".sf-fbt")).toBeNull());
  });
});
