import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ProductAuctionsAdminPage from "@/app/(dashboard)/product-auctions/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  auctions: vi.fn(),
  saveAuction: vi.fn(),
  publish: vi.fn(),
  cancel: vi.fn(),
  close: vi.fn(),
  remove: vi.fn(),
  bids: vi.fn(),
  products: vi.fn(),
  settings: vi.fn(),
  saveSettings: vi.fn(),
  rejectProof: vi.fn(),
}));
vi.mock("@/services/product-auctions.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/product-auctions.service")>();
  return { ...original, productAuctionsService: serviceMock };
});

const liveAuction = {
  id: "auc-1",
  product_id: "prod-1",
  variant_id: "var-1",
  product_name: "Rare Vase",
  product_slug: "rare-vase",
  sku: "SKU-1",
  title: "Rare Vase auction",
  currency: "USD",
  status: "live" as const,
  phase: "live",
  start_price_minor: 10000,
  reserve_price_minor: 15000,
  has_reserve: true,
  reserve_met: true,
  bid_increment_minor: 500,
  current_bid_minor: 16000,
  minimum_next_bid_minor: 16500,
  bid_count: 2,
  starts_at: "2026-12-07 09:00:00",
  ends_at: "2026-12-10 09:00:00",
  original_ends_at: "2026-12-10 09:00:00",
  extended: false,
  anti_sniping_minutes: 5,
  extension_minutes: 5,
  extension_count: 0,
  settlement_status: "none",
  winner_user_id: null,
  winning_amount_minor: null,
  order_id: null,
  order_number: null,
  payment_deadline_at: null,
  offered_user_id: null,
  offered_amount_minor: null,
  offer_deadline_at: null,
  relisted_auction_id: null,
  cancelled_reason: null,
  created_at: "2026-12-07 09:00:00",
  updated_at: "2026-12-07 09:00:00",
};

const settings = {
  enabled: true,
  default_anti_sniping_minutes: 5,
  default_extension_minutes: 5,
  payment_window_hours: 48,
  expiry_action: "offer_next" as const,
  relist_duration_hours: 72,
  notify_winner: true,
  notify_outbid: true,
  mail_configured: false,
};

function renderPage() {
  return render(
    <I18nProvider>
      <ProductAuctionsAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.auctions.mockResolvedValue({ auctions: [liveAuction], nextCursor: null });
  serviceMock.settings.mockResolvedValue(settings);
  serviceMock.bids.mockResolvedValue([
    {
      id: "bid-1",
      user_id: 7,
      bidder_name: "Bo Tran",
      bidder_email: "bo@example.com",
      amount_minor: 16000,
      status: "active",
      created_at: "2026-12-07 10:00:00",
    },
  ]);
  serviceMock.products.mockResolvedValue({
    currency: "USD",
    items: [
      {
        product_id: "prod-2",
        variant_id: "var-2",
        name: "Old Clock",
        slug: "old-clock",
        sku: "SKU-2",
        price_minor: 20000,
        available: 1,
        currency: "USD",
      },
    ],
  });
  serviceMock.saveAuction.mockResolvedValue({ ...liveAuction, id: "auc-2", status: "draft" });
  serviceMock.close.mockResolvedValue({ ...liveAuction, status: "ended", settlement_status: "awaiting_payment" });
  serviceMock.saveSettings.mockResolvedValue(settings);
  serviceMock.rejectProof.mockResolvedValue({ ...liveAuction, status: "ended", settlement_status: "awaiting_payment" });
});

afterEach(() => {
  cleanup();
});

