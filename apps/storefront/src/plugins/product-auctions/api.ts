"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";
import { browserAuthStorage, isValidJwt } from "@sirocommerce/auth";
import { getCustomerAccessToken, setCustomerAccessToken } from "@/services/customer";

/**
 * Product Auctions storefront client (siro/product-auctions).
 *
 * Reads the backend public contract (current bid, minimum next bid,
 * countdown inputs, masked bid history) and places bids with the
 * signed-in customer's token plus an Idempotency-Key that is stable
 * per bid attempt, so a network retry replays instead of double
 * bidding. Money crosses the wire as integer minor units only.
 */

export interface PublicAuction {
  id: string;
  product_id: string;
  variant_id: string | null;
  product_name: string;
  product_slug: string;
  sku: string;
  title: string;
  currency: string;
  status: string;
  phase: string;
  start_price_minor: number;
  has_reserve: boolean;
  reserve_met: boolean;
  bid_increment_minor: number;
  current_bid_minor: number | null;
  minimum_next_bid_minor: number;
  bid_count: number;
  starts_at: string;
  ends_at: string;
  extended: boolean;
  server_now: string;
  settlement_status: string;
  is_highest_bidder: boolean;
  is_winner: boolean;
  is_offered: boolean;
  offered_amount_minor: number | null;
  offer_deadline_at: string | null;
  order_id: string | null;
  order_number: string | null;
  payment_deadline_at: string | null;
  winning_amount_minor: number | null;
  my_best_bid_minor?: number | null;
  bids?: MaskedBid[];
}

export interface MaskedBid {
  bidder: string;
  amount_minor: number;
  status: string;
  is_mine: boolean;
  created_at: string | null;
}

export interface AuctionNotification {
  id: string;
  auction_id: string;
  kind: string;
  title: string;
  body: string;
  email_status: string;
  read_at: string | null;
  created_at: string | null;
}

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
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

export function isSignedIn(): boolean {
  return getCustomerAccessToken() !== "";
}

let restorePromise: Promise<boolean> | null = null;

/**
 * Restore the signed-in session on auction surfaces. The access token
 * is memory-only and PurchaseFlow (account/checkout) is the only
 * surface that normally restores it, so a reload on /auctions/[id]
 * used to drop the viewer to guest. Mirror that restore here:
 * persisted refresh token -> /api/auth/refresh -> module token +
 * `siro:customer-session` event. Single-flight; a dead refresh token
 * (401, still the stored one) is cleared, transient failures keep it.
 */
