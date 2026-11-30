"use client";

/**
 * GDPR Data Requests storefront client (siro/gdpr-requests).
 *
 * Direct fetch with the customer access token + scope headers, the same
 * pattern as the loyalty-points plugin. No fixture data: every row comes
 * from a live backend response. The guest modal fetches nothing on open —
 * only the submit / resend calls below run, after the shopper acts.
 */

import { getCustomerAccessToken } from "@/services/customer";

export type GdprRequestType = "export" | "erasure" | "rectification";

export interface GdprRequest {
  id: string;
  type: GdprRequestType | string;
  state: string;
  is_guest: boolean;
  customer_id?: string | null;
  submitted_at: string;
  sla_due_at: string;
  fulfilled_at?: string | null;
  closed_at?: string | null;
  blocked_reason?: string | null;
  rejection_reason?: string | null;
  download_available: boolean;
}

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

function idempotencyKey(prefix: string): string {
  return `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function readData(value: unknown): Record<string, unknown> | null {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return null;
  const record = value as Record<string, unknown>;
  const data = record.data;
  if (typeof data !== "object" || data === null || Array.isArray(data)) return null;
  return data as Record<string, unknown>;
}

function readString(value: unknown, fallback = ""): string {
  return typeof value === "string" ? value : fallback;
}

function readRequest(value: unknown): GdprRequest | null {
  const data = readData(value) ?? (typeof value === "object" && value !== null ? (value as Record<string, unknown>) : null);
  if (data === null) return null;
  const id = readString(data.id);
  if (id === "") return null;
  return {
    id,
    type: readString(data.type),
    state: readString(data.state),
    is_guest: data.is_guest === true,
    customer_id: typeof data.customer_id === "string" ? data.customer_id : null,
    submitted_at: readString(data.submitted_at ?? data.created_at),
    sla_due_at: readString(data.sla_due_at),
    fulfilled_at: typeof data.fulfilled_at === "string" ? data.fulfilled_at : null,
    closed_at: typeof data.closed_at === "string" ? data.closed_at : null,
    blocked_reason: typeof data.blocked_reason === "string" ? data.blocked_reason : null,
    rejection_reason: typeof data.rejection_reason === "string" ? data.rejection_reason : null,
    download_available: data.download_available === true,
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
      ...(idempotent ? { "Idempotency-Key": idempotencyKey(idempotencyPrefix ?? "gdpr") } : {}),
    },
  });
  if (!response.ok) {
    throw new Error(`GDPR request failed: ${response.status}`);
  }
  return (await response.json()) as unknown;
}

/** Signed-in shopper's requests (newest first). Empty when signed out. */
export async function fetchMyRequests(): Promise<GdprRequest[]> {
  if (getCustomerAccessToken() === "") return [];
  const payload = await requestJson("/api/ext/siro/gdpr-requests/requests");
  // The list endpoint carries `data` as an ARRAY, which readData()
  // (record-only) would drop — unwrap it here instead.
  const raw =
    typeof payload === "object" && payload !== null
      ? (payload as Record<string, unknown>).data
      : null;
  const list = Array.isArray(raw) ? raw : [];
  return list
    .map((entry) => readRequest({ data: entry }))
    .filter((entry): entry is GdprRequest => entry !== null);
}

export async function submitRequest(
  type: GdprRequestType,
  details: Record<string, string> = {},
): Promise<GdprRequest> {
  const payload = await requestJson("/api/ext/siro/gdpr-requests/requests", {
    method: "POST",
    body: JSON.stringify({ type, ...details }),
    idempotent: true,
    idempotencyPrefix: "gdpr-submit",
  });
  const created = readRequest(payload);
  if (created === null) throw new Error("GDPR request could not be created");
  return created;
}

export async function cancelRequest(id: string): Promise<GdprRequest> {
  const payload = await requestJson(`/api/ext/siro/gdpr-requests/requests/${encodeURIComponent(id)}/cancel`, {
    method: "POST",
    body: JSON.stringify({}),
    idempotent: true,
    idempotencyPrefix: "gdpr-cancel",
  });
  const updated = readRequest(payload);
  if (updated === null) throw new Error("GDPR request could not be cancelled");
  return updated;
}

export async function confirmRequest(id: string): Promise<GdprRequest> {
  const payload = await requestJson(`/api/ext/siro/gdpr-requests/requests/${encodeURIComponent(id)}/confirm`, {
    method: "POST",
    body: JSON.stringify({}),
    idempotent: true,
    idempotencyPrefix: "gdpr-confirm",
  });
  const updated = readRequest(payload);
  if (updated === null) throw new Error("GDPR request could not be confirmed");
  return updated;
}

/** Download the signed-in shopper's export file (auth header required). */
export async function downloadMyExport(id: string): Promise<void> {
  const base = apiBaseUrl();
  const response = await fetch(`${base}/api/ext/siro/gdpr-requests/requests/${encodeURIComponent(id)}/download`, {
    cache: "no-store",
    headers: authHeaders(),
  });
  if (!response.ok) throw new Error(`GDPR download failed: ${response.status}`);
  const blob = await response.blob();
  const url = window.URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = "sirocommerce-personal-data.json";
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  window.URL.revokeObjectURL(url);
}

/** Guest submission: order number + the email on that order. */
export async function submitGuestRequest(
  orderNumber: string,
  email: string,
  type: "export" | "erasure",
): Promise<GdprRequest> {
  const payload = await requestJson("/api/ext/siro/gdpr-requests/public/requests", {
    method: "POST",
    body: JSON.stringify({ order_number: orderNumber, email, type }),
    idempotent: true,
    idempotencyPrefix: "gdpr-guest",
  });
  const created = readRequest(payload);
  if (created === null) throw new Error("GDPR guest request could not be created");
  return created;
}

/** Resend the guest verification email (same link, max 3 resends). */
export async function resendGuestVerify(requestId: string, email: string): Promise<void> {
  await requestJson("/api/ext/siro/gdpr-requests/public/resend-verify", {
    method: "POST",
    body: JSON.stringify({ request_id: requestId, email }),
    idempotent: true,
    idempotencyPrefix: "gdpr-resend",
  });
}
