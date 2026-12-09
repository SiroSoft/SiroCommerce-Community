"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Razorpay Payments storefront client (siro/razorpay-payments).
 *
 * Reads the public gateway payload for checkout messaging. The key id is
 * public by design (Checkout.js needs it); secrets never reach the
 * storefront. Order creation and signature verification are backend
 * decisions (see the plugin README).
 */

export interface RazorpayPublic {
  enabled: boolean;
  gateway: string;
  label: string;
  mode: string;
  configured: boolean;
  key_id: string;
  currencies: string[];
  min_amount_minor: number;
  max_amount_minor: number;
  auto_capture: boolean;
  show_on_checkout: boolean;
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

/** Public Razorpay payload for the current scope; null when disabled/absent. */
export async function fetchRazorpayPublic(): Promise<RazorpayPublic | null> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/razorpay-payments/public`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Razorpay payments failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  if (data === null || data.enabled !== true) return null;
  return {
    enabled: true,
    gateway: readString(data.gateway) || "razorpay",
    label: readString(data.label) || "Razorpay",
    mode: readString(data.mode),
    configured: data.configured === true,
    key_id: readString(data.key_id),
    currencies: readStringList(data.currencies),
    min_amount_minor: readNumber(data.min_amount_minor),
    max_amount_minor: readNumber(data.max_amount_minor),
    auto_capture: data.auto_capture !== false,
    show_on_checkout: data.show_on_checkout !== false,
  };
}
