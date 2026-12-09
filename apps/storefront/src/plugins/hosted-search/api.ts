"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Hosted Search storefront client (siro/hosted-search).
 *
 * Queries the plugin's public search contract; the backend answers from
 * Algolia/Typesense when configured and falls back to native catalog
 * search otherwise, so this client never needs provider keys.
 */

export interface HostedSearchItem {
  id: string;
  name: string;
  slug: string;
  price_minor: number;
  currency: string;
  in_stock: boolean;
}

export interface HostedSearchResult {
  query: string;
  provider: string;
  fallback: boolean;
  total: number;
  items: HostedSearchItem[];
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "X-Store-Id": storefrontStoreId(),
    "X-Channel-Id": storefrontChannelId(),
    "X-Locale": storefrontLocaleId(),
    "X-Currency": storefrontCurrencyId(),
  };
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function readItem(value: unknown): HostedSearchItem | null {
  if (!isRecord(value)) return null;
  const id = readString(value.id);
  const slug = readString(value.slug);
  if (id === "" || slug === "") return null;
  return {
    id,
    name: readString(value.name),
    slug,
    price_minor: typeof value.price_minor === "number" ? value.price_minor : 0,
    currency: readString(value.currency),
    in_stock: value.in_stock === true,
  };
}

/** Search products through the hosted-search contract (native fallback included). */
export async function searchProducts(query: string, limit = 8): Promise<HostedSearchResult> {
  const params = new URLSearchParams({ q: query, limit: String(limit) });
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/hosted-search/search?${params.toString()}`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Hosted search failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const items = data !== null && Array.isArray(data.items) ? data.items : [];
  return {
    query: data !== null ? readString(data.query) : query,
    provider: data !== null ? readString(data.provider) : "native",
    fallback: data !== null && data.fallback === true,
    total: data !== null && typeof data.total === "number" ? data.total : 0,
    items: items.map((entry) => readItem(entry)).filter((entry): entry is HostedSearchItem => entry !== null),
  };
}
