/**
 * Cart Estimator client helpers (spec §5.3, §7). Pure functions first so the
 * no-coupon rule, the method union, the cache key and the quote parsing are
 * unit-testable without React.
 *
 * Two load-bearing rules live here:
 *  1. The quote URL NEVER contains a `coupon` parameter (coupon half CUT,
 *     G14). `buildQuoteUrl` has no coupon input at all — there is no code
 *     path that could emit one.
 *  2. The quote's `shipping_minor` / `total_minor` are NEVER parsed: the
 *     component computes its own estimated total from the cart subtotal +
 *     the estimate endpoint's shipping + the quote's tax. `parseQuote`
 *     structurally cannot return a shipping figure.
 */
import { readCartCookies } from "@/lib/cart-session";
import { readScopeCookie } from "@/lib/scope-cookie";
import {
  requestShippingEstimate,
  type ShippingDestination,
  type ShippingEstimate,
} from "@/lib/shipping-estimate";
import { getCustomerAccessToken } from "@/services/customer";

export type { ShippingDestination };

export type EstimatorDestination = {
  country: string;
  region: string;
  postalCode?: string;
};

export type CartLineInput = {
  variantId: string;
  qty: number;
};

/** Only these codes may be sent as `shipping_method` (ShippingFeeAdjusterRegistry::METHODS). */
export const ALLOWED_SHIPPING_METHODS: readonly string[] = ["cod", "standard", "express"];

export function allowedShippingMethod(code: string | undefined): string | undefined {
  if (!code) return undefined;
  const normalized = code.trim().toLowerCase();
  return (ALLOWED_SHIPPING_METHODS as readonly string[]).includes(normalized) ? normalized : undefined;
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(locale?: string): Record<string, string> {
  const scope = readScopeCookie();
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
    "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
    "X-Locale": locale?.trim() || scope.locale || process.env.NEXT_PUBLIC_STOREFRONT_LOCALE || "en",
    "X-Currency": scope.currency || process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY || "VND",
  };
  const feToken = process.env.NEXT_PUBLIC_FE_TOKEN;
  if (feToken) headers["X-Siro-FE"] = feToken;
  return headers;
}

export function cartTokenFromCookies(): string | undefined {
  return readCartCookies().cartToken;
}

/**
 * Builds the cart-quote URL. The coupon half is CUT: this builder takes no
 * coupon input and the string `coupon` never appears in the URL it returns.
 */
export function buildQuoteUrl(
  cartId: string,
  destination: EstimatorDestination,
  shippingMethod?: string,
): string {
  const params = new URLSearchParams();
  params.set("destination_country", destination.country);
  params.set("destination_region", destination.region);
  if (destination.postalCode) params.set("destination_postal_code", destination.postalCode);
  const method = allowedShippingMethod(shippingMethod);
  if (method) params.set("shipping_method", method);
  return `${apiBaseUrl()}/api/carts/${encodeURIComponent(cartId)}/quote?${params.toString()}`;
}

export type QuoteTotals = {
  subtotalMinor: number;
  taxMinor: number;
};

/**
 * Parses the cart-quote envelope. Reads ONLY `subtotal_minor` and
 * `tax_minor` — the quote's `shipping_minor` is destination-blind (flat 0
 * under DefaultRateProvider) and its `total_minor` mixes in the wrong
 * shipping figure, so neither is ever surfaced for display.
 */
export function parseQuote(value: unknown): QuoteTotals | undefined {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return undefined;
  const body = value as Record<string, unknown>;
  const record = (typeof body.data === "object" && body.data !== null && !Array.isArray(body.data)
    ? body.data
    : body) as Record<string, unknown>;
  const subtotalMinor = record.subtotal_minor;
  const taxMinor = record.tax_minor;
  if (
    typeof subtotalMinor !== "number" ||
    !Number.isSafeInteger(subtotalMinor) ||
    subtotalMinor < 0 ||
    typeof taxMinor !== "number" ||
    !Number.isSafeInteger(taxMinor) ||
    taxMinor < 0
  ) {
    return undefined;
  }
  return { subtotalMinor, taxMinor };
}

export type QuoteResult =
  | { ok: true; data: QuoteTotals }
  | { ok: false; reason: "validation" | "network" | "unavailable" | "rate-limited" | "aborted"; status?: number };

