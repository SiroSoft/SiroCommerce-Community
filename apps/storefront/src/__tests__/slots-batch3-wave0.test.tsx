import "@testing-library/jest-dom/vitest";
import { cleanup, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { ProductCard } from "@/components/ProductCard";
import { LocaleProvider } from "@/lib/i18n-client";
import {
  SLOT_NAMES,
  Slot,
  SlotProvider,
  createSlotRegistry,
  isSlotName,
} from "@/slots";
import type { SlotComponent, SlotProps } from "@/slots";
import type { Product } from "@/types";

vi.mock("next/link", () => ({
  default: ({ children, ...props }: React.PropsWithChildren<{ href: string }>) => (
    <a {...props} href={props.href}>
      {children}
    </a>
  ),
}));

afterEach(cleanup);

/** Marker that echoes the slot data it received, so tests prove the wiring. */
function dataMarker(label: string): SlotComponent {
  function Marker(props: SlotProps) {
    const data = (props.data ?? {}) as Record<string, unknown>;
    return (
      <span
        data-slot-item
        data-testid={`slot-${label}`}
        data-product-id={String(data.productId ?? "")}
        data-product-slug={String(data.productSlug ?? "")}
      >
        {label}
      </span>
    );
  }
  return Marker;
}

const cardProduct: Product = {
  id: "p1",
  name: "Silk slip dress",
  slug: "silk-slip-dress",
  status: "active",
  productType: "simple",
  capability: "available",
  category: "beauty",
  categoryName: "Beauty",
  description: "A fluid dress.",
  price: 12000,
  currency: "USD",
  image: "/dress.svg",
  imageAlt: "Silk dress",
  rating: 4.6,
  reviewCount: 24,
  tags: ["new"],
};

describe("batch 3 wave-0 slot product-card.actions (SPEC-product-compare §5.1/§14)", () => {
  it("declares the new slot name and accepts it", () => {
    expect(SLOT_NAMES).toContain("product-card.actions");
    expect(isSlotName("product-card.actions")).toBe(true);
    // The pre-existing product-card slot (badge site, inside the link) is untouched.
    expect(isSlotName("product-card")).toBe(true);
  });

  it("renders product-card.actions registrations in ascending priority order", () => {
    const registry = createSlotRegistry({
      "product-card.actions": [
        { id: "second", priority: 20, component: dataMarker("second") },
        { id: "first", priority: 10, component: dataMarker("first") },
      ],
    });
    const { container } = render(
      <SlotProvider registry={registry}>
        <Slot name="product-card.actions" />
      </SlotProvider>,
    );
    const labels = Array.from(container.querySelectorAll("[data-slot-item]")).map(
      (item) => item.textContent,
    );
    expect(labels).toEqual(["first", "second"]);
  });

  it("renders the product-card.actions slot inside .product-actions with product data, outside the product link", () => {
    const registry = createSlotRegistry({
      "product-card.actions": [
        { id: "siro/product-compare@1", priority: 100, component: dataMarker("card-compare") },
      ],
    });
    const { container } = render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <ProductCard product={cardProduct} />
        </SlotProvider>
      </LocaleProvider>,
    );
    const marker = screen.getByTestId("slot-card-compare");
    expect(marker).toBeInTheDocument();
    expect(marker).toHaveAttribute("data-product-id", "p1");
    expect(marker).toHaveAttribute("data-product-slug", "silk-slip-dress");
    // The marker must sit in .product-actions, next to the wishlist button —
    // and NOT be a descendant of the product <a> (interactive content is
    // forbidden inside the link, SPEC-product-compare §1.2).
    expect(marker.closest(".product-actions")).not.toBeNull();
    expect(marker.closest("a")).toBeNull();
    expect(container.querySelector(".product-actions")?.contains(marker)).toBe(true);
  });

  it("keeps the product-card badge slot in the image frame when both slots are registered", () => {
    const registry = createSlotRegistry({
      "product-card": [
        { id: "siro/product-labels@1", priority: 10, component: dataMarker("card-badge") },
      ],
      "product-card.actions": [
        { id: "siro/product-compare@1", priority: 100, component: dataMarker("card-compare") },
      ],
    });
    const { container } = render(
      <LocaleProvider locale="en">
        <SlotProvider registry={registry}>
          <ProductCard product={cardProduct} />
        </SlotProvider>
      </LocaleProvider>,
    );
    const badge = screen.getByTestId("slot-card-badge");
    const compare = screen.getByTestId("slot-card-compare");
    // Labels badge stays in the image frame; compare toggle stays in actions.
    expect(badge.closest(".product-image")).not.toBeNull();
    expect(compare.closest(".product-actions")).not.toBeNull();
    expect(container.querySelector(".product-meta")?.contains(badge)).toBe(false);
    expect(container.querySelector(".product-meta")?.contains(compare)).toBe(false);
  });

  it("renders the card with no actions-slot registration and no crash", () => {
    const { container } = render(
      <LocaleProvider locale="en">
        <SlotProvider registry={createSlotRegistry({})}>
          <ProductCard product={cardProduct} />
        </SlotProvider>
      </LocaleProvider>,
    );
    expect(container.querySelector(".product-actions")).not.toBeNull();
    expect(screen.queryByTestId("slot-card-compare")).not.toBeInTheDocument();
  });
});
