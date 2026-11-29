import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { PreorderCartNotice } from "@/plugins/preorder-sales/PreorderCartNotice";
import { PreorderMyAccount } from "@/plugins/preorder-sales/PreorderMyAccount";
import { PreorderOrderStatus } from "@/plugins/preorder-sales/PreorderOrderStatus";
import { PreorderPdpBlock } from "@/plugins/preorder-sales/PreorderPdpBlock";
import { setCustomerAccessToken } from "@/services/customer";

const API_BASE = "http://localhost:8092";

const WINDOW_PURCHASABLE = {
  id: "win-1",
  variant_id: "var-1",
  variant_sku: "SKU-VAR-1",
  expected_date: "2027-03-01",
  expected_note: null,
  max_qty: null,
  sold_qty: 0,
  remaining_cap: null,
  status: "open",
  version: 1,
  available_qty: 0,
  purchasable: true,
  reason: "",
};

const PRODUCT = { name: "Test Lamp", price_minor: 20000, currency: "VND", status: "active" };

function windowsPayload(windows: unknown[], overrides: Record<string, unknown> = {}) {
  return {
    success: true,
    data: { product_id: "prod-1", is_preorder: true, allow_backorder: false, windows, ...overrides },
  };
}

function queueRow(overrides: Record<string, unknown> = {}) {
  return {
    id: "q-1",
    buyer: "buyer@example.com",
    product: "Test Lamp",
    variant_id: "var-1",
    qty: "1",
    order_number: "SC-100001",
    order_id: "ord-1",
    expected_date_current: "2027-03-01",
    expected_date_at_order: "2027-03-01",
    state: "queued",
    queue_position: "1",
    allocated_at: "",
    fulfilled_at: "",
    cancelled_at: "",
    ...overrides,
  };
}

interface FetchPlan {
  windows?: Record<string, unknown> | null;
  product?: Record<string, unknown> | null;
  windowsFail?: boolean;
  addStatus?: number;
  addBody?: Record<string, unknown> | null;
  cart?: Record<string, unknown> | null;
  myPreorders?: Record<string, unknown> | null;
  orderStatus?: Record<string, unknown> | null;
  orderStatusStatus?: number;
}

interface CapturedRequest {
  url: string;
  method: string;
  headers: Record<string, string>;
  body: string;
}

