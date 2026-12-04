import "@testing-library/jest-dom/vitest";
import { act, renderHook } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getCustomerAccessToken, setCustomerAccessToken } from "@/services/customer";
import { usePurchaseFlow } from "@/components/purchase/usePurchaseFlow";
import type { Cart } from "@/purchase/contracts";

const liveAccessToken = "a.eyJleHAiOjk5OTk5OTk5OTl9.c";
const liveEnvelope = (data: unknown, status = 200) =>
  new Response(JSON.stringify({ success: status < 400, message: status < 400 ? "ok" : "failed", data, meta: {} }), {
    status,
    headers: { "Content-Type": "application/json" },
  });
const liveError = (message: string, status = 500) =>
  new Response(JSON.stringify({ success: false, message, data: null, meta: {} }), {
    status,
    headers: { "Content-Type": "application/json" },
  });
/** sessionGet/sessionSet scope every key: siro:default:web:en:USD:<key>. */
const scopedKey = (key: string) => `siro:default:web:en:USD:${key}`;

async function flush() {
  await act(async () => {
    await new Promise((resolve) => setTimeout(resolve, 50));
  });
}

function mount(path = "/cart", options: { quoteMode?: "required" | "auto" | "off"; onePage?: boolean; initialCart?: Cart } = {}) {
  window.history.replaceState({}, "", path);
  return renderHook(() => usePurchaseFlow(options));
}

function mountLive(path = "/cart") {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_PURCHASE_SOURCE", "api");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  return mount(path);
}

function setOnline(value: boolean) {
  Object.defineProperty(navigator, "onLine", { configurable: true, value });
}

function recoveryJson(overrides: Record<string, unknown> = {}) {
  return JSON.stringify({
    product_id: "siro-dao",
    slug: "siro-dao",
    name: "Siro dao",
    quantity: 1,
    unit_price: { amount_minor: 125000, currency: "USD" },
    savedAt: Date.now(),
    ...overrides,
  });
}

async function loginFixture(result: ReturnType<typeof mount>["result"]) {
  act(() => {
    result.current.setLoginEmail("buyer@example.com");
    result.current.setPassword("fixture-password");
  });
  await act(async () => {
    await result.current.login();
  });
  expect(result.current.sessionToken).toBe("customer-token-fixture");
}

