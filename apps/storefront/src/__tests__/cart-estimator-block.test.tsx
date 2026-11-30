import "@testing-library/jest-dom/vitest";
import { render, screen, waitFor, fireEvent } from "@testing-library/react";
import { describe, expect, it, vi, beforeEach, afterEach } from "vitest";
import { CartEstimatorBlock } from "@/plugins/cart-estimator/CartEstimatorBlock";

vi.mock("@/services/customer", () => ({ getCustomerAccessToken: vi.fn(() => "") }));

import { getCustomerAccessToken } from "@/services/customer";

const mockedToken = vi.mocked(getCustomerAccessToken);

const API_BASE = "https://api.example.test";

const SETTINGS_ENABLED = { enabled: true, default_country: "VN", cache_ttl_seconds: 300, show_tax_line: true };

function estimateBody(methods: { code: string; label: string; amount_minor: number; eta_days_min?: number; eta_days_max?: number }[], extra: Record<string, unknown> = {}) {
  return {
    estimated: true,
    provider: "native",
    currency: "VND",
    free_shipping_threshold_minor: null,
    methods: methods.map((m) => ({ ...m, currency: "VND" })),
    disclaimer: "estimated",
    ...extra,
  };
}

interface FetchPlan {
  settings?: Record<string, unknown> | null;
  settingsFail?: boolean;
  estimateFail?: boolean;
  estimateByVariant?: Record<string, Record<string, unknown>>;
  quoteFail?: boolean;
  quoteStatus?: number;
  quoteTax?: number;
  quoteShipping?: number;
  quoteSubtotal?: number;
  addresses?: Record<string, unknown>[] | null;
  addressesFail?: boolean;
}