function mockFetch(plan: FetchPlan) {
  const captured: CapturedRequest[] = [];
  const fetchMock = vi.fn(async (url: string, init?: RequestInit) => {
    const method = (init?.method ?? "GET").toUpperCase();
    const headers = (init?.headers ?? {}) as Record<string, string>;
    captured.push({ url, method, headers, body: typeof init?.body === "string" ? init.body : "" });
    if (url.includes("/api/ext/siro/preorder-sales/windows")) {
      if (plan.windowsFail) throw new Error("network down");
      return { ok: true, json: async () => plan.windows ?? windowsPayload([WINDOW_PURCHASABLE]) };
    }
    if (url.includes("/api/products/")) {
      return { ok: true, json: async () => ({ success: true, data: plan.product ?? PRODUCT }) };
    }
    if (url.includes("/api/ext/siro/preorder-sales/cart") && method === "POST") {
      const status = plan.addStatus ?? 201;
      return {
        ok: status >= 200 && status < 300,
        status,
        json: async () =>
          plan.addBody ?? {
            success: status < 300,
            data: { cart_id: "cart-99999999", access_token: "tok-new", variant_id: "var-1", qty: 1, expected_date: "2027-03-01" },
            message: status < 300 ? "Pre-order added to cart" : "Pre-orders have reached the maximum quantity.",
          },
      };
    }
    if (url.includes("/api/ext/siro/preorder-sales/cart/")) {
      return { ok: true, json: async () => plan.cart ?? { success: true, data: { cart_id: "cart-12345678", has_preorder: false, ship_when_whole: false, lines: [] } } };
    }
    if (url.includes("/api/ext/siro/preorder-sales/my-preorders")) {
      return { ok: true, json: async () => plan.myPreorders ?? { success: true, data: { preorders: [] } } };
    }
    if (url.includes("/api/ext/siro/preorder-sales/order-status")) {
      const status = plan.orderStatusStatus ?? 200;
      return {
        ok: status >= 200 && status < 300,
        status,
        json: async () => plan.orderStatus ?? { success: status < 300, data: { order_id: "ord-1", order_number: "SC-100001", preorders: [] } },
      };
    }
    return { ok: false, status: 404, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return { fetchMock, captured };
}

function setCartCookies() {
  document.cookie = "siro_cart_id=cart-12345678; path=/";
  document.cookie = "siro_cart_token=tok-cart-1; path=/";
}

function clearCartCookies() {
  document.cookie = "siro_cart_id=; path=/; max-age=0";
  document.cookie = "siro_cart_token=; path=/; max-age=0";
}

describe("preorder-sales PDP block", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    clearCartCookies();
    window.history.pushState({}, "", "/");
  });

  it("shows a fixed-height skeleton while loading, then a purchasable CTA naming the product", async () => {
    mockFetch({});
    render(<PreorderPdpBlock locale="en" data={{ productId: "prod-1", productSlug: "test-lamp", category: "lighting" }} />);
    const skeleton = screen.getByTestId("preorder-pdp-skeleton");
    expect(skeleton).toBeInTheDocument();
    expect(skeleton).toHaveAttribute("aria-busy", "true");
    expect(skeleton.style.minHeight).toBe("96px");
    await waitFor(() => expect(screen.getByTestId("preorder-pdp")).toBeInTheDocument());
    const button = screen.getByRole("button", { name: /Pre-order Test Lamp \(SKU-VAR-1\) — expected 2027-03-01/ });
    expect(button).toBeInTheDocument();
    expect(button).not.toHaveAttribute("aria-disabled", "true");
    expect(screen.getByText("Expected 2027-03-01")).toBeInTheDocument();
  });

  it("posts the add with an Idempotency-Key, reuses the cart cookies, then goes to the cart", async () => {
    const { captured } = mockFetch({});
    setCartCookies();
    const assignMock = vi.fn();
    const originalLocation = window.location;
    Object.defineProperty(window, "location", { value: { assign: assignMock }, writable: true, configurable: true });
    try {
      render(<PreorderPdpBlock locale="en" data={{ productId: "prod-1", productSlug: "test-lamp", category: "lighting" }} />);
      const button = await screen.findByRole("button", { name: /Pre-order Test Lamp/ });
      fireEvent.click(button);
      await waitFor(() => expect(assignMock).toHaveBeenCalledWith("/cart"));
      const post = captured.find((entry) => entry.method === "POST");
      expect(post).toBeDefined();
      expect(post?.headers["Idempotency-Key"]).toMatch(/./);
      expect(JSON.parse(post?.body ?? "{}")).toMatchObject({ variant_id: "var-1", qty: 1, cart_id: "cart-12345678", cart_token: "tok-cart-1" });
      expect(document.cookie).toContain("siro_cart_id=cart-99999999");
      expect(document.cookie).toContain("siro_cart_token=tok-new");
    } finally {
      Object.defineProperty(window, "location", { value: originalLocation, writable: true, configurable: true });
    }
  });

  it("shows the reason and an aria-disabled button when the window is not purchasable", async () => {
    mockFetch({
      windows: windowsPayload([{ ...WINDOW_PURCHASABLE, purchasable: false, reason: "Pre-orders have reached the maximum quantity." }]),
    });
    render(<PreorderPdpBlock locale="en" data={{ productId: "prod-1", productSlug: "test-lamp", category: "lighting" }} />);
    const button = await screen.findByRole("button", { name: /Pre-order Test Lamp/ });
    expect(button).toHaveAttribute("aria-disabled", "true");
    expect(screen.getByText("Pre-orders have reached the maximum quantity.")).toBeInTheDocument();
    fireEvent.click(button);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
  });

  it("renders nothing for a backorder product, a product with no window, or a failed fetch", async () => {
    const renderPdp = (plan: FetchPlan, productId: string) => {
      mockFetch(plan);
      return render(<PreorderPdpBlock locale="en" data={{ productId, productSlug: "test-lamp" }} />);
    };

    const backorder = renderPdp({ windows: windowsPayload([WINDOW_PURCHASABLE], { allow_backorder: true }) }, "prod-backorder");
    await waitFor(() => expect(screen.queryByTestId("preorder-pdp-skeleton")).not.toBeInTheDocument());
    expect(screen.queryByTestId("preorder-pdp")).not.toBeInTheDocument();
    backorder.unmount();

    const noWindow = renderPdp({ windows: windowsPayload([]) }, "prod-nowindow");
    await waitFor(() => expect(screen.queryByTestId("preorder-pdp-skeleton")).not.toBeInTheDocument());
    expect(screen.queryByTestId("preorder-pdp")).not.toBeInTheDocument();
    noWindow.unmount();

    const failed = renderPdp({ windowsFail: true }, "prod-fail");
    await waitFor(() => expect(screen.queryByTestId("preorder-pdp-skeleton")).not.toBeInTheDocument());
    expect(screen.queryByTestId("preorder-pdp")).not.toBeInTheDocument();
    failed.unmount();
  });

  it("shows an inline error when the add is rejected and does not navigate", async () => {
    mockFetch({ addStatus: 422 });
    const assignMock = vi.fn();
    const originalLocation = window.location;
    Object.defineProperty(window, "location", { value: { assign: assignMock }, writable: true, configurable: true });
    try {
      render(<PreorderPdpBlock locale="en" data={{ productId: "prod-1", productSlug: "test-lamp", category: "lighting" }} />);
      const button = await screen.findByRole("button", { name: /Pre-order Test Lamp/ });
      fireEvent.click(button);
      await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("Pre-orders have reached the maximum quantity."));
      expect(assignMock).not.toHaveBeenCalled();
    } finally {
      Object.defineProperty(window, "location", { value: originalLocation, writable: true, configurable: true });
    }
  });
});

