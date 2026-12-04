import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import ThemeCatalogPage from "@/app/(dashboard)/storefront/themes/page";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import type { EcosystemCatalogItem } from "@/services/storefront-theme.service";

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() },
}));

vi.mock("@/services/api", () => ({
  default: api,
  fetchWithAuth: vi.fn(),
}));

const authState = vi.hoisted(() => ({
  user: { role: "admin" } as { role?: string; permissions?: string[] } | null,
  logout: vi.fn(),
}));

vi.mock("@/hooks/use-auth", () => ({
  useAuth: () => ({ user: authState.user, logout: authState.logout }),
}));

vi.mock("@/services/extensions.service", () => ({
  extensionsService: { views: vi.fn().mockResolvedValue([]) },
}));

vi.mock("next/navigation", () => ({
  usePathname: () => "/",
}));

vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

type CatalogItem = EcosystemCatalogItem;

const catalogResponse = (items: CatalogItem[]) => ({
  data: { data: { schema: "siro.ecosystem-catalog/1", generated_at: "2026-11-24T00:00:00Z", items } },
});

const updatesResponse = (items: CatalogItem[]) => ({ data: { data: { items } } });

function item(overrides: Partial<CatalogItem> = {}): CatalogItem {
  return {
    id: "siro/aurora",
    type: "theme",
    name: "Aurora",
    description: "Editorial theme for mixed catalogs.",
    vendor: "Siro",
    edition: "free",
    status: "published",
    latest_version: "1.0.0",
    installed_version: null,
    installed_state: "available",
    update_available: false,
    compatible: true,
    min_core: "^1.0",
    min_commerce: "^0.1",
    license_required: false,
    license_sku: null,
    license_status: "not_required",
    artifact_url: null,
    sha256: null,
    preview_url: "/themes/aurora/preview",
    changelog_url: "https://example.com/changelog",
    changelog: "Initial theme release.",
    tags: ["editorial"],
    ...overrides,
  };
}

function renderPage() {
  return render(<I18nProvider><ThemeCatalogPage /></I18nProvider>);
}

beforeEach(() => {
  api.get.mockReset();
  authState.user = { role: "admin" };
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  api.get.mockImplementation((path: string) => {
    if (path === "/api/admin/ecosystem/updates") return Promise.resolve(updatesResponse([]));
    return Promise.resolve(catalogResponse([item()]));
  });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
});

describe("storefront theme catalog page gaps", () => {
  it("retries the catalog request after a failure", async () => {
    api.get.mockRejectedValueOnce(new Error("Catalog unavailable"));
    renderPage();
    expect(await screen.findByRole("alert")).toHaveTextContent("Unable to load theme catalog");
    fireEvent.click(screen.getByRole("button", { name: /try again/i }));
    expect(await screen.findByText("Aurora")).toBeInTheDocument();
  });

  it("shows the updates error state and retries it", async () => {
    api.get.mockImplementation((path: string) => {
      if (path === "/api/admin/ecosystem/updates") return Promise.reject(new Error("Updates unavailable"));
      return Promise.resolve(catalogResponse([]));
    });
    renderPage();
    await screen.findByText("No theme packages");
    fireEvent.click(screen.getByRole("tab", { name: "Updates" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Unable to load theme updates");
    api.get.mockImplementation((path: string) => {
      if (path === "/api/admin/ecosystem/updates") {
        return Promise.resolve(updatesResponse([
          item({ id: "siro/noir", name: "Noir", type: "theme", update_available: true, latest_version: "2.0.0", installed_version: "1.0.0" }),
        ]));
      }
      return Promise.resolve(catalogResponse([]));
    });
    fireEvent.click(screen.getByRole("button", { name: /try again/i }));
    const panel = await screen.findByRole("tabpanel", { name: "Updates" });
    expect(await within(panel).findByText("Noir")).toBeInTheDocument();
  });

  it("opens the theme detail dialog and closes it", async () => {
    renderPage();
    await screen.findByText("Aurora");
    fireEvent.click(screen.getByRole("button", { name: "Aurora" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByText("Aurora")).toBeInTheDocument();
    fireEvent.keyDown(dialog, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
  });

  it("moves between tabs with ArrowRight, ArrowLeft, Home and End", async () => {
    renderPage();
    await screen.findByText("Aurora");
    const catalogTab = screen.getByRole("tab", { name: "Catalog" });
    const updatesTab = screen.getByRole("tab", { name: "Updates" });
    const tablist = catalogTab.closest("[role='tablist']") as HTMLElement;

    catalogTab.focus();
    fireEvent.keyDown(tablist, { key: "ArrowRight" });
    expect(updatesTab).toHaveAttribute("aria-selected", "true");
    expect(document.activeElement).toBe(updatesTab);

    fireEvent.keyDown(tablist, { key: "ArrowLeft" });
    expect(catalogTab).toHaveAttribute("aria-selected", "true");
    expect(document.activeElement).toBe(catalogTab);

    fireEvent.keyDown(tablist, { key: "End" });
    expect(updatesTab).toHaveAttribute("aria-selected", "true");
    fireEvent.keyDown(tablist, { key: "Home" });
    expect(catalogTab).toHaveAttribute("aria-selected", "true");

    fireEvent.keyDown(tablist, { key: "Enter" });
    expect(catalogTab).toHaveAttribute("aria-selected", "true");
  });
});
