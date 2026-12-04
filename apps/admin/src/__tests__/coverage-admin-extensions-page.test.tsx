import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ExtensionsPage from "@/app/(dashboard)/extensions/page";
import { AdminApiError } from "@/services/api-errors";
import type { AffiliateLedgerRow, AffiliateReferrer, CatalogItem, ExtensionItem, ProFeedItem } from "@/services/extensions.service";

// Radix dialogs scroll the selected option into view; jsdom has no scrollIntoView.
if (!Element.prototype.scrollIntoView) {
  Element.prototype.scrollIntoView = () => {};
}

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
const fetchWithAuthMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/api", () => ({
  default: apiMock,
  fetchWithAuth: fetchWithAuthMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

const installedItem: ExtensionItem = {
  id: "siro/product-qa",
  version: "1.0.0",
  manifest_version: "1.0.0",
  state: "enabled",
  last_error: null,
  auto_update: false,
  capabilities: ["orders.read", "products.write"],
  permissions: ["orders:view"],
  migrations: [],
  routes: [],
  requires: { core: "^1.0" },
  admin_ui: null,
};

const affiliateItem: ExtensionItem = { ...installedItem, id: "siro/affiliate", state: "enabled" };

const baseItem: CatalogItem = {
  id: "siro/product-qa",
  type: "plugin",
  name: "Product Q&A",
  description: "Customer questions and moderated answers.",
  vendor: "Siro",
  edition: "free",
  status: "published",
  latest_version: "1.0.0",
  installed_version: "1.0.0",
  installed_state: "enabled",
  update_available: false,
  compatible: true,
  min_core: "^1.0",
  min_commerce: "^0.1",
  license_required: false,
  license_sku: null,
  license_status: "not_required",
  artifact_url: null,
  sha256: null,
  preview_url: null,
  changelog_url: null,
  changelog: "Maintenance release with search fixes.",
  installable: false,
  can_update: false,
  action_reason: null,
  tags: ["pdp", "support"],
};

const installableItem: CatalogItem = {
  ...baseItem,
  id: "siro/installable",
  name: "Installable Plugin",
  installed_version: null,
  installed_state: "available",
  installable: true,
};

const updatableItem: CatalogItem = {
  ...baseItem,
  id: "siro/updatable",
  name: "Updatable Plugin",
  latest_version: "1.1.0",
  update_available: true,
  can_update: true,
  changelog: "Fixes moderation and answer ordering.",
  tags: ["updates"],
};

const secondUpdatableItem: CatalogItem = { ...updatableItem, id: "siro/updatable-two", name: "Second Updatable" };

const disabledItem: CatalogItem = {
  ...baseItem,
  id: "siro/disabled-plugin",
  name: "Disabled Plugin",
  installed_state: "disabled",
};

const proItem: CatalogItem = {
  ...baseItem,
  id: "siro/affiliate-pro",
  name: "Affiliate Pro",
  type: "theme",
  edition: "pro",
  latest_version: "2.0.0",
  installed_version: null,
  installed_state: "available",
  update_available: false,
  license_required: true,
  license_sku: "SIRO-AFF-PRO",
  license_status: "missing",
  installable: false,
  can_update: false,
  tags: ["affiliate"],
};

const licenseOk = {
  ok: true,
  edition: "pro",
  reason: "valid",
  source: "storage",
  stored: true,
  extensions: ["siro/product-qa"],
  features: ["pro-feed", "affiliate"],
  license_id: "LIC-1",
  expires_at: "2027-01-01",
  grace_until: null,
};

const licenseEnv = { ...licenseOk, source: "env" };

function catalogBody(items: CatalogItem[]) {
  return body({ schema: "siro.ecosystem-catalog/1", generated_at: "2026-11-24T00:00:00Z", items });
}

function installApi(options: {
  extensions?: ExtensionItem[];
  catalog?: () => Promise<unknown>;
  updates?: () => Promise<unknown>;
  license?: unknown;
  proFeed?: () => Promise<unknown>;
  referrals?: AffiliateReferrer[];
  ledger?: AffiliateLedgerRow[];
} = {}) {
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/extensions") return body(options.extensions ?? [installedItem]);
    if (path === "/api/admin/extensions/license") return body(options.license ?? { ok: false, edition: "community", reason: "community", source: "none", stored: false, extensions: [], features: [], license_id: null, expires_at: null, grace_until: null });
    if (path === "/api/admin/ecosystem/catalog") return options.catalog ? options.catalog() : catalogBody([]);
    if (path === "/api/admin/ecosystem/updates") return options.updates ? options.updates() : body({ items: [] });
    if (path === "/api/admin/ecosystem/pro-feed") return options.proFeed ? options.proFeed() : body({ count: 0, items: [] });
    if (path === "/api/ext/siro/affiliate/referrals") return body(options.referrals ?? []);
    if (path === "/api/ext/siro/affiliate/ledger") return body(options.ledger ?? []);
    return body({});
  });
}

