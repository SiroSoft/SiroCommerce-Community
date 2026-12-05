import { afterEach, describe, expect, it, vi } from "vitest";
import { CatalogRequestError, createApiCatalog, fixtureCatalog } from "@/services/catalog";

function response(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { "Content-Type": "application/json" } });
}

const envelope = (data: unknown, meta: Record<string, unknown> = {}) =>
  response({ success: true, message: "ok", data, meta });

function apiCatalog(fetch: typeof globalThis.fetch) {
  return createApiCatalog({ baseUrl: "https://api.example.test", fetch, scope: { store_id: "store", channel_id: "web", locale: "en", currency: "USD" } });
}

const RICH_PRODUCT = {
  id: "p-99", name: "Deluxe kit", slug: "deluxe-kit", status: "active", category: "home",
  price: 10000, currency: "USD", image: "/catalog/b2c/linen-mandarin-shirt-front.svg",
  images: [
    { url: "https://www.youtube.com/watch?v=abc123", type: "youtube", alt: "Demo video" },
    { url: "https://cdn.example.test/clip.mp4", type: "video" },
    { url: "clip2.webm" },
    { url: "https://www.youtube.com/watch?v=abc123", type: "youtube" },
    { url: "https://vimeo.com/12345" },
  ],
  site: { id: "s-1", name: "Site", locale: "en", currency: "USD" },
  delivery: { mode: "physical", state: "available", scheduled_for: "2026-01-05", message: "Fast", warehouse: "HN", reservation: "reserved" },
  subscription_plans: [{ id: "sp-1", name: "Monthly", interval: "month", price: 9000, currency: "USD", interval_count: 1, trial_period: "day", trial_period_count: 7 }],
  bundle_components: [{ id: "bc-1", name: "Mug", quantity: 2, required: true, options: ["red", "blue"] }],
  grouped_items: [{ variant_id: "g-1", name: "Add-on", price_minor: 500, currency: "USD", slug: "add-on", image: "/x.svg", stock: 3, backorderable: true }],
  booking: { variant_id: "bk-1", slots_count: 2, delivery: { mode: "scheduled" } },
};

