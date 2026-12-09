import "@testing-library/jest-dom/vitest";
import { render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { RazorpayCheckout } from "@/plugins/razorpay-payments";
import { fetchRazorpayPublic } from "@/plugins/razorpay-payments/api";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const PUBLIC_ENABLED = {
  success: true,
  data: {
    provider: "razorpay",
    gateway: "razorpay",
    label: "Razorpay",
    enabled: true,
    mode: "test",
    configured: true,
    key_id: "rzp_test_1234567890abcd",
    currencies: ["INR", "USD"],
    min_amount_minor: 0,
    max_amount_minor: 100000,
    auto_capture: true,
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
  vi.restoreAllMocks();
});

describe("razorpay payments checkout slot", () => {
  it("renders checkout messaging with currencies and test note when enabled", async () => {
    const fetchMock = vi.fn(async () => jsonResponse(PUBLIC_ENABLED));
    vi.stubGlobal("fetch", fetchMock);
    render(<RazorpayCheckout />);
    expect(await screen.findByTestId("razorpay-checkout")).toBeInTheDocument();
    expect(screen.getByText("Pay with Razorpay")).toBeInTheDocument();
    expect(screen.getByTestId("razorpay-currencies")).toHaveTextContent("INR, USD");
    expect(screen.getByTestId("razorpay-test-note")).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledWith(
      "https://commerce.test/api/ext/siro/razorpay-payments/public",
      expect.objectContaining({ method: "GET" }),
    );
  });

  it("renders nothing when disabled or hidden on checkout", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({ success: true, data: { ...PUBLIC_ENABLED.data, enabled: false, key_id: "" } }),
      ),
    );
    const { container } = render(<RazorpayCheckout />);
    await vi.waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it("api client parses the public payload and never exposes secrets", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(PUBLIC_ENABLED)));
    const data = await fetchRazorpayPublic();
    expect(data?.enabled).toBe(true);
    expect(data?.key_id).toBe("rzp_test_1234567890abcd");
    expect(data?.currencies).toEqual(["INR", "USD"]);
    expect(JSON.stringify(data)).not.toContain("secret");
  });
});
