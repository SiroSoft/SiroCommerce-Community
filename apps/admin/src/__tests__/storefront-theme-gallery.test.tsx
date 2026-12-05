import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import ThemeCatalogPage from "@/app/(dashboard)/storefront/themes/page";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import { storefrontThemeService, type EcosystemCatalogItem } from "@/services/storefront-theme.service";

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

const catalogResponse = (items: EcosystemCatalogItem[]) => ({
  data: { data: { schema: "siro.ecosystem-catalog/1", generated_at: "2026-11-24T00:00:00Z", items } },
});

function item(overrides: Partial<EcosystemCatalogItem> = {}): EcosystemCatalogItem {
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
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
});

describe("theme catalog gallery", () => {
  it("renders preview images, fallback tiles, and catalog badges in a gallery", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({
        id: "siro/aurora",
        name: "Aurora",
        preview_url: "https://cdn.example.com/aurora.jpg",
        latest_version: "1.2.0",
      }),
      item({
        id: "siro/atelier-noir",
        name: "Atelier Noir",
        edition: "pro",
        status: "planned",
        latest_version: "2.0.0",
        installed_version: "1.0.0",
        update_available: true,
        compatible: false,
        license_required: true,
        license_sku: "siro-theme-atelier-noir",
        license_status: "missing",
        preview_url: "https://ecommerce.sirophp.com/media/theme-previews/fashion.jpg",
      }),
      item({
        id: "siro/unsafe",
        name: "Unsafe",
        preview_url: "javascript:alert(1)",
        changelog_url: "javascript:alert(1)",
      }),
    ]));
    renderPage();

    const gallery = await screen.findByRole("list", { name: "Theme gallery" });
    expect(within(gallery).getByAltText("Aurora preview")).toHaveAttribute("src", "https://cdn.example.com/aurora.jpg");
    expect(within(gallery).getByAltText("Atelier Noir preview")).toHaveAttribute("src", "https://ecommerce.sirophp.com/media/theme-previews/fashion.jpg");
    expect(within(gallery).queryByAltText("Unsafe preview")).not.toBeInTheDocument();
    expect(within(gallery).getByTestId("theme-preview-fallback-siro/unsafe")).toBeInTheDocument();

    expect(within(gallery).getByText("Latest v1.2.0")).toBeInTheDocument();
    expect(within(gallery).getByText("Latest v2.0.0")).toBeInTheDocument();
    expect(within(gallery).getByText("Planned")).toBeInTheDocument();
    expect(within(gallery).getByText("License missing")).toBeInTheDocument();
    expect(within(gallery).getByText("Update available")).toBeInTheDocument();
    expect(within(gallery).getByText("Incompatible")).toBeInTheDocument();

    const previewLinks = within(gallery).getAllByRole("link", { name: /^preview/i });
    expect(previewLinks).toHaveLength(2);
    expect(previewLinks[0]).toHaveAttribute("href", "https://cdn.example.com/aurora.jpg");
    expect(previewLinks[1]).toHaveAttribute("href", "https://ecommerce.sirophp.com/media/theme-previews/fashion.jpg");

    const links = within(gallery).getAllByRole("link");
    expect(links.some((link) => link.getAttribute("href")?.startsWith("javascript:"))).toBe(false);
  });

  it("filters by status, summarizes active filters, and resets the gallery", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({ id: "siro/aurora", name: "Aurora", status: "published" }),
      item({ id: "siro/atelier-noir", name: "Atelier Noir", status: "planned" }),
      item({ id: "siro/legacy", name: "Legacy", status: "deprecated" }),
    ]));
    renderPage();

    const gallery = await screen.findByRole("list", { name: "Theme gallery" });
    expect(within(gallery).getAllByRole("listitem")).toHaveLength(3);

    const statusGroup = screen.getByRole("group", { name: "Status filter" });
    fireEvent.click(within(statusGroup).getByRole("button", { name: "Planned" }));

    expect(within(gallery).getByText("Atelier Noir")).toBeInTheDocument();
    expect(within(gallery).queryByText("Aurora")).not.toBeInTheDocument();
    expect(within(gallery).queryByText("Legacy")).not.toBeInTheDocument();
    expect(screen.getByText(/Showing 1 of 3 themes/)).toHaveTextContent("Status: Planned");

    fireEvent.click(screen.getByRole("button", { name: /reset filters/i }));
    expect(within(gallery).getAllByRole("listitem")).toHaveLength(3);
    expect(screen.getByText("Showing all 3 themes")).toBeInTheDocument();

    const editionGroup = screen.getByRole("group", { name: "Edition filter" });
    fireEvent.click(within(editionGroup).getByRole("button", { name: "Free" }));
    await waitFor(() => expect(api.get).toHaveBeenLastCalledWith("/api/admin/ecosystem/catalog", {
      params: { type: "theme", edition: "free" },
    }));
    expect(screen.getByText(/Edition: Free/)).toBeInTheDocument();
  });

  it("uses the bundled preview for core themes that have no catalog preview", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({ id: "siro/fashion", name: "Fashion", preview_url: null }),
    ]));
    renderPage();

    const gallery = await screen.findByRole("list", { name: "Theme gallery" });
    expect(within(gallery).getByAltText("Fashion preview")).toHaveAttribute("src", "https://ecommerce.sirophp.com/media/theme-previews/fashion.jpg");
    expect(within(gallery).getByRole("link", { name: /^preview/i })).toHaveAttribute("href", "https://ecommerce.sirophp.com/media/theme-previews/fashion.jpg");
  });

  it("applies and publishes a free core theme after confirmation", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({ id: "siro/fashion", name: "Fashion", preview_url: null }),
    ]));
    const configSpy = vi.spyOn(storefrontThemeService, "getConfig").mockResolvedValue({ version: 7 } as never);
    const applySpy = vi.spyOn(storefrontThemeService, "applyPreset").mockResolvedValue({ version: 8 } as never);
    const publishSpy = vi.spyOn(storefrontThemeService, "publish").mockResolvedValue({ version: 8 } as never);
    renderPage();

    await screen.findByRole("list", { name: "Theme gallery" });
    fireEvent.click(screen.getByRole("button", { name: "Apply theme" }));
    const dialog = await screen.findByRole("dialog", { name: "Apply theme" });
    expect(dialog).toHaveTextContent("Fashion");
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));

    await waitFor(() => expect(configSpy).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(applySpy).toHaveBeenCalledWith(7, "fashion", expect.any(String)));
    await waitFor(() => expect(publishSpy).toHaveBeenCalledWith(8, expect.any(String)));
    expect(await screen.findByText(/applied and published/)).toBeVisible();
  });

  it("imports a signed theme archive as a draft", async () => {
    api.get.mockResolvedValue(catalogResponse([item()]));
    const importSpy = vi.spyOn(storefrontThemeService, "importThemeArchive").mockResolvedValue({} as never);
    renderPage();
    await screen.findByRole("list", { name: "Theme gallery" });

    const file = new File(["zip"], "custom-theme.zip", { type: "application/zip" });
    fireEvent.change(screen.getByLabelText("Theme package zip"), { target: { files: [file] } });

    await waitFor(() => expect(importSpy).toHaveBeenCalledWith(file, undefined, expect.any(String)));
    const notice = (await screen.findByText(/imported as a draft/)).closest("p");
    expect(notice).not.toBeNull();
    expect(within(notice as HTMLElement).getByRole("link", { name: "Open theme builder" })).toHaveAttribute("href", "/storefront/theme");
    importSpy.mockRestore();
  });

  it("rejects non-zip theme packages before upload", async () => {
    api.get.mockResolvedValue(catalogResponse([item()]));
    const importSpy = vi.spyOn(storefrontThemeService, "importThemeArchive");
    renderPage();
    await screen.findByRole("list", { name: "Theme gallery" });

    const file = new File(["json"], "theme.json", { type: "application/json" });
    fireEvent.change(screen.getByLabelText("Theme package zip"), { target: { files: [file] } });

    expect(await screen.findByRole("alert")).toHaveTextContent("Choose a .zip theme package.");
    expect(importSpy).not.toHaveBeenCalled();
    importSpy.mockRestore();
  });

  it("shows a safe fallback action when a theme has no safe preview URL", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({ id: "siro/unsafe", name: "Unsafe", preview_url: "javascript:alert(1)" }),
      item({ id: "siro/missing", name: "Missing", preview_url: null }),
    ]));
    renderPage();

    const gallery = await screen.findByRole("list", { name: "Theme gallery" });
    expect(within(gallery).queryAllByRole("link", { name: /^preview/i })).toHaveLength(0);
    expect(within(gallery).getAllByText("Preview unavailable")).toHaveLength(2);
    expect(within(gallery).getByTestId("theme-preview-fallback-siro/unsafe")).toBeInTheDocument();
    expect(within(gallery).getByTestId("theme-preview-fallback-siro/missing")).toBeInTheDocument();
  });
});

