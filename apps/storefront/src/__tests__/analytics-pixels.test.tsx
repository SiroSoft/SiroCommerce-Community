import "@testing-library/jest-dom/vitest";
import { act, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AnalyticsPixels } from "@/plugins/analytics-pixels";
import {
  loadAnalyticsPixels,
  parseAnalyticsPixelsPayload,
  resetAnalyticsPixels,
  setAnalyticsPixelsConfig,
  trackAddToCart,
  trackBeginCheckout,
  trackPurchase,
  trackViewItem,
  type AnalyticsPixelsConfig,
} from "@/plugins/analytics-pixels/pixels";

const FULL_CONFIG: AnalyticsPixelsConfig = {
  enabled: true,
  consentRequired: true,
  ga4MeasurementId: "G-ABC123XYZ0",
  metaPixelId: "123456789012345",
  tiktokPixelId: "C9A1B2C3D4E5F6G7H8I9",
  pinterestTagId: "2612345678901",
};

const ITEMS = [{ id: "SKU-1", name: "Linen shirt", price: 29.99, quantity: 2 }];

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function grantConsent(analytics: boolean, marketing: boolean) {
  window.localStorage.setItem("sirocommerce:analytics-consent", analytics ? "granted" : "denied");
  window.localStorage.setItem("sirocommerce:marketing-consent", marketing ? "granted" : "denied");
}

function pixelScripts(): HTMLScriptElement[] {
  return [...document.querySelectorAll<HTMLScriptElement>("script[data-siro-pixel]")];
}

type PixelWindow = Window & {
  dataLayer?: unknown[];
  gtag?: (...args: unknown[]) => void;
  fbq?: ((...args: unknown[]) => void) & { queue?: unknown[] };
  ttq?: Array<unknown> & { track?: (event: string, params?: unknown) => void };
  pintrk?: ((...args: unknown[]) => void) & { queue?: unknown[] };
};

function win(): PixelWindow {
  return window as PixelWindow;
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "USD");
  window.localStorage.clear();
  resetAnalyticsPixels();
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  vi.useRealTimers();
  resetAnalyticsPixels();
  for (const script of pixelScripts()) script.remove();
  delete win().dataLayer;
  delete win().gtag;
  delete win().fbq;
  delete win().ttq;
  delete win().pintrk;
});

describe("parseAnalyticsPixelsPayload", () => {
  it("parses the public payload and nulls empty ids", () => {
    expect(
      parseAnalyticsPixelsPayload({
        success: true,
        data: {
          enabled: true,
          consent_required: false,
          ga4_measurement_id: "G-ABC123XYZ0",
          meta_pixel_id: "",
          tiktok_pixel_id: null,
          pinterest_tag_id: "2612345678901",
        },
      }),
    ).toEqual({
      enabled: true,
      consentRequired: false,
      ga4MeasurementId: "G-ABC123XYZ0",
      metaPixelId: null,
      tiktokPixelId: null,
      pinterestTagId: "2612345678901",
    });
    expect(parseAnalyticsPixelsPayload(null)).toBeNull();
    expect(parseAnalyticsPixelsPayload("nope")).toBeNull();
  });
});

describe("consent-gated loading", () => {
  it("injects nothing before consent when consent is required", () => {
    grantConsent(false, false);
    setAnalyticsPixelsConfig(FULL_CONFIG);
    expect(loadAnalyticsPixels()).toEqual([]);
    expect(pixelScripts()).toHaveLength(0);
    expect(win().gtag).toBeUndefined();
    expect(win().fbq).toBeUndefined();
  });

  it("loads GA4 on analytics consent and ad pixels on marketing consent", () => {
    grantConsent(true, false);
    setAnalyticsPixelsConfig(FULL_CONFIG);
    expect(loadAnalyticsPixels()).toEqual(["ga4"]);
    expect(pixelScripts().map((s) => s.dataset.siroPixel)).toEqual(["ga4"]);
    expect(pixelScripts()[0]?.src).toContain("googletagmanager.com/gtag/js?id=G-ABC123XYZ0");
    expect(pixelScripts()[0]?.async).toBe(true);

    grantConsent(true, true);
    expect(loadAnalyticsPixels()).toEqual(["meta", "tiktok", "pinterest"]);
    const srcs = pixelScripts().map((s) => s.src);
    expect(srcs.some((src) => src.includes("connect.facebook.net/en_US/fbevents.js"))).toBe(true);
    expect(srcs.some((src) => src.includes("analytics.tiktok.com/i18n/pixel/events.js?sdkid=C9A1B2C3D4E5F6G7H8I9"))).toBe(true);
    expect(srcs.some((src) => src.includes("s.pinimg.com/ct/core.js"))).toBe(true);

    // Re-loading never injects a platform twice.
    expect(loadAnalyticsPixels()).toEqual([]);
    expect(pixelScripts()).toHaveLength(4);
  });

  it("loads everything immediately when consent is not required", () => {
    grantConsent(false, false);
    setAnalyticsPixelsConfig({ ...FULL_CONFIG, consentRequired: false });
    expect(loadAnalyticsPixels()).toEqual(["ga4", "meta", "tiktok", "pinterest"]);
  });

  it("skips channels without an id and disabled configs", () => {
    grantConsent(true, true);
    setAnalyticsPixelsConfig({ ...FULL_CONFIG, metaPixelId: null, tiktokPixelId: null });
    expect(loadAnalyticsPixels()).toEqual(["ga4", "pinterest"]);

    resetAnalyticsPixels();
    setAnalyticsPixelsConfig({ ...FULL_CONFIG, enabled: false });
    expect(loadAnalyticsPixels()).toEqual([]);
    expect(loadAnalyticsPixels(null)).toEqual([]);
  });
});

