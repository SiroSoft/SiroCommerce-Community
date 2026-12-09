"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Wallet Checkout storefront client (siro/wallet-checkout).
 *
 * Reads the public wallet configuration for the checkout surface. Secret
 * keys never reach the storefront; the publishable key is public by design
 * and only present when the plugin is enabled.
 */

export interface WalletPublicConfig {
  enabled: boolean;
  gateway: string;
  mode: string;
  configured: boolean;
  apple_pay_enabled: boolean;
  google_pay_enabled: boolean;
  publishable_key: string;
  merchant_name: string;
  merchant_country: string;
  min_amount_minor: number;
  max_amount_minor: number;
  countries: string[];
  currencies: string[];
  apple_pay_domain: string;
  domain_verified: boolean;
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

/** Public wallet config for the current scope; null when unavailable. */
export async function fetchWalletConfig(): Promise<WalletPublicConfig | null> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/wallet-checkout/public`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Wallet config failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  if (data === null) return null;
  return {
    enabled: data.enabled === true,
    gateway: readString(data.gateway),
    mode: readString(data.mode),
    configured: data.configured === true,
    apple_pay_enabled: data.apple_pay_enabled === true,
    google_pay_enabled: data.google_pay_enabled === true,
    publishable_key: readString(data.publishable_key),
    merchant_name: readString(data.merchant_name),
    merchant_country: readString(data.merchant_country),
    min_amount_minor: readNumber(data.min_amount_minor),
    max_amount_minor: readNumber(data.max_amount_minor),
    countries: readStringList(data.countries),
    currencies: readStringList(data.currencies),
    apple_pay_domain: readString(data.apple_pay_domain),
    domain_verified: data.domain_verified === true,
    show_on_checkout: data.show_on_checkout !== false,
  };
}