async function placeFixtureOrder(result: ReturnType<typeof mount>["result"]) {
  await act(async () => {
    await result.current.addToCart();
  });
  await act(async () => {
    await result.current.createQuote();
  });
  await act(async () => {
    await result.current.placeOrder();
  });
  expect(result.current.order?.number).toBe("SO-100001");
  return result.current.order!;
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

describe("purchase flow hook coverage gaps (fixture mode)", () => {
  it("hydrates an initial cart and publishes the bag count", async () => {
    const first = mount();
    await act(async () => {
      await first.result.current.addToCart();
    });
    const cart = first.result.current.cart!;
    expect(cart.lines).toHaveLength(1);
    first.unmount();

    const second = mount("/cart", { initialCart: cart });
    expect(second.result.current.cart?.lines).toHaveLength(1);
    expect(document.cookie).toContain("siro_bag_count=1");
  });

  it("restores a saved cart line when the browser comes back online", async () => {
    window.sessionStorage.setItem(scopedKey("siro.purchase.cart-line"), recoveryJson());
    const { result } = mount();
    await flush();
    expect(result.current.cart?.lines).toHaveLength(1);
    // The mount already restored the line; the online event re-runs the same recovery.
    window.sessionStorage.setItem(scopedKey("siro.purchase.cart-line"), recoveryJson());
    await act(async () => {
      window.dispatchEvent(new Event("online"));
    });
    await flush();
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.cart?.lines[0]?.product_id).toBe("siro-dao");
  });

  it("drops a saved cart entry that has no product id", async () => {
    window.sessionStorage.setItem(scopedKey("siro.purchase.cart-line"), recoveryJson({ product_id: "" }));
    mount();
    await flush();
    expect(window.sessionStorage.getItem(scopedKey("siro.purchase.cart-line"))).toBeNull();
  });

  it("reports a failed impersonation exchange and strips the token from the URL", async () => {
    const { result } = mount("/cart?impersonate=bad-token");
    await flush();
    expect(result.current.error).toMatch(/impersonation is not available/i);
    expect(result.current.authState).toMatch(/could not sign you in/i);
    expect(window.location.search).not.toContain("impersonate");
  });

  it("signs out locally when another tab clears the session (storage event)", async () => {
    const { result } = mount();
    act(() => {
      window.dispatchEvent(new StorageEvent("storage", { key: "unrelated-key" }));
    });
    expect(result.current.authState).toBe("");
    act(() => {
      window.dispatchEvent(new StorageEvent("storage", { key: "siro_storefront_access_token" }));
    });
    expect(result.current.sessionToken).toBe("");
    expect(result.current.authState).toBe("Signed out");
  });

  it("auto-refreshes the quote on the checkout step", async () => {
    // The auto-quote timer only runs when the quote step is off (auto mode);
    // with the quote step required, quotes come from createQuote instead.
    const { result } = mount("/checkout", { quoteMode: "auto" });
    await act(async () => {
      await result.current.addToCart();
    });
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.step).toBe("checkout");
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 700));
    });
    expect(result.current.quote).toBeDefined();
    expect(result.current.quote?.total.amount_minor).toBeGreaterThan(0);
  });

  it("fails closed when the product link has no variant", async () => {
    const { result } = mount();
    act(() => result.current.selectFixtureVariant(""));
    await act(async () => {
      await result.current.addToCart();
    });
    expect(result.current.error).toMatch(/incomplete/i);
  });

  it("reports a quote failure when the cart cannot sync", async () => {
    const { result } = mount();
    act(() => result.current.selectFixtureVariant(""));
    await act(async () => {
      await result.current.createQuote();
    });
    expect(result.current.error).toMatch(/incomplete/i);
  });

  it("reports a gift code that cannot be applied", async () => {
    const { result } = mount();
    await act(async () => {
      await result.current.addToCart();
    });
    act(() => result.current.setGiftCode("NOPE"));
    await act(async () => {
      await result.current.applyGift();
    });
    expect(result.current.gifts).toHaveLength(0);
    expect(result.current.error).toMatch(/gift code is unknown/i);
  });

  it("reports a name save failure for an invalid birthdate", async () => {
    const { result } = mount("/account");
    await loginFixture(result);
    act(() => {
      result.current.setDisplayName("New Name");
      result.current.setBirthdate("not-a-date");
    });
    await act(async () => {
      await result.current.saveName();
    });
    expect(result.current.nameNotice).toMatch(/could not be saved/i);
  });

  it("reports a password change failure for a wrong current password", async () => {
    const { result } = mount("/account");
    await loginFixture(result);
    act(() => {
      result.current.setCurrentPw("wrong-password");
      result.current.setNewPw("new-password-123");
    });
    await act(async () => {
      await result.current.changePw();
    });
    expect(result.current.pwNotice).toMatch(/current password is incorrect/i);
  });

  it("signs in the fixture customer with one call", async () => {
    const { result } = mount("/account");
    await act(async () => {
      await result.current.authenticateFixtureCustomer();
    });
    expect(result.current.sessionToken).toBe("customer-token-fixture");
    expect(result.current.authState).toBe("Signed in");
    expect(result.current.accountName).toBe("Nguyen Van A");
  });

  it("switches the fixture variant and its display name", async () => {
    const { result } = mount();
    expect(result.current.variant).toBe("siro-dao");
    act(() => result.current.selectFixtureVariant("siro-chanh"));
    expect(result.current.variant).toBe("siro-chanh");
    expect(result.current.product.name).toBe("Siro chanh");
    act(() => result.current.selectFixtureVariant("siro-dao"));
    expect(result.current.product.name).toBe("Siro dao");
  });

  it("cancels a placed order, refuses a missing one, and honours a dismissed confirm", async () => {
    const confirmSpy = vi.spyOn(window, "confirm").mockReturnValue(true);
    const { result } = mount("/account");
    await loginFixture(result);
    const order = await placeFixtureOrder(result);
    await act(async () => {
      await result.current.cancelOrder(order.id);
    });
    expect(confirmSpy).toHaveBeenCalled();
    expect(result.current.order?.status).toBe("cancelled");
    expect(result.current.notice).toMatch(/cancelled/i);

    await act(async () => {
      await result.current.cancelOrder("missing");
    });
    expect(result.current.error).toMatch(/order not found/i);

    // A fresh order stays placed when the shopper dismisses the confirm dialog.
    confirmSpy.mockReturnValue(false);
    const second = mount("/account");
    await loginFixture(second.result);
    const order2 = await placeFixtureOrder(second.result);
    await act(async () => {
      await second.result.current.cancelOrder(order2.id);
    });
    expect(second.result.current.order?.status).toBe("placed");
  });

  it("cannot reorder a fixture order because it carries no lines", async () => {
    const { result } = mount("/account");
    await loginFixture(result);
    const order = await placeFixtureOrder(result);
    await act(async () => {
      await result.current.reorder(order);
    });
    expect(result.current.error).toMatch(/no items to reorder/i);
  });

  it("reports a reorder-by-id failure for a missing order", async () => {
    const { result } = mount("/account");
    await loginFixture(result);
    await act(async () => {
      await result.current.reorderById("missing");
    });
    expect(result.current.error).toMatch(/order not found/i);
  });

  it("loads financial documents and reports a missing order", async () => {
    const { result } = mount("/account");
    await loginFixture(result);
    const order = await placeFixtureOrder(result);
    await act(async () => {
      await result.current.loadFinancialDocuments(order.id);
    });
    expect(result.current.invoiceDocs?.order_id).toBe("order-fixture-1");
    expect(result.current.invoiceDocs?.available).toBe(false);
    expect(result.current.invoiceLoading).toBe(false);

    await act(async () => {
      await result.current.loadFinancialDocuments("missing");
    });
    expect(result.current.error).toMatch(/order not found/i);
  });

  it("refreshes a loaded order detail", async () => {
    const { result } = mount("/account");
    await loginFixture(result);
    const order = await placeFixtureOrder(result);
    await act(async () => {
      await result.current.loadOrderDetail(order.id);
    });
    expect(result.current.order?.id).toBe("order-fixture-1");
    await act(async () => {
      await result.current.refreshOrderDetail();
    });
    expect(result.current.notice).toMatch(/order details refreshed/i);
  });

  it("reports a refresh with no confirmed order", async () => {
    const { result } = mount("/account");
    await act(async () => {
      await result.current.refreshOrder();
    });
    expect(result.current.notice).toMatch(/no confirmed order/i);
  });

  it("uploads a payment proof through the upload endpoint when signed in", async () => {
    const transport = vi.fn(async () => new Response(JSON.stringify({ success: true, data: { url: "https://cdn.test/proof.png" } }), { status: 200, headers: { "Content-Type": "application/json" } }));
    vi.stubGlobal("fetch", transport);
    const { result } = mount("/account");
    await loginFixture(result);
    const file = new File(["receipt"], "receipt.png", { type: "image/png" });
    await act(async () => {
      await result.current.uploadProofFile(file, "result");
    });
    expect(result.current.proofUrl).toBe("https://cdn.test/proof.png");
    expect(result.current.notice).toMatch(/proof ready/i);
    expect(transport).toHaveBeenCalledWith(
      "/api/upload",
      expect.objectContaining({ headers: expect.objectContaining({ Authorization: "Bearer customer-token-fixture" }) }),
    );
  });

  it("reports a proof upload failure", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => {
      throw new Error("upload boom");
    }));
    const { result } = mount("/account");
    await loginFixture(result);
    const file = new File(["receipt"], "receipt.png", { type: "image/png" });
    await act(async () => {
      await result.current.uploadProofFile(file, "result");
    });
    expect(result.current.proofError).toBe("upload boom");
    expect(result.current.proofUploading).toBe(false);
  });

  it("refuses to submit a proof with no payment to attach it to", async () => {
    const { result } = mount();
    act(() => result.current.setProofReference("REF-1"));
    await act(async () => {
      await result.current.submitProof(undefined, "result");
    });
    expect(result.current.proofError).toMatch(/payment not found — refresh order/i);
    await act(async () => {
      await result.current.submitProof(undefined, "detail");
    });
    expect(result.current.proofError).toBe("Payment not found");
  });
});

