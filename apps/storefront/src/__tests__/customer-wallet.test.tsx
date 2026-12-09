import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { CustomerWalletAccount, CustomerWalletCheckout } from "@/plugins/customer-wallet";
import { setCustomerAccessToken } from "@/services/customer";
import en from "@/locales/en/common.json";
import viLocale from "@/locales/vi/common.json";
import de from "@/locales/de/common.json";
import ja from "@/locales/ja/common.json";
import zh from "@/locales/zh/common.json";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const SETTINGS = {
  success: true,
  data: {
    enabled: true,
    allow_partial: true,
    customer_topup_available: false,
    balance_expires: false,
  },
};

const MY_WALLET = {
  success: true,
  data: {
    settings: SETTINGS.data,
    wallets: [{ id: "wallet-1", currency: "VND", balance_minor: 200000 }],
    entries: [
      {
        id: "entry-1",
        currency: "VND",
        kind: "topup_admin",
        delta_minor: 200000,
        balance_after_minor: 200000,
        reason: "Welcome",
        order_id: null,
        created_at: "2026-12-07 10:00:00",
      },
    ],
  },
};

function stubFetch(selectStatus = 200) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input), "http://localhost");
    if (url.pathname.endsWith("/settings/public")) return jsonResponse(SETTINGS);
    if (url.pathname.endsWith("/customer-wallet/wallet")) return jsonResponse(MY_WALLET);
    if (url.pathname.endsWith("/customer-wallet/selection")) {
      return jsonResponse({ success: true, data: { selection: null } });
    }
    if (url.pathname.endsWith("/customer-wallet/select")) {
      if (selectStatus !== 200) return jsonResponse({ success: false, message: "refused" }, selectStatus);
      const body = JSON.parse(String(init?.body ?? "{}")) as { amount_minor: number };
      return jsonResponse({
        success: true,
        data: {
          id: "tender-1",
          cart_id: "cart-abc12345",
          currency: "VND",
          selected_minor: body.amount_minor,
          applied_minor: 0,
          state: "selected",
          balance_minor: 200000,
          settings: SETTINGS.data,
        },
      });
    }
    if (url.pathname.endsWith("/customer-wallet/release")) {
      return jsonResponse({ success: true, data: { released: true } });
    }
    return jsonResponse({ success: false }, 404);
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "VND");
  setCustomerAccessToken("test-customer-token");
  document.cookie = "siro_cart_id=cart-abc12345";
  document.cookie = "siro_cart_token=test-cart-token";
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  setCustomerAccessToken(undefined);
  document.cookie = "siro_cart_id=; path=/; max-age=0";
  document.cookie = "siro_cart_token=; path=/; max-age=0";
});

describe("customer wallet storefront", () => {
  it("my-account shows live balance, history and the honest top-up note", async () => {
    stubFetch();
    render(<CustomerWalletAccount />);
    expect(await screen.findByText("Customer wallet")).toBeInTheDocument();
    expect((await screen.findAllByText(/200[.,]000/)).length).toBeGreaterThan(0);
    expect(screen.getByText("Store top-up")).toBeInTheDocument();
    expect(screen.getByText(/Card top-up is not available yet/)).toBeInTheDocument();
  });

  it("checkout selects a partial wallet amount and previews the remaining balance", async () => {
    const fetchMock = stubFetch();
    render(<CustomerWalletCheckout />);
    expect(await screen.findByText("Pay with wallet")).toBeInTheDocument();
    expect(await screen.findByText(/Available:/)).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Wallet amount"), { target: { value: "40000" } });
    fireEvent.click(screen.getByRole("button", { name: "Apply wallet amount" }));
    expect(await screen.findByText(/will be paid from your wallet/)).toBeInTheDocument();
    expect(screen.getByText(/Wallet balance after this order:/)).toBeInTheDocument();
    const selectCall = fetchMock.mock.calls.find(([input]) =>
      String(input).endsWith("/customer-wallet/select"),
    );
    expect(selectCall).toBeDefined();
    const body = JSON.parse(String(selectCall?.[1]?.body ?? "{}")) as Record<string, unknown>;
    expect(body.amount_minor).toBe(40000);
    expect(body.cart_id).toBe("cart-abc12345");
  });

  it("checkout surfaces a refused selection as an error, not a fake success", async () => {
    stubFetch(422);
    render(<CustomerWalletCheckout />);
    expect(await screen.findByText("Pay with wallet")).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Wallet amount"), { target: { value: "999999" } });
    fireEvent.click(screen.getByRole("button", { name: "Apply wallet amount" }));
    expect(await screen.findByText(/could not be applied/)).toBeInTheDocument();
    await waitFor(() =>
      expect(screen.queryByText(/will be paid from your wallet/)).not.toBeInTheDocument(),
    );
  });

  it("my-account picks up a sign-in that happens after mount", async () => {
    stubFetch();
    setCustomerAccessToken(undefined);
    render(<CustomerWalletAccount />);
    expect(await screen.findByText(/Sign in to use your wallet balance/)).toBeInTheDocument();
    setCustomerAccessToken("late-login-token");
    expect((await screen.findAllByText(/200[.,]000/)).length).toBeGreaterThan(0);
    expect(screen.queryByText(/Sign in to use your wallet balance/)).not.toBeInTheDocument();
  });

  it("checkout tells the shopper when a previous selection expired", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(String(input), "http://localhost");
      if (url.pathname.endsWith("/settings/public")) return jsonResponse(SETTINGS);
      if (url.pathname.endsWith("/customer-wallet/wallet")) return jsonResponse(MY_WALLET);
      if (url.pathname.endsWith("/customer-wallet/selection")) {
        return jsonResponse({
          success: true,
          data: {
            selection: {
              id: "tender-old",
              cart_id: "cart-abc12345",
              currency: "VND",
              selected_minor: 40000,
              applied_minor: 0,
              state: "expired",
              balance_minor: 200000,
              settings: SETTINGS.data,
            },
          },
        });
      }
      return jsonResponse({ success: false }, 404);
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<CustomerWalletCheckout />);
    expect(await screen.findByText(/previous wallet selection expired/)).toBeInTheDocument();
  });

  it("keeps customerWallet copy keys in parity across five locales", () => {
    const keys = Object.keys(en.customerWallet).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.customerWallet).sort()).toEqual(keys);
    }
  });
});