export async function requestCartQuote(
  cartId: string,
  cartToken: string | undefined,
  destination: EstimatorDestination,
  shippingMethod?: string,
  signal?: AbortSignal,
): Promise<QuoteResult> {
  const headers: Record<string, string> = scopeHeaders();
  if (cartToken) headers["x-cart-token"] = cartToken;
  try {
    const response = await fetch(buildQuoteUrl(cartId, destination, shippingMethod), {
      cache: "no-store",
      headers,
      signal,
    });
    if (response.status === 422) return { ok: false, reason: "validation", status: 422 };
    if (response.status === 429) return { ok: false, reason: "rate-limited", status: 429 };
    if (!response.ok) return { ok: false, reason: "unavailable", status: response.status };
    const body = await response.json().catch(() => null);
    const data = parseQuote(body);
    return data ? { ok: true, data } : { ok: false, reason: "unavailable", status: response.status };
  } catch (error) {
    if (signal?.aborted || (error instanceof Error && error.name === "AbortError")) {
      return { ok: false, reason: "aborted" };
    }
    return { ok: false, reason: "network" };
  }
}

export type MergedMethods = {
  methods: {
    code: string;
    label: string;
    amountMinor: number;
    currency: string;
    etaDaysMin?: number;
    etaDaysMax?: number;
  }[];
  disclaimer: "live" | "estimated";
  freeShippingThresholdMinor: number | null;
  fallbackReason?: string;
  currency: string;
};

/**
 * Union of per-variant estimate responses, deduped by method code (§5.3).
 * Per-method amounts come from the FIRST call returning that code — never a
 * sum across calls (§1.1 rule 2). ETA is min min … max max across calls.
 * A disclaimer disagreement falls back to the conservative `estimated` badge.
 */
export function mergeEstimateResponses(responses: ShippingEstimate[]): MergedMethods | undefined {
  if (responses.length === 0) return undefined;
  const byCode = new Map<
    string,
    MergedMethods["methods"][number] & { etaMin?: number; etaMax?: number }
  >();
  let allLive = true;
  let threshold: number | null = null;
  let fallbackReason: string | undefined;
  let currency = responses[0]?.currency ?? "VND";
  for (const response of responses) {
    if (response.disclaimer !== "live") allLive = false;
    if (threshold === null && response.freeShippingThresholdMinor !== null) {
      threshold = response.freeShippingThresholdMinor;
    }
    if (!fallbackReason && response.fallbackReason) fallbackReason = response.fallbackReason;
    for (const method of response.methods) {
      const existing = byCode.get(method.code);
      if (!existing) {
        byCode.set(method.code, {
          code: method.code,
          label: method.label,
          amountMinor: method.amountMinor,
          currency: method.currency,
          ...(method.etaDaysMin !== undefined ? { etaMin: method.etaDaysMin } : {}),
          ...(method.etaDaysMax !== undefined ? { etaMax: method.etaDaysMax } : {}),
        });
        continue;
      }
      // ETA range is per method: min eta min … max eta max across calls.
      if (method.etaDaysMin !== undefined) {
        existing.etaMin = existing.etaMin === undefined ? method.etaDaysMin : Math.min(existing.etaMin, method.etaDaysMin);
      }
      if (method.etaDaysMax !== undefined) {
        existing.etaMax = existing.etaMax === undefined ? method.etaDaysMax : Math.max(existing.etaMax, method.etaDaysMax);
      }
    }
  }
  const methods = [...byCode.values()].map((method) => ({
    code: method.code,
    label: method.label,
    amountMinor: method.amountMinor,
    currency: method.currency,
    ...(method.etaMin !== undefined ? { etaDaysMin: method.etaMin } : {}),
    ...(method.etaMax !== undefined ? { etaDaysMax: method.etaMax } : {}),
  }));
  if (methods.length === 0) return undefined;
  return {
    methods,
    disclaimer: allLive ? "live" : "estimated",
    freeShippingThresholdMinor: threshold,
    ...(fallbackReason ? { fallbackReason } : {}),
    currency,
  };
}

/** Runs call A: one estimate request per distinct variant, cap 5, in parallel. */
export async function requestEstimatesForLines(
  lines: CartLineInput[],
  destination: ShippingDestination,
  signal?: AbortSignal,
): Promise<ShippingEstimate[]> {
  const distinct: CartLineInput[] = [];
  for (const line of lines.slice(0, 5)) {
    if (distinct.some((entry) => entry.variantId === line.variantId)) continue;
    distinct.push({ variantId: line.variantId, qty: Math.min(99, Math.max(1, line.qty)) });
  }
  const results = await Promise.all(
    distinct.map((line) => requestShippingEstimate({ variantId: line.variantId, qty: line.qty, destination }, signal)),
  );
  const ok: ShippingEstimate[] = [];
  for (const result of results) {
    if (result.ok) ok.push(result.data);
  }
  return ok;
}

export function validateDestination(destination: EstimatorDestination): string | undefined {
  if (!/^[A-Z]{2}$/.test(destination.country)) return "country";
  const region = destination.region.trim();
  if (region === "" || region.length > 64) return "region";
  if (destination.postalCode !== undefined && destination.postalCode !== "" && destination.postalCode.length > 16) {
    return "postalCode";
  }
  return undefined;
}

