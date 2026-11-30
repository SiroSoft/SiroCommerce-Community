/**
 * Public-settings read for `siro/cart-estimator`.
 *
 * One small throttled GET, no auth. Returns `null` on ANY failure or invalid
 * payload — the caller renders with built-in defaults and never blocks the
 * cart. Never throws.
 */

export interface CartEstimatorPublicSettings {
  enabled: boolean;
  default_country: string;
  cache_ttl_seconds: number;
  show_tax_line: boolean;
}

export const CART_ESTIMATOR_DEFAULT_SETTINGS: CartEstimatorPublicSettings = {
  enabled: true,
  default_country: "VN",
  cache_ttl_seconds: 300,
  show_tax_line: true,
};

export function cartEstimatorPublicEndpoint(): string {
  const base = (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
  return `${base}/api/ext/siro/cart-estimator/public`;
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

function readSettings(payload: unknown): CartEstimatorPublicSettings | null {
  if (typeof payload !== "object" || payload === null || Array.isArray(payload)) return null;
  const body = payload as Record<string, unknown>;
  if (body.success !== true || typeof body.data !== "object" || body.data === null || Array.isArray(body.data)) return null;
  const data = body.data as Record<string, unknown>;
  if (typeof data.enabled !== "boolean" || typeof data.show_tax_line !== "boolean") return null;
  const country =
    typeof data.default_country === "string" && /^[A-Z]{2}$/.test(data.default_country.trim().toUpperCase())
      ? data.default_country.trim().toUpperCase()
      : CART_ESTIMATOR_DEFAULT_SETTINGS.default_country;
  const ttl =
    typeof data.cache_ttl_seconds === "number" &&
    Number.isSafeInteger(data.cache_ttl_seconds) &&
    data.cache_ttl_seconds >= 60 &&
    data.cache_ttl_seconds <= 3600
      ? data.cache_ttl_seconds
      : CART_ESTIMATOR_DEFAULT_SETTINGS.cache_ttl_seconds;
  return { enabled: data.enabled, default_country: country, cache_ttl_seconds: ttl, show_tax_line: data.show_tax_line };
}

export async function fetchCartEstimatorPublicSettings(
  signal?: AbortSignal,
  locale?: string,
): Promise<CartEstimatorPublicSettings | null> {
  try {
    const response = await fetch(cartEstimatorPublicEndpoint(), {
      cache: "no-store",
      headers: scopeHeaders(locale),
      signal,
    });
    if (!response.ok) return null;
    return readSettings(await response.json().catch(() => null));
  } catch {
    return null;
  }
}