describe("catalog coverage gaps", () => {
  afterEach(() => {
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
  });

  it("returns no vendor from the empty fixture registry", async () => {
    // getVendor is optional on CatalogAdapter but the fixture implements it.
    const getVendor = fixtureCatalog.getVendor;
    expect(getVendor).toBeDefined();
    await expect(getVendor!("any-vendor")).resolves.toBeUndefined();
    const controller = new AbortController();
    controller.abort();
    await expect(getVendor!("any-vendor", controller.signal)).rejects.toMatchObject({ name: "AbortError" });
  });

  it("builds a gallery with video and youtube frames, deduping repeats", async () => {
    const fetch = vi.fn(async () => envelope(RICH_PRODUCT));
    const product = await apiCatalog(fetch as typeof globalThis.fetch).getProduct("deluxe-kit");
    expect(product?.images).toEqual([
      { url: "/catalog/b2c/linen-mandarin-shirt-front.webp", alt: "Deluxe kit" },
      { url: "https://www.youtube.com/watch?v=abc123", alt: "Demo video", type: "youtube" },
      { url: "https://cdn.example.test/clip.mp4", alt: "Deluxe kit", type: "video" },
      { url: "clip2.webm", alt: "Deluxe kit", type: "video" },
      { url: "https://vimeo.com/12345", alt: "Deluxe kit", type: "youtube" },
    ]);
  });

  it("parses site, delivery, subscriptions, bundles, grouped items and booking", async () => {
    const fetch = vi.fn(async () => envelope(RICH_PRODUCT));
    const product = await apiCatalog(fetch as typeof globalThis.fetch).getProduct("deluxe-kit");
    expect(product?.site).toEqual({ id: "s-1", name: "Site", locale: "en", currency: "USD" });
    expect(product?.delivery).toEqual({ mode: "physical", state: "available", scheduled_for: "2026-01-05", message: "Fast", warehouse: "HN", reservation: "reserved" });
    expect(product?.subscriptionPlans).toEqual([
      { id: "sp-1", name: "Monthly", interval: "month", price: 9000, currency: "USD", purchasable: false, intervalCount: 1, trialPeriod: "day", trialPeriodCount: 7 },
    ]);
    expect(product?.bundleComponents).toEqual([{ id: "bc-1", name: "Mug", quantity: 2, required: true, options: ["red", "blue"] }]);
    expect(product?.groupedItems).toEqual([{ variantId: "g-1", name: "Add-on", slug: "add-on", price: 500, currency: "USD", image: "/x.svg", stock: 3, backorderable: true }]);
    expect(product?.booking).toEqual({ variant_id: "bk-1", slots_count: 2, delivery: { mode: "scheduled" } });
  });

  it("drops invalid subscription, bundle, grouped and booking payloads", async () => {
    const fetch = vi.fn(async () => envelope({
      ...RICH_PRODUCT,
      subscription_plans: [{ id: "sp-1" }],
      bundle_components: [{ id: "bc-1", name: "Mug", quantity: 0, required: true }],
      grouped_items: [{ variant_id: "g-1" }],
      booking: { slots_count: 2 },
      delivery: { mode: "teleport", state: "whenever", reservation: "maybe" },
    }));
    const product = await apiCatalog(fetch as typeof globalThis.fetch).getProduct("deluxe-kit");
    expect(product?.subscriptionPlans).toBeUndefined();
    expect(product?.bundleComponents).toBeUndefined();
    expect(product?.groupedItems).toBeUndefined();
    expect(product?.booking).toBeUndefined();
    expect(product?.delivery).toEqual({ mode: "unknown", state: "unknown", reservation: "unknown" });
  });

  it("accepts a subscription plan priced from amount_minor without trial data", async () => {
    const fetch = vi.fn(async () => envelope({
      ...RICH_PRODUCT,
      subscription_plans: [{ id: "sp-2", name: "Yearly", interval: "year", amount_minor: 90000 }],
    }));
    const product = await apiCatalog(fetch as typeof globalThis.fetch).getProduct("deluxe-kit");
    expect(product?.subscriptionPlans).toEqual([
      { id: "sp-2", name: "Yearly", interval: "year", price: 90000, currency: "USD", purchasable: false, trialPeriod: null, trialPeriodCount: null },
    ]);
  });

  it("rethrows non-404 failures from getProduct and getVendor", async () => {
    const failing = apiCatalog(vi.fn(async () => response({ success: false, message: "boom" }, 500)) as typeof globalThis.fetch);
    await expect(failing.getProduct("deluxe-kit")).rejects.toMatchObject({ name: "CatalogRequestError" });
    await expect(failing.getVendor!("v-1")).rejects.toMatchObject({ name: "CatalogRequestError" });
    try {
      await failing.getProduct("deluxe-kit");
      expect.unreachable();
    } catch (error) {
      expect(error).toBeInstanceOf(CatalogRequestError);
      expect((error as CatalogRequestError).status).toBe(500);
    }
  });

  it("returns undefined for a 404 product and caches the miss", async () => {
    const fetch = vi.fn(async () => response({ success: false, message: "not found" }, 404));
    const api = apiCatalog(fetch as typeof globalThis.fetch);
    await expect(api.getProduct("missing")).resolves.toBeUndefined();
    await expect(api.getProduct("missing")).resolves.toBeUndefined();
    expect(fetch).toHaveBeenCalledTimes(1);
  });

  it("returns undefined for a 404 vendor", async () => {
    const fetch = vi.fn(async () => response({ success: false, message: "not found" }, 404));
    await expect(apiCatalog(fetch as typeof globalThis.fetch).getVendor!("v-1")).resolves.toBeUndefined();
  });
});
