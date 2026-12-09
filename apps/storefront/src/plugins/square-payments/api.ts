"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Square Payments storefront client (siro/square-payments).
 *
 * Reads the public config (application/location IDs for the Web Payments
 * SDK) and creates guest-safe payments. Amount/currency are backend
 * decisions taken from the order; the access token and webhook signature
 * key never reach the storefront (see the plugin README).
 */

export interface SquarePublicConfig {
  gateway: string;
  label: string;
  enabled: boolean;
  mode: string;
  configured: boolean;
  capture_mode: string;
  application_id: string;
  location_id: string;
  min_amount_minor: number;
  max_amount_minor: number;
  countries: string[];
  currencies: string[];
  show_on_checkout: boolean;
}

export interface SquarePaymentResult {
  id: string;
  state: string;
  provider_ref: string;
  amount_minor: number;
  currency: string;
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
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

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function readNumber(value: unknown): number {
  return typeof value === "number" && Number.isFinite(value) ? value : 0;
}

function readStringList(value: unknown): string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === "string") : [];
}

function readData(payload: unknown): Record<string, unknown> | null {
  return isRecord(payload) && isRecord(payload.data) ? payload.data : null;
}

/** Public Square config for the current scope; null when unavailable. */
export async function fetchSquareConfig(): Promise<SquarePublicConfig | null> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/square-payments/public`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Square config failed: ${response.status}`);
  }
  const data = readData(await response.json());
  if (data === null) return null;
  return {
    gateway: readString(data.gateway) || "square",
    label: readString(data.label) || "Square",
    enabled: data.enabled === true,
    mode: readString(data.mode) || "sandbox",
    configured: data.configured === true,
    capture_mode: readString(data.capture_mode) || "automatic",
    application_id: readString(data.application_id),
    location_id: readString(data.location_id),
    min_amount_minor: readNumber(data.min_amount_minor),
    max_amount_minor: readNumber(data.max_amount_minor),
    countries: readStringList(data.countries),
    currencies: readStringList(data.currencies),
    show_on_checkout: data.show_on_checkout !== false,
  };
}

export interface CreateSquarePaymentInput {
  orderNumber: string;
  email: string;
  sourceId: string;
  country: string;
}

/** Guest-safe payment creation; the backend verifies order + email. */
export async function createSquarePayment(input: CreateSquarePaymentInput): Promise<SquarePaymentResult> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/square-payments/public/payments`, {
    method: "POST",
    cache: "no-store",
    headers: {
      ...scopeHeaders(),
      "Content-Type": "application/json",
      "Idempotency-Key": `square-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`,
    },
    body: JSON.stringify({
      order_number: input.orderNumber,
      email: input.email,
      source_id: input.sourceId,
      country: input.country,
    }),
  });
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const message = isRecord(payload) ? readString(payload.message) : "";
    throw new Error(message || `Square payment failed: ${response.status}`);
  }
  const data = readData(payload);
  if (data === null) {
    throw new Error("Square payment failed: invalid response");
  }
  return {
    id: readString(data.id),
    state: readString(data.state),
    provider_ref: readString(data.provider_ref),
    amount_minor: readNumber(data.amount_minor),
    currency: readString(data.currency),
  };
}
