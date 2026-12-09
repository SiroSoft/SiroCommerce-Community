import "@testing-library/jest-dom/vitest";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AuctionDetail, AuctionList, MyAuctions, ProductAuctionsAccountLink, ProductAuctionsFooterLink, ProductAuctionsSlot } from "@/plugins/product-auctions";
import en from "@/locales/en/common.json";
import viLocale from "@/locales/vi/common.json";
import de from "@/locales/de/common.json";
import ja from "@/locales/ja/common.json";
import zh from "@/locales/zh/common.json";

const tokenMock = vi.hoisted(() => ({ token: "" }));
vi.mock("@/services/customer", () => ({
  getCustomerAccessToken: () => tokenMock.token,
  setCustomerAccessToken: (token: string | undefined) => {
    tokenMock.token = token ?? "";
    window.dispatchEvent(new Event("siro:customer-session"));
  },
}));

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function auctionPayload(overrides: Record<string, unknown> = {}) {
  const now = new Date();
  const fmt = (d: Date) => d.toISOString().replace("T", " ").slice(0, 19);
  return {
    success: true,
    data: {
      id: "auc-1",
      product_id: "prod-1",
      variant_id: "var-1",
      product_name: "Rare Vase",
      product_slug: "rare-vase",
      sku: "SKU-1",
      title: "Rare Vase auction",
      currency: "USD",
      status: "live",
      phase: "live",
      start_price_minor: 10000,
      has_reserve: true,
      reserve_met: false,
      bid_increment_minor: 500,
      current_bid_minor: 12000,
      minimum_next_bid_minor: 12500,
      bid_count: 1,
      starts_at: fmt(new Date(now.getTime() - 3600_000)),
      ends_at: fmt(new Date(now.getTime() + 2 * 3600_000)),
      extended: false,
      server_now: fmt(now),
      settlement_status: "none",
      is_highest_bidder: false,
      is_winner: false,
      is_offered: false,
      offered_amount_minor: null,
      offer_deadline_at: null,
      order_id: null,
      order_number: null,
      payment_deadline_at: null,
      winning_amount_minor: null,
      bids: [
        { bidder: "A*** N***", amount_minor: 12000, status: "active", is_mine: false, created_at: fmt(now) },
      ],
      ...overrides,
    },
  };
}

function stubFetch(bidStatus = 201, detailOverrides: Record<string, unknown> = {}, enabled = true) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input), "http://localhost");
    if (url.pathname.endsWith("/public/status")) {
      return jsonResponse({ success: true, data: { enabled } });
    }
    if (url.pathname.endsWith("/public/auctions")) {
      return jsonResponse({ success: true, data: { auctions: [auctionPayload().data] } });
    }
    if (url.pathname.endsWith("/public/auctions/auc-1")) {
      return jsonResponse(auctionPayload(detailOverrides));
    }
    if (url.pathname.endsWith("/auctions/auc-1/bid")) {
      if (bidStatus !== 201) {
        return jsonResponse({ success: false, message: "Bid must be at least 12500 (minor units)" }, bidStatus);
      }
      return jsonResponse(
        {
          success: true,
          data: {
            bid_id: "bid-2",
            amount_minor: 13000,
            replayed: false,
            extended: false,
            auction: auctionPayload({ current_bid_minor: 13000, minimum_next_bid_minor: 13500, is_highest_bidder: true }).data,
          },
        },
        201,
      );
    }
    if (url.pathname.endsWith("/mine")) {
      return jsonResponse({
        success: true,
        data: {
          auctions: [auctionPayload().data],
          notifications: [
            {
              id: "note-1",
              auction_id: "auc-1",
              kind: "outbid",
              title: "You were outbid: Rare Vase auction",
              body: "Another bidder raised the price.",
              email_status: "not_configured",
              read_at: null,
              created_at: "2026-12-07 10:00:00",
            },
          ],
        },
      });
    }
    void init;
    return jsonResponse({ success: false, message: "not found" }, 404);
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

beforeEach(() => {
  tokenMock.token = "";
});

afterEach(() => {
  vi.unstubAllGlobals();
});

