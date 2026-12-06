"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

import { CART_COOKIE, CART_TOKEN_COOKIE, readCartCookies } from "@/lib/cart-session";

export const GIFT_CARDS_SLOT_ID = "siro/gift-cards";
export const GIFT_CARDS_PRO_SLOT_ID = "siro/gift-cards-pro";

export interface GiftCardDenomination {
  variant_id: string;
  sku: string;
  price_minor: number;
  purchasable: boolean;
}

export interface GiftCardProductStatus {
  product_id: string;
  is_gift_card: boolean;
  reason: string;
  min_amount_minor: number;
  max_amount_minor: number;
  denominations: GiftCardDenomination[];
}

export interface GiftCardIntentResult {
  cart_id: string;
  access_token: string;
  variant_id: string;
  recipient_email: string;
  deliver_at: string | null;
}

export interface GiftCardCartLine {
  cart_line_id: string;
  variant_id: string;
  name: string;
  qty: number;
  unit_price_minor: number;
  recipient_name: string | null;
  recipient_email: string;
  message: string | null;
  deliver_at: string | null;
}

export interface GiftCardCart {
  cart_id: string;
  has_gift_cards: boolean;
  lines: GiftCardCartLine[];
}

export interface GiftCardMyCard {
  id: string;
  order_id: string;
  order_number: string;
  amount_minor: number;
  currency: string;
  code_masked: string;
  status: string;
  expires_at: string | null;
  issued_at: string | null;
  deliver_at: string | null;
  delivery_status: string | null;
  delivery_sent_at: string | null;
  last_error: string | null;
  recipient_name: string | null;
  recipient_email: string;
  message: string | null;
  recipient_email_masked: string;
}

export interface GiftCardOrderStatus {
  order_id: string;
  order_number: string;
  cards: GiftCardMyCard[];
}

