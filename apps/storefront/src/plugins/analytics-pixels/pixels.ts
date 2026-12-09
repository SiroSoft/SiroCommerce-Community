import { analyticsConsent } from "@/services/storefront-events";
import { marketingConsent } from "@/lib/marketing-consent";

/**
 * Analytics Pixels (siro/analytics-pixels) storefront runtime.
 *
 * Consent model: reuses the storefront consent gates written by
 * ConsentProvider (`sirocommerce:analytics-consent` /
 * `sirocommerce:marketing-consent` in localStorage, via
 * `applyConsentChoices`). GA4 is an analytics tag, so it follows the
 * analytics choice; Meta, TikTok and Pinterest are advertising pixels, so
 * they follow the marketing choice. When the merchant turns
 * `consent_required` off, every configured channel loads immediately.
 *
 * Scripts are injected async and only after the matching consent is
 * granted, so nothing here blocks rendering and no third-party request
 * fires before opt-in. Everything is SSR-safe: on the server every entry
 * point is a no-op.
 */

export const ANALYTICS_PIXELS_ID = "siro/analytics-pixels";

/** Window event other code can dispatch to fire a pixel event without importing this plugin. */
export const ANALYTICS_PIXEL_EVENT = "siro:analytics-pixel-event";

export type PixelPlatform = "ga4" | "meta" | "tiktok" | "pinterest";

export type PixelEventName =
  | "view_item"
  | "add_to_cart"
  | "begin_checkout"
  | "purchase";

export interface AnalyticsPixelsConfig {
  enabled: boolean;
  consentRequired: boolean;
  ga4MeasurementId: string | null;
  metaPixelId: string | null;
  tiktokPixelId: string | null;
  pinterestTagId: string | null;
}

export interface PixelItem {
  id: string;
  name?: string;
  price?: number;
  quantity?: number;
  category?: string;
}

export interface PixelEventPayload {
  currency?: string;
  value?: number;
  items?: PixelItem[];
  /** Order id, sent with purchase (GA4 transaction_id). */
  transactionId?: string;
}

type UnknownRecord = Record<string, unknown>;

interface PixelWindow {
  dataLayer?: unknown[];
  gtag?: (...args: unknown[]) => void;
  fbq?: ((...args: unknown[]) => void) & { queue?: unknown[]; loaded?: boolean; version?: string; push?: unknown; callMethod?: unknown };
  _fbq?: unknown;
  ttq?: TikTokQueue;
  pintrk?: ((...args: unknown[]) => void) & { queue?: unknown[]; version?: string };
}

interface TikTokQueue extends Array<unknown> {
  load?: (id: string) => void;
  page?: () => void;
  track?: (event: string, params?: UnknownRecord) => void;
  methods?: string[];
  setAndDefer?: (target: TikTokQueue, method: string) => void;
  instance?: (id: string) => TikTokQueue;
  _i?: Record<string, unknown>;
  _t?: Record<string, number>;
  _o?: Record<string, unknown>;
}

function pixelWindow(): (Window & PixelWindow) | null {
  if (typeof window === "undefined") return null;
  return window as Window & PixelWindow;
}

