import api from "./api";
import { idempotencyKey } from "./merchant.service";

/**
 * Admin client for siro/google-merchant-feed + siro/meta-catalog-feed.
 * Both plugins share one settings/diagnostics/mappings contract; only
 * the base path differs. Mutations REQUIRE an Idempotency-Key.
 */
export const FEED_CHANNELS = ["google", "meta"] as const;
export type FeedChannel = (typeof FEED_CHANNELS)[number];

const BASE: Record<FeedChannel, string> = {
  google: "/api/ext/siro/google-merchant-feed",
  meta: "/api/ext/siro/meta-catalog-feed",
};

export type FeedTarget = { country: string; locale: string; currency: string };
export type FeedUrl = FeedTarget & { path: string };

export type FeedSettings = {
  id: string | null;
  store_id: string;
  channel_id: string;
  enabled: boolean;
  storefront_base_url: string;
  external_account_id: string;
  target_country: string;
  additional_targets: FeedTarget[];
  default_brand: string;
  default_channel_category: string;
  condition: "new" | "used" | "refurbished";
  include_out_of_stock: boolean;
  include_variants: boolean;
  max_items: number;
  shipping_price_minor: number | null;
  shipping_country: string;
  feed_urls: FeedUrl[];
};

export type FeedIssue = {
  severity: "error" | "warning" | "info";
  code: string;
  item_id: string;
  sku: string;
  message: string;
};

export type FeedDiagnostics = {
  channel: FeedChannel;
  enabled: boolean;
  locale: string;
  currency: string;
  country: string;
  stats: Record<string, number>;
  excluded: { sku: string; reason: string }[];
  issue_counts: Record<"error" | "warning" | "info", number>;
  issues_by_code: Record<string, number>;
  items_with_errors: number;
  issues: FeedIssue[];
  feed_urls: FeedUrl[];
  runs: { last_fetched_at: string | null; fetches_7d: number; last_item_count: number | null };
  generated_at: string;
};

export type FeedCategoryMapping = {
  category_id: string;
  name: string;
  parent_id: string;
  channel_category: string;
};

export type FeedIdentifier = {
  variant_id: string;
  sku: string;
  product_name: string;
  gtin: string;
  mpn: string;
  condition: string;
};

export type FeedMappings = {
  categories: FeedCategoryMapping[];
  identifiers: FeedIdentifier[];
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

export const productFeedsService = {
  async settings(channel: FeedChannel): Promise<FeedSettings> {
    return data(await api.get<{ data: FeedSettings }>(`${BASE[channel]}/admin/settings`));
  },

  async saveSettings(
    channel: FeedChannel,
    update: Partial<Omit<FeedSettings, "id" | "store_id" | "channel_id" | "feed_urls">>,
  ): Promise<FeedSettings> {
    return data(await api.put<{ data: FeedSettings }>(`${BASE[channel]}/admin/settings`, update, withKey()));
  },

  async diagnostics(channel: FeedChannel): Promise<FeedDiagnostics> {
    return data(await api.get<{ data: FeedDiagnostics }>(`${BASE[channel]}/admin/diagnostics`));
  },

  async mappings(channel: FeedChannel): Promise<FeedMappings> {
    return data(await api.get<{ data: FeedMappings }>(`${BASE[channel]}/admin/mappings`));
  },

  async saveMappings(
    channel: FeedChannel,
    categoryMappings: { category_id: string; channel_category: string }[],
    identifiers: { variant_id: string; gtin: string; mpn: string; condition: string }[],
  ): Promise<FeedMappings & { categories_saved: number; identifiers_saved: number }> {
    return data(
      await api.put(
        `${BASE[channel]}/admin/mappings`,
        { category_mappings: categoryMappings, identifiers },
        withKey(),
      ),
    );
  },
};

/** Parse "VN:vi:VND, US:en:USD" into targets; throws on a malformed entry. */
export function parseTargets(text: string): FeedTarget[] {
  return text
    .split(",")
    .map((part) => part.trim())
    .filter((part) => part !== "")
    .map((part) => {
      const [country, locale, currency] = part.split(":").map((piece) => piece.trim());
      if (!country || !locale || !currency) {
        throw new Error(`Invalid target "${part}" — use COUNTRY:locale:CURRENCY`);
      }
      return { country: country.toUpperCase(), locale: locale.toLowerCase(), currency: currency.toUpperCase() };
    });
}

export function formatTargets(targets: FeedTarget[]): string {
  return targets.map((target) => `${target.country}:${target.locale}:${target.currency}`).join(", ");
}
