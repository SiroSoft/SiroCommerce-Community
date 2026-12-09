import type { CommerceScope } from "@sirocommerce/scope";

/**
 * Single source of truth for the storefront commerce-scope defaults.
 *
 * These match the seeded demo/B2C catalog (backend B2cCatalogSeeder:
 * store "default", channel "web", primary currency USD) and the
 * production frontend image (deploy/Dockerfile.frontend sets
 * NEXT_PUBLIC_STOREFRONT_CHANNEL_ID=web and ..._CURRENCY=USD).
 * A build that forgets the NEXT_PUBLIC_STOREFRONT_* scope variables must
 * still render the seeded catalog instead of silently querying a channel
 * with no products (empty catalog / PDP 404), so every scope read in the
 * storefront goes through here instead of inlining its own fallback.
 */
export const DEFAULT_STORE_ID = "default";
export const DEFAULT_CHANNEL_ID = "web";
export const DEFAULT_LOCALE = "en";
export const DEFAULT_CURRENCY = "USD";

export const SUPPORTED_CURRENCIES = ["USD", "VND", "EUR", "JPY", "CNY"] as const;
export type StorefrontCurrency = (typeof SUPPORTED_CURRENCIES)[number];

const warned = new Set<string>();

function warnOnce(key: string, message: string): void {
  if (warned.has(key)) return;
  warned.add(key);
  console.warn(message);
}

/** Test hook: forget which fallback warnings already fired. */
export function resetScopeEnvWarnings(): void {
  warned.clear();
}

function clean(value: string | undefined): string | undefined {
  const trimmed = value?.trim();
  return trimmed ? trimmed : undefined;
}

// NOTE: NEXT_PUBLIC_* variables are inlined by Next at build time only when
// referenced literally, so each getter names its variables explicitly
// instead of indexing process.env dynamically.
export function storefrontStoreId(): string {
  const configured =
    clean(process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID) ??
    clean(process.env.STOREFRONT_STORE_ID) ??
    clean(process.env.NEXT_PUBLIC_STORE_ID);
  if (configured) return configured;
  warnOnce(
    "store",
    `[storefront] NEXT_PUBLIC_STOREFRONT_STORE_ID is not set; falling back to store "${DEFAULT_STORE_ID}" (seeded default). Set it explicitly if this deployment serves a different store.`,
  );
  return DEFAULT_STORE_ID;
}

export function storefrontChannelId(): string {
  const configured =
    clean(process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID) ??
    clean(process.env.STOREFRONT_CHANNEL_ID) ??
    clean(process.env.NEXT_PUBLIC_CHANNEL_ID);
  if (configured) return configured;
  warnOnce(
    "channel",
    `[storefront] NEXT_PUBLIC_STOREFRONT_CHANNEL_ID is not set; falling back to channel "${DEFAULT_CHANNEL_ID}" (seeded default). Set it explicitly if this deployment serves a different channel.`,
  );
  return DEFAULT_CHANNEL_ID;
}

export function storefrontLocaleId(): string {
  return (
    clean(process.env.NEXT_PUBLIC_STOREFRONT_LOCALE) ??
    clean(process.env.STOREFRONT_LOCALE) ??
    DEFAULT_LOCALE
  );
}

export function storefrontCurrencyId(): string {
  const configured = (
    clean(process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY) ??
    clean(process.env.STOREFRONT_CURRENCY) ??
    DEFAULT_CURRENCY
  ).toUpperCase();
  return (SUPPORTED_CURRENCIES as readonly string[]).includes(configured)
    ? configured
    : DEFAULT_CURRENCY;
}

const LOCALE_COUNTRIES: Record<string, string> = {
  vi: "VN",
  de: "DE",
  ja: "JP",
  zh: "CN",
};

const CURRENCY_COUNTRIES: Record<string, string> = {
  VND: "VN",
  USD: "US",
  EUR: "DE",
  JPY: "JP",
  CNY: "CN",
};

/**
 * Default destination country for shipping pickers: the store's
 * configured country (NEXT_PUBLIC_STOREFRONT_COUNTRY) wins, then the
 * shopper's locale, then the store currency — never a hard-coded
 * country that ignores how the store is configured.
 */
export function storefrontCountryId(
  locale: string = storefrontLocaleId(),
  currency: string = storefrontCurrencyId(),
): string {
  const configured = (
    clean(process.env.NEXT_PUBLIC_STOREFRONT_COUNTRY) ??
    clean(process.env.STOREFRONT_COUNTRY) ??
    ""
  ).toUpperCase();
  if (/^[A-Z]{2}$/.test(configured)) return configured;
  const baseLocale = locale.trim().toLowerCase().replace("_", "-").split("-")[0] ?? "";
  return LOCALE_COUNTRIES[baseLocale] ?? CURRENCY_COUNTRIES[currency.toUpperCase()] ?? "US";
}

/** Full commerce scope from build/runtime env, with seeded defaults. */
export function envCommerceScope(): CommerceScope {
  return {
    store_id: storefrontStoreId(),
    channel_id: storefrontChannelId(),
    locale: storefrontLocaleId(),
    currency: storefrontCurrencyId(),
  };
}
