import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { SquarePaymentsCheckout } from "@/plugins/square-payments";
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

const SQUARE_PUBLIC = {
  success: true,
  data: {
    gateway: "square",
    label: "Square",
    enabled: true,
    mode: "sandbox",
    configured: true,
    capture_mode: "automatic",
    application_id: "",
    location_id: "",
    min_amount_minor: 100,
    max_amount_minor: 100000,
    countries: ["US", "CA"],
    currencies: ["USD", "CAD"],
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

describe("SquarePaymentsCheckout", () => {
  it("renders the card form with sandbox + test-source notes", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) =>
      jsonResponse(SQUARE_PUBLIC),
    );
    vi.stubGlobal("fetch", fetchMock);
    render(<SquarePaymentsCheckout locale="en" />);

    expect(await screen.findByTestId("square-payments")).toHaveTextContent("Pay by card with Square");
    expect(screen.getByTestId("square-sandbox-note")).toHaveTextContent("Test mode");
    expect(screen.getByTestId("square-test-source-note")).toBeInTheDocument();
    expect(screen.getByTestId("square-pay-button")).toBeDisabled();

    const [url, init] = fetchMock.mock.calls[0] ?? [];
    expect(new URL(String(url)).pathname).toBe("/api/ext/siro/square-payments/public");
    const headers = new Headers(init?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
  });

  it("pays a placed order with the sandbox test source", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, _init?: RequestInit) => {
      const path = new URL(String(input)).pathname;
      if (path.endsWith("/public/payments")) {
        return jsonResponse({
          success: true,
          data: { id: "sq-1", state: "captured", provider_ref: "sq_fake_1", amount_minor: 12000, currency: "USD" },
        });
      }
      return jsonResponse(SQUARE_PUBLIC);
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<SquarePaymentsCheckout locale="en" />);

    fireEvent.change(await screen.findByTestId("square-order-number"), { target: { value: "SC-1001" } });
    fireEvent.change(screen.getByTestId("square-email"), { target: { value: "buyer@example.com" } });
    fireEvent.click(screen.getByTestId("square-pay-button"));

    expect(await screen.findByTestId("square-success")).toHaveTextContent("Payment received");
    const paymentCall = fetchMock.mock.calls.find(([url]) =>
      new URL(String(url)).pathname.endsWith("/public/payments"),
    );
    expect(paymentCall).toBeDefined();
    const body = JSON.parse(String(paymentCall?.[1]?.body)) as Record<string, unknown>;
    expect(body).toMatchObject({
      order_number: "SC-1001",
      email: "buyer@example.com",
      source_id: "cnon:card-nonce-ok",
      country: "US",
    });
    const headers = new Headers(paymentCall?.[1]?.headers as HeadersInit);
    expect(headers.get("Idempotency-Key")).toBeTruthy();
  });

  it("shows the backend error when the order does not match", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const path = new URL(String(input)).pathname;
      if (path.endsWith("/public/payments")) {
        return jsonResponse({ success: false, message: "No order matches that number and email" }, 422);
      }
      return jsonResponse(SQUARE_PUBLIC);
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<SquarePaymentsCheckout locale="en" />);

    fireEvent.change(await screen.findByTestId("square-order-number"), { target: { value: "SC-9999" } });
    fireEvent.change(screen.getByTestId("square-email"), { target: { value: "buyer@example.com" } });
    fireEvent.click(screen.getByTestId("square-pay-button"));

    expect(await screen.findByTestId("square-error")).toHaveTextContent("No order matches");
  });

  it("renders nothing when disabled or the endpoint fails", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({ success: true, data: { ...SQUARE_PUBLIC.data, enabled: false } }),
      ),
    );
    const { container } = render(<SquarePaymentsCheckout locale="en" />);
    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());

    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 404)));
    const failed = render(<SquarePaymentsCheckout locale="en" />);
    await vi.waitFor(() => expect(failed.container).toBeEmptyDOMElement());
  });

  it("keeps squarePayments copy keys in parity across five locales", () => {
    const keys = Object.keys(en.squarePayments).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.squarePayments).sort()).toEqual(keys);
    }
  });
});
