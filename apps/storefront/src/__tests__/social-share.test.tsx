import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { SocialShare } from "@/plugins/social-share";

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

const ENABLED = {
  success: true,
  data: { enabled: true, networks: ["facebook", "x", "whatsapp", "telegram", "email", "copy"], label: "Share this product" },
};

function renderShare(props: { scope?: string; locale?: string } = {}) {
  return render(<SocialShare scope={props.scope} locale={props.locale} />);
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "store-1");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "web");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "en");
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "VND");
  window.history.replaceState({}, "", "/product/linen-shirt");
  document.title = "Linen camp shirt";
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("SocialShare", () => {
  it("renders share links for every network with correct hrefs", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(ENABLED)));
    renderShare();
    const nav = await screen.findByTestId("social-share");
    expect(nav).toHaveAttribute("aria-label", "Share this product");
    const pageUrl = encodeURIComponent("http://localhost:3000/product/linen-shirt");
    expect(screen.getByRole("link", { name: /Facebook/ })).toHaveAttribute("href", `https://www.facebook.com/sharer/sharer.php?u=${pageUrl}`);
    expect(screen.getByRole("link", { name: /^Share this product: X/ })).toHaveAttribute("href", `https://twitter.com/intent/tweet?url=${pageUrl}&text=${encodeURIComponent("Linen camp shirt")}`);
    expect(screen.getByRole("link", { name: /WhatsApp/ })).toHaveAttribute("href", expect.stringContaining("https://wa.me/?text="));
    expect(screen.getByRole("link", { name: /Telegram/ })).toHaveAttribute("href", expect.stringContaining("https://t.me/share/url?url="));
    const email = screen.getByRole("link", { name: /Email/ });
    expect(email).toHaveAttribute("href", `mailto:?subject=${encodeURIComponent("Linen camp shirt")}&body=${pageUrl}`);
    expect(email).not.toHaveAttribute("target");
    expect(screen.getByRole("button", { name: /Copy link/ })).toBeInTheDocument();
  });

  it("falls back to the config label as the shared title when the page has no title", async () => {
    document.title = "   ";
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(ENABLED)));
    renderShare();
    const x = await screen.findByRole("link", { name: /^Share this product: X/ });
    expect(x).toHaveAttribute("href", expect.stringContaining(encodeURIComponent("Share this product")));
  });

  it("reads the payload from a nested data envelope and dedupes networks", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse({ data: { enabled: true, networks: ["facebook", "facebook", "bogus", "copy", 42], label: "  Share it  " } }));
    vi.stubGlobal("fetch", fetchMock);
    renderShare();
    await screen.findByTestId("social-share");
    expect(screen.getByRole("link", { name: /Facebook/ })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: /Copy link/ })).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: /X$/ })).not.toBeInTheDocument();
    const headers = new Headers(fetchMock.mock.calls[0]?.[1]?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
    expect(new URL(String(fetchMock.mock.calls[0]?.[0])).pathname).toBe("/api/ext/siro/social-share/public");
  });

  it("uses env scope defaults when no scope or locale props are given", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(ENABLED));
    vi.stubGlobal("fetch", fetchMock);
    renderShare({ scope: "  ", locale: "" });
    await screen.findByTestId("social-share");
    const headers = new Headers(fetchMock.mock.calls[0]?.[1]?.headers as HeadersInit);
    expect(headers.get("X-Store-Id")).toBe("store-1");
    expect(headers.get("X-Locale")).toBe("en");
  });

  it("hides itself when the config is disabled", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: { enabled: false, networks: ["facebook"] } })));
    const { container } = renderShare();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("hides itself when no networks are configured", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: { enabled: true, networks: [] } })));
    const { container } = renderShare();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("hides itself when the payload is not a record", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse("nope")));
    const { container } = renderShare();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("hides itself when the request fails", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(null, 500)));
    const { container } = renderShare();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("hides itself when the request rejects", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => { throw new TypeError("offline"); }));
    const { container } = renderShare();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("uses the default label when none is configured", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: { enabled: true, networks: ["facebook"] } })));
    renderShare();
    const nav = await screen.findByTestId("social-share");
    expect(nav).toHaveAttribute("aria-label", "Share this product");
  });

  it("copies the link via the clipboard and shows feedback, then clears it", async () => {
    const writeText = vi.fn(async () => undefined);
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(ENABLED)));
    renderShare();
    const copyButton = await screen.findByRole("button", { name: /Copy link/ });
    fireEvent.click(copyButton);
    expect(await screen.findByRole("status")).toHaveTextContent("Link copied");
    expect(writeText).toHaveBeenCalledWith("http://localhost:3000/product/linen-shirt");
    await waitFor(() => expect(screen.queryByRole("status")).not.toBeInTheDocument(), { timeout: 4000 });
  });

  it("shows a copy error when the clipboard write rejects", async () => {
    const writeText = vi.fn(async () => { throw new Error("denied"); });
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(ENABLED)));
    renderShare();
    fireEvent.click(await screen.findByRole("button", { name: /Copy link/ }));
    expect(await screen.findByRole("status")).toHaveTextContent("Copy failed");
  });

  it("falls back to execCommand when the clipboard API is missing", async () => {
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: undefined });
    const execCommand = vi.fn(() => true);
    document.execCommand = execCommand;
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(ENABLED)));
    renderShare();
    fireEvent.click(await screen.findByRole("button", { name: /Copy link/ }));
    expect(await screen.findByRole("status")).toHaveTextContent("Link copied");
    expect(execCommand).toHaveBeenCalledWith("copy");
  });

  it("shows a copy error when the execCommand fallback fails", async () => {
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: undefined });
    document.execCommand = vi.fn(() => false);
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(ENABLED)));
    renderShare();
    fireEvent.click(await screen.findByRole("button", { name: /Copy link/ }));
    expect(await screen.findByRole("status")).toHaveTextContent("Copy failed");
  });

  it("aborts the config request on unmount without crashing", async () => {
    let rejectFetch!: (reason: unknown) => void;
    const fetchMock = vi.fn((_input: RequestInfo | URL, _init?: RequestInit) => new Promise<Response>((_resolve, reject) => { rejectFetch = reject; }));
    vi.stubGlobal("fetch", fetchMock);
    const { unmount } = renderShare();
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const signal = fetchMock.mock.calls[0]?.[1]?.signal as AbortSignal;
    unmount();
    expect(signal.aborted).toBe(true);
    rejectFetch(new DOMException("aborted", "AbortError"));
    await new Promise((resolve) => setTimeout(resolve, 10));
  });
});
