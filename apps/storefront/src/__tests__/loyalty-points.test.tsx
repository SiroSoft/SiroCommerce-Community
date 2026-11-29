import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getSlotRegistry, resetSlotRegistry } from "@/slots";
import { setCustomerAccessToken } from "@/services/customer";
import { clearPublicSettingsCache, BURN_RECORD_KEY } from "@/plugins/loyalty-points/api";
import {
  LoyaltyAccount,
  LoyaltyCartBurn,
  LoyaltyCheckoutBurn,
  LoyaltyEarnLine,
  LoyaltyOrderStatus,
} from "@/plugins/loyalty-points";
import { registerLoyaltyPoints } from "@/plugins/loyalty-points/register";

let fetchMock: ReturnType<typeof vi.fn>;

const SETTINGS_BODY = {
  success: true,
  data: {
    points_value_minor: 10,
    min_burn_points: 100,
    max_burn_points_per_order: 0,
    burn_coupon_valid_days: 7,
    auto_accrual_enabled: true,
    burn_enabled: true,
  },
};

function loyaltyBody(balance: number) {
  return { success: true, data: { id: "cust-1", balance_points: balance, state: "active" } };
}

function historyBody(rows: unknown[]) {
  return { success: true, data: { history: rows } };
}

function burnBody(overrides: Record<string, unknown> = {}) {
  return {
    success: true,
    data: {
      id: "red-1",
      coupon_code: "PTS-TESTCODE01",
      points: 200,
      value_minor: 2000,
      currency: "VND",
      state: "reserved",
      order_id: null,
      expires_at: "2026-12-04 00:00:00",
      created_at: "2026-11-27 00:00:00",
      consumed_at: null,
      ...overrides,
    },
  };
}

function productBody(slug: string, price: number) {
  return {
    success: true,
    data: { id: `p-${slug}`, slug, name: "Test product", price, currency: "VND", status: "active" },
  };
}

function ordersBody(orders: unknown[]) {
  return { success: true, data: orders };
}

function routeFetch(overrides: Record<string, (url: string, init?: RequestInit) => Response>) {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = String(input);
    for (const [suffix, handler] of Object.entries(overrides)) {
      if (url.includes(suffix)) return handler(url, init);
    }
    return new Response(JSON.stringify({ success: true, data: {} }), {
      status: 200,
      headers: { "Content-Type": "application/json" },
    });
  });
}

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function signIn() {
  setCustomerAccessToken("test-customer-token");
}

function clearCartCookie() {
  document.cookie = "siro_cart_id=; path=/; max-age=0";
  document.cookie = "siro_cart_token=; path=/; max-age=0";
}

