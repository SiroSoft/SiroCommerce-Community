"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Digital Downloads storefront client (siro/digital-downloads).
 *
 * Guest/customer lookup by order number + email against the public
 * endpoint; the response carries signed download URLs minted by the
 * backend. No fixture data and no fetch until the shopper submits.
 */

export interface DownloadEntitlement {
  id: string;
  asset_name: string;
  order_number: string;
  state: string;
  download_limit: number;
  download_count: number;
  downloads_remaining: number | null;
  expires_at: string | null;
  download_url: string | null;
  token_expires_at: string | null;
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
    "Idempotency-Key": `digital-downloads-lookup-${Date.now()}-${Math.random().toString(36).slice(2)}`,
  };
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function readNullableString(value: unknown): string | null {
  return typeof value === "string" && value !== "" ? value : null;
}

function readEntitlement(value: unknown): DownloadEntitlement | null {
  if (!isRecord(value)) return null;
  const id = readString(value.id);
  if (id === "") return null;
  const downloadUrl = readNullableString(value.download_url);
  return {
    id,
    asset_name: readString(value.asset_name),
    order_number: readString(value.order_number),
    state: readString(value.state),
    download_limit: typeof value.download_limit === "number" ? value.download_limit : 0,
    download_count: typeof value.download_count === "number" ? value.download_count : 0,
    downloads_remaining: typeof value.downloads_remaining === "number" ? value.downloads_remaining : null,
    expires_at: readNullableString(value.expires_at),
    // The backend returns an absolute URL when APP_URL is configured,
    // otherwise a path the storefront resolves against its API base.
    download_url: downloadUrl === null ? null : downloadUrl.startsWith("/") ? `${apiBaseUrl()}${downloadUrl}` : downloadUrl,
    token_expires_at: readNullableString(value.token_expires_at),
  };
}

/** Look up entitlements by order number + email. Empty list on mismatch. */
export async function lookupDownloads(orderNumber: string, email: string): Promise<DownloadEntitlement[]> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/digital-downloads/lookup`, {
    method: "POST",
    cache: "no-store",
    headers: scopeHeaders(),
    body: JSON.stringify({ order_number: orderNumber, email }),
  });
  if (!response.ok) {
    throw new Error(`Digital downloads lookup failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const list = data !== null && Array.isArray(data.entitlements) ? data.entitlements : [];
  return list
    .map((entry) => readEntitlement(entry))
    .filter((entry): entry is DownloadEntitlement => entry !== null);
}
