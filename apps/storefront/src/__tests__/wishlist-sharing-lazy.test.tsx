import "@testing-library/jest-dom/vitest";
import { render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { LazyWishlistSharePanel, LazyWishlistSharedView } from "@/plugins/wishlist-sharing/lazy";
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

function apiProduct(slug: string): Product {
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
  } as Product;
}

beforeEach(() => {
  vi.clearAllMocks();
  window.localStorage.clear();
  window.history.pushState({}, "", "/");
  mockAccessToken.mockReturnValue("customer-token");
  mockCatalog.mockReturnValue({ getProduct: vi.fn() } as never);
  vi.stubGlobal(
    "fetch",
    vi.fn(async (url: RequestInfo | URL) => {
      const target = String(url);
      if (target.includes("/api/ext/siro/wishlist-sharing/mine")) {
        return new Response(
          JSON.stringify({ success: true, data: { share: null, settings: { enabled: true, default_expiry_days: null, message_max_length: 280 }, link: null } }),
          { status: 200, headers: { "Content-Type": "application/json" } },
        );
      }
      if (target.includes("/api/ext/siro/wishlist-sharing/shared/")) {
        return new Response(
          JSON.stringify({
            success: true,
            data: {
              message: null,
              items: [{ product_id: "p-one", slug: "linen-overshirt", variant_id: "v-linen-overshirt", added_at: null }],
              views_count: 1,
            },
          }),
          { status: 200, headers: { "Content-Type": "application/json" } },
        );
      }
      return new Response(JSON.stringify({}), { status: 404, headers: { "Content-Type": "application/json" } });
    }),
  );
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  window.history.pushState({}, "", "/");
});

describe("wishlist-sharing lazy entry points", () => {
  it("loads the share panel on demand", async () => {
    render(<LazyWishlistSharePanel />);
    await waitFor(() => expect(screen.getByText("Share your wishlist")).toBeInTheDocument(), { timeout: 5000 });
  });

  it("loads the shared view on demand", async () => {
    window.history.pushState({}, "", `/?wishlist-share=${TOKEN}`);
    const getProduct = vi.fn().mockResolvedValue(apiProduct("linen-overshirt"));
    mockCatalog.mockReturnValue({ getProduct } as never);
    render(<LazyWishlistSharedView />);
    expect(await screen.findByText("Product linen-overshirt")).toBeInTheDocument();
  });
});