function isRecord(value: unknown): value is UnknownRecord {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readId(value: unknown): string | null {
  if (typeof value !== "string") return null;
  const trimmed = value.trim();
  return trimmed !== "" ? trimmed : null;
}

/** Parses the backend `GET public` payload; returns null for anything unusable. */
export function parseAnalyticsPixelsPayload(raw: unknown): AnalyticsPixelsConfig | null {
  if (!isRecord(raw)) return null;
  const payload = isRecord(raw.data) ? raw.data : raw;
  return {
    enabled: payload.enabled === true,
    consentRequired: payload.consent_required !== false,
    ga4MeasurementId: readId(payload.ga4_measurement_id),
    metaPixelId: readId(payload.meta_pixel_id),
    tiktokPixelId: readId(payload.tiktok_pixel_id),
    pinterestTagId: readId(payload.pinterest_tag_id),
  };
}

const PLATFORM_ID: Record<PixelPlatform, (config: AnalyticsPixelsConfig) => string | null> = {
  ga4: (config) => config.ga4MeasurementId,
  meta: (config) => config.metaPixelId,
  tiktok: (config) => config.tiktokPixelId,
  pinterest: (config) => config.pinterestTagId,
};

export const PIXEL_PLATFORMS: readonly PixelPlatform[] = ["ga4", "meta", "tiktok", "pinterest"];

/** Whether the shopper's stored consent allows this platform right now. */
export function platformConsentGranted(platform: PixelPlatform, config: AnalyticsPixelsConfig): boolean {
  if (!config.consentRequired) return true;
  return platform === "ga4" ? analyticsConsent() : marketingConsent();
}

/** Platforms that may load/fire for this config under current consent. */
export function activePlatforms(config: AnalyticsPixelsConfig | null): PixelPlatform[] {
  if (!config || !config.enabled) return [];
  return PIXEL_PLATFORMS.filter(
    (platform) => PLATFORM_ID[platform](config) !== null && platformConsentGranted(platform, config),
  );
}

let currentConfig: AnalyticsPixelsConfig | null = null;
const loadedPlatforms = new Set<PixelPlatform>();

/** Stores the latest public config; event helpers read it at fire time. */
export function setAnalyticsPixelsConfig(config: AnalyticsPixelsConfig | null): void {
  currentConfig = config;
}

export function analyticsPixelsConfig(): AnalyticsPixelsConfig | null {
  return currentConfig;
}

/** Test hook: forget config and which platforms were injected. */
export function resetAnalyticsPixels(): void {
  currentConfig = null;
  loadedPlatforms.clear();
}

export function loadedPixelPlatforms(): PixelPlatform[] {
  return [...loadedPlatforms];
}

function injectScript(src: string, marker: string): void {
  const existing = document.querySelector(`script[data-siro-pixel="${marker}"]`);
  if (existing) return;
  const script = document.createElement("script");
  script.async = true;
  script.src = src;
  script.dataset.siroPixel = marker;
  document.head.appendChild(script);
}

function loadGa4(win: Window & PixelWindow, id: string): void {
  win.dataLayer = win.dataLayer ?? [];
  if (typeof win.gtag !== "function") {
    const dataLayer = win.dataLayer;
    win.gtag = (...args: unknown[]) => {
      dataLayer.push(args);
    };
  }
  injectScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(id)}`, "ga4");
  win.gtag("js", new Date());
  win.gtag("config", id);
}

function loadMeta(win: Window & PixelWindow, id: string): void {
  if (typeof win.fbq !== "function") {
    const queue: unknown[] = [];
    const fbq = ((...args: unknown[]) => {
      queue.push(args);
    }) as NonNullable<PixelWindow["fbq"]>;
    fbq.queue = queue;
    fbq.loaded = true;
    fbq.version = "2.0";
    win.fbq = fbq;
    win._fbq = fbq;
  }
  injectScript("https://connect.facebook.net/en_US/fbevents.js", "meta");
  win.fbq("init", id);
  win.fbq("track", "PageView");
}

const TIKTOK_METHODS = [
  "page", "track", "identify", "instances", "debug", "on", "off", "once",
  "ready", "alias", "group", "enableCookie", "disableCookie", "holdConsent",
  "revokeConsent", "grantConsent",
];

function loadTikTok(win: Window & PixelWindow, id: string): void {
  if (!win.ttq) {
    const ttq: TikTokQueue = [];
    ttq.methods = TIKTOK_METHODS;
    ttq.setAndDefer = (target, method) => {
      (target as unknown as Record<string, unknown>)[method] = (...args: unknown[]) => {
        target.push([method, ...args]);
      };
    };
    for (const method of TIKTOK_METHODS) ttq.setAndDefer(ttq, method);
    ttq.instance = () => ttq;
    ttq._i = {};
    ttq._t = {};
    ttq._o = {};
    ttq.load = (pixelId: string) => {
      ttq._i = { ...(ttq._i ?? {}), [pixelId]: [] };
      ttq._t = { ...(ttq._t ?? {}), [pixelId]: Date.now() };
      ttq._o = { ...(ttq._o ?? {}), [pixelId]: {} };
      injectScript(
        `https://analytics.tiktok.com/i18n/pixel/events.js?sdkid=${encodeURIComponent(pixelId)}&lib=ttq`,
        "tiktok",
      );
    };
    win.ttq = ttq;
  }
  win.ttq.load?.(id);
  win.ttq.page?.();
}

