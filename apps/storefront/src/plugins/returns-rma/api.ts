"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Returns & RMA storefront client (siro/returns-rma).
 *
 * Guest-safe: every call carries only the scope headers (plus the
 * customer token when signed in, which the backend ignores — identity
 * is the order number + email pair, verified server-side). No fixture
 * data: every row comes from a live backend response.
 */

import { getCustomerAccessToken } from "@/services/customer";

export type ReturnReason = "damaged" | "wrong-item" | "size" | "change-of-mind" | "other";

export const RETURN_REASONS: readonly ReturnReason[] = [
  "damaged",
  "wrong-item",
  "size",
  "change-of-mind",
  "other",
];

export interface ReturnItem {
  name: string;
  qty: number;
}

export interface ReturnRequest {
  rma_code: string;
  order_number: string;
  reason: string;
  items: ReturnItem[];
  state: string;
  rejection_reason: string | null;
  admin_note: string | null;
  created_at: string;
  updated_at: string;
  instructions: string;
  return_window_days: number;
}

export interface ReturnsSettings {
  enabled: boolean;
  return_window_days: number;
  instructions: string;
  reasons: string[];
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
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

function authHeaders(): Record<string, string> {
  const token = getCustomerAccessToken();
  return token === "" ? scopeHeaders() : { ...scopeHeaders(), Authorization: `Bearer ${token}` };
}

function idempotencyKey(prefix: string): string {
  return `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function readData(value: unknown): Record<string, unknown> | null {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return null;
  const data = (value as Record<string, unknown>).data;
  if (typeof data !== "object" || data === null || Array.isArray(data)) return null;
  return data as Record<string, unknown>;
}

function readString(value: unknown, fallback = ""): string {
  return typeof value === "string" ? value : fallback;
}

function readItems(value: unknown): ReturnItem[] {
  if (!Array.isArray(value)) return [];
  const items: ReturnItem[] = [];
  for (const entry of value) {
    if (typeof entry !== "object" || entry === null) continue;
    const record = entry as Record<string, unknown>;
    const name = readString(record.name);
    if (name === "") continue;
    const qty = typeof record.qty === "number" && record.qty >= 1 ? record.qty : 1;
    items.push({ name, qty });
  }
  return items;
}

function readRequest(value: unknown): ReturnRequest | null {
  const data = readData(value);
  if (data === null) return null;
  const rmaCode = readString(data.rma_code);
  if (rmaCode === "") return null;
  return {
    rma_code: rmaCode,
    order_number: readString(data.order_number),
    reason: readString(data.reason),
    items: readItems(data.items),
    state: readString(data.state),
    rejection_reason: typeof data.rejection_reason === "string" ? data.rejection_reason : null,
    admin_note: typeof data.admin_note === "string" ? data.admin_note : null,
    created_at: readString(data.created_at),
    updated_at: readString(data.updated_at),
    instructions: readString(data.instructions),
    return_window_days:
      typeof data.return_window_days === "number" ? data.return_window_days : 30,
  };
}

async function requestJson(
  path: string,
  init: RequestInit & { idempotent?: boolean; idempotencyPrefix?: string } = {},
): Promise<unknown> {
  const base = apiBaseUrl();
  const { idempotent, idempotencyPrefix, ...rest } = init;
  const response = await fetch(`${base}${path}`, {
    cache: "no-store",
    ...rest,
    headers: {
      ...authHeaders(),
      ...(rest.method && rest.method !== "GET" ? { "Content-Type": "application/json" } : {}),
      ...(rest.headers ?? {}),
      ...(idempotent ? { "Idempotency-Key": idempotencyKey(idempotencyPrefix ?? "rma") } : {}),
    },
  });
  if (!response.ok) {
    throw new Error(`Returns request failed: ${response.status}`);
  }
  return (await response.json()) as unknown;
}

/** Public settings for the active scope; throws when the plugin is off. */
export async function fetchReturnsSettings(): Promise<ReturnsSettings> {
  const payload = await requestJson("/api/ext/siro/returns-rma/public");
  const data = readData(payload);
  if (data === null) throw new Error("Returns settings unavailable");
  return {
    enabled: data.enabled === true,
    return_window_days:
      typeof data.return_window_days === "number" ? data.return_window_days : 30,
    instructions: readString(data.instructions),
    reasons: Array.isArray(data.reasons)
      ? data.reasons.filter((reason): reason is string => typeof reason === "string")
      : [],
  };
}

export interface CreateReturnInput {
  orderNumber: string;
  email: string;
  reason: ReturnReason;
  /** Free-text item description, one item per line. */
  items: string;
  note?: string;
}

/** Create a return request; the backend verifies order number + email. */
export async function createReturnRequest(input: CreateReturnInput): Promise<ReturnRequest> {
  const payload = await requestJson("/api/ext/siro/returns-rma/public/requests", {
    method: "POST",
    body: JSON.stringify({
      order_number: input.orderNumber,
      email: input.email,
      reason: input.reason,
      items: input.items,
      ...(input.note ? { note: input.note } : {}),
    }),
    idempotent: true,
    idempotencyPrefix: "rma-create",
  });
  const created = readRequest(payload);
  if (created === null) throw new Error("Return request could not be created");
  return created;
}

/** Status lookup by RMA code + email (generic failure on any mismatch). */
export async function fetchReturnStatus(rmaCode: string, email: string): Promise<ReturnRequest> {
  const payload = await requestJson("/api/ext/siro/returns-rma/public/status", {
    method: "POST",
    body: JSON.stringify({ rma_code: rmaCode, email }),
    idempotent: true,
    idempotencyPrefix: "rma-status",
  });
  const found = readRequest(payload);
  if (found === null) throw new Error("Return request not found");
  return found;
}
