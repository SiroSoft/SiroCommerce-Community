import type { Product } from "@/types";

type FbtProduct = Pick<Product, "id" | "variantOptions" | "defaultVariantId">;

/**
 * Variant ids the PDP Frequently Bought Together block tries, in order.
 *
 * The affinity API is keyed by VARIANT id, so the product id alone never
 * yields rows — it is kept first only as the tolerated no-op the core API
 * already accepts. Simple products have no `variantOptions` (the parser
 * drops variants without named options), so without the `defaultVariantId`
 * fallback their block could never match anything (T-verify-3, coordinator
 * decision 27 Nov 2026: fix the page, do not accept variable-only).
 */
export function resolveFbtVariantIds(product: FbtProduct): string[] {
  const ids = [
    product.id,
    ...(product.variantOptions ?? []).map((option) => option.variantId),
    product.defaultVariantId,
  ].filter((id): id is string => typeof id === "string" && id !== "");
  return [...new Set(ids)];
}
