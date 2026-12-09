import { DEFAULT_CURRENCY, storefrontChannelId, storefrontCurrencyId, storefrontStoreId } from "@/lib/scope-env";
import { cookies } from "next/headers";
import type { CommerceScope } from "@sirocommerce/scope";
import { normalizeLocale, storefrontLocale, type StorefrontLocale } from "@/lib/locale";
import { LOCALE_COOKIE, CURRENCY_COOKIE, SUPPORTED_CURRENCIES, type StorefrontCurrency } from "@/lib/scope-cookie";

function normalizeCurrency(value: unknown): StorefrontCurrency | undefined {
  if (typeof value !== "string") return undefined;
  const code = value.trim().toUpperCase();
  return (SUPPORTED_CURRENCIES as readonly string[]).includes(code) ? code as StorefrontCurrency : undefined;
}

/** Server-only: resolve the request locale from cookie, falling back to build default. */
export async function requestLocale(): Promise<StorefrontLocale> {
  try {
    const store = await cookies();
    return normalizeLocale(store.get(LOCALE_COOKIE)?.value) ?? storefrontLocale();
  } catch {
    return storefrontLocale();
  }
}

/** Server-only: resolve the request currency from cookie, falling back to build default. */
export async function requestCurrency(): Promise<StorefrontCurrency> {
  try {
    const store = await cookies();
    const fromCookie = normalizeCurrency(store.get(CURRENCY_COOKIE)?.value);
    if (fromCookie) return fromCookie;
  } catch { /* fall through to env default */ }
  return normalizeCurrency(storefrontCurrencyId()) ?? DEFAULT_CURRENCY;
}

/**
 * Server-only: full commerce scope for catalog reads.
 * The catalog locale follows the merchant data language (English catalogs
 * exist per currency); the UI locale is independent and only drives copy.
 */
export async function requestScope(): Promise<CommerceScope> {
  const currency = await requestCurrency();
  return {
    store_id: storefrontStoreId(),
    channel_id: storefrontChannelId(),
    locale: "en",
    currency,
  };
}

/**
 * Server-only: scope for the storefront config read. Unlike the catalog
 * scope (merchant data language), config copy — homepage sections,
 * navigation — must follow the shopper's UI locale/currency cookies, or
 * a Vietnamese shopper gets the English default sections.
 */
export async function configScope(): Promise<CommerceScope> {
  const [locale, currency] = await Promise.all([requestLocale(), requestCurrency()]);
  return {
    store_id: storefrontStoreId(),
    channel_id: storefrontChannelId(),
    locale,
    currency,
  };
}
