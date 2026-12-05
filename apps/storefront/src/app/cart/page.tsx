import type { Metadata } from "next";
import Link from "next/link";
import { Suspense } from "react";
import { PurchaseFlow } from "@/components/PurchaseFlow";
import { ProductGrid } from "@/components/ProductGrid";
import { loadCartSnapshot } from "@/lib/cart-server";
import { requestLocale, requestScope } from "@/lib/request-locale";
import { getCopy } from "@/lib/i18n";
import { toDisplayCart, type CartSnapshot } from "@/lib/cart-session";
import { catalog } from "@/services/catalog";
import { getConfiguredStorefrontConfig } from "@/services/storefront-config";
import { getPreviewTheme } from "@/services/preview-theme";
import { Slot } from "@/slots";
import type { Product } from "@/types";
export async function generateMetadata(): Promise<Metadata> { const copy = getCopy(await requestLocale()).purchase; return { title: copy.cartPageTitle, description: copy.cartPageDesc, robots: { index: false, follow: false } }; }

/**
 * Raw line variant ids from the cart snapshot. The display snapshot's
 * `productId` is the PRODUCT id, which the affinities endpoint answers with
 * `[]` — only the raw lines carry the variant id the endpoint needs
 * (`siro/frequently-bought-together`, lane report §12.1 T-verify-6).
 */
function rawLineVariantIds(snapshot: CartSnapshot | undefined): string[] {
  const raw = snapshot?.raw as { lines?: unknown } | undefined;
  const lines = Array.isArray(raw?.lines) ? raw.lines : [];
  const ids: string[] = [];
  for (const entry of lines) {
    if (!entry || typeof entry !== "object") continue;
    const variantId = (entry as Record<string, unknown>).variant_id;
    if (typeof variantId === "string" && variantId !== "" && !ids.includes(variantId)) ids.push(variantId);
  }
  return ids;
}

/**
 * Per-line quantities keyed by variant id, from the raw cart lines.
 *
 * DEV-1 (lane C4, cart-estimator): the cart-id cookie is HttpOnly
 * (`lib/cart-server.ts` sets `siro_cart_id` with `httpOnly: true`), so a
 * client slot component cannot read the cart id — or the cart lines — from
 * `document.cookie`, and the slot data carries variant ids without
 * quantities. The page therefore passes the cart id + quantities through
 * the slot data. The cart TOKEN cookie is not HttpOnly, so the quote call
 * still replays `x-cart-token` from cookies.
 */
function lineQuantities(snapshot: CartSnapshot | undefined): Record<string, number> {
  const raw = snapshot?.raw as { lines?: unknown } | undefined;
  const lines = Array.isArray(raw?.lines) ? raw.lines : [];
  const out: Record<string, number> = {};
  for (const entry of lines) {
    if (!entry || typeof entry !== "object") continue;
    const record = entry as Record<string, unknown>;
    const variantId = record.variant_id;
    const qty = record.qty;
    if (typeof variantId === "string" && variantId !== "" && typeof qty === "number" && Number.isSafeInteger(qty) && qty >= 1) {
      out[variantId] = qty;
    }
  }
  return out;
}

async function CartCrossSell({ exclude }: { exclude: string[] }) {
  const locale = await requestLocale();
  const scope = await requestScope();
  let products: Product[] = [];
  try {
    const source = catalog(scope, locale);
    const result = source.listProductsResult ? await source.listProductsResult({ perPage: 8 }) : { products: await source.listProducts({ perPage: 8 }) };
    products = result.products.filter((product) => !exclude.includes(product.id) && !exclude.includes(product.slug)).slice(0, 3);
  } catch {
    products = [];
  }
  if (products.length === 0) return null;
  return <aside className="sf-cross-sell" aria-label={getCopy(locale).recommendation.alsoLike}>
    <h2>{getCopy(locale).recommendation.alsoLike}</h2>
    <ProductGrid products={products} locale={locale} />
  </aside>;
}

export default async function CartPage({ searchParams }: { searchParams?: Promise<Record<string, string | string[] | undefined>> }) {
  const locale = await requestLocale();
  const copy = getCopy(locale).purchase;
  const snapshot: CartSnapshot | undefined = await loadCartSnapshot();
  const config = await getConfiguredStorefrontConfig({ previewTheme: await getPreviewTheme() });
  const params = (await searchParams) ?? {};
  const flag = (name: string) => {
    const value = params[name];
    return Array.isArray(value) ? value[0] : value;
  };
  const notice = flag("added") === "1" ? "added" : flag("updated") === "1" ? "updated" : flag("removed") === "1" ? "removed" : flag("add") === "failed" ? "failed" : undefined;
  const lines = snapshot?.lines ?? [];
  return <>
    <section className="page-intro"><p className="eyebrow">{copy.cartPageEyebrow}</p><h1>{copy.cartPageTitle}</h1><p>{copy.cartPageCopy}</p></section>
    <PurchaseFlow initialStep="cart" initialCart={snapshot ? toDisplayCart(snapshot) : undefined} flash={notice} quoteMode={config.purchase.quoteMode} onePage />
    <Slot name="cart" data={{ lineVariantIds: rawLineVariantIds(snapshot), lineProductIds: lines.map((line) => line.productId), cartId: snapshot?.cartId, lineQuantities: lineQuantities(snapshot), cartSubtotalMinor: snapshot?.subtotalMinor, currency: snapshot?.currency }} />
    {lines.length === 0 && <section className="sf-cart-empty-cta" aria-label={copy.continueShopping}><Link className="button" href="/search">{copy.continueShopping}</Link></section>}
    <Suspense fallback={null}><CartCrossSell exclude={lines.map((line) => line.productId)} /></Suspense>
  </>;
}
