import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { RecentlyViewedStrip } from "@/plugins/recently-viewed";
import { rememberRecentlyViewedProduct, recentlyViewedProductsKey, type RecentlyViewedProduct } from "@/lib/recently-viewed";
import { rememberRecentlyViewed, recentlyViewedKey } from "@/services/recently-viewed";

const route = vi.hoisted(() => ({ pathname: "/" }));
vi.mock("next/navigation", () => ({ usePathname: () => route.pathname }));

const API_BASE = "http://localhost:8092";

const PRODUCTS: RecentlyViewedProduct[] = [
  { slug: "recent-a", name: "Recent A", image: "/recent-a.svg", imageAlt: "Recent A image", priceMinor: 1200, currency: "USD" },
  { slug: "recent-b", name: "Recent B", image: "/recent-b.svg", imageAlt: "Recent B image", priceMinor: 3400, currency: "USD" },
  { slug: "recent-c", name: "Recent C", image: "/recent-c.svg", imageAlt: "Recent C image", priceMinor: 5600, currency: "USD" },
];

function seedHistory(): void {
  // Seed through core's own writers so the stored shape is exactly what the
  // PDP recording path produces (most-recent first: C, B, A).
  for (const product of PRODUCTS) rememberRecentlyViewedProduct(product);
  rememberRecentlyViewed("recent-a");
  rememberRecentlyViewed("recent-b");
}

function mockFetch(plan: { settings?: Record<string, unknown> | null; fail?: boolean }) {
  const fetchMock = vi.fn(async (url: string) => {
    if (plan.fail) throw new Error("network down");
    if (url.includes("/api/ext/siro/recently-viewed/public")) {
      return { ok: true, json: async () => ({ success: true, data: plan.settings }) };
    }
    return { ok: false, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

describe("recently-viewed footer strip", () => {
  beforeEach(() => {
    route.pathname = "/";
    window.localStorage.clear();
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
  });

  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    window.localStorage.clear();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
  });

  it("renders seeded history in stored order, capped at max_items", async () => {
    seedHistory();
    mockFetch({ settings: { active: true, max_items: 2, placement_scope: "non_product" } });
    render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(screen.getByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument());
    const links = screen.getAllByRole("link");
    expect(links).toHaveLength(2);
    expect(links[0]).toHaveAttribute("href", "/product/recent-c");
    expect(links[1]).toHaveAttribute("href", "/product/recent-b");
    expect(screen.queryByText("Recent A")).not.toBeInTheDocument();
  });

  it("renders nothing when history is empty", async () => {
    const fetchMock = mockFetch({ settings: { active: true, max_items: 8, placement_scope: "non_product" } });
    const { container } = render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(container.querySelector(".sf-recent")).toBeNull();
  });

  it("renders nothing on corrupt storage and does not throw", async () => {
    window.localStorage.setItem(recentlyViewedProductsKey, "{not json");
    const fetchMock = mockFetch({ settings: { active: true, max_items: 8, placement_scope: "non_product" } });
    const { container } = render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(container.querySelector(".sf-recent")).toBeNull();
  });

  it("renders nothing on blocked storage and does not throw", async () => {
    vi.spyOn(Storage.prototype, "getItem").mockImplementation(() => {
      throw new Error("storage blocked");
    });
    const fetchMock = mockFetch({ settings: { active: true, max_items: 8, placement_scope: "non_product" } });
    const { container } = render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(container.querySelector(".sf-recent")).toBeNull();
  });

  it("renders nothing when the strip is inactive", async () => {
    seedHistory();
    const fetchMock = mockFetch({ settings: { active: false, max_items: 8, placement_scope: "non_product" } });
    const { container } = render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(container.querySelector(".sf-recent")).toBeNull();
  });

  it("renders nothing when the settings fetch fails (fail-closed)", async () => {
    seedHistory();
    const fetchMock = mockFetch({ fail: true });
    const { container } = render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(container.querySelector(".sf-recent")).toBeNull();
  });

  it("records nothing: seeded storage is byte-identical after render", async () => {
    seedHistory();
    const productsBefore = window.localStorage.getItem(recentlyViewedProductsKey);
    const idsBefore = window.localStorage.getItem(recentlyViewedKey);
    mockFetch({ settings: { active: true, max_items: 8, placement_scope: "non_product" } });
    render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(screen.getByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument());
    expect(window.localStorage.getItem(recentlyViewedProductsKey)).toBe(productsBefore);
    expect(window.localStorage.getItem(recentlyViewedKey)).toBe(idsBefore);
  });

  it("hides on product routes under non_product placement, shows elsewhere", async () => {
    seedHistory();
    const fetchMock = mockFetch({ settings: { active: true, max_items: 8, placement_scope: "non_product" } });
    route.pathname = "/product/recent-b";
    const { container, unmount } = render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(container.querySelector(".sf-recent")).toBeNull();
    unmount();
    route.pathname = "/category/lighting";
    render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(screen.getByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument());
  });

  it("under placement all, renders on product routes excluding the current product", async () => {
    seedHistory();
    mockFetch({ settings: { active: true, max_items: 8, placement_scope: "all" } });
    route.pathname = "/product/recent-b";
    render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(screen.getByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument());
    const links = screen.getAllByRole("link");
    expect(links).toHaveLength(2);
    expect(links[0]).toHaveAttribute("href", "/product/recent-c");
    expect(links[1]).toHaveAttribute("href", "/product/recent-a");
  });

  it("Clear removes BOTH history keys and re-renders to null", async () => {
    seedHistory();
    mockFetch({ settings: { active: true, max_items: 8, placement_scope: "non_product" } });
    render(<RecentlyViewedStrip locale="en" />);
    await waitFor(() => expect(screen.getByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument());
    expect(window.localStorage.getItem(recentlyViewedProductsKey)).not.toBeNull();
    expect(window.localStorage.getItem(recentlyViewedKey)).not.toBeNull();
    const button = screen.getByRole("button", { name: "Clear" });
    expect(button).toHaveClass("sf-recent-clear");
    fireEvent.click(button);
    await waitFor(() => expect(screen.queryByRole("heading", { level: 2 })).not.toBeInTheDocument());
    expect(window.localStorage.getItem(recentlyViewedProductsKey)).toBeNull();
    expect(window.localStorage.getItem(recentlyViewedKey)).toBeNull();
  });

  it("registers in the footer slot at priority 100", async () => {
    const { PLUGIN_SLOT_REGISTRY } = await import("@/plugins/registry");
    const entry = PLUGIN_SLOT_REGISTRY.find((item) => item.extensionId === "siro/recently-viewed");
    expect(entry).toBeDefined();
    expect(entry?.slot).toBe("footer");
    expect(entry?.priority).toBe(100);
  });
});