function renderPage() {
  return render(
    <I18nProvider>
      <ExtensionsPage />
    </I18nProvider>,
  );
}

function goToTab(name: string) {
  fireEvent.click(screen.getByRole("tab", { name }));
}

async function openCatalog() {
  await screen.findByText("siro/product-qa");
  goToTab("Catalog");
}

function deferred<T = unknown>() {
  let resolve!: (value: T) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<T>((res, rej) => { resolve = res; reject = rej; });
  return { promise, resolve, reject };
}

beforeEach(() => {
  vi.clearAllMocks();
  fetchWithAuthMock.mockReset();
  apiMock.post.mockResolvedValue({ data: { data: {} }, status: 200, headers: new Headers() });
  apiMock.delete.mockResolvedValue({ data: { data: {} }, status: 200, headers: new Headers() });
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
});

describe("extensions catalog status filters", () => {
  it("filters by installed, available, updates, active and inactive", async () => {
    installApi({ catalog: () => catalogBody([baseItem, installableItem, updatableItem, disabledItem, proItem]) });
    renderPage();
    await openCatalog();
    await screen.findByText("Product Q&A");

    const status = screen.getByLabelText("Catalog status") as HTMLSelectElement;
    fireEvent.change(status, { target: { value: "installed" } });
    expect(screen.getByText("Product Q&A")).toBeVisible();
    expect(screen.queryByText("Installable Plugin")).toBeNull();
    expect(screen.queryByText("Affiliate Pro")).toBeNull();

    fireEvent.change(status, { target: { value: "available" } });
    expect(screen.getByText("Installable Plugin")).toBeVisible();
    expect(screen.getByText("Affiliate Pro")).toBeVisible();
    expect(screen.queryByText("Product Q&A")).toBeNull();

    fireEvent.change(status, { target: { value: "updates" } });
    expect(screen.getByText("Updatable Plugin")).toBeVisible();
    expect(screen.queryByText("Product Q&A")).toBeNull();

    fireEvent.change(status, { target: { value: "active" } });
    expect(screen.getByText("Product Q&A")).toBeVisible();
    expect(screen.queryByText("Disabled Plugin")).toBeNull();

    fireEvent.change(status, { target: { value: "inactive" } });
    expect(screen.getByText("Disabled Plugin")).toBeVisible();
    expect(screen.getByText("Installable Plugin")).toBeVisible();
    expect(screen.queryByText("Product Q&A")).toBeNull();
  });
});

