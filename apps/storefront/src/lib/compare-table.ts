import type { Product } from "@/types";

/**
 * Pure attribute-table builder for the compare modal (no React, no I/O —
 * unit-tested directly). Input is the rehydrated `Product[]` from the
 * product API; variant options, pricing tiers, bundles, subscriptions and
 * flash sales are NOT attribute rows (spec §5.3).
 */

export type CompareAttributeRow = {
  /** Normalised grouping key (trim + lowercase). */
  key: string;
  /** Display casing: the first-seen original name. */
  displayName: string;
  /** One value per product, in column order; null = the product has no such attribute. */
  values: (string | null)[];
  /** True when the row is not identical across every product. */
  differs: boolean;
};

export type CompareTable = {
  /** Differing rows, in first-seen attribute order. */
  rows: CompareAttributeRow[];
  /** Rows identical across every compared product (default collapsed). */
  sameRows: CompareAttributeRow[];
  /** False when no attribute name is present on ≥2 products — the attribute
   * section is omitted entirely and only fixed rows render. */
  hasSharedAttributes: boolean;
};

export function normalizeAttributeName(name: string): string {
  return name.trim().toLowerCase();
}

function normalizeValue(value: string): string {
  return value.trim().toLowerCase();
}

export function buildCompareTable(products: Product[]): CompareTable {
  const order: string[] = [];
  const byKey = new Map<string, { displayName: string; values: (string | null)[] }>();

  products.forEach((product, productIndex) => {
    for (const attribute of product.attributes ?? []) {
      const key = normalizeAttributeName(attribute.name);
      if (key === "") continue;
      let row = byKey.get(key);
      if (!row) {
        row = { displayName: attribute.name.trim(), values: products.map(() => null) };
        byKey.set(key, row);
        order.push(key);
      }
      // First non-null value wins for the cell (the API yields one value
      // per name; a duplicate name keeps the first).
      if (row.values[productIndex] === null) {
        row.values[productIndex] = attribute.value.trim();
      }
    }
  });

  const rows: CompareAttributeRow[] = [];
  const sameRows: CompareAttributeRow[] = [];
  let hasSharedAttributes = false;

  for (const key of order) {
    const row = byKey.get(key);
    if (!row) continue;
    const present = row.values.filter((value): value is string => value !== null);
    if (present.length >= 2) hasSharedAttributes = true;
    const first = present[0];
    const identical =
      present.length === products.length &&
      first !== undefined &&
      present.every((value) => normalizeValue(value) === normalizeValue(first));
    const entry: CompareAttributeRow = {
      key,
      displayName: row.displayName,
      values: row.values,
      differs: !identical,
    };
    if (identical) {
      sameRows.push(entry);
    } else {
      rows.push(entry);
    }
  }

  return { rows, sameRows, hasSharedAttributes };
}
