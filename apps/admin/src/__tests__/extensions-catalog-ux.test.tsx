import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ExtensionsPage from "@/app/(dashboard)/extensions/page";
import type { CatalogItem, ExtensionItem } from "@/services/extensions.service";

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

const updatableItem: CatalogItem = {
  ...baseItem,
  id: "siro/updatable",
  name: "Updatable Plugin",
  description: "Plugin with a pending update.",
  latest_version: "1.1.0",
  update_available: true,
  can_update: true,
  changelog: "Fixes moderation and answer ordering.",
  tags: ["updates"],
};

const secondUpdatableItem: CatalogItem = {
  ...updatableItem,
  id: "siro/updatable-two",
  name: "Second Updatable",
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

function catalogBody(items: CatalogItem[]) {
  return body({ schema: "siro.ecosystem-catalog/1", generated_at: "2026-11-24T00:00:00Z", items });
}

function installApi(options: {
  extensions?: ExtensionItem[];
  catalog?: () => Promise<unknown>;
  updates?: () => Promise<unknown>;
} = {}) {
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/extensions") return body(options.extensions ?? [installedItem]);
    if (path === "/api/admin/extensions/license") return body({ ok: false, edition: "community", reason: "community", source: "none", stored: false, extensions: [], features: [], license_id: null, expires_at: null, grace_until: null });
    if (path === "/api/admin/ecosystem/catalog") return options.catalog ? options.catalog() : catalogBody([]);
    if (path === "/api/admin/ecosystem/updates") return options.updates ? options.updates() : body({ items: [] });
    if (path === "/api/admin/ecosystem/pro-feed") return body({ count: 0, items: [] });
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

beforeEach(() => {
  vi.clearAllMocks();
  fetchWithAuthMock.mockReset();
  apiMock.post.mockResolvedValue({ data: { data: {} }, status: 200, headers: new Headers() });
  apiMock.delete.mockResolvedValue({ data: { data: {} }, status: 200, headers: new Headers() });
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("install from file shortcut", () => {
  it("returns to the installed tab and targets the package upload", async () => {
    installApi();
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("tab", { name: "Catalog" }));
    fireEvent.click(screen.getByRole("button", { name: "Upload package" }));

    expect(screen.getByRole("tab", { name: "Installed" })).toHaveAttribute("aria-selected", "true");
    expect(document.getElementById("extension-install-package")).toBeInTheDocument();
  });
});

describe("installed filters", () => {
  it("filters installed extensions by query and state", async () => {
    installApi({ extensions: [
      installedItem,
      { ...installedItem, id: "siro/disabled-plugin", state: "disabled" },
    ] });
    renderPage();
    await screen.findByText("siro/product-qa");
    expect(screen.getByText("siro/disabled-plugin")).toBeVisible();

    fireEvent.change(screen.getByLabelText("Installed extension state"), { target: { value: "disabled" } });
    expect(screen.queryByText("siro/product-qa")).toBeNull();
    expect(screen.getByText("siro/disabled-plugin")).toBeVisible();

    fireEvent.change(screen.getByLabelText("Installed extension state"), { target: { value: "all" } });
    fireEvent.change(screen.getByLabelText("Search installed extensions"), { target: { value: "product-qa" } });
    expect(screen.getByText("siro/product-qa")).toBeVisible();
    expect(screen.queryByText("siro/disabled-plugin")).toBeNull();
  });
});

describe("catalog filters", () => {
  it("summarises active filters, filters client-side by status, and resets", async () => {
    installApi({ catalog: () => catalogBody([baseItem, updatableItem]) });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("tab", { name: "Catalog" }));

    expect(await screen.findByText("Product Q&A")).toBeVisible();
    expect(screen.getByText("Updatable Plugin")).toBeVisible();

    fireEvent.change(screen.getByLabelText("Catalog status"), { target: { value: "updates" } });
    expect(await screen.findByText(/Active filters:/)).toBeVisible();
    expect(screen.getByText(/Status: Has update/)).toBeVisible();
    expect(screen.getByText("Updatable Plugin")).toBeVisible();
    expect(screen.queryByText("Product Q&A")).toBeNull();

    fireEvent.click(screen.getByRole("button", { name: "Reset filters" }));
    expect(await screen.findByText("Product Q&A")).toBeVisible();
    expect(screen.queryByText(/Active filters:/)).toBeNull();
    expect(apiMock.get).toHaveBeenLastCalledWith("/api/admin/ecosystem/catalog", { params: { type: "all", edition: "all" } });
  });
});

describe("plugin detail dialog", () => {
  it("opens an accessible dialog with description, changelog, metadata, tags and capabilities, then closes on Escape", async () => {
    installApi({ catalog: () => catalogBody([baseItem]), extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("tab", { name: "Catalog" }));

    fireEvent.click(await screen.findByRole("button", { name: "Product Q&A" }));

    const dialog = await screen.findByRole("dialog", { name: "Product Q&A" });
    expect(dialog).toBeVisible();
    const panel = within(dialog);
    expect(panel.getByText("Customer questions and moderated answers.")).toBeVisible();
    expect(panel.getByText("Maintenance release with search fixes.")).toBeVisible();
    expect(panel.getAllByText("License not required").length).toBeGreaterThan(0);
    expect(panel.getByText("pdp")).toBeVisible();
    expect(panel.getByText("orders.read")).toBeVisible();
    expect(panel.getByText("orders:view")).toBeVisible();
    expect(panel.getByText("core ^1.0")).toBeVisible();

    fireEvent.keyDown(dialog, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("shows the Pro license reason and no install/update actions when blocked", async () => {
    installApi({ catalog: () => catalogBody([proItem]) });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("tab", { name: "Catalog" }));

    fireEvent.click(await screen.findByRole("button", { name: "Affiliate Pro" }));
    const dialog = await screen.findByRole("dialog", { name: "Affiliate Pro" });
    expect(dialog).toBeVisible();
    const panel = within(dialog);
    expect(panel.getByRole("alert")).toHaveTextContent(/Pro license required/);
    expect(panel.queryByRole("button", { name: "Install" })).toBeNull();
    expect(panel.queryByRole("button", { name: "Update" })).toBeNull();
  });
});

describe("auto-update opt-in", () => {
  it("toggles auto-update through the dedicated endpoint and reflects the saved state", async () => {
    installApi({ extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");

    const toggle = screen.getByRole("checkbox", { name: "Auto-update siro/product-qa" });
    expect(toggle).not.toBeChecked();

    apiMock.post.mockResolvedValueOnce({ data: { data: { id: "siro/product-qa", auto_update: true } }, status: 200, headers: new Headers() });
    fireEvent.click(toggle);

    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/extensions/auto-update",
      { id: "siro/product-qa", enabled: true },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.getByRole("checkbox", { name: "Auto-update siro/product-qa" })).toBeChecked());
    expect(await screen.findByText("siro/product-qa auto-update enabled.")).toBeVisible();
  });

  it("keeps the switch unchanged and reports an error when saving fails", async () => {
    installApi({ extensions: [installedItem] });
    renderPage();
    await screen.findByText("siro/product-qa");

    apiMock.post.mockRejectedValueOnce(new Error("auto-update unavailable"));
    fireEvent.click(screen.getByRole("checkbox", { name: "Auto-update siro/product-qa" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(/Auto-update for siro\/product-qa could not be updated/);
    expect(screen.getByRole("checkbox", { name: "Auto-update siro/product-qa" })).not.toBeChecked();
  });
});

describe("update centre", () => {
  it("updates eligible items one at a time through the existing endpoint", async () => {
    installApi({ updates: () => body({ items: [updatableItem, secondUpdatableItem, proItem] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("tab", { name: "Updates" }));

    expect(await screen.findByText("Update center")).toBeVisible();
    expect(screen.getAllByText(/2 updates available/).length).toBeGreaterThan(0);

    fireEvent.click(screen.getByRole("button", { name: "Update all available" }));

    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/ecosystem/update",
      { id: "siro/updatable" },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/ecosystem/update",
      { id: "siro/updatable-two" },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    expect(await screen.findByText(/Updated 2 extensions/)).toBeVisible();
    expect(apiMock.post.mock.calls.filter(([path]) => path === "/api/admin/ecosystem/update")).toHaveLength(2);
  });

  it("reports a safe partial failure without leaking server detail", async () => {
    apiMock.post.mockRejectedValueOnce(new Error("internal /storage/secret/path"));
    installApi({ updates: () => body({ items: [updatableItem, secondUpdatableItem] }) });
    renderPage();
    await screen.findByText("siro/product-qa");
    fireEvent.click(screen.getByRole("tab", { name: "Updates" }));

    fireEvent.click(await screen.findByRole("button", { name: "Update all available" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(/Could not update: siro\/updatable/);
    expect(screen.getByRole("alert")).not.toHaveTextContent(/storage\/secret/);
    expect(await screen.findByText(/Updated 1 of 2 extension/)).toBeVisible();
  });
});
