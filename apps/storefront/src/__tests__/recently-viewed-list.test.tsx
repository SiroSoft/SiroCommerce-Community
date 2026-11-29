import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { RecentlyViewedList } from "@/components/RecentlyViewedList";
import { RecentlyViewed } from "@/components/RecentlyViewed";
import { readRecentlyViewedProducts, recentlyViewedProductsKey } from "@/lib/recently-viewed";
import type { RecentlyViewedProduct } from "@/lib/recently-viewed";

const products: RecentlyViewedProduct[] = [
  { slug: "recent-a", name: "Recent A", image: "/recent-a.svg", imageAlt: "Recent A image", priceMinor: 1200, currency: "USD" },
  { slug: "recent-b", name: "Recent B", image: "/recent-b.svg", imageAlt: "Recent B image", priceMinor: 3400, currency: "USD" },
];

const current: RecentlyViewedProduct = { slug: "current-piece", name: "Current piece", image: "/current.svg", imageAlt: "Current piece", priceMinor: 4500, currency: "USD" };

describe("RecentlyViewedList (presentational, records nothing)", () => {
  beforeEach(() => {
    window.localStorage.clear();
  });

  afterEach(() => {
    cleanup();
    window.localStorage.clear();
  });

  it("renders the given products in order with links, lazy images and prices", () => {
    render(<RecentlyViewedList items={products} />);
    expect(screen.getByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument();
    const links = screen.getAllByRole("link");
    expect(links).toHaveLength(2);
    expect(links[0]).toHaveAttribute("href", "/product/recent-a");
    expect(links[1]).toHaveAttribute("href", "/product/recent-b");
    const images = screen.getAllByRole("img");
    expect(images[0]).toHaveAttribute("src", "/recent-a.svg");
    expect(images[0]).toHaveAttribute("alt", "Recent A image");
    expect(images[0]).toHaveAttribute("loading", "lazy");
    expect(images[0]).toHaveAttribute("width", "160");
    expect(images[0]).toHaveAttribute("height", "200");
    expect(screen.getByText("Recent A")).toBeInTheDocument();
    expect(screen.getByText("$12.00")).toBeInTheDocument();
    expect(screen.getByText("$34.00")).toBeInTheDocument();
  });

  it("renders nothing when the list is empty", () => {
    const { container } = render(<RecentlyViewedList items={[]} />);
    expect(container.querySelector(".sf-recent")).toBeNull();
  });

  it("records nothing: seeded storage is byte-identical after render", () => {
    const seeded = JSON.stringify(products.map((item) => ({ ...item, viewedAt: Date.now() })));
    window.localStorage.setItem(recentlyViewedProductsKey, seeded);
    render(<RecentlyViewedList items={products} />);
    expect(window.localStorage.getItem(recentlyViewedProductsKey)).toBe(seeded);
  });

  it("records nothing: empty storage stays empty after render", () => {
    render(<RecentlyViewedList items={products} />);
    expect(window.localStorage.getItem(recentlyViewedProductsKey)).toBeNull();
  });

  it("renders no Clear button without onClear", () => {
    render(<RecentlyViewedList items={products} />);
    expect(screen.queryByRole("button", { name: "Clear" })).not.toBeInTheDocument();
  });

  it("renders a Clear button when onClear is provided and calls it on click", () => {
    const onClear = vi.fn();
    render(<RecentlyViewedList items={products} onClear={onClear} />);
    const button = screen.getByRole("button", { name: "Clear" });
    expect(button).toHaveClass("sf-recent-clear");
    fireEvent.click(button);
    expect(onClear).toHaveBeenCalledTimes(1);
  });
});

describe("RecentlyViewed (PDP recording wrapper)", () => {
  beforeEach(() => {
    window.localStorage.clear();
  });

  afterEach(() => {
    cleanup();
    window.localStorage.clear();
  });

  it("records the viewed product on mount and renders the list without a Clear button", async () => {
    const entries = products.map((item, index) => ({ ...item, viewedAt: Date.now() - index }));
    window.localStorage.setItem(recentlyViewedProductsKey, JSON.stringify(entries));
    render(<RecentlyViewed product={current} />);
    expect(await screen.findByRole("heading", { level: 2, name: "Recently viewed" })).toBeInTheDocument();
    expect(screen.queryByText("Current piece")).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Clear" })).not.toBeInTheDocument();
    const stored = readRecentlyViewedProducts();
    expect(stored[0]?.slug).toBe("current-piece");
    await waitFor(() => expect(screen.getAllByRole("link")).toHaveLength(2));
  });
});
