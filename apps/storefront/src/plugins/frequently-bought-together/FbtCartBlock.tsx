"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import type { SlotProps } from "@/slots";
import { formatMinor } from "@/lib/money";
import { preferRasterRendition } from "@/lib/product-image";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { trackStorefrontEvent } from "@/services/storefront-events";
import { fetchFbtPublicSettings, type FbtPublicSettings } from "./publicSettings";

type FbtCartSuggestion = {
  variantId: string;
  productId: string;
  name: string;
  slug: string;
  priceMinor: number;
  currency: string;
  image: string;
  imageAlt: string;
  score: number;
  orders: number;
};

const idPattern = /^[A-Za-z0-9][A-Za-z0-9._~:-]{0,63}$/;
const slugPattern = /^[A-Za-z0-9][A-Za-z0-9._~-]{0,159}$/;
const currencyPattern = /^[A-Z]{3}$/;

function safeText(value: unknown, maxLength: number): string | undefined {
  if (typeof value !== "string") return undefined;
  const text = value.trim();
  return text !== "" && text.length <= maxLength ? text : undefined;
}

function safeImage(value: unknown): string {
  if (typeof value !== "string") return "";
  const image = value.trim();
  if (image.startsWith("/") && !image.startsWith("//")) return image.slice(0, 2048);
  if (/^https?:\/\//i.test(image)) return image.slice(0, 2048);
  return "";
}

function safeInt(value: unknown): number | undefined {
  return typeof value === "number" && Number.isSafeInteger(value) && value >= 0 ? value : undefined;
}

/**
 * Strict-validates one affinity row and keeps its score/orders for the
 * cross-variant merge. Invalid rows are dropped, never rendered.
 */
function parseAffinityItem(entry: unknown): FbtCartSuggestion | undefined {
  if (!entry || typeof entry !== "object") return undefined;
  const record = entry as Record<string, unknown>;
  const variantId = typeof record.variant_id === "string" && idPattern.test(record.variant_id) ? record.variant_id : undefined;
  const productId = typeof record.product_id === "string" && idPattern.test(record.product_id) ? record.product_id : undefined;
  const slug = typeof record.slug === "string" && slugPattern.test(record.slug) ? record.slug : undefined;
  const name = safeText(record.name, 200);
  const priceMinor = safeInt(record.price_minor);
  const currency = typeof record.currency === "string" && currencyPattern.test(record.currency) ? record.currency : undefined;
  const score = safeInt(record.score);
  const orders = safeInt(record.orders);
  if (!variantId || !productId || !slug || !name || priceMinor === undefined || !currency || score === undefined || orders === undefined) return undefined;
  return {
    variantId,
    productId,
    name,
    slug,
    priceMinor,
    currency,
    image: safeImage(record.image),
    imageAlt: safeText(record.image_alt, 200) ?? name,
    score,
    orders,
  };
}

function affinityUrl(variantId: string): string {
  const baseUrl = process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "";
  const path = `/api/products/${encodeURIComponent(variantId)}/affinities`;
  return baseUrl ? `${baseUrl.replace(/\/$/, "")}${path}` : path;
}

async function fetchAffinities(variantId: string, signal: AbortSignal): Promise<unknown> {
  try {
    const response = await fetch(affinityUrl(variantId), { cache: "no-store", signal });
    if (!response.ok) return undefined;
    const body = (await response.json().catch(() => null)) as { data?: unknown } | null;
    return body?.data;
  } catch {
    return undefined;
  }
}

function readIdList(value: unknown): string[] {
  if (!Array.isArray(value)) return [];
  const out: string[] = [];
  for (const entry of value) {
    if (typeof entry === "string" && idPattern.test(entry) && !out.includes(entry)) out.push(entry);
  }
  return out;
}

/**
 * Affinity cross-sell for the `cart` slot (`siro/frequently-bought-together`,
 * priority 110 — after the free-shipping banner at 100).
 *
 * Inputs arrive via slot `data` from the cart page — the page's own cart
 * snapshot, raw line variant ids included. The block deliberately does NOT
 * read the cart from cookies: `siro_cart_id` is HttpOnly, so no client
 * component can see it, and the snapshot's `productId` is the PRODUCT id,
 * which the affinities endpoint answers with `[]` (live proof, lane
 * report §12.1 T-verify-3/6). No second cart read is introduced.
 *
 * Behavior: one affinity fetch per distinct line variant (first 4 max,
 * parallel, `Promise.allSettled`); merge + dedupe by variant id; exclude
 * anything already in the cart (by variant id or product id); sort by score
 * desc then orders desc; cap at `max_items`. Empty/failed/disabled renders
 * nothing — the generic "You may also like" cross-sell still renders below.
 * A failed settings fetch FAILS CLOSED here (unlike the PDP): this block is
 * plugin-owned UI, so there is no core behavior to preserve.
 */
export function FbtCartBlock({ locale: slotLocale, data }: SlotProps) {
  const locale = useLocale();
  const copy = useCopy().product;
  const [items, setItems] = useState<FbtCartSuggestion[]>([]);
  const [loading, setLoading] = useState(true);
  const [settings, setSettings] = useState<FbtPublicSettings | null>(null);
  const trackedFor = useRef<string | null>(null);

  const lineVariantIds = readIdList(data?.lineVariantIds);
  const lineProductIds = readIdList(data?.lineProductIds);
  const key = lineVariantIds.join("|");
  const excludeKey = lineProductIds.join("|");

  useEffect(() => {
    const ids = key === "" ? [] : key.split("|");
    if (ids.length === 0) {
      setItems([]);
      setLoading(false);
      return;
    }
    const controller = new AbortController();
    let active = true;
    setLoading(true);
    void (async () => {
      const [loadedSettings, settled] = await Promise.all([
        fetchFbtPublicSettings(controller.signal, slotLocale ?? locale),
        Promise.allSettled(ids.slice(0, 4).map((variantId) => fetchAffinities(variantId, controller.signal))),
      ]);
      if (!active) return;
      setSettings(loadedSettings);
      if (loadedSettings === null || loadedSettings.cart_enabled === false) {
        setItems([]);
        setLoading(false);
        return;
      }
      const excluded = new Set([...ids, ...lineProductIds]);
      const byVariant = new Map<string, FbtCartSuggestion>();
      for (const result of settled) {
        if (result.status !== "fulfilled" || !Array.isArray(result.value)) continue;
        for (const entry of result.value) {
          const item = parseAffinityItem(entry);
          if (!item || excluded.has(item.variantId) || excluded.has(item.productId)) continue;
          const existing = byVariant.get(item.variantId);
          if (!existing || item.score > existing.score || (item.score === existing.score && item.orders > existing.orders)) {
            byVariant.set(item.variantId, item);
          }
        }
      }
      const merged = [...byVariant.values()]
        .sort((a, b) => b.score - a.score || b.orders - a.orders)
        .slice(0, Math.min(4, Math.max(1, loadedSettings.max_items)));
      setItems(merged);
      setLoading(false);
    })();
    return () => {
      active = false;
      controller.abort();
    };
  }, [key, excludeKey, slotLocale, locale]);

  useEffect(() => {
    if (items.length === 0) return;
    const first = items[0]!;
    if (trackedFor.current === first.variantId) return;
    trackedFor.current = first.variantId;
    trackStorefrontEvent("recommendation_impression", {
      recommendation_id: `fbt-cart-${first.variantId}`,
      product_id: first.productId,
      position: 1,
      source: "co-purchase",
    });
  }, [items]);

  if (loading) {
    return <section className="sf-fbt sf-fbt-cart-skeleton" aria-busy="true" aria-label={copy.boughtTogether}>
      <div className="section-heading sf-fbt-heading" aria-hidden="true"><div><div className="skeleton skeleton-title" /><div className="skeleton skeleton-copy" /></div></div>
      <div className="product-grid" aria-hidden="true"><div className="skeleton" /><div className="skeleton" /><div className="skeleton" /><div className="skeleton" /></div>
      <p className="sr-only" role="status">{copy.boughtTogether}</p>
    </section>;
  }

  if (settings === null || settings.cart_enabled === false || items.length === 0) return null;

  return <section className="sf-fbt" aria-labelledby="sf-fbt-cart-title">
    <div className="section-heading sf-fbt-heading">
      <div>
        <p className="eyebrow">{copy.boughtTogether}</p>
        <h2 id="sf-fbt-cart-title">{copy.boughtTogether}</h2>
        <p className="muted">{copy.boughtTogetherNote}</p>
      </div>
    </div>
    <ul className="sf-fbt-list">
      {items.map((item) => <li className="sf-fbt-card" key={item.variantId}>
        <Link className="sf-fbt-link" href={`/product/${encodeURIComponent(item.slug)}`}>
          <img className="sf-fbt-image" src={item.image ? preferRasterRendition(item.image) : "/placeholder-product.svg"} alt={item.imageAlt} loading="lazy" decoding="async" width="160" height="200" />
          <span className="sf-fbt-name">{item.name}</span>
          <span className="sf-fbt-price">{formatMinor(item.priceMinor, item.currency, locale)}</span>
        </Link>
        <form className="sf-fbt-add-form" method="post" action="/cart/add">
          <input type="hidden" name="product_id" value={item.variantId} />
          <input type="hidden" name="quantity" value={1} />
          <button className="button sf-fbt-add" type="submit">{copy.addToCart}</button>
        </form>
      </li>)}
    </ul>
  </section>;
}
