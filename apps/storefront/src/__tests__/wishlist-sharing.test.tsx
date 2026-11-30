import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { WishlistSharePanel, WishlistSharedView } from "@/plugins/wishlist-sharing";
import { addAllToCart, readShareTokenFromUrl } from "@/plugins/wishlist-sharing/api";
import { catalog } from "@/services/catalog";
import { getCustomerAccessToken } from "@/services/customer";
import type { Product } from "@/types";

vi.mock("next/link", () => ({
  default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => (
    <a {...props} href={props.href}>
      {children}
    </a>
  ),
}));

vi.mock("@/services/customer", () => ({ getCustomerAccessToken: vi.fn() }));
vi.mock("@/services/catalog", () => ({ catalog: vi.fn() }));

const mockAccessToken = vi.mocked(getCustomerAccessToken);
const mockCatalog = vi.mocked(catalog);

const TOKEN = "a".repeat(64);
const LINK = `/?wishlist-share=${TOKEN}`;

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

describe("wishlist sharing (siro/wishlist-sharing)", () => {
  const fetchMock = vi.fn();
  const clipboardWrite = vi.fn().mockResolvedValue(undefined);

  beforeEach(() => {
    vi.clearAllMocks();
    window.localStorage.clear();
    window.history.pushState({}, "", "/");
    mockAccessToken.mockReturnValue("");
    mockCatalog.mockReturnValue({ getProduct: vi.fn() } as never);
    fetchMock.mockReset();
    fetchMock.mockImplementation(async (url: string) => ({
      ok: false,
      status: 404,
      headers: new Headers(),
      json: async () => ({}),
    }));
    vi.stubGlobal("fetch", fetchMock);
    Object.assign(navigator, {
      clipboard: { writeText: clipboardWrite },
      share: undefined,
    });
  });

  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    window.history.pushState({}, "", "/");
  });

  function catalogAdapter() {
    return mockCatalog() as unknown as { getProduct: ReturnType<typeof vi.fn> };
  }

  function setSignedIn() {
    mockAccessToken.mockReturnValue("customer-token");
  }

  // ------------------------------------------------------------ owner panel

  it("shows a sign-in prompt to guests and makes no API call", () => {
    render(<WishlistSharePanel />);
    expect(screen.getByText("Sign in to share your wishlist.")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("enables sharing and shows the link that was just issued", async () => {
    setSignedIn();
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/mine") && init?.method === "PUT") {
        return {
          ok: true,
          headers: new Headers(),
          json: async () =>
            mineResponse({
              share: {
                visibility: "link_only",
                has_token: true,
                message: null,
                expires_at: null,
                views_count: 0,
                added_count: 0,
                added_lines: 0,
                status: "active",
              },
              link: LINK,
            }),
        };
      }
      return { ok: true, headers: new Headers(), json: async () => mineResponse() };
    });
    render(<WishlistSharePanel />);
    expect(await screen.findByText(/Your wishlist is private/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Turn on sharing" }));
    const input = (await screen.findByLabelText("Share link")) as HTMLInputElement;
    expect(input.value).toBe(LINK);
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining("/api/ext/siro/wishlist-sharing/mine"),
      expect.objectContaining({ method: "PUT" }),
    );
  });

  it("copies the exact share URL and announces it", async () => {
    setSignedIn();
    window.localStorage.setItem("sirocommerce:wishlist-share-link", LINK);
    fetchMock.mockImplementation(async () => ({
      ok: true,
      headers: new Headers(),
      json: async () =>
        mineResponse({
          share: {
            visibility: "link_only",
            has_token: true,
            message: null,
            expires_at: null,
            views_count: 4,
            added_count: 0,
            added_lines: 0,
            status: "active",
          },
        }),
    }));
    render(<WishlistSharePanel />);
    const input = (await screen.findByLabelText("Share link")) as HTMLInputElement;
    expect(input.value).toBe(LINK);
    fireEvent.click(screen.getByRole("button", { name: "Copy link" }));
    await waitFor(() => expect(clipboardWrite).toHaveBeenCalledWith(LINK));
    expect(await screen.findByText("Link copied")).toBeInTheDocument();
  });

  it("shows a masked-link note when the link was created in another browser", async () => {
    setSignedIn();
    fetchMock.mockImplementation(async () => ({
      ok: true,
      headers: new Headers(),
      json: async () =>
        mineResponse({
          share: {
            visibility: "link_only",
            has_token: true,
            message: null,
            expires_at: null,
            views_count: 0,
            added_count: 0,
            added_lines: 0,
            status: "active",
          },
        }),
    }));
    render(<WishlistSharePanel />);
    expect(
      await screen.findByText(/created in another browser/),
    ).toBeInTheDocument();
    expect(screen.queryByLabelText("Share link")).not.toBeInTheDocument();
  });

  it("saves a message and reports it", async () => {
    setSignedIn();
    const puts: string[] = [];
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (init?.method === "PUT") puts.push(String(init.body ?? ""));
      return {
        ok: true,
        headers: new Headers(),
        json: async () =>
          mineResponse({
            share: {
              visibility: "link_only",
              has_token: true,
              message: "Birthday list",
              expires_at: null,
              views_count: 0,
              added_count: 0,
              added_lines: 0,
              status: "active",
            },
          }),
      };
    });
    render(<WishlistSharePanel />);
    await screen.findByLabelText("Message for recipients");
    fireEvent.change(screen.getByLabelText("Message for recipients"), {
      target: { value: "Birthday list" },
    });
    fireEvent.click(screen.getByRole("button", { name: "Save message" }));
    await waitFor(() => expect(puts.some((body) => body.includes("Birthday list"))).toBe(true));
    expect(await screen.findByText("Message saved.")).toBeInTheDocument();
  });

  it("regenerates only after a confirm step, then shows the new link", async () => {
    setSignedIn();
    const calls: string[] = [];
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      calls.push(`${init?.method ?? "GET"} ${url}`);
      if (url.includes("/mine/regenerate")) {
        return {
          ok: true,
          headers: new Headers(),
          json: async () =>
            mineResponse({
              share: {
                visibility: "link_only",
                has_token: true,
                message: null,
                expires_at: null,
                views_count: 0,
                added_count: 0,
                added_lines: 0,
                status: "active",
              },
              link: `/?wishlist-share=${"b".repeat(64)}`,
            }),
        };
      }
      return {
        ok: true,
        headers: new Headers(),
        json: async () =>
          mineResponse({
            share: {
              visibility: "link_only",
              has_token: true,
              message: null,
              expires_at: null,
              views_count: 0,
              added_count: 0,
              added_lines: 0,
              status: "active",
            },
            link: LINK,
          }),
      };
    });
    render(<WishlistSharePanel />);
    await screen.findByLabelText("Share link");
    fireEvent.click(screen.getByRole("button", { name: "Get a new link" }));
    expect(screen.getByText(/old link will stop working/)).toBeInTheDocument();
    expect(calls.join(" ")).not.toContain("regenerate");
    const confirmButtons = screen.getAllByRole("button", { name: "Get a new link" });
    fireEvent.click(confirmButtons.at(-1)!);
    await waitFor(() =>
      expect(calls.some((call) => call.includes("/mine/regenerate"))).toBe(true),
    );
    const input = (await screen.findByLabelText("Share link")) as HTMLInputElement;
    expect(input.value).toContain("b".repeat(64));
  });

  it("revokes only after a confirm step and returns to the private state", async () => {
    setSignedIn();
    let revoked = false;
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url.includes("/mine/revoke")) {
        revoked = true;
        return {
          ok: true,
          headers: new Headers(),
          json: async () =>
            mineResponse({
              share: {
                visibility: "private",
                has_token: false,
                message: null,
                expires_at: null,
                views_count: 0,
                added_count: 0,
                added_lines: 0,
                status: "private",
              },
            }),
        };
      }
      return {
        ok: true,
        headers: new Headers(),
        json: async () =>
          mineResponse({
            share: {
              visibility: "link_only",
              has_token: true,
              message: null,
              expires_at: null,
              views_count: 0,
              added_count: 0,
              added_lines: 0,
              status: "active",
            },
            link: LINK,
          }),
      };
    });
    render(<WishlistSharePanel />);
    await screen.findByLabelText("Share link");
    fireEvent.click(screen.getByRole("button", { name: "Revoke link" }));
    expect(screen.getByText(/link will stop working immediately/)).toBeInTheDocument();
    expect(revoked).toBe(false);
    const confirmButtons = screen.getAllByRole("button", { name: "Revoke link" });
    fireEvent.click(confirmButtons.at(-1)!);
    await waitFor(() => expect(revoked).toBe(true));
    expect(await screen.findByText(/Your wishlist is private/)).toBeInTheDocument();
  });

  it("shows the disabled notice when the store turns sharing off", async () => {
    setSignedIn();
    fetchMock.mockImplementation(async () => ({
      ok: true,
      headers: new Headers(),
      json: async () =>
        mineResponse({ settings: { enabled: false, default_expiry_days: null, message_max_length: 280 } }),
    }));
    render(<WishlistSharePanel />);
    expect(await screen.findByText("Wishlist sharing is disabled by the store.")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Turn on sharing" })).not.toBeInTheDocument();
  });

  // ------------------------------------------------------------ shared view

  it("renders nothing without the wishlist-share parameter", () => {
    const { container } = render(<WishlistSharedView />);
    expect(container).toBeEmptyDOMElement();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("renders the shared list with names and prices and no owner identity", async () => {
    window.history.pushState({}, "", LINK);
    const items = [
      { product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: "2026-11-29 10:00:00" },
      { product_id: "p-two", slug: "stoneware-mug", variant_id: "v-stoneware-mug", added_at: "2026-11-29 10:00:00" },
    ];
    fetchMock.mockImplementation(async (url: string) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return {
          ok: true,
          headers: new Headers(),
          json: async () => sharedResponse(items, "Birthday list — no duplicates"),
        };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) => apiProduct(slug));
    const { container } = render(<WishlistSharedView />);
    expect(await screen.findByText("Product linen-overshirt")).toBeInTheDocument();
    expect(screen.getByText("Product stoneware-mug")).toBeInTheDocument();
    expect(screen.getByText("Birthday list — no duplicates")).toBeInTheDocument();
    expect(screen.getAllByText("$120.00")).toHaveLength(2);
    expect(container.textContent ?? "").not.toContain("owner@example.com");
    expect(container.textContent ?? "").not.toContain("customer_id");
    expect(document.activeElement?.tagName).toBe("H1");
  });

  it("renders the message as text, never as markup", async () => {
    window.history.pushState({}, "", LINK);
    fetchMock.mockImplementation(async (url: string) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return {
          ok: true,
          headers: new Headers(),
          json: async () =>
            sharedResponse(
              [{ product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null }],
              "<script>alert(1)</script>",
            ),
        };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockResolvedValue(apiProduct("linen-overshirt"));
    const { container } = render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    expect(container.querySelector("script")).toBeNull();
    expect(container.textContent ?? "").toContain("<script>alert(1)</script>");
  });

  it("shows the not-found state when the token does not resolve", async () => {
    window.history.pushState({}, "", LINK);
    fetchMock.mockImplementation(async () => ({
      ok: false,
      status: 404,
      headers: new Headers(),
      json: async () => ({ success: false, message: "not_found" }),
    }));
    render(<WishlistSharedView />);
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "This wishlist link does not work.",
    );
  });

  it("shows an honest empty state for an emptied shared list", async () => {
    window.history.pushState({}, "", LINK);
    fetchMock.mockImplementation(async (url: string) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse([]) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    render(<WishlistSharedView />);
    expect(await screen.findByText("This wishlist is empty.")).toBeInTheDocument();
  });

  it("marks deleted products unavailable and excludes them from add-all", async () => {
    window.history.pushState({}, "", LINK);
    const items = [
      { product_id: "p-gone", slug: null, variant_id: null, added_at: null },
      { product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null },
    ];
    const cartAdds: string[] = [];
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url === "/cart/add") {
        const form = init?.body as FormData;
        cartAdds.push(String(form.get("product_id") ?? ""));
        return {
          ok: true,
          url: "http://127.0.0.1:3006/cart?added=1",
          headers: new Headers(),
          json: async () => ({}),
        };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/") && url.includes("/converted")) {
        return { ok: true, headers: new Headers(), json: async () => ({ success: true, data: { ok: true } }) };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) => apiProduct(slug));
    render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    expect(screen.getByText("No longer available")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Add all to cart" }));
    await waitFor(() => expect(screen.getByText("Added 1 of 2 to your cart")).toBeInTheDocument());
    expect(cartAdds).toEqual(["v-linen-overshirt"]);
    expect(screen.getByText("p-gone — No longer available")).toBeInTheDocument();
  });

  it("adds available lines sequentially and reports the skipped out-of-stock line", async () => {
    window.history.pushState({}, "", LINK);
    const items = [
      { product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null },
      { product_id: "p-two", slug: "stoneware-mug", variant_id: "v-stoneware-mug", added_at: null },
      { product_id: "p-three", slug: "wool-throw", variant_id: "v-wool-throw", added_at: null },
    ];
    const cartAdds: string[] = [];
    const beaconBodies: string[] = [];
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url === "/cart/add") {
        const form = init?.body as FormData;
        cartAdds.push(String(form.get("product_id") ?? ""));
        return {
          ok: true,
          url: "http://127.0.0.1:3006/cart?added=1",
          headers: new Headers(),
          json: async () => ({}),
        };
      }
      if (url.includes("/converted")) {
        beaconBodies.push(String(init?.body ?? ""));
        return { ok: true, headers: new Headers(), json: async () => ({ success: true, data: { ok: true } }) };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) => {
      if (slug === "wool-throw") return apiProduct(slug, { status: "out_of_stock" });
      return apiProduct(slug);
    });
    render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    expect(screen.getByText("Out of stock")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Add all to cart" }));
    await waitFor(() => expect(screen.getByText("Added 2 of 3 to your cart")).toBeInTheDocument());
    expect(cartAdds).toEqual(["v-linen-overshirt", "v-stoneware-mug"]);
    expect(screen.getByText("Product wool-throw — Out of stock")).toBeInTheDocument();
    await waitFor(() =>
      expect(beaconBodies.some((body) => body.includes('"added":2') && body.includes('"skipped":1'))).toBe(true),
    );
  });

  it("falls back to the default variant and skips rows with no resolvable variant", async () => {
    window.history.pushState({}, "", LINK);
    const items = [
      { product_id: "p-one", slug: "linen-overshirt", variant_id: null, added_at: null },
      { product_id: "p-two", slug: "stoneware-mug", variant_id: "v-deleted", added_at: null },
    ];
    const cartAdds: string[] = [];
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      if (url === "/cart/add") {
        const form = init?.body as FormData;
        cartAdds.push(String(form.get("product_id") ?? ""));
        return {
          ok: true,
          url: "http://127.0.0.1:3006/cart?added=1",
          headers: new Headers(),
          json: async () => ({}),
        };
      }
      if (url.includes("/converted")) {
        return { ok: true, headers: new Headers(), json: async () => ({ success: true, data: { ok: true } }) };
      }
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse(items) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    catalogAdapter().getProduct.mockImplementation(async (slug: string) => {
      if (slug === "stoneware-mug") {
        const product = apiProduct(slug);
        return { ...product, defaultVariantId: undefined, variantOptions: [] };
      }
      return apiProduct(slug);
    });
    render(<WishlistSharedView />);
    await screen.findByText("Product linen-overshirt");
    fireEvent.click(screen.getByRole("button", { name: "Add all to cart" }));
    await waitFor(() => expect(screen.getByText("Added 1 of 2 to your cart")).toBeInTheDocument());
    // No saved variant -> the product's default variant is used.
    expect(cartAdds).toEqual(["v-linen-overshirt"]);
    expect(screen.getByText("Product stoneware-mug — Variant no longer available")).toBeInTheDocument();
  });

  it("closes the takeover and strips the parameter on Back to the store", async () => {
    window.history.pushState({}, "", LINK);
    fetchMock.mockImplementation(async (url: string) => {
      if (url.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return { ok: true, headers: new Headers(), json: async () => sharedResponse([]) };
      }
      return { ok: false, status: 404, headers: new Headers(), json: async () => ({}) };
    });
    const { container } = render(<WishlistSharedView />);
    await screen.findByText("This wishlist is empty.");
    fireEvent.click(screen.getByRole("button", { name: "Back to the store" }));
    expect(window.location.search).not.toContain("wishlist-share");
    expect(container).toBeEmptyDOMElement();
  });

  // ------------------------------------------------------------ api helpers

  it("addAllToCart posts lines sequentially and classifies by final URL after the redirect", async () => {
    const seen: string[] = [];
    fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
      const form = init?.body as FormData;
      seen.push(String(form.get("product_id") ?? ""));
      const suffix = seen.length === 2 ? "add=failed" : "added=1";
      return { ok: true, url: `http://127.0.0.1:3006/cart?${suffix}`, headers: new Headers(), json: async () => ({}) };
    });
    const result = await addAllToCart(
      [
        { variantId: "v-1", label: "One" },
        { variantId: "v-2", label: "Two" },
        { variantId: "v-3", label: "Three" },
      ],
      "Could not be added — try again",
    );
    expect(seen).toEqual(["v-1", "v-2", "v-3"]);
    expect(result.added).toBe(2);
    expect(result.skipped).toEqual([
      { variantId: "v-2", label: "Two", reason: "Could not be added — try again" },
    ]);
  });

  it("readShareTokenFromUrl reads the token and returns null without it", () => {
    window.history.pushState({}, "", "/?wishlist-share=tok-123");
    expect(readShareTokenFromUrl()).toBe("tok-123");
    window.history.pushState({}, "", "/");
    expect(readShareTokenFromUrl()).toBeNull();
  });
});
