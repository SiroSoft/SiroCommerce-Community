import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ProductCard } from "@/components/ProductCard";
import { LocaleProvider } from "@/lib/i18n-client";
import { Slot, SlotProvider, createSlotRegistry } from "@/slots";
import { catalog } from "@/services/catalog";
import { addCompareProduct, productCompareKey } from "@/lib/product-compare";
import { CompareTray } from "@/plugins/product-compare";
import { productCompareCardRegistration, productComparePdpRegistration } from "@/plugins/product-compare/register";
import { resetCompareSettingsCache } from "@/plugins/product-compare/settings";
import { resetCompareListStore } from "@/plugins/product-compare/store";
import type { Product } from "@/types";

vi.mock("next/link", () => ({
  default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => (
    <a {...props} href={props.href}>
      {children}
    </a>
  ),
}));

vi.mock("@/services/catalog", () => ({ catalog: vi.fn() }));

const mockCatalog = vi.mocked(catalog);
const API_BASE = "http://localhost:8092";

function apiProduct(slug: string): Product {
  return {
    id: slug,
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
    reviewCount: 12,
    tags: [],
    defaultVariantId: `v-${slug}`,
    attributes: [
      { name: "Material", value: "Linen" },
      { name: "Warranty", value: "2 years" },
    ],
    vendor: { id: "vendor-1", name: "Atelier" },
  } as Product;
}

function seedList(slugs: string[]): void {
  slugs.forEach((slug, index) => {
    addCompareProduct(
      { slug, name: `Product ${slug}`, image: `/${slug}.svg`, imageAlt: `Product ${slug}`, priceMinor: 12000, currency: "USD", addedAt: 1000 + index },
      4,
    );
  });
}

function mockSettings(settings: Record<string, unknown> | null, fail = false) {
  const fetchMock = vi.fn(async (url: string) => {
    if (fail) throw new Error("network down");
    if (url.includes("/api/ext/siro/product-compare/public")) {
      return { ok: true, json: async () => ({ success: true, data: settings }) };
    }
    return { ok: false, json: async () => ({}) };
  });
  vi.stubGlobal("fetch", fetchMock);
  return fetchMock;
}

const activeSettings = { active: true, max_items: 4, highlight_differences: true, show_on_cards: true };

