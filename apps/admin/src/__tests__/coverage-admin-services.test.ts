import "@testing-library/jest-dom/vitest";
import { describe, expect, it, vi, beforeEach } from "vitest";
import { ApiClientError } from "@sirocommerce/api-client";
import { gdprRequestsService } from "@/services/gdpr-requests.service";
import { customersService } from "@/services/customers.service";
import { ordersService } from "@/services/orders.service";
import { productsService } from "@/services/products.service";
import { cmsService } from "@/services/cms.service";
import { categoriesService } from "@/services/categories.service";
import { tagsService } from "@/services/tags.service";
import { postsService } from "@/services/posts.service";
import { flashSaleService } from "@/services/flash-sale.service";
import { savedFiltersService } from "@/services/saved-filters.service";
import { subscriptionsService } from "@/services/subscriptions.service";
import { vendorsService } from "@/services/vendors.service";
import { extensionsService } from "@/services/extensions.service";
import { storefrontThemeService } from "@/services/storefront-theme.service";
import { downloadCsv, csvCell } from "@/lib/csv";
import { formatDate, formatMinor, toMinor, fromMinor, formatRelativeTime } from "@/lib/utils";
import { isApiClientError } from "@/services/api-errors";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
const fetchWithAuthMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/api", () => ({
  default: apiMock,
  fetchWithAuth: fetchWithAuthMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("@/services/merchant.service", () => ({
  merchantService: {},
  idempotencyKey: () => "test-key-1",
}));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockImplementation(() => body({}));
  apiMock.post.mockImplementation(() => body({}));
  apiMock.put.mockImplementation(() => body({}));
  apiMock.delete.mockResolvedValue({ data: {}, status: 200, headers: new Headers() });
  fetchWithAuthMock.mockResolvedValue({
    ok: true,
    status: 200,
    headers: new Headers({ "Content-Disposition": 'attachment; filename="theme-v1.zip"' }),
    blob: async () => new Blob(["zip"]),
    json: async () => ({ data: { draft: { key: "editorial" } } }),
  });
});