/** Distinct variant ids from the cart slot data, in cart-line order, cap 5. */
export function distinctVariantIds(lineVariantIds: unknown): string[] {
  if (!Array.isArray(lineVariantIds)) return [];
  const out: string[] = [];
  for (const entry of lineVariantIds) {
    if (typeof entry === "string" && entry !== "" && !out.includes(entry)) out.push(entry);
    if (out.length >= 5) break;
  }
  return out;
}

export function readLineQuantities(data: Record<string, unknown> | undefined): Record<string, number> {
  const raw = data?.lineQuantities;
  if (typeof raw !== "object" || raw === null || Array.isArray(raw)) return {};
  const out: Record<string, number> = {};
  for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
    if (typeof value === "number" && Number.isSafeInteger(value) && value >= 1 && value <= 99) {
      out[key] = value;
    }
  }
  return out;
}

// ---------------------------------------------------------------------------
// sessionStorage cache (§7.1): key = country | region | variant fingerprint
// (distinct variant ids + qtys, cart-line order) | currency | scope.
// The postcode is part of the cached request payload and compared on read;
// it is never used raw as a cache-key segment. Entries live in
// sessionStorage only — never localStorage, never server-side.
// ---------------------------------------------------------------------------

export const ESTIMATE_CACHE_PREFIX = "siro.cart-estimator.v1";

export function estimateCacheKey(
  destination: EstimatorDestination,
  lines: CartLineInput[],
  currency: string,
  scope: string,
): string {
  const fingerprint = lines.map((line) => `${line.variantId}:${line.qty}`).join(",");
  return [ESTIMATE_CACHE_PREFIX, destination.country, destination.region, fingerprint, currency, scope].join("|");
}

export type CachedEstimate = {
  expiresAt: number;
  destination: EstimatorDestination;
  lines: CartLineInput[];
  currency: string;
  merged: MergedMethods;
  quote: QuoteTotals;
  selectedMethod?: string;
};

export function readEstimateCache(key: string): CachedEstimate | undefined {
  try {
    if (typeof sessionStorage === "undefined") return undefined;
    const raw = sessionStorage.getItem(key);
    if (!raw) return undefined;
    const parsed = JSON.parse(raw) as CachedEstimate;
    if (typeof parsed !== "object" || parsed === null) return undefined;
    if (typeof parsed.expiresAt !== "number" || parsed.expiresAt <= Date.now()) return undefined;
    if (!parsed.merged || !parsed.quote) return undefined;
    return parsed;
  } catch {
    return undefined;
  }
}

export function writeEstimateCache(key: string, entry: CachedEstimate): void {
  try {
    if (typeof sessionStorage === "undefined") return;
    sessionStorage.setItem(key, JSON.stringify(entry));
  } catch {
    // A full or unavailable sessionStorage must never break the cart.
  }
}

// ---------------------------------------------------------------------------
// Saved addresses (signed-in prefill, §1.3): first address in the returned
// list, labelled "saved address" — never "default address" (core has no
// is_default concept). Guests never call this.
// ---------------------------------------------------------------------------

export type SavedAddress = {
  country: string;
  region: string;
  postalCode?: string;
};

function parseSavedAddress(value: unknown): SavedAddress | undefined {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return undefined;
  const record = value as Record<string, unknown>;
  const country = typeof record.country === "string" ? record.country.trim().toUpperCase() : "";
  const region = typeof record.region === "string" ? record.region.trim() : "";
  const postalCode = typeof record.postal_code === "string" ? record.postal_code.trim() : "";
  if (!/^[A-Z]{2}$/.test(country) || region === "" || region.length > 64) return undefined;
  return { country, region, ...(postalCode !== "" && postalCode.length <= 16 ? { postalCode } : {}) };
}

export async function fetchSavedAddresses(signal?: AbortSignal): Promise<SavedAddress[] | undefined> {
  const token = getCustomerAccessToken();
  if (token === "") return undefined;
  try {
    const response = await fetch(`${apiBaseUrl()}/api/account/addresses`, {
      cache: "no-store",
      headers: { ...scopeHeaders(), Authorization: `Bearer ${token}` },
      signal,
    });
    if (!response.ok) return undefined;
    const body = await response.json().catch(() => null);
    const data =
      typeof body === "object" && body !== null && !Array.isArray(body)
        ? (body as Record<string, unknown>).data
        : undefined;
    if (!Array.isArray(data)) return undefined;
    return data.map(parseSavedAddress).filter((entry): entry is SavedAddress => entry !== undefined);
  } catch {
    return undefined;
  }
}