describe("loyalty points slots", () => {
  beforeEach(() => {
    window.sessionStorage.clear();
    window.localStorage.clear();
    clearCartCookie();
    clearPublicSettingsCache();
    setCustomerAccessToken(undefined);
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://api.example.test");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "default");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "VND");
    fetchMock = routeFetch({});
    vi.stubGlobal("fetch", fetchMock);
    resetSlotRegistry();
  });

  afterEach(() => {
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
    window.localStorage.clear();
    clearCartCookie();
    clearPublicSettingsCache();
    setCustomerAccessToken(undefined);
    resetSlotRegistry();
  });

  it("registers all five slots explicitly and has no import side effects", () => {
    expect(getSlotRegistry()).toEqual({});
    registerLoyaltyPoints();
    const registry = getSlotRegistry();
    expect(registry["my-account"]?.[0]?.id).toBe("siro/loyalty-points");
    expect(registry["my-account"]?.[0]?.priority).toBe(100);
    expect(registry["pdp.below-atc"]?.[0]?.id).toBe("siro/loyalty-points");
    expect(registry["pdp.below-atc"]?.[0]?.priority).toBe(120);
    expect(registry.cart?.[0]?.id).toBe("siro/loyalty-points");
    expect(registry.cart?.[0]?.priority).toBe(100);
    expect(registry.checkout?.[0]?.id).toBe("siro/loyalty-points");
    expect(registry.checkout?.[0]?.priority).toBe(100);
    expect(registry["order-status"]?.[0]?.id).toBe("siro/loyalty-points");
    expect(registry["order-status"]?.[0]?.priority).toBe(100);
  });

  // Spec §14.1 test 24 — the fixture trap (V14): the rendered balance must
  // come from the LIVE endpoint. A test double returning the 240 fixture
  // without a backend call fails this test: it asserts the loyalty endpoint
  // was actually fetched AND the rendered number is the fetched value.
  it("my-account renders the LIVE balance, not the 240 fixture (test 24)", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/account/loyalty": () => jsonResponse(loyaltyBody(1234)),
      "/api/ext/siro/loyalty-points/history": () => jsonResponse(historyBody([])),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyAccount locale="en" />);

    await waitFor(() =>
      expect(
        fetchMock.mock.calls.some(([url]) => String(url).includes("/api/account/loyalty")),
      ).toBe(true),
    );
    expect(await screen.findByTestId("loyalty-balance")).toHaveTextContent("1234 points");
    expect(screen.queryByText("240")).not.toBeInTheDocument();
    expect(await screen.findByText("No points activity yet.")).toBeInTheDocument();
  });

  it("my-account shows the sign-in prompt (never a number) when signed out", async () => {
    render(<LoyaltyAccount locale="en" />);
    expect(await screen.findByTestId("loyalty-sign-in-prompt")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
    expect(screen.queryByText("240")).not.toBeInTheDocument();
  });

  it("my-account picks up an in-page sign-in via the session-updated event", async () => {
    fetchMock = routeFetch({
      "/api/account/loyalty": () => jsonResponse(loyaltyBody(1234)),
      "/api/ext/siro/loyalty-points/history": () => jsonResponse(historyBody([])),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);

    // Signed out first: the prompt renders and nothing is fetched.
    render(<LoyaltyAccount locale="en" />);
    expect(await screen.findByTestId("loyalty-sign-in-prompt")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    // Sign in on the same page (the account form does this without a
    // reload): the purchase flow dispatches `siro:session-updated`, and the
    // section must flip to the live balance instead of keeping the prompt.
    signIn();
    window.dispatchEvent(new Event("siro:session-updated"));
    expect(await screen.findByTestId("loyalty-balance")).toHaveTextContent("1234 points");
    expect(screen.queryByTestId("loyalty-sign-in-prompt")).not.toBeInTheDocument();
  });

  it("my-account shows an error, never the fixture, when the live read fails", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/account/loyalty": () =>
        new Response(JSON.stringify({ success: false, message: "Unauthorized" }), {
          status: 401,
          headers: { "Content-Type": "application/json" },
        }),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyAccount locale="en" />);
    expect(await screen.findByText(/couldn’t load your points/i)).toBeInTheDocument();
    expect(screen.queryByText("240")).not.toBeInTheDocument();
  });

  it("my-account renders history as a table with signed points and expiry text", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/account/loyalty": () => jsonResponse(loyaltyBody(500)),
      "/api/ext/siro/loyalty-points/history": () =>
        jsonResponse(
          historyBody([
            {
              id: "led-1",
              operation: "earn",
              points: 100,
              order_id: "order-1",
              expires_at: "2027-11-27 00:00:00",
              expired_at: null,
              created_at: "2026-11-27 10:00:00",
            },
            {
              id: "led-2",
              operation: "redeem",
              points: -200,
              order_id: "order-2",
              expires_at: null,
              expired_at: null,
              created_at: "2026-11-26 10:00:00",
            },
          ]),
        ),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyAccount locale="en" />);
    const table = await screen.findByTestId("loyalty-history");
    expect(table.querySelector("th[scope='col']")).not.toBeNull();
    expect(screen.getByText("Earned")).toBeInTheDocument();
    expect(screen.getByText("+100")).toBeInTheDocument();
    expect(screen.getByText("Redeemed")).toBeInTheDocument();
    expect(screen.getByText("-200")).toBeInTheDocument();
    expect(screen.getByText(/expires Nov 27, 2027/)).toBeInTheDocument();
    expect(screen.getByText("order-1")).toBeInTheDocument();
  });

  it("pdp earn line shows points and money value for signed-in shoppers", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/products/linen-shirt": () => jsonResponse(productBody("linen-shirt", 25000)),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyEarnLine locale="en" data={{ productId: "p-1", productSlug: "linen-shirt" }} />);
    expect(
      await screen.findByText(/Earn 250 points with this order \(about ₫2,500 off a future order\)\./),
    ).toBeInTheDocument();
    // Regression: the earn line must pass an explicit scope to catalog() —
    // without it the API falls back to its unscoped defaults and the
    // product 404s, so the line renders nothing on the live PDP.
    const productCall = fetchMock.mock.calls.find(([url]) =>
      String(url).includes("/api/products/linen-shirt"),
    );
    expect(productCall).toBeDefined();
    expect((productCall?.[1] as RequestInit)?.headers).toMatchObject({
      "X-Store-Id": "default",
      "X-Channel-Id": "web",
      "X-Locale": "en",
      // NEXT_PUBLIC_STOREFRONT_CURRENCY is stubbed to VND in this file's
      // beforeEach; the point is that a scope IS sent, not the value.
      "X-Currency": "VND",
    });
  });

  it("pdp earn line shows the guest copy without a money value when settings fail", async () => {
    fetchMock = routeFetch({
      "/api/products/wool-scarf": () => jsonResponse(productBody("wool-scarf", 15000)),
      "/api/ext/siro/loyalty-points/settings/public": () =>
        new Response("boom", { status: 500 }),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyEarnLine locale="en" data={{ productId: "p-2", productSlug: "wool-scarf" }} />);
    expect(
      await screen.findByText("Sign in to earn 150 points with this order."),
    ).toBeInTheDocument();
  });

  it("pdp earn line renders nothing when the price earns no points", async () => {
    fetchMock = routeFetch({
      "/api/products/cheap-pin": () => jsonResponse(productBody("cheap-pin", 50)),
    });
    vi.stubGlobal("fetch", fetchMock);

    const { container } = render(
      <LoyaltyEarnLine locale="en" data={{ productId: "p-3", productSlug: "cheap-pin" }} />,
    );
    await waitFor(() =>
      expect(fetchMock.mock.calls.some(([url]) => String(url).includes("/api/products/"))).toBe(true),
    );
    expect(container).toBeEmptyDOMElement();
  });

  it("cart burn issues a coupon and stores the burn record", async () => {
    signIn();
    document.cookie = "siro_cart_id=cart-abc12345";
    // Guest (unclaimed) carts carry no customer_id, so the cart token is the
    // ownership proof the burn endpoint requires.
    document.cookie = "siro_cart_token=tok-live-cart-123";
    fetchMock = routeFetch({
      "/api/account/loyalty": () => jsonResponse(loyaltyBody(1000)),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
      "/api/ext/siro/loyalty-points/burn": () => jsonResponse(burnBody(), 201),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyCartBurn locale="en" />);
    expect(await screen.findByTestId("loyalty-burn-balance")).toHaveTextContent("1000 points");
    fireEvent.change(screen.getByTestId("loyalty-burn-input"), { target: { value: "200" } });
    fireEvent.click(screen.getByTestId("loyalty-burn-submit"));

    expect(await screen.findByTestId("loyalty-burn-code")).toHaveTextContent("PTS-TESTCODE01");
    expect(screen.getByText(/Apply it at checkout/)).toBeInTheDocument();
    const burnCall = fetchMock.mock.calls.find(([url, init]) =>
      String(url).includes("/api/ext/siro/loyalty-points/burn") &&
      (init as RequestInit | undefined)?.method === "POST",
    );
    expect(burnCall).toBeDefined();
    expect((burnCall?.[1] as RequestInit)?.headers).toMatchObject({
      Authorization: "Bearer test-customer-token",
    });
    expect(JSON.parse(String((burnCall?.[1] as RequestInit)?.body))).toEqual({
      cart_id: "cart-abc12345",
      points: 200,
    });
    const stored = JSON.parse(window.sessionStorage.getItem(BURN_RECORD_KEY) ?? "null") as Record<
      string,
      unknown
    > | null;
    expect(stored?.coupon_code).toBe("PTS-TESTCODE01");
    expect(stored?.cart_id).toBe("cart-abc12345");
  });

  it("cart burn rejects more points than the balance without calling the API", async () => {
    signIn();
    document.cookie = "siro_cart_id=cart-abc12345";
    fetchMock = routeFetch({
      "/api/account/loyalty": () => jsonResponse(loyaltyBody(150)),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyCartBurn locale="en" />);
    await screen.findByTestId("loyalty-burn-input");
    fireEvent.change(screen.getByTestId("loyalty-burn-input"), { target: { value: "200" } });
    fireEvent.click(screen.getByTestId("loyalty-burn-submit"));
    expect(await screen.findByText(/more points than you have/)).toBeInTheDocument();
    expect(
      fetchMock.mock.calls.some(([url]) => String(url).includes("/api/ext/siro/loyalty-points/burn")),
    ).toBe(false);
  });

  it("cart burn shows the sign-in prompt for guests", async () => {
    render(<LoyaltyCartBurn locale="en" />);
    expect(await screen.findByTestId("loyalty-sign-in-prompt")).toBeInTheDocument();
  });

  it("checkout burn offers a re-issue when the cart shrank below the coupon value", async () => {
    signIn();
    document.cookie = "siro_cart_id=cart-abc12345";
    window.sessionStorage.setItem(
      BURN_RECORD_KEY,
      JSON.stringify({
        coupon_code: "PTS-TESTCODE01",
        cart_id: "cart-abc12345",
        points: 200,
        value_minor: 5000,
        currency: "VND",
        expires_at: "2026-12-04 00:00:00",
      }),
    );
    fetchMock = routeFetch({
      "/api/account/loyalty": () => jsonResponse(loyaltyBody(800)),
      "/api/ext/siro/loyalty-points/settings/public": () => jsonResponse(SETTINGS_BODY),
      "/api/carts/cart-abc12345": () =>
        jsonResponse({ success: true, data: { id: "cart-abc12345", currency: "VND", subtotal_minor: 3000, lines: [] } }),
      "/api/ext/siro/loyalty-points/burn/void": () =>
        jsonResponse(burnBody({ state: "voided" })),
      "/api/ext/siro/loyalty-points/burn": () =>
        jsonResponse(burnBody({ coupon_code: "PTS-NEWCODE02", value_minor: 2000 }), 201),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyCheckoutBurn locale="en" />);
    expect(await screen.findByText(/Your cart changed/)).toBeInTheDocument();
    fireEvent.click(screen.getByTestId("loyalty-burn-reissue"));
    await waitFor(() => expect(screen.getByTestId("loyalty-burn-code")).toHaveTextContent("PTS-NEWCODE02"));
    expect(
      fetchMock.mock.calls.some(([url]) =>
        String(url).includes("/api/ext/siro/loyalty-points/burn/void"),
      ),
    ).toBe(true);
  });

  it("order-status consumes the stored code and shows the confirmed earned points", async () => {
    signIn();
    window.sessionStorage.setItem(
      BURN_RECORD_KEY,
      JSON.stringify({
        coupon_code: "PTS-TESTCODE01",
        cart_id: "cart-abc12345",
        points: 200,
        value_minor: 2000,
        currency: "VND",
        expires_at: "2026-12-04 00:00:00",
      }),
    );
    fetchMock = routeFetch({
      "/api/account/orders": () =>
        jsonResponse(
          ordersBody([
            {
              id: "order-1",
              number: "SO-100001",
              grand_total_minor: 42000,
              currency: "VND",
              payment: { method: "card", status: "captured" },
            },
          ]),
        ),
      "/api/ext/siro/loyalty-points/consume": () =>
        jsonResponse(burnBody({ state: "consumed", order_id: "order-1" })),
      "/api/ext/siro/loyalty-points/history": () =>
        jsonResponse(
          historyBody([
            {
              id: "led-9",
              operation: "earn",
              points: 420,
              order_id: "order-1",
              expires_at: "2027-11-27 00:00:00",
              expired_at: null,
              created_at: "2026-11-27 11:00:00",
            },
          ]),
        ),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyOrderStatus />);
    expect(await screen.findByText("You earned 420 points on this order.")).toBeInTheDocument();
    const consumeCall = fetchMock.mock.calls.find(([url, init]) =>
      String(url).includes("/api/ext/siro/loyalty-points/consume") &&
      (init as RequestInit | undefined)?.method === "POST",
    );
    expect(consumeCall).toBeDefined();
    expect(JSON.parse(String((consumeCall?.[1] as RequestInit)?.body))).toEqual({
      order_id: "order-1",
      coupon_code: "PTS-TESTCODE01",
    });
    expect(window.sessionStorage.getItem(BURN_RECORD_KEY)).toBeNull();
  });

  it("order-status shows the COD pending copy when no earn row exists yet", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/account/orders": () =>
        jsonResponse(
          ordersBody([
            {
              id: "order-2",
              number: "SO-100002",
              grand_total_minor: 10000,
              currency: "VND",
              payment: { method: "cash_on_delivery", status: "pending" },
            },
          ]),
        ),
      "/api/ext/siro/loyalty-points/history": () => jsonResponse(historyBody([])),
    });
    vi.stubGlobal("fetch", fetchMock);

    render(<LoyaltyOrderStatus />);
    expect(
      await screen.findByText("Points are added once payment is captured."),
    ).toBeInTheDocument();
  });

  it("order-status renders nothing for guests", async () => {
    const { container } = render(<LoyaltyOrderStatus />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(container).toBeEmptyDOMElement();
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
