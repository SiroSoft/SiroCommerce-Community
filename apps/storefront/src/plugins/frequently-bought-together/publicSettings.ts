/**
 * Public-settings read for `siro/frequently-bought-together`.
 *
 * Shared by the PDP block (`ProductFbt`) and the cart block (`FbtCartBlock`):
 * one small throttled GET, no auth. Returns `null` on ANY failure or invalid
 * payload — callers decide the failure direction (PDP fails open, cart fails
 * closed). Never throws.
 */

export interface FbtPublicSettings {
  pdp_enabled: boolean;
  cart_enabled: boolean;
  max_items: number;
  cart_fallback: "hide" | "bestsellers";
}

export const FBT_DEFAULT_SETTINGS: FbtPublicSettings = {
  pdp_enabled: true,
  cart_enabled: true,
  max_items: 4,
  cart_fallback: "hide",
};

export function fbtPublicEndpoint(): string {
  const base = (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
  return `${base}/api/ext/siro/frequently-bought-together/public`;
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

function readSettings(payload: unknown): FbtPublicSettings | null {
  if (typeof payload !== "object" || payload === null || Array.isArray(payload)) return null;
  const body = payload as Record<string, unknown>;
  if (body.success !== true || typeof body.data !== "object" || body.data === null || Array.isArray(body.data)) return null;
  const data = body.data as Record<string, unknown>;
  if (typeof data.pdp_enabled !== "boolean" || typeof data.cart_enabled !== "boolean") return null;
  const maxItems = typeof data.max_items === "number" && Number.isSafeInteger(data.max_items)
    ? Math.min(4, Math.max(1, data.max_items))
    : FBT_DEFAULT_SETTINGS.max_items;
  const fallback = data.cart_fallback === "bestsellers" ? "bestsellers" : "hide";
  return {
    pdp_enabled: data.pdp_enabled,
    cart_enabled: data.cart_enabled,
    max_items: maxItems,
    cart_fallback: fallback,
  };
}

export async function fetchFbtPublicSettings(signal?: AbortSignal, locale?: string): Promise<FbtPublicSettings | null> {
  try {
    const response = await fetch(fbtPublicEndpoint(), {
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
