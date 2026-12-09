"use client";
import { readCartCookies } from "@/lib/cart-session";
import {
  storefrontChannelId,
  storefrontCurrencyId,
  storefrontLocaleId,
  storefrontStoreId,
} from "@/lib/scope-env";

/**
 * Table Rate Shipping storefront client (siro/table-rate-shipping).
 *
 * Rates are computed by the backend from the shopper's own cart
 * (subtotal, variant weight, item count) and the destination; the
 * storefront only renders them and binds the pick to the cart. The
 * charged amount is recomputed server-side at quote time.
 */

export interface TableRateOption {
  id: string;
  rate_id: string;
  label: string;
  amount_minor: number;
  currency: string;
  zone_name: string;
  free: boolean;
  selected: boolean;
}

export interface TableRateQuote {
  enabled: boolean;
  currency: string;
  country: string;
  region: string;
  subtotal_minor: number;
  weight_g: number;
  item_count: number;
  rates: TableRateOption[];
  selection: { rate_id: string; amount_minor: number; currency: string } | null;
}

export function apiBaseUrl(): string {
  return (
    process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ??
    process.env.NEXT_PUBLIC_API_URL ??
    ""
  ).replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "Content-Type": "application/json",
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

function readRate(value: unknown): TableRateOption | null {
  if (!isRecord(value)) return null;
  const rateId = readString(value.rate_id);
  if (rateId === "") return null;
  return {
    id: readString(value.id),
    rate_id: rateId,
    label: readString(value.label),
    amount_minor: readNumber(value.amount_minor),
    currency: readString(value.currency),
    zone_name: readString(value.zone_name),
    free: value.free === true,
    selected: value.selected === true,
  };
}

function dataOf(payload: unknown): Record<string, unknown> | null {
  return isRecord(payload) && isRecord(payload.data) ? payload.data : null;
}

export function currentCart(): { cartId?: string; cartToken?: string } {
  return readCartCookies();
}

/** Applicable rates for the cart + destination. Throws on failure. */
export async function fetchRates(
  cartId: string,
  cartToken: string,
  country: string,
  region: string,
): Promise<TableRateQuote> {
  const query = new URLSearchParams({
    cart_id: cartId,
    cart_token: cartToken,
    country,
    region,
  });
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/table-rate-shipping/public/rates?${query.toString()}`,
    { method: "GET", cache: "no-store", headers: scopeHeaders() },
  );
  if (!response.ok) {
    throw new Error(`Table rate list failed: ${response.status}`);
  }
  const data = dataOf(await response.json());
  const rates = data !== null && Array.isArray(data.rates) ? data.rates : [];
  const selection = data !== null && isRecord(data.selection) ? data.selection : null;
  return {
    enabled: data !== null && data.enabled === true,
    currency: data !== null ? readString(data.currency) : "",
    country: data !== null ? readString(data.country) : country,
    region: data !== null ? readString(data.region) : region,
    subtotal_minor: data !== null ? readNumber(data.subtotal_minor) : 0,
    weight_g: data !== null ? readNumber(data.weight_g) : 0,
    item_count: data !== null ? readNumber(data.item_count) : 0,
    rates: rates
      .map((entry) => readRate(entry))
      .filter((entry): entry is TableRateOption => entry !== null),
    selection:
      selection !== null && readString(selection.rate_id) !== ""
        ? {
            rate_id: readString(selection.rate_id),
            amount_minor: readNumber(selection.amount_minor),
            currency: readString(selection.currency),
          }
        : null,
  };
}

/** Bind the chosen rate to the cart (idempotent on the backend). */
export async function selectRate(
  cartId: string,
  cartToken: string,
  rateId: string,
  country: string,
  region: string,
): Promise<TableRateOption[]> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/table-rate-shipping/public/select`,
    {
      method: "POST",
      cache: "no-store",
      headers: {
        ...scopeHeaders(),
        "Idempotency-Key": `table-rate-${cartId}-${rateId}-${Date.now()}`,
      },
      body: JSON.stringify({
        cart_id: cartId,
        cart_token: cartToken,
        rate_id: rateId,
        country,
        region,
      }),
    },
  );
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const message =
      isRecord(payload) && typeof payload.message === "string"
        ? payload.message
        : `Table rate selection failed: ${response.status}`;
    throw new Error(message);
  }
  const data = dataOf(payload);
  const rates = data !== null && Array.isArray(data.rates) ? data.rates : [];
  return rates
    .map((entry) => readRate(entry))
    .filter((entry): entry is TableRateOption => entry !== null);
}
