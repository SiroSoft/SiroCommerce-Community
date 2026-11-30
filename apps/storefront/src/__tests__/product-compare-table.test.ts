import { describe, expect, it } from "vitest";
import { buildCompareTable } from "@/lib/compare-table";
import type { Product } from "@/types";

function product(slug: string, attributes: { name: string; value: string }[]): Product {
  return {
    id: slug,
    name: slug,
    slug,
    status: "active",
    productType: "simple",
    capability: "available",
    category: "collection",
    categoryName: "Collection",
    description: "",
    price: 1000,
    currency: "USD",
    image: "/x.svg",
    imageAlt: slug,
    rating: 0,
    reviewCount: 0,
    tags: [],
    attributes,
  } as Product;
}

describe("compare table builder (lib/compare-table)", () => {
  it("unions attribute names across products; missing cells are null", () => {
    const table = buildCompareTable([
      product("a", [
        { name: "Material", value: "Linen" },
        { name: "Weight", value: "200g" },
      ]),
      product("b", [{ name: "Material", value: "Cotton" }]),
    ]);
    expect(table.rows.map((row) => row.displayName)).toEqual(["Material", "Weight"]);
    expect(table.rows[0]?.values).toEqual(["Linen", "Cotton"]);
    expect(table.rows[1]?.values).toEqual(["200g", null]);
    expect(table.rows[0]?.differs).toBe(true);
    expect(table.rows[1]?.differs).toBe(true);
    expect(table.hasSharedAttributes).toBe(true);
    expect(table.sameRows).toEqual([]);
  });

  it("groups names case-insensitively, display casing is first-seen", () => {
    const table = buildCompareTable([
      product("a", [{ name: "Screen Size", value: "6.1-inch" }]),
      product("b", [{ name: "screen size", value: "6.7-inch" }]),
    ]);
    expect(table.rows).toHaveLength(1);
    expect(table.rows[0]?.displayName).toBe("Screen Size");
    expect(table.rows[0]?.values).toEqual(["6.1-inch", "6.7-inch"]);
  });

  it("identical rows collapse into Same for all; a row differing in one product stays and highlights", () => {
    const table = buildCompareTable([
      product("a", [
        { name: "Warranty", value: "2 years" },
        { name: "Colour", value: "Red" },
      ]),
      product("b", [
        { name: "Warranty", value: "2 years" },
        { name: "Colour", value: "Blue" },
      ]),
      product("c", [
        { name: "Warranty", value: "2 years" },
        { name: "Colour", value: "Red" },
      ]),
    ]);
    expect(table.sameRows.map((row) => row.displayName)).toEqual(["Warranty"]);
    expect(table.sameRows[0]?.differs).toBe(false);
    expect(table.rows.map((row) => row.displayName)).toEqual(["Colour"]);
    expect(table.rows[0]?.differs).toBe(true);
    expect(table.hasSharedAttributes).toBe(true);
  });

  it("values compare case-insensitively for the identical check", () => {
    const table = buildCompareTable([
      product("a", [{ name: "Material", value: "Linen" }]),
      product("b", [{ name: "Material", value: " linen " }]),
    ]);
    expect(table.sameRows).toHaveLength(1);
    expect(table.rows).toEqual([]);
  });

  it("zero shared attributes: disjoint sets omit the attribute section", () => {
    const table = buildCompareTable([
      product("a", [{ name: "Voltage", value: "220V" }]),
      product("b", [{ name: "Thread count", value: "400" }]),
    ]);
    expect(table.hasSharedAttributes).toBe(false);
    expect(table.rows.map((row) => row.displayName)).toEqual(["Voltage", "Thread count"]);
    expect(table.sameRows).toEqual([]);
  });

  it("a product with no attributes contributes only fixed rows", () => {
    const table = buildCompareTable([
      product("a", [{ name: "Material", value: "Linen" }]),
      product("b", []),
    ]);
    expect(table.rows.map((row) => row.displayName)).toEqual(["Material"]);
    expect(table.rows[0]?.values).toEqual(["Linen", null]);
    expect(table.hasSharedAttributes).toBe(false);
  });
});
