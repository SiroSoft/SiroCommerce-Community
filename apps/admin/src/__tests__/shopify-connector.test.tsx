import "@testing-library/jest-dom/vitest";
import { cleanup, configure, fireEvent, render, screen, waitFor } from "@testing-library/react";

configure({ asyncUtilTimeout: 15000 });
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ShopifyConnectorPage from "@/app/(dashboard)/shopify-connector/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  accounts: vi.fn(),
  createAccount: vi.fn(),
  updateAccount: vi.fn(),
  deleteAccount: vi.fn(),
  testConnection: vi.fn(),
  registerWebhooks: vi.fn(),
  health: vi.fn(),
  syncLog: vi.fn(),
  jobs: vi.fn(),
  retryJob: vi.fn(),
  mappings: vi.fn(),
  categoryMappings: vi.fn(),
  saveCategoryMapping: vi.fn(),
  orderImports: vi.fn(),
  enqueueSync: vi.fn(),
  processQueue: vi.fn(),
  simulateOrder: vi.fn(),
  pushFulfillment: vi.fn(),
}));
vi.mock("@/services/shopify-connector.service", async (importOriginal) => {
  const original =
    await importOriginal<typeof import("@/services/shopify-connector.service")>();
  return { ...original, shopifyConnectorService: serviceMock };
});

const account = {
  id: "acct-1",
  channel: "shopify",
  store_id: "default",
  channel_id: "web",
  name: "Fake store",
  provider: "fake",
  sandbox: true,
  shop_domain: "demo-store.myshopify.com",
  access_token: "••••1234",
  has_access_token: true,
  webhook_secret: "••••9876",
  has_webhook_secret: true,
  api_version: "2025-10",
  currency: "USD",
  locale: "en",
  remote_location_id: "gid://shopify/Location/1001",
  inventory_buffer: 2,
  enabled: true,
  sync_products: true,
  sync_inventory: true,
  sync_orders: true,
  publish_products: false,
  status: "connected",
  last_error: "",
  consecutive_failures: 0,
  rate_budget_per_min: 60,
  circuit_open: false,
  circuit_open_until: null,
  last_sync_at: "2026-12-08 10:00:00",
  last_order_pull_at: null,
  created_at: "2026-12-08 09:00:00",
  updated_at: "2026-12-08 10:00:00",
};

function renderPage() {
  return render(
    <I18nProvider>
      <ShopifyConnectorPage />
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
  serviceMock.accounts.mockResolvedValue([account]);
  serviceMock.updateAccount.mockResolvedValue(account);
  serviceMock.createAccount.mockResolvedValue(account);
  serviceMock.health.mockResolvedValue({
    account,
    jobs: { done: 3, queued: 1 },
    mappings: { linked: 4 },
    order_imports: { imported: 2, oversell_hold: 1 },
    recent_errors: [],
  });
  serviceMock.syncLog.mockResolvedValue([
    {
      id: "log-1",
      direction: "push",
      entity_type: "product",
      entity_id: "prod-1",
      remote_id: "gid://shopify/Product/1",
      action: "product.push",
      status: "success",
      message: "Product pushed",
      created_at: "2026-12-08 10:00:00",
    },
  ]);
  serviceMock.jobs.mockResolvedValue([
    {
      id: "job-1",
      type: "product_push",
      entity_type: "product",
      entity_id: "prod-1",
      status: "dead",
      attempts: 5,
      last_error: "Shopify exploded",
      next_run_at: null,
      created_at: "2026-12-08 10:00:00",
    },
  ]);
  serviceMock.mappings.mockResolvedValue([
    {
      id: "map-1",
      entity_type: "variant",
      local_id: "var-1",
      remote_id: "gid://shopify/ProductVariant/1",
      sku: "WIDGET-1",
      state: "linked",
      last_error: "",
      last_synced_at: "2026-12-08 10:00:00",
      updated_at: "2026-12-08 10:00:00",
    },
  ]);
  serviceMock.categoryMappings.mockResolvedValue([
    { id: "cat-1", name: "Shoes", slug: "shoes", shopify_product_type: "" },
  ]);
  serviceMock.orderImports.mockResolvedValue([
    {
      id: "imp-1",
      remote_order_id: "gid://shopify/Order/5001",
      remote_order_number: "#5001",
      local_order_id: "ord-1",
      state: "oversell_hold",
      currency: "USD",
      grand_total_minor: 2717,
      last_error: "Stock could not be reserved",
      created_at: "2026-12-08 10:00:00",
    },
  ]);
  serviceMock.testConnection.mockResolvedValue({
    connected: true,
    sandbox: true,
    shop_name: "Fake Shopify Store",
    currency: "USD",
    location_id: "gid://shopify/Location/1001",
    account,
  });
  serviceMock.processQueue.mockResolvedValue({ processed: 1, done: 1, retried: 0, dead: 0 });
  serviceMock.simulateOrder.mockResolvedValue({ state: "imported", local_order_id: "ord-2" });
  serviceMock.enqueueSync.mockResolvedValue({ queued: true, job_id: "job-2" });
  serviceMock.retryJob.mockResolvedValue({ retried: true });
  serviceMock.saveCategoryMapping.mockResolvedValue({
    category_id: "cat-1",
    shopify_product_type: "Footwear",
    state: "linked",
  });
});

