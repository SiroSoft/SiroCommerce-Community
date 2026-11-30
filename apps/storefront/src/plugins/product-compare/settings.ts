"use client";

import { useEffect, useSyncExternalStore } from "react";

export type CompareSettings = {
  active: boolean;
  max_items: number;
  highlight_differences: boolean;
  show_on_cards: boolean;
};

export const compareSettingsDefaults: CompareSettings = {
  active: true,
  max_items: 4,
  highlight_differences: true,
  show_on_cards: true,
};

/** Inactive when the endpoint is disabled or unreachable (fail-closed). */
const inactiveSettings: CompareSettings = {
  active: false,
  max_items: 4,
  highlight_differences: true,
  show_on_cards: true,
};

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(locale?: string): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
    "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
    "X-Locale": locale?.trim() || process.env.NEXT_PUBLIC_STOREFRONT_LOCALE || "en",
    "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND",
  };
  const feToken = process.env.NEXT_PUBLIC_FE_TOKEN;
  if (feToken) headers["X-Siro-FE"] = feToken;
  return headers;
}

function readSettings(payload: unknown): CompareSettings {
  if (!isRecord(payload) || payload.success !== true || !isRecord(payload.data)) return inactiveSettings;
  const data = payload.data;
  if (data.active !== true) return inactiveSettings;
  const maxItems = typeof data.max_items === "number" && Number.isInteger(data.max_items) ? data.max_items : 4;
  return {
    active: true,
    max_items: Math.min(Math.max(maxItems, 2), 4),
    highlight_differences: data.highlight_differences !== false,
    show_on_cards: data.show_on_cards !== false,
  };
}

/**
 * One fetch per session, shared by every toggle + the tray: the module-level
 * promise is the cache. `null` until the first fetch resolves — components
 * render nothing until then (fail-closed, the Recently Viewed pattern), so
 * a disabled extension never flashes a toggle.
 */
let cached: CompareSettings | null = null;
let inflight: Promise<CompareSettings> | null = null;
let localeUsed: string | undefined;
const listeners = new Set<() => void>();

function emit(): void {
  listeners.forEach((listener) => listener());
}

export function fetchCompareSettings(locale?: string): Promise<CompareSettings> {
  if (cached !== null) return Promise.resolve(cached);
  if (inflight !== null && localeUsed === locale) return inflight;
  localeUsed = locale;
  inflight = (async () => {
    try {
      const base = apiBase();
      if (base === "") return inactiveSettings;
      const response = await fetch(`${base}/api/ext/siro/product-compare/public`, {
        cache: "no-store",
        headers: scopeHeaders(locale),
      });
      if (!response.ok) return inactiveSettings;
      return readSettings(await response.json());
    } catch {
      return inactiveSettings;
    }
  })().then((settings) => {
    cached = settings;
    inflight = null;
    emit();
    return settings;
  });
  return inflight;
}

/** Test-only reset for the module cache. */
export function resetCompareSettingsCache(): void {
  cached = null;
  inflight = null;
  localeUsed = undefined;
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/**
 * Returns `null` until the public settings resolve. Callers render nothing
 * while null (fail-closed) and nothing at all when `active` is false.
 */
export function useCompareSettings(locale?: string): CompareSettings | null {
  const settings = useSyncExternalStore(subscribe, () => cached, () => null);
  useEffect(() => {
    if (cached === null) void fetchCompareSettings(locale);
  }, [locale]);
  return settings;
}
