"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * BNPL storefront client (siro/bnpl).
 *
 * Reads the public provider list for checkout/PDP messaging. Credentials
 * never reach the storefront; eligibility and hosted sessions are backend
 * decisions (see the plugin README).
 */

export interface BnplProvider {
  provider: string;
  label: string;
  gateway: string;
  mode: string;
  configured: boolean;
  installments: number;
  min_amount_minor: number;
  max_amount_minor: number;
  countries: string[];
  currencies: string[];
  show_on_pdp: boolean;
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

function readProvider(value: unknown): BnplProvider | null {
  if (!isRecord(value)) return null;
  const provider = readString(value.provider);
  if (provider === "") return null;
  return {
    provider,
    label: readString(value.label) || provider,
    gateway: readString(value.gateway),
    mode: readString(value.mode),
    configured: value.configured === true,
    installments: Math.max(1, readNumber(value.installments) || 1),
    min_amount_minor: readNumber(value.min_amount_minor),
    max_amount_minor: readNumber(value.max_amount_minor),
    countries: readStringList(value.countries),
    currencies: readStringList(value.currencies),
    show_on_pdp: value.show_on_pdp !== false,
    show_on_checkout: value.show_on_checkout !== false,
  };
}

/** Enabled BNPL providers for the current scope; empty when none/disabled. */
export async function fetchBnplProviders(): Promise<BnplProvider[]> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/bnpl/public`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`BNPL providers failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const list = data !== null && Array.isArray(data.providers) ? data.providers : [];
  return list
    .map((entry) => readProvider(entry))
    .filter((entry): entry is BnplProvider => entry !== null);
}
