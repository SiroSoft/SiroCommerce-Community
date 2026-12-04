import "@testing-library/jest-dom/vitest";
import { render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import StripeCheckoutSuccessPage from "@/app/checkout/stripe/success/page";

const searchParams = vi.hoisted(() => ({ current: new URLSearchParams() }));

vi.mock("next/navigation", () => ({
  useSearchParams: () => searchParams.current,
}));

vi.mock("next/link", () => ({
  default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => (
    <a {...props} href={props.href}>{children}</a>
  ),
}));

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function renderPage(sessionId: string | null) {
  searchParams.current = sessionId === null ? new URLSearchParams() : new URLSearchParams({ session_id: sessionId });
  return render(<StripeCheckoutSuccessPage />);
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test/");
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

describe("StripeCheckoutSuccessPage", () => {
  it("shows the loading state while confirming", async () => {
    let resolveFetch!: (response: Response) => void;
    const fetchMock = vi.fn(() => new Promise<Response>((resolve) => { resolveFetch = resolve; }));
    vi.stubGlobal("fetch", fetchMock);
    renderPage("cs_test_123");
    expect(screen.getByRole("heading", { name: "Confirming payment" })).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent("Confirming your payment…");
    resolveFetch(jsonResponse({ success: true }));
    await waitFor(() => expect(screen.getByRole("heading", { name: "Payment confirmed" })).toBeInTheDocument());
  });

  it("confirms the payment with the session id and scope headers", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse({ success: true }));
    vi.stubGlobal("fetch", fetchMock);
    renderPage("cs_test_123");
    await waitFor(() => expect(screen.getByRole("heading", { name: "Payment confirmed" })).toBeInTheDocument());
    expect(screen.getByRole("status")).toHaveTextContent("Payment confirmed. Your order is now paid.");
    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0]!;
    expect(String(url)).toBe("https://commerce.test/api/ext/siro/stripe-checkout/confirm");
    expect(init?.method).toBe("POST");
    expect(JSON.parse(String(init?.body))).toEqual({ session_id: "cs_test_123" });
    const headers = new Headers(init?.headers as HeadersInit);
    expect(headers.get("Idempotency-Key")).toMatch(/^stripe-confirm-/);
    expect(headers.get("X-Store-Id")).toBe("store-1");
    expect(headers.get("X-Channel-Id")).toBe("web");
    expect(headers.get("X-Locale")).toBe("en");
    expect(headers.get("X-Currency")).toBe("USD");
    expect(screen.getByRole("link", { name: "Open your account" })).toHaveAttribute("href", "/account");
    expect(screen.getByRole("link", { name: "Back to the store" })).toHaveAttribute("href", "/");
  });

  it("loads the guest invoice after confirmation and offers a print action", async () => {
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(jsonResponse({ data: { order_id: "order-1", order_number: "SC-1001", guest_access_token: "guest-token-1234567890" } }))
      .mockResolvedValueOnce(jsonResponse({ data: {
        order_id: "order-1",
        order: { number: "SC-1001", email: "buyer@example.test" },
        currency: "USD",
        totals: { grand_total_minor: 1500, refunded_minor: 0 },
        invoices: [{ id: "inv-1", number: "INV-1001", state: "issued", currency: "USD", subtotal_minor: 1500, amount_minor: 1500, lines: [{ name: "Test item", qty: 1, unit_price_minor: 1500, amount_minor: 1500 }] }],
        receipts: [], credit_memos: [], refund_timeline: [], available: true,
      } }));
    vi.stubGlobal("fetch", fetchMock);
    renderPage("cs_test_invoice");

    expect(await screen.findByRole("heading", { name: "Payment confirmed" })).toBeInTheDocument();
    expect(await screen.findByRole("heading", { name: "INV-1001" })).toBeInTheDocument();
    expect(screen.getByText("Test item")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Print invoice" })).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledTimes(2);
    const [, docsInit] = fetchMock.mock.calls[1]!;
    expect(new Headers(docsInit?.headers as HeadersInit).get("X-Order-Token")).toBe("guest-token-1234567890");
  });

  it("shows an error when Stripe returned no session id and makes no request", async () => {
    const fetchMock = vi.fn(async () => jsonResponse({ success: true }));
    vi.stubGlobal("fetch", fetchMock);
    renderPage(null);
    await waitFor(() => expect(screen.getByRole("heading", { name: "Payment not confirmed" })).toBeInTheDocument());
    expect(screen.getByRole("status")).toHaveTextContent("Stripe did not return a session id.");
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("shows an error when the confirm request fails with a non-OK status", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ message: "nope" }, 422)));
    renderPage("cs_test_123");
    await waitFor(() => expect(screen.getByRole("heading", { name: "Payment not confirmed" })).toBeInTheDocument());
    expect(screen.getByRole("status")).toHaveTextContent("We could not confirm this payment yet. Please check your account before retrying.");
  });

  it("shows an error when the confirm request rejects", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => { throw new TypeError("offline"); }));
    renderPage("cs_test_123");
    await waitFor(() => expect(screen.getByRole("heading", { name: "Payment not confirmed" })).toBeInTheDocument());
    expect(screen.getByRole("status")).toHaveTextContent("We could not confirm this payment yet. Please check your account before retrying.");
  });

  it("does not update state after unmount", async () => {
    let resolveFetch!: (response: Response) => void;
    const fetchMock = vi.fn(() => new Promise<Response>((resolve) => { resolveFetch = resolve; }));
    vi.stubGlobal("fetch", fetchMock);
    const { unmount } = renderPage("cs_test_123");
    expect(screen.getByRole("heading", { name: "Confirming payment" })).toBeInTheDocument();
    unmount();
    resolveFetch(jsonResponse({ success: true }));
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });
});