describe("preorder-sales cart notice", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    clearCartCookies();
  });

  it("shows the Pre-order badge, expected date and ship-when-whole line for mixed carts", async () => {
    setCartCookies();
    mockFetch({
      cart: {
        success: true,
        data: {
          cart_id: "cart-12345678",
          has_preorder: true,
          ship_when_whole: true,
          lines: [{ cart_line_id: "line-1", variant_id: "var-1", name: "Test Lamp", sku: "SKU-VAR-1", qty: 2, unit_price_minor: 20000, expected_date: "2027-03-01", expected_note: null }],
        },
      },
    });
    render(<PreorderCartNotice locale="en" />);
    await waitFor(() => expect(screen.getByTestId("preorder-cart")).toBeInTheDocument());
    expect(screen.getByText("Pre-order")).toBeInTheDocument();
    expect(screen.getByText(/Test Lamp × 2/)).toBeInTheDocument();
    expect(screen.getByText("Expected 2027-03-01")).toBeInTheDocument();
    expect(screen.getByText(/ships when all items are ready/)).toBeInTheDocument();
  });

  it("renders nothing without a cart session or without preorder lines", async () => {
    mockFetch({});
    const noSession = render(<PreorderCartNotice locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("preorder-cart")).not.toBeInTheDocument();
    noSession.unmount();

    setCartCookies();
    render(<PreorderCartNotice locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("preorder-cart")).not.toBeInTheDocument();
  });
});

describe("preorder-sales my-account list", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    setCustomerAccessToken("cust-token-1");
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    setCustomerAccessToken(undefined);
  });

  it("lists the customer's preorders with live date, state and queue position", async () => {
    const { captured } = mockFetch({
      myPreorders: { success: true, data: { preorders: [queueRow(), queueRow({ id: "q-2", product: "Second Lamp", order_number: "SC-100002", expected_date_current: null, state: "allocated", queue_position: "2" })] } },
    });
    render(<PreorderMyAccount locale="en" />);
    await waitFor(() => expect(screen.getByTestId("preorder-my-account")).toBeInTheDocument());
    expect(screen.getByText(/Test Lamp — order SC-100001/)).toBeInTheDocument();
    expect(screen.getByText(/queued · Expected 2027-03-01 · Queue position 1/)).toBeInTheDocument();
    expect(screen.getByText(/Second Lamp — order SC-100002/)).toBeInTheDocument();
    expect(screen.getByText(/allocated · Expected to be confirmed · Queue position 2/)).toBeInTheDocument();
    const call = captured.find((entry) => entry.url.includes("/my-preorders"));
    expect(call?.headers.Authorization).toBe("Bearer cust-token-1");
  });

  it("shows an empty state when the customer has no preorders, and nothing when signed out", async () => {
    mockFetch({ myPreorders: { success: true, data: { preorders: [] } } });
    const signedIn = render(<PreorderMyAccount locale="en" />);
    await waitFor(() => expect(screen.getByText("You have no pre-orders.")).toBeInTheDocument());
    signedIn.unmount();

    setCustomerAccessToken(undefined);
    const { fetchMock } = mockFetch({});
    render(<PreorderMyAccount locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("preorder-my-account")).not.toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
  });
});

