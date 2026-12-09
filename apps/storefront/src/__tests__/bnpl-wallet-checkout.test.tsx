import "@testing-library/jest-dom/vitest";
import { render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { BnplCheckout, BnplPdp } from "@/plugins/bnpl";
import { WalletCheckout, walletDeviceSupport } from "@/plugins/wallet-checkout";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const BNPL_PUBLIC = {
  success: true,
  data: {
    providers: [
      {
        provider: "klarna",
        label: "Klarna",
        gateway: "bnpl_klarna",
        mode: "sandbox",
        configured: true,
        installments: 4,
        min_amount_minor: 3500,
        max_amount_minor: 100000,
        countries: ["US", "DE"],
        currencies: ["USD", "EUR"],
        show_on_pdp: true,
        show_on_checkout: true,
      },
      {
        provider: "affirm",
        label: "Affirm",
        gateway: "bnpl_affirm",
        mode: "live",
        configured: true,
        installments: 12,
        min_amount_minor: 0,
        max_amount_minor: 0,
        countries: ["US"],
        currencies: ["USD"],
        show_on_pdp: false,
        show_on_checkout: true,
      },
    ],
  },
};

const WALLET_PUBLIC = {
  success: true,
  data: {
    enabled: true,
    gateway: "wallet_stripe",
    mode: "sandbox",
    configured: true,
    apple_pay_enabled: true,
    google_pay_enabled: true,
    publishable_key: "pk_test_1234567890abcdef",
    merchant_name: "Siro Store",
    merchant_country: "US",
    min_amount_minor: 100,
    max_amount_minor: 500000,
    countries: ["US"],
    currencies: ["USD"],
    apple_pay_domain: "shop.example.com",
    domain_verified: true,
    show_on_checkout: true,
  },
};

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "USD");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("BnplCheckout / BnplPdp", () => {
  it("renders enabled providers with installment counts and sandbox note on checkout", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(BNPL_PUBLIC));
    vi.stubGlobal("fetch", fetchMock);
    render(<BnplCheckout locale="en" />);

    expect(await screen.findByTestId("bnpl-checkout")).toHaveTextContent("Buy now, pay later");
    expect(screen.getByTestId("bnpl-provider-klarna")).toHaveTextContent("Klarna — pay in 4 installments");
    expect(screen.getByTestId("bnpl-provider-affirm")).toHaveTextContent("Affirm — pay in 12 installments");
    expect(screen.getByTestId("bnpl-sandbox-note")).toHaveTextContent("Test mode");

    const [url, init] = fetchMock.mock.calls[0] ?? [];
    expect(new URL(String(url)).pathname).toBe("/api/ext/siro/bnpl/public");
    const headers = new Headers(init?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
  });

  it("hides providers whose PDP surface is off", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(BNPL_PUBLIC)));
    render(<BnplPdp locale="en" />);
    expect(await screen.findByTestId("bnpl-pdp")).toHaveTextContent("Pay in installments");
    expect(screen.getByTestId("bnpl-provider-klarna")).toBeInTheDocument();
    expect(screen.queryByTestId("bnpl-provider-affirm")).not.toBeInTheDocument();
  });

  it("renders nothing when no provider is enabled or the endpoint fails", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: { providers: [] } })));
    const { container } = render(<BnplCheckout locale="en" />);
    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());

    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 404)));
    const failed = render(<BnplPdp locale="en" />);
    await vi.waitFor(() => expect(failed.container).toBeEmptyDOMElement());
  });
});

describe("WalletCheckout", () => {
  it("renders enabled wallets with device capability and sandbox note", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(WALLET_PUBLIC));
    vi.stubGlobal("fetch", fetchMock);
    render(<WalletCheckout locale="en" />);

    expect(await screen.findByTestId("wallet-checkout")).toHaveTextContent("Express checkout");
    expect(screen.getByTestId("wallet-apple_pay")).toHaveTextContent("Apple Pay");
    expect(screen.getByTestId("wallet-google_pay")).toHaveTextContent("Google Pay");
    // jsdom has neither ApplePaySession nor PaymentRequest.
    expect(screen.getByTestId("wallet-apple_pay")).toHaveTextContent("Not available on this device or browser");
    expect(screen.getByTestId("wallet-sandbox-note")).toHaveTextContent("Test mode");

    const [url] = fetchMock.mock.calls[0] ?? [];
    expect(new URL(String(url)).pathname).toBe("/api/ext/siro/wallet-checkout/public");
  });

  it("renders nothing when disabled", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({ success: true, data: { ...WALLET_PUBLIC.data, enabled: false } }),
      ),
    );
    const { container } = render(<WalletCheckout locale="en" />);
    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it("detects Apple Pay and PaymentRequest support honestly", () => {
    expect(walletDeviceSupport()).toEqual({ applePay: false, googlePay: false });
    vi.stubGlobal("ApplePaySession", { canMakePayments: () => true });
    vi.stubGlobal("PaymentRequest", class {});
    expect(walletDeviceSupport()).toEqual({ applePay: true, googlePay: true });
  });
});
