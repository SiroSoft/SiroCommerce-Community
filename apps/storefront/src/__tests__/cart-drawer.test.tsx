import "@testing-library/jest-dom/vitest";
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { CartDrawer } from "@/components/CartDrawer";
import { ProductCard } from "@/components/ProductCard";
import { products } from "@/services/catalog";

vi.mock("next/link", () => ({ default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => <a {...props} href={props.href}>{children}</a> }));

describe("cart drawer and quick add", () => {
  afterEach(() => {
    cleanup();
    document.body.style.overflow = "";
    document.cookie = "siro_cart_id=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/";
    document.cookie = "siro_cart_token=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/";
    vi.unstubAllGlobals();
  });

  it("opens from cart:open, renders line items and total, and closes on escape", async () => {
    render(<CartDrawer initialLines={[{ productId: "p-1", name: "Linen camp shirt", slug: "linen-camp-shirt", quantity: 2, unitPriceMinor: 6800, lineTotalMinor: 13600 }]} currency="USD" />);
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    act(() => { window.dispatchEvent(new CustomEvent("cart:open")); });
    const dialog = screen.getByRole("dialog");
    expect(dialog).toHaveAttribute("aria-modal", "true");
    expect(screen.getByText("Linen camp shirt")).toBeInTheDocument();
    expect(screen.getByText("× 2")).toBeInTheDocument();
    expect(screen.getAllByText("$136.00")).toHaveLength(2);
    expect(screen.getByRole("link", { name: "View cart" })).toHaveAttribute("href", "/cart");
    expect(screen.getByRole("button", { name: "Close cart" })).toHaveFocus();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(document.body.style.overflow).toBe("");
  });

  it("refreshes from the server snapshot route and changes quantity or removes a line", async () => {
    // The drawer cannot read the httpOnly cart cookie, so refreshes go through
    // the same-origin /cart/snapshot + /cart/lines routes, which return the
    // display cart (server quantities, server line totals).
    const cart = (lines: Array<{ id: string; qty: number }>) => ({
      success: true,
      data: {
        id: "cart_12345678",
        lines: lines.map((line) => ({
          line_id: line.id,
          product_id: "p-1",
          slug: "linen-camp-shirt",
          name: "Linen camp shirt",
          unit_price: { amount_minor: 6800, currency: "USD" },
          quantity: line.qty,
          line_total: { amount_minor: 6800 * line.qty, currency: "USD" },
        })),
        subtotal: { amount_minor: lines.reduce((sum, line) => sum + 6800 * line.qty, 0), currency: "USD" },
      },
    });
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes("/cart/lines/line-1")) {
        if (init?.method === "DELETE") return { ok: true, json: async () => cart([]) };
        const body = JSON.parse(String(init?.body)) as { qty: number };
        return { ok: true, json: async () => cart([{ id: "line-1", qty: body.qty }]) };
      }
      return { ok: true, json: async () => cart([{ id: "line-1", qty: 2 }]) };
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<CartDrawer currency="USD" />);
    act(() => { window.dispatchEvent(new CustomEvent("cart:open")); });
    expect(await screen.findByText("Linen camp shirt")).toBeInTheDocument();
    expect(screen.getByText("× 2")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /increase quantity: linen camp shirt/i }));
    await waitFor(() => expect(screen.getByText("× 3")).toBeInTheDocument());
    const patch = fetchMock.mock.calls.find((call) => call[1]?.method === "PATCH");
    expect(String(patch?.[0])).toContain("/cart/lines/line-1");
    expect(JSON.parse(String(patch?.[1]?.body))).toEqual({ qty: 3 });

    fireEvent.click(screen.getByRole("button", { name: /remove from bag: linen camp shirt/i }));
    await waitFor(() => expect(screen.getByText(/Your bag is empty/)).toBeInTheDocument());
    expect(screen.getByRole("link", { name: "Continue shopping" })).toHaveAttribute("href", "/search");
    expect(fetchMock.mock.calls.some((call) => call[1]?.method === "DELETE")).toBe(true);
  });

  it("merges a quick-added line from the event detail", () => {
    render(<CartDrawer initialLines={[{ productId: "p-1", name: "Linen camp shirt", quantity: 1, unitPriceMinor: 6800, lineTotalMinor: 6800 }]} currency="USD" />);
    act(() => { window.dispatchEvent(new CustomEvent("cart:open", { detail: { line: { name: "Linen camp shirt", quantity: 1, unitPriceMinor: 6800, currency: "USD" } } })); });
    expect(screen.getByText("× 2")).toBeInTheDocument();
    expect(screen.getAllByText("$136.00")).toHaveLength(2);
  });

  it("quick add posts the default variant, shows loading, and dispatches cart:open without reload", async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, url: "http://localhost:3000/cart?added=1" });
    vi.stubGlobal("fetch", fetchMock);
    const opened = vi.fn();
    window.addEventListener("cart:open", opened);
    render(<ProductCard product={products[0]!} />);
    const button = screen.getByRole("button", { name: /quick add linen camp shirt/i });
    fireEvent.click(button);
    expect(button).toBeDisabled();
    await waitFor(() => expect(fetchMock.mock.calls.filter((call) => String(call[0]).includes("/cart/add"))).toHaveLength(1));
    const [url, init] = fetchMock.mock.calls.find((call) => String(call[0]).includes("/cart/add")) as [string, RequestInit];
    expect(String(url)).toContain("/cart/add");
    expect(init.method).toBe("POST");
    expect((init.body as FormData).get("product_id")).toBe("p-1");
    await waitFor(() => expect(opened).toHaveBeenCalledTimes(1));
    const event = opened.mock.calls[0]![0] as CustomEvent<{ line: { name: string; quantity: number } }>;
    expect(event.detail.line.name).toBe("Linen camp shirt");
    expect(event.detail.line.quantity).toBe(1);
    await waitFor(() => expect(button).not.toBeDisabled());
    window.removeEventListener("cart:open", opened);
  });

  it("hides quick add when no default variant can be resolved", () => {
    render(<ProductCard product={{ ...products[0]!, productType: "variable", variantOptions: undefined }} />);
    expect(screen.queryByRole("button", { name: /quick add/i })).not.toBeInTheDocument();
  });

  it("increases an optimistic line by resolving its server line id and PATCHing", async () => {
    // Regression test for the Gift Wrapping report: a quick-added line has no
    // line id, so "+" must resolve the server line and PATCH it — never apply
    // a local increment and call it updated, or the next refresh silently
    // wipes it back to the server quantity.
    const snapshot = (qty: number) => ({
      success: true,
      data: {
        id: "cart_12345678",
        lines: [{
          line_id: "line-9",
          product_id: "b2c-prod-30",
          slug: "",
          name: "Gift Wrapping Service",
          unit_price: { amount_minor: 500, currency: "USD" },
          quantity: qty,
          line_total: { amount_minor: 500 * qty, currency: "USD" },
        }],
        subtotal: { amount_minor: 500 * qty, currency: "USD" },
      },
    });
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes("/cart/lines/line-9")) {
        const body = JSON.parse(String(init?.body)) as { qty: number };
        return { ok: true, json: async () => snapshot(body.qty) };
      }
      if (url.includes("/cart/snapshot")) {
        // The cart:open refresh misses (lines stay optimistic, no line id);
        // the resolve-then-PATCH read below finds the server line.
        if (fetchMock.mock.calls.filter((call) => String(call[0]).includes("/cart/snapshot")).length === 1) {
          throw new Error("snapshot_miss");
        }
        return { ok: true, json: async () => snapshot(1) };
      }
      throw new Error(`unexpected fetch ${url}`);
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<CartDrawer currency="USD" />);
    act(() => {
      window.dispatchEvent(new CustomEvent("cart:open", { detail: { line: { name: "Gift Wrapping Service", slug: "gift-wrapping-service", quantity: 1, unitPriceMinor: 500, currency: "USD" } } }));
    });
    expect(await screen.findByText("Gift Wrapping Service")).toBeInTheDocument();
    expect(screen.getByText("× 1")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /increase quantity: gift wrapping service/i }));
    await waitFor(() => expect(screen.getByText("× 2")).toBeInTheDocument());
    expect(screen.getByText("Your bag was updated.")).toBeInTheDocument();
    const patch = fetchMock.mock.calls.find((call) => call[1]?.method === "PATCH");
    expect(String(patch?.[0])).toContain("/cart/lines/line-9");
    expect(JSON.parse(String(patch?.[1]?.body))).toEqual({ qty: 2 });
  });

  it("removes an optimistic line by resolving its server line id and DELETEing", async () => {
    const snapshot = (qty: number) => ({
      success: true,
      data: {
        id: "cart_12345678",
        lines: qty === 0 ? [] : [{
          line_id: "line-9",
          product_id: "b2c-prod-30",
          slug: "",
          name: "Gift Wrapping Service",
          unit_price: { amount_minor: 500, currency: "USD" },
          quantity: qty,
          line_total: { amount_minor: 500 * qty, currency: "USD" },
        }],
        subtotal: { amount_minor: 500 * qty, currency: "USD" },
      },
    });
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes("/cart/lines/line-9")) return { ok: true, json: async () => snapshot(0) };
      if (url.includes("/cart/snapshot")) {
        if (fetchMock.mock.calls.filter((call) => String(call[0]).includes("/cart/snapshot")).length === 1) {
          throw new Error("snapshot_miss");
        }
        return { ok: true, json: async () => snapshot(1) };
      }
      throw new Error(`unexpected fetch ${url}`);
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<CartDrawer currency="USD" />);
    act(() => {
      window.dispatchEvent(new CustomEvent("cart:open", { detail: { line: { name: "Gift Wrapping Service", slug: "gift-wrapping-service", quantity: 1, unitPriceMinor: 500, currency: "USD" } } }));
    });
    expect(await screen.findByText("Gift Wrapping Service")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /remove from bag: gift wrapping service/i }));
    await waitFor(() => expect(screen.getByText(/Your bag is empty/)).toBeInTheDocument());
    expect(fetchMock.mock.calls.some((call) => call[1]?.method === "DELETE" && String(call[0]).includes("/cart/lines/line-9"))).toBe(true);
  });

  it("a stale in-flight refresh cannot clobber a quantity PATCH", async () => {
    // The cart:open refresh is slow (stale qty 1); "+" resolves + PATCHes to
    // qty 2, and the stale refresh must be aborted so it never lands after
    // the PATCH and wipes the line back to × 1.
    const snapshot = (qty: number) => ({
      success: true,
      data: {
        id: "cart_12345678",
        lines: [{
          line_id: "line-9",
          product_id: "b2c-prod-30",
          slug: "",
          name: "Gift Wrapping Service",
          unit_price: { amount_minor: 500, currency: "USD" },
          quantity: qty,
          line_total: { amount_minor: 500 * qty, currency: "USD" },
        }],
        subtotal: { amount_minor: 500 * qty, currency: "USD" },
      },
    });
    let releaseStaleRefresh!: (value: { ok: boolean; json: () => Promise<unknown> }) => void;
    const staleRefresh = new Promise<{ ok: boolean; json: () => Promise<unknown> }>((resolve) => { releaseStaleRefresh = resolve; });
    const fetchMock = vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.includes("/cart/lines/line-9")) {
        const body = JSON.parse(String(init?.body)) as { qty: number };
        return Promise.resolve({ ok: true, json: async () => snapshot(body.qty) });
      }
      if (url.includes("/cart/snapshot")) {
        const snapshotCalls = fetchMock.mock.calls.filter((call) => String(call[0]).includes("/cart/snapshot")).length;
        if (snapshotCalls === 1) {
          // First call: the slow cart:open refresh. Abort rejects it.
          return new Promise((resolve, reject) => {
            const signal = init?.signal as AbortSignal | undefined;
            if (signal?.aborted) { reject(new DOMException("aborted", "AbortError")); return; }
            signal?.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError")), { once: true });
            staleRefresh.then(resolve);
          });
        }
        return Promise.resolve({ ok: true, json: async () => snapshot(1) });
      }
      return Promise.reject(new Error(`unexpected fetch ${url}`));
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<CartDrawer currency="USD" />);
    act(() => {
      window.dispatchEvent(new CustomEvent("cart:open", { detail: { line: { name: "Gift Wrapping Service", slug: "gift-wrapping-service", quantity: 1, unitPriceMinor: 500, currency: "USD" } } }));
    });
    expect(await screen.findByText("Gift Wrapping Service")).toBeInTheDocument();
    expect(screen.getByText("× 1")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: /increase quantity: gift wrapping service/i }));
    await waitFor(() => expect(screen.getByText("× 2")).toBeInTheDocument());
    const patch = fetchMock.mock.calls.find((call) => call[1]?.method === "PATCH");
    expect(JSON.parse(String(patch?.[1]?.body))).toEqual({ qty: 2 });

    // The stale refresh finally resolves with the pre-PATCH qty 1 snapshot.
    act(() => { releaseStaleRefresh({ ok: true, json: async () => snapshot(1) }); });
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(screen.getByText("× 2")).toBeInTheDocument();
  });
});
