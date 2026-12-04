import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { WishlistSharePanel, WishlistSharedView } from "@/plugins/wishlist-sharing";
import {
  clearStoredShareLink,
  readStoredShareLink,
  storeShareLink,
} from "@/plugins/wishlist-sharing/api";
import { catalog } from "@/services/catalog";
import { getCustomerAccessToken } from "@/services/customer";
import type { Product } from "@/types";

vi.mock("next/link", () => ({
  default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => (
    <a {...props} href={props.href}>{children}</a>
  ),
}));

vi.mock("@/services/customer", () => ({ getCustomerAccessToken: vi.fn() }));
vi.mock("@/services/catalog", () => ({ catalog: vi.fn() }));

const mockAccessToken = vi.mocked(getCustomerAccessToken);
const mockCatalog = vi.mocked(catalog);

const TOKEN = "a".repeat(64);
const LINK = `/?wishlist-share=${TOKEN}`;
const SHARE_LINK = `https://shop.test/?wishlist-share=${TOKEN}`;

function apiProduct(slug: string, overrides: Partial<Product> = {}): Product {
  return {
    id: `p-${slug}`,
    name: `Product ${slug}`,
    slug,
    status: "active",
    productType: "simple",
    capability: "available",
    category: "collection",
    categoryName: "Collection",
    description: "",
    price: 12000,
    currency: "USD",
    image: `/${slug}.svg`,
    imageAlt: `Product ${slug}`,
    rating: 4.5,
    reviewCount: 3,
    tags: [],
    defaultVariantId: `v-${slug}`,
    variantOptions: [{ variantId: `v-${slug}`, options: {}, price: 12000, stock: 5 }],
    ...overrides,
  } as Product;
}

function shareState(overrides: Record<string, unknown> = {}) {
  return {
    id: "sh-1",
    visibility: "link_only",
    has_token: true,
    message: "Birthday list",
    expires_at: null,
    views_count: 3,
    added_count: 0,
    added_lines: 0,
    status: "active",
    ...overrides,
  };
}

function mineResponse(overrides: Record<string, unknown> = {}) {
  return {
    success: true,
    data: {
      share: null,
      settings: { enabled: true, default_expiry_days: null, message_max_length: 280 },
      link: null,
      ...overrides,
    },
  };
}

function sharedResponse(items: Record<string, unknown>[], message: string | null = null) {
  return { success: true, data: { message, items, views_count: 1 } };
}