export function restoreCustomerSession(): Promise<boolean> {
  if (isSignedIn()) return Promise.resolve(true);
  if (restorePromise) return restorePromise;
  restorePromise = (async (): Promise<boolean> => {
    try {
      const storage = browserAuthStorage("siro_storefront_", {
        validateAccessToken: (token: string) => isValidJwt(token),
      });
      const access = storage.getAccessToken();
      if (access) {
        setCustomerAccessToken(access);
        return true;
      }
      const refresh = storage.getRefreshToken();
      if (!refresh) return false;
      const response = await fetch(`${apiBaseUrl()}/api/auth/refresh`, {
        method: "POST",
        cache: "no-store",
        headers: scopeHeaders(),
        body: JSON.stringify({ refresh_token: refresh }),
      });
      if (!response.ok) {
        if (response.status === 401 && storage.getRefreshToken() === refresh) storage.clear();
        return false;
      }
      const payload: unknown = await response.json().catch(() => null);
      const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
      const token = data ? readString(data.access_token) || readString(data.token) : "";
      const nextRefresh = data ? readString(data.refresh_token) : "";
      if (!token) return false;
      // Persist rotated tokens only if nobody signed out meanwhile.
      if (storage.getRefreshToken() === refresh) {
        if (nextRefresh) storage.setTokens({ token, refresh_token: nextRefresh });
        else storage.setAccessToken(token);
        setCustomerAccessToken(token);
      }
      return isSignedIn();
    } catch {
      return false;
    }
  })().finally(() => {
    restorePromise = null;
  });
  return restorePromise;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function readNullableString(value: unknown): string | null {
  return typeof value === "string" && value !== "" ? value : null;
}

function readNumber(value: unknown): number {
  return typeof value === "number" && Number.isFinite(value) ? value : 0;
}

function readNullableNumber(value: unknown): number | null {
  return typeof value === "number" && Number.isFinite(value) ? value : null;
}

function readBid(value: unknown): MaskedBid | null {
  if (!isRecord(value)) return null;
  return {
    bidder: readString(value.bidder) || "***",
    amount_minor: readNumber(value.amount_minor),
    status: readString(value.status),
    is_mine: value.is_mine === true,
    created_at: readNullableString(value.created_at),
  };
}

function readAuction(value: unknown): PublicAuction | null {
  if (!isRecord(value)) return null;
  const id = readString(value.id);
  if (id === "") return null;
  const bids = Array.isArray(value.bids)
    ? value.bids.map(readBid).filter((bid): bid is MaskedBid => bid !== null)
    : undefined;
  return {
    id,
    product_id: readString(value.product_id),
    variant_id: readNullableString(value.variant_id),
    product_name: readString(value.product_name),
    product_slug: readString(value.product_slug),
    sku: readString(value.sku),
    title: readString(value.title),
    currency: readString(value.currency) || storefrontCurrencyId(),
    status: readString(value.status),
    phase: readString(value.phase),
    start_price_minor: readNumber(value.start_price_minor),
    has_reserve: value.has_reserve === true,
    reserve_met: value.reserve_met === true,
    bid_increment_minor: readNumber(value.bid_increment_minor),
    current_bid_minor: readNullableNumber(value.current_bid_minor),
    minimum_next_bid_minor: readNumber(value.minimum_next_bid_minor),
    bid_count: readNumber(value.bid_count),
    starts_at: readString(value.starts_at),
    ends_at: readString(value.ends_at),
    extended: value.extended === true,
    server_now: readString(value.server_now),
    settlement_status: readString(value.settlement_status),
    is_highest_bidder: value.is_highest_bidder === true,
    is_winner: value.is_winner === true,
    is_offered: value.is_offered === true,
    offered_amount_minor: readNullableNumber(value.offered_amount_minor),
    offer_deadline_at: readNullableString(value.offer_deadline_at),
    order_id: readNullableString(value.order_id),
    order_number: readNullableString(value.order_number),
    payment_deadline_at: readNullableString(value.payment_deadline_at),
    winning_amount_minor: readNullableNumber(value.winning_amount_minor),
    my_best_bid_minor: readNullableNumber(value.my_best_bid_minor),
    bids,
  };
}

async function readPayload(response: Response): Promise<Record<string, unknown> | null> {
  const payload: unknown = await response.json().catch(() => null);
  return isRecord(payload) && isRecord(payload.data) ? payload.data : null;
}

export class AuctionApiError extends Error {
  readonly status: number;
  constructor(status: number, message: string) {
    super(message);
    this.status = status;
  }
}

async function errorFrom(response: Response): Promise<AuctionApiError> {
  const payload: unknown = await response.json().catch(() => null);
  const message = isRecord(payload) ? readString(payload.message) : "";
  return new AuctionApiError(response.status, message || `Auction request failed: ${response.status}`);
}

/** Whether auctions are enabled in this scope (footer/account link gating). */
export async function fetchAuctionsEnabled(): Promise<boolean> {
  try {
    const response = await fetch(`${apiBaseUrl()}/api/ext/siro/product-auctions/public/status`, {
      method: "GET",
      cache: "no-store",
      headers: authHeaders(),
    });
    if (!response.ok) return false;
    const data = await readPayload(response);
    return data !== null && data.enabled === true;
  } catch {
    return false;
  }
}

/** Live/scheduled/ended auctions, optionally for one product (PDP). */
export async function fetchAuctions(productId?: string): Promise<PublicAuction[]> {
  const query = productId ? `?product_id=${encodeURIComponent(productId)}` : "";
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/product-auctions/public/auctions${query}`, {
    method: "GET",
    cache: "no-store",
    headers: authHeaders(),
  });
  if (!response.ok) throw await errorFrom(response);
  const data = await readPayload(response);
  const list = data !== null && Array.isArray(data.auctions) ? data.auctions : [];
  return list.map(readAuction).filter((auction): auction is PublicAuction => auction !== null);
}

/** One auction with masked bid history; null when draft/unknown. */
export async function fetchAuction(id: string): Promise<PublicAuction | null> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/product-auctions/public/auctions/${encodeURIComponent(id)}`, {
    method: "GET",
    cache: "no-store",
    headers: authHeaders(),
  });
  if (response.status === 404) return null;
  if (!response.ok) throw await errorFrom(response);
  const data = await readPayload(response);
  return data === null ? null : readAuction(data);
}

