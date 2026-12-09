import type { PosProduct } from "@/services/pos.service";

/**
 * Pure till-cart math for the POS screen. The backend re-reads prices
 * and recomputes totals at sale time (server is the money truth); these
 * helpers only mirror the same arithmetic for display: subtotal, then a
 * whole-percent discount rounded half-up to the minor unit, matching
 * PosService::createSale.
 */
export type PosCartLine = {
  variantId: string;
  name: string;
  sku: string;
  priceMinor: number;
  available: number;
  qty: number;
};

export function addToCart(lines: PosCartLine[], product: PosProduct): PosCartLine[] {
  const existing = lines.find((line) => line.variantId === product.variant_id);
  if (existing) {
    return lines.map((line) =>
      line.variantId === product.variant_id ? { ...line, qty: Math.min(999, line.qty + 1) } : line,
    );
  }
  return [
    ...lines,
    {
      variantId: product.variant_id,
      name: product.name,
      sku: product.sku,
      priceMinor: product.price_minor,
      available: product.available,
      qty: 1,
    },
  ];
}

export function setLineQty(lines: PosCartLine[], variantId: string, qty: number): PosCartLine[] {
  if (!Number.isFinite(qty) || qty <= 0) {
    return lines.filter((line) => line.variantId !== variantId);
  }
  return lines.map((line) =>
    line.variantId === variantId ? { ...line, qty: Math.min(999, Math.floor(qty)) } : line,
  );
}

export function cartTotals(lines: PosCartLine[], discountPercent: number) {
  const subtotalMinor = lines.reduce((sum, line) => sum + line.priceMinor * line.qty, 0);
  const percent = Math.max(0, Math.min(100, Math.floor(discountPercent) || 0));
  // Half-up to the minor unit, same as the backend intdiv(x*pct+50, 100).
  const discountMinor = Math.floor((subtotalMinor * percent + 50) / 100);
  return {
    subtotalMinor,
    discountPercent: percent,
    discountMinor,
    grandTotalMinor: subtotalMinor - discountMinor,
  };
}

/** Change due for a cash tender; null when tendered is short/invalid. */
export function cashChange(grandTotalMinor: number, tenderedMinor: number | null): number | null {
  if (tenderedMinor === null || !Number.isFinite(tenderedMinor) || tenderedMinor < grandTotalMinor) {
    return null;
  }
  return tenderedMinor - grandTotalMinor;
}

/** Lines whose quantity exceeds the stock the search last reported. */
export function overStockLines(lines: PosCartLine[]): PosCartLine[] {
  return lines.filter((line) => line.qty > line.available);
}
