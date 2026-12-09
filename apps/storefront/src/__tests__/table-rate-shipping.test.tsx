import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { TableRateShippingSlot } from "@/plugins/table-rate-shipping";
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

const RATES = [
  {
    id: "table:rate-std",
    rate_id: "rate-std",
    label: "Standard",
    amount_minor: 30000,
    currency: "VND",
    zone_name: "Vietnam",
    free: false,
    selected: false,
  },
  {
    id: "table:rate-exp",
    rate_id: "rate-exp",
    label: "Express",
    amount_minor: 80000,
    currency: "VND",
    zone_name: "Vietnam",
    free: false,
    selected: false,
  },
];

function stubFetch(rates: unknown[] = RATES, selectStatus = 200) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input));
    if (url.pathname.endsWith("/public/rates")) {
      return jsonResponse({
        success: true,
        data: {
          enabled: true,
          currency: "VND",
          country: url.searchParams.get("country") ?? "VN",
          region: url.searchParams.get("region") ?? "",
          subtotal_minor: 100000,
          weight_g: 800,
          item_count: 1,
          rates,
          selection: null,
        },
      });
    }
    if (url.pathname.endsWith("/public/select")) {
      if (selectStatus !== 200) {
        return jsonResponse({ success: false, message: "Rate unavailable" }, selectStatus);
      }
      const body = JSON.parse(String(init?.body ?? "{}")) as { rate_id?: string };
      return jsonResponse({
        success: true,
        data: {
          selection: { rate_id: body.rate_id ?? "", amount_minor: 80000, currency: "VND" },
          rates: RATES.map((rate) => ({ ...rate, selected: rate.rate_id === body.rate_id })),
        },
      });
    }
    return jsonResponse({ success: false }, 404);
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "VND");
  document.cookie = "siro_cart_id=cart-12345; path=/";
  document.cookie = `siro_cart_token=${"a".repeat(64)}; path=/`;
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  document.cookie = "siro_cart_id=; path=/; max-age=0";
  document.cookie = "siro_cart_token=; path=/; max-age=0";
});