export function newIdempotencyKey(): string {
  const random =
    typeof crypto !== "undefined" && typeof crypto.randomUUID === "function"
      ? crypto.randomUUID()
      : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  return `auction-bid-${random}`.slice(0, 128);
}

export interface PlaceBidResult {
  bidId: string;
  amountMinor: number;
  replayed: boolean;
  extended: boolean;
  auction: PublicAuction | null;
}

/** Place one bid; the caller keeps the key stable across retries. */
export async function placeBid(id: string, amountMinor: number, idempotencyKey: string): Promise<PlaceBidResult> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/product-auctions/auctions/${encodeURIComponent(id)}/bid`, {
    method: "POST",
    cache: "no-store",
    headers: { ...authHeaders(), "Idempotency-Key": idempotencyKey },
    body: JSON.stringify({ amount_minor: amountMinor }),
  });
  if (!response.ok) throw await errorFrom(response);
  const data = await readPayload(response);
  return {
    bidId: data === null ? "" : readString(data.bid_id),
    amountMinor: data === null ? amountMinor : readNumber(data.amount_minor),
    replayed: data !== null && data.replayed === true,
    extended: data !== null && data.extended === true,
    auction: data === null ? null : readAuction(data.auction),
  };
}

export async function acceptOffer(id: string): Promise<PublicAuction | null> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/product-auctions/auctions/${encodeURIComponent(id)}/accept-offer`,
    {
      method: "POST",
      cache: "no-store",
      headers: { ...authHeaders(), "Idempotency-Key": newIdempotencyKey() },
      body: JSON.stringify({}),
    },
  );
  if (!response.ok) throw await errorFrom(response);
  const data = await readPayload(response);
  return data === null ? null : readAuction(data);
}

export async function fetchMine(): Promise<{ auctions: PublicAuction[]; notifications: AuctionNotification[] }> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/product-auctions/mine`, {
    method: "GET",
    cache: "no-store",
    headers: authHeaders(),
  });
  if (!response.ok) throw await errorFrom(response);
  const data = await readPayload(response);
  const auctions =
    data !== null && Array.isArray(data.auctions)
      ? data.auctions.map(readAuction).filter((auction): auction is PublicAuction => auction !== null)
      : [];
  const notifications: AuctionNotification[] =
    data !== null && Array.isArray(data.notifications)
      ? data.notifications
          .map((entry): AuctionNotification | null => {
            if (!isRecord(entry)) return null;
            return {
              id: readString(entry.id),
              auction_id: readString(entry.auction_id),
              kind: readString(entry.kind),
              title: readString(entry.title),
              body: readString(entry.body),
              email_status: readString(entry.email_status),
              read_at: readNullableString(entry.read_at),
              created_at: readNullableString(entry.created_at),
            };
          })
          .filter((entry): entry is AuctionNotification => entry !== null && entry.id !== "")
      : [];
  return { auctions, notifications };
}

export async function markNotificationsRead(): Promise<void> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/product-auctions/mine/notifications/read`, {
    method: "POST",
    cache: "no-store",
    headers: { ...authHeaders(), "Idempotency-Key": newIdempotencyKey() },
    body: JSON.stringify({}),
  });
  if (!response.ok) throw await errorFrom(response);
}