describe("event helpers", () => {
  beforeEach(() => {
    grantConsent(true, true);
    setAnalyticsPixelsConfig(FULL_CONFIG);
    loadAnalyticsPixels();
  });

  it("maps view_item/add_to_cart/begin_checkout/purchase per platform", () => {
    expect(trackViewItem({ currency: "USD", items: ITEMS })).toEqual(["ga4", "meta", "tiktok", "pinterest"]);
    expect(trackAddToCart({ currency: "USD", items: ITEMS })).toEqual(["ga4", "meta", "tiktok", "pinterest"]);
    expect(trackBeginCheckout({ currency: "USD", value: 59.98, items: ITEMS })).toEqual([
      "ga4",
      "meta",
      "tiktok",
      "pinterest",
    ]);
    expect(
      trackPurchase({ transactionId: "1001", currency: "USD", value: 59.98, items: ITEMS }),
    ).toEqual(["ga4", "meta", "tiktok", "pinterest"]);

    const ga4Events = (win().dataLayer ?? []).filter(
      (entry) => Array.isArray(entry) && entry[0] === "event",
    ) as Array<[string, string, Record<string, unknown>]>;
    expect(ga4Events.map((entry) => entry[1])).toEqual([
      "view_item",
      "add_to_cart",
      "begin_checkout",
      "purchase",
    ]);
    const purchase = ga4Events[3]?.[2];
    expect(purchase).toMatchObject({
      transaction_id: "1001",
      currency: "USD",
      value: 59.98,
      items: [{ item_id: "SKU-1", item_name: "Linen shirt", price: 29.99, quantity: 2 }],
    });
    // view_item value is computed from items when not supplied.
    expect(ga4Events[0]?.[2]).toMatchObject({ value: 59.98, currency: "USD" });

    const metaEvents = (win().fbq?.queue ?? []).filter(
      (entry) => Array.isArray(entry) && entry[0] === "track",
    ) as Array<[string, string, Record<string, unknown>]>;
    expect(metaEvents.map((entry) => entry[1])).toEqual([
      "PageView",
      "ViewContent",
      "AddToCart",
      "InitiateCheckout",
      "Purchase",
    ]);
    expect(metaEvents[4]?.[2]).toMatchObject({
      content_type: "product",
      content_ids: ["SKU-1"],
      contents: [{ id: "SKU-1", quantity: 2, item_price: 29.99 }],
      value: 59.98,
      currency: "USD",
    });

    const tiktokEvents = (win().ttq ?? []).filter(
      (entry) => Array.isArray(entry) && entry[0] === "track",
    ) as Array<[string, string, Record<string, unknown>]>;
    expect(tiktokEvents.map((entry) => entry[1])).toEqual([
      "ViewContent",
      "AddToCart",
      "InitiateCheckout",
      "CompletePayment",
    ]);
    expect(tiktokEvents[3]?.[2]).toMatchObject({
      content_type: "product",
      content_id: "SKU-1",
      contents: [{ content_id: "SKU-1", content_name: "Linen shirt", price: 29.99, quantity: 2 }],
      value: 59.98,
      currency: "USD",
    });

    const pinterestEvents = (win().pintrk?.queue ?? []).filter(
      (entry) => Array.isArray(entry) && entry[0] === "track",
    ) as Array<[string, string, Record<string, unknown>]>;
    expect(pinterestEvents.map((entry) => entry[1])).toEqual([
      "pagevisit",
      "addtocart",
      "begin_checkout",
      "checkout",
    ]);
    expect(pinterestEvents[3]?.[2]).toMatchObject({
      line_items: [
        { product_id: "SKU-1", product_name: "Linen shirt", product_price: 29.99, product_quantity: 2 },
      ],
      order_quantity: 2,
      value: 59.98,
      currency: "USD",
    });
  });

  it("no-ops when consent is revoked after loading", () => {
    grantConsent(false, false);
    expect(trackPurchase({ currency: "USD", value: 59.98, items: ITEMS })).toEqual([]);
  });
});

