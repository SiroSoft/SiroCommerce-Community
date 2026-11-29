"use client";

/**
 * Loyalty Points storefront client (siro/loyalty-points).
 *
 * The plugin owns no ledger, balance or tiers — those live in core. This
 * module only calls live endpoints:
 *   - core balance: `customer().getLoyalty()` (GET /api/account/loyalty)
 *   - plugin history / burn / void / consume / public settings:
 *     direct fetch with the customer access token + scope headers, the same
 *     pattern as the free-shipping-banner public fetch.
 * It never reads the `fixtureLoyalty` branch of services/customer.ts: the
 * fixture-trap test (`loyalty-points.test.tsx`, test 24) fails if a rendered
 * balance comes from anywhere but a live backend response.
 */

import { getCustomerAccessToken } from "@/services/customer";

export interface LoyaltyHistoryRow {
  id?: string | number;
  operation: string;
  points: number;
  order_id?: string | null;
  expires_at?: string | null;
  expired_at?: string | null;
  created_at?: string | null;
}

export interface LoyaltyPublicSettings {
  points_value_minor: number;
  min_burn_points: number;
  max_burn_points_per_order: number;
  burn_coupon_valid_days: number;
  auto_accrual_enabled: boolean;
  burn_enabled: boolean;
}

export interface LoyaltyRedemption {
  id: string;
  coupon_code: string;
  points: number;
  value_minor: number;
  currency: string;
  state: string;
  order_id?: string | null;
  expires_at?: string | null;
  created_at?: string | null;
  consumed_at?: string | null;
}

export interface LoyaltyOrderSummary {
  id: string;
  number: string;
  grand_total_minor: number;
  currency: string;
  payment_method: string;
}

export interface BurnRecord {
  coupon_code: string;
  cart_id: string;
  points: number;
  value_minor: number;
  currency: string;
  expires_at: string | null;
}

