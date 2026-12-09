import { describe, expect, it } from "vitest";
import { addToCart, cartTotals, cashChange, overStockLines, setLineQty } from "@/modules/pos/cart";
import type { PosProduct } from "@/services/pos.service";
import en from "@/locales/en";
import vi from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const product = (overrides: Partial<PosProduct> = {}): PosProduct => ({
  variant_id: "var-1",
  product_id: "prod-1",
  name: "Blue Shirt",
  sku: "SHIRT-BLU-M",
  barcode: null,
  price_minor: 100000,
  available: 10,
  currency: "VND",
  ...overrides,
});

describe("pos cart helpers", () => {
  it("adds and merges lines by variant", () => {
    let lines = addToCart([], product());
    lines = addToCart(lines, product());
    lines = addToCart(lines, product({ variant_id: "var-2", sku: "HAT-RED", price_minor: 50000 }));
    expect(lines).toHaveLength(2);
    expect(lines[0].qty).toBe(2);
    expect(lines[1].qty).toBe(1);
  });

  it("setLineQty updates and removes at zero", () => {
    let lines = addToCart([], product());
    lines = setLineQty(lines, "var-1", 3);
    expect(lines[0].qty).toBe(3);
    lines = setLineQty(lines, "var-1", 0);
    expect(lines).toHaveLength(0);
  });

  it("totals mirror backend discount rounding (half-up minor unit)", () => {
    const lines = addToCart([], product({ price_minor: 99999 }));
    // 10% of 99999 = 9999.9 -> 10000 half-up, same as intdiv(x*10+50,100).
    expect(cartTotals(lines, 10)).toEqual({
      subtotalMinor: 99999,
      discountPercent: 10,
      discountMinor: 10000,
      grandTotalMinor: 89999,
    });
    expect(cartTotals(lines, 0).grandTotalMinor).toBe(99999);
    expect(cartTotals(lines, 100).grandTotalMinor).toBe(0);
    expect(cartTotals(lines, 150).discountPercent).toBe(100);
  });

  it("cash change only when tendered covers the total", () => {
    expect(cashChange(180000, 200000)).toBe(20000);
    expect(cashChange(180000, 180000)).toBe(0);
    expect(cashChange(180000, 100000)).toBeNull();
    expect(cashChange(180000, null)).toBeNull();
  });

  it("flags lines over reported stock", () => {
    let lines = addToCart([], product({ available: 1 }));
    lines = setLineQty(lines, "var-1", 2);
    expect(overStockLines(lines)).toHaveLength(1);
    lines = setLineQty(lines, "var-1", 1);
    expect(overStockLines(lines)).toHaveLength(0);
  });
});

describe("pos locale parity", () => {
  it("all five locales carry the same pos keys with real copy", () => {
    const keys = Object.keys(en.pos).sort();
    expect(keys.length).toBeGreaterThan(30);
    for (const dict of [vi, de, ja, zh]) {
      expect(Object.keys(dict.pos).sort()).toEqual(keys);
      for (const key of keys) {
        const value = (dict.pos as Record<string, string>)[key];
        expect(typeof value).toBe("string");
        expect(value.length).toBeGreaterThan(0);
      }
    }
    // Vietnamese is a real translation, not the English fallback.
    expect(vi.pos.title).not.toBe(en.pos.title);
    expect(vi.pos.completeSale).not.toBe(en.pos.completeSale);
  });
});