describe("Product Auctions admin", () => {
  it("renders the auction list and settings with localized copy", async () => {
    renderPage();
    expect((await screen.findAllByText("Rare Vase auction"))[0]).toBeInTheDocument();
    expect(screen.getByText(en.productAuctions.settings)).toBeInTheDocument();
    expect(screen.getByText(en.productAuctions.mailNotConfigured)).toBeInTheDocument();
    expect(screen.getAllByText("$160.00").length).toBeGreaterThan(0);
  });

  it("shows bid history and closes a live auction after confirm", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    renderPage();
    (await screen.findAllByText("Rare Vase auction"))[0];
    fireEvent.click(screen.getAllByRole("button", { name: en.productAuctions.bids })[0]);
    expect(await screen.findByText(/bo@example.com/)).toBeInTheDocument();
    // Bid status renders localized, never the raw enum.
    expect(screen.getByText(en.productAuctions.bidStatusActive)).toBeInTheDocument();
    expect(screen.queryByText("active")).not.toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: en.productAuctions.closeNow })[0]);
    await waitFor(() => expect(serviceMock.close).toHaveBeenCalledWith("auc-1"));
  });

  it("creates a draft from the product picker in minor units", async () => {
    renderPage();
    (await screen.findAllByText("Rare Vase auction"))[0];
    fireEvent.click(screen.getByRole("button", { name: en.productAuctions.newAuction }));
    fireEvent.change(screen.getByLabelText(en.productAuctions.product), { target: { value: "clock" } });
    fireEvent.click(screen.getByRole("button", { name: en.productAuctions.searchProduct }));
    const option = await screen.findByRole("button", { name: /Old Clock/ });
    fireEvent.click(option);
    fireEvent.change(screen.getByLabelText(en.productAuctions.startPrice), { target: { value: "100" } });
    fireEvent.change(screen.getByLabelText(en.productAuctions.bidIncrement), { target: { value: "5" } });
    fireEvent.click(screen.getByRole("button", { name: en.productAuctions.save }));
    await waitFor(() => expect(serviceMock.saveAuction).toHaveBeenCalled());
    const payload = serviceMock.saveAuction.mock.calls[0][0];
    expect(payload.product_id).toBe("prod-2");
    expect(payload.variant_id).toBe("var-2");
    expect(payload.start_price_minor).toBe(10000);
    expect(payload.bid_increment_minor).toBe(500);
    expect(payload.reserve_price_minor).toBeNull();
  });

  it("renders settlement status localized, never the raw enum", async () => {
    serviceMock.auctions.mockResolvedValue({
      auctions: [{ ...liveAuction, status: "ended", phase: "ended", settlement_status: "awaiting_payment" }],
      nextCursor: null,
    });
    renderPage();
    expect(
      (await screen.findAllByText(en.productAuctions.settlementAwaitingPayment)).length,
    ).toBeGreaterThan(0);
    expect(screen.queryByText("awaiting_payment")).not.toBeInTheDocument();
  });

  it("shows proof-awaiting-verification and rejects the proof after confirm", async () => {
    vi.spyOn(window, "confirm").mockReturnValue(true);
    serviceMock.auctions.mockResolvedValue({
      auctions: [{ ...liveAuction, status: "ended", phase: "ended", settlement_status: "awaiting_verification" }],
      nextCursor: null,
    });
    renderPage();
    expect(
      (await screen.findAllByText(en.productAuctions.settlementAwaitingVerification)).length,
    ).toBeGreaterThan(0);
    expect(screen.queryByText("awaiting_verification")).not.toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: en.productAuctions.rejectProof })[0]);
    await waitFor(() => expect(serviceMock.rejectProof).toHaveBeenCalledWith("auc-1"));
  });

  it("renders the empty state", async () => {
    serviceMock.auctions.mockResolvedValue({ auctions: [], nextCursor: null });
    renderPage();
    expect(await screen.findByText(en.productAuctions.noAuctions)).toBeInTheDocument();
  });

  it("keeps locale parity for every productAuctions key", () => {
    const keys = Object.keys(en.productAuctions).sort();
    for (const dict of [viLocale, de, ja, zh]) {
      expect(Object.keys(dict.productAuctions).sort()).toEqual(keys);
      for (const value of Object.values(dict.productAuctions)) {
        expect(value.trim()).not.toBe("");
      }
    }
  });
});
