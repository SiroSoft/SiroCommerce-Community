import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  envCommerceScope,
  resetScopeEnvWarnings,
  storefrontChannelId,
  storefrontCurrencyId,
  storefrontLocaleId,
  storefrontStoreId,
} from "@/lib/scope-env";

const SCOPE_KEYS = [
  "NEXT_PUBLIC_STOREFRONT_STORE_ID",
  "STOREFRONT_STORE_ID",
  "NEXT_PUBLIC_STORE_ID",
  "NEXT_PUBLIC_STOREFRONT_CHANNEL_ID",
  "STOREFRONT_CHANNEL_ID",
  "NEXT_PUBLIC_CHANNEL_ID",
  "NEXT_PUBLIC_STOREFRONT_LOCALE",
  "STOREFRONT_LOCALE",
  "NEXT_PUBLIC_STOREFRONT_CURRENCY",
  "STOREFRONT_CURRENCY",
] as const;

describe("storefront scope env defaults", () => {
  beforeEach(() => {
    for (const key of SCOPE_KEYS) vi.stubEnv(key, "");
    resetScopeEnvWarnings();
  });

  afterEach(() => {
    vi.unstubAllEnvs();
    vi.restoreAllMocks();
  });

  it("falls back to the seeded scope and warns when scope env is missing", () => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);

    expect(envCommerceScope()).toEqual({
      store_id: "default",
      channel_id: "web",
      locale: "en",
      currency: "USD",
    });
    expect(warn).toHaveBeenCalledWith(expect.stringContaining("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID is not set"));
    expect(warn).toHaveBeenCalledWith(expect.stringContaining('falling back to channel "web"'));
  });

  it("warns only once per missing variable", () => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);

    storefrontChannelId();
    storefrontChannelId();
    storefrontStoreId();
    storefrontStoreId();

    expect(warn).toHaveBeenCalledTimes(2);
  });

  it("uses configured env values without warning", () => {
    const warn = vi.spyOn(console, "warn").mockImplementation(() => undefined);
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_STORE_ID", "production-store");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "production-web");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_LOCALE", "vi-VN");
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "usd");

    expect(envCommerceScope()).toEqual({
      store_id: "production-store",
      channel_id: "production-web",
      locale: "vi-VN",
      currency: "USD",
    });
    expect(warn).not.toHaveBeenCalled();
  });

  it("treats blank env values as missing instead of sending an empty channel", () => {
    vi.spyOn(console, "warn").mockImplementation(() => undefined);
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CHANNEL_ID", "   ");

    expect(storefrontChannelId()).toBe("web");
  });

  it("honours the server-only and legacy alias variables", () => {
    vi.stubEnv("STOREFRONT_STORE_ID", "server-store");
    vi.stubEnv("NEXT_PUBLIC_CHANNEL_ID", "legacy-web");

    expect(storefrontStoreId()).toBe("server-store");
    expect(storefrontChannelId()).toBe("legacy-web");
  });

  it("rejects an unsupported currency instead of querying an unseeded scope", () => {
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_CURRENCY", "BTC");

    expect(storefrontCurrencyId()).toBe("USD");
    expect(storefrontLocaleId()).toBe("en");
  });
});