function loadPinterest(win: Window & PixelWindow, id: string): void {
  if (typeof win.pintrk !== "function") {
    const queue: unknown[] = [];
    const pintrk = ((...args: unknown[]) => {
      queue.push(args);
    }) as NonNullable<PixelWindow["pintrk"]>;
    pintrk.queue = queue;
    pintrk.version = "3.0";
    win.pintrk = pintrk;
  }
  injectScript("https://s.pinimg.com/ct/core.js", "pinterest");
  win.pintrk("load", id);
  win.pintrk("page");
}

const LOADERS: Record<PixelPlatform, (win: Window & PixelWindow, id: string) => void> = {
  ga4: loadGa4,
  meta: loadMeta,
  tiktok: loadTikTok,
  pinterest: loadPinterest,
};

/**
 * Injects every configured platform whose consent is granted and that has
 * not loaded yet. Returns the platforms injected by this call. Safe to call
 * repeatedly (e.g. after the shopper grants consent): already-loaded
 * platforms are never injected twice.
 */
export function loadAnalyticsPixels(config: AnalyticsPixelsConfig | null = currentConfig): PixelPlatform[] {
  const win = pixelWindow();
  if (!win || typeof document === "undefined") return [];
  const injected: PixelPlatform[] = [];
  for (const platform of activePlatforms(config)) {
    if (loadedPlatforms.has(platform)) continue;
    const id = config ? PLATFORM_ID[platform](config) : null;
    if (!id) continue;
    try {
      LOADERS[platform](win, id);
      loadedPlatforms.add(platform);
      injected.push(platform);
    } catch {
      // A blocked or failing third-party script must never break the storefront.
    }
  }
  return injected;
}

const META_EVENTS: Record<PixelEventName, string> = {
  view_item: "ViewContent",
  add_to_cart: "AddToCart",
  begin_checkout: "InitiateCheckout",
  purchase: "Purchase",
};

const TIKTOK_EVENTS: Record<PixelEventName, string> = {
  view_item: "ViewContent",
  add_to_cart: "AddToCart",
  begin_checkout: "InitiateCheckout",
  purchase: "CompletePayment",
};

const PINTEREST_EVENTS: Record<PixelEventName, string> = {
  view_item: "pagevisit",
  add_to_cart: "addtocart",
  // Pinterest has no standard begin-checkout event; this is a custom event.
  begin_checkout: "begin_checkout",
  purchase: "checkout",
};

function itemsOf(payload: PixelEventPayload): PixelItem[] {
  return (payload.items ?? []).filter((item) => item && typeof item.id === "string" && item.id !== "");
}

function valueOf(payload: PixelEventPayload, items: PixelItem[]): number | undefined {
  if (typeof payload.value === "number" && Number.isFinite(payload.value)) return payload.value;
  const computed = items.reduce(
    (sum, item) => sum + (item.price ?? 0) * (item.quantity ?? 1),
    0,
  );
  return computed > 0 ? computed : undefined;
}

function fireGa4(win: Window & PixelWindow, name: PixelEventName, payload: PixelEventPayload, items: PixelItem[]): boolean {
  if (typeof win.gtag !== "function") return false;
  const params: UnknownRecord = {
    items: items.map((item) => ({
      item_id: item.id,
      ...(item.name ? { item_name: item.name } : {}),
      ...(item.category ? { item_category: item.category } : {}),
      ...(item.price !== undefined ? { price: item.price } : {}),
      quantity: item.quantity ?? 1,
    })),
  };
  const value = valueOf(payload, items);
  if (value !== undefined) params.value = value;
  if (payload.currency) params.currency = payload.currency;
  if (name === "purchase" && payload.transactionId) params.transaction_id = payload.transactionId;
  win.gtag("event", name, params);
  return true;
}