describe("disabled and unloaded no-ops", () => {
  it("fires nothing when disabled, unconfigured or not yet loaded", () => {
    grantConsent(true, true);
    expect(trackViewItem({ items: ITEMS })).toEqual([]);

    setAnalyticsPixelsConfig({ ...FULL_CONFIG, enabled: false });
    expect(trackViewItem({ items: ITEMS })).toEqual([]);

    // Configured but scripts never injected (e.g. consent came later).
    setAnalyticsPixelsConfig(FULL_CONFIG);
    expect(trackViewItem({ items: ITEMS })).toEqual([]);
    expect(win().gtag).toBeUndefined();
  });
});

describe("AnalyticsPixels component", () => {
  it("fetches public config and loads only after consent is granted", async () => {
    vi.useFakeTimers();
    grantConsent(false, false);
    const fetchMock = vi.fn(async () =>
      jsonResponse({
        success: true,
        data: {
          enabled: true,
          consent_required: true,
          ga4_measurement_id: "G-ABC123XYZ0",
          meta_pixel_id: "123456789012345",
          tiktok_pixel_id: null,
          pinterest_tag_id: null,
        },
      }),
    );
    vi.stubGlobal("fetch", fetchMock);

    render(<AnalyticsPixels />);
    await act(async () => {
      await Promise.resolve();
    });
    expect(fetchMock).toHaveBeenCalledWith(
      "https://commerce.test/api/ext/siro/analytics-pixels/public",
      expect.objectContaining({ cache: "no-store" }),
    );
    expect(pixelScripts()).toHaveLength(0);

    grantConsent(true, true);
    await act(async () => {
      vi.advanceTimersByTime(1000);
    });
    expect(pixelScripts().map((s) => s.dataset.siroPixel).sort()).toEqual(["ga4", "meta"]);
    expect(screen.getByTestId("analytics-pixels")).toBeInTheDocument();
  });

  it("renders nothing and injects nothing when disabled or fetch fails", async () => {
    grantConsent(true, true);
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({
          success: true,
          data: {
            enabled: false,
            consent_required: true,
            ga4_measurement_id: null,
            meta_pixel_id: null,
            tiktok_pixel_id: null,
            pinterest_tag_id: null,
          },
        }),
      ),
    );
    const { container } = render(<AnalyticsPixels />);
    await waitFor(() => expect(container.firstChild).toBeNull());
    expect(pixelScripts()).toHaveLength(0);
  });

  it("fires events dispatched through the window event bridge", async () => {
    grantConsent(true, true);
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({
          success: true,
          data: {
            enabled: true,
            consent_required: true,
            ga4_measurement_id: "G-ABC123XYZ0",
            meta_pixel_id: null,
            tiktok_pixel_id: null,
            pinterest_tag_id: null,
          },
        }),
      ),
    );
    render(<AnalyticsPixels />);
    await waitFor(() => expect(pixelScripts()).toHaveLength(1));

    act(() => {
      window.dispatchEvent(
        new CustomEvent("siro:analytics-pixel-event", {
          detail: { name: "purchase", transactionId: "1001", currency: "USD", value: 59.98, items: ITEMS },
        }),
      );
      window.dispatchEvent(
        new CustomEvent("siro:analytics-pixel-event", { detail: { name: "not_a_real_event" } }),
      );
    });

    const ga4Events = (win().dataLayer ?? []).filter(
      (entry) => Array.isArray(entry) && entry[0] === "event",
    ) as Array<[string, string, Record<string, unknown>]>;
    expect(ga4Events).toHaveLength(1);
    expect(ga4Events[0]?.[1]).toBe("purchase");
    expect(ga4Events[0]?.[2]).toMatchObject({ transaction_id: "1001" });
  });
});