afterEach(() => {
  cleanup();
});

describe("Shopify connector admin", () => {
  it("renders account, sandbox warning, health, mappings, orders, jobs and log", async () => {
    renderPage();
    expect((await screen.findAllByText("demo-store.myshopify.com")).length).toBeGreaterThan(0);
    expect(screen.getByText(/Sandbox provider/)).toBeInTheDocument();
    expect(await screen.findByText("WIDGET-1")).toBeInTheDocument();
    expect(screen.getByText("#5001")).toBeInTheDocument();
    expect(screen.getByText("oversell_hold")).toBeInTheDocument();
    expect(screen.getByText("Product pushed")).toBeInTheDocument();
    expect(screen.getByText("Shopify exploded")).toBeInTheDocument();
    // Credentials are masked, never plaintext.
    expect(screen.queryByText(/shpat_/)).not.toBeInTheDocument();
  });

  it("tests connection, processes queue, simulates order and retries dead job", async () => {
    renderPage();
    await screen.findAllByText("demo-store.myshopify.com");
    fireEvent.click(screen.getByRole("button", { name: "Test connection" }));
    await waitFor(() => expect(serviceMock.testConnection).toHaveBeenCalledWith("acct-1"));

    fireEvent.click(screen.getByRole("button", { name: "Simulate sandbox order" }));
    await waitFor(() => expect(serviceMock.simulateOrder).toHaveBeenCalledWith("acct-1"));

    const processButtons = screen.getAllByRole("button", { name: "Process queue" });
    fireEvent.click(processButtons[0]);
    await waitFor(() => expect(serviceMock.processQueue).toHaveBeenCalled());

    fireEvent.click(await screen.findByRole("button", { name: "Retry" }));
    await waitFor(() => expect(serviceMock.retryJob).toHaveBeenCalledWith("acct-1", "job-1"));
  });

  it("saves a category mapping", async () => {
    renderPage();
    const input = await screen.findByLabelText("Shopify product type");
    fireEvent.change(input, { target: { value: "Footwear" } });
    await waitFor(() => expect(input).toHaveValue("Footwear"));
    fireEvent.click(screen.getByRole("button", { name: "Save mapping" }));
    await waitFor(() =>
      expect(serviceMock.saveCategoryMapping).toHaveBeenCalledWith("acct-1", "cat-1", "Footwear"),
    );
  });

  it("has i18n parity for shopifyConnector keys in all 5 locales", () => {
    const enKeys = Object.keys(en.shopifyConnector).sort();
    for (const locale of [viLocale, de, ja, zh]) {
      expect(Object.keys(locale.shopifyConnector).sort()).toEqual(enKeys);
      for (const value of Object.values(locale.shopifyConnector)) {
        expect(value.length).toBeGreaterThan(0);
      }
    }
  });
});
