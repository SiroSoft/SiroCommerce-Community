"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

import { useEffect, useState } from "react";
import { useCopy } from "@/lib/i18n-client";
import type { SlotProps } from "@/slots";
import {
  ANALYTICS_PIXELS_ID,
  ANALYTICS_PIXEL_EVENT,
  PIXEL_PLATFORMS,
  loadAnalyticsPixels,
  loadedPixelPlatforms,
  parseAnalyticsPixelsPayload,
  setAnalyticsPixelsConfig,
  trackPixelEvent,
  type AnalyticsPixelsConfig,
  type PixelEventName,
  type PixelEventPayload,
} from "./pixels";

export { ANALYTICS_PIXELS_ID } from "./pixels";
export {
  trackAddToCart,
  trackBeginCheckout,
  trackPixelEvent,
  trackPurchase,
  trackViewItem,
} from "./pixels";
export type { AnalyticsPixelsConfig, PixelEventName, PixelEventPayload, PixelItem, PixelPlatform } from "./pixels";

const EVENT_NAMES: readonly string[] = ["view_item", "add_to_cart", "begin_checkout", "purchase"];

function apiBase(): string {
  const base = process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "";
  return base.replace(/\/+$/, "");
}

function configuredPlatformCount(config: AnalyticsPixelsConfig): number {
  return [config.ga4MeasurementId, config.metaPixelId, config.tiktokPixelId, config.pinterestTagId]
    .filter((id) => id !== null).length;
}

/**
 * Invisible consent-gated pixel loader (footer slot, renders on every page).
 *
 * Fetches the public config, then injects each platform script only when
 * the matching consent choice is granted (GA4 = analytics, Meta/TikTok/
 * Pinterest = marketing; see pixels.ts). ConsentProvider writes the choice
 * to localStorage without dispatching an event, so while some configured
 * platform is still waiting on consent this polls the gate once a second
 * and also listens for cross-tab `storage` changes; polling stops as soon
 * as every configured platform has loaded. Rendering never blocks on the
 * fetch or on third-party scripts.
 *
 * Other code fires commerce events either by importing the track* helpers
 * or by dispatching `new CustomEvent("siro:analytics-pixel-event",
 * { detail: { name: "purchase", currency, value, items, transactionId } })`.
 */
export function AnalyticsPixels({ scope, locale }: SlotProps) {
  const copy = useCopy().analyticsPixels;
  const [config, setConfig] = useState<AnalyticsPixelsConfig | null>(null);

  useEffect(() => {
    const controller = new AbortController();
    const storeId = (scope ?? "").trim() || storefrontStoreId();
    const channelId = storefrontChannelId();
    const requestLocale = (locale ?? "").trim() || storefrontLocaleId();

    fetch(`${apiBase()}/api/ext/siro/analytics-pixels/public`, {
      headers: {
        Accept: "application/json",
        "X-Store-Id": storeId,
        "X-Channel-Id": channelId,
        "X-Locale": requestLocale,
        "X-Currency": storefrontCurrencyId(),
      },
      cache: "no-store",
      signal: controller.signal,
    })
      .then((response) => (response.ok ? response.json() : null))
      .then((json: unknown) => {
        if (controller.signal.aborted) return;
        const parsed = parseAnalyticsPixelsPayload(json);
        setAnalyticsPixelsConfig(parsed);
        setConfig(parsed);
      })
      .catch(() => {
        if (!controller.signal.aborted) {
          setAnalyticsPixelsConfig(null);
          setConfig(null);
        }
      });

    return () => controller.abort();
  }, [scope, locale]);

  useEffect(() => {
    if (!config || !config.enabled) return;
    loadAnalyticsPixels(config);
    if (loadedPixelPlatforms().length >= configuredPlatformCount(config)) return;

    const retry = () => {
      loadAnalyticsPixels(config);
      if (loadedPixelPlatforms().length >= configuredPlatformCount(config)) {
        window.clearInterval(timer);
      }
    };
    const timer = window.setInterval(retry, 1000);
    window.addEventListener("storage", retry);
    return () => {
      window.clearInterval(timer);
      window.removeEventListener("storage", retry);
    };
  }, [config]);

  useEffect(() => {
    const handler = (event: Event) => {
      const detail = (event as CustomEvent<unknown>).detail;
      if (!detail || typeof detail !== "object") return;
      const { name, ...payload } = detail as { name?: unknown } & PixelEventPayload;
      if (typeof name !== "string" || !EVENT_NAMES.includes(name)) return;
      trackPixelEvent(name as PixelEventName, payload);
    };
    window.addEventListener(ANALYTICS_PIXEL_EVENT, handler);
    return () => window.removeEventListener(ANALYTICS_PIXEL_EVENT, handler);
  }, []);

  if (!config || !config.enabled || configuredPlatformCount(config) === 0) return null;

  return (
    <span
      hidden
      data-testid="analytics-pixels"
      data-widget-id={ANALYTICS_PIXELS_ID}
      data-platforms={PIXEL_PLATFORMS.filter((platform) => loadedPixelPlatforms().includes(platform)).join(",")}
      aria-label={copy.label}
    />
  );
}