describe("theme detail dialog", () => {
  it("opens a labelled modal with metadata, tags, changelog, and a safe preview link", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({
        id: "siro/atelier-noir",
        name: "Atelier Noir",
        description: "Editorial fashion theme.",
        edition: "pro",
        status: "planned",
        latest_version: "2.0.0",
        installed_version: "1.0.0",
        update_available: true,
        compatible: false,
        license_required: true,
        license_sku: "siro-theme-atelier-noir",
        license_status: "missing",
        preview_url: "https://cdn.example.com/atelier.jpg",
        changelog_url: "https://example.com/atelier-changelog",
        changelog: "Planned release.",
        tags: ["editorial", "fashion"],
      }),
    ]));
    renderPage();

    await screen.findByRole("list", { name: "Theme gallery" });
    fireEvent.click(screen.getByRole("button", { name: "Atelier Noir" }));

    const dialog = await screen.findByRole("dialog", { name: "Atelier Noir" });
    expect(dialog).toHaveAccessibleDescription("Editorial fashion theme.");
    expect(within(dialog).getByRole("button", { name: /close/i })).toBeInTheDocument();
    expect(within(dialog).getByText("Editorial fashion theme.")).toBeInTheDocument();
    expect(within(dialog).getByText("Planned")).toBeInTheDocument();
    expect(within(dialog).getByText("License missing")).toBeInTheDocument();
    expect(within(dialog).getByText("v2.0.0")).toBeInTheDocument();
    expect(within(dialog).getByText("v1.0.0")).toBeInTheDocument();
    expect(within(dialog).getByText("siro-theme-atelier-noir")).toBeInTheDocument();
    expect(within(dialog).getByText("editorial")).toBeInTheDocument();
    expect(within(dialog).getByText("fashion")).toBeInTheDocument();
    expect(within(dialog).getByText("Planned release.")).toBeInTheDocument();
    expect(within(dialog).getByRole("link", { name: /^preview/i })).toHaveAttribute("href", "https://cdn.example.com/atelier.jpg");
    expect(within(dialog).getByRole("link", { name: /open full changelog/i })).toHaveAttribute("href", "https://example.com/atelier-changelog");

    fireEvent.keyDown(document, { key: "Escape", code: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  });

  it("falls back safely in the dialog when no preview URL is available", async () => {
    api.get.mockResolvedValue(catalogResponse([
      item({ id: "siro/missing", name: "Missing", preview_url: null }),
    ]));
    renderPage();

    await screen.findByRole("list", { name: "Theme gallery" });
    fireEvent.click(screen.getByRole("button", { name: "Details" }));

    const dialog = await screen.findByRole("dialog", { name: "Missing" });
    expect(within(dialog).queryByRole("link", { name: /^preview/i })).not.toBeInTheDocument();
    expect(within(dialog).getByText("Preview unavailable")).toBeInTheDocument();
    expect(within(dialog).getByTestId("theme-preview-fallback-siro/missing")).toBeInTheDocument();
  });
});
