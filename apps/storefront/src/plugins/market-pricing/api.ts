"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Market Pricing storefront client (siro/market-pricing).
 *
 * Reads enabled markets and resolved per-variant market prices from the
 * backend public contract. Prices are backend decisions (explicit market
 * price, converted, or base fallback); the storefront only formats them.
 */

export interface Market {
  market_code: string;
  name: string;
  currency: string;
  enabled: boolean;
}

export interface MarketPrice {
  variant_id: string;
  market_code: string;
  price_minor: number;
  compare_price_minor: number | null;
  currency: string;
  source: string;
  base_price_minor: number;
  base_currency: string;
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "Content-Type": "application/json",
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

function readNumber(value: unknown): number {
  return typeof value === "number" && Number.isFinite(value) ? value : 0;
}

function readMarket(value: unknown): Market | null {
  if (!isRecord(value)) return null;
  const marketCode = readString(value.market_code);
  if (marketCode === "") return null;
  return {
    market_code: marketCode,
    name: readString(value.name) || marketCode,
    currency: readString(value.currency),
    enabled: value.enabled === true,
  };
}

function readPrice(value: unknown): MarketPrice | null {
  if (!isRecord(value)) return null;
  const variantId = readString(value.variant_id);
  if (variantId === "") return null;
  const compare = value.compare_price_minor;
  return {
    variant_id: variantId,
    market_code: readString(value.market_code),
    price_minor: readNumber(value.price_minor),
    compare_price_minor: typeof compare === "number" && Number.isFinite(compare) ? compare : null,
    currency: readString(value.currency),
    source: readString(value.source),
    base_price_minor: readNumber(value.base_price_minor),
    base_currency: readString(value.base_currency),
  };
}

/** Enabled markets for the current scope; empty when disabled/none. */
export async function fetchMarkets(): Promise<{ enabled: boolean; markets: Market[] }> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/market-pricing/public/markets`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Market pricing markets failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const list = data !== null && Array.isArray(data.markets) ? data.markets : [];
  return {
    enabled: data !== null && data.enabled === true,
    markets: list.map((entry) => readMarket(entry)).filter((entry): entry is Market => entry !== null),
  };
}

/** Resolved market prices for every variant of a product. */
export async function fetchProductMarketPrices(marketCode: string, productId: string): Promise<MarketPrice[]> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/market-pricing/public/prices`, {
    method: "POST",
    cache: "no-store",
    headers: scopeHeaders(),
    body: JSON.stringify({ market_code: marketCode, product_id: productId }),
  });
  if (!response.ok) {
    throw new Error(`Market pricing prices failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const list = data !== null && Array.isArray(data.prices) ? data.prices : [];
  return list.map((entry) => readPrice(entry)).filter((entry): entry is MarketPrice => entry !== null);
}
