"use client";
import { readCartCookies } from "@/lib/cart-session";
import {
  storefrontChannelId,
  storefrontCurrencyId,
  storefrontLocaleId,
  storefrontStoreId,
} from "@/lib/scope-env";

/**
 * Delivery Slots storefront client (siro/delivery-slots).
 *
 * Reads availability from the backend public contract and holds the
 * shopper's pick against their cart (cart-token gated). Capacity,
 * cutoff, blackout and fee are backend decisions; the storefront
 * only renders them. The optional fee is charged through the core
 * shipping quote, never computed here.
 */

export interface DeliverySlotOption {
  window_id: string;
  label: string;
  start_time: string;
  end_time: string;
  capacity: number;
  booked: number;
  remaining: number;
  fee_minor: number;
  currency: string;
  available: boolean;
  unavailable_reason: string | null;
}

export interface DeliveryDay {
  date: string;
  weekday: number;
  blackout: boolean;
  blackout_reason: string | null;
  slots: DeliverySlotOption[];
}

export interface DeliveryAvailability {
  enabled: boolean;
  timezone: string;
  cutoff_hours: number;
  booking_window_days: number;
  hold_minutes: number;
  require_slot: boolean;
  days: DeliveryDay[];
}

export interface DeliverySelection {
  id: string;
  window_id: string;
  slot_date: string;
  start_time: string;
  end_time: string;
  timezone: string;
  fee_minor: number;
  currency: string;
  state: string;
  expires_at: string | null;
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

function readSlot(value: unknown): DeliverySlotOption | null {
  if (!isRecord(value)) return null;
  const windowId = readString(value.window_id);
  if (windowId === "") return null;
  return {
    window_id: windowId,
    label: readString(value.label),
    start_time: readString(value.start_time),
    end_time: readString(value.end_time),
    capacity: readNumber(value.capacity),
    booked: readNumber(value.booked),
    remaining: readNumber(value.remaining),
    fee_minor: readNumber(value.fee_minor),
    currency: readString(value.currency),
    available: value.available === true,
    unavailable_reason:
      typeof value.unavailable_reason === "string" ? value.unavailable_reason : null,
  };
}

function readDay(value: unknown): DeliveryDay | null {
  if (!isRecord(value)) return null;
  const date = readString(value.date);
  if (date === "") return null;
  const slots = Array.isArray(value.slots) ? value.slots : [];
  return {
    date,
    weekday: readNumber(value.weekday),
    blackout: value.blackout === true,
    blackout_reason:
      typeof value.blackout_reason === "string" ? value.blackout_reason : null,
    slots: slots
      .map((entry) => readSlot(entry))
      .filter((entry): entry is DeliverySlotOption => entry !== null),
  };
}

function readSelection(value: unknown): DeliverySelection | null {
  if (!isRecord(value)) return null;
  const id = readString(value.id);
  if (id === "") return null;
  return {
    id,
    window_id: readString(value.window_id),
    slot_date: readString(value.slot_date),
    start_time: readString(value.start_time),
    end_time: readString(value.end_time),
    timezone: readString(value.timezone),
    fee_minor: readNumber(value.fee_minor),
    currency: readString(value.currency),
    state: readString(value.state),
    expires_at: typeof value.expires_at === "string" ? value.expires_at : null,
  };
}

function dataOf(payload: unknown): Record<string, unknown> | null {
  return isRecord(payload) && isRecord(payload.data) ? payload.data : null;
}

/** Availability for the current scope; disabled when the plugin is off. */
export async function fetchAvailability(): Promise<DeliveryAvailability> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/delivery-slots/public/availability`,
    { method: "GET", cache: "no-store", headers: scopeHeaders() },
  );
  if (!response.ok) {
    throw new Error(`Delivery slots availability failed: ${response.status}`);
  }
  const data = dataOf(await response.json());
  const days = data !== null && Array.isArray(data.days) ? data.days : [];
  return {
    enabled: data !== null && data.enabled === true,
    timezone: data !== null ? readString(data.timezone) : "",
    cutoff_hours: data !== null ? readNumber(data.cutoff_hours) : 0,
    booking_window_days: data !== null ? readNumber(data.booking_window_days) : 0,
    hold_minutes: data !== null ? readNumber(data.hold_minutes) : 0,
    require_slot: data !== null && data.require_slot === true,
    days: days
      .map((entry) => readDay(entry))
      .filter((entry): entry is DeliveryDay => entry !== null),
  };
}

export function currentCart(): { cartId?: string; cartToken?: string } {
  return readCartCookies();
}

/** The cart's current hold, if any. */
export async function fetchSelection(
  cartId: string,
  cartToken: string,
): Promise<DeliverySelection | null> {
  const query = new URLSearchParams({ cart_id: cartId, cart_token: cartToken });
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/delivery-slots/public/selection?${query.toString()}`,
    { method: "GET", cache: "no-store", headers: scopeHeaders() },
  );
  if (!response.ok) {
    throw new Error(`Delivery slots selection failed: ${response.status}`);
  }
  const data = dataOf(await response.json());
  return data !== null ? readSelection(data.selection) : null;
}

/** Hold one seat for the cart. Throws with the backend message on refusal. */
export async function selectSlot(
  cartId: string,
  cartToken: string,
  date: string,
  windowId: string,
): Promise<DeliverySelection> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/delivery-slots/public/select`,
    {
      method: "POST",
      cache: "no-store",
      headers: {
        ...scopeHeaders(),
        "Idempotency-Key": `delivery-slot-${cartId}-${date}-${windowId}-${Date.now()}`,
      },
      body: JSON.stringify({
        cart_id: cartId,
        cart_token: cartToken,
        date,
        window_id: windowId,
      }),
    },
  );
  const payload: unknown = await response.json().catch(() => null);
  if (!response.ok) {
    const message =
      isRecord(payload) && typeof payload.message === "string"
        ? payload.message
        : `Delivery slot selection failed: ${response.status}`;
    throw new Error(message);
  }
  const data = dataOf(payload);
  const selection = data !== null ? readSelection(data.selection) : null;
  if (selection === null) {
    throw new Error("Delivery slot selection failed");
  }
  return selection;
}

/** Drop the cart's hold. */
export async function releaseSlot(cartId: string, cartToken: string): Promise<void> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/delivery-slots/public/release`,
    {
      method: "POST",
      cache: "no-store",
      headers: {
        ...scopeHeaders(),
        "Idempotency-Key": `delivery-slot-release-${cartId}-${Date.now()}`,
      },
      body: JSON.stringify({ cart_id: cartId, cart_token: cartToken }),
    },
  );
  if (!response.ok) {
    throw new Error(`Delivery slot release failed: ${response.status}`);
  }
}
