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
 * Customer Wallet storefront client (siro/customer-wallet). The
 * backend ledger is the only source of truth: this module transports
 * balances, history and the cart-bound tender selection, and never
 * computes money beyond display formatting. The debit itself happens
 * server-side inside the order transaction at place time.
 */

export interface WalletSettings {
  enabled: boolean;
  allow_partial: boolean;
  customer_topup_available: boolean;
  balance_expires: boolean;
}

export interface WalletBalance {
  id: string;
  currency: string;
  balance_minor: number;
}

export interface WalletEntry {
  id: string;
  currency: string;
  kind: string;
  delta_minor: number;
  balance_after_minor: number;
  reason: string;
  order_id: string | null;
  created_at: string | null;
}

export interface MyWallet {
  settings: WalletSettings;
  wallets: WalletBalance[];
  entries: WalletEntry[];
}

export interface WalletSelection {
  id: string;
  cart_id: string;
  currency: string;
  selected_minor: number;
  applied_minor: number;
  state: string;
  balance_minor: number;
  settings: WalletSettings;
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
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

export function isSignedIn(): boolean {
  return getCustomerAccessToken() !== "";
}

function readData(value: unknown): Record<string, unknown> | null {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return null;
  const data = (value as Record<string, unknown>).data;
  if (typeof data !== "object" || data === null || Array.isArray(data)) return null;
  return data as Record<string, unknown>;
}

function readNumber(value: unknown, fallback = 0): number {
  return typeof value === "number" && Number.isFinite(value) ? value : fallback;
}

function readString(value: unknown, fallback = ""): string {
  return typeof value === "string" ? value : fallback;
}

function readSettings(value: unknown): WalletSettings {
  const row =
    typeof value === "object" && value !== null ? (value as Record<string, unknown>) : {};
  return {
    enabled: row.enabled === true,
    allow_partial: row.allow_partial !== false,
    customer_topup_available: row.customer_topup_available === true,
    balance_expires: row.balance_expires === true,
  };
}

async function requestJson(
  path: string,
  init: RequestInit & { idempotent?: boolean } = {},
): Promise<Record<string, unknown>> {
  const { idempotent, ...rest } = init;
  const response = await fetch(`${apiBaseUrl()}${path}`, {
    cache: "no-store",
    ...rest,
    headers: {
      ...authHeaders(),
      ...(rest.method && rest.method !== "GET" ? { "Content-Type": "application/json" } : {}),
      ...(rest.headers ?? {}),
      ...(idempotent
        ? { "Idempotency-Key": `customer-wallet-${Date.now()}-${Math.random().toString(36).slice(2)}` }
        : {}),
    },
  });
  if (!response.ok) {
    throw new Error(`Customer wallet request failed: ${response.status}`);
  }
  return readData((await response.json()) as unknown) ?? {};
}

export async function fetchPublicSettings(): Promise<WalletSettings> {
  return readSettings(await requestJson("/api/ext/siro/customer-wallet/settings/public"));
}

export async function fetchMyWallet(limit = 50, offset = 0): Promise<MyWallet> {
  const data = await requestJson(`/api/ext/siro/customer-wallet/wallet?limit=${limit}&offset=${offset}`);
  const wallets = Array.isArray(data.wallets) ? data.wallets : [];
  const entries = Array.isArray(data.entries) ? data.entries : [];
  return {
    settings: readSettings(data.settings),
    wallets: wallets
      .filter((row): row is Record<string, unknown> => typeof row === "object" && row !== null)
      .map((row) => ({
        id: readString(row.id),
        currency: readString(row.currency, "VND"),
        balance_minor: readNumber(row.balance_minor),
      })),
    entries: entries
      .filter((row): row is Record<string, unknown> => typeof row === "object" && row !== null)
      .map((row) => ({
        id: readString(row.id),
        currency: readString(row.currency, "VND"),
        kind: readString(row.kind),
        delta_minor: readNumber(row.delta_minor),
        balance_after_minor: readNumber(row.balance_after_minor),
        reason: readString(row.reason),
        order_id: typeof row.order_id === "string" ? row.order_id : null,
        created_at: typeof row.created_at === "string" ? row.created_at : null,
      })),
  };
}

export function currentCart(): { cartId?: string; cartToken?: string } {
  return readCartCookies();
}

function readSelection(value: unknown): WalletSelection | null {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return null;
  const row = value as Record<string, unknown>;
  return {
    id: readString(row.id),
    cart_id: readString(row.cart_id),
    currency: readString(row.currency, "VND"),
    selected_minor: readNumber(row.selected_minor),
    applied_minor: readNumber(row.applied_minor),
    state: readString(row.state, "selected"),
    balance_minor: readNumber(row.balance_minor),
    settings: readSettings(row.settings),
  };
}

export async function fetchSelection(
  cartId: string,
  cartToken?: string,
): Promise<WalletSelection | null> {
  const query = new URLSearchParams({ cart_id: cartId });
  const data = await requestJson(`/api/ext/siro/customer-wallet/selection?${query.toString()}`, {
    headers: cartToken ? { "X-Cart-Token": cartToken } : {},
  });
  return readSelection(data.selection);
}

export async function selectWalletAmount(
  cartId: string,
  amountMinor: number,
  cartToken?: string,
): Promise<WalletSelection> {
  const data = await requestJson("/api/ext/siro/customer-wallet/select", {
    method: "POST",
    body: JSON.stringify({ cart_id: cartId, amount_minor: amountMinor }),
    idempotent: true,
    headers: cartToken ? { "X-Cart-Token": cartToken } : {},
  });
  const selection = readSelection(data);
  if (selection === null) throw new Error("Customer wallet selection failed");
  return selection;
}

export async function releaseWalletAmount(cartId: string, cartToken?: string): Promise<void> {
  await requestJson("/api/ext/siro/customer-wallet/release", {
    method: "POST",
    body: JSON.stringify({ cart_id: cartId }),
    idempotent: true,
    headers: cartToken ? { "X-Cart-Token": cartToken } : {},
  });
}
