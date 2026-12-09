"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Shippo Shipping storefront client (siro/shippo-shipping).
 *
 * Quotes multi-carrier rates through the public endpoint; rates are
 * estimates until a Shippo token is configured and live-verified
 * (`source: fake`), and the UI labels them as such. No fetch until submit.
 */

export interface ShippoRate {
  rate_id: string;
  carrier: string;
  service: string;
  service_label: string;
  amount_minor: number;
  currency: string;
  eta_days_min: number;
  eta_days_max: number;
  zone: string;
  source: string;
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "Content-Type": "application/json",
    "X-Store-Id": storefrontStoreId(),
    "X-Channel-Id": storefrontChannelId(),
    "X-Locale": storefrontLocaleId(),
    "X-Currency": storefrontCurrencyId(),
    "Idempotency-Key": `shippo-quote-${Date.now()}-${Math.random().toString(36).slice(2)}`,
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

function readRate(value: unknown): ShippoRate | null {
  if (!isRecord(value)) return null;
  const carrier = readString(value.carrier);
  const service = readString(value.service);
  if (carrier === "" || service === "") return null;
  return {
    rate_id: readString(value.rate_id),
    carrier,
    service,
    service_label: readString(value.service_label) || service,
    amount_minor: readNumber(value.amount_minor),
    currency: readString(value.currency) || storefrontCurrencyId(),
    eta_days_min: readNumber(value.eta_days_min),
    eta_days_max: readNumber(value.eta_days_max),
    zone: readString(value.zone),
    source: readString(value.source),
  };
}

/** Quote Shippo carriers for a destination country + parcel weight. */
export async function requestShippoQuote(destinationCountry: string, weightKg: number): Promise<ShippoRate[]> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/shippo-shipping/public/quote`, {
    method: "POST",
    cache: "no-store",
    headers: scopeHeaders(),
    body: JSON.stringify({
      destination_country: destinationCountry,
      weight_g: Math.max(1, Math.round(weightKg * 1000)),
    }),
  });
  if (!response.ok) {
    throw new Error(`Shippo quote failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const list = data !== null && Array.isArray(data.rates) ? data.rates : [];
  return list.map(readRate).filter((entry): entry is ShippoRate => entry !== null);
}