describe("TableRateShippingSlot", () => {
  it("renders backend rates with zone and cart weight", async () => {
    stubFetch();
    render(<TableRateShippingSlot locale="en" />);
    expect(await screen.findByTestId("table-rate-shipping")).toHaveTextContent("Shipping method");
    const standard = screen.getByTestId("table-rate-option-rate-std");
    expect(standard).toHaveTextContent("Standard");
    expect(standard).toHaveTextContent("Vietnam");
    expect(screen.getByTestId("table-rate-shipping")).toHaveTextContent("800");
    expect(screen.getByTestId("table-rate-option-rate-exp")).toHaveTextContent("Express");
  });

  it("binds the pick to the cart and dispatches a quote refresh", async () => {
    const fetchMock = stubFetch();
    const onRefresh = vi.fn();
    const onSelected = vi.fn();
    window.addEventListener("siro:checkout-quote-refresh", onRefresh);
    window.addEventListener("siro:shipping-rate-selected", onSelected);
    render(<TableRateShippingSlot locale="en" />);
    fireEvent.click(await screen.findByTestId("table-rate-option-rate-exp"));
    expect(await screen.findByTestId("table-rate-selected")).toHaveTextContent("Express");
    expect(screen.getByTestId("table-rate-selected")).toHaveTextContent("80,000");
    expect(onRefresh).toHaveBeenCalled();
    // The summary learns the picked rate + backend amount immediately.
    expect(onSelected).toHaveBeenCalled();
    const detail = (onSelected.mock.calls.at(-1)?.[0] as CustomEvent).detail;
    expect(detail).toEqual({ label: "Express", amount_minor: 80000, currency: "VND" });
    window.removeEventListener("siro:shipping-rate-selected", onSelected);
    const selectCall = fetchMock.mock.calls.find(([url]) =>
      new URL(String(url)).pathname.endsWith("/public/select"),
    );
    const body = JSON.parse(String(selectCall?.[1]?.body ?? "{}")) as Record<string, unknown>;
    expect(body.cart_id).toBe("cart-12345");
    expect(body.rate_id).toBe("rate-exp");
    expect(body.country).toBe("VN");
    window.removeEventListener("siro:checkout-quote-refresh", onRefresh);
  });

  it("shows the empty state when no rate applies", async () => {
    stubFetch([]);
    render(<TableRateShippingSlot locale="en" />);
    expect(await screen.findByTestId("table-rate-empty")).toBeInTheDocument();
  });

  it("surfaces an error with retry when loading fails", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => jsonResponse({ success: false }, 500)),
    );
    render(<TableRateShippingSlot locale="en" />);
    expect(await screen.findByTestId("table-rate-error")).toBeInTheDocument();
    expect(screen.getByTestId("table-rate-retry")).toBeInTheDocument();
  });


  it("defaults the destination from locale/currency, not hard-coded VN", async () => {
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "de");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "EUR");
    const fetchMock = stubFetch();
    render(<TableRateShippingSlot locale="de" />);
    const country = await screen.findByTestId("table-rate-country");
    expect(country).toHaveValue("DE");
    const ratesCall = fetchMock.mock.calls.find(([url]) =>
      new URL(String(url)).pathname.endsWith("/public/rates"),
    );
    expect(new URL(String(ratesCall?.[0])).searchParams.get("country")).toBe("DE");
  });

  it("uses the checkout address, shows fallback instead of Selected, and syncs on address change", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(String(input));
      const country = url.searchParams.get("country") ?? "";
      const inVietnam = country === "VN";
      return jsonResponse({
        success: true,
        data: {
          enabled: true,
          currency: "VND",
          country,
          region: url.searchParams.get("region") ?? "",
          subtotal_minor: 100000,
          weight_g: 800,
          item_count: 1,
          // Express was picked for VN; for US it does not apply and
          // the backend would fall back to Standard.
          rates: RATES.map((rate) => ({
            ...rate,
            selected: inVietnam && rate.rate_id === "rate-exp",
          })),
          selection: { rate_id: "rate-exp", amount_minor: 80000, currency: "VND" },
        },
      });
    });
    vi.stubGlobal("fetch", fetchMock);
    const onSelected = vi.fn();
    window.addEventListener("siro:shipping-rate-selected", onSelected);
    const checkoutData = (destinationCountry: string, destinationRegion: string) => ({
      checkoutDestination: true,
      destinationCountry,
      destinationRegion,
      cartId: "cart-12345",
      cartSubtotalMinor: 100000,
      lineQuantities: [1],
    });
    const { rerender } = render(
      <TableRateShippingSlot locale="en" data={checkoutData("US", "California")} />,
    );
    // No duplicate destination form on checkout.
    expect(await screen.findByTestId("table-rate-destination")).toHaveTextContent("US");
    expect(screen.getByTestId("table-rate-destination")).toHaveTextContent("California");
    expect(screen.queryByTestId("table-rate-country")).not.toBeInTheDocument();
    // Fallback is named; the stale pick is not shown as Selected and
    // the summary announcement is cleared.
    expect(await screen.findByTestId("table-rate-fallback")).toHaveTextContent("Standard");
    expect(screen.queryByTestId("table-rate-selected")).not.toBeInTheDocument();
    const cleared = onSelected.mock.calls.some(
      (call) => (call[0] as CustomEvent).detail === null,
    );
    expect(cleared).toBe(true);

    // Address changes back to where Express applies: selection syncs.
    rerender(<TableRateShippingSlot locale="en" data={checkoutData("VN", "Ha Noi")} />);
    expect(await screen.findByTestId("table-rate-selected", {}, { timeout: 3000 })).toHaveTextContent("Express");
    expect(screen.queryByTestId("table-rate-fallback")).not.toBeInTheDocument();
    const countries = fetchMock.mock.calls.map(([url]) =>
      new URL(String(url)).searchParams.get("country"),
    );
    expect(countries).toContain("US");
    expect(countries).toContain("VN");
    window.removeEventListener("siro:shipping-rate-selected", onSelected);
  });

  it("re-loads rates when the cart fingerprint changes", async () => {
    const fetchMock = stubFetch();
    const data = (cartSubtotalMinor: number) => ({
      checkoutDestination: true,
      destinationCountry: "VN",
      destinationRegion: "Ha Noi",
      cartId: "cart-12345",
      cartSubtotalMinor,
      lineQuantities: [1],
    });
    const { rerender } = render(<TableRateShippingSlot locale="en" data={data(100000)} />);
    await screen.findByTestId("table-rate-option-rate-std");
    const before = fetchMock.mock.calls.length;
    rerender(<TableRateShippingSlot locale="en" data={data(200000)} />);
    await vi.waitFor(() => expect(fetchMock.mock.calls.length).toBeGreaterThan(before), {
      timeout: 3000,
    });
    expect(await screen.findByTestId("table-rate-option-rate-std")).toBeInTheDocument();
  });

  it("invalidates the shown selection when the manual destination is edited", async () => {
    stubFetch();
    render(<TableRateShippingSlot locale="en" />);
    fireEvent.click(await screen.findByTestId("table-rate-option-rate-exp"));
    expect(await screen.findByTestId("table-rate-selected")).toHaveTextContent("Express");
    fireEvent.change(screen.getByTestId("table-rate-country"), { target: { value: "US" } });
    expect(screen.queryByTestId("table-rate-selected")).not.toBeInTheDocument();
    expect(screen.queryByTestId("table-rate-option-rate-exp")).not.toBeInTheDocument();
  });

  it("has tableRate copy in all five locales", () => {
    for (const locale of [en, viLocale, de, ja, zh]) {
      expect(Object.keys(locale.tableRate).sort()).toEqual(Object.keys(en.tableRate).sort());
      for (const value of Object.values(locale.tableRate)) {
        expect(value.length).toBeGreaterThan(0);
      }
    }
  });
});
