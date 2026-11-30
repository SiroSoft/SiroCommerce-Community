import { describe, expect, it } from "vitest";
import { render } from "@testing-library/react";
import { ProductDecisionPanel } from "@/components/ProductDecisionPanel";
import type { Product } from "@/types";

const mockProduct: Product = {
  id: "p1", name: "Test", slug: "test", status: "active", productType: "simple", capability: "available", category: "test", categoryName: "Test", description: "Desc", price: 1000, currency: "VND", image: "/test.jpg", imageAlt: "Test", rating: 4, reviewCount: 1, tags: [],
};

describe("R9 storefront UI tokens — button, booking, card, table", () => {
  it("product decision panel has quantity and add button with token classes", () => {
    const { container } = render(<ProductDecisionPanel product={mockProduct} />);
    expect(container.innerHTML).toMatch(/quantity-control|detail-add|button/);
    expect(container.innerHTML).toMatch(/quantity-control|detail-add/);
  });
  it("booking product renders slot picker with real layout classes", () => {
    const bookingProduct: Product = { ...mockProduct, productType: "booking", bookingSlots: [{ id: "s1", variant_id: "v1", starts_at: new Date().toISOString(), ends_at: new Date(Date.now()+3600000).toISOString(), capacity: 5 }] };
    const { container } = render(<ProductDecisionPanel product={bookingProduct} />);
    expect(container.innerHTML).toMatch(/Choose a slot|booking-slot/);
    expect(container.innerHTML).toMatch(/booking-slots/);
  });
  it("decision panel uses real classes, no Tailwind utilities", () => {
    // C8: the old test rendered a fixture <div className="detail-info p-6
    // space-y-4 gap-2"> and asserted its own classes — it proved nothing.
    // This storefront has no Tailwind; a utility token in real output is a
    // missing-style bug (see the booking slots, which used `grid gap-2`).
    const { container } = render(<ProductDecisionPanel product={mockProduct} />);
    expect(container.innerHTML).toMatch(/detail-add-form|quantity-control/);
    expect(container.innerHTML).not.toMatch(/gap-2|space-y-4|"p-6"| p-6 /);
  });
});
