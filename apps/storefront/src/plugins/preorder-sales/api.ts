"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

import { CART_COOKIE, CART_TOKEN_COOKIE, readCartCookies } from "@/lib/cart-session";

export const PREORDER_SALES_SLOT_ID = "siro/preorder-sales";

export interface PreorderWindow {
  id: string;
  variant_id: string;
  variant_sku: string;
  expected_date: string | null;
  expected_note: string | null;
  max_qty: number | null;
  sold_qty: number;
  remaining_cap: number | null;
  status: string;
  version: number;
  available_qty: number;
  purchasable: boolean;
  reason: string;
}

export interface PreorderWindowsPayload {
  product_id: string;
  is_preorder: boolean;
  allow_backorder: boolean;
  windows: PreorderWindow[];
}

export interface PreorderCartLine {
  cart_line_id: string;
  variant_id: string;
  name: string;
  sku: string;
  qty: number;
  unit_price_minor: number;
  expected_date: string | null;
  expected_note: string | null;
}

export interface PreorderCartPayload {
  cart_id: string;
  has_preorder: boolean;
  ship_when_whole: boolean;
  lines: PreorderCartLine[];
}

export interface PreorderQueueRow {
  id: string;
  buyer: string;
  product: string;
  variant_id: string;
  qty: string;
  order_number: string;
  order_id: string;
  expected_date_current: string;
  expected_date_at_order: string;
  state: string;
  queue_position: string;
  allocated_at: string;
  fulfilled_at: string;
  cancelled_at: string;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(record: Record<string, unknown>, key: string): string {
  const value = record[key];
  return typeof value === "string" ? value : "";
}

function readNullableString(record: Record<string, unknown>, key: string): string | null {
  const value = record[key];
  return typeof value === "string" ? value : null;
}

function readNumber(record: Record<string, unknown>, key: string, fallback = 0): number {
  const value = record[key];
  return typeof value === "number" && Number.isFinite(value) ? value : fallback;
}

function readNullableNumber(record: Record<string, unknown>, key: string): number | null {
  const value = record[key];
  return typeof value === "number" && Number.isFinite(value) ? value : null;
}

function readData(payload: unknown): Record<string, unknown> | null {
  if (!isRecord(payload) || payload.success !== true || !isRecord(payload.data)) return null;
  return payload.data;
}

export function readWindows(payload: unknown): PreorderWindowsPayload | null {
  const data = readData(payload);
  if (data === null) return null;
  const rawWindows = Array.isArray(data.windows) ? data.windows : [];
  const windows: PreorderWindow[] = [];
  for (const entry of rawWindows) {
    if (!isRecord(entry)) continue;
    windows.push({
      id: readString(entry, "id"),
      variant_id: readString(entry, "variant_id"),
      variant_sku: readString(entry, "variant_sku"),
      expected_date: readNullableString(entry, "expected_date"),
      expected_note: readNullableString(entry, "expected_note"),
      max_qty: readNullableNumber(entry, "max_qty"),
      sold_qty: readNumber(entry, "sold_qty"),
      remaining_cap: readNullableNumber(entry, "remaining_cap"),
      status: readString(entry, "status"),
      version: readNumber(entry, "version", 1),
      available_qty: readNumber(entry, "available_qty"),
      purchasable: entry.purchasable === true,
      reason: readString(entry, "reason"),
    });
  }
  return {
    product_id: readString(data, "product_id"),
    is_preorder: data.is_preorder === true,
    allow_backorder: data.allow_backorder === true,
    windows,
  };
}

export function readCartPreorders(payload: unknown): PreorderCartPayload | null {
  const data = readData(payload);
  if (data === null) return null;
  const rawLines = Array.isArray(data.lines) ? data.lines : [];
  const lines: PreorderCartLine[] = [];
  for (const entry of rawLines) {
    if (!isRecord(entry)) continue;
    lines.push({
      cart_line_id: readString(entry, "cart_line_id"),
      variant_id: readString(entry, "variant_id"),
      name: readString(entry, "name"),
      sku: readString(entry, "sku"),
      qty: readNumber(entry, "qty", 1),
      unit_price_minor: readNumber(entry, "unit_price_minor"),
      expected_date: readNullableString(entry, "expected_date"),
      expected_note: readNullableString(entry, "expected_note"),
    });
  }
  return {
    cart_id: readString(data, "cart_id"),
    has_preorder: data.has_preorder === true,
    ship_when_whole: data.ship_when_whole === true,
    lines,
  };
}

export function readQueueRow(entry: unknown): PreorderQueueRow | null {
  if (!isRecord(entry)) return null;
  return {
    id: readString(entry, "id"),
    buyer: readString(entry, "buyer"),
    product: readString(entry, "product"),
    variant_id: readString(entry, "variant_id"),
    qty: readString(entry, "qty"),
    order_number: readString(entry, "order_number"),
    order_id: readString(entry, "order_id"),
    expected_date_current: readString(entry, "expected_date_current"),
    expected_date_at_order: readString(entry, "expected_date_at_order"),
    state: readString(entry, "state"),
    queue_position: readString(entry, "queue_position"),
    allocated_at: readString(entry, "allocated_at"),
    fulfilled_at: readString(entry, "fulfilled_at"),
    cancelled_at: readString(entry, "cancelled_at"),
  };
}

export function readQueueRows(payload: unknown): PreorderQueueRow[] {
  const data = readData(payload);
  if (data === null) return [];
  const raw = Array.isArray(data.preorders) ? data.preorders : [];
  const rows: PreorderQueueRow[] = [];
  for (const entry of raw) {
    const row = readQueueRow(entry);
    if (row !== null) rows.push(row);
  }
  return rows;
}

export function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

export function scopeHeaders(locale?: string): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Store-Id": storefrontStoreId(),
    "X-Channel-Id": storefrontChannelId(),
    "X-Locale": locale?.trim() || storefrontLocaleId(),
    "X-Currency": storefrontCurrencyId(),
  };
  const feToken = process.env.NEXT_PUBLIC_FE_TOKEN;
  if (feToken) headers["X-Siro-FE"] = feToken;
  return headers;
}

/** One idempotency key per submission (the extension POSTs require the header). */
export function newIdempotencyKey(): string {
  const cryptoObject = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto;
  if (typeof cryptoObject?.randomUUID === "function") return cryptoObject.randomUUID();
  return `preorder-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export function extensionBase(): string {
  return `${apiBase()}/api/ext/siro/preorder-sales`;
}

/** Human date for the slot UI: the ISO date as-is, or the TBC copy. */
export function expectedDateLabel(expectedDate: string | null, tbcLabel = "to be confirmed"): string {
  return expectedDate !== null && expectedDate !== "" ? expectedDate : tbcLabel;
}

/**
 * Persist the cart session the preorder add returns, so the cart page and
 * the cart slot read the same cart on the next navigation. Mirrors the
 * server-side cookie names (`@/lib/cart-session`).
 */
export function setCartCookies(cartId: string, accessToken: string): void {
  if (typeof document === "undefined") return;
  const maxAge = 60 * 60 * 24 * 30;
  document.cookie = `${CART_COOKIE}=${encodeURIComponent(cartId)}; path=/; max-age=${maxAge}; SameSite=Lax`;
  if (accessToken !== "") {
    document.cookie = `${CART_TOKEN_COOKIE}=${encodeURIComponent(accessToken)}; path=/; max-age=${maxAge}; SameSite=Lax`;
  }
}

export function readCurrentCart(): { cartId?: string; cartToken?: string } {
  return readCartCookies();
}
