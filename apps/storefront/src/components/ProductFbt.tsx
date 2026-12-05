"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { formatMinor } from "@/lib/money";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { trackStorefrontEvent } from "@/services/storefront-events";
import { fetchFbtPublicSettings, type FbtPublicSettings } from "@/plugins/frequently-bought-together/publicSettings";
import { ProductFbtSkeleton } from "@/components/lazy/LazyProductFbt";
import { preferRasterRendition } from "@/lib/product-image";

type FbtSuggestion = {
  variantId: string;
  productId: string;
  name: string;
  slug: string;
  priceMinor: number;
  currency: string;
  image: string;
  imageAlt: string;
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

function parseSuggestions(data: unknown, excludedIds: string[]): FbtSuggestion[] {
  if (!Array.isArray(data)) return [];
  const excluded = new Set(excludedIds);
  const seen = new Set<string>();
  const suggestions: FbtSuggestion[] = [];
  for (const entry of data) {
    if (!entry || typeof entry !== "object") continue;
    const record = entry as Record<string, unknown>;
    const variantId = typeof record.variant_id === "string" && idPattern.test(record.variant_id) ? record.variant_id : undefined;
    const productId = typeof record.product_id === "string" && idPattern.test(record.product_id) ? record.product_id : undefined;
    const slug = typeof record.slug === "string" && slugPattern.test(record.slug) ? record.slug : undefined;
    const name = safeText(record.name, 200);
    const priceMinor = typeof record.price_minor === "number" && Number.isSafeInteger(record.price_minor) && record.price_minor >= 0 ? record.price_minor : undefined;
    const currency = typeof record.currency === "string" && currencyPattern.test(record.currency) ? record.currency : undefined;
    if (!variantId || !productId || !slug || !name || priceMinor === undefined || !currency || excluded.has(variantId) || excluded.has(productId) || seen.has(slug)) continue;
    seen.add(slug);
    suggestions.push({
      variantId,
      productId,
      name,
      slug,
      priceMinor,
      currency,
      image: safeImage(record.image),
      imageAlt: safeText(record.image_alt, 200) ?? name,
    });
    if (suggestions.length >= 4) break;
  }
  return suggestions;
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

/**
 * Frequently bought together on the PDP (core block, upgraded in place by
 * `siro/frequently-bought-together`).
 *
 * - Loading strategy (LCP/CLS): the block is below the fold, so nothing is
 *   fetched until it is scrolled near (IntersectionObserver, 400px margin).
 *   While in view and loading it renders the skeleton, reserving the space;
 *   before it is approached it renders nothing — so a cold-start store shows
 *   no placeholder and the hero path carries no extra network work.
 * - Settings gate: the plugin's public settings are fetched in parallel with
 *   the affinities, but the block renders only after the settings fetch
 *   settles. `pdp_enabled === false` hides the block — and no impression is
 *   ever tracked for a disabled placement. A failed settings fetch FAILS
 *   OPEN (renders as before) so uninstalling the plugin leaves the v0.3.1
 *   link-only block visible.
 * - Per-item Add to Cart (qty 1) + "Add all" use the existing `/cart/add`
 *   form-action path. The id submitted is the suggestion's VARIANT id — the
 *   handler resolves price/name from the variant, so a product id would fail.
 * - `recommendation_impression` (`source: "co-purchase"`) fires once per
 *   source variant on first non-empty render.
 * - `max_items` (1–4, from public settings) caps the rendered cards; the
 *   core API cap of 4 still applies.
 */
export function ProductFbt({ variantIds }: { variantIds: string[] }) {
  const locale = useLocale();
  const copy = useCopy().product;
  const [items, setItems] = useState<FbtSuggestion[]>([]);
  const [sourceVariantId, setSourceVariantId] = useState<string | null>(null);
  const [settings, setSettings] = useState<FbtPublicSettings | null>(null);
  const [settingsLoaded, setSettingsLoaded] = useState(false);
  const [affinitiesLoaded, setAffinitiesLoaded] = useState(false);
  const [adding, setAdding] = useState(false);
  const [inView, setInView] = useState(false);
  const trackedFor = useRef<string | null>(null);
  const anchorRef = useRef<HTMLDivElement | null>(null);
  const key = variantIds.filter((id) => idPattern.test(id)).join("|");

  // Below-the-fold deferral: start fetching only when the block is scrolled
  // near. No IntersectionObserver (jsdom / old browsers) means fetch at once.
  useEffect(() => {
    if (typeof IntersectionObserver === "undefined") {
      setInView(true);
      return;
    }
    const anchor = anchorRef.current;
    if (anchor === null) return;
    const observer = new IntersectionObserver(
      (entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          setInView(true);
          observer.disconnect();
        }
      },
      { rootMargin: "400px" },
    );
    observer.observe(anchor);
    return () => observer.disconnect();
  }, []);

  useEffect(() => {
    if (!inView) return;
    const ids = key === "" ? [] : key.split("|");
    if (ids.length === 0) {
      setItems([]);
      setSourceVariantId(null);
      setAffinitiesLoaded(true);
      return;
    }
    const controller = new AbortController();
    let active = true;
    void fetchFbtPublicSettings(controller.signal, locale)
      .then((loaded) => {
        if (!active) return;
        setSettings(loaded);
        setSettingsLoaded(true);
      })
      .catch(() => {
        if (!active) return;
        setSettings(null);
        setSettingsLoaded(true);
      });
    void (async () => {
      for (const variantId of ids) {
        const data = await fetchAffinities(variantId, controller.signal);
        if (!active) return;
        const suggestions = parseSuggestions(data, ids);
        if (suggestions.length > 0) {
          setItems(suggestions);
          setSourceVariantId(variantId);
          setAffinitiesLoaded(true);
          return;
        }
      }
      if (active) {
        setItems([]);
        setSourceVariantId(null);
        setAffinitiesLoaded(true);
      }
    })();
    return () => {
      active = false;
      controller.abort();
    };
  }, [key, locale, inView]);

  useEffect(() => {
    if (!settingsLoaded) return;
    if (settings !== null && settings.pdp_enabled === false) return;
    if (items.length === 0 || sourceVariantId === null) return;
    if (trackedFor.current === sourceVariantId) return;
    trackedFor.current = sourceVariantId;
    trackStorefrontEvent("recommendation_impression", {
      recommendation_id: `bought-together-${sourceVariantId}`,
      product_id: items[0]!.productId,
      position: 1,
      source: "co-purchase",
    });
  }, [items, sourceVariantId, settings, settingsLoaded]);

  // Fail-open gate: only a loaded, explicit `pdp_enabled: false` hides the
  // block. A failed settings fetch (plugin uninstalled / endpoint down)
  // renders exactly as before. The block waits for the settings fetch to
  // settle so a disabled placement never flashes or tracks an impression.
  // Before it is approached it renders only the anchor (no space reserved);
  // once in view it holds the skeleton until both fetches settle.
  if (!inView) return <div ref={anchorRef} aria-hidden="true" />;
  if (!settingsLoaded || !affinitiesLoaded) return <div ref={anchorRef}><ProductFbtSkeleton /></div>;
  if (settings !== null && settings.pdp_enabled === false) return null;
  if (items.length === 0) return null;

  const maxItems = settings === null ? 4 : Math.min(4, Math.max(1, settings.max_items));
  const visible = items.slice(0, maxItems);
  if (visible.length === 0) return null;

  const addAll = async () => {
    if (adding) return;
    setAdding(true);
    try {
      for (const item of visible) {
        const form = new FormData();
        form.set("product_id", item.variantId);
        form.set("quantity", "1");
        await fetch("/cart/add", { method: "POST", body: form });
      }
      window.location.assign("/cart?added=1");
    } finally {
      setAdding(false);
    }
  };

  return <section className="sf-fbt" aria-labelledby="sf-fbt-title">
    <div className="section-heading sf-fbt-heading">
      <div>
        <p className="eyebrow">{copy.boughtTogether}</p>
        <h2 id="sf-fbt-title">{copy.boughtTogether}</h2>
        <p className="muted">{copy.boughtTogetherNote}</p>
      </div>
      <button className="button" type="button" onClick={() => void addAll()} disabled={adding}>{adding ? copy.addingToBag : copy.addAll}</button>
    </div>
    <ul className="sf-fbt-list">
      {visible.map((item) => <li className="sf-fbt-card" key={item.variantId}>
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
