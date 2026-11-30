import { describe, expect, it } from "vitest";
import {
  allowedShippingMethod,
  buildQuoteUrl,
  distinctVariantIds,
  estimateCacheKey,
  mergeEstimateResponses,
  parseQuote,
  readEstimateCache,
  readLineQuantities,
  validateDestination,
  writeEstimateCache,
  type MergedMethods,
  type QuoteTotals,
} from "@/plugins/cart-estimator/api";
import type { ShippingEstimate } from "@/lib/shipping-estimate";

const API_BASE = "https://api.example.test";

function estimateResponse(overrides: Partial<ShippingEstimate> & { methods: ShippingEstimate["methods"] }): ShippingEstimate {
  return {
    estimated: true,
    currency: "VND",
    freeShippingThresholdMinor: null,
    disclaimer: "estimated",
    ...overrides,
  };
}

describe("cart-estimator api helpers", () => {
  it("buildQuoteUrl never emits a coupon parameter, for any input", () => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    const url = buildQuoteUrl(
      "cart-1",
      { country: "VN", region: "coupon", postalCode: "coupon" },
      "express",
    );
    expect(url).not.toContain("coupon=");
    expect(new URL(url).searchParams.has("coupon")).toBe(false);
    expect(url).toContain("destination_country=VN");
    expect(url).toContain("destination_region=coupon");
    expect(url).toContain("shipping_method=express");
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
  });

  it("buildQuoteUrl drops non-allowlisted shipping methods", () => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    const url = buildQuoteUrl("cart-1", { country: "VN", region: "Hà Nội" }, "drone");
    expect(new URL(url).searchParams.has("shipping_method")).toBe(false);
    const cod = buildQuoteUrl("cart-1", { country: "VN", region: "Hà Nội" }, "COD");
    expect(new URL(cod).searchParams.get("shipping_method")).toBe("cod");
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
  });

  it("allowedShippingMethod only passes cod / standard / express", () => {
    expect(allowedShippingMethod("cod")).toBe("cod");
    expect(allowedShippingMethod("Standard")).toBe("standard");
    expect(allowedShippingMethod("EXPRESS")).toBe("express");
    expect(allowedShippingMethod("drone")).toBeUndefined();
    expect(allowedShippingMethod(undefined)).toBeUndefined();
    expect(allowedShippingMethod("")).toBeUndefined();
  });

  it("mergeEstimateResponses unions by code, per-method ETA range, conservative badge", () => {
    const merged = mergeEstimateResponses([
      estimateResponse({
        disclaimer: "live",
        freeShippingThresholdMinor: 500000,
        methods: [
          { code: "standard", label: "Standard", amountMinor: 20000, currency: "VND", etaDaysMin: 2, etaDaysMax: 4 },
          { code: "express", label: "Express", amountMinor: 40000, currency: "VND", etaDaysMin: 1, etaDaysMax: 1 },
        ],
      }),
      estimateResponse({
        disclaimer: "estimated",
        fallbackReason: "provider_unavailable",
        methods: [
          { code: "standard", label: "Standard", amountMinor: 99999, currency: "VND", etaDaysMin: 3, etaDaysMax: 5 },
          { code: "cod", label: "COD", amountMinor: 30000, currency: "VND", etaDaysMin: 2, etaDaysMax: 3 },
        ],
      }),
    ]);
    expect(merged).toBeDefined();
    const methods = merged!.methods;
    expect(methods.map((m) => m.code).sort()).toEqual(["cod", "express", "standard"]);
    // Amount from the FIRST call returning the code — never a sum.
    expect(methods.find((m) => m.code === "standard")!.amountMinor).toBe(20000);
    // ETA is min min … max max PER METHOD across calls.
    expect(methods.find((m) => m.code === "standard")!.etaDaysMin).toBe(2);
    expect(methods.find((m) => m.code === "standard")!.etaDaysMax).toBe(5);
    expect(methods.find((m) => m.code === "express")!.etaDaysMin).toBe(1);
    expect(methods.find((m) => m.code === "express")!.etaDaysMax).toBe(1);
    // Disclaimer disagreement falls back to the conservative badge.
    expect(merged!.disclaimer).toBe("estimated");
    expect(merged!.freeShippingThresholdMinor).toBe(500000);
    expect(merged!.fallbackReason).toBe("provider_unavailable");
  });

  it("mergeEstimateResponses returns undefined with no responses or no methods", () => {
    expect(mergeEstimateResponses([])).toBeUndefined();
    expect(mergeEstimateResponses([estimateResponse({ methods: [] })])).toBeUndefined();
  });

  it("validateDestination rejects empty region, long region, long postcode", () => {
    expect(validateDestination({ country: "VN", region: "" })).toBe("region");
    expect(validateDestination({ country: "VN", region: "x".repeat(65) })).toBe("region");
    expect(validateDestination({ country: "VN", region: "Hà Nội", postalCode: "1".repeat(17) })).toBe("postalCode");
    expect(validateDestination({ country: "VNM", region: "Hà Nội" })).toBe("country");
    expect(validateDestination({ country: "VN", region: "Hà Nội" })).toBeUndefined();
    expect(validateDestination({ country: "US", region: "California", postalCode: "90210" })).toBeUndefined();
  });

  it("parseQuote reads subtotal + tax only — shipping_minor never surfaces", () => {
    const parsed = parseQuote({
      success: true,
      data: { subtotal_minor: 500000, shipping_minor: 999999, tax_minor: 50000, total_minor: 1549999 },
    });
    expect(parsed).toEqual({ subtotalMinor: 500000, taxMinor: 50000 });
    // The returned object has no shipping key at all (structurally absent).
    expect(parsed).not.toHaveProperty("shipping_minor");
    expect(parsed).not.toHaveProperty("shippingMinor");
    expect(parseQuote({ success: true, data: { subtotal_minor: 500000 } })).toBeUndefined();
    expect(parseQuote({ success: true, data: { subtotal_minor: -1, tax_minor: 0 } })).toBeUndefined();
    expect(parseQuote({ success: true, data: { subtotal_minor: 500000, tax_minor: -5 } })).toBeUndefined();
    expect(parseQuote(null)).toBeUndefined();
  });

  it("estimateCacheKey: same destination + fingerprint → same key; changes → different key", () => {
    const dest = { country: "VN", region: "Hà Nội", postalCode: "100000" };
    const lines = [
      { variantId: "v-a", qty: 2 },
      { variantId: "v-b", qty: 1 },
    ];
    const key = estimateCacheKey(dest, lines, "VND", "default/web");
    expect(estimateCacheKey(dest, lines, "VND", "default/web")).toBe(key);
    expect(estimateCacheKey(dest, [{ variantId: "v-a", qty: 3 }, { variantId: "v-b", qty: 1 }], "VND", "default/web")).not.toBe(key);
    expect(estimateCacheKey({ country: "VN", region: "Đà Nẵng" }, lines, "VND", "default/web")).not.toBe(key);
    expect(estimateCacheKey(dest, lines, "USD", "default/web")).not.toBe(key);
    expect(estimateCacheKey(dest, lines, "VND", "store-b/web")).not.toBe(key);
  });

  it("estimate cache: fresh entry reads, expired entry is a miss", () => {
    const merged: MergedMethods = {
      methods: [{ code: "standard", label: "Standard", amountMinor: 20000, currency: "VND" }],
      disclaimer: "estimated",
      freeShippingThresholdMinor: null,
      currency: "VND",
    };
    const quote: QuoteTotals = { subtotalMinor: 500000, taxMinor: 50000 };
    const key = "siro.cart-estimator.v1|test-key";
    writeEstimateCache(key, {
      expiresAt: Date.now() + 300000,
      destination: { country: "VN", region: "Hà Nội" },
      lines: [{ variantId: "v-a", qty: 1 }],
      currency: "VND",
      merged,
      quote,
    });
    expect(readEstimateCache(key)?.quote).toEqual(quote);
    writeEstimateCache(key, {
      expiresAt: Date.now() - 1000,
      destination: { country: "VN", region: "Hà Nội" },
      lines: [{ variantId: "v-a", qty: 1 }],
      currency: "VND",
      merged,
      quote,
    });
    expect(readEstimateCache(key)).toBeUndefined();
    sessionStorage.removeItem(key);
  });

  it("distinctVariantIds dedupes and caps at 5", () => {
    expect(distinctVariantIds(["v-a", "v-b", "v-a", "v-c"])).toEqual(["v-a", "v-b", "v-c"]);
    expect(distinctVariantIds(["v-1", "v-2", "v-3", "v-4", "v-5", "v-6"])).toHaveLength(5);
    expect(distinctVariantIds("not-an-array")).toEqual([]);
    expect(distinctVariantIds([])).toEqual([]);
  });

  it("readLineQuantities filters invalid quantities", () => {
    expect(readLineQuantities({ lineQuantities: { "v-a": 2, "v-b": 0, "v-c": "3", "v-d": 100 } })).toEqual({ "v-a": 2 });
    expect(readLineQuantities({})).toEqual({});
    expect(readLineQuantities(undefined)).toEqual({});
  });
});
