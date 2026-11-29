import "@testing-library/jest-dom/vitest";
import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getCustomerAccessToken, setCustomerAccessToken } from "@/services/customer";
import { usePurchaseFlow } from "@/components/purchase/usePurchaseFlow";
import { CHECKOUT_UNAVAILABLE_NOTICE } from "@/components/purchase/mode";

const liveAccessToken = "a.eyJleHAiOjk5OTk5OTk5OTl9.c";
const liveEnvelope = (data: unknown, status = 200) => new Response(JSON.stringify({ success: status < 400, message: status < 400 ? "ok" : "failed", data, meta: {} }), { status, headers: { "Content-Type": "application/json" } });

/** Live-mode fetch mock: the mount refresh is gated so the pre-resolution state is observable. */
function liveFetch(refresh: (init?: RequestInit) => Promise<Response>) {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input));
    if (url.pathname === "/api/auth/refresh") return refresh(init);
    if (url.pathname === "/api/auth/me") return liveEnvelope({ id: "c-1", email: "buyer@example.com", name: "Buyer", email_verified_at: "2026-01-01T00:00:00Z" });
    if (url.pathname === "/api/account/orders") return liveEnvelope([]);
    if (url.pathname === "/api/account/subscriptions") return liveEnvelope([]);
    return liveEnvelope(null);
  });
}

function mountLive(path = "/cart") {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_PURCHASE_SOURCE", "api");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  return mount(path);
}

async function flush() {
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 50)); });
}