function fireMeta(win: Window & PixelWindow, name: PixelEventName, payload: PixelEventPayload, items: PixelItem[]): boolean {
  if (typeof win.fbq !== "function") return false;
  const params: UnknownRecord = {
    content_type: "product",
    content_ids: items.map((item) => item.id),
    contents: items.map((item) => ({
      id: item.id,
      quantity: item.quantity ?? 1,
      ...(item.price !== undefined ? { item_price: item.price } : {}),
    })),
    num_items: items.reduce((sum, item) => sum + (item.quantity ?? 1), 0),
  };
  const value = valueOf(payload, items);
  if (value !== undefined) params.value = value;
  if (payload.currency) params.currency = payload.currency;
  win.fbq("track", META_EVENTS[name], params);
  return true;
}

function fireTikTok(win: Window & PixelWindow, name: PixelEventName, payload: PixelEventPayload, items: PixelItem[]): boolean {
  if (!win.ttq || typeof win.ttq.track !== "function") return false;
  const params: UnknownRecord = {
    content_type: "product",
    contents: items.map((item) => ({
      content_id: item.id,
      ...(item.name ? { content_name: item.name } : {}),
      ...(item.price !== undefined ? { price: item.price } : {}),
      quantity: item.quantity ?? 1,
    })),
  };
  const first = items[0];
  if (first) params.content_id = first.id;
  const value = valueOf(payload, items);
  if (value !== undefined) params.value = value;
  if (payload.currency) params.currency = payload.currency;
  win.ttq.track(TIKTOK_EVENTS[name], params);
  return true;
}

function firePinterest(win: Window & PixelWindow, name: PixelEventName, payload: PixelEventPayload, items: PixelItem[]): boolean {
  if (typeof win.pintrk !== "function") return false;
  const params: UnknownRecord = {
    line_items: items.map((item) => ({
      product_id: item.id,
      ...(item.name ? { product_name: item.name } : {}),
      ...(item.category ? { product_category: item.category } : {}),
      ...(item.price !== undefined ? { product_price: item.price } : {}),
      product_quantity: item.quantity ?? 1,
    })),
    order_quantity: items.reduce((sum, item) => sum + (item.quantity ?? 1), 0),
  };
  const value = valueOf(payload, items);
  if (value !== undefined) params.value = value;
  if (payload.currency) params.currency = payload.currency;
  win.pintrk("track", PINTEREST_EVENTS[name], params);
  return true;
}

const FIRERS: Record<
  PixelPlatform,
  (win: Window & PixelWindow, name: PixelEventName, payload: PixelEventPayload, items: PixelItem[]) => boolean
> = {
  ga4: fireGa4,
  meta: fireMeta,
  tiktok: fireTikTok,
  pinterest: firePinterest,
};

/**
 * Fires one commerce event on every loaded platform that is still allowed
 * by consent. No-ops (returns []) when the plugin is disabled, a channel
 * has no id, its script never loaded, or consent was not granted / was
 * revoked. Returns the platforms the event was sent to.
 */
export function trackPixelEvent(
  name: PixelEventName,
  payload: PixelEventPayload = {},
  config: AnalyticsPixelsConfig | null = currentConfig,
): PixelPlatform[] {
  const win = pixelWindow();
  if (!win) return [];
  const items = itemsOf(payload);
  const fired: PixelPlatform[] = [];
  for (const platform of activePlatforms(config)) {
    if (!loadedPlatforms.has(platform)) continue;
    try {
      if (FIRERS[platform](win, name, payload, items)) fired.push(platform);
    } catch {
      // Pixel failures must never break catalog or checkout UX.
    }
  }
  return fired;
}

export function trackViewItem(payload: PixelEventPayload = {}): PixelPlatform[] {
  return trackPixelEvent("view_item", payload);
}

export function trackAddToCart(payload: PixelEventPayload = {}): PixelPlatform[] {
  return trackPixelEvent("add_to_cart", payload);
}

export function trackBeginCheckout(payload: PixelEventPayload = {}): PixelPlatform[] {
  return trackPixelEvent("begin_checkout", payload);
}

export function trackPurchase(payload: PixelEventPayload = {}): PixelPlatform[] {
  return trackPixelEvent("purchase", payload);
}
