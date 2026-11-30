import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { GiftCardCartNotice } from "@/plugins/gift-cards/GiftCardCartNotice";
import { GiftCardCheckoutNotice } from "@/plugins/gift-cards/GiftCardCheckoutNotice";
import { GiftCardMyAccount } from "@/plugins/gift-cards/GiftCardMyAccount";
import { GiftCardOrderStatus } from "@/plugins/gift-cards/GiftCardOrderStatus";
import { GiftCardPdpBlock } from "@/plugins/gift-cards/GiftCardPdpBlock";
import {
  clearGiftCardScheduleDate,
  getGiftCardScheduleDate,
  readBalance,
  readCartGiftCards,
  readMyGiftCards,
  readOrderGiftCards,
  readProductStatus,
  setGiftCardScheduleDate,
} from "@/plugins/gift-cards/api";
import { GiftCardProMyAccount } from "@/plugins/gift-cards-pro/GiftCardProMyAccount";
import { GiftCardSchedulePicker } from "@/plugins/gift-cards-pro/GiftCardSchedulePicker";
import { readPrintable, readProStatus, readScheduled } from "@/plugins/gift-cards-pro/api";
// B1: false in trees without the Pro storefront module (Community
// mirror), where the Pro assertions below cannot run by design.
import { GIFT_CARDS_PRO_AVAILABLE } from "@/plugins/gift-cards-pro/register";
import { setCustomerAccessToken } from "@/services/customer";

const API_BASE = "http://localhost:8092";

const STATUS_GIFT = {
  success: true,
  data: {
    product_id: "prod-gift",
    is_gift_card: true,
    reason: "",
    min_amount_minor: 50000,
    max_amount_minor: 5000000,
    denominations: [
      { variant_id: "var-100k", sku: "GC-100K", price_minor: 100000, purchasable: true },
      { variant_id: "var-500k", sku: "GC-500K", price_minor: 500000, purchasable: true },
      { variant_id: "var-10k", sku: "GC-10K", price_minor: 10000, purchasable: false },
    ],
  },
};

const STATUS_NOT_GIFT = {
  success: true,
  data: {
    product_id: "prod-lamp",
    is_gift_card: false,
    reason: "This product is not sold as a gift card.",
    min_amount_minor: 50000,
    max_amount_minor: 5000000,
    denominations: [],
  },
};

function cartPayload(lines: unknown[]) {
  return { success: true, data: { cart_id: "cart-12345678", has_gift_cards: lines.length > 0, lines } };
}

const CART_LINE = {
  cart_line_id: "line-1",
  variant_id: "var-100k",
  name: "Gift card",
  qty: 1,
  unit_price_minor: 100000,
  recipient_name: "Friend",
  recipient_email: "friend@example.com",
  message: "Happy birthday!",
  deliver_at: null,
};

function myCard(overrides: Record<string, unknown> = {}) {
  return {
    id: "gift-1",
    order_id: "ord-1",
    order_number: "SC-100001",
    amount_minor: 100000,
    currency: "VND",
    code_masked: "GC-••••-••1234",
    status: "issued",
    expires_at: "2027-11-29",
    issued_at: "2026-11-29",
    deliver_at: null,
    delivery_status: "sent",
    delivery_sent_at: "2026-11-29",
    last_error: null,
    recipient_name: "Friend",
    recipient_email: "friend@example.com",
    message: "Happy birthday!",
    recipient_email_masked: "fr••••@example.com",
    ...overrides,
  };
}