describe("wishlist sharing coverage gaps", () => {
  const fetchMock = vi.fn();
  const clipboardWrite = vi.fn().mockResolvedValue(undefined);

  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
    window.history.pushState({}, "", "/");
    mockAccessToken.mockReturnValue("customer-token");
    mockCatalog.mockReturnValue({ getProduct: vi.fn() } as never);
    fetchMock.mockReset();
    fetchMock.mockImplementation(async () => ({
      ok: false,
      status: 404,
      headers: new Headers(),
      json: async () => ({}),
    }));
    vi.stubGlobal("fetch", fetchMock);
    Object.assign(navigator, { clipboard: { writeText: clipboardWrite }, share: undefined });
  });

  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    window.history.pushState({}, "", "/");
  });

  function catalogAdapter() {
    return mockCatalog() as unknown as { getProduct: ReturnType<typeof vi.fn> };
  }

  function mineFetch(impl: (url: string, init?: RequestInit) => Promise<unknown>) {
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => impl(url, init));
  }

  async function renderPanelWithShare(expiresAt: string | null, fetchImpl?: (url: string, init?: RequestInit) => Promise<unknown>) {
    mineFetch(async (url, init) => {
      if (fetchImpl) {
        const handled = await fetchImpl(url, init);
        if (handled !== undefined) return handled;
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/mine")) {
        return { ok: true, headers: new Headers(), json: async () => mineResponse({ share: shareState({ expires_at: expiresAt }), link: SHARE_LINK }) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    render(<WishlistSharePanel />);
    await screen.findByLabelText("Share link");
    return screen.getByLabelText("Link expires") as HTMLSelectElement;
  }

  it.each([
    ["7 days", new Date(Date.now() + 7 * 86400000).toISOString(), "7"],
    ["30 days", new Date(Date.now() + 30 * 86400000).toISOString(), "30"],
    ["90 days", new Date(Date.now() + 90 * 86400000).toISOString(), "90"],
    ["45 days (no bucket)", new Date(Date.now() + 45 * 86400000).toISOString(), "none"],
    ["invalid date", "not-a-date", "none"],
    ["no expiry", null, "none"],
  ])("maps the expiry date to the select value: %s", async (_label, expiresAt, expected) => {
    const select = await renderPanelWithShare(expiresAt);
    expect(select.value).toBe(expected);
  });

  it("shows the load error and retries successfully", async () => {
    let calls = 0;
    mineFetch(async (url) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/mine")) {
        calls += 1;
        if (calls === 1) return { ok: false, status: 500, headers: new Headers(), json: async () => ({}) };
        return { ok: true, headers: new Headers(), json: async () => mineResponse({ share: shareState(), link: SHARE_LINK }) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    render(<WishlistSharePanel />);
    expect(await screen.findByRole("alert")).toHaveTextContent("We could not load your sharing settings.");
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await screen.findByLabelText("Share link");
    expect(calls).toBe(2);
  });

  it("reports a generic error when enabling sharing fails", async () => {
    mineFetch(async (url, init) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/mine") && init?.method === "PUT") {
        return { ok: false, status: 500, headers: new Headers(), json: async () => ({}) };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/mine")) {
        return { ok: true, headers: new Headers(), json: async () => mineResponse() };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    render(<WishlistSharePanel />);
    fireEvent.click(await screen.findByRole("button", { name: "Turn on sharing" }));
    expect(await screen.findByRole("status")).toHaveTextContent("Something went wrong. Try again.");
  });

  it("falls back to execCommand when the clipboard write rejects", async () => {
    clipboardWrite.mockRejectedValueOnce(new Error("denied"));
    const execCommand = vi.fn(() => true);
    document.execCommand = execCommand;
    await renderPanelWithShare(null);
    fireEvent.click(screen.getByRole("button", { name: "Copy link" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Link copied"));
    expect(execCommand).toHaveBeenCalledWith("copy");
  });

  it("reports a share failure when both clipboard paths fail", async () => {
    clipboardWrite.mockRejectedValueOnce(new Error("denied"));
    document.execCommand = vi.fn(() => false);
    await renderPanelWithShare(null);
    fireEvent.click(screen.getByRole("button", { name: "Copy link" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Sharing did not work — copy the link instead."));
  });

  it("reports a share failure when the execCommand fallback throws", async () => {
    clipboardWrite.mockRejectedValueOnce(new Error("denied"));
    document.execCommand = vi.fn(() => { throw new Error("no selection"); });
    await renderPanelWithShare(null);
    fireEvent.click(screen.getByRole("button", { name: "Copy link" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Sharing did not work — copy the link instead."));
  });

  it("uses the native share sheet when available and reports its failure", async () => {
    const share = vi.fn().mockResolvedValue(undefined);
    Object.assign(navigator, { share });
    await renderPanelWithShare(null);
    fireEvent.click(screen.getByRole("button", { name: "Share" }));
    await waitFor(() => expect(share).toHaveBeenCalledWith({ url: SHARE_LINK, title: "Share your wishlist" }));

    share.mockRejectedValueOnce(new Error("aborted"));
    fireEvent.click(screen.getByRole("button", { name: "Share" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Sharing did not work — copy the link instead."));
  });

  it("falls back to copying when the native share sheet is absent", async () => {
    Object.assign(navigator, { share: undefined });
    await renderPanelWithShare(null);
    fireEvent.click(screen.getByRole("button", { name: "Share" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Link copied"));
    expect(clipboardWrite).toHaveBeenCalledWith(SHARE_LINK);
  });

  it("saves a message, then clears the saved indicator on edit", async () => {
    const puts: unknown[] = [];
    const renderWithPuts = async () => renderPanelWithShare(null, async (url, init) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/mine") && init?.method === "PUT") {
        puts.push(JSON.parse(String(init.body)));
        return { ok: true, headers: new Headers(), json: async () => mineResponse({ share: shareState({ message: "New message" }), link: SHARE_LINK }) };
      }
      return undefined;
    });
    await renderWithPuts();
    const message = screen.getByLabelText("Message for recipients") as HTMLTextAreaElement;
    fireEvent.change(message, { target: { value: "New message" } });
    fireEvent.click(screen.getByRole("button", { name: "Save message" }));
    expect(await screen.findByText("Message saved.")).toBeInTheDocument();
    expect(puts).toEqual([{ message: "New message" }]);
    fireEvent.change(message, { target: { value: "Edited" } });
    expect(screen.queryByText("Message saved.")).not.toBeInTheDocument();
  });

  it("updates the expiry from the select, including clearing it", async () => {
    const puts: unknown[] = [];
    const select = await renderPanelWithShare(
      new Date(Date.now() + 7 * 86400000).toISOString(),
      async (url, init) => {
        if (url.includes("/api/ext/siro/wishlist-sharing/mine") && init?.method === "PUT") {
          puts.push(JSON.parse(String(init.body)));
          const body = JSON.parse(String(init.body)) as { expiry_days?: number | null };
          const expires = body.expiry_days === null ? null : new Date(Date.now() + (body.expiry_days ?? 0) * 86400000).toISOString();
          return { ok: true, headers: new Headers(), json: async () => mineResponse({ share: shareState({ expires_at: expires }), link: SHARE_LINK }) };
        }
        return undefined;
      },
    );
    expect(select.value).toBe("7");
    fireEvent.change(select, { target: { value: "30" } });
    await waitFor(() => expect(puts).toEqual([{ expiry_days: 30 }]));
    await waitFor(() => expect((screen.getByLabelText("Link expires") as HTMLSelectElement).value).toBe("30"));
    fireEvent.change(screen.getByLabelText("Link expires"), { target: { value: "none" } });
    await waitFor(() => expect(puts).toEqual([{ expiry_days: 30 }, { expiry_days: null }]));
  });

  it("cancels regenerate and revoke confirms without calling the API", async () => {
    await renderPanelWithShare(null);
    fireEvent.click(screen.getByRole("button", { name: "Get a new link" }));
    expect(screen.getByText(/The old link will stop working/)).toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: "Cancel" })[0]!);
    expect(screen.queryByText(/The old link will stop working/)).not.toBeInTheDocument();
    expect(fetchMock.mock.calls.filter(([, init]) => init?.method === "POST")).toHaveLength(0);

    fireEvent.click(screen.getByRole("button", { name: "Revoke link" }));
    expect(screen.getByText(/The link will stop working/)).toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: "Cancel" })[0]!);
    expect(screen.queryByText(/The link will stop working/)).not.toBeInTheDocument();
    expect(fetchMock.mock.calls.filter(([, init]) => init?.method === "POST")).toHaveLength(0);
  });

  it("shows the views count while sharing is on", async () => {
    await renderPanelWithShare(null);
    expect(screen.getByText("3 views")).toBeInTheDocument();
  });

  it("marks a row unavailable when the catalog lookup throws", async () => {
    window.history.pushState({}, "", LINK);
    const items = [{ product_id: "p-one", slug: "boom", variant_id: null, added_at: null }];
    mineFetch(async (url) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockRejectedValue(new Error("catalog down"));
    render(<WishlistSharedView />);
    expect(await screen.findByText("No longer available")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Add all to cart" })).not.toBeInTheDocument();
  });

  it("marks rows variant-unavailable when no variant can be resolved", async () => {
    window.history.pushState({}, "", LINK);
    const items = [
      { product_id: "p-one", slug: "plain", variant_id: "v-missing", added_at: null },
      { product_id: "p-two", slug: "plain-two", variant_id: null, added_at: null },
    ];
    mineFetch(async (url) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) =>
      apiProduct(slug, { defaultVariantId: undefined, variantOptions: [] }),
    );
    render(<WishlistSharedView />);
    await screen.findByText("Product plain");
    expect(screen.getAllByText("Variant no longer available")).toHaveLength(2);
  });

  it("shows Details unavailable when the price cannot be formatted", async () => {
    window.history.pushState({}, "", LINK);
    const items = [{ product_id: "p-one", slug: "odd", variant_id: "v-odd", added_at: null }];
    mineFetch(async (url) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockResolvedValue(apiProduct("odd", { price: 12000, currency: "" }));
    render(<WishlistSharedView />);
    await screen.findByText("Product odd");
    expect(screen.getByText("Details unavailable")).toBeInTheDocument();
  });

  it("closes the shared view on Escape and strips the parameter", async () => {
    window.history.pushState({}, "", LINK);
    const heading = document.createElement("h1");
    heading.textContent = "Store";
    document.body.appendChild(heading);
    mineFetch(async (url) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse([{ product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null }]) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockResolvedValue(apiProduct("linen-overshirt"));
    const { container } = render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(container).toBeEmptyDOMElement());
    expect(window.location.search).not.toContain("wishlist-share");
  });

  it("reports add-all skips and swallows a failed conversion beacon", async () => {
    window.history.pushState({}, "", LINK);
    const items = [
      { product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null },
      { product_id: "p-gone", slug: null, variant_id: null, added_at: null },
    ];
    mineFetch(async (url: string, init?: RequestInit) => {
      if (url === "/cart/add") {
        return { ok: true, url: "http://127.0.0.1:3006/cart?added=1", headers: new Headers(), json: async () => ({}) };
      }
      if (url.includes("/converted")) {
        return { ok: false, status: 500, headers: new Headers(), json: async () => ({}) };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) => apiProduct(slug));
    render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    fireEvent.click(screen.getByRole("button", { name: "Add all to cart" }));
    await waitFor(() => expect(screen.getByText("Added 1 of 2 to your cart")).toBeInTheDocument());
    expect(screen.getByText("p-gone — No longer available")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Open cart" })).toHaveAttribute("href", "/cart");
  });

  it("classifies a failed cart add as skipped", async () => {
    window.history.pushState({}, "", LINK);
    const items = [{ product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null }];
    mineFetch(async (url: string) => {
      if (url === "/cart/add") throw new TypeError("offline");
      if (url.includes("/converted")) {
        return { ok: true, headers: new Headers(), json: async () => ({ success: true, data: {} }) };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) => apiProduct(slug));
    render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    fireEvent.click(screen.getByRole("button", { name: "Add all to cart" }));
    await waitFor(() => expect(screen.getByText("Added 0 of 1 to your cart")).toBeInTheDocument());
    expect(screen.getByText(/Could not be added/)).toBeInTheDocument();
  });
});

describe("wishlist-sharing api storage helpers", () => {
  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    window.localStorage.clear();
  });

  it("returns null when localStorage cannot be read", () => {
    // NOTE: vi.spyOn(window.localStorage, "getItem") silently no-ops in this
    // jsdom setup (getItem lives on the Storage prototype behind a getter),
    // so the whole storage object is stubbed instead.
    const calls: string[] = [];
    vi.stubGlobal("localStorage", {
      getItem: (key: string) => {
        calls.push(key);
        throw new Error("denied");
      },
      setItem: () => {
        throw new Error("denied");
      },
      removeItem: () => {
        throw new Error("denied");
      },
      clear: () => undefined,
      length: 0,
      key: () => null,
    });
    expect(readStoredShareLink()).toBeNull();
    expect(calls).toContain("sirocommerce:wishlist-share-link");
  });

  it("swallows localStorage write and remove failures", () => {
    vi.stubGlobal("localStorage", {
      getItem: () => null,
      setItem: () => {
        throw new Error("denied");
      },
      removeItem: () => {
        throw new Error("denied");
      },
      clear: () => undefined,
      length: 0,
      key: () => null,
    });
    expect(() => storeShareLink(SHARE_LINK)).not.toThrow();
    expect(() => clearStoredShareLink()).not.toThrow();
  });
});
