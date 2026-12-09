import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { DeliverySlotsCheckout } from "@/plugins/delivery-slots";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const AVAILABILITY = {
  success: true,
  data: {
    enabled: true,
    timezone: "Asia/Ho_Chi_Minh",
    cutoff_hours: 2,
    booking_window_days: 7,
    hold_minutes: 30,
    require_slot: false,
    days: [
      {
        date: "2026-12-08",
        weekday: 2,
        blackout: false,
        blackout_reason: null,
        slots: [
          {
            window_id: "win-morning",
            label: "Morning",
            start_time: "09:00",
            end_time: "11:00",
            capacity: 5,
            booked: 2,
            remaining: 3,
            fee_minor: 30000,
            currency: "VND",
            available: true,
            unavailable_reason: null,
          },
          {
            window_id: "win-evening",
            label: "",
            start_time: "18:00",
            end_time: "20:00",
            capacity: 2,
            booked: 2,
            remaining: 0,
            fee_minor: 0,
            currency: "VND",
            available: false,
            unavailable_reason: "full",
          },
        ],
      },
      {
        date: "2026-12-09",
        weekday: 3,
        blackout: true,
        blackout_reason: "Holiday",
        slots: [
          {
            window_id: "win-next",
            label: "",
            start_time: "09:00",
            end_time: "11:00",
            capacity: 5,
            booked: 0,
            remaining: 5,
            fee_minor: 0,
            currency: "VND",
            available: false,
            unavailable_reason: "blackout",
          },
        ],
      },
    ],
  },
};

function stubFetch(selectStatus = 200) {
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = new URL(String(input));
    if (url.pathname.endsWith("/public/availability")) return jsonResponse(AVAILABILITY);
    if (url.pathname.endsWith("/public/selection")) {
      return jsonResponse({ success: true, data: { selection: null } });
    }
    if (url.pathname.endsWith("/public/select")) {
      if (selectStatus !== 200) {
        return jsonResponse(
          { success: false, message: "Delivery slot is fully booked" },
          selectStatus,
        );
      }
      const body = JSON.parse(String(init?.body ?? "{}")) as {
        date?: string;
        window_id?: string;
      };
      return jsonResponse({
        success: true,
        data: {
          selection: {
            id: "booking-1",
            window_id: body.window_id ?? "win-morning",
            slot_date: body.date ?? "2026-12-08",
            start_time: "09:00",
            end_time: "11:00",
            timezone: "Asia/Ho_Chi_Minh",
            fee_minor: 30000,
            currency: "VND",
            state: "held",
            expires_at: "2026-12-06 20:00:00",
          },
        },
      });
    }
    if (url.pathname.endsWith("/public/release")) {
      return jsonResponse({ success: true, data: { released: true } });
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

describe("DeliverySlotsCheckout", () => {
  it("renders days, slots with fee/remaining, timezone, and disabled full slot", async () => {
    stubFetch();
    render(<DeliverySlotsCheckout locale="en" />);

    expect(await screen.findByTestId("delivery-slots-checkout")).toHaveTextContent(
      "Delivery time",
    );
    expect(screen.getByTestId("delivery-slots-checkout")).toHaveTextContent(
      "All times in Asia/Ho_Chi_Minh",
    );
    const morning = screen.getByTestId("delivery-slots-slot-win-morning");
    expect(morning).toHaveTextContent("09:00–11:00");
    expect(morning).toHaveTextContent("3 places left");
    expect(morning).not.toBeDisabled();
    const evening = screen.getByTestId("delivery-slots-slot-win-evening");
    expect(evening).toHaveTextContent("Fully booked");
    expect(evening).toBeDisabled();
  });

  it("holds a seat on pick and shows the selection", async () => {
    const fetchMock = stubFetch();
    render(<DeliverySlotsCheckout locale="en" />);

    fireEvent.click(await screen.findByTestId("delivery-slots-slot-win-morning"));
    expect(await screen.findByTestId("delivery-slots-selected")).toHaveTextContent(
      "09:00–11:00",
    );
    const selectCall = fetchMock.mock.calls.find(([url]) =>
      new URL(String(url)).pathname.endsWith("/public/select"),
    );
    expect(selectCall).toBeDefined();
    const body = JSON.parse(String(selectCall?.[1]?.body ?? "{}")) as Record<
      string,
      unknown
    >;
    expect(body.cart_id).toBe("cart-12345");
    expect(body.date).toBe("2026-12-08");
    expect(body.window_id).toBe("win-morning");
  });

  it("shows blackout reason on the blackout day", async () => {
    stubFetch();
    render(<DeliverySlotsCheckout locale="en" />);

    fireEvent.click(await screen.findByTestId("delivery-slots-date-2026-12-09"));
    const slot = await screen.findByTestId("delivery-slots-slot-win-next");
    expect(slot).toHaveTextContent("Unavailable");
    expect(slot).toBeDisabled();
  });

  it("surfaces an error when the hold is refused", async () => {
    stubFetch(409);
    render(<DeliverySlotsCheckout locale="en" />);

    fireEvent.click(await screen.findByTestId("delivery-slots-slot-win-morning"));
    expect(await screen.findByTestId("delivery-slots-error")).toBeInTheDocument();
  });

  it("dispatches a quote-refresh event after holding a seat", async () => {
    stubFetch();
    const onRefresh = vi.fn();
    window.addEventListener("siro:checkout-quote-refresh", onRefresh);
    render(<DeliverySlotsCheckout locale="en" />);
    fireEvent.click(await screen.findByTestId("delivery-slots-slot-win-morning"));
    expect(await screen.findByTestId("delivery-slots-selected")).toBeInTheDocument();
    expect(onRefresh).toHaveBeenCalled();
    window.removeEventListener("siro:checkout-quote-refresh", onRefresh);
  });

  it("shows the empty state when enabled with no windows", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({
          success: true,
          data: { enabled: true, timezone: "UTC", require_slot: true, days: [] },
        }),
      ),
    );
    render(<DeliverySlotsCheckout locale="en" />);
    expect(await screen.findByTestId("delivery-slots-empty")).toHaveTextContent(
      "No delivery windows available.",
    );
  });

  it("shows a retryable error when availability fails to load", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () => jsonResponse({ success: false }, 500)),
    );
    render(<DeliverySlotsCheckout locale="en" />);
    expect(await screen.findByTestId("delivery-slots-load-error")).toBeInTheDocument();
    expect(screen.getByTestId("delivery-slots-retry")).toHaveTextContent("Retry");
  });

  it("renders nothing while disabled", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async () =>
        jsonResponse({
          success: true,
          data: { enabled: false, timezone: "UTC", days: [] },
        }),
      ),
    );
    render(<DeliverySlotsCheckout locale="en" />);
    await vi.waitFor(() => {
      expect(screen.queryByTestId("delivery-slots-checkout")).not.toBeInTheDocument();
    });
  });
});