describe("purchase flow session restore", () => {
  it("does not wipe the module session token while a mount refresh is in flight", async () => {
    // Regression: the previous mount effect cleared the module token whenever
    // its own storage instance had no access token — which is every reload
    // and navigation, since access tokens live in memory only. The account
    // page's session was wiped before the refresh could restore it.
    setCustomerAccessToken("previous-access-token");
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    let resolveRefresh!: () => void;
    const gate = new Promise<void>((resolve) => { resolveRefresh = resolve; });
    const fetchMock = liveFetch(async () => { await gate; return liveEnvelope({ access_token: liveAccessToken, refresh_token: "rotated-refresh", customer_id: "c-1" }); });
    vi.stubGlobal("fetch", fetchMock);
    const { result } = mountLive("/cart");

    await vi.waitFor(() => expect(fetchMock.mock.calls.filter(([input]) => new URL(String(input)).pathname === "/api/auth/refresh")).toHaveLength(1));
    expect(getCustomerAccessToken()).toBe("previous-access-token");

    resolveRefresh();
    await flush();
    expect(result.current.sessionToken).toBe(liveAccessToken);
    expect(getCustomerAccessToken()).toBe(liveAccessToken);
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBe("rotated-refresh");
  });

  it("shares one mount refresh across two concurrent page mounts", async () => {
    setCustomerAccessToken("previous-access-token");
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    let resolveRefresh!: () => void;
    const gate = new Promise<void>((resolve) => { resolveRefresh = resolve; });
    const fetchMock = liveFetch(async () => { await gate; return liveEnvelope({ access_token: liveAccessToken, refresh_token: "rotated-refresh", customer_id: "c-1" }); });
    vi.stubGlobal("fetch", fetchMock);
    const first = mountLive("/cart");
    const second = mountLive("/checkout");

    await vi.waitFor(() => expect(fetchMock.mock.calls.filter(([input]) => new URL(String(input)).pathname === "/api/auth/refresh")).toHaveLength(1));
    resolveRefresh();
    await flush();
    expect(fetchMock.mock.calls.filter(([input]) => new URL(String(input)).pathname === "/api/auth/refresh")).toHaveLength(1);
    expect(first.result.current.sessionToken).toBe(liveAccessToken);
    expect(second.result.current.sessionToken).toBe(liveAccessToken);
    expect(getCustomerAccessToken()).toBe(liveAccessToken);
  });

  it("clears the session only when the mount refresh fails for the stored token", async () => {
    setCustomerAccessToken("previous-access-token");
    window.localStorage.setItem("siro_storefront_refresh_token", "dead-refresh");
    vi.stubGlobal("fetch", liveFetch(async () => liveEnvelope(null, 401)));
    const { result } = mountLive("/cart");
    await flush();
    expect(result.current.sessionToken).toBe("");
    expect(getCustomerAccessToken()).toBe("");
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBeNull();
  });

  it("persists rotated tokens when the refresh resolves after unmount", async () => {
    // A navigation during the exchange used to drop the new tokens: the
    // generation guard returned before persistSession, so the next mount
    // presented the revoked token and the session died with a 401.
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    let resolveRefresh!: () => void;
    const gate = new Promise<void>((resolve) => { resolveRefresh = resolve; });
    const fetchMock = liveFetch(async () => { await gate; return liveEnvelope({ access_token: liveAccessToken, refresh_token: "rotated-refresh", customer_id: "c-1" }); });
    vi.stubGlobal("fetch", fetchMock);
    const { unmount } = mountLive("/cart");
    await vi.waitFor(() => expect(fetchMock.mock.calls.filter(([input]) => new URL(String(input)).pathname === "/api/auth/refresh")).toHaveLength(1));
    unmount();
    resolveRefresh();
    await flush();
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBe("rotated-refresh");
    expect(getCustomerAccessToken()).toBe(liveAccessToken);
    // The next mount restores from the persisted tokens instead of 401ing.
    const next = mountLive("/cart");
    await flush();
    expect(next.result.current.sessionToken).toBe(liveAccessToken);
  });

  it("does not resurrect a session logged out during the refresh", async () => {
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    let resolveRefresh!: () => void;
    const gate = new Promise<void>((resolve) => { resolveRefresh = resolve; });
    const fetchMock = liveFetch(async () => { await gate; return liveEnvelope({ access_token: liveAccessToken, refresh_token: "rotated-refresh", customer_id: "c-1" }); });
    vi.stubGlobal("fetch", fetchMock);
    const { unmount } = mountLive("/cart");
    await vi.waitFor(() => expect(fetchMock.mock.calls.filter(([input]) => new URL(String(input)).pathname === "/api/auth/refresh")).toHaveLength(1));
    // Another flow signed out while the exchange was in flight.
    unmount();
    window.localStorage.removeItem("siro_storefront_refresh_token");
    setCustomerAccessToken(undefined);
    resolveRefresh();
    await flush();
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBeNull();
    expect(getCustomerAccessToken()).toBe("");
  });

  it("keeps the session on a transient mount refresh failure", async () => {
    setCustomerAccessToken("previous-access-token");
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    vi.stubGlobal("fetch", liveFetch(async () => { throw new TypeError("offline"); }));
    mountLive("/cart");
    await flush();
    expect(getCustomerAccessToken()).toBe("previous-access-token");
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBe("stored-refresh");
  });

  it("clears the module token on mount when nothing can restore the session", async () => {
    setCustomerAccessToken("previous-access-token");
    vi.stubGlobal("fetch", liveFetch(async () => liveEnvelope(null)));
    mountLive("/cart");
    await flush();
    expect(getCustomerAccessToken()).toBe("");
  });
});

function mount(path = "/cart", options: { quoteMode?: "required" | "auto" | "off"; onePage?: boolean } = {}) {
  window.history.replaceState({}, "", path);
  return renderHook(() => usePurchaseFlow(options));
}

function setOnline(value: boolean) {
  Object.defineProperty(navigator, "onLine", { configurable: true, value });
}

beforeEach(() => {
  window.localStorage.clear();
  window.sessionStorage.clear();
  setCustomerAccessToken(undefined);
  setOnline(true);
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "");
  window.history.replaceState({}, "", "/cart");
});

afterEach(() => {
  setOnline(true);
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  window.localStorage.clear();
  window.sessionStorage.clear();
});