describe("product-compare toggles + tray + modal", () => {
  beforeEach(() => {
    window.localStorage.clear();
    resetCompareSettingsCache();
    resetCompareListStore();
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL = API_BASE;
    mockCatalog.mockReturnValue({ getProduct: async () => undefined } as unknown as ReturnType<typeof catalog>);
  });

  afterEach(() => {
    cleanup();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    window.localStorage.clear();
    delete process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL;
  });

  it("card toggle renders in product-card.actions outside the product link", async () => {
    mockSettings(activeSettings);
    const registry = createSlotRegistry({
      "product-card.actions": [productCompareCardRegistration],
    });
    const cardProduct = apiProduct("silk-slip-dress");
    const { container } = render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <ProductCard product={cardProduct} />
        </SlotProvider>
      </LocaleProvider>,
    );
    const toggle = await waitFor(() => screen.getByRole("button", { name: "Add Silk Slip Dress to compare" }));
    expect(toggle).toBeInTheDocument();
    expect(toggle.closest(".product-actions")).not.toBeNull();
    expect(toggle.closest("a")).toBeNull();
    expect(container.querySelector(".product-actions")?.contains(toggle)).toBe(true);
  });

  it("card toggle adds on click (fetch on click only) and flips aria-pressed", async () => {
    mockSettings(activeSettings);
    mockCatalog.mockReturnValue({
      getProduct: async (slug: string) => (slug === "silk-slip-dress" ? apiProduct(slug) : undefined),
    } as unknown as ReturnType<typeof catalog>);
    const registry = createSlotRegistry({ "product-card.actions": [productCompareCardRegistration] });
    render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <Slot name="product-card.actions" data={{ productId: "p1", productSlug: "silk-slip-dress" }} />
        </SlotProvider>
      </LocaleProvider>,
    );
    const toggle = await waitFor(() => screen.getByRole("button", { name: "Add Silk Slip Dress to compare" }));
    expect(mockCatalog).not.toHaveBeenCalled();
    fireEvent.click(toggle);
    await waitFor(() => expect(screen.getByRole("button", { name: "Remove Product silk-slip-dress from compare" })).toBeInTheDocument());
    expect(toggle).toHaveAttribute("aria-pressed", "true");
    expect(mockCatalog).toHaveBeenCalled();
    const stored = JSON.parse(window.localStorage.getItem(productCompareKey) ?? "[]") as { slug: string }[];
    expect(stored.map((item) => item.slug)).toEqual(["silk-slip-dress"]);
  });

  it("PDP toggle and card toggle share one list", async () => {
    mockSettings(activeSettings);
    mockCatalog.mockReturnValue({
      getProduct: async (slug: string) => apiProduct(slug),
    } as unknown as ReturnType<typeof catalog>);
    const registry = createSlotRegistry({
      "product-card.actions": [productCompareCardRegistration],
      "pdp.below-atc": [productComparePdpRegistration],
    });
    render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <Slot name="product-card.actions" data={{ productId: "p1", productSlug: "linen-shirt" }} />
          <Slot name="pdp.below-atc" data={{ productId: "p1", productSlug: "linen-shirt", category: "collection" }} />
        </SlotProvider>
      </LocaleProvider>,
    );
    const toggles = await waitFor(() => screen.getAllByRole("button", { name: "Add Linen Shirt to compare" }));
    expect(toggles).toHaveLength(2);
    fireEvent.click(toggles[1]!);
    await waitFor(() =>
      expect(screen.getAllByRole("button", { name: "Remove Product linen-shirt from compare" })).toHaveLength(2),
    );
  });

  it("adding a 5th product at 4/4 shows 'Compare is full' and changes nothing", async () => {
    mockSettings(activeSettings);
    seedList(["a", "b", "c", "d"]);
    mockCatalog.mockReturnValue({
      getProduct: async (slug: string) => apiProduct(slug),
    } as unknown as ReturnType<typeof catalog>);
    const registry = createSlotRegistry({ "product-card.actions": [productCompareCardRegistration] });
    render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <Slot name="product-card.actions" data={{ productId: "p5", productSlug: "e" }} />
        </SlotProvider>
      </LocaleProvider>,
    );
    const toggle = await waitFor(() => screen.getByRole("button", { name: "Add E to compare" }));
    fireEvent.click(toggle);
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Compare is full (4/4)"));
    const stored = JSON.parse(window.localStorage.getItem(productCompareKey) ?? "[]") as { slug: string }[];
    expect(stored.map((item) => item.slug)).toEqual(["a", "b", "c", "d"]);
  });

  it("tray is hidden when empty; at 1 Compare is disabled with 'add 1 more'; Clear empties", async () => {
    mockSettings(activeSettings);
    const { container, rerender } = render(
      <LocaleProvider locale="en">
        <CompareTray locale="en" />
      </LocaleProvider>,
    );
    await waitFor(() => expect(screen.queryByLabelText("Compare tray")).not.toBeInTheDocument());
    expect(container.querySelector(".sf-compare-tray")).toBeNull();

    seedList(["lamp-a"]);
    rerender(
      <LocaleProvider locale="en">
        <CompareTray locale="en" />
      </LocaleProvider>,
    );
    await waitFor(() => expect(screen.getByLabelText("Compare tray")).toBeInTheDocument());
    expect(screen.getByText("1 of 4 — add 1 more")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Compare" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Clear compare list" }));
    await waitFor(() => expect(screen.queryByLabelText("Compare tray")).not.toBeInTheDocument());
    expect(window.localStorage.getItem(productCompareKey)).toBeNull();
  });

  it("modal opens at 2+ with the attribute table, diff highlight, same-for-all and missing cells", async () => {
    mockSettings(activeSettings);
    seedList(["lamp-a", "lamp-b"]);
    const productA = apiProduct("lamp-a");
    const productB: Product = {
      ...apiProduct("lamp-b"),
      attributes: [
        { name: "Material", value: "Cotton" },
        { name: "Warranty", value: "2 years" },
        { name: "Weight", value: "200g" },
      ],
    };
    mockCatalog.mockReturnValue({
      getProduct: async (slug: string) => (slug === "lamp-a" ? productA : slug === "lamp-b" ? productB : undefined),
    } as unknown as ReturnType<typeof catalog>);
    render(
      <LocaleProvider locale="en">
        <CompareTray locale="en" />
      </LocaleProvider>,
    );
    const compareButton = await waitFor(() => screen.getByRole("button", { name: "Compare" }));
    expect(compareButton).toBeEnabled();
    fireEvent.click(compareButton);
    const dialog = await waitFor(() => screen.getByRole("dialog", { name: "Compare products" }));
    expect(dialog).toBeInTheDocument();
    // Union: Material (differs), Warranty (same), Weight (missing on A).
    await waitFor(() => expect(screen.getByRole("rowheader", { name: "Material" })).toBeInTheDocument());
    expect(screen.getByRole("rowheader", { name: "Weight" })).toBeInTheDocument();
    const materialRow = screen.getByRole("rowheader", { name: "Material" }).closest("tr");
    expect(materialRow?.className).toContain("sf-compare-differs");
    expect(materialRow).toHaveAttribute("aria-label", "Differs across products");
    expect(screen.getByText("Linen")).toBeInTheDocument();
    expect(screen.getByText("Cotton")).toBeInTheDocument();
    expect(screen.getByText("—")).toBeInTheDocument();
    // Identical Warranty collapses into the disclosure, not the main table.
    expect(screen.queryByRole("rowheader", { name: "Warranty" })).not.toBeInTheDocument();
    expect(screen.getByText("Same for all (1)")).toBeInTheDocument();
    // Fixed rows present.
    expect(screen.getByRole("rowheader", { name: "Price" })).toBeInTheDocument();
    expect(screen.getByRole("rowheader", { name: "Rating" })).toBeInTheDocument();
    expect(screen.getByRole("rowheader", { name: "Availability" })).toBeInTheDocument();
    expect(screen.getByRole("rowheader", { name: "Vendor" })).toBeInTheDocument();
    expect(screen.getAllByRole("link", { name: "Product lamp-a" })).toHaveLength(2); // tray thumb + modal name
    // Esc closes and focus returns to the tray Compare button (2 products,
    // so Compare is still enabled).
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "Compare" }));
    // Reopen, then remove one column: modal stays open with the add-more prompt.
    fireEvent.click(screen.getByRole("button", { name: "Compare" }));
    await waitFor(() => expect(screen.getByRole("dialog", { name: "Compare products" })).toBeInTheDocument());
    fireEvent.click(screen.getByRole("button", { name: "Remove Product lamp-b" }));
    await waitFor(() => expect(screen.getByText("Add another product to compare")).toBeInTheDocument());
    expect(screen.getByRole("dialog", { name: "Compare products" })).toBeInTheDocument();
    // Esc with 1 product left: Compare is disabled, focus falls back to Clear.
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "Clear compare list" }));
  });

  it("zero shared attributes: no attribute section, notice + fixed rows only", async () => {
    mockSettings(activeSettings);
    seedList(["lamp-a", "lamp-b"]);
    const productA: Product = { ...apiProduct("lamp-a"), attributes: [{ name: "Voltage", value: "220V" }] };
    const productB: Product = { ...apiProduct("lamp-b"), attributes: [{ name: "Thread count", value: "400" }] };
    mockCatalog.mockReturnValue({
      getProduct: async (slug: string) => (slug === "lamp-a" ? productA : productB),
    } as unknown as ReturnType<typeof catalog>);
    render(
      <LocaleProvider locale="en">
        <CompareTray locale="en" />
      </LocaleProvider>,
    );
    fireEvent.click(await waitFor(() => screen.getByRole("button", { name: "Compare" })));
    await waitFor(() => expect(screen.getByRole("dialog", { name: "Compare products" })).toBeInTheDocument());
    await waitFor(() =>
      expect(screen.getByText("These products share no specifications — showing price, rating and availability.")).toBeInTheDocument(),
    );
    expect(screen.queryByRole("rowheader", { name: "Voltage" })).not.toBeInTheDocument();
    expect(screen.getByRole("rowheader", { name: "Price" })).toBeInTheDocument();
  });

  it("a slug that 404s at rehydration is dropped with a tray notice", async () => {
    mockSettings(activeSettings);
    seedList(["lamp-a", "gone"]);
    mockCatalog.mockReturnValue({
      getProduct: async (slug: string) => (slug === "lamp-a" ? apiProduct(slug) : undefined),
    } as unknown as ReturnType<typeof catalog>);
    render(
      <LocaleProvider locale="en">
        <CompareTray locale="en" />
      </LocaleProvider>,
    );
    fireEvent.click(await waitFor(() => screen.getByRole("button", { name: "Compare" })));
    await waitFor(() => expect(screen.getByText("1 product is no longer available and was removed.")).toBeInTheDocument());
    const stored = JSON.parse(window.localStorage.getItem(productCompareKey) ?? "[]") as { slug: string }[];
    expect(stored.map((item) => item.slug)).toEqual(["lamp-a"]);
  });

  it("show_on_cards=false hides card toggles but not the PDP toggle", async () => {
    mockSettings({ active: true, max_items: 4, highlight_differences: true, show_on_cards: false });
    const registry = createSlotRegistry({
      "product-card.actions": [productCompareCardRegistration],
      "pdp.below-atc": [productComparePdpRegistration],
    });
    render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <Slot name="product-card.actions" data={{ productId: "p1", productSlug: "linen-shirt" }} />
          <Slot name="pdp.below-atc" data={{ productId: "p1", productSlug: "linen-shirt", category: "collection" }} />
        </SlotProvider>
      </LocaleProvider>,
    );
    await waitFor(() => expect(screen.getByRole("button", { name: "Add Linen Shirt to compare" })).toBeInTheDocument());
    expect(screen.getAllByRole("button", { name: "Add Linen Shirt to compare" })).toHaveLength(1);
  });

  it("renders nothing when the public settings fetch fails (extension disabled)", async () => {
    const fetchMock = mockSettings(null, true);
    render(
      <LocaleProvider locale="en">
        <CompareTray locale="en" />
      </LocaleProvider>,
    );
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    expect(screen.queryByLabelText("Compare tray")).not.toBeInTheDocument();
  });
});