export interface GiftCardBalance {
  code_masked: string;
  amount_minor: number | null;
  balance_minor: number | null;
  currency: string;
  state: string;
  expires_at: string | null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(record: Record<string, unknown>, key: string, fallback = ""): string {
  const value = record[key];
  return typeof value === "string" ? value : fallback;
}

function readNullableString(record: Record<string, unknown>, key: string): string | null {
  const value = record[key];
  return typeof value === "string" ? value : null;
}

function readNumber(record: Record<string, unknown>, key: string, fallback = 0): number {
  const value = record[key];
  return typeof value === "number" && Number.isFinite(value) ? value : fallback;
}

function readNullableNumber(record: Record<string, unknown>, key: string): number | null {
  const value = record[key];
  return typeof value === "number" && Number.isFinite(value) ? value : null;
}

function readData(payload: unknown): Record<string, unknown> | null {
  if (!isRecord(payload) || payload.success !== true || !isRecord(payload.data)) return null;
  return payload.data;
}

export function readProductStatus(payload: unknown): GiftCardProductStatus | null {
  const data = readData(payload);
  if (data === null) return null;
  const raw = Array.isArray(data.denominations) ? data.denominations : [];
  const denominations: GiftCardDenomination[] = [];
  for (const entry of raw) {
    if (!isRecord(entry)) continue;
    denominations.push({
      variant_id: readString(entry, "variant_id"),
      sku: readString(entry, "sku"),
      price_minor: readNumber(entry, "price_minor"),
      purchasable: entry.purchasable === true,
    });
  }
  return {
    product_id: readString(data, "product_id"),
    is_gift_card: data.is_gift_card === true,
    reason: readString(data, "reason"),
    min_amount_minor: readNumber(data, "min_amount_minor"),
    max_amount_minor: readNumber(data, "max_amount_minor"),
    denominations,
  };
}

export function readIntentResult(payload: unknown): GiftCardIntentResult | null {
  const data = readData(payload);
  if (data === null) return null;
  const cartId = readString(data, "cart_id");
  if (cartId === "") return null;
  return {
    cart_id: cartId,
    access_token: readString(data, "access_token"),
    variant_id: readString(data, "variant_id"),
    recipient_email: readString(data, "recipient_email"),
    deliver_at: readNullableString(data, "deliver_at"),
  };
}

export function readCartGiftCards(payload: unknown): GiftCardCart | null {
  const data = readData(payload);
  if (data === null) return null;
  const raw = Array.isArray(data.lines) ? data.lines : [];
  const lines: GiftCardCartLine[] = [];
  for (const entry of raw) {
    if (!isRecord(entry)) continue;
    lines.push({
      cart_line_id: readString(entry, "cart_line_id"),
      variant_id: readString(entry, "variant_id"),
      name: readString(entry, "name"),
      qty: readNumber(entry, "qty", 1),
      unit_price_minor: readNumber(entry, "unit_price_minor"),
      recipient_name: readNullableString(entry, "recipient_name"),
      recipient_email: readString(entry, "recipient_email"),
      message: readNullableString(entry, "message"),
      deliver_at: readNullableString(entry, "deliver_at"),
    });
  }
  return {
    cart_id: readString(data, "cart_id"),
    has_gift_cards: data.has_gift_cards === true,
    lines,
  };
}

export function readMyCard(entry: unknown): GiftCardMyCard | null {
  if (!isRecord(entry)) return null;
  return {
    id: readString(entry, "id"),
    order_id: readString(entry, "order_id"),
    order_number: readString(entry, "order_number"),
    amount_minor: readNumber(entry, "amount_minor"),
    currency: readString(entry, "currency", "VND"),
    code_masked: readString(entry, "code_masked"),
    status: readString(entry, "status"),
    expires_at: readNullableString(entry, "expires_at"),
    issued_at: readNullableString(entry, "issued_at"),
    deliver_at: readNullableString(entry, "deliver_at"),
    delivery_status: readNullableString(entry, "delivery_status"),
    delivery_sent_at: readNullableString(entry, "delivery_sent_at"),
    last_error: readNullableString(entry, "last_error"),
    recipient_name: readNullableString(entry, "recipient_name"),
    recipient_email: readString(entry, "recipient_email"),
    message: readNullableString(entry, "message"),
    recipient_email_masked: readString(entry, "recipient_email_masked"),
  };
}

export function readMyGiftCards(payload: unknown): GiftCardMyCard[] {
  const data = readData(payload);
  if (data === null) return [];
  const raw = Array.isArray(data.cards) ? data.cards : [];
  const cards: GiftCardMyCard[] = [];
  for (const entry of raw) {
    const card = readMyCard(entry);
    if (card !== null) cards.push(card);
  }
  return cards;
}

export function readOrderGiftCards(payload: unknown): GiftCardOrderStatus | null {
  const data = readData(payload);
  if (data === null) return null;
  return {
    order_id: readString(data, "order_id"),
    order_number: readString(data, "order_number"),
    cards: readMyGiftCards(payload),
  };
}

export function readBalance(payload: unknown): GiftCardBalance | null {
  const data = readData(payload);
  if (data === null) return null;
  return {
    code_masked: readString(data, "code_masked"),
    amount_minor: readNullableNumber(data, "amount_minor"),
    balance_minor: readNullableNumber(data, "balance_minor"),
    currency: readString(data, "currency", "VND"),
    state: readString(data, "state"),
    expires_at: readNullableString(data, "expires_at"),
  };
}

export function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

export function scopeHeaders(locale?: string): Record<string, string> {
  const headers: Record<string, string> = {
    Accept: "application/json",
    "X-Store-Id": storefrontStoreId(),
    "X-Channel-Id": storefrontChannelId(),
    "X-Locale": locale?.trim() || storefrontLocaleId(),
    "X-Currency": storefrontCurrencyId(),
  };
  const feToken = process.env.NEXT_PUBLIC_FE_TOKEN;
  if (feToken) headers["X-Siro-FE"] = feToken;
  return headers;
}

/** One idempotency key per submission (the extension POSTs require the header). */
export function newIdempotencyKey(): string {
  const cryptoObject = (globalThis as { crypto?: { randomUUID?: () => string } }).crypto;
  if (typeof cryptoObject?.randomUUID === "function") return cryptoObject.randomUUID();
  return `gift-cards-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export function extensionBase(): string {
  return `${apiBase()}/api/ext/siro/gift-cards`;
}

export function proExtensionBase(): string {
  return `${apiBase()}/api/ext/siro/gift-cards-pro`;
}

/**
 * Persist the cart session the intent POST returns, so the cart page and
 * the cart slot read the same cart on the next navigation. Mirrors the
 * server-side cookie names (`@/lib/cart-session`).
 */
export function setCartCookies(cartId: string, accessToken: string): void {
  if (typeof document === "undefined") return;
  const maxAge = 60 * 60 * 24 * 30;
  document.cookie = `${CART_COOKIE}=${encodeURIComponent(cartId)}; path=/; max-age=${maxAge}; SameSite=Lax`;
  if (accessToken !== "") {
    document.cookie = `${CART_TOKEN_COOKIE}=${encodeURIComponent(accessToken)}; path=/; max-age=${maxAge}; SameSite=Lax`;
  }
}

export function readCurrentCart(): { cartId?: string; cartToken?: string } {
  return readCartCookies();
}

/**
 * Core cart add (client-side, CartDrawer pattern): POST
 * `/api/carts/{id}/lines` with the cart token. The gift-card PDP block
 * calls this after the intent POST — the intent owns the recipient, the
 * core cart owns the line. Never computes a price here.
 */
export async function addCartLine(
  cartId: string,
  cartToken: string,
  variantId: string,
  qty: number,
): Promise<boolean> {
  const base = apiBase();
  if (base === "") return false;
  const response = await fetch(`${base}/api/carts/${encodeURIComponent(cartId)}/lines`, {
    method: "POST",
    cache: "no-store",
    headers: {
      ...scopeHeaders(),
      "Content-Type": "application/json",
      ...(cartToken !== "" ? { "X-Cart-Token": cartToken } : {}),
    },
    body: JSON.stringify({ variant_id: variantId, qty }),
  });
  if (!response.ok) return false;
  const payload: unknown = await response.json().catch(() => undefined);
  return isRecord(payload) && payload.success === true;
}

/**
 * Shared schedule-date store between the Free PDP block and the Pro
 * date picker (SPEC §3.2.1). The picker writes the buyer's chosen
 * delivery date; the PDP block reads it when it creates the intent
 * and clears it after submit. Module-level on purpose: the two slot
 * components are siblings in the same bundle, and the date belongs to
 * the in-progress gift purchase, not to a session.
 */
let scheduledDeliverAt: string | null = null;

export function getGiftCardScheduleDate(): string | null {
  return scheduledDeliverAt;
}

export function setGiftCardScheduleDate(deliverAt: string | null): void {
  scheduledDeliverAt = deliverAt === null || deliverAt.trim() === "" ? null : deliverAt.trim();
}

export function clearGiftCardScheduleDate(): void {
  scheduledDeliverAt = null;
}

/** Human date for the slot UI: the ISO date as-is, or the fallback copy. */
export function deliverAtLabel(deliverAt: string | null, afterPaymentLabel = "right after payment"): string {
  return deliverAt !== null && deliverAt !== "" ? deliverAt : afterPaymentLabel;
}
