import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { Header } from "@/components/Header";

vi.mock("next/link", () => ({ default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => <a {...props} href={props.href}>{children}</a> }));
vi.mock("next/navigation", () => ({ usePathname: () => "/category/new" }));

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function openMobileMenu() {
  fireEvent.click(screen.getByRole("button", { name: "Open navigation menu" }));
  return screen.getAllByRole("button", { name: "Collection" }).find((button) => button.getAttribute("aria-controls") === "sf-mobile-categories")!;
}

beforeEach(() => {
  window.sessionStorage.clear();
  document.cookie = "siro_bag_count=; path=/; max-age=0";
});

afterEach(() => {
  document.body.innerHTML = "";
  window.sessionStorage.clear();
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("Header coverage gaps", () => {
  it("falls back to zero when the session cart cannot be read", () => {
    // NOTE: vi.spyOn(window.sessionStorage, "getItem") silently no-ops in
    // this jsdom setup (getItem lives behind a getter), so the whole
    // storage object is stubbed instead — this is what actually drives the
    // readCartCount catch (Header.tsx:27).
    const calls: string[] = [];
    vi.stubGlobal("sessionStorage", {
      getItem: (key: string) => {
        calls.push(key);
        throw new Error("denied");
      },
      setItem: () => undefined,
      removeItem: () => undefined,
      clear: () => undefined,
      length: 0,
      key: () => null,
    });
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    expect(calls).toContain("siro.purchase.cart-line");
    expect(screen.getByRole("link", { name: "Open shopping bag" })).toBeInTheDocument();
  });

  it("derives mega-menu categories from configured navigation, deduping and capping at six", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    const items = [
      { label: "New", href: "/category/new" },
      { label: "Apparel", href: "/category/apparel" },
      { label: "Apparel again", href: "/category/apparel" },
      { label: "Home", href: "/category/home" },
      { label: "Not a category", href: "/about" },
      { label: "Wellness", href: "/category/wellness" },
      { label: "Accessories", href: "/category/accessories" },
      { label: "Sale", href: "/category/sale" },
      { label: "Extra", href: "/category/extra" },
      { label: "Too many", href: "/category/too-many" },
    ];
    render(<Header config={{ brand: { name: "Field Notes", wordmark: "field/notes", logoUrl: "/logo.svg" }, navigation: { menuKey: "primary", items } }} />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    const panel = document.getElementById("sf-mobile-categories")!;
    const links = [...panel.querySelectorAll("a")].map((a) => a.getAttribute("href"));
    expect(links).toEqual([
      "/category/new", "/category/apparel", "/category/home",
      "/category/wellness", "/category/accessories", "/category/sale",
    ]);
  });

  it("replaces navigation categories with remote catalog categories", async () => {
    const fetchMock = vi.fn(async () => jsonResponse({
      data: [
        { category: "apparel", category_name: "Apparel" },
        { category: "home", categoryName: "Home & Living" },
        { category: "wellness" },
        { category: "apparel", category_name: "Duplicate" },
        { category: "   ", category_name: "Blank" },
        null,
        { category: 42 },
        { category: "a" }, { category: "b" }, { category: "c" }, { category: "d" }, { category: "e" }, { category: "f" },
      ],
    }));
    vi.stubGlobal("fetch", fetchMock);
    render(<Header />);
    const trigger = openMobileMenu();
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    fireEvent.click(trigger);
    const panel = document.getElementById("sf-mobile-categories")!;
    await waitFor(() => expect(panel.querySelectorAll("a")).toHaveLength(6));
    // Remote labels are localized: known categories keep /category/ hrefs,
    // unknown ones fall back to a search facet URL. The cap at six is what
    // matters here — duplicates, blanks and non-objects were all dropped.
    const links = [...panel.querySelectorAll("a")].map((a) => a.getAttribute("href"));
    expect(links).toHaveLength(6);
    expect(links).toContain("/category/apparel");
    expect(links).toContain("/category/home-living");
    expect(screen.getByRole("link", { name: "Home & Living Collection" })).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "wellness Collection" })).toBeInTheDocument();
  });

  it("keeps navigation categories when the catalog request fails", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(null, 500)));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    expect(screen.getByRole("link", { name: "Apparel Collection" })).toBeInTheDocument();
  });

  it("keeps navigation categories when the catalog body is not JSON", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => new Response("not json", { status: 200 })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    expect(screen.getByRole("link", { name: "Apparel Collection" })).toBeInTheDocument();
  });

  it("opens the mega menu on ArrowDown and focuses the first link", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.keyDown(trigger, { key: "ArrowDown" });
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByRole("link", { name: "Apparel Collection" })).toHaveFocus();
  });

  it("focuses the first link on ArrowDown while the mega menu is open", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(trigger, { key: "ArrowDown" });
    expect(screen.getByRole("link", { name: "Apparel Collection" })).toHaveFocus();
  });

  it("closes the mega menu on Escape from the trigger and on Escape from the panel", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(trigger, { key: "Escape" });
    expect(trigger).toHaveAttribute("aria-expanded", "false");
    expect(trigger).toHaveFocus();

    fireEvent.click(trigger);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    const panel = document.getElementById("sf-mobile-categories")!.closest(".sf-mega")!;
    fireEvent.keyDown(panel, { key: "Escape" });
    expect(trigger).toHaveAttribute("aria-expanded", "false");
  });

  it("closes the mega menu on pointer down outside it", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
    fireEvent.pointerDown(document.body);
    expect(trigger).toHaveAttribute("aria-expanded", "false");
  });

  it("keeps the mega menu open on pointer down inside it", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    fireEvent.pointerDown(trigger);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
  });

  it("runs the hover handlers without opening on the mobile mega menu", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    Object.defineProperty(window, "matchMedia", {
      configurable: true,
      value: vi.fn(() => ({ matches: true, addEventListener: () => undefined, removeEventListener: () => undefined })),
    });
    render(<Header />);
    const trigger = openMobileMenu();
    const mega = document.getElementById("sf-mobile-categories")!.closest(".sf-mega")!;
    // The mobile instance ignores hover for opening…
    fireEvent.mouseEnter(mega);
    expect(trigger).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(trigger);
    // …and for closing: mouse leave leaves the open menu alone.
    fireEvent.mouseLeave(mega);
    expect(trigger).toHaveAttribute("aria-expanded", "true");
  });

  it("opens on focus and closes on blur outside the mega menu", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    Object.defineProperty(window, "matchMedia", {
      configurable: true,
      value: vi.fn(() => ({ matches: false, addEventListener: () => undefined, removeEventListener: () => undefined })),
    });
    render(<Header />);
    const trigger = openMobileMenu();
    const mega = document.getElementById("sf-mobile-categories")!.closest(".sf-mega")!;
    fireEvent.focus(mega);
    expect(trigger).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(trigger);
    fireEvent.blur(mega, { relatedTarget: document.body });
    expect(trigger).toHaveAttribute("aria-expanded", "false");
  });

  it("closes the mega menu when a category link is clicked", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    fireEvent.click(screen.getByRole("link", { name: "Apparel Collection" }));
    expect(trigger).toHaveAttribute("aria-expanded", "false");
  });

  it("keeps the mega menu open on keyboard activation while it is already open", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const trigger = openMobileMenu();
    fireEvent.click(trigger);
    // Keyboard activation (detail 0) on an open menu keeps it open.
    fireEvent.click(trigger, { detail: 0 });
    expect(trigger).toHaveAttribute("aria-expanded", "true");
  });

  it("updates the bag count from bag-updated events, capping at 99", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const bag = screen.getByRole("link", { name: "Open shopping bag" });
    expect(bag).toHaveAttribute("aria-label", "Open shopping bag");
    window.dispatchEvent(new CustomEvent("siro:bag-updated", { detail: 5 }));
    await waitFor(() => expect(screen.getByRole("link", { name: /Open shopping bag, 5 items/ })).toBeInTheDocument());
    window.dispatchEvent(new CustomEvent("siro:bag-updated", { detail: 150 }));
    await waitFor(() => expect(screen.getByRole("link", { name: /Open shopping bag, 99 items/ })).toBeInTheDocument());
    window.dispatchEvent(new CustomEvent("siro:bag-updated", { detail: "bad" }));
    await waitFor(() => expect(screen.getByRole("link", { name: "Open shopping bag" })).toBeInTheDocument());
    window.dispatchEvent(new CustomEvent("siro:bag-updated", { detail: 1 }));
    await waitFor(() => expect(screen.getByRole("link", { name: /Open shopping bag, 1 item$/ })).toBeInTheDocument());
  });

  it("traps Tab focus inside the open mobile menu", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    const toggle = screen.getByRole("button", { name: "Open navigation menu" });
    fireEvent.click(toggle);
    const nav = document.getElementById("primary-navigation")!;
    const nodes = [toggle, ...nav.querySelectorAll<HTMLElement>("a[href], button:not([disabled])")];
    expect(nodes.length).toBeGreaterThan(2);
    const first = nodes[0]!;
    const last = nodes[nodes.length - 1]!;

    // Focus outside the menu: Tab wraps to the first node, Shift+Tab to the last.
    (document.activeElement as HTMLElement | null)?.blur?.();
    document.body.focus();
    fireEvent.keyDown(document, { key: "Tab" });
    expect(first).toHaveFocus();
    document.body.focus();
    fireEvent.keyDown(document, { key: "Tab", shiftKey: true });
    expect(last).toHaveFocus();

    // On the last node, Tab wraps to the first.
    last.focus();
    fireEvent.keyDown(document, { key: "Tab" });
    expect(first).toHaveFocus();

    // On the first node, Shift+Tab wraps to the last.
    first.focus();
    fireEvent.keyDown(document, { key: "Tab", shiftKey: true });
    expect(last).toHaveFocus();

    // Non-Tab keys do not move focus.
    first.focus();
    fireEvent.keyDown(document, { key: "Enter" });
    expect(first).toHaveFocus();
  });

  it("closes the mobile menu on Escape and restores the body overflow", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ data: [] })));
    render(<Header />);
    fireEvent.click(screen.getByRole("button", { name: "Open navigation menu" }));
    expect(document.body.style.overflow).toBe("hidden");
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(document.body.style.overflow).toBe(""));
    expect(screen.getByRole("button", { name: "Open navigation menu" })).toHaveFocus();
  });
});