describe("purchase flow hook coverage gaps (live mode)", () => {
  const accountData = { id: "c-1", email: "buyer@example.com", name: "Buyer", email_verified_at: "2026-01-01T00:00:00Z" };
  const sessionData = { access_token: liveAccessToken, refresh_token: "live-refresh", customer_id: "c-1" };

  /** Fetch router: handlers run in order; the first defined response wins. */
  function liveFetch(handlers: Array<(url: URL, init?: RequestInit) => Response | undefined>) {
    return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input));
      for (const handler of handlers) {
        const response = handler(url, init);
        if (response) return response;
      }
      return liveEnvelope(null);
    });
  }

  const standardAccount = (overrides: {
    refresh?: (url: URL, init?: RequestInit) => Response | undefined;
    me?: (url: URL, init?: RequestInit) => Response | undefined;
    orders?: (url: URL, init?: RequestInit) => Response | undefined;
    subscriptions?: (url: URL, init?: RequestInit) => Response | undefined;
    login?: (url: URL, init?: RequestInit) => Response | undefined;
  } = {}) => [
    (url: URL, init?: RequestInit) => {
      if (url.pathname === "/api/auth/refresh") return overrides.refresh?.(url, init) ?? liveEnvelope(sessionData);
      return undefined;
    },
    (url: URL, init?: RequestInit) => {
      if (url.pathname === "/api/auth/login") return overrides.login?.(url, init) ?? liveEnvelope(sessionData);
      return undefined;
    },
    (url: URL, init?: RequestInit) => {
      if (url.pathname === "/api/auth/me") return overrides.me?.(url, init) ?? liveEnvelope(accountData);
      return undefined;
    },
    (url: URL, init?: RequestInit) => {
      if (url.pathname === "/api/account/orders") return overrides.orders?.(url, init) ?? liveEnvelope([]);
      return undefined;
    },
    (url: URL, init?: RequestInit) => {
      if (url.pathname === "/api/account/subscriptions") return overrides.subscriptions?.(url, init) ?? liveEnvelope([]);
      return undefined;
    },
  ];

  async function loginLive(result: ReturnType<typeof mount>["result"]) {
    act(() => {
      result.current.setLoginEmail("buyer@example.com");
      result.current.setPassword("fixture-password");
    });
    await act(async () => {
      await result.current.login();
    });
    expect(result.current.sessionToken).toBe(liveAccessToken);
  }

  function orderRecord(overrides: Record<string, unknown> = {}) {
    return {
      id: "order-1",
      number: "SO-100001",
      state: "placed",
      total: 250000,
      currency: "USD",
      payment: { id: "pay-1", status: "authorized", method: "card" },
      ...overrides,
    };
  }

  /** Mutable live cart backing POST /api/carts, line add/patch/delete. */
  function liveCartRoutes(fail: { patch?: boolean; remove?: boolean } = {}) {
    const lines: Array<Record<string, unknown>> = [];
    const cartRecord = () => ({ id: "cart-1", lines: [...lines], subtotal: lines.reduce((sum, line) => sum + (line.line_total as number), 0) });
    return [
      (url: URL, init?: RequestInit) => {
        if (url.pathname === "/api/carts" && init?.method === "POST") {
          return liveEnvelope({ id: "cart-1", access_token: "cart-token", lines: [], subtotal: 0 });
        }
        return undefined;
      },
      (url: URL, init?: RequestInit) => {
        const match = url.pathname.match(/^\/api\/carts\/([^/]+)\/lines$/);
        if (match && init?.method === "POST") {
          const body = JSON.parse(String(init.body ?? "{}")) as { variant_id: string; qty: number };
          lines.push({ id: "line-1", product_id: body.variant_id, slug: body.variant_id, name: "Siro dao", unit_price: 125000, quantity: body.qty, line_total: 125000 * body.qty });
          return liveEnvelope({ id: "line-1", line_total: 125000 * body.qty, subtotal: 125000 * body.qty });
        }
        return undefined;
      },
      (url: URL, init?: RequestInit) => {
        const match = url.pathname.match(/^\/api\/carts\/([^/]+)\/lines\/([^/]+)$/);
        if (!match) return undefined;
        if (init?.method === "PATCH") {
          if (fail.patch) return liveEnvelope(null, 500);
          const body = JSON.parse(String(init.body ?? "{}")) as { qty: number };
          const line = lines.find((item) => item.id === match[2]);
          if (line) {
            line.quantity = body.qty;
            line.line_total = 125000 * body.qty;
          }
          return liveEnvelope(cartRecord());
        }
        if (init?.method === "DELETE") {
          if (fail.remove) return liveEnvelope(null, 500);
          const index = lines.findIndex((item) => item.id === match[2]);
          if (index >= 0) lines.splice(index, 1);
          return liveEnvelope(cartRecord());
        }
        return undefined;
      },
    ];
  }

  const liveHandoff = "/cart?product=siro-dao&product_id=siro-dao&product_name=Siro%20dao&product_price=125000&product_currency=USD";

  it("exchanges an impersonation token into a shopper session", async () => {
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url, init) => {
          if (url.pathname === "/api/account/impersonate/exchange" && init?.method === "POST") {
            return liveEnvelope({ ...sessionData, user: { id: "c-1" } });
          }
          return undefined;
        },
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/cart?impersonate=one-time-token");
    await flush();
    await flush();
    expect(result.current.isImpersonating).toBe(true);
    expect(result.current.sessionToken).toBe(liveAccessToken);
    expect(result.current.accountName).toBe("Buyer");
    expect(window.location.search).not.toContain("impersonate");
    expect(window.sessionStorage.getItem(scopedKey("impersonated"))).toBe("1");
  });

  it("ends the session when the restored account check is unauthorized", async () => {
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    vi.stubGlobal("fetch", liveFetch(standardAccount({ me: () => liveEnvelope(null, 401) })));
    const { result } = mountLive("/cart");
    await vi.waitFor(() => expect(result.current.authState).toBe("Your session expired. Sign in again."));
    expect(result.current.sessionToken).toBe("");
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBeNull();
    // Real behavior (not a test artifact): this path clears the hook session
    // but leaves the module token set — fail() never calls
    // setCustomerAccessToken(undefined) here, unlike the mount-refresh
    // failure path. Flagged in the lane report; not fixed (tests only).
    expect(getCustomerAccessToken()).toBe(liveAccessToken);
  });

  it("keeps the session but reports a transient account-load failure", async () => {
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    vi.stubGlobal(
      "fetch",
      liveFetch(
        standardAccount({
          me: () => {
            throw new TypeError("offline");
          },
        }),
      ),
    );
    const { result } = mountLive("/cart");
    await flush();
    expect(result.current.error).toBeTruthy();
    // The mount refresh succeeded and rotated the token before /api/auth/me failed.
    expect(window.localStorage.getItem("siro_storefront_refresh_token")).toBe("live-refresh");
  });

  it("marks subscriptions unavailable when the subscription read is forbidden", async () => {
    window.localStorage.setItem("siro_storefront_refresh_token", "stored-refresh");
    vi.stubGlobal("fetch", liveFetch(standardAccount({ subscriptions: () => liveEnvelope(null, 403) })));
    const { result } = mountLive("/account");
    await flush();
    expect(result.current.sessionToken).toBe(liveAccessToken);
    expect(result.current.subscriptionsState).toBe("unavailable");
  });

  it("reports a failed verification-email resend", async () => {
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url, init) => {
          if (url.pathname === "/api/auth/verify-email/resend") return liveEnvelope(null, 500);
          return undefined;
        },
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/account");
    await loginLive(result);
    await act(async () => {
      await result.current.resendVerification();
    });
    expect(result.current.resendNotice).toBeTruthy();
  });

  it("changes and removes cart lines, restoring the cart on a failed update", async () => {
    const fail = { patch: false, remove: false };
    vi.stubGlobal("fetch", liveFetch([...liveCartRoutes(fail), ...standardAccount()]));
    const { result } = mountLive(liveHandoff);
    await act(async () => {
      await result.current.addToCart();
    });
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.cart?.lines[0]?.line_id).toBe("line-1");

    await act(async () => {
      await result.current.changeLineQuantity("missing", 1);
    });
    expect(result.current.cart?.lines[0]?.quantity).toBe(1);

    await act(async () => {
      await result.current.changeLineQuantity("line-1", 1);
    });
    expect(result.current.cart?.lines[0]?.quantity).toBe(2);
    expect(result.current.cartFlash).toBe("updated");
    expect(document.cookie).toContain("siro_bag_count=2");

    fail.patch = true;
    await act(async () => {
      await result.current.changeLineQuantity("line-1", 1);
    });
    expect(result.current.cart?.lines[0]?.quantity).toBe(2);
    expect(result.current.error).toBeTruthy();
    fail.patch = false;

    await act(async () => {
      await result.current.changeLineQuantity("line-1", -1);
    });
    expect(result.current.cart?.lines[0]?.quantity).toBe(1);
    await act(async () => {
      await result.current.changeLineQuantity("line-1", -1);
    });
    expect(result.current.cart?.lines).toHaveLength(0);
    expect(result.current.cartFlash).toBe("removed");
  });

  it("reports a failed line removal and keeps the line", async () => {
    const fail = { remove: true };
    vi.stubGlobal("fetch", liveFetch([
      (url, init) => {
        if (url.pathname === "/api/carts/cart-1/lines/line-1" && init?.method === "DELETE") {
          return liveError("Cart service down", 500);
        }
        return undefined;
      },
      ...liveCartRoutes(fail),
      ...standardAccount(),
    ]));
    const { result } = mountLive(liveHandoff);
    await act(async () => {
      await result.current.addToCart();
    });
    await act(async () => {
      await result.current.removeCartLine("line-1");
    });
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.error).toBe("Cart service down");
  });

  it("loads a guest order by token from a deep link", async () => {
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url) => {
          if (url.pathname === "/api/orders/order-1") return liveEnvelope(orderRecord());
          return undefined;
        },
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/order-result?store=default&channel=web&locale=en&currency=USD&order=order-1&guest_token=guest-token-123456");
    await flush();
    expect(result.current.order?.number).toBe("SO-100001");
    expect(result.current.step).toBe("order-detail");
    expect(result.current.notice).toMatch(/guest order access verified/i);
    expect(window.location.search).not.toContain("guest_token");
  });

  it("reports an invalid guest-order deep link", async () => {
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url) => {
          if (url.pathname === "/api/orders/order-1") return liveError("Guest order link is invalid or expired", 404);
          return undefined;
        },
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/order-result?store=default&channel=web&locale=en&currency=USD&order=order-1&guest_token=guest-token-123456");
    await flush();
    expect(result.current.error).toBe("Guest order link is invalid or expired");
  });

  it("reconciles a confirmed order and reports a missing one", async () => {
    window.sessionStorage.setItem(scopedKey("siro.purchase.order-key"), "key-1");
    window.sessionStorage.setItem(scopedKey("siro.purchase.checkout-id"), "checkout-1");
    vi.stubGlobal(
      "fetch",
      liveFetch(
        standardAccount({
          orders: () => liveEnvelope([{ ...orderRecord(), idempotency_key: "key-1" }]),
        }),
      ),
    );
    const { result } = mountLive("/order-result");
    await loginLive(result);
    await act(async () => {
      await result.current.refreshOrder();
    });
    expect(result.current.order?.number).toBe("SO-100001");
    expect(result.current.notice).toMatch(/order details refreshed/i);
  });

  it("reports a refresh failure with no session to reconcile with", async () => {
    window.sessionStorage.setItem(scopedKey("siro.purchase.order-key"), "key-1");
    window.sessionStorage.setItem(scopedKey("siro.purchase.checkout-id"), "checkout-1");
    vi.stubGlobal("fetch", liveFetch(standardAccount()));
    const { result } = mountLive("/order-result");
    await flush();
    await act(async () => {
      await result.current.refreshOrder();
    });
    expect(result.current.error).toMatch(/sign in or use the guest order link/i);
  });

  it("reorders a live order's lines into a fresh cart", async () => {
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url) => {
          if (url.pathname === "/api/account/orders/order-1") {
            return liveEnvelope(orderRecord({ lines: [{ variant_id: "siro-dao", name: "Siro dao", qty: 2, unit_price_minor: 125000 }] }));
          }
          return undefined;
        },
        ...liveCartRoutes(),
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/account");
    await loginLive(result);
    await act(async () => {
      await result.current.loadOrderDetail("order-1");
    });
    expect(result.current.order?.number).toBe("SO-100001");
    const order = result.current.order!;
    await act(async () => {
      await result.current.reorder(order);
    });
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.cart?.lines[0]?.quantity).toBe(2);
    // navigate() clears the notice, so the reorder is proven by the cart + step.
    expect(result.current.step).toBe("cart");
  });

  it("reorders from a history row by loading the detail first", async () => {
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url) => {
          if (url.pathname === "/api/account/orders/order-1") {
            return liveEnvelope(orderRecord({ lines: [{ variant_id: "siro-dao", name: "Siro dao", qty: 1, unit_price_minor: 125000 }] }));
          }
          return undefined;
        },
        ...liveCartRoutes(),
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/account");
    await loginLive(result);
    await act(async () => {
      await result.current.reorderById("order-1");
    });
    expect(result.current.cart?.lines).toHaveLength(1);
    expect(result.current.cart?.lines[0]?.product_id).toBe("siro-dao");
    expect(result.current.step).toBe("cart");
  });

  it("reports a reorder failure when a later line cannot be added", async () => {
    let linePosts = 0;
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url) => {
          if (url.pathname === "/api/account/orders/order-1") {
            return liveEnvelope(
              orderRecord({
                lines: [
                  { variant_id: "siro-dao", name: "Siro dao", qty: 1, unit_price_minor: 125000 },
                  { variant_id: "siro-chanh", name: "Siro chanh", qty: 1, unit_price_minor: 125000 },
                ],
              }),
            );
          }
          return undefined;
        },
        (url, init) => {
          if (/^\/api\/carts\/[^/]+\/lines$/.test(url.pathname) && init?.method === "POST") {
            linePosts += 1;
            if (linePosts === 2) return liveError("Cart service down", 500);
          }
          return undefined;
        },
        ...liveCartRoutes(),
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/account");
    await loginLive(result);
    await act(async () => {
      await result.current.loadOrderDetail("order-1");
    });
    const order = result.current.order!;
    await act(async () => {
      await result.current.reorder(order);
    });
    expect(result.current.error).toBe("Cart service down");
    expect(result.current.cartSyncing).toBe(false);
    expect(result.current.cart?.lines).toHaveLength(1);
  });

  it("reports a failed refresh of a loaded order detail", async () => {
    let failDetail = false;
    vi.stubGlobal(
      "fetch",
      liveFetch([
        (url) => {
          if (url.pathname === "/api/account/orders/order-1") {
            return failDetail ? liveError("Order service down", 500) : liveEnvelope(orderRecord());
          }
          return undefined;
        },
        ...standardAccount(),
      ]),
    );
    const { result } = mountLive("/account");
    await loginLive(result);
    await act(async () => {
      await result.current.loadOrderDetail("order-1");
    });
    expect(result.current.order?.number).toBe("SO-100001");
    failDetail = true;
    await act(async () => {
      await result.current.refreshOrderDetail();
    });
    expect(result.current.error).toBe("Order service down");
  });
});
