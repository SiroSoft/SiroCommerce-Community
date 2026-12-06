import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { StoreLocatorFooter, parseStoreLocations } from "@/plugins/store-locator";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const LOCATIONS = {
  success: true,
  data: [
    { id: "s1", name: "Downtown", address: "12 Le Loi", city: "Ho Chi Minh City", phone: "090 123 4567", hours: "9:00-21:00", latitude: 10.7769, longitude: 106.7009 },
    { id: "s2", name: "Uptown", address: "88 Nguyen Trai", city: "", phone: null, hours: null, latitude: null, longitude: null },
  ],
};

function renderLocator(props: { scope?: string; locale?: string } = {}) {
  return render(<StoreLocatorFooter scope={props.scope} locale={props.locale} />);
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("parseStoreLocations", () => {
  it("parses a bare array and a data envelope", () => {
    expect(parseStoreLocations(LOCATIONS.data)).toHaveLength(2);
    expect(parseStoreLocations(LOCATIONS)).toHaveLength(2);
    expect(parseStoreLocations({ data: [LOCATIONS.data[0]] })).toEqual([{
      id: "s1", name: "Downtown", address: "12 Le Loi", city: "Ho Chi Minh City",
      phone: "090 123 4567", hours: "9:00-21:00", latitude: 10.7769, longitude: 106.7009,
    }]);
  });

  it("returns [] for non-list payloads", () => {
    expect(parseStoreLocations(null)).toEqual([]);
    expect(parseStoreLocations("nope")).toEqual([]);
    expect(parseStoreLocations({ data: "nope" })).toEqual([]);
    expect(parseStoreLocations({})).toEqual([]);
  });

  it("drops entries missing id, name or address and coerces numbers", () => {
    const parsed = parseStoreLocations([
      { id: "a", name: "A", address: "1 St", city: "  ", phone: "", hours: " ", latitude: "10.5", longitude: "106.2" },
      { id: "", name: "B", address: "2 St" },
      { id: "c", name: "", address: "3 St" },
      { id: "d", name: "D", address: "" },
      { id: "e", name: "E", address: "5 St", latitude: "not-a-number", longitude: Infinity },
      null,
      "text",
      42,
    ]);
    expect(parsed).toEqual([
      { id: "a", name: "A", address: "1 St", city: "", phone: null, hours: null, latitude: 10.5, longitude: 106.2 },
      { id: "e", name: "E", address: "5 St", city: "", phone: null, hours: null, latitude: null, longitude: null },
    ]);
  });
});

describe("StoreLocatorFooter", () => {
  it("renders nothing while loading and when the list is empty", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: [] })));
    const { container } = renderLocator();
    expect(container).toBeEmptyDOMElement();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("renders nothing when the request fails or rejects", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(null, 500)));
    const { container } = renderLocator();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();

    const secondFetch = vi.fn(async () => { throw new TypeError("offline"); });
    vi.stubGlobal("fetch", secondFetch);
    const second = renderLocator();
    await waitFor(() => expect(secondFetch).toHaveBeenCalledTimes(1));
    expect(second.container).toBeEmptyDOMElement();
  });

  it("sends scope headers and trims the configured base", async () => {
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test/");
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(LOCATIONS));
    vi.stubGlobal("fetch", fetchMock);
    renderLocator({ scope: "  ", locale: "vi" });
    await screen.findByTestId("store-locator-trigger");
    expect(String(fetchMock.mock.calls[0]?.[0])).toBe("https://commerce.test/api/ext/siro/store-locator/public");
    const headers = new Headers(fetchMock.mock.calls[0]?.[1]?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
    expect(headers.get("X-Locale")).toBe("vi");
    expect(headers.get("X-Currency")).toBe("USD");
  });

  it("lists stores with phone, hours and a map link, and opens the dialog", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(LOCATIONS)));
    renderLocator();
    const trigger = await screen.findByTestId("store-locator-trigger");
    expect(trigger).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(trigger);
    const dialog = await screen.findByTestId("store-locator-dialog");
    expect(dialog).toHaveAttribute("aria-modal", "true");
    expect(screen.getByText("Downtown")).toBeInTheDocument();
    expect(screen.getByText("12 Le Loi")).toBeInTheDocument();
    expect(screen.getByText("Ho Chi Minh City")).toBeInTheDocument();
    const phone = screen.getByRole("link", { name: "090 123 4567" });
    expect(phone).toHaveAttribute("href", "tel:0901234567");
    expect(screen.getByText("9:00-21:00")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "View on map" })).toHaveAttribute(
      "href",
      "https://www.google.com/maps?q=10.7769,106.7009",
    );
    expect(screen.getByText("Uptown")).toBeInTheDocument();
    expect(screen.queryAllByRole("link", { name: "View on map" })).toHaveLength(1);
  });

  it("focuses the close button when the dialog opens", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(LOCATIONS)));
    renderLocator();
    fireEvent.click(await screen.findByTestId("store-locator-trigger"));
    await screen.findByTestId("store-locator-dialog");
    expect(screen.getByTestId("store-locator-close")).toHaveFocus();
  });

  it("closes with the close button and returns focus to the trigger", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(LOCATIONS)));
    renderLocator();
    fireEvent.click(await screen.findByTestId("store-locator-trigger"));
    await screen.findByTestId("store-locator-dialog");
    fireEvent.click(screen.getByTestId("store-locator-close"));
    await waitFor(() => expect(screen.queryByTestId("store-locator-dialog")).not.toBeInTheDocument());
    expect(screen.getByTestId("store-locator-trigger")).toHaveFocus();
  });

  it("closes when the overlay itself is clicked, but not when dialog content is clicked", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(LOCATIONS)));
    renderLocator();
    fireEvent.click(await screen.findByTestId("store-locator-trigger"));
    const dialog = await screen.findByTestId("store-locator-dialog");
    const overlay = dialog.parentElement!;
    fireEvent.click(dialog);
    expect(screen.getByTestId("store-locator-dialog")).toBeInTheDocument();
    fireEvent.click(overlay);
    await waitFor(() => expect(screen.queryByTestId("store-locator-dialog")).not.toBeInTheDocument());
  });

  it("closes on Escape and returns focus to the trigger", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(LOCATIONS)));
    renderLocator();
    fireEvent.click(await screen.findByTestId("store-locator-trigger"));
    await screen.findByTestId("store-locator-dialog");
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByTestId("store-locator-dialog")).not.toBeInTheDocument());
    expect(screen.getByTestId("store-locator-trigger")).toHaveFocus();
  });

  it("ignores non-Escape keys while the dialog is open", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(LOCATIONS)));
    renderLocator();
    fireEvent.click(await screen.findByTestId("store-locator-trigger"));
    await screen.findByTestId("store-locator-dialog");
    fireEvent.keyDown(document, { key: "Enter" });
    expect(screen.getByTestId("store-locator-dialog")).toBeInTheDocument();
  });

  it("aborts the locations request on unmount", async () => {
    let rejectFetch!: (reason: unknown) => void;
    const fetchMock = vi.fn((_input: RequestInfo | URL, _init?: RequestInit) => new Promise<Response>((_resolve, reject) => { rejectFetch = reject; }));
    vi.stubGlobal("fetch", fetchMock);
    const { unmount } = renderLocator();
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const signal = fetchMock.mock.calls[0]?.[1]?.signal as AbortSignal;
    unmount();
    expect(signal.aborted).toBe(true);
    rejectFetch(new DOMException("aborted", "AbortError"));
    await new Promise((resolve) => setTimeout(resolve, 10));
  });
});
