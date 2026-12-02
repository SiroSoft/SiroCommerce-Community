import "@testing-library/jest-dom/vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { LocaleProvider } from "@/lib/i18n-client";

vi.mock("next/navigation", () => ({
  useParams: () => ({ id: "gc-1" }),
  useSearchParams: () => new URLSearchParams("token=tok"),
}));

vi.mock("@/plugins/gift-cards-pro/api", () => ({
  fetchPrintable: async () => ({
    gift_order_id: "gc-1",
    code: "SIRO-TEST-0001",
    amount_minor: 4400,
    currency: "USD",
    balance_minor: 4400,
    recipient_name: "Test Recipient",
    sender_name: null,
    message: null,
    expires_at: null,
    design: null,
  }),
}));

import { GiftCardPrintablePage } from "@/plugins/gift-cards-pro/GiftCardPrintablePage";

describe("gift card printable page price locale", () => {
  afterEach(() => { cleanup(); });

  it("formats amount and balance in the displayed locale (vi shows 44,00 US$, not $44.00)", async () => {
    render(<LocaleProvider locale="vi"><GiftCardPrintablePage /></LocaleProvider>);
    await waitFor(() => expect(screen.getByTestId("gift-card-printable")).toBeTruthy());
    // Both the amount and the balance line must follow the displayed locale.
    const matches = screen.getAllByText(/44,00/);
    expect(matches.length).toBe(2);
    expect(screen.queryByText("$44.00")).toBeNull();
  });

  it("formats amount in en locale ($44.00)", async () => {
    render(<LocaleProvider locale="en"><GiftCardPrintablePage /></LocaleProvider>);
    await waitFor(() => expect(screen.getByTestId("gift-card-printable")).toBeTruthy());
    expect(screen.getByText("$44.00")).toBeTruthy();
  });
});
