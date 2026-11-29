"use client";

import { useCallback, useEffect, useState } from "react";
import { usePathname } from "next/navigation";
import type { SlotProps } from "@/slots";
import { RecentlyViewedList } from "@/components/RecentlyViewedList";
import { clearRecentlyViewedProducts, readRecentlyViewedProducts, type RecentlyViewedProduct } from "@/lib/recently-viewed";
import { clearRecentlyViewed } from "@/services/recently-viewed";

export const RECENTLY_VIEWED_ID = "siro/recently-viewed";
export const RECENTLY_VIEWED_SLOT = "footer" as const;

interface RecentlyViewedSettings {
  active: boolean;
  max_items: number;
  placement_scope: string;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(locale?: string): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
    "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
    "X-Locale": locale?.trim() || process.env.NEXT_PUBLIC_STOREFRONT_LOCALE || "en",
    "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND",
  };
  const feToken = process.env.NEXT_PUBLIC_FE_TOKEN;
  if (feToken) headers["X-Siro-FE"] = feToken;
  return headers;
}

function readSettings(payload: unknown): RecentlyViewedSettings | null {
  if (!isRecord(payload) || payload.success !== true || !isRecord(payload.data)) return null;
  const data = payload.data;
  if (data.active !== true) return { active: false, max_items: 8, placement_scope: "non_product" };
  const maxItems = typeof data.max_items === "number" && Number.isInteger(data.max_items) ? data.max_items : 8;
  return {
    active: true,
    max_items: Math.min(Math.max(maxItems, 1), 8),
    placement_scope: data.placement_scope === "all" ? "all" : "non_product",
  };
}

function productSlugFromPath(pathname: string): string | null {
  if (!pathname.startsWith("/product/")) return null;
  const slug = pathname.slice("/product/".length).split("/")[0] ?? "";
  try {
    return decodeURIComponent(slug);
  } catch {
    return slug;
  }
}

function isProductRoute(pathname: string): boolean {
  return pathname === "/product" || pathname.startsWith("/product/");
}

/**
 * Footer-slot recents strip (`siro/recently-viewed`).
 *
 * Reads — never writes — core's products store via
 * `readRecentlyViewedProducts()` and renders it through the presentational
 * `RecentlyViewedList` (RV-17 split). Recording stays core-owned on the PDP;
 * this component records nothing. The strip renders only when the extension
 * is enabled AND the merchant setting `active` is true, and honours
 * `placement_scope`: `non_product` (default) hides it on `/product/*`
 * where the core PDP strip already serves, `all` renders everywhere
 * (excluding the current product by slug on PDP).
 *
 * Client-only by construction: null until after mount, no `window` access
 * during render, fail-closed to null on settings-fetch failure or blocked
 * storage. No skeleton is shown: an empty-history visitor must never see a
 * flashing placeholder (§11 CLS note).
 */
export function RecentlyViewedStrip({ locale }: SlotProps) {
  const pathname = usePathname() ?? "/";
  const [settings, setSettings] = useState<RecentlyViewedSettings | null>(null);
  const [items, setItems] = useState<RecentlyViewedProduct[] | null>(null);

  useEffect(() => {
    const base = apiBase();
    if (base === "") {
      setSettings({ active: false, max_items: 8, placement_scope: "non_product" });
      setItems([]);
      return;
    }
    const controller = new AbortController();
    void (async () => {
      try {
        const response = await fetch(`${base}/api/ext/siro/recently-viewed/public`, {
          cache: "no-store",
          headers: scopeHeaders(locale),
          signal: controller.signal,
        });
        if (!response.ok) return;
        const parsed = readSettings(await response.json());
        if (controller.signal.aborted) return;
        setSettings(parsed);
        // Read history only after settings resolve: an inactive strip must
        // never flash, and the read is cheap localStorage access.
        setItems(parsed?.active === true ? readRecentlyViewedProducts() : []);
      } catch {
        if (!controller.signal.aborted) {
          setSettings(null);
          setItems([]);
        }
      }
    })();
    return () => controller.abort();
  }, [locale]);

  const handleClear = useCallback(() => {
    // Both keys are "recently viewed" history from the shopper's point of
    // view (§4.3): the products store and the id-store that feeds the
    // recommendation fallback. Disabling the plugin never clears them —
    // only this explicit per-shopper action does.
    clearRecentlyViewedProducts();
    clearRecentlyViewed();
    setItems([]);
  }, []);

  if (settings === null || items === null) return null;
  if (settings.active !== true) return null;
  if (settings.placement_scope !== "all" && isProductRoute(pathname)) return null;

  const currentSlug = settings.placement_scope === "all" ? productSlugFromPath(pathname) : null;
  const visible = items
    .filter((item) => currentSlug === null || item.slug !== currentSlug)
    .slice(0, settings.max_items);

  return <RecentlyViewedList items={visible} onClear={handleClear} />;
}