describe("Product Auctions storefront", () => {
  it("renders the PDP panel with current bid, countdown and sign-in prompt for guests", async () => {
    stubFetch();
    render(<ProductAuctionsSlot data={{ productId: "prod-1" }} />);
    expect(await screen.findByTestId("product-auctions")).toBeInTheDocument();
    expect(screen.getByText(/\$120\.00/)).toBeInTheDocument();
    expect(screen.getByRole("timer")).toHaveTextContent(/Ends in/);
    expect(screen.getByText(en.productAuctions.signInToBid)).toBeInTheDocument();
    expect(screen.getByText(en.productAuctions.reserveNotMet)).toBeInTheDocument();
  });

  it("places a bid in minor units with an idempotency key when signed in", async () => {
    tokenMock.token = "customer-token";
    const fetchMock = stubFetch();
    render(<AuctionDetail id="auc-1" />);
    const input = await screen.findByLabelText(new RegExp(en.productAuctions.yourBid));
    fireEvent.change(input, { target: { value: "130" } });
    fireEvent.click(screen.getByRole("button", { name: en.productAuctions.placeBid }));
    expect(await screen.findByText(en.productAuctions.bidPlaced)).toBeInTheDocument();
    const bidCall = fetchMock.mock.calls.find(([input]) => String(input).includes("/bid"));
    expect(bidCall).toBeDefined();
    const init = bidCall?.[1] as RequestInit;
    expect(JSON.parse(String(init.body))).toEqual({ amount_minor: 13000 });
    const headers = init.headers as Record<string, string>;
    expect(headers.Authorization).toBe("Bearer customer-token");
    expect(headers["Idempotency-Key"]).toMatch(/^auction-bid-/);
    // Masked history is visible, full names are not.
    expect(screen.getByText(/A\*\*\* N\*\*\*/)).toBeInTheDocument();
  });

  it("rejects a below-minimum bid client-side", async () => {
    tokenMock.token = "customer-token";
    stubFetch();
    render(<AuctionDetail id="auc-1" />);
    const input = await screen.findByLabelText(new RegExp(en.productAuctions.yourBid));
    fireEvent.change(input, { target: { value: "10" } });
    fireEvent.click(screen.getByRole("button", { name: en.productAuctions.placeBid }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/125/);
  });

  it("renders the list and my-auctions notifications", async () => {
    tokenMock.token = "customer-token";
    stubFetch();
    const { unmount } = render(<AuctionList />);
    expect(await screen.findByText("Rare Vase auction")).toBeInTheDocument();
    unmount();
    render(<MyAuctions />);
    expect(await screen.findByText(/You were outbid/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: en.productAuctions.markAllRead })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByText(en.productAuctions.myAuctions)).toBeInTheDocument());
  });

  it("shows the winner a pay CTA to the core account order and hides the bid form from the highest bidder", async () => {
    tokenMock.token = "customer-token";
    stubFetch(201, {
      status: "ended",
      phase: "ended",
      settlement_status: "awaiting_payment",
      is_winner: true,
      is_highest_bidder: true,
      order_id: "order-1",
      order_number: "SO-1001",
      payment_deadline_at: "2026-12-09 10:00:00",
      winning_amount_minor: 16000,
    });
    render(<AuctionDetail id="auc-1" />);
    const cta = await screen.findByRole("link", {
      name: en.productAuctions.payForOrder.replace("{order}", "SO-1001"),
    });
    expect(cta).toHaveAttribute("href", "/account?order=order-1#orders");
    expect(screen.queryByRole("button", { name: en.productAuctions.placeBid })).not.toBeInTheDocument();
  });

  it("hides the bid form from the highest bidder while live", async () => {
    tokenMock.token = "customer-token";
    stubFetch(201, { is_highest_bidder: true });
    render(<AuctionDetail id="auc-1" />);
    expect(await screen.findByText(en.productAuctions.youAreHighest)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: en.productAuctions.placeBid })).not.toBeInTheDocument();
  });

  it("maps the server minimum-bid error to localized copy", async () => {
    tokenMock.token = "customer-token";
    stubFetch(422);
    render(<AuctionDetail id="auc-1" />);
    const input = await screen.findByLabelText(new RegExp(en.productAuctions.yourBid));
    fireEvent.change(input, { target: { value: "130" } });
    fireEvent.click(screen.getByRole("button", { name: en.productAuctions.placeBid }));
    expect(await screen.findByRole("alert")).toHaveTextContent(en.productAuctions.bidTooLow.replace("{amount}", "$125.00"));
  });

  it("reloads viewer state when the customer session arrives", async () => {
    stubFetch();
    render(<AuctionDetail id="auc-1" />);
    expect(await screen.findByText(en.productAuctions.signInToBid)).toBeInTheDocument();
    tokenMock.token = "customer-token";
    window.dispatchEvent(new Event("siro:customer-session"));
    expect(await screen.findByLabelText(new RegExp(en.productAuctions.yourBid))).toBeInTheDocument();
  });

  it("counts down every second between polls (offset held, not recomputed)", async () => {
    vi.useFakeTimers();
    try {
      stubFetch();
      render(<ProductAuctionsSlot data={{ productId: "prod-1" }} />);
      await act(async () => {
        await vi.advanceTimersByTimeAsync(0);
      });
      const timer = screen.getByRole("timer");
      const parse = (text: string) => {
        const match = text.match(/(?:(\d+)h\s*)?(?:(\d+)m\s*)?(\d+)s/);
        return match ? Number(match[1] ?? 0) * 3600 + Number(match[2] ?? 0) * 60 + Number(match[3]) : -1;
      };
      const before = parse(timer.textContent ?? "");
      expect(before).toBeGreaterThan(0);
      await act(async () => {
        await vi.advanceTimersByTimeAsync(5000);
      });
      const after = parse(screen.getByRole("timer").textContent ?? "");
      // Regression: offset recomputed per render froze this at `before`.
      expect(before - after).toBeGreaterThanOrEqual(4);
      expect(before - after).toBeLessThanOrEqual(6);
    } finally {
      vi.useRealTimers();
    }
  });

  it("tells the winner their proof is awaiting verification (expiry frozen)", async () => {
    tokenMock.token = "customer-token";
    stubFetch(201, {
      status: "ended",
      phase: "ended",
      settlement_status: "awaiting_verification",
      is_winner: true,
      is_highest_bidder: true,
      order_id: "order-1",
      order_number: "SO-1001",
      payment_deadline_at: "2026-12-09 10:00:00",
      winning_amount_minor: 16000,
    });
    render(<AuctionDetail id="auc-1" />);
    expect(
      await screen.findByText(
        en.productAuctions.proofAwaitingVerification.replace("{order}", "SO-1001"),
        { exact: false },
      ),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: en.productAuctions.payForOrder.replace("{order}", "SO-1001") }),
    ).not.toBeInTheDocument();
  });

  it("keeps locale parity for every productAuctions key", () => {
    const keys = Object.keys(en.productAuctions).sort();
    for (const dict of [viLocale, de, ja, zh]) {
      expect(Object.keys(dict.productAuctions).sort()).toEqual(keys);
      for (const value of Object.values(dict.productAuctions)) {
        expect(String(value).trim()).not.toBe("");
      }
    }
  });
  it("hides footer/account links when auctions are disabled", async () => {
    stubFetch(201, {}, false);
    render(
      <>
        <ProductAuctionsFooterLink />
        <ProductAuctionsAccountLink />
      </>,
    );
    await act(async () => {});
    expect(screen.queryByTestId("product-auctions-footer-link")).not.toBeInTheDocument();
    expect(screen.queryByTestId("product-auctions-account-link")).not.toBeInTheDocument();
  });

  it("shows footer/account links when auctions are enabled", async () => {
    stubFetch(201, {}, true);
    render(
      <>
        <ProductAuctionsFooterLink />
        <ProductAuctionsAccountLink />
      </>,
    );
    expect(await screen.findByTestId("product-auctions-footer-link")).toBeInTheDocument();
    expect(await screen.findByTestId("product-auctions-account-link")).toBeInTheDocument();
  });

  it("hides the PDP panel for an ended auction the viewer did not win", async () => {
    stubFetch(201, { status: "ended", phase: "ended", settlement_status: "paid", is_winner: false });
    render(<ProductAuctionsSlot data={{ productId: "prod-1" }} />);
    await act(async () => {});
    await waitFor(() => expect(screen.queryByTestId("product-auctions")).not.toBeInTheDocument());
  });

});