/** sessionStorage key for the burn record (spec §8.2 Step 3). */
export const BURN_RECORD_KEY = "siro.loyalty-points.burn";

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
  return `loyalty-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function readData(value: unknown): Record<string, unknown> | null {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return null;
  const record = value as Record<string, unknown>;
  const data = record.data;
  if (typeof data !== "object" || data === null || Array.isArray(data)) return null;
  return data as Record<string, unknown>;
}

function readNumber(value: unknown, fallback = 0): number {
  return typeof value === "number" && Number.isFinite(value) ? value : fallback;
}

function readString(value: unknown, fallback = ""): string {
  return typeof value === "string" ? value : fallback;
}

async function requestJson(
  path: string,
  init: RequestInit & { idempotent?: boolean } = {},
): Promise<Record<string, unknown>> {
  const base = apiBaseUrl();
  const { idempotent, ...rest } = init;
  const response = await fetch(`${base}${path}`, {
    cache: "no-store",
    ...rest,
    headers: {
      ...authHeaders(),
      ...(rest.method && rest.method !== "GET" ? { "Content-Type": "application/json" } : {}),
      ...(rest.headers ?? {}),
      ...(idempotent ? { "Idempotency-Key": idempotencyKey() } : {}),
    },
  });
  if (!response.ok) {
    throw new Error(`Loyalty request failed: ${response.status}`);
  }
  const payload = (await response.json()) as unknown;
  return readData(payload) ?? {};
}

export async function fetchLoyaltyHistory(limit = 50, offset = 0): Promise<LoyaltyHistoryRow[]> {
  const data = await requestJson(
    `/api/ext/siro/loyalty-points/history?limit=${limit}&offset=${offset}`,
  );
  const rows = Array.isArray(data.history) ? data.history : [];
  return rows
    .filter((row): row is Record<string, unknown> => typeof row === "object" && row !== null)
    .map((row) => ({
      id: typeof row.id === "string" || typeof row.id === "number" ? row.id : undefined,
      operation: readString(row.operation),
      points: readNumber(row.points),
      order_id: typeof row.order_id === "string" ? row.order_id : null,
      expires_at: typeof row.expires_at === "string" ? row.expires_at : null,
      expired_at: typeof row.expired_at === "string" ? row.expired_at : null,
      created_at: typeof row.created_at === "string" ? row.created_at : null,
    }));
}

let cachedSettings: { at: number; value: LoyaltyPublicSettings } | null = null;

/** Public settings, cached for 5 minutes (PDP earn line must never block). */
export async function fetchPublicSettings(): Promise<LoyaltyPublicSettings> {
  if (cachedSettings !== null && Date.now() - cachedSettings.at < 5 * 60 * 1000) {
    return cachedSettings.value;
  }
  const data = await requestJson("/api/ext/siro/loyalty-points/settings/public");
  const value: LoyaltyPublicSettings = {
    points_value_minor: readNumber(data.points_value_minor, 10),
    min_burn_points: readNumber(data.min_burn_points, 100),
    max_burn_points_per_order: readNumber(data.max_burn_points_per_order, 0),
    burn_coupon_valid_days: readNumber(data.burn_coupon_valid_days, 7),
    auto_accrual_enabled: data.auto_accrual_enabled !== 0 && data.auto_accrual_enabled !== false,
    burn_enabled: data.burn_enabled !== 0 && data.burn_enabled !== false,
  };
  cachedSettings = { at: Date.now(), value };
  return value;
}

/** Test hook: drop the settings cache so each test fetches fresh. */
export function clearPublicSettingsCache(): void {
  cachedSettings = null;
}

export async function burnPoints(
  cartId: string,
  points: number,
  cartToken?: string,
): Promise<LoyaltyRedemption> {
  const data = await requestJson("/api/ext/siro/loyalty-points/burn", {
    method: "POST",
    body: JSON.stringify({ cart_id: cartId, points }),
    idempotent: true,
    headers: cartToken ? { "X-Cart-Token": cartToken } : {},
  });
  return {
    id: readString(data.id),
    coupon_code: readString(data.coupon_code),
    points: readNumber(data.points),
    value_minor: readNumber(data.value_minor),
    currency: readString(data.currency, "VND"),
    state: readString(data.state, "reserved"),
    order_id: typeof data.order_id === "string" ? data.order_id : null,
    expires_at: typeof data.expires_at === "string" ? data.expires_at : null,
    created_at: typeof data.created_at === "string" ? data.created_at : null,
    consumed_at: typeof data.consumed_at === "string" ? data.consumed_at : null,
  };
}

export async function voidBurn(couponCode: string): Promise<void> {
  await requestJson("/api/ext/siro/loyalty-points/burn/void", {
    method: "POST",
    body: JSON.stringify({ coupon_code: couponCode }),
    idempotent: true,
  });
}

export async function consumePoints(orderId: string, couponCode: string): Promise<void> {
  await requestJson("/api/ext/siro/loyalty-points/consume", {
    method: "POST",
    body: JSON.stringify({ order_id: orderId, coupon_code: couponCode }),
    idempotent: true,
  });
}

/** Latest orders for the signed-in customer (newest first from the API). */
export async function fetchLatestOrderList(): Promise<LoyaltyOrderSummary[]> {
  const base = apiBaseUrl();
  if (base === "") return [];
  const response = await fetch(`${base}/api/account/orders`, {
    cache: "no-store",
    headers: authHeaders(),
  });
  if (!response.ok) throw new Error(`Loyalty orders request failed: ${response.status}`);
  const payload = (await response.json()) as unknown;
  const data =
    typeof payload === "object" && payload !== null && !Array.isArray(payload)
      ? (payload as Record<string, unknown>).data
      : payload;
  const list = Array.isArray(data) ? data : [];
  return list
    .filter((entry): entry is Record<string, unknown> => typeof entry === "object" && entry !== null)
    .map((entry) => {
      const total =
        typeof entry.total === "object" && entry.total !== null
          ? (entry.total as Record<string, unknown>)
          : {};
      const payment =
        typeof entry.payment === "object" && entry.payment !== null
          ? (entry.payment as Record<string, unknown>)
          : {};
      return {
        id: readString(entry.id),
        number: readString(entry.number),
        grand_total_minor: readNumber(
          entry.grand_total_minor ?? total.amount_minor,
          0,
        ),
        currency: readString(entry.currency ?? total.currency, "VND"),
        payment_method: readString(
          payment.method ?? entry.payment_method,
          "",
        ),
      };
    })
    .filter((order) => order.id !== "");
}

/** Current cart subtotal (minor) for the checkout re-validation (§3.2). */
export async function fetchCartSubtotal(cartId: string, cartToken?: string): Promise<number | null> {
  const base = apiBaseUrl();
  if (base === "") return null;
  const response = await fetch(`${base}/api/carts/${encodeURIComponent(cartId)}`, {
    cache: "no-store",
    headers: {
      ...scopeHeaders(),
      ...(cartToken ? { "X-Cart-Token": cartToken } : {}),
    },
  });
  if (!response.ok) return null;
  const payload = (await response.json()) as unknown;
  const data = readData(payload);
  if (data === null) return null;
  const subtotal = readNumber(data.subtotal_minor ?? data.subtotal, -1);
  if (subtotal >= 0) return subtotal;
  if (Array.isArray(data.lines)) {
    return data.lines.reduce((sum, entry) => {
      if (typeof entry !== "object" || entry === null) return sum;
      const line = entry as Record<string, unknown>;
      return sum + readNumber(line.line_total ?? line.total, 0);
    }, 0);
  }
  return null;
}

// ------------------------------------------------------------ burn record

export function readBurnRecord(): BurnRecord | null {
  try {
    const raw = window.sessionStorage.getItem(BURN_RECORD_KEY);
    if (raw === null) return null;
    const parsed = JSON.parse(raw) as unknown;
    if (typeof parsed !== "object" || parsed === null) return null;
    const record = parsed as Record<string, unknown>;
    if (typeof record.coupon_code !== "string" || typeof record.cart_id !== "string") return null;
    return {
      coupon_code: record.coupon_code,
      cart_id: record.cart_id,
      points: readNumber(record.points),
      value_minor: readNumber(record.value_minor),
      currency: readString(record.currency, "VND"),
      expires_at: typeof record.expires_at === "string" ? record.expires_at : null,
    };
  } catch {
    return null;
  }
}

export function saveBurnRecord(record: BurnRecord): void {
  try {
    window.sessionStorage.setItem(BURN_RECORD_KEY, JSON.stringify(record));
  } catch {
    // Storage is best-effort; the burn still happened server-side.
  }
}

export function clearBurnRecord(): void {
  try {
    window.sessionStorage.removeItem(BURN_RECORD_KEY);
  } catch {
    // Ignore storage failures.
  }
}