describe("extensions catalog errors and actions", () => {
  it("shows the generic error state when the catalog rejects with a non-error and retries", async () => {
    const gate = deferred();
    installApi({ catalog: () => gate.promise });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Catalog");
    gate.reject("boom");
    expect(await screen.findByText("Something went wrong")).toBeInTheDocument();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/ecosystem/catalog") return catalogBody([baseItem]);
      if (path === "/api/admin/extensions") return body([installedItem]);
      return body({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Product Q&A")).toBeInTheDocument();
  });

  it("installs and updates from the catalog cards", async () => {
    installApi({ catalog: () => catalogBody([installableItem, updatableItem]) });
    renderPage();
    await openCatalog();
    await screen.findByText("Installable Plugin");
    fireEvent.click(screen.getByRole("button", { name: "Install" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/install", { id: "siro/installable" }, expect.objectContaining({ idempotencyKey: expect.any(String) })));
    expect(await screen.findByText("siro/installable installed from catalog. Enable it when ready.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Update" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/update", { id: "siro/updatable" }, expect.objectContaining({ idempotencyKey: expect.any(String) })));
    expect(await screen.findByText("siro/updatable updated to the latest version.")).toBeInTheDocument();
  });

  it("installs and updates from the detail dialog", async () => {
    installApi({ catalog: () => catalogBody([installableItem, updatableItem]) });
    renderPage();
    await openCatalog();
    await screen.findByText("Installable Plugin");
    fireEvent.click(screen.getByRole("button", { name: "Installable Plugin" }));
    const dialog = await screen.findByRole("dialog", { name: "Installable Plugin" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Install" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/install", { id: "siro/installable" }, expect.any(Object)));
    fireEvent.click(await screen.findByRole("button", { name: "Updatable Plugin" }));
    const dialog2 = await screen.findByRole("dialog", { name: "Updatable Plugin" });
    fireEvent.click(within(dialog2).getByRole("button", { name: "Update" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/update", { id: "siro/updatable" }, expect.any(Object)));
  });

  it("ignores a second install while one is in flight", async () => {
    const gate = deferred();
    installApi({ catalog: () => catalogBody([installableItem, updatableItem]) });
    apiMock.post.mockReturnValue(gate.promise);
    renderPage();
    await openCatalog();
    await screen.findByText("Installable Plugin");
    fireEvent.click(screen.getByRole("button", { name: "Install" }));
    fireEvent.click(screen.getByRole("button", { name: "Update" }));
    expect(apiMock.post).toHaveBeenCalledTimes(1);
    gate.resolve({ data: { data: {} }, status: 200, headers: new Headers() });
    expect(await screen.findByText("siro/installable installed from catalog. Enable it when ready.")).toBeInTheDocument();
  });

  it.each([
    [403, "You do not have permission to perform this action."],
    [404, "The extension could not be found."],
    [409, "The extension changed. Refresh the list and try again."],
    [422, "The request was not accepted. Check the license or package details."],
    [429, "Too many requests. Please wait a moment and try again."],
    [500, "The service could not complete the request. Try again later."],
    [418, "The action could not be completed."],
  ])("surfaces the %s action error copy", async (status, copy) => {
    installApi({ catalog: () => catalogBody([installableItem]) });
    apiMock.post.mockRejectedValueOnce(new AdminApiError({ message: "denied", status }));
    renderPage();
    await openCatalog();
    await screen.findByText("Installable Plugin");
    fireEvent.click(screen.getByRole("button", { name: "Install" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(copy);
  });

  it("surfaces a status-less action error message", async () => {
    installApi({ catalog: () => catalogBody([installableItem]) });
    apiMock.post.mockRejectedValueOnce(new Error("network down"));
    renderPage();
    await openCatalog();
    await screen.findByText("Installable Plugin");
    fireEvent.click(screen.getByRole("button", { name: "Install" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("network down");
  });

  it("does not update state after the catalog tab unmounts mid-load", async () => {
    const gate = deferred();
    installApi({ catalog: () => gate.promise });
    const { unmount } = renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Catalog");
    unmount();
    gate.resolve({ data: { data: { items: [baseItem] } }, status: 200, headers: new Headers() });
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(document.body.textContent).toBe("");
  });
});

describe("extensions updates tab", () => {
  it("updates all eligible extensions and reports the count", async () => {
    installApi({ updates: () => body({ items: [updatableItem, secondUpdatableItem] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    expect(await screen.findByText("2 updates available.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Update all available" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    expect(await screen.findByText("Updated 2 extensions to the latest version.")).toBeInTheDocument();
  });

  it("reports partial bulk failures and keeps the failure list", async () => {
    installApi({ updates: () => body({ items: [updatableItem, secondUpdatableItem] }) });
    apiMock.post.mockRejectedValueOnce(new Error("first failed"));
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    fireEvent.click(await screen.findByRole("button", { name: "Update all available" }));
    expect(await screen.findByText("Updated 1 of 2 extensions.")).toBeInTheDocument();
    // The parent bumps refreshKey on mutation, so the updates tab reloads
    // asynchronously; the failure list only reappears once that reload
    // finishes, so wait for it instead of asserting synchronously.
    expect(await screen.findByRole("alert")).toHaveTextContent("Could not update: siro/updatable. Try again from the list below.");
  });

  it("updates from the updates-tab detail dialog", async () => {
    installApi({ updates: () => body({ items: [updatableItem] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    fireEvent.click(await screen.findByRole("button", { name: "Updatable Plugin" }));
    const dialog = await screen.findByRole("dialog", { name: "Updatable Plugin" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Update" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/update", { id: "siro/updatable" }, expect.any(Object)));
    expect(await screen.findByText("siro/updatable updated to the latest version.")).toBeInTheDocument();
  });

  it("shows the updates error state and retries", async () => {
    installApi({ updates: () => Promise.reject(new Error("updates down")) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    expect(await screen.findByText("Something went wrong")).toBeInTheDocument();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/ecosystem/updates") return body({ items: [] });
      if (path === "/api/admin/extensions") return body([installedItem]);
      return body({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Everything is up to date.")).toBeInTheDocument();
  });

  it("does not update state after the updates tab unmounts mid-load", async () => {
    const gate = deferred();
    installApi({ updates: () => gate.promise });
    const { unmount } = renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    unmount();
    gate.resolve({ data: { data: { items: [] } }, status: 200, headers: new Headers() });
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(document.body.textContent).toBe("");
  });
});

describe("extensions licenses tab", () => {
  it("reads a license file into the textarea and reports unreadable files", async () => {
    installApi({ license: licenseOk });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    expect(await screen.findByText("Valid")).toBeInTheDocument();
    expect(screen.getByText("Stored")).toBeInTheDocument();
    const input = screen.getByLabelText("License file") as HTMLInputElement;
    const file = { name: "license.json", text: () => Promise.resolve("{\"license\": true}") } as unknown as File;
    fireEvent.change(input, { target: { files: [file] } });
    await waitFor(() => expect(screen.getByLabelText("License JSON")).toHaveValue("{\"license\": true}"));
    expect(screen.getByText("license.json")).toBeInTheDocument();
    const badFile = { name: "broken.json", text: () => Promise.reject(new Error("read fail")) } as unknown as File;
    fireEvent.change(input, { target: { files: [badFile] } });
    expect(await screen.findByText("The selected license file could not be read.")).toBeInTheDocument();
  });

  it("rejects non-JSON license text before calling the API", async () => {
    installApi({ license: licenseOk });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    fireEvent.change(screen.getByLabelText("License JSON"), { target: { value: "not json" } });
    fireEvent.click(screen.getByRole("button", { name: "Import license" }));
    expect(await screen.findByText("License must be valid JSON. Paste the license document or choose a .json file.")).toBeInTheDocument();
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("imports a license and surfaces validation errors with details", async () => {
    installApi({ license: licenseOk });
    apiMock.post.mockRejectedValueOnce(new AdminApiError({
      message: "invalid",
      status: 422,
      kind: "validation",
      errors: { license: ["bad signature", "expired"] },
    } as never));
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    fireEvent.change(screen.getByLabelText("License JSON"), { target: { value: "{\"license\": true}" } });
    fireEvent.click(screen.getByRole("button", { name: "Import license" }));
    expect(await screen.findByText(/The license was not accepted.*bad signature expired/)).toBeInTheDocument();
  });

  it("imports a license and surfaces a plain rejection message", async () => {
    installApi({ license: licenseOk });
    apiMock.post.mockRejectedValueOnce(new AdminApiError({ message: "license rejected by server", status: 500 } as never));
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    fireEvent.change(screen.getByLabelText("License JSON"), { target: { value: "{\"license\": true}" } });
    fireEvent.click(screen.getByRole("button", { name: "Import license" }));
    expect(await screen.findByText("license rejected by server")).toBeInTheDocument();
  });

  it("imports a license successfully", async () => {
    installApi({ license: licenseOk });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    fireEvent.change(screen.getByLabelText("License JSON"), { target: { value: "{\"license\": true}" } });
    fireEvent.click(screen.getByRole("button", { name: "Import license" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/extensions/license/import", expect.anything(), expect.any(Object)));
    expect(await screen.findByText("License imported. Review the edition, status and expiry below.")).toBeInTheDocument();
  });

  it("removes a stored license after confirmation and cancels too", async () => {
    installApi({ license: licenseOk });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    fireEvent.click(await screen.findByRole("button", { name: "Remove license" }));
    const dialog = await screen.findByRole("dialog", { name: "Remove license" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(apiMock.delete).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Remove license" }));
    const dialog2 = await screen.findByRole("dialog", { name: "Remove license" });
    fireEvent.click(within(dialog2).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.delete).toHaveBeenCalledWith("/api/admin/extensions/license", expect.objectContaining({ idempotencyKey: expect.any(String) })));
    expect(await screen.findByText("License removed.")).toBeInTheDocument();
  });

  it("marks an env-managed license and disables removal", async () => {
    installApi({ license: licenseEnv });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    expect(await screen.findByText("Managed by environment")).toBeInTheDocument();
    expect(screen.getByText(/supplied by EXTENSION_LICENSE_FILE/)).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Remove license" })).toBeDisabled();
  });

  it("shows the SKU error state and retries", async () => {
    installApi({ license: licenseOk, catalog: () => Promise.reject(new Error("sku down")) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    const alerts = await screen.findAllByText("Something went wrong");
    expect(alerts.length).toBeGreaterThan(0);
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/ecosystem/catalog") return catalogBody([proItem]);
      return body({});
    });
    fireEvent.click(screen.getAllByRole("button", { name: "Try again" })[0]);
    expect(await screen.findByText("Affiliate Pro")).toBeInTheDocument();
  });

  it("renders pro feed rows with install, update and download actions", async () => {
    const feedItems: ProFeedItem[] = [
      { id: "siro/feed-plugin", type: "plugin", name: "Feed Plugin", latest_version: "1.2.0", installable: true, entitlement: "valid" },
      { id: "siro/feed-update", type: "plugin", name: "Feed Update", latest_version: "2.0.0", can_update: true, entitlement: "valid" },
      { id: "siro/feed-theme", type: "theme", name: "Feed Theme", latest_version: "3.0.0", entitlement: "valid", artifact: { available: true, filename: "feed-theme.zip", download_token: "tok-1", signed: true, size: 123 } },
      { id: "siro/feed-theme-nofile", type: "theme", name: "Feed Theme NoFile", latest_version: "1.0.0", entitlement: "grace", artifact: { available: true, filename: null, download_token: "tok-2", signed: false } },
    ];
    installApi({ license: licenseOk, proFeed: () => body({ count: 4, items: feedItems, generated_at: "2026-11-24T00:00:00Z" }) });
    fetchWithAuthMock.mockResolvedValue({ ok: true, blob: async () => new Blob(["zip"]) });
    // Assigned by the click spy below; the definite-assignment assertion keeps
    // the declared union type (an initializer would narrow it to null, since
    // TS cannot see assignments made inside the spy callback).
    let clickedLink!: HTMLAnchorElement | null;
    const createObjectURL = vi.fn((_blob: Blob) => "blob:theme");
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: vi.fn() });
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) { clickedLink = this; });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    expect(await screen.findByText(/Pro feed: 4 items/)).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Install Pro artifact" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/pro/install", { id: "siro/feed-plugin", version: "1.2.0" }, expect.any(Object)));
    expect(await screen.findByText("siro/feed-plugin installed from the Pro feed. Enable it when ready.")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Update Pro artifact" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/pro/update", { id: "siro/feed-update", version: "2.0.0" }, expect.any(Object)));
    expect(await screen.findByText("siro/feed-update updated from the Pro feed.")).toBeInTheDocument();

    const downloadButtons = screen.getAllByRole("button", { name: "Download theme" });
    fireEvent.click(downloadButtons[0]);
    await waitFor(() => expect(fetchWithAuthMock).toHaveBeenCalledWith("/api/admin/ecosystem/pro-artifacts/download", expect.objectContaining({ body: JSON.stringify({ token: "tok-1" }) })));
    if (!clickedLink) throw new Error("expected the theme download link to be clicked");
    expect(clickedLink.download).toBe("feed-theme.zip");
    expect(await screen.findByText("siro/feed-theme theme package downloaded.")).toBeInTheDocument();

    fireEvent.click(downloadButtons[1]);
    await waitFor(() => expect(fetchWithAuthMock).toHaveBeenCalledWith("/api/admin/ecosystem/pro-artifacts/download", expect.objectContaining({ body: JSON.stringify({ token: "tok-2" }) })));
    if (!clickedLink) throw new Error("expected the theme download link to be clicked");
    expect(clickedLink.download).toBe("siro-feed-theme-nofile-1.0.0.zip");
  });

  it("shows the pro feed forbidden and error states", async () => {
    installApi({ license: licenseOk, proFeed: () => Promise.reject(new AdminApiError({ message: "forbidden", status: 403 })) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    expect(await screen.findByText("Pro feed requires a valid license.")).toBeInTheDocument();
    cleanup();
    installApi({ license: licenseOk, proFeed: () => Promise.reject(new Error("feed down")) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Licenses");
    expect(await screen.findByText("The Pro feed could not be loaded.")).toBeInTheDocument();
  });
});

describe("extensions installed tab actions", () => {
  it("installs, enables, checks health and upgrades an extension", async () => {
    const disabled: ExtensionItem = { ...installedItem, id: "siro/disabled-one", state: "disabled" };
    installApi({ extensions: [installedItem, disabled] });
    apiMock.post.mockImplementation((path: string) => {
      if (path === "/api/admin/extensions/health") return body({ status: "ok", version: "1.0.0" });
      return body({});
    });
    renderPage();
    await screen.findByText("siro/product-qa");
    const rows = screen.getAllByRole("button", { name: "Install" });
    fireEvent.click(rows[0]);
    expect(await screen.findByText("siro/product-qa installed.")).toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: "Enable" })[1]);
    expect(await screen.findByText("siro/disabled-one enabled.")).toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: "Health" })[0]);
    expect(await screen.findByText(/siro\/product-qa: \{.*"status":"ok"/)).toBeInTheDocument();
    fireEvent.click(screen.getAllByRole("button", { name: "Upgrade" })[0]);
    expect(await screen.findByText("siro/product-qa upgraded.")).toBeInTheDocument();
  });

  it("disables after confirmation and cancels too", async () => {
    installApi({ extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("button", { name: "Disable" }));
    const dialog = await screen.findByRole("dialog", { name: "Disable extension" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/admin/extensions/disable", expect.anything(), expect.anything());
    fireEvent.click(screen.getByRole("button", { name: "Disable" }));
    const dialog2 = await screen.findByRole("dialog", { name: "Disable extension" });
    fireEvent.click(within(dialog2).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/extensions/disable", { id: "siro/product-qa" }, expect.any(Object)));
    expect(await screen.findByText("siro/product-qa disabled.")).toBeInTheDocument();
  });

  it("uninstalls with data removed when the checkbox is set", async () => {
    installApi({ extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");
    const removeData = screen.getByRole("checkbox", { name: /Remove data/i });
    fireEvent.click(removeData);
    fireEvent.click(screen.getByRole("button", { name: "Uninstall" }));
    const dialog = await screen.findByRole("dialog", { name: "Uninstall extension" });
    expect(dialog).toHaveTextContent("Extension data will be deleted.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/extensions/uninstall", { id: "siro/product-qa", remove_data: true }, expect.any(Object)));
    expect(await screen.findByText("siro/product-qa uninstalled with data removed.")).toBeInTheDocument();
  });

  it("uninstalls keeping data when the checkbox is clear", async () => {
    installApi({ extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("button", { name: "Uninstall" }));
    const dialog = await screen.findByRole("dialog", { name: "Uninstall extension" });
    expect(dialog).toHaveTextContent("Data is kept and routes unmount.");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/extensions/uninstall", { id: "siro/product-qa", remove_data: false }, expect.any(Object)));
    expect(await screen.findByText("siro/product-qa uninstalled (data kept).")).toBeInTheDocument();
  });

  it("ignores a second run while one is in flight", async () => {
    const gate = deferred();
    installApi({ extensions: [installedItem] });
    apiMock.post.mockReturnValue(gate.promise);
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("button", { name: "Install" }));
    fireEvent.click(screen.getByRole("button", { name: "Enable" }));
    expect(apiMock.post).toHaveBeenCalledTimes(1);
    gate.resolve({ data: { data: {} }, status: 200, headers: new Headers() });
    expect(await screen.findByText("siro/product-qa installed.")).toBeInTheDocument();
  });

  it("shows the installed error state and reloads on retry", async () => {
    installApi({ extensions: [installedItem] });
    apiMock.get.mockImplementationOnce((path: string) => {
      if (path === "/api/admin/extensions") return Promise.reject(new Error("list down"));
      return body({});
    });
    renderPage();
    expect(await screen.findByText("Something went wrong")).toBeInTheDocument();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/extensions") return body([installedItem]);
      return body({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("siro/product-qa")).toBeInTheDocument();
  });

  it("reports auto-update failures", async () => {
    installApi({ extensions: [installedItem] });
    apiMock.post.mockRejectedValueOnce(new Error("auto-update down"));
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("checkbox", { name: "Auto-update siro/product-qa" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/Auto-update for siro\/product-qa could not be updated/);
  });

  it("shows the update banner and jumps to the updates tab", async () => {
    installApi({ updates: () => body({ items: [updatableItem] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    expect(await screen.findByText("1 update available.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "View updates" }));
    expect(screen.getByRole("tab", { name: "Updates" })).toHaveAttribute("aria-selected", "true");
  });

  it("scrolls to the package installer from the upload shortcut", async () => {
    const scrollIntoView = vi.fn();
    Element.prototype.scrollIntoView = scrollIntoView;
    installApi();
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Catalog");
    fireEvent.click(screen.getByRole("button", { name: "Upload package" }));
    expect(screen.getByRole("tab", { name: "Installed" })).toHaveAttribute("aria-selected", "true");
    await waitFor(() => expect(scrollIntoView).toHaveBeenCalled());
  });
});

describe("extensions package install", () => {
  function packageSetup() {
    installApi();
    renderPage();
    return screen.findByText("siro/product-qa");
  }

  function choosePackage(file = new File(["zip"], "ext.zip", { type: "application/zip" })) {
    const input = screen.getByLabelText("Extension package zip") as HTMLInputElement;
    fireEvent.change(input, { target: { files: [file] } });
    return file;
  }

  function fetchJson(data: unknown, ok = true) {
    fetchWithAuthMock.mockResolvedValue({ ok, json: async () => ({ data }) });
  }

  it("verifies a package and reports errors", async () => {
    await packageSetup();
    choosePackage();
    fetchJson({ ok: true, errors: [], warnings: [], id: "siro/pkg", version: "1.0.0" });
    fireEvent.click(screen.getByRole("button", { name: "Verify" }));
    expect(await screen.findByText("Package siro/pkg 1.0.0 verified.")).toBeInTheDocument();
    expect(screen.getByText(/signed: no · files: 0/)).toBeInTheDocument();
    fetchJson({ ok: false, errors: ["missing manifest"], warnings: [], id: "siro/pkg", version: "1.0.0" });
    fireEvent.click(screen.getByRole("button", { name: "Verify" }));
    expect(await screen.findByText("Package has errors; fix them before installing.")).toBeInTheDocument();
    expect(screen.getByText("missing manifest")).toBeInTheDocument();
  });

  it("runs QIT and renders checks with details", async () => {
    await packageSetup();
    choosePackage();
    fetchJson({ ok: false, checks: [
      { name: "manifest", ok: true, details: [] },
      { name: "signatures", ok: false, details: ["unsigned file: index.php"] },
    ] });
    fireEvent.click(screen.getByRole("button", { name: "Run QIT" }));
    expect(await screen.findByText("QIT failed; fix the failing checks before installing.")).toBeInTheDocument();
    expect(screen.getByText("PASS manifest")).toBeInTheDocument();
    expect(screen.getByText("FAIL signatures")).toBeInTheDocument();
    expect(screen.getByText("unsigned file: index.php")).toBeInTheDocument();
  });

  it("installs a verified package with force and clears the form", async () => {
    await packageSetup();
    choosePackage();
    fetchJson({ ok: true, errors: [], warnings: [], id: "siro/pkg", version: "1.0.0" });
    fireEvent.click(screen.getByRole("button", { name: "Verify" }));
    expect(await screen.findByText("Package siro/pkg 1.0.0 verified.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("checkbox", { name: /replace existing/i }));
    fetchJson({ id: "siro/pkg", version: "1.0.0" });
    fireEvent.click(screen.getByRole("button", { name: "Install package" }));
    await waitFor(() => expect(fetchWithAuthMock).toHaveBeenCalledWith("/api/admin/extensions/package/install", expect.objectContaining({ method: "POST" })));
    const installCall = fetchWithAuthMock.mock.calls.find((call) => call[0] === "/api/admin/extensions/package/install");
    expect((installCall?.[1]?.body as FormData).get("force")).toBe("1");
    expect(await screen.findByText("Package siro/pkg 1.0.0 installed. Enable it below when ready.")).toBeInTheDocument();
  });

  it("swallows a package verification failure into the error state without a notice", async () => {
    await packageSetup();
    choosePackage();
    fetchWithAuthMock.mockResolvedValue({ ok: false, json: async () => ({ message: "bad zip" }) });
    fireEvent.click(screen.getByRole("button", { name: "Verify" }));
    await waitFor(() => expect(fetchWithAuthMock).toHaveBeenCalledWith("/api/admin/extensions/package/verify", expect.objectContaining({ method: "POST" })));
    // The failure is stored in the page error state (not rendered as a notice);
    // the controls return to idle with no success message.
    await waitFor(() => expect(screen.getByRole("button", { name: "Verify" })).toBeEnabled());
    expect(screen.queryByText(/verified/)).toBeNull();
  });

  it("ignores verify while busy", async () => {
    await packageSetup();
    choosePackage();
    const gate = deferred();
    fetchWithAuthMock.mockReturnValue(gate.promise);
    fireEvent.click(screen.getByRole("button", { name: "Verify" }));
    fireEvent.click(screen.getByRole("button", { name: "Verify" }));
    expect(fetchWithAuthMock).toHaveBeenCalledTimes(1);
    gate.resolve({ ok: true, json: async () => ({ data: { ok: true, errors: [], warnings: [], id: "siro/pkg", version: "1.0.0" } }) });
    expect(await screen.findByText("Package siro/pkg 1.0.0 verified.")).toBeInTheDocument();
  });
});

describe("extensions affiliate", () => {
  it("loads referrers and the ledger, and approves a payout", async () => {
    const referrers: AffiliateReferrer[] = [
      { id: "ref-1", code: "ALICE", customer_id: "c1", rate: 0.1, state: "active", created_at: "2026-01-01" },
    ];
    const ledger: AffiliateLedgerRow[] = [
      { id: "led-1", order_id: "ORD-1", code: "ALICE", amount_minor: 5000, currency: "USD", state: "pending", created_at: "2026-01-02" },
    ];
    installApi({ extensions: [installedItem, affiliateItem], referrals: referrers, ledger });
    renderPage();
    await screen.findByText("siro/product-qa");
    expect(await screen.findByText("Affiliate referrers (1)")).toBeInTheDocument();
    expect(screen.getByText("ALICE")).toBeInTheDocument();
    expect(screen.getByText("Commission ledger (1)")).toBeInTheDocument();
    expect(screen.getByText(/ORD-1 · ALICE/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Approve" }));
    const dialog = await screen.findByRole("dialog", { name: "Update payout" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/ext/siro/affiliate/ledger/payout", { ledger_id: "led-1", to: "approved" }, expect.any(Object)));
    expect(await screen.findByText("Payout led-1 → approved.")).toBeInTheDocument();
  });

  it("cancels a payout confirmation", async () => {
    const ledger: AffiliateLedgerRow[] = [
      { id: "led-1", order_id: "ORD-1", code: "ALICE", amount_minor: 5000, currency: "USD", state: "pending", created_at: "2026-01-02" },
    ];
    installApi({ extensions: [installedItem, affiliateItem], ledger });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(await screen.findByRole("button", { name: "Approve" }));
    const dialog = await screen.findByRole("dialog", { name: "Update payout" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/ext/siro/affiliate/ledger/payout", expect.anything(), expect.anything());
  });

  it("shows empty affiliate states when the affiliate is not enabled", async () => {
    installApi({ extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");
    expect(screen.queryByText(/Affiliate referrers/)).toBeNull();
    expect(screen.queryByText(/Commission ledger/)).toBeNull();
  });
});

describe("extensions page remaining lines", () => {
  it("falls back to the generic message when the catalog rejects with undefined", async () => {
    const gate = deferred();
    installApi({ catalog: () => gate.promise });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Catalog");
    gate.reject(undefined);
    // error is undefined, so the ApiState fallback calls messageOf(undefined),
    // which returns the generic "The request was not accepted." copy.
    expect(await screen.findByText("Something went wrong")).toBeInTheDocument();
  });

  it("closes the updates-tab detail dialog from its Close button", async () => {
    installApi({ updates: () => body({ items: [updatableItem] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    fireEvent.click(await screen.findByRole("button", { name: "Updatable Plugin" }));
    const dialog = await screen.findByRole("dialog", { name: "Updatable Plugin" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Close details" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Updatable Plugin" })).toBeNull());
  });

  it("installs from the updates-tab detail dialog when the item is installable", async () => {
    const installableUpdate: CatalogItem = { ...updatableItem, installable: true };
    installApi({ updates: () => body({ items: [installableUpdate] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    goToTab("Updates");
    fireEvent.click(await screen.findByRole("button", { name: "Updatable Plugin" }));
    const dialog = await screen.findByRole("dialog", { name: "Updatable Plugin" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Install" }));
    // The updates tab has no install action: its dialog Install routes to act(),
    // which updates the extension from the catalog.
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/ecosystem/update", { id: "siro/updatable" }, expect.any(Object)));
    expect(await screen.findByText("siro/updatable updated to the latest version.")).toBeInTheDocument();
  });
});
