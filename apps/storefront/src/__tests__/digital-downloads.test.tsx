import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { DigitalDownloadsAccount } from "@/plugins/digital-downloads";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const FOUND = {
  success: true,
  data: {
    entitlements: [
      {
        id: "ent-1",
        asset_name: "Ebook PDF",
        order_number: "SC-100",
        state: "active",
        download_limit: 5,
        download_count: 2,
        downloads_remaining: 3,
        expires_at: "2027-01-05 00:00:00",
        download_url: "/api/ext/siro/digital-downloads/download/abc.def",
        token_expires_at: "2027-01-05 00:00:00",
      },
      {
        id: "ent-2",
        asset_name: "Old template",
        order_number: "SC-100",
        state: "exhausted",
        download_limit: 1,
        download_count: 1,
        downloads_remaining: 0,
        expires_at: null,
        download_url: null,
        token_expires_at: null,
      },
    ],
  },
};

function submitLookup() {
  fireEvent.change(screen.getByTestId("digital-downloads-order-number"), { target: { value: "SC-100" } });
  fireEvent.change(screen.getByTestId("digital-downloads-email"), { target: { value: "buyer@example.com" } });
  fireEvent.submit(screen.getByTestId("digital-downloads-form"));
}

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

describe("DigitalDownloadsAccount", () => {
  it("looks up by order number + email and renders signed download links", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(FOUND));
    vi.stubGlobal("fetch", fetchMock);
    render(<DigitalDownloadsAccount locale="en" />);
    expect(screen.getByTestId("digital-downloads-account")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();

    submitLookup();

    const results = await screen.findByTestId("digital-downloads-results");
    expect(results).toHaveTextContent("Ebook PDF");
    expect(results).toHaveTextContent("3 downloads left");
    expect(results).toHaveTextContent("Download limit reached");
    const link = screen.getByTestId("digital-downloads-download");
    expect(link).toHaveAttribute("href", "https://commerce.test/api/ext/siro/digital-downloads/download/abc.def");

    const [url, init] = fetchMock.mock.calls[0] ?? [];
    expect(new URL(String(url)).pathname).toBe("/api/ext/siro/digital-downloads/lookup");
    expect(init?.method).toBe("POST");
    expect(JSON.parse(String(init?.body))).toEqual({ order_number: "SC-100", email: "buyer@example.com" });
    const headers = new Headers(init?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
    expect(headers.get("Idempotency-Key")).toBeTruthy();
  });

  it("shows the empty state when nothing matches", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: { entitlements: [] } })));
    render(<DigitalDownloadsAccount locale="en" />);
    submitLookup();
    expect(await screen.findByTestId("digital-downloads-empty")).toHaveTextContent(
      "No downloads found for that order number and email.",
    );
  });

  it("shows a localized error when the lookup fails", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 500)));
    render(<DigitalDownloadsAccount locale="en" />);
    submitLookup();
    expect(await screen.findByTestId("digital-downloads-error")).toHaveTextContent(
      "We could not look up your downloads. Please try again.",
    );
  });
});
