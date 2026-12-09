"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Adyen Payments storefront client (siro/adyen-payments).
 *
 * Reads the public gateway payload for checkout messaging. The client key is
 * public by design (Adyen Web needs it); secrets never reach the
 * storefront. Session creation and webhook verification are backend
 * decisions (see the plugin README).
 */

export interface AdyenPublic {
  enabled: boolean;
  gateway: string;
  label: string;
  mode: string;
  configured: boolean;
  client_key: string;
  currencies: string[];
  countries: string[];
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

/** Public Adyen payload for the current scope; null when disabled/absent. */
export async function fetchAdyenPublic(): Promise<AdyenPublic | null> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/adyen-payments/public`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Adyen payments failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  if (data === null || data.enabled !== true) return null;
  return {
    enabled: true,
    gateway: readString(data.gateway) || "adyen",
    label: readString(data.label) || "Adyen",
    mode: readString(data.mode),
    configured: data.configured === true,
    client_key: readString(data.client_key),
    currencies: readStringList(data.currencies),
    countries: readStringList(data.countries),
    min_amount_minor: readNumber(data.min_amount_minor),
    max_amount_minor: readNumber(data.max_amount_minor),
    auto_capture: data.auto_capture !== false,
    show_on_checkout: data.show_on_checkout !== false,
  };
}