interface FetchPlan {
  status?: Record<string, unknown> | null;
  proStatus?: Record<string, unknown> | null;
  intentStatus?: number;
  intentBody?: Record<string, unknown> | null;
  cartAddOk?: boolean;
  cart?: Record<string, unknown> | null;
  myCards?: Record<string, unknown> | null;
  balance?: Record<string, unknown> | null;
  orderStatus?: Record<string, unknown> | null;
  orderStatusStatus?: number;
  myScheduled?: Record<string, unknown> | null;
  myPrintable?: Record<string, unknown> | null;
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
    if (url.includes("/api/ext/siro/gift-cards/product-status")) {
      return { ok: true, status: 200, json: async () => plan.status ?? STATUS_GIFT };
    }
    if (url.includes("/api/ext/siro/gift-cards-pro/status")) {
      return {
        ok: true,
        status: 200,
        json: async () => plan.proStatus ?? { success: true, data: { enabled: true, max_schedule_days_ahead: 365 } },
      };
    }
    if (url.includes("/api/ext/siro/gift-cards/intents") && method === "POST") {
      const status = plan.intentStatus ?? 201;
      return {
        ok: status >= 200 && status < 300,
        status,
        json: async () =>
          plan.intentBody ?? {
            success: status < 300,
            data: { cart_id: "cart-99999999", access_token: "tok-new", variant_id: "var-100k", recipient_email: "friend@example.com", deliver_at: null },
            message: status < 300 ? "Gift card intent saved" : "Too many requests.",
          },
      };
    }
    if (url.includes("/api/ext/siro/gift-cards/intents") && method === "PUT") {
      return { ok: true, status: 200, json: async () => ({ success: true, data: { ok: true } }) };
    }
    if (url.includes("/api/carts/") && url.includes("/lines") && method === "POST") {
      const ok = plan.cartAddOk !== false;
      return { ok, status: ok ? 201 : 422, json: async () => ({ success: ok, data: ok ? { id: "line-1" } : null }) };
    }
    if (url.includes("/api/ext/siro/gift-cards/cart/")) {
      return { ok: true, status: 200, json: async () => plan.cart ?? cartPayload([]) };
    }
    if (url.includes("/api/ext/siro/gift-cards/my-gift-cards/") && url.includes("/balance")) {
      return {
        ok: true,
        status: 200,
        json: async () =>
          plan.balance ?? {
            success: true,
            data: { code_masked: "GC-••••-••1234", amount_minor: 100000, balance_minor: 60000, currency: "VND", state: "active", expires_at: "2027-11-29" },
          },
      };
    }
    if (url.includes("/api/ext/siro/gift-cards/my-gift-cards")) {
      return { ok: true, status: 200, json: async () => plan.myCards ?? { success: true, data: { cards: [] } } };
    }
    if (url.includes("/api/ext/siro/gift-cards/order-status")) {
      const status = plan.orderStatusStatus ?? 200;
      return {
        ok: status >= 200 && status < 300,
        status,
        json: async () =>
          plan.orderStatus ?? { success: status < 300, data: { order_id: "ord-1", order_number: "SC-100001", cards: [] } },
      };
    }
    if (url.includes("/api/ext/siro/gift-cards-pro/my-scheduled")) {
      return { ok: true, status: 200, json: async () => plan.myScheduled ?? { success: true, data: { scheduled: [] } } };
    }
    if (url.includes("/api/ext/siro/gift-cards-pro/my-printable")) {
      return { ok: true, status: 200, json: async () => plan.myPrintable ?? { success: true, data: { cards: [] } } };
    }
    return { ok: false, status: 404, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return { fetchMock, captured };
}

function setCartCookies() {
  document.cookie = "siro_cart_id=cart-12345678; path=/";
  document.cookie = "siro_cart_token=<redacted>";
}

function clearCartCookies() {
  document.cookie = "siro_cart_id=; path=/; max-age=0";
  document.cookie = "siro_cart_token=<redacted>";
}

describe("gift-cards api readers", () => {
  it("reads the product status, cart lines, my cards, order status and balance", () => {
    const status = readProductStatus(STATUS_GIFT);
    expect(status?.is_gift_card).toBe(true);
    expect(status?.denominations).toHaveLength(3);
    expect(status?.denominations[2]?.purchasable).toBe(false);
    expect(readProductStatus({ success: false })).toBeNull();

    const cart = readCartGiftCards(cartPayload([CART_LINE]));
    expect(cart?.has_gift_cards).toBe(true);
    expect(cart?.lines[0]?.recipient_email).toBe("friend@example.com");

    const cards = readMyGiftCards({ success: true, data: { cards: [myCard()] } });
    expect(cards).toHaveLength(1);
    expect(cards[0]?.code_masked).toBe("GC-••••-••1234");
    expect(cards[0]?.recipient_email_masked).toBe("fr••••@example.com");

    const order = readOrderGiftCards({ success: true, data: { order_id: "ord-1", order_number: "SC-100001", cards: [myCard()] } });
    expect(order?.cards).toHaveLength(1);

    const balance = readBalance({
      success: true,
      data: { code_masked: "GC-••••-••1234", amount_minor: 100000, balance_minor: 60000, currency: "VND", state: "active", expires_at: "2027-11-29" },
    });
    expect(balance?.balance_minor).toBe(60000);

    // B1: the Pro readers report "nothing here" in trees without the Pro
    // storefront module (Community mirror); assert their parsing only
    // where the module is present. The Free assertions above run in
    // every tree.
    if (GIFT_CARDS_PRO_AVAILABLE) {
      expect(readProStatus({ success: true, data: { enabled: true, max_schedule_days_ahead: 90 } })?.max_schedule_days_ahead).toBe(90);
      expect(
        readScheduled({
          success: true,
          data: { scheduled: [{ gift_order_id: "gift-1", deliver_at: "2026-12-05", status: "scheduled", recipient_name: "Friend", recipient_email: "friend@example.com", amount_minor: 100000, currency: "VND", purchase_status: "issued", print_url: "/gift-card/gift-1?token=abc" }] },
        }),
      ).toHaveLength(1);
      expect(
        readPrintable({
          success: true,
          data: { gift_order_id: "gift-1", code: "GC-AAAA-BBBBBB", amount_minor: 100000, currency: "VND", balance_minor: 100000, recipient_name: "Friend", sender_name: null, message: "Hi", expires_at: null, design: null },
        })?.code,
      ).toBe("GC-AAAA-BBBBBB");
      expect(readPrintable({ success: false })).toBeNull();
    }
  });

  it("keeps the scheduled delivery date in the shared store until submit clears it", () => {
    clearGiftCardScheduleDate();
    expect(getGiftCardScheduleDate()).toBeNull();
    setGiftCardScheduleDate("2026-12-05");
    expect(getGiftCardScheduleDate()).toBe("2026-12-05");
    clearGiftCardScheduleDate();
    expect(getGiftCardScheduleDate()).toBeNull();
  });
});

describe("gift-cards PDP block", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    clearGiftCardScheduleDate();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    clearCartCookies();
    clearGiftCardScheduleDate();
    window.history.pushState({}, "", "/");
  });

  it("shows a skeleton while loading, then the denomination select and recipient form", async () => {
    mockFetch({});
    render(<GiftCardPdpBlock locale="en" data={{ productId: "prod-gift", productSlug: "gift-card", category: "gifts" }} />);
    const skeleton = screen.getByTestId("gift-cards-pdp-skeleton");
    expect(skeleton).toBeInTheDocument();
    expect(skeleton).toHaveAttribute("aria-busy", "true");
    expect(skeleton.style.minHeight).toBe("96px");
    await waitFor(() => expect(screen.getByTestId("gift-cards-pdp")).toBeInTheDocument());
    expect(screen.getByLabelText("Gift card amount")).toBeInTheDocument();
    expect(screen.getByLabelText("Recipient’s email")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Add gift card to bag" })).toBeInTheDocument();
  });

  it("renders nothing for a non-gift-card product or a failed fetch", async () => {
    mockFetch({ status: STATUS_NOT_GIFT });
    const { unmount } = render(<GiftCardPdpBlock locale="en" data={{ productId: "prod-lamp", productSlug: "lamp" }} />);
    await waitFor(() => expect(screen.queryByTestId("gift-cards-pdp-skeleton")).not.toBeInTheDocument());
    expect(screen.queryByTestId("gift-cards-pdp")).not.toBeInTheDocument();
    unmount();
  });

  it("posts the intent with an Idempotency-Key, adds the cart line, and stores the cart cookies", async () => {
    const { captured } = mockFetch({});
    setCartCookies();
    render(<GiftCardPdpBlock locale="en" data={{ productId: "prod-gift", productSlug: "gift-card" }} />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-pdp")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Recipient’s email"), { target: { value: "friend@example.com" } });
    fireEvent.change(screen.getByLabelText("Message (optional)"), { target: { value: "Happy birthday!" } });
    fireEvent.click(screen.getByRole("button", { name: "Add gift card to bag" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Gift card added to your bag"));
    const intent = captured.find((entry) => entry.url.includes("/intents") && entry.method === "POST");
    expect(intent).toBeDefined();
    expect(intent?.headers["Idempotency-Key"]).toMatch(/./);
    expect(JSON.parse(intent?.body ?? "{}")).toMatchObject({
      variant_id: "var-100k",
      recipient_email: "friend@example.com",
      cart_id: "cart-12345678",
    });
    const line = captured.find((entry) => entry.url.includes("/api/carts/") && entry.method === "POST");
    expect(line).toBeDefined();
    expect(JSON.parse(line?.body ?? "{}")).toMatchObject({ variant_id: "var-100k", qty: 1 });
    expect(document.cookie).toContain("siro_cart_id=cart-99999999");
    expect(document.cookie).toContain("siro_cart_token=tok-new");
  });

  it("includes the Pro schedule date in the intent when the picker set one", async () => {
    const { captured } = mockFetch({});
    setGiftCardScheduleDate("2026-12-05");
    render(<GiftCardPdpBlock locale="en" data={{ productId: "prod-gift", productSlug: "gift-card" }} />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-pdp")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Recipient’s email"), { target: { value: "friend@example.com" } });
    fireEvent.click(screen.getByRole("button", { name: "Add gift card to bag" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Gift card added to your bag"));
    const intent = captured.find((entry) => entry.url.includes("/intents") && entry.method === "POST");
    expect(JSON.parse(intent?.body ?? "{}")).toMatchObject({ deliver_at: "2026-12-05" });
    expect(getGiftCardScheduleDate()).toBeNull();
  });

  it("shows a generic message on 429 and never surfaces the velocity rule", async () => {
    mockFetch({ intentStatus: 429 });
    render(<GiftCardPdpBlock locale="en" data={{ productId: "prod-gift", productSlug: "gift-card" }} />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-pdp")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Recipient’s email"), { target: { value: "friend@example.com" } });
    fireEvent.click(screen.getByRole("button", { name: "Add gift card to bag" }));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("Too many attempts"));
  });

  it("requires a recipient email before submitting", async () => {
    const { captured } = mockFetch({});
    render(<GiftCardPdpBlock locale="en" data={{ productId: "prod-gift", productSlug: "gift-card" }} />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-pdp")).toBeInTheDocument());
    fireEvent.click(screen.getByRole("button", { name: "Add gift card to bag" }));
    await waitFor(() => expect(screen.getByRole("alert")).toHaveTextContent("recipient's email"));
    expect(captured.find((entry) => entry.url.includes("/intents"))).toBeUndefined();
  });
});

describe("gift-cards cart and checkout notices", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    clearCartCookies();
  });

  it("shows the gift line with recipient and delivery date, and edits the recipient", async () => {
    const { captured } = mockFetch({ cart: cartPayload([CART_LINE]) });
    setCartCookies();
    render(<GiftCardCartNotice locale="en" />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-cart")).toBeInTheDocument());
    expect(screen.getByText(/Gift card for Friend/)).toBeInTheDocument();
    expect(screen.getByText(/right after payment/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Edit recipient" }));
    fireEvent.change(screen.getByLabelText("Recipient’s email"), { target: { value: "other@example.com" } });
    fireEvent.click(screen.getByRole("button", { name: "Save recipient" }));
    await waitFor(() =>
      expect(captured.find((entry) => entry.url.includes("/intents") && entry.method === "PUT")).toBeDefined(),
    );
    expect(screen.getByText(/Gift card for Friend/)).toBeInTheDocument();
  });

  it("renders nothing when the cart holds no gift-card lines", async () => {
    mockFetch({ cart: cartPayload([]) });
    setCartCookies();
    render(<GiftCardCartNotice locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("gift-cards-cart")).not.toBeInTheDocument();
  });

  it("checkout notice is a read-only summary with no edit control", async () => {
    mockFetch({ cart: cartPayload([CART_LINE]) });
    setCartCookies();
    render(<GiftCardCheckoutNotice locale="en" />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-checkout")).toBeInTheDocument());
    expect(screen.getByText(/will be emailed to friend@example.com/)).toBeInTheDocument();
    expect(screen.queryByRole("button")).not.toBeInTheDocument();
  });
});

describe("gift-cards my-account and order-status", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    setCustomerAccessToken("cust-token");
    window.history.pushState({}, "", "/order-result?order=ord-1&guest_token=<redacted>");
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    setCustomerAccessToken("");
    window.history.pushState({}, "", "/");
  });

  it("lists masked cards, never the full code, and expands the live balance", async () => {
    mockFetch({ myCards: { success: true, data: { cards: [myCard()] } } });
    render(<GiftCardMyAccount locale="en" />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-my-account")).toBeInTheDocument());
    expect(screen.getByText(/GC-••••-••1234/)).toBeInTheDocument();
    expect(document.body.textContent).not.toContain("GC-AAAA-BBBBBB");
    fireEvent.click(screen.getByRole("button", { name: "Show balance" }));
    await waitFor(() => expect(screen.getByText(/Balance:/)).toBeInTheDocument());
    expect(screen.getByText(/60,000/)).toBeInTheDocument();
  });

  it("shows delivery status and the masked recipient on order-status", async () => {
    mockFetch({
      orderStatus: { success: true, data: { order_id: "ord-1", order_number: "SC-100001", cards: [myCard()] } },
    });
    render(<GiftCardOrderStatus locale="en" />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-order-status")).toBeInTheDocument());
    expect(screen.getByText(/fr••••@example.com/)).toBeInTheDocument();
    expect(screen.getByText(/delivery sent/)).toBeInTheDocument();
    expect(document.body.textContent).not.toContain("friend@example.com");
  });

  it("renders nothing on order-status without gift cards on the order", async () => {
    mockFetch({ orderStatus: { success: true, data: { order_id: "ord-1", order_number: "SC-100001", cards: [] } } });
    render(<GiftCardOrderStatus locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("gift-cards-order-status")).not.toBeInTheDocument();
  });
});

describe("gift-cards Pro picker and my-account", () => {
  beforeEach(() => {
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    setCustomerAccessToken("cust-token");
    clearGiftCardScheduleDate();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
    setCustomerAccessToken("");
    clearGiftCardScheduleDate();
  });

  // B1: asserts the real Pro picker; skipped in trees without the Pro
  // storefront module (Community mirror), where the fallback renders
  // nothing (covered by the "renders nothing" tests below, which run
  // in every tree).
  it.skipIf(!GIFT_CARDS_PRO_AVAILABLE)("picker renders the date input when the product is a gift card and Pro is enabled", async () => {
    mockFetch({});
    render(<GiftCardSchedulePicker locale="en" data={{ productId: "prod-gift", productSlug: "gift-card" }} />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-schedule-picker")).toBeInTheDocument());
    fireEvent.click(screen.getByLabelText("Schedule the delivery for a later date"));
    const input = screen.getByLabelText(/Delivery date/) as HTMLInputElement;
    expect(input).toBeInTheDocument();
    fireEvent.change(input, { target: { value: "2026-12-05" } });
    expect(getGiftCardScheduleDate()).toBe("2026-12-05");
  });

  it("picker renders nothing when Pro is disabled", async () => {
    mockFetch({ proStatus: { success: true, data: { enabled: false, max_schedule_days_ahead: 365 } } });
    render(<GiftCardSchedulePicker locale="en" data={{ productId: "prod-gift", productSlug: "gift-card" }} />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("gift-cards-schedule-picker")).not.toBeInTheDocument();
  });

  it("picker renders nothing for a non-gift-card product", async () => {
    mockFetch({ status: STATUS_NOT_GIFT });
    render(<GiftCardSchedulePicker locale="en" data={{ productId: "prod-lamp", productSlug: "lamp" }} />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("gift-cards-schedule-picker")).not.toBeInTheDocument();
  });

  // B1: asserts the real Pro panel; skipped in trees without the Pro
  // storefront module (Community mirror) — see the picker note above.
  it.skipIf(!GIFT_CARDS_PRO_AVAILABLE)("Pro my-account lists scheduled deliveries and printable cards with links", async () => {
    mockFetch({
      myScheduled: {
        success: true,
        data: {
          scheduled: [
            {
              gift_order_id: "gift-1",
              deliver_at: "2026-12-05",
              status: "scheduled",
              recipient_name: "Friend",
              recipient_email: "friend@example.com",
              amount_minor: 100000,
              currency: "VND",
              purchase_status: "issued",
              print_url: "/gift-card/gift-1?token=abc",
            },
          ],
        },
      },
      myPrintable: {
        success: true,
        data: {
          cards: [
            {
              gift_order_id: "gift-1",
              recipient_name: "Friend",
              recipient_email: "friend@example.com",
              amount_minor: 100000,
              currency: "VND",
              code_masked: "GC-••••-••1234",
              expires_at: "2027-11-29",
              print_url: "/gift-card/gift-1?token=abc",
            },
          ],
        },
      },
    });
    render(<GiftCardProMyAccount locale="en" />);
    await waitFor(() => expect(screen.getByTestId("gift-cards-pro-my-account")).toBeInTheDocument());
    expect(screen.getByText("Scheduled gift cards")).toBeInTheDocument();
    expect(screen.getByText("Printable gift cards")).toBeInTheDocument();
    expect(screen.getAllByRole("link", { name: "Print card" })).toHaveLength(2);
    expect(screen.getByRole("button", { name: "Cancel delivery" })).toBeInTheDocument();
  });

  it("Pro my-account renders nothing when there is nothing scheduled or printable", async () => {
    mockFetch({});
    render(<GiftCardProMyAccount locale="en" />);
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.queryByTestId("gift-cards-pro-my-account")).not.toBeInTheDocument();
  });
});