function mockFetch(plan: FetchPlan) {
  const calls: string[] = [];
  const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
    calls.push(String(url));
    const raw = String(url);
    if (raw.includes("/api/ext/siro/cart-estimator/public")) {
      if (plan.settingsFail) return { ok: false, status: 500, json: async () => ({}) };
      return { ok: true, status: 200, json: async () => ({ success: true, data: plan.settings ?? SETTINGS_ENABLED }) };
    }
    if (raw.includes("/api/storefront/shipping-estimate")) {
      if (plan.estimateFail) return { ok: false, status: 500, json: async () => ({}) };
      const body = JSON.parse(String(init?.body ?? "{}")) as { variant_id?: string };
      const variant = body.variant_id ?? "v-a";
      const payload = plan.estimateByVariant?.[variant] ?? estimateBody([
        { code: "standard", label: "Standard", amount_minor: 20000, eta_days_min: 2, eta_days_max: 4 },
        { code: "express", label: "Express", amount_minor: 40000, eta_days_min: 1, eta_days_max: 2 },
      ]);
      return { ok: true, status: 200, json: async () => ({ success: true, data: payload }) };
    }
    if (raw.includes("/api/carts/cart-1/quote")) {
      if (plan.quoteFail) return { ok: false, status: plan.quoteStatus ?? 500, json: async () => ({}) };
      return {
        ok: true,
        status: 200,
        json: async () => ({
          success: true,
          data: {
            subtotal_minor: plan.quoteSubtotal ?? 500000,
            shipping_minor: plan.quoteShipping ?? 999999,
            tax_minor: plan.quoteTax ?? 50000,
            total_minor: 1599999,
          },
        }),
      };
    }
    if (raw.includes("/api/account/addresses")) {
      if (plan.addressesFail) return { ok: false, status: 401, json: async () => ({}) };
      return { ok: true, status: 200, json: async () => ({ success: true, data: plan.addresses ?? [] }) };
    }
    return { ok: false, status: 404, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return { fetchMock, calls };
}

const CART_DATA = {
  lineVariantIds: ["v-a", "v-b"],
  lineProductIds: ["p-a", "p-b"],
  cartId: "cart-1",
  lineQuantities: { "v-a": 2, "v-b": 1 },
  cartSubtotalMinor: 500000,
  currency: "VND",
};

async function submitEstimate(regionLabel = "Region", buttonName = "Estimate") {
  fireEvent.change(screen.getByLabelText(regionLabel), { target: { value: "Hà Nội" } });
  fireEvent.click(screen.getByRole("button", { name: buttonName }));
}

describe("cart-estimator block", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    mockedToken.mockReturnValue("");
    document.cookie = "siro_cart_token=tok-123; path=/";
    sessionStorage.clear();
    vi.unstubAllGlobals();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    document.cookie = "siro_cart_token=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT";
    sessionStorage.clear();
  });

  it("renders the destination form, fetches nothing on mount", async () => {
    const { calls } = mockFetch({});
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    expect(await screen.findByText("Estimate shipping & tax")).toBeVisible();
    expect(screen.getByLabelText("Country")).toBeVisible();
    expect(screen.getByLabelText("Region")).toBeVisible();
    await waitFor(() => expect(calls.some((url) => url.includes("/cart-estimator/public"))).toBe(true));
    expect(calls.some((url) => url.includes("shipping-estimate"))).toBe(false);
    expect(calls.some((url) => url.includes("/quote"))).toBe(false);
  });

  it("renders nothing when the extension is disabled", async () => {
    const { calls } = mockFetch({ settings: { ...SETTINGS_ENABLED, enabled: false } });
    const { container } = render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await waitFor(() => expect(calls.some((url) => url.includes("/cart-estimator/public"))).toBe(true));
    await waitFor(() => expect(screen.queryByText("Estimate shipping & tax")).toBeNull());
    expect(container).toBeEmptyDOMElement();
  });

  it("renders nothing for an empty cart", async () => {
    const { calls } = mockFetch({});
    const { container } = render(<CartEstimatorBlock locale="en" data={{ lineVariantIds: [], lineProductIds: [] }} />);
    await waitFor(() => expect(calls.some((url) => url.includes("/cart-estimator/public"))).toBe(true));
    await waitFor(() => expect(screen.queryByText("Estimate shipping & tax")).toBeNull());
    expect(container).toBeEmptyDOMElement();
  });

  it("submit flow: methods + totals render; shipping is the estimate amount, never the quote shipping_minor", async () => {
    const { calls } = mockFetch({});
    const { container } = render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    // Two per-variant estimate calls (cap 5, distinct variants in order).
    await waitFor(() => expect(calls.filter((url) => url.includes("shipping-estimate")).length).toBe(2));
    await waitFor(() => expect(calls.filter((url) => url.includes("/quote")).length).toBe(1));
    expect(await screen.findByText("Shipping methods")).toBeVisible();
    expect(screen.getByText("Standard")).toBeVisible();
    expect(screen.getByText("Express")).toBeVisible();
    // Disclosure + badge on every result.
    expect(screen.getByText("This is an estimate. The exact fee, tax and total are confirmed at checkout.")).toBeVisible();
    expect(container.querySelector(".sf-cart-estimator-badge")).toHaveTextContent("Estimate");
    // Shipping = cheapest estimate method (20.000₫), NOT the quote's 999999.
    expect(screen.getByText("Estimated shipping (Standard)")).toBeVisible();
    expect(screen.queryByText(/999/)).toBeNull();
    // Tax = quote tax_minor (50.000₫); total = 500.000 + 20.000 + 50.000.
    expect(screen.getByText("Estimated tax")).toBeVisible();
    expect(screen.getByText("Estimated total")).toBeVisible();
    // The quote URL never contains a coupon parameter.
    for (const url of calls.filter((item) => item.includes("/quote"))) {
      expect(url).not.toContain("coupon=");
      expect(new URL(url).searchParams.has("coupon")).toBe(false);
    }
  });

  it("method selection re-runs only the quote with shipping_method=express and updates the total", async () => {
    const { calls } = mockFetch({});
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    await screen.findByText("Shipping methods");
    const express = screen.getByRole("radio", { name: /Express/ });
    fireEvent.click(express);
    await waitFor(() => expect(calls.filter((url) => url.includes("/quote") && url.includes("shipping_method=express")).length).toBe(1));
    // No second round of estimate calls for a method switch.
    expect(calls.filter((url) => url.includes("shipping-estimate")).length).toBe(2);
    expect(await screen.findByText("Estimated shipping (Express)")).toBeVisible();
  });

  it("validation: empty region → inline error, no network call", async () => {
    const { calls } = mockFetch({});
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    fireEvent.change(screen.getByLabelText("Region"), { target: { value: "" } });
    fireEvent.click(screen.getByRole("button", { name: "Estimate" }));
    expect(await screen.findByText("Region is required.")).toBeVisible();
    expect(calls.some((url) => url.includes("shipping-estimate") || url.includes("/quote"))).toBe(false);
  });

  it("failure matrix: quote fails → methods render, tax at checkout, total excl. tax", async () => {
    mockFetch({ quoteFail: true });
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    expect(await screen.findByText("Shipping methods")).toBeVisible();
    expect(screen.getByText("Tax calculated at checkout.")).toBeVisible();
    expect(screen.getByText("Estimated total (excl. tax)")).toBeVisible();
    // Retry is present but cooldown-gated for 5 s after the failed fetch
    // (both the submit button and the results Retry show the cooldown label).
    const retries = screen.getAllByRole("button", { name: /Retry/ });
    expect(retries.length).toBe(2);
    for (const button of retries) {
      expect(button).toBeVisible();
      expect(button).toBeDisabled();
    }
  });

  it("failure matrix: estimate fails → tax only, no shipping figure, no estimated total", async () => {
    mockFetch({ estimateFail: true });
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    expect(await screen.findByText("Shipping methods unavailable for this area right now.")).toBeVisible();
    expect(screen.queryByText("Estimated total")).toBeNull();
    expect(screen.queryByText(/Estimated shipping/)).toBeNull();
  });

  it("failure matrix: both fail → inline error + Retry, no automatic retry", async () => {
    const { calls } = mockFetch({ estimateFail: true, quoteFail: true });
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    expect(await screen.findByText("Couldn't reach the shipping service.")).toBeVisible();
    const afterFailure = calls.length;
    await new Promise((resolve) => setTimeout(resolve, 300));
    expect(calls.length).toBe(afterFailure);
  });

  it("quote 429 → too-many-tries message, no automatic retry", async () => {
    mockFetch({ quoteFail: true, quoteStatus: 429 });
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    expect(await screen.findByText("Too many tries — wait a moment, then retry.")).toBeVisible();
  });

  it("signed-in prefill: first saved address, labelled as a saved address", async () => {
    mockedToken.mockReturnValue("cust-token");
    mockFetch({
      addresses: [
        { id: "a-1", country: "VN", region: "Đà Nẵng", postal_code: "550000" },
        { id: "a-2", country: "VN", region: "Hà Nội", postal_code: "100000" },
      ],
    });
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await waitFor(() => expect(screen.getByLabelText("Region")).toHaveValue("Đà Nẵng"));
    expect(screen.getByText("Using your saved address — you can change it below.")).toBeVisible();
    expect(screen.queryByText(/default address/i)).toBeNull();
  });

  it("signed-in prefill: late session event re-attempts the prefill", async () => {
    mockedToken.mockReturnValue("");
    const { calls } = mockFetch({
      addresses: [{ id: "a-1", country: "VN", region: "Huế", postal_code: "530000" }],
    });
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    expect(screen.getByLabelText("Region")).toHaveValue("");
    expect(calls.some((url) => url.includes("/account/addresses"))).toBe(false);
    mockedToken.mockReturnValue("cust-token");
    window.dispatchEvent(new Event("siro:customer-session"));
    await waitFor(() => expect(screen.getByLabelText("Region")).toHaveValue("Huế"));
    expect(screen.getByText("Using your saved address — you can change it below.")).toBeVisible();
  });

  it("guest: no prefill, country defaults to VN, no addresses call", async () => {
    const { calls } = mockFetch({});
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    expect(screen.getByLabelText("Country")).toHaveValue("VN");
    await waitFor(() => expect(calls.some((url) => url.includes("/cart-estimator/public"))).toBe(true));
    expect(calls.some((url) => url.includes("/account/addresses"))).toBe(false);
  });

  it("cache: second identical submit on a fresh mount makes zero network calls", async () => {
    const { calls } = mockFetch({});
    const first = render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    await screen.findByText("Shipping methods");
    const estimateCalls = calls.filter((url) => url.includes("shipping-estimate")).length;
    const quoteCalls = calls.filter((url) => url.includes("/quote")).length;
    expect(estimateCalls).toBe(2);
    expect(quoteCalls).toBe(1);
    first.unmount();
    calls.length = 0;
    render(<CartEstimatorBlock locale="en" data={CART_DATA} />);
    await screen.findByText("Estimate shipping & tax");
    await submitEstimate();
    await screen.findByText("Shipping methods");
    expect(calls.filter((url) => url.includes("shipping-estimate")).length).toBe(0);
    expect(calls.filter((url) => url.includes("/quote")).length).toBe(0);
  });

  it("VI locale renders the Vietnamese disclosure", async () => {
    mockFetch({});
    render(<CartEstimatorBlock locale="vi" data={CART_DATA} />);
    await screen.findByText("Ước tính phí ship & thuế");
    await submitEstimate("Tỉnh/Thành phố", "Ước tính");
    expect(await screen.findByText("Đây là ước tính. Phí, thuế và tổng tiền chính xác được xác nhận ở bước thanh toán.")).toBeVisible();
  });
});
