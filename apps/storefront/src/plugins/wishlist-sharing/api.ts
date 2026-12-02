"use client";

/**
 * Wishlist Sharing storefront client (siro/wishlist-sharing).
 *
 * Owner endpoints use the customer access token + scope headers (the
 * loyalty-points api.ts pattern); the shared read + beacon are public
 * (the 256-bit token is the credential). Mutations carry an
 * Idempotency-Key — the extension route loader enforces one.
 *
 * Add-all-to-cart does NOT call the cart API directly: the cart id
 * cookie is httpOnly, so the browser cannot address the viewer's cart.
 * Instead each line is a sequential `POST /cart/add` to the
 * storefront's own route handler (the same path the account wishlist's
 * per-row "Add to cart" form uses), which runs the identical core
 * line-add server-side. Results are per-line; a 303 to `/cart?added=1`
 * is a success, `/cart?add=failed` is a skip.
 */

import { getCustomerAccessToken } from "@/services/customer";

export interface WishlistShareState {
  id?: string;
  visibility: "private" | "link_only";
  has_token: boolean;
  message: string | null;
  expires_at: string | null;
  views_count: number;
  added_count: number;
  added_lines: number;
  status: string;
}

export interface WishlistShareSettings {
  enabled: boolean;
  default_expiry_days: number | null;
  message_max_length: number;
}

export interface MyShareResponse {
  share: WishlistShareState | null;
  settings: WishlistShareSettings;
  link: string | null;
}

export interface SharedWishlistItem {
  product_id: string;
  slug: string | null;
  variant_id: string | null;
  added_at: string | null;
}

export interface SharedWishlist {
  message: string | null;
  items: SharedWishlistItem[];
  views_count: number;
}

/** localStorage key for the link the owner was just shown (same browser). */
export const WISHLIST_SHARE_LINK_KEY = "sirocommerce:wishlist-share-link";

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
    "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
    "X-Locale": process.env.NEXT_PUBLIC_STOREFRONT_LOCALE ?? "en",
    "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND",
  };
}

function authHeaders(): Record<string, string> {
  const token = getCustomerAccessToken();
  return token === "" ? scopeHeaders() : { ...scopeHeaders(), Authorization: `Bearer ${token}` };
}