describe("gdpr-requests.service", () => {
  it("calls every GDPR endpoint with the right paths and payloads", async () => {
    await expect(gdprRequestsService.overview()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/ext/siro/gdpr-requests/admin/overview");
    await expect(gdprRequestsService.list()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/ext/siro/gdpr-requests/admin/requests");
    await expect(gdprRequestsService.get("r 1")).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/ext/siro/gdpr-requests/admin/requests/r%201");
    await expect(gdprRequestsService.direct()).resolves.toEqual({});
    await expect(gdprRequestsService.settings()).resolves.toEqual({});
    await expect(gdprRequestsService.updateSettings({ enabled: true })).resolves.toEqual({});
    expect(apiMock.put).toHaveBeenCalledWith(
      "/api/ext/siro/gdpr-requests/admin/settings",
      { enabled: true },
      { headers: { "Idempotency-Key": "test-key-1" } },
    );
    await expect(gdprRequestsService.dryRun("r1")).resolves.toEqual({});
    await expect(gdprRequestsService.approve("r1")).resolves.toEqual({});
    await expect(gdprRequestsService.reject("r1", "out of scope")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/ext/siro/gdpr-requests/admin/requests/r1/reject",
      { reason: "out of scope" },
      { headers: { "Idempotency-Key": "test-key-1" } },
    );
    await expect(gdprRequestsService.block("r1", "fraud")).resolves.toEqual({});
    await expect(gdprRequestsService.fulfil("r1", true)).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/ext/siro/gdpr-requests/admin/requests/r1/fulfil",
      { dry_run_confirmed: true },
      { headers: { "Idempotency-Key": "test-key-1" } },
    );
    await expect(gdprRequestsService.close("r1")).resolves.toEqual({});
  });
});

describe("customers.service remaining methods", () => {
  it("assigns a group, impersonates and manages groups", async () => {
    await expect(customersService.assignGroup("c1", "g1")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith("/api/admin/customers/c1/group", { group_id: "g1" });
    await expect(customersService.assignGroup("c1", null)).resolves.toEqual({});
    await expect(customersService.impersonate("c1")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith("/api/admin/customers/c1/impersonate", {});
    apiMock.get.mockResolvedValueOnce({ data: { data: [] }, status: 200, headers: new Headers() });
    await expect(customersService.listGroups("active")).resolves.toEqual([]);
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/customer-groups", { params: { state: "active" } });
    await expect(customersService.listGroups()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/customer-groups", { params: undefined });
    await expect(customersService.createGroup({ code: "vip", name: "VIP" })).resolves.toEqual({});
    await expect(customersService.updateGroup("g1", { name: "VIP 2" })).resolves.toEqual({});
    expect(apiMock.put).toHaveBeenCalledWith("/api/admin/customer-groups/g1", { name: "VIP 2" });
    await expect(customersService.archiveGroup("g1")).resolves.toEqual({});
  });
});

describe("orders.service remaining methods", () => {
  it("collects all pages, creates, reads admin detail, updates and deletes", async () => {
    apiMock.get
      .mockResolvedValueOnce({ data: { data: [{ id: "o1" }], meta: { last_page: 2, total: 2 } }, status: 200, headers: new Headers() })
      .mockResolvedValueOnce({ data: { data: [{ id: "o2" }], meta: { last_page: 2, total: 2 } }, status: 200, headers: new Headers() });
    await expect(ordersService.listAll()).resolves.toEqual([{ id: "o1" }, { id: "o2" }]);
    await expect(ordersService.create({} as never)).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith("/api/orders", {});
    await expect(ordersService.getAdmin("o1")).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/orders/o1");
    await expect(ordersService.update("o1", { admin_note: "hi" })).resolves.toEqual({});
    expect(apiMock.put).toHaveBeenCalledWith("/api/admin/orders/o1", { admin_note: "hi" });
    await expect(ordersService.delete("o1")).resolves.toBeUndefined();
    expect(apiMock.delete).toHaveBeenCalledWith("/api/orders/o1");
  });
});

describe("products.service remaining methods", () => {
  const product = { id: 1, name: "Widget", price: 1000, stock: 5 };

  it("collects all pages through list", async () => {
    apiMock.get.mockResolvedValueOnce({
      data: { data: [product], meta: { last_page: 1, total: 1 } },
      status: 200,
      headers: new Headers(),
    });
    const rows = await productsService.listAll();
    expect(rows).toHaveLength(1);
    expect(rows[0]?.name).toBe("Widget");
  });

  it("returns a valid product from get", async () => {
    apiMock.get.mockResolvedValueOnce({ data: { data: product }, status: 200, headers: new Headers() });
    const result = await productsService.get(1);
    expect(result?.name).toBe("Widget");
  });

  it("bulk-updates product ids as strings", async () => {
    await expect(productsService.bulkUpdate([1, "2"], { status: "active" }, "k-1")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/products/bulk",
      { ids: ["1", "2"], patch: { status: "active" } },
      { idempotencyKey: "k-1" },
    );
  });
});

describe("cms.service remaining methods", () => {
  it("publishes, restores, diffs, autosaves and merges", async () => {
    await expect(cmsService.publish("p1", "k-1")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith("/api/admin/pages/p1/publish", undefined, { idempotencyKey: "k-1" });
    await expect(cmsService.restore("p1", "r2", "k-1")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith("/api/admin/pages/p1/restore/r2", undefined, { idempotencyKey: "k-1" });
    await expect(cmsService.revisions("page", "p1")).resolves.toEqual({});
    await expect(cmsService.diff("page", "p1", "r1", "r2")).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/cms-revisions/page/p1/diff", { params: { from: "r1", to: "r2" } });
    await expect(cmsService.autosave("p1", { title: "T" }, "k-1")).resolves.toEqual({ data: {} });
    expect(apiMock.post).toHaveBeenCalledWith("/api/admin/pages/p1/autosave", { title: "T" }, { headers: { "Idempotency-Key": "k-1" } });
    await expect(cmsService.merge("p1", "r2", { title: "T" }, "k-1")).resolves.toEqual({ data: {} });
  });
});

describe("small catalog services", () => {
  it("reads a single category, tag and post", async () => {
    await expect(categoriesService.get(3)).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/categories/3");
    await expect(tagsService.get(4)).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/tags/4");
    await expect(postsService.get(5)).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/posts/5");
  });

  it("removes flash-sale items and member prices", async () => {
    await expect(flashSaleService.removeItem("s1", "i1")).resolves.toBeUndefined();
    expect(apiMock.delete).toHaveBeenCalledWith("/api/admin/flash-sales/s1/items/i1");
    await expect(flashSaleService.deleteMemberPrice("m1")).resolves.toBeUndefined();
    expect(apiMock.delete).toHaveBeenCalledWith("/api/admin/member-prices/m1");
  });

  it("saves and deletes saved filters", async () => {
    await expect(savedFiltersService.save({ name: "Mine", resource: "orders", filters: {} })).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith("/api/v2/admin/saved-filters", { name: "Mine", resource: "orders", filters: {} });
    await expect(savedFiltersService.delete("f1")).resolves.toBeUndefined();
    expect(apiMock.delete).toHaveBeenCalledWith("/api/v2/admin/saved-filters/f1");
  });

  it("updates a subscription plan", async () => {
    await expect(subscriptionsService.updatePlan("p1", { name: "Pro" } as never, "k-1")).resolves.toEqual({});
    expect(apiMock.put).toHaveBeenCalledWith("/api/v2/admin/subscription-plans/p1", { name: "Pro" }, { idempotencyKey: "k-1" });
  });

  it("reconciles payouts with and without dry run", async () => {
    await expect(vendorsService.reconcilePayouts("csv-data", "k-1")).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/vendor-payouts/reconcile",
      { csv: "csv-data", dry_run: false },
      { idempotencyKey: "k-1" },
    );
    await expect(vendorsService.reconcilePayouts("csv-data", "k-1", true)).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/vendor-payouts/reconcile",
      { csv: "csv-data", dry_run: true },
      { idempotencyKey: "k-1" },
    );
  });
});

describe("extensions.service remaining methods", () => {
  it("rejects non-object license payloads", async () => {
    await expect(extensionsService.importLicense("null")).rejects.toThrow("License must be a JSON object.");
    await expect(extensionsService.importLicense("[1,2]")).rejects.toThrow("License must be a JSON object.");
    await expect(extensionsService.importLicense('{"license":"x"}')).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/extensions/license/import",
      { license: { license: "x" } },
      { idempotencyKey: "test-key-1" },
    );
    expect(() => JSON.parse("{bad")).toThrow();
  });

  it("asks an extension assistant and validates the endpoint", async () => {
    await expect(extensionsService.assistantAsk("siro/x", "assistant/ask", { question: "hi" })).resolves.toEqual({});
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/ext/siro/x/assistant/ask",
      { question: "hi" },
      { idempotencyKey: "test-key-1" },
    );
    await expect(extensionsService.assistantAsk("siro/x", "", { question: "hi" })).rejects.toThrow("Assistant endpoint is invalid.");
    await expect(extensionsService.assistantAsk("siro/x", "../secret", { question: "hi" })).rejects.toThrow("Assistant endpoint is invalid.");
    await expect(extensionsService.assistantAsk("siro/x", "https://evil.test/x", { question: "hi" })).rejects.toThrow("Assistant endpoint is invalid.");
  });
});

describe("storefront-theme.service remaining methods", () => {
  it("lists themes, presets and revisions", async () => {
    await expect(storefrontThemeService.themes()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/storefront/themes");
    await expect(storefrontThemeService.presets()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/storefront/vertical-presets");
    await expect(storefrontThemeService.revisions()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/storefront/config/revisions");
  });

  it("exports the config and imports with or without an expected version", async () => {
    await expect(storefrontThemeService.exportConfig()).resolves.toEqual({});
    expect(apiMock.get).toHaveBeenCalledWith("/api/admin/storefront/config/export");
    apiMock.post.mockResolvedValueOnce({ data: { data: { key: "editorial" } }, status: 200, headers: new Headers() });
    await expect(storefrontThemeService.importConfig({ key: "editorial" }, undefined, "k")).resolves.toEqual({ key: "editorial" });
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/storefront/config/import",
      { config: { key: "editorial" } },
      { headers: { "Idempotency-Key": "k" } },
    );
    apiMock.post.mockResolvedValueOnce({ data: { data: { key: "editorial" } }, status: 200, headers: new Headers() });
    await expect(storefrontThemeService.importConfig({ key: "editorial" }, 3, "k")).resolves.toEqual({ key: "editorial" });
    expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/storefront/config/import",
      { config: { key: "editorial" }, expected_version: 3 },
      { headers: { "Idempotency-Key": "k" } },
    );
  });

  it("exports a theme archive with the server filename and falls back without one", async () => {
    const result = await storefrontThemeService.exportThemeArchive();
    expect(result.filename).toBe("theme-v1.zip");
    expect(result.blob).toBeInstanceOf(Blob);
    fetchWithAuthMock.mockResolvedValueOnce({
      ok: true,
      status: 200,
      headers: new Headers(),
      blob: async () => new Blob(["zip"]),
      json: async () => ({}),
    });
    const fallback = await storefrontThemeService.exportThemeArchive();
    expect(fallback.filename).toBe("siro-theme.zip");
    fetchWithAuthMock.mockResolvedValueOnce({
      ok: false,
      status: 500,
      headers: new Headers(),
      blob: async () => new Blob([]),
      json: async () => ({ message: "export blew up" }),
    });
    await expect(storefrontThemeService.exportThemeArchive()).rejects.toThrow("Theme archive export failed");
  });

  it("imports a theme archive with or without an expected version and reports failures", async () => {
    const file = new File(["zip"], "theme.zip", { type: "application/zip" });
    await expect(storefrontThemeService.importThemeArchive(file, undefined, "k")).resolves.toEqual({ key: "editorial" });
    expect(fetchWithAuthMock).toHaveBeenCalledWith(
      "/api/admin/storefront/config/import-theme-archive",
      expect.objectContaining({ method: "POST", headers: { "Idempotency-Key": "k" } }),
    );
    await expect(storefrontThemeService.importThemeArchive(file, 2, "k")).resolves.toEqual({ key: "editorial" });
    fetchWithAuthMock.mockResolvedValueOnce({
      ok: false,
      status: 422,
      headers: new Headers(),
      blob: async () => new Blob([]),
      json: async () => ({ message: "bad archive" }),
    });
    await expect(storefrontThemeService.importThemeArchive(file, 2, "k")).rejects.toThrow("bad archive");
    fetchWithAuthMock.mockResolvedValueOnce({
      ok: false,
      status: 422,
      headers: new Headers(),
      blob: async () => new Blob([]),
      json: async () => { throw new Error("no json"); },
    });
    await expect(storefrontThemeService.importThemeArchive(file, 2, "k")).rejects.toThrow("Theme archive import failed");
  });
});

describe("lib/csv downloadCsv", () => {
  it("downloads a UTF-8 CSV through a temporary anchor", () => {
    const createObjectURL = vi.fn((_blob: Blob) => "blob:csv");
    const revokeObjectURL = vi.fn();
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
    const click = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => {});
    downloadCsv("orders.csv", [["a", 'b"c'], ["x,y", "plain"]]);
    expect(createObjectURL).toHaveBeenCalledTimes(1);
    const blob = createObjectURL.mock.calls[0][0] as Blob;
    expect(blob.type).toBe("text/csv;charset=utf-8;");
    expect(click).toHaveBeenCalledTimes(1);
    expect(revokeObjectURL).toHaveBeenCalledWith("blob:csv");
    // csvCell quoting used by the download path.
    expect(csvCell('a"b')).toBe('"a""b"');
    expect(csvCell("a,b")).toBe('"a,b"');
    expect(csvCell(null)).toBe("");
    vi.restoreAllMocks();
  });
});

describe("lib/utils edge cases", () => {
  it("formatDate returns empty when the date value throws", () => {
    const evil = { valueOf: () => { throw new Error("boom"); } } as unknown as string;
    expect(formatDate(evil)).toBe("");
    expect(formatRelativeTime(evil as unknown as string)).toBe("");
  });

  it("falls back to 2 fraction digits for an invalid currency", () => {
    // "INVALID" is not a currency code: the fraction-digit lookup throws and
    // the catch falls back to 2 digits. formatMinor then still throws inside
    // formatCurrency, but toMinor/fromMinor return the 2-digit conversion.
    expect(() => formatMinor(100, "INVALID")).toThrow("Invalid currency code");
    expect(toMinor(1.5, "INVALID")).toBe(150);
    expect(fromMinor(150, "INVALID")).toBe(1.5);
  });

  it("formats a date more than a year ago as years", () => {
    const twoYearsAgo = new Date(Date.now() - 800 * 24 * 60 * 60 * 1000).toISOString();
    expect(formatRelativeTime(twoYearsAgo)).toBe("2 years ago");
  });
});

describe("api-errors isApiClientError", () => {
  it("identifies ApiClientError instances", () => {
    expect(isApiClientError(new ApiClientError(500, { message: "boom" }))).toBe(true);
    expect(isApiClientError(new Error("boom"))).toBe(false);
    expect(isApiClientError(null)).toBe(false);
  });
});
