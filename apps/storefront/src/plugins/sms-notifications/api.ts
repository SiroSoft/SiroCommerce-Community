"use client";
import { readCartCookies } from "@/lib/cart-session";
import {
  storefrontChannelId,
  storefrontCurrencyId,
  storefrontLocaleId,
  storefrontStoreId,
} from "@/lib/scope-env";
import { getCustomerAccessToken } from "@/services/customer";

/**
 * SMS Notifications storefront client (siro/sms-notifications).
 *
 * Consent is a backend decision: this client only submits the phone
 * number + explicit opt-in the shopper typed/ticked, and renders the
 * status the backend returns. Nothing renders until the backend
 * confirms the plugin is enabled for the scope.
 */

export interface SmsPublicConfig {
  enabled: boolean;
  otp_enabled: boolean;
  default_country_code: string;
}

export interface SmsConsent {
  phone: string;
  locale: string;
  status: string;
  source: string;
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

function authHeaders(): Record<string, string> {
  const token = getCustomerAccessToken();
  return token === "" ? scopeHeaders() : { ...scopeHeaders(), Authorization: `Bearer ${token}` };
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function dataOf(payload: unknown): Record<string, unknown> | null {
  return isRecord(payload) && isRecord(payload.data) ? payload.data : null;
}

function readConsent(value: unknown): SmsConsent | null {
  if (!isRecord(value)) return null;
  const phone = typeof value.phone === "string" ? value.phone : "";
  const status = typeof value.status === "string" ? value.status : "";
  if (phone === "" || status === "") return null;
  return {
    phone,
    locale: typeof value.locale === "string" ? value.locale : "en",
    status,
    source: typeof value.source === "string" ? value.source : "",
  };
}

async function post(path: string, body: Record<string, unknown>): Promise<Record<string, unknown>> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/sms-notifications/${path}`, {
    method: "POST",
    cache: "no-store",
    headers: {
      ...authHeaders(),
      "Idempotency-Key": `sms-${path.replace(/\//g, "-")}-${Date.now()}-${Math.random().toString(36).slice(2)}`,
    },
    body: JSON.stringify(body),
  });
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const message =
      isRecord(payload) && typeof payload.message === "string"
        ? payload.message
        : `SMS request failed: ${response.status}`;
    throw new Error(message);
  }
  const data = dataOf(payload);
  if (data === null) throw new Error("SMS request failed");
  return data;
}

/** Whether to render the opt-in slot for the current scope. */
export async function fetchSmsConfig(): Promise<SmsPublicConfig> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/sms-notifications/public/config`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`SMS config failed: ${response.status}`);
  }
  const data = dataOf(await response.json());
  return {
    enabled: data !== null && data.enabled === true,
    otp_enabled: data !== null && data.otp_enabled === true,
    default_country_code:
      data !== null && typeof data.default_country_code === "string"
        ? data.default_country_code
        : "",
  };
}

/**
 * Record explicit opt-in. The current cart id links guest consent to
 * the order placed from this checkout; signed-in customers are linked
 * server-side from their access token.
 */
export async function optInSms(
  phone: string,
  locale: string,
  source: "checkout" | "account",
): Promise<SmsConsent> {
  const { cartId } = readCartCookies();
  const data = await post("consent", {
    phone,
    locale,
    consent: true,
    source,
    ...(source === "checkout" && cartId ? { cart_id: cartId } : {}),
  });
  const consent = readConsent(data);
  if (consent === null) throw new Error("SMS consent failed");
  return consent;
}

export async function optOutSms(phone: string): Promise<SmsConsent> {
  const data = await post("opt-out", { phone });
  const consent = readConsent(data);
  if (consent === null) throw new Error("SMS opt-out failed");
  return consent;
}

/** Signed-in customer's consent + config (my-account slot). */
export async function fetchMyConsent(): Promise<{
  consent: SmsConsent | null;
  config: SmsPublicConfig;
}> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/sms-notifications/my-consent`, {
    method: "GET",
    cache: "no-store",
    headers: authHeaders(),
  });
  if (!response.ok) {
    throw new Error(`SMS consent status failed: ${response.status}`);
  }
  const data = dataOf(await response.json());
  const config = data !== null && isRecord(data.config) ? data.config : null;
  return {
    consent: data !== null ? readConsent(data.consent) : null,
    config: {
      enabled: config !== null && config.enabled === true,
      otp_enabled: config !== null && config.otp_enabled === true,
      default_country_code:
        config !== null && typeof config.default_country_code === "string"
          ? config.default_country_code
          : "",
    },
  };
}