describe("preorder-sales B-03 session-restore retry", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    setCustomerAccessToken(undefined);
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    setCustomerAccessToken(undefined);
    window.localStorage.removeItem("siro_storefront_refresh_token");
    window.history.pushState({}, "", "/");
  });

  it("my-account: mounts with no token, then fetches and renders after the session is restored", async () => {
    const { captured, fetchMock } = mockFetch({
      myPreorders: { success: true, data: { preorders: [queueRow()] } },
    });
    render(<PreorderMyAccount locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    // B-03 base behaviour: the mount-time read sees no token and the panel
    // never appears.
    expect(screen.queryByTestId("preorder-my-account")).not.toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    // Async session restore / in-page sign-in: token lands in memory and
    // the session event fires (persistSession).
    setCustomerAccessToken("cust-token-1");
    window.dispatchEvent(new Event("siro:session-updated"));
    await waitFor(() => expect(screen.getByTestId("preorder-my-account")).toBeInTheDocument());
    expect(screen.getByText(/Test Lamp — order SC-100001/)).toBeInTheDocument();
    const call = captured.find((entry) => entry.url.includes("/my-preorders"));
    expect(call?.headers.Authorization).toBe("Bearer cust-token-1");
  });

  it("my-account: fallback re-check fetches after a stored session restores late", async () => {
    window.localStorage.setItem("siro_storefront_refresh_token", "refresh-1");
    const { fetchMock } = mockFetch({
      myPreorders: { success: true, data: { preorders: [queueRow()] } },
    });
    render(<PreorderMyAccount locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(fetchMock).not.toHaveBeenCalled();
    // The restore completes after mount but before the 2.5 s fallback.
    setCustomerAccessToken("cust-token-1");
    await waitFor(() => expect(screen.getByTestId("preorder-my-account")).toBeInTheDocument(), { timeout: 5000 });
    expect(screen.getByText(/Test Lamp — order SC-100001/)).toBeInTheDocument();
  });

  it("order-status: mounts with no customer token, then fetches after the session event", async () => {
    window.history.pushState({}, "", "/order-result?order=ord-1");
    const { captured, fetchMock } = mockFetch({
      orderStatus: { success: true, data: { order_id: "ord-1", order_number: "SC-100001", preorders: [queueRow()] } },
    });
    render(<PreorderOrderStatus locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("preorder-order-status")).not.toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    setCustomerAccessToken("cust-token-1");
    window.dispatchEvent(new Event("siro:session-updated"));
    await waitFor(() => expect(screen.getByTestId("preorder-order-status")).toBeInTheDocument());
    expect(screen.getByText(/Test Lamp — order SC-100001/)).toBeInTheDocument();
    const call = captured.find((entry) => entry.url.includes("/order-status"));
    expect(call?.headers.Authorization).toBe("Bearer cust-token-1");
  });
});

describe("preorder-sales order-status panel", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    setCustomerAccessToken(undefined);
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    setCustomerAccessToken(undefined);
    window.history.pushState({}, "", "/");
  });

  it("loads the order's preorders from the guest token in the URL", async () => {
    window.history.pushState({}, "", "/order-result?order=ord-1&guest_token=guest-tok-1");
    const { captured } = mockFetch({
      orderStatus: { success: true, data: { order_id: "ord-1", order_number: "SC-100001", preorders: [queueRow()] } },
    });
    render(<PreorderOrderStatus locale="en" />);
    await waitFor(() => expect(screen.getByTestId("preorder-order-status")).toBeInTheDocument());
    expect(screen.getByText(/Test Lamp — order SC-100001/)).toBeInTheDocument();
    const call = captured.find((entry) => entry.url.includes("/order-status"));
    expect(call?.url).toContain("order_id=ord-1");
    expect(call?.url).toContain("guest_token=guest-tok-1");
    expect(call?.headers.Authorization).toBeUndefined();
  });

  it("uses the customer token when the URL has no guest token", async () => {
    window.history.pushState({}, "", "/order-result?order=ord-1");
    setCustomerAccessToken("cust-token-1");
    const { captured } = mockFetch({
      orderStatus: { success: true, data: { order_id: "ord-1", order_number: "SC-100001", preorders: [queueRow()] } },
    });
    render(<PreorderOrderStatus locale="en" />);
    await waitFor(() => expect(screen.getByTestId("preorder-order-status")).toBeInTheDocument());
    const call = captured.find((entry) => entry.url.includes("/order-status"));
    expect(call?.url).not.toContain("guest_token");
    expect(call?.headers.Authorization).toBe("Bearer cust-token-1");
  });

  it("renders nothing without an order id or without any credential", async () => {
    const { fetchMock } = mockFetch({});
    render(<PreorderOrderStatus locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("preorder-order-status")).not.toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    window.history.pushState({}, "", "/order-result?order=ord-1");
    render(<PreorderOrderStatus locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("preorder-order-status")).not.toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