function idempotencyKey(): string {
  return `wishlist-sharing-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readData(value: unknown): Record<string, unknown> | null {
  if (!isRecord(value) || value.success !== true || !isRecord(value.data)) return null;
  return value.data;
}

function readString(value: unknown, fallback = ""): string {
  return typeof value === "string" ? value : fallback;
}

function readNumber(value: unknown, fallback = 0): number {
  return typeof value === "number" && Number.isFinite(value) ? value : fallback;
}

function readNullableString(value: unknown): string | null {
  return typeof value === "string" ? value : null;
}

async function requestJson(
  path: string,
  init: RequestInit & { idempotent?: boolean; auth?: boolean } = {},
): Promise<Record<string, unknown>> {
  const base = apiBaseUrl();
  const { idempotent, auth, ...rest } = init;
  const response = await fetch(`${base}${path}`, {
    cache: "no-store",
    ...rest,
    headers: {
      ...(auth ? authHeaders() : scopeHeaders()),
      ...(rest.method && rest.method !== "GET" ? { "Content-Type": "application/json" } : {}),
      ...(rest.headers ?? {}),
      ...(idempotent ? { "Idempotency-Key": idempotencyKey() } : {}),
    },
  });
  if (!response.ok) {
    const error = new Error(`Wishlist sharing request failed: ${response.status}`);
    (error as Error & { status?: number }).status = response.status;
    throw error;
  }
  const payload = (await response.json()) as unknown;
  return readData(payload) ?? {};
}

function parseShare(data: Record<string, unknown>): WishlistShareState | null {
  if (!isRecord(data.share)) return null;
  const share = data.share;
  const visibility = share.visibility === "link_only" ? "link_only" : "private";
  return {
    id: typeof share.id === "string" ? share.id : undefined,
    visibility,
    has_token: share.has_token === true,
    message: readNullableString(share.message),
    expires_at: readNullableString(share.expires_at),
    views_count: readNumber(share.views_count),
    added_count: readNumber(share.added_count),
    added_lines: readNumber(share.added_lines),
    status: readString(share.status, visibility),
  };
}

function parseSettings(data: Record<string, unknown>): WishlistShareSettings {
  const settings = isRecord(data.settings) ? data.settings : {};
  return {
    enabled: settings.enabled !== false,
    default_expiry_days:
      typeof settings.default_expiry_days === "number" ? settings.default_expiry_days : null,
    message_max_length: readNumber(settings.message_max_length, 280),
  };
}

export async function fetchMyShare(): Promise<MyShareResponse> {
  const data = await requestJson("/api/ext/siro/wishlist-sharing/mine", { auth: true });
  return {
    share: parseShare(data),
    settings: parseSettings(data),
    link: readNullableString(data.link),
  };
}

export async function updateMyShare(input: {
  visibility?: "private" | "link_only";
  message?: string | null;
  expiry_days?: number | null;
}): Promise<MyShareResponse> {
  const data = await requestJson("/api/ext/siro/wishlist-sharing/mine", {
    method: "PUT",
    body: JSON.stringify(input),
    auth: true,
    idempotent: true,
  });
  return {
    share: parseShare(data),
    settings: parseSettings(data),
    link: readNullableString(data.link),
  };
}

export async function regenerateMyShare(): Promise<MyShareResponse> {
  const data = await requestJson("/api/ext/siro/wishlist-sharing/mine/regenerate", {
    method: "POST",
    body: JSON.stringify({}),
    auth: true,
    idempotent: true,
  });
  return {
    share: parseShare(data),
    settings: parseSettings(data),
    link: readNullableString(data.link),
  };
}

export async function revokeMyShare(): Promise<MyShareResponse> {
  const data = await requestJson("/api/ext/siro/wishlist-sharing/mine/revoke", {
    method: "POST",
    body: JSON.stringify({}),
    auth: true,
    idempotent: true,
  });
  return {
    share: parseShare(data),
    settings: parseSettings(data),
    link: readNullableString(data.link),
  };
}

export async function fetchSharedList(token: string): Promise<SharedWishlist> {
  const data = await requestJson(
    `/api/ext/siro/wishlist-sharing/shared/${encodeURIComponent(token)}`,
  );
  const items = Array.isArray(data.items) ? data.items : [];
  return {
    message: readNullableString(data.message),
    items: items
      .filter((item): item is Record<string, unknown> => isRecord(item))
      .map((item) => ({
        product_id: readString(item.product_id),
        slug: readNullableString(item.slug),
        variant_id: readNullableString(item.variant_id),
        added_at: readNullableString(item.added_at),
      })),
    views_count: readNumber(data.views_count),
  };
}

/** Best-effort conversion beacon: a failed beacon never blocks the cart result. */
export async function sendConvertedBeacon(
  token: string,
  added: number,
  skipped: number,
): Promise<void> {
  try {
    await requestJson(
      `/api/ext/siro/wishlist-sharing/shared/${encodeURIComponent(token)}/converted`,
      {
        method: "POST",
        body: JSON.stringify({ added, skipped }),
        idempotent: true,
      },
    );
  } catch {
    // Fire-and-forget by design (SPEC §5.3).
  }
}

export function readShareTokenFromUrl(): string | null {
  if (typeof window === "undefined") return null;
  const token = new URLSearchParams(window.location.search).get("wishlist-share");
  return token !== null && token !== "" ? token : null;
}

export function readStoredShareLink(): string | null {
  try {
    if (typeof window === "undefined") return null;
    const link = window.localStorage.getItem(WISHLIST_SHARE_LINK_KEY);
    return link !== null && link !== "" ? link : null;
  } catch {
    return null;
  }
}

export function storeShareLink(link: string): void {
  try {
    window.localStorage.setItem(WISHLIST_SHARE_LINK_KEY, link);
  } catch {
    // Private mode / quota: the link stays in component state only.
  }
}

export function clearStoredShareLink(): void {
  try {
    window.localStorage.removeItem(WISHLIST_SHARE_LINK_KEY);
  } catch {
    // Ignore.
  }
}

export interface AddAllLine {
  variantId: string;
  label: string;
}

export interface AddAllResult {
  added: number;
  skipped: { variantId: string; label: string; reason: string }[];
}

/**
 * Add-all via the storefront's own `/cart/add` route handler, one line at
 * a time, sequentially (SPEC §5.3 — a parallel burst would make partial
 * failure reporting unordered). The handler 303s to `/cart?added=1` on
 * success and back to the referring page with `?add=failed` on failure
 * (falling back to `/cart?add=failed` with no usable referer); the fetch
 * FOLLOWS the redirect and the outcome is classified from the FINAL URL.
 *
 * Do NOT use `redirect: "manual"` + the `Location` header here: Chromium
 * returns an opaque-redirect (status 0, no headers) for manual redirects
 * even when the target is same-origin, so the `Location` is never
 * readable and every line would classify as failed (found live 29 Nov
 * 2026: raw 303 + `Location: /cart?added=1`, fetch saw status 0).
 */
export async function addAllToCart(
  lines: AddAllLine[],
  failedLabel: string,
): Promise<AddAllResult> {
  const skipped: AddAllResult["skipped"] = [];
  let added = 0;
  for (const line of lines) {
    const form = new FormData();
    form.append("product_id", line.variantId);
    form.append("quantity", "1");
    let ok = false;
    try {
      const response = await fetch("/cart/add", {
        method: "POST",
        body: form,
      });
      ok = response.ok && response.url.includes("added=1");
    } catch {
      ok = false;
    }
    if (ok) {
      added += 1;
    } else {
      skipped.push({ variantId: line.variantId, label: line.label, reason: failedLabel });
    }
  }
  return { added, skipped };
}
