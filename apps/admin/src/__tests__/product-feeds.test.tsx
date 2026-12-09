import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ProductFeedsAdminPage from "@/app/(dashboard)/product-feeds/page";
import { formatTargets, parseTargets } from "@/services/product-feeds.service";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  saveSettings: vi.fn(),
  diagnostics: vi.fn(),
  mappings: vi.fn(),
  saveMappings: vi.fn(),
}));
vi.mock("@/services/product-feeds.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/product-feeds.service")>();
  return { ...original, productFeedsService: serviceMock };
});

const settings = {
  id: "settings-1",
  store_id: "default",
  channel_id: "web",
  enabled: true,
  storefront_base_url: "https://shop.example.test",
  external_account_id: "123456789",
  target_country: "US",
  additional_targets: [{ country: "VN", locale: "vi", currency: "VND" }],
  default_brand: "",
  default_channel_category: "",
  condition: "new" as const,
  include_out_of_stock: true,
  include_variants: true,
  max_items: 10000,
  shipping_price_minor: 499,
  shipping_country: "US",
  feed_urls: [
    {
      country: "US",
      locale: "en",
      currency: "USD",
      path: "/api/ext/siro/google-merchant-feed/feed?store_id=default&channel_id=web&locale=en&currency=USD&country=US",
    },
  ],
};

const diagnostics = {
  channel: "google" as const,
  enabled: true,
  locale: "en",
  currency: "USD",
  country: "US",
  stats: { products: 3, items: 3 },
  excluded: [{ sku: "HAT-EUR", reason: "currency_not_convertible:EUR->USD" }],
  issue_counts: { error: 1, warning: 2, info: 0 },
  issues_by_code: { missing_image: 1 },
  items_with_errors: 1,
  issues: [
    {
      severity: "error" as const,
      code: "missing_image",
      item_id: "BOX-1",
      sku: "BOX-1",
      message: "No product image.",
    },
  ],
  feed_urls: settings.feed_urls,
  runs: { last_fetched_at: null, fetches_7d: 0, last_item_count: null },
  generated_at: "2026-12-08T00:00:00+00:00",
};

const mappings = {
  categories: [
    { category_id: "cat-1", name: "Shirts", parent_id: "", channel_category: "" },
  ],
  identifiers: [
    {
      variant_id: "var-1",
      sku: "SHIRT-RED-M",
      product_name: "Linen Shirt",
      gtin: "",
      mpn: "",
      condition: "",
    },
  ],
};

function renderPage() {
  return render(
    <I18nProvider>
      <ProductFeedsAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({
    user: { role: "admin" } as never,
    isAuthenticated: true,
    isLoading: false,
  });
  serviceMock.settings.mockResolvedValue(settings);
  serviceMock.saveSettings.mockResolvedValue(settings);
  serviceMock.diagnostics.mockResolvedValue(diagnostics);
  serviceMock.mappings.mockResolvedValue(mappings);
  serviceMock.saveMappings.mockResolvedValue({ ...mappings, categories_saved: 1, identifiers_saved: 1 });
});

afterEach(() => cleanup());

describe("product feeds admin", () => {
  it("renders settings, feed URL, diagnostics and mappings for Google", async () => {
    renderPage();
    expect(await screen.findByText(en.productFeeds.title)).toBeInTheDocument();
    expect(await screen.findByDisplayValue("https://shop.example.test")).toBeInTheDocument();
    expect(screen.getByText(/\/feed\?store_id=default/)).toBeInTheDocument();
    expect(await screen.findByText(/No product image/)).toBeInTheDocument();
    expect(screen.getByText(/HAT-EUR/)).toBeInTheDocument();
    expect(screen.getByText("SHIRT-RED-M")).toBeInTheDocument();
    expect(serviceMock.settings).toHaveBeenCalledWith("google");
  });

  it("switches channel and saves settings + mappings", async () => {
    renderPage();
    await screen.findByDisplayValue("https://shop.example.test");
    fireEvent.click(screen.getByRole("tab", { name: en.productFeeds.meta }));
    await waitFor(() => expect(serviceMock.settings).toHaveBeenCalledWith("meta"));

    fireEvent.change(screen.getByLabelText(en.productFeeds.additionalTargets), {
      target: { value: "VN:vi:VND, DE:de:EUR" },
    });
    fireEvent.click(screen.getByRole("button", { name: en.productFeeds.save }));
    await waitFor(() =>
      expect(serviceMock.saveSettings).toHaveBeenCalledWith(
        "meta",
        expect.objectContaining({
          additional_targets: [
            { country: "VN", locale: "vi", currency: "VND" },
            { country: "DE", locale: "de", currency: "EUR" },
          ],
        }),
      ),
    );

    fireEvent.change(screen.getByLabelText("GTIN: SHIRT-RED-M"), {
      target: { value: "4006381333931" },
    });
    fireEvent.click(screen.getByRole("button", { name: en.productFeeds.saveMappings }));
    await waitFor(() =>
      expect(serviceMock.saveMappings).toHaveBeenCalledWith(
        "meta",
        [{ category_id: "cat-1", channel_category: "" }],
        [{ variant_id: "var-1", gtin: "4006381333931", mpn: "", condition: "" }],
      ),
    );
  });

  it("parses and formats additional targets", () => {
    expect(parseTargets("vn:vi:vnd, DE:de:EUR")).toEqual([
      { country: "VN", locale: "vi", currency: "VND" },
      { country: "DE", locale: "de", currency: "EUR" },
    ]);
    expect(formatTargets([{ country: "VN", locale: "vi", currency: "VND" }])).toBe("VN:vi:VND");
    expect(() => parseTargets("VN-vi")).toThrow();
  });

  it("has productFeeds copy in all five locales", () => {
    for (const locale of [en, viLocale, de, ja, zh]) {
      expect(locale.productFeeds.title).toBeTruthy();
      expect(locale.productFeeds.description).toBeTruthy();
      expect(Object.keys(locale.productFeeds).sort()).toEqual(Object.keys(en.productFeeds).sort());
    }
  });
});
