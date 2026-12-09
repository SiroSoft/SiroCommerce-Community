import api from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/product-auctions";

export type AuctionStatus = "draft" | "live" | "ended" | "cancelled";
export type ExpiryAction = "offer_next" | "relist" | "none";

export type AdminAuction = {
  id: string;
  product_id: string;
  variant_id: string | null;
  product_name: string;
  product_slug: string;
  sku: string;
  title: string;
  currency: string;
  status: AuctionStatus;
  phase: string;
  start_price_minor: number;
  reserve_price_minor: number | null;
  has_reserve: boolean;
  reserve_met: boolean;
  bid_increment_minor: number;
  current_bid_minor: number | null;
  minimum_next_bid_minor: number;
  bid_count: number;
  starts_at: string;
  ends_at: string;
  original_ends_at: string;
  extended: boolean;
  anti_sniping_minutes: number;
  extension_minutes: number;
  extension_count: number;
  settlement_status: string;
  winner_user_id: number | null;
  winning_amount_minor: number | null;
  order_id: string | null;
  order_number: string | null;
  payment_deadline_at: string | null;
  offered_user_id: number | null;
  offered_amount_minor: number | null;
  offer_deadline_at: string | null;
  relisted_auction_id: string | null;
  cancelled_reason: string | null;
  created_at: string | null;
  updated_at: string | null;
};

export type AuctionBid = {
  id: string;
  user_id: number;
  bidder_name: string;
  bidder_email: string;
  amount_minor: number;
  status: string;
  created_at: string | null;
};

export type AuctionProduct = {
  product_id: string;
  variant_id: string;
  name: string;
  slug: string;
  sku: string;
  price_minor: number;
  available: number;
  currency: string;
};

export type AuctionSettings = {
  enabled: boolean;
  default_anti_sniping_minutes: number;
  default_extension_minutes: number;
  payment_window_hours: number;
  expiry_action: ExpiryAction;
  relist_duration_hours: number;
  notify_winner: boolean;
  notify_outbid: boolean;
  mail_configured: boolean;
};

export type SaveAuctionInput = {
  id?: string;
  product_id: string;
  variant_id: string | null;
  title: string;
  start_price_minor: number;
  reserve_price_minor: number | null;
  bid_increment_minor: number;
  starts_at: string;
  ends_at: string;
  anti_sniping_minutes: number;
  extension_minutes: number;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

/**
 * Admin client for the siro/product-auctions extension. Mutations send
 * an Idempotency-Key (ExtensionIdempotencyMiddleware). Amounts cross
 * the wire as integer minor units; the page converts major-unit input
 * with the scope currency. The backend owns every auction rule.
 */
export const productAuctionsService = {
  async auctions(
    status?: string,
    cursor?: string,
  ): Promise<{ auctions: AdminAuction[]; nextCursor: string | null }> {
    const params: Record<string, string> = {};
    if (status) params.status = status;
    if (cursor) params.cursor = cursor;
    const result = data(
      await api.get<{ data: { auctions: AdminAuction[]; next_cursor: string | null } }>(
        `${BASE}/admin/auctions`,
        { params: Object.keys(params).length ? params : undefined },
      ),
    );
    return { auctions: result.auctions, nextCursor: result.next_cursor ?? null };
  },

  async saveAuction(input: SaveAuctionInput): Promise<AdminAuction> {
    return data(await api.post<{ data: AdminAuction }>(`${BASE}/admin/auctions`, input, withKey()));
  },

  async publish(id: string): Promise<AdminAuction> {
    return data(await api.post<{ data: AdminAuction }>(`${BASE}/admin/auctions/${id}/publish`, {}, withKey()));
  },

  async cancel(id: string, reason: string): Promise<AdminAuction> {
    return data(
      await api.post<{ data: AdminAuction }>(`${BASE}/admin/auctions/${id}/cancel`, { reason }, withKey()),
    );
  },

  async close(id: string): Promise<AdminAuction> {
    return data(await api.post<{ data: AdminAuction }>(`${BASE}/admin/auctions/${id}/close`, {}, withKey()));
  },

  async rejectProof(id: string): Promise<AdminAuction> {
    return data(
      await api.post<{ data: AdminAuction }>(`${BASE}/admin/auctions/${id}/reject-proof`, {}, withKey()),
    );
  },

  async remove(id: string): Promise<{ id: string; deleted: boolean }> {
    return data(
      await api.post<{ data: { id: string; deleted: boolean } }>(
        `${BASE}/admin/auctions/${id}/delete`,
        {},
        withKey(),
      ),
    );
  },

  async bids(id: string): Promise<AuctionBid[]> {
    const result = data(await api.get<{ data: { bids: AuctionBid[] } }>(`${BASE}/admin/auctions/${id}/bids`));
    return result.bids;
  },

  async products(query: string): Promise<{ currency: string; items: AuctionProduct[] }> {
    return data(
      await api.get<{ data: { currency: string; items: AuctionProduct[] } }>(`${BASE}/admin/products`, {
        params: { q: query },
      }),
    );
  },

  async settings(): Promise<AuctionSettings> {
    return data(await api.get<{ data: AuctionSettings }>(`${BASE}/admin/settings`));
  },

  async saveSettings(input: Omit<AuctionSettings, "mail_configured">): Promise<AuctionSettings> {
    return data(await api.put<{ data: AuctionSettings }>(`${BASE}/admin/settings`, input, withKey()));
  },
};
