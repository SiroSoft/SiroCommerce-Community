import { describe, expect, it, vi } from "vitest";
import { ApiPurchaseAdapter } from "../purchase/api-adapter.js";
import { PurchaseService } from "../purchase/service.js";
import { PurchaseError } from "../purchase/contracts.js";

const product = { product_id: "variant-1", slug: "siro-dao", name: "Siro dao", unit_price: { amount_minor: 125000, currency: "VND" }, quantity: 2 };
const envelope = (data: unknown) => new Response(JSON.stringify({ success: true, message: "ok", data, meta: {} }), { status: 200, headers: { "Content-Type": "application/json" } });
const errorResponse = (status: number) => new Response(JSON.stringify({ success: false, message: "failed", meta: { errors: { email: ["Invalid"] } } }), { status, headers: { "Content-Type": "application/json" } });

function adapter(fetch: typeof globalThis.fetch, extra: Record<string, unknown> = {}) {
  return new ApiPurchaseAdapter({ baseUrl: "https://commerce.test", fetch, ...extra });
}

const cartData = (overrides: Record<string, unknown> = {}) => ({
  id: "cart-1", token: "cart-token",
  lines: [{ id: "line-1", product_id: "variant-1", slug: "siro-dao", name: "Siro dao", unit_price: 125000, quantity: 2, line_total: 250000 }],
  subtotal_minor: 250000, ...overrides,
});
const address = { name: "A", line1: "1", city: "Hanoi", country: "VN", postal_code: "100000" };
const quoteData = { subtotal_minor: 250000, shipping_minor: 25000, tax_minor: 0, total_minor: 275000, expires_at: "2099-01-01T00:00:00Z" };
const orderData = { id: "order-1", number: "SO-1", state: "placed", grand_total_minor: 275000, currency: "VND" };

async function driveToPlaced(fetch: ReturnType<typeof vi.fn>) {
  const purchase = new PurchaseService(adapter(fetch as typeof globalThis.fetch));
  const cart = await purchase.addProduct(product);
  await purchase.quote({ cart_id: cart.id, shipping_address: address, shipping_method: "standard" });
  const checkout = await purchase.checkout({ cart_id: cart.id, shipping_address: address, shipping_method: "standard", email: "buyer@example.com" });
  await purchase.pay(checkout.id, "card", "payment-key");
  return { purchase, checkout };
}

