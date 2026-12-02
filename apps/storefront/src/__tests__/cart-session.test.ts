import { describe, expect, it } from "vitest";
import { toCartSnapshot, toDisplayCart } from "@/lib/cart-session";

/**
 * Regression test for the cart money bug (user shot 4): the commerce API
 * returns cart lines with `qty` (see CartService::show), not `quantity`.
 * Reading `quantity` made every line display qty 1 while the server
 * line_total stayed correct for the real qty (e.g. $59.00 each x qty 1 =
 * $177.00, where 177 = 3 x 59).
 */
describe("toCartSnapshot with the real commerce payload", () => {
  const payload = {
    currency: "USD",
    lines: [
      {
        id: "line-sling",
        variant_id: "v-sling",
        product_id: "p-sling",
        slug: "lined-leather-utility-sling",
        name: "Lined Leather Utility Sling",
        image: "/catalog/b2c/lined-leather-utility-sling-front.webp",
        qty: 3,
        unit_price: 5900,
        line_total: 17700,
      },
      {
        id: "line-rosehip",
        variant_id: "v-rosehip",
        product_id: "p-rosehip",
        slug: "calming-rosehip-body-wash",
        name: "Calming Rosehip Body Wash",
        image: "/catalog/b2c/calming-rosehip-body-wash-front.webp",
        qty: 1,
        unit_price: 1900,
        line_total: 1900,
      },
    ],
    subtotal: 19600,
  };

  it("reads qty from the server payload, not a hardcoded 1", () => {
    const snapshot = toCartSnapshot("cart_12345678", payload, "USD", "token-1");
    expect(snapshot.lines).toHaveLength(2);
    expect(snapshot.lines[0]?.quantity).toBe(3);
    expect(snapshot.lines[0]?.unitPriceMinor).toBe(5900);
    expect(snapshot.lines[0]?.lineTotalMinor).toBe(17700);
    expect(snapshot.lines[1]?.quantity).toBe(1);
    expect(snapshot.subtotalMinor).toBe(19600);
  });

  it("keeps unit price x displayed quantity consistent with the server line total", () => {
    const snapshot = toCartSnapshot("cart_12345678", payload, "USD", "token-1");
    for (const line of snapshot.lines) {
      expect(line.unitPriceMinor * line.quantity).toBe(line.lineTotalMinor);
    }
  });

  it("exposes the real quantities (and bag count) through the display cart", () => {
    const snapshot = toCartSnapshot("cart_12345678", payload, "USD", "token-1");
    const display = toDisplayCart(snapshot);
    expect(display.lines[0]?.quantity).toBe(3);
    expect(display.lines[0]?.line_total.amount_minor).toBe(17700);
    expect(display.lines.reduce((sum, line) => sum + line.quantity, 0)).toBe(4);
    expect(display.subtotal.amount_minor).toBe(19600);
  });

  it("still accepts the legacy `quantity` key as a fallback", () => {
    const legacy = { currency: "USD", lines: [{ product_id: "p-1", name: "Legacy", quantity: 2, unit_price: 100, line_total: 200 }], subtotal: 200 };
    expect(toCartSnapshot("cart_12345678", legacy, "USD").lines[0]?.quantity).toBe(2);
  });
});