describe("purchase flow hook", () => {
  it("completes cart, quote, voucher, gift, B2B and order placement", async () => {
    const { result } = mount();

    await act(async () => { await result.current.addToCart(); });
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.step).toBe("quote");
    expect(result.current.subtotal).toBeGreaterThan(0);

    await act(async () => { await result.current.createQuote(); });
    expect(result.current.quote).toBeDefined();
    expect(result.current.step).toBe("checkout");
    expect(result.current.breakdown.total).toBe(result.current.total);

    act(() => result.current.setVoucherCode("SAVE10"));
    await act(async () => { await result.current.applyVoucher(); });
    expect(result.current.voucher).toMatchObject({ code: "SAVE10", eligibility: "eligible" });
    expect(result.current.notice).toContain("10% voucher applied");

    act(() => result.current.setVoucherCode("NOPE"));
    await act(async () => { await result.current.applyVoucher(); });
    expect(result.current.voucher).toBeUndefined();
    expect(result.current.error).toMatch(/not eligible/i);

    act(() => result.current.setGiftCode("GIFT25"));
    await act(async () => { await result.current.applyGift(); });
    expect(result.current.gifts).toHaveLength(1);
    expect(result.current.notice).toContain("GIFT25");

    act(() => result.current.setGiftCode("gift25"));
    await act(async () => { await result.current.applyGift(); });
    expect(result.current.error).toMatch(/already applied/i);
    act(() => result.current.removeGift("GIFT25"));
    expect(result.current.gifts).toHaveLength(0);

    await act(async () => { await result.current.requestB2BQuote(); });
    expect(result.current.quoteRequest?.status).toBe("submitted");
    expect(result.current.notice).toMatch(/quote request submitted/i);
    await act(async () => { await result.current.approveB2BQuote(); });
    expect(result.current.quoteRequest?.status).toBe("approved");

    await act(async () => { await result.current.placeOrder(); });
    expect(result.current.order?.number).toBe("SO-100001");
    expect(result.current.step).toBe("order-result");
    expect(result.current.paymentState).toBe("authorized");
    expect(result.current.showRetry).toBe(false);

    await act(async () => { await result.current.refreshOrder(); });
    expect(result.current.notice).toMatch(/refreshed/i);
  });

  it("keeps an applied voucher discount on the placed order (PLATFORM-BUG-7)", async () => {
    const { result } = mount();

    await act(async () => { await result.current.addToCart(); });
    await act(async () => { await result.current.createQuote(); });
    act(() => result.current.setVoucherCode("SAVE10"));
    await act(async () => { await result.current.applyVoucher(); });
    expect(result.current.voucher).toMatchObject({ code: "SAVE10", eligibility: "eligible" });

    await act(async () => { await result.current.placeOrder(); });
    expect(result.current.order?.number).toBe("SO-100001");
    expect(result.current.step).toBe("order-result");
    // subtotal 125000 + shipping 25000 + tax 12500 - SAVE10 12500 = 150000.
    // The placed order must carry the discounted total, not the full 162500.
    expect(result.current.quote?.total.amount_minor).toBe(150000);
    expect(result.current.order?.total.amount_minor).toBe(150000);
  });

  it("skips the quote step when the store config does not require it", async () => {
    const { result } = mount("/cart", { quoteMode: "auto" });
    expect(result.current.quoteStepEnabled).toBe(false);
    expect(result.current.steps).toEqual(["cart", "checkout", "order-result"]);
    await act(async () => { await result.current.addToCart(); });
    expect(result.current.step).toBe("checkout");
    await act(async () => { await result.current.placeOrder(); });
    expect(result.current.quote).toBeDefined();
    expect(result.current.order?.number).toBe("SO-100001");
  });

  it("one-page checkout skips quote even when the config requires it", async () => {
    const { result } = mount("/checkout", { quoteMode: "required", onePage: true });
    expect(result.current.quoteStepEnabled).toBe(false);
    expect(result.current.steps).toEqual(["cart", "checkout", "order-result"]);
    expect(result.current.step).toBe("checkout");
    await act(async () => { await result.current.placeOrder(); });
    expect(result.current.quote).toBeDefined();
    expect(result.current.order?.number).toBe("SO-100001");
    expect(result.current.step).toBe("order-result");
  });

  it("validates quantity and fails closed while offline", async () => {
    const { result } = mount();
    act(() => result.current.editQuantity("abc"));
    expect(result.current.quantityError).toMatch(/whole-number/i);
    act(() => result.current.editQuantity("0"));
    expect(result.current.quantityError).toMatch(/at least 1/i);
    act(() => result.current.editQuantity("3"));
    expect(result.current.quantity).toBe(3);
    expect(result.current.quantityError).toBe("");

    setOnline(false);
    await act(async () => { window.dispatchEvent(new Event("offline")); });
    expect(result.current.error).toBe("");
    await act(async () => { await result.current.addToCart(); });
    expect(result.current.error).toMatch(/offline/i);
    await act(async () => { await result.current.createQuote(); });
    expect(result.current.error).toMatch(/offline/i);
    await act(async () => { await result.current.placeOrder(); });
    expect(result.current.error).toMatch(/offline/i);
  });

  it("reports checkout validation, payment failures and provider outcomes", async () => {
    {
      const { result } = mount("/checkout");
      act(() => result.current.setEmail("not-an-email"));
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.error).toMatch(/valid email/i);
      expect(result.current.fieldErrors.email).toBeDefined();
    }

    {
      const { result } = mount("/checkout");
      act(() => result.current.setAddress({ name: "", line1: "", city: "", country: "", postal_code: "" }));
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.fieldErrors.name).toBeDefined();
      expect(result.current.step).toBe("quote");
    }

    {
      const { result } = mount("/checkout?payment-failure=1");
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.error).toMatch(/declined/i);
      expect(result.current.paymentState).toBe("failed");
      expect(result.current.showRetry).toBe(true);
    }

    {
      const { result } = mount("/checkout?payment-unknown=1");
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.error).toMatch(/unknown/i);
      expect(result.current.paymentState).toBe("unknown");
    }

    {
      const { result } = mount("/checkout?payment-pending=1");
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.paymentState).toBe("pending");
      expect(result.current.step).toBe("order-result");
      expect(result.current.isPending).toBe(true);
    }

    {
      const { result } = mount("/checkout?timeout=1");
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.order?.number).toBe("SO-100001");
      expect(result.current.notice).toMatch(/reconciled safely/i);
    }

    {
      vi.stubEnv("NEXT_PUBLIC_STOREFRONT_ALLOW_FIXTURE", "0");
      const { result } = mount("/checkout");
      expect(result.current.checkoutUnavailable).toBe(true);
      await act(async () => { await result.current.placeOrder(); });
      expect(result.current.error).toBe(CHECKOUT_UNAVAILABLE_NOTICE);
    }
  });

  it("manages the account session, profile, password and subscriptions", async () => {
    const { result } = mount("/account");

    act(() => {
      result.current.setLoginEmail("buyer@example.com");
      result.current.setPassword("fixture-password");
    });
    await act(async () => { await result.current.login(); });
    expect(result.current.sessionToken).toBe("customer-token-fixture");
    expect(result.current.accountName).toBe("Nguyen Van A");
    expect(result.current.subscriptionsState).toBe("ready");
    expect(result.current.subscriptions).toHaveLength(1);

    act(() => {
      result.current.setDisplayName("New Name");
      result.current.setBirthdate("1990-01-01");
    });
    await act(async () => { await result.current.saveName(); });
    expect(result.current.accountName).toBe("New Name");
    expect(result.current.birthdate).toBe("1990-01-01");
    expect(result.current.nameNotice).toMatch(/saved/i);

    await act(async () => { await result.current.resendVerification(); });
    expect(result.current.resendNotice).toMatch(/verification email sent/i);

    act(() => {
      result.current.setCurrentPw("fixture-password");
      result.current.setNewPw("new-password");
    });
    await act(async () => { await result.current.changePw(); });
    expect(result.current.pwNotice).toMatch(/password changed/i);
    expect(result.current.editingPw).toBe(false);

    await act(async () => { await result.current.loadSubscriptionDetail("subscription-fixture-1"); });
    expect(result.current.subscription?.product_name).toBe("Siro monthly delivery");
    await act(async () => { await result.current.loadSubscriptionDetail("missing"); });
    expect(result.current.error).toMatch(/subscription not found/i);

    await act(async () => { await result.current.loadOrderDetail("missing"); });
    expect(result.current.error).toMatch(/order not found/i);

    act(() => result.current.logout());
    expect(result.current.sessionToken).toBe("");
    expect(result.current.subscriptions).toHaveLength(0);
    expect(result.current.authState).toBe("Signed out");
  });

  it("rejects missing credentials and shows a sign-in failure", async () => {
    {
      const { result } = mount("/account");
      act(() => {
        result.current.setLoginEmail("");
        result.current.setPassword("");
      });
      await act(async () => { await result.current.login(); });
      expect(result.current.error).toMatch(/enter your email and password/i);
    }

    {
      const { result } = mount("/account");
      act(() => {
        result.current.setLoginEmail("buyer@example.com");
        result.current.setPassword("wrong-password");
      });
      await act(async () => { await result.current.login(); });
      expect(result.current.error).toMatch(/incorrect|failed/i);
      expect(result.current.authState).toMatch(/could not sign you in/i);
    }
  });

  it("recovers guest orders and order details", async () => {
    {
      const { result } = mount("/account");
      act(() => result.current.setGuestEmail("buyer@example.com"));
      await act(async () => { await result.current.loadGuestOrder("guest-order-token-fixture"); });
      expect(result.current.order?.number).toBe("SO-100001");
      expect(result.current.step).toBe("order-detail");
      expect(result.current.notice).toMatch(/guest order access verified/i);
      expect(window.location.search).not.toContain("guest_token");
    }

    {
      const { result } = mount("/account");
      await act(async () => { await result.current.loadGuestOrder("bad-token"); });
      expect(result.current.error).toMatch(/guest order link is invalid/i);
    }

    {
      const { result } = mount("/account");
      await act(async () => { await result.current.loadOrderDetail("order-1"); });
      expect(result.current.authState).toMatch(/sign in to view order details/i);
    }

    {
      const { result } = mount("/account");
      await act(async () => { await result.current.refreshOrder(); });
      expect(result.current.notice).toMatch(/no confirmed order/i);
      await act(async () => { await result.current.logout(); });
      expect(result.current.order).toBeUndefined();
    }
  });

  it("handles pickup fulfillment, proof upload and proof submission", async () => {
    const createObjectURL = vi.fn(() => "blob:proof");
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });

    const { result } = mount("/quote");
    await act(async () => { await result.current.addToCart(); });
    act(() => result.current.selectFulfillment("pickup"));
    await act(async () => { await Promise.resolve(); });
    expect(result.current.pickupPoints).toHaveLength(1);
    await act(async () => { await result.current.createQuote(); });
    expect(result.current.error).toMatch(/pickup point/i);
    act(() => result.current.setPickupPoint("HN-01"));
    await act(async () => { await result.current.createQuote(); });
    expect(result.current.quote?.pickup?.code).toBe("HN-01");

    await act(async () => { await result.current.submitProof(undefined, "result"); });
    expect(result.current.proofError).toMatch(/enter a reference or upload a receipt/i);

    const file = new File(["receipt"], "receipt.png", { type: "image/png" });
    await act(async () => { await result.current.uploadProofFile(file, "result"); });
    expect(result.current.proofUrl).toBe("blob:proof");
    expect(result.current.notice).toMatch(/proof ready/i);
    await act(async () => { await result.current.uploadProofFile(file, "detail"); });

    await act(async () => { await result.current.placeOrder(); });
    const order = result.current.order!;
    act(() => result.current.setProofReference("REF-1"));
    const transport = vi.fn(async () => new Response(JSON.stringify({ success: true }), { status: 200, headers: { "Content-Type": "application/json" } }));
    vi.stubGlobal("fetch", transport);
    await act(async () => { await result.current.submitProof(order, "result"); });
    expect(result.current.notice).toMatch(/proof submitted/i);
    expect(transport).toHaveBeenCalled();

    vi.stubGlobal("fetch", vi.fn(async () => new Response(JSON.stringify({ message: "rejected" }), { status: 422, headers: { "Content-Type": "application/json" } })));
    await act(async () => { await result.current.submitProof(order, "detail"); });
    expect(result.current.proofError).toMatch(/rejected/);
  });
});