describe("ApiPurchaseAdapter coverage gaps", () => {
  it("collapses duplicate cart lines by line id when restoring", async () => {
    const fetch = vi.fn(async () => envelope({
      id: "cart-9", subtotal_minor: 20000,
      lines: [
        { id: "l1", product_id: "v1", name: "Yoga", qty: 1, unit_price_minor: 10000, line_total: 10000 },
        { id: "l1", product_id: "v1", name: "Yoga", qty: 2, unit_price_minor: 10000, line_total: 20000 },
      ],
    }));
    const api = adapter(fetch as typeof globalThis.fetch);
    (api as unknown as { cartId: string; cartToken?: string }).cartId = "cart-9";
    (api as unknown as { cartToken?: string }).cartToken = "t";
    await api.restoreCart();
    const cart = (api as unknown as { cart: { lines: unknown[]; subtotal: unknown } }).cart;
    expect(cart.lines).toHaveLength(1);
    expect(cart.lines[0]).toMatchObject({ quantity: 2, line_total: { amount_minor: 20000 } });
  });

  it("rejects a restored cart whose totals do not add up", async () => {
    const fetch = vi.fn(async () => envelope({
      id: "cart-9", subtotal_minor: 99999,
      lines: [{ id: "l1", product_id: "v1", name: "Yoga", qty: 1, unit_price_minor: 10000, line_total: 10000 }],
    }));
    const api = adapter(fetch as typeof globalThis.fetch);
    (api as unknown as { cartId: string; cartToken?: string }).cartId = "cart-9";
    (api as unknown as { cartToken?: string }).cartToken = "t";
    await expect(api.restoreCart()).rejects.toMatchObject({ code: "server_error", message: "The service returned inconsistent cart totals" });
  });

  it("adopts a hydrated bag and serves it from getCart", async () => {
    const api = adapter(vi.fn(async () => envelope({})) as typeof globalThis.fetch);
    const cart = { id: "cart-1", token: "cart-token", lines: [{ product_id: "variant-1", slug: "siro-dao", name: "Siro dao", unit_price: { amount_minor: 125000, currency: "VND" }, quantity: 2, line_total: { amount_minor: 250000, currency: "VND" } }], subtotal: { amount_minor: 250000, currency: "VND" } };
    api.hydrate(cart);
    await expect(api.getCart("cart-1")).resolves.toEqual(cart);
    await expect(api.getCart("cart-9")).rejects.toMatchObject({ code: "conflict", message: "Cart is not available" });
    const bare = adapter(vi.fn(async () => envelope({})) as typeof globalThis.fetch);
    await expect(bare.getCart("cart-1")).rejects.toMatchObject({ code: "conflict" });
  });

  it("refuses to change currency while the bag has items", async () => {
    const fetch = vi.fn(async () => envelope({ id: "cart-1", token: "cart-token" }));
    const api = adapter(fetch as typeof globalThis.fetch);
    const cart = { id: "cart-1", token: "cart-token", lines: [{ product_id: "variant-1", slug: "siro-dao", name: "Siro dao", unit_price: { amount_minor: 125000, currency: "VND" }, quantity: 2, line_total: { amount_minor: 250000, currency: "VND" } }], subtotal: { amount_minor: 250000, currency: "VND" } };
    api.hydrate(cart);
    await expect(api.addToCart({ product_id: "variant-2", slug: "x", name: "X", unit_price: { amount_minor: 100, currency: "USD" }, quantity: 1 })).rejects.toMatchObject({ code: "conflict", message: "Currency cannot be changed while the cart has items" });
  });

  it("normalizes B2B commerce context, quote requests and approvals", async () => {
    const calls: string[] = [];
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      calls.push(path);
      if (path === "/api/storefront/context") {
        return envelope({
          organization: { id: "org-1", name: "Org", role: "buyer" },
          customer: { id: "c-1", name: "Buyer", email: "buyer@example.com" },
          store: { id: "store-1", name: "Store", currency: "VND", locale: "en" },
          vendor: { id: "v-1", name: "Vendor" },
          pricing: { customer: { price: 1000, label: "Contract" }, tiers: [{ minimum: 10, unitPrice: 900, label: "Bulk" }] },
          order_policy: { minimum_order: 50000, minimum_quantity: 2, message: "Min order" },
          credit: { reason: "No credit" },
          payout: { reason: "No payout" },
          payment: { reason: "No provider" },
          marketplace: { ownerType: "store", ownerId: "store-1", ownerName: "Store" },
        });
      }
      if (path.endsWith("/approve")) return envelope({ id: "qr-1", status: "approved", requested_at: "2026-01-01", expires_at: "2026-02-01", approver_message: "ok" });
      if (path.includes("/quotes/")) return envelope({ id: "qr-1", status: "under_review", created_at: "2026-01-01" });
      return envelope({ id: "qr-1", status: "submitted", state: "submitted", requestedAt: "2026-01-01" });
    });
    const api = adapter(fetch as typeof globalThis.fetch, { scope: { store_id: "store-1", channel_id: "web", locale: "en", currency: "VND" } });
    const context = await api.getCommerceContext();
    expect(context.organization.id).toBe("org-1");
    expect(context.pricing.tiers).toHaveLength(1);
    expect(context.orderPolicy?.minimumOrder).toEqual({ amount_minor: 50000, currency: "VND" });
    expect(context.credit).toEqual({ available: false, reason: "No credit" });
    expect(context.marketplace?.ownerType).toBe("store");

    const requested = await api.requestQuote({ cart_id: "cart-1", note: "bulk" });
    expect(requested).toMatchObject({ id: "qr-1", status: "submitted" });
    expect(calls).toContain("/api/v2/b2b/companies/store-1/quotes");
    const fetched = await api.getQuoteRequest("qr-1");
    expect(fetched).toMatchObject({ id: "qr-1", status: "under_review" });
    const approved = await api.approveQuote("qr-1");
    expect(approved).toMatchObject({ id: "qr-1", status: "approved", approverMessage: "ok" });
  });

  it("fails closed on an invalid commerce context and on B2B request errors", async () => {
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      if (new URL(String(input)).pathname === "/api/storefront/context") return envelope({ organization: {}, store: {} });
      return errorResponse(500);
    });
    const api = adapter(fetch as typeof globalThis.fetch);
    // validateCommerceContext throws a plain Error; errorFrom wraps it as
    // a generic server_error, never leaking the internal message.
    await expect(api.getCommerceContext()).rejects.toMatchObject({ code: "server_error", message: "The service is unavailable" });
    await expect(api.requestQuote({ cart_id: "cart-1" })).rejects.toMatchObject({ code: "server_error" });
    await expect(api.getQuoteRequest("qr-1")).rejects.toMatchObject({ code: "server_error" });
    await expect(api.approveQuote("qr-1")).rejects.toMatchObject({ code: "server_error" });
  });

  it("previews vouchers and gifts, and surfaces their errors", async () => {
    const calls: { url: string; init: RequestInit }[] = [];
    const fetch = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      calls.push({ url: String(input), init: init ?? {} });
      if (new URL(String(input)).pathname === "/api/promotions/preview") {
        return envelope({ eligibility: "bogus-status", discount: 5000, message: "Half off", expires_at: "2026-02-01" });
      }
      return envelope({ code: "GIFT25", usable_minor: 25000, balance_minor: 100000 });
    });
    const api = adapter(fetch as typeof globalThis.fetch);
    const voucher = await api.previewVoucher({ code: " save10 ", subtotal: { amount_minor: 250000, currency: "VND" }, lines: [{ product_id: "variant-1", slug: "s", name: "n", unit_price: { amount_minor: 125000, currency: "VND" }, quantity: 2, line_total: { amount_minor: 250000, currency: "VND" } }] });
    expect(voucher).toEqual({ code: "SAVE10", eligibility: "unknown", discount: { amount_minor: 5000, currency: "VND" }, message: "Half off", expires_at: "2026-02-01" });
    expect(JSON.parse(String(calls[0]?.init.body)).code).toBe("save10");
    const gift = await api.previewGift({ code: "gift25", subtotal: { amount_minor: 250000, currency: "VND" } });
    expect(gift).toEqual({ code: "GIFT25", usable: { amount_minor: 25000, currency: "VND" }, balance: { amount_minor: 100000, currency: "VND" } });

    const failing = adapter(vi.fn(async () => errorResponse(500)) as typeof globalThis.fetch);
    // A 500 from the API is a server_error even for mutations; only a
    // network failure (unknown outcome) becomes unknown_outcome.
    await expect(failing.previewVoucher({ code: "X", subtotal: { amount_minor: 1, currency: "VND" }, lines: [] })).rejects.toMatchObject({ code: "server_error" });
    await expect(failing.previewGift({ code: "X", subtotal: { amount_minor: 1, currency: "VND" } })).rejects.toMatchObject({ code: "server_error" });
    const offline = adapter(vi.fn(async () => { throw new TypeError("offline"); }) as typeof globalThis.fetch);
    await expect(offline.previewVoucher({ code: "X", subtotal: { amount_minor: 1, currency: "VND" }, lines: [] })).rejects.toMatchObject({ code: "unknown_outcome" });
    await expect(offline.previewGift({ code: "X", subtotal: { amount_minor: 1, currency: "VND" } })).rejects.toMatchObject({ code: "unknown_outcome" });
  });

  it("lists pickup points, dropping unnamed ones and defaulting sla", async () => {
    const fetch = vi.fn(async () => envelope([
      { code: "HN-01", name: "Hanoi Hub", address_line: "1 St", city: "Hanoi", sla_hours: 48 },
      { code: "", name: "Nameless" },
      { code: "HCM-02", name: "" },
      { code: "DN-03", name: "Da Nang" },
    ]));
    const api = adapter(fetch as typeof globalThis.fetch);
    await expect(api.getPickupPoints()).resolves.toEqual([
      { code: "HN-01", name: "Hanoi Hub", address_line: "1 St", city: "Hanoi", sla_hours: 48 },
      { code: "DN-03", name: "Da Nang", sla_hours: 24 },
    ]);
    const bad = adapter(vi.fn(async () => envelope({ not: "a list" })) as typeof globalThis.fetch);
    await expect(bad.getPickupPoints()).rejects.toMatchObject({ code: "server_error", message: "The service returned invalid pickup points" });
    const failing = adapter(vi.fn(async () => errorResponse(500)) as typeof globalThis.fetch);
    await expect(failing.getPickupPoints()).rejects.toMatchObject({ code: "server_error" });
  });

  it("surfaces quote and payment-status errors", async () => {
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      if (path === "/api/carts") return envelope({ id: "cart-1", token: "cart-token" });
      if (path === "/api/carts/cart-1/lines") return envelope({ id: "line-1", line_total: { amount_minor: 250000, currency: "VND" }, subtotal_minor: 250000 });
      return errorResponse(500);
    });
    const purchase = new PurchaseService(adapter(fetch as typeof globalThis.fetch));
    const cart = await purchase.addProduct(product);
    await expect(purchase.quote({ cart_id: cart.id, shipping_address: address, shipping_method: "standard" })).rejects.toMatchObject({ code: "server_error" });
    const api = adapter(vi.fn(async () => errorResponse(503)) as typeof globalThis.fetch);
    await expect(api.getPaymentStatus("pay-1")).rejects.toMatchObject({ code: "server_error" });
  });

  it("parses order delivery, notifications, vendor and site from placed orders", async () => {
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      if (path === "/api/carts") return envelope({ id: "cart-1", token: "cart-token" });
      if (path === "/api/carts/cart-1/lines") return envelope({ id: "line-1", line_total: { amount_minor: 250000, currency: "VND" }, subtotal_minor: 250000 });
      if (path === "/api/carts/cart-1/quote") return envelope(quoteData);
      return envelope({
        ...orderData,
        delivery: { mode: "physical", state: "ready", warehouse: "HN", scheduled_for: "2026-01-05" },
        notifications: [
          { state: "sent", event: "order_placed", attempts: 1 },
          { state: "failed", event: "invoice", last_error: "smtp down" },
        ],
        vendor: { id: "v-1", name: "Vendor" },
        site: { id: "s-1", name: "Site", locale: "en", currency: "VND" },
        payment: { id: "pay-1", status: "paid", method: "card" },
        payment_redirect_url: "https://pay.test/redirect",
        guest_access_token: "guest-token-abc",
        pickup_point_code: "HN-01",
      });
    });
    const { purchase, checkout } = await driveToPlaced(fetch);
    const order = await purchase.place({ checkout_id: checkout.id, payment_method: "card", idempotency_key: "order-key" });
    expect(order.delivery).toEqual({ mode: "physical", state: "ready", warehouse: "HN", scheduled_for: "2026-01-05" });
    expect(order.notifications).toEqual([
      { state: "sent", event: "order_placed", attempts: 1 },
      { state: "failed", event: "invoice", last_error: "smtp down" },
    ]);
    expect(order.vendor).toEqual({ id: "v-1", name: "Vendor" });
    expect(order.site).toEqual({ id: "s-1", name: "Site" });
    expect(order.payment_redirect_url).toBe("https://pay.test/redirect");
    expect(order.guest_access_token).toBe("guest-token-abc");
    expect(order.pickup_point_code).toBe("HN-01");
  });

  it("drops order notifications when any entry has an unknown state", async () => {
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      if (path === "/api/carts") return envelope({ id: "cart-1", token: "cart-token" });
      if (path === "/api/carts/cart-1/lines") return envelope({ id: "line-1", line_total: { amount_minor: 250000, currency: "VND" }, subtotal_minor: 250000 });
      if (path === "/api/carts/cart-1/quote") return envelope(quoteData);
      return envelope({ ...orderData, notifications: [{ state: "sent", event: "x" }, { state: "mystery", event: "y" }] });
    });
    const { purchase, checkout } = await driveToPlaced(fetch);
    const order = await purchase.place({ checkout_id: checkout.id, payment_method: "card", idempotency_key: "order-key" });
    expect(order.notifications).toBeUndefined();
  });

  it("reconciles a guest order by token after placing", async () => {
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      if (path === "/api/carts") return envelope({ id: "cart-1", token: "cart-token" });
      if (path === "/api/carts/cart-1/lines") return envelope({ id: "line-1", line_total: { amount_minor: 250000, currency: "VND" }, subtotal_minor: 250000 });
      if (path === "/api/carts/cart-1/quote") return envelope(quoteData);
      if (path === "/api/checkout/place") return envelope({ ...orderData, guest_access_token: "guest-token-abc" });
      return envelope({ ...orderData, state: "processing" });
    });
    const { purchase, checkout } = await driveToPlaced(fetch);
    await purchase.place({ checkout_id: checkout.id, payment_method: "card", idempotency_key: "order-key" });
    // No access token: guest path uses the order token from the placed order.
    const reconciled = await purchase.reconcile({ checkout_id: checkout.id, payment_method: "card", idempotency_key: "order-key" }, { attempts: 1 });
    expect(reconciled?.status).toBe("processing");
    expect(new URL(fetch.mock.calls.at(-1)?.[0] as string).pathname).toBe("/api/orders/order-1");
  });

  it("refuses guest reconciliation without an order id", async () => {
    const api = adapter(vi.fn(async () => envelope({})) as typeof globalThis.fetch, { getOrderToken: () => "guest-token-abc" });
    await expect(api.reconcileOrder("key-1")).rejects.toMatchObject({ code: "unauthorized", message: "The guest order link does not identify an order" });
  });

  it("maps auth and account errors through errorFrom", async () => {
    const failing = adapter(vi.fn(async () => errorResponse(401)) as typeof globalThis.fetch);
    // A 401 maps to unauthorized for every method, mutations included.
    await expect(failing.login("a@b.c", "secret")).rejects.toMatchObject({ code: "unauthorized", status: 401 });
    await expect(failing.exchangeImpersonation("tok")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.logout("tok")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.register({ name: "N", email: "a@b.c", password: "secret" })).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.requestPasswordReset("a@b.c")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.resetPassword("tok", "new")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.verifyEmail("tok")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.resendVerification("tok")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.changePassword("tok", "old", "new")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.getAccount("tok")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.getOrder("tok", "order-1")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.cancelOrder("tok", "order-1")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.getFinancialDocuments("tok", "order-1")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.getGuestOrder("SO-1", "a@b.c")).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.getGuestOrderByToken("order-1", "a".repeat(32))).rejects.toMatchObject({ code: "unauthorized" });
    await expect(failing.updateAccount("tok", { name: "N" })).rejects.toMatchObject({ code: "unauthorized" });
    // A network failure inside a mutation is an unknown outcome.
    const offline = adapter(vi.fn(async () => { throw new TypeError("offline"); }) as typeof globalThis.fetch);
    await expect(offline.register({ name: "N", email: "a@b.c", password: "secret" })).rejects.toMatchObject({ code: "unknown_outcome" });
    await expect(offline.requestPasswordReset("a@b.c")).rejects.toMatchObject({ code: "unknown_outcome" });
  });

  it("loads a single order and its financial documents with a refund timeline", async () => {
    const fetch = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      if (path.endsWith("/financial-documents")) {
        return envelope({ order_id: "order-1", currency: "VND", totals: { grand_total_minor: 28000, refunded_minor: 5000 }, invoices: [{ id: "inv-1", number: "INV-1" }, { id: "", number: "" }], receipts: [{ id: "rc-1", number: "RC-1" }], credit_memos: [], refund_timeline: [{ at: "2026-01-02", amount_minor: 5000 }], available: true });
      }
      return envelope({ ...orderData, state: "shipped" });
    });
    const api = adapter(fetch as typeof globalThis.fetch);
    const order = await api.getOrder("tok", "order-1");
    expect(order.status).toBe("shipped");
    const docs = await api.getFinancialDocuments("tok", "order-1");
    expect(docs.totals).toEqual({ grand_total_minor: 28000, refunded_minor: 5000 });
    expect(docs.invoices).toEqual([{ id: "inv-1", number: "INV-1" }]);
    expect(docs.receipts).toEqual([{ id: "rc-1", number: "RC-1" }]);
    expect(docs.refund_timeline).toEqual([{ at: "2026-01-02", amount_minor: 5000 }]);
    expect(docs.available).toBe(true);
  });

  it("validates guest order recovery inputs before any request", async () => {
    const fetch = vi.fn(async () => envelope(orderData));
    const api = adapter(fetch as typeof globalThis.fetch);
    await expect(api.getGuestOrder("SO-1")).rejects.toMatchObject({ code: "validation", message: "Email is required for guest order recovery" });
    await expect(api.getGuestOrder("SO-1", "   ")).rejects.toMatchObject({ code: "validation" });
    const found = await api.getGuestOrder("SO-1", "buyer@example.com");
    expect(found.number).toBe("SO-1");
    expect(fetch).toHaveBeenCalledTimes(1);

    await expect(api.getGuestOrderByToken("bad id!", "a".repeat(32))).rejects.toMatchObject({ code: "validation", message: "The guest order link is invalid" });
    await expect(api.getGuestOrderByToken("order-1", "short")).rejects.toMatchObject({ code: "validation" });
    expect(fetch).toHaveBeenCalledTimes(1);
    const byToken = await api.getGuestOrderByToken("order-1", "a".repeat(32));
    expect(byToken.number).toBe("SO-1");
  });

  it("throws a PurchaseError for a non-PurchaseError, non-API failure", async () => {
    // A plain network failure inside a non-mutation call becomes server_error.
    const api = adapter(vi.fn(async () => { throw new TypeError("offline"); }) as typeof globalThis.fetch);
    await expect(api.getAccount("tok")).rejects.toMatchObject({ code: "server_error" });
    // login is not a mutation in errorFrom's sense, so it is server_error too…
    await expect(api.login("a@b.c", "secret")).rejects.toMatchObject({ code: "server_error" });
    // …while a real mutation (register) becomes unknown_outcome.
    await expect(api.register({ name: "N", email: "a@b.c", password: "secret" })).rejects.toMatchObject({ code: "unknown_outcome" });
  });

  it("passes a PurchaseError through errorFrom unchanged", async () => {
    const api = adapter(vi.fn(async () => { throw new PurchaseError("validation", "bad input", { status: 422 }); }) as typeof globalThis.fetch);
    await expect(api.getAccount("tok")).rejects.toMatchObject({ code: "validation", message: "bad input" });
  });
});
