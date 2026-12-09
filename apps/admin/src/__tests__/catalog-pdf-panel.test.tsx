import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const mocks = vi.hoisted(() => ({
  catalogPdfOptions: vi.fn(),
  catalogPdfGenerate: vi.fn(),
  catalogPdfSaveSettings: vi.fn(),
}));
vi.mock("@/services/extensions.service", () => ({ extensionsService: mocks }));

import { CatalogPdfPanel } from "@/components/catalog-pdf-panel";
import { I18nProvider } from "@/providers/i18n-provider";

const panel = {
  key: "generate",
  title: "Generate catalog PDF",
  type: "catalog-pdf" as const,
  endpoint: "admin/options",
  permission: "catalog-pdf:manage",
};

const settings = {
  enabled: true,
  title: "Spring catalog",
  subtitle: "",
  max_products: 500,
  include_price: true,
  include_sku: false,
  include_description: true,
  include_image: true,
  font_regular_path: "",
  font_bold_path: "",
};

function optionsPayload(totalProducts = 3) {
  return {
    locale: "en",
    currency: "USD",
    locales: ["en", "vi", "de", "ja", "zh"],
    currencies: ["VND", "USD", "EUR", "JPY", "CNY"],
    total_products: totalProducts,
    categories: [
      { id: "cat-1", parent_id: null, name: "Skin care", slug: "skin-care", product_count: 2 },
      { id: "cat-2", parent_id: "cat-1", name: "Sunscreen", slug: "sunscreen", product_count: 1 },
    ],
    settings,
  };
}

function renderPanel() {
  return render(
    <I18nProvider>
      <CatalogPdfPanel extensionId="siro/catalog-pdf" panel={panel} />
    </I18nProvider>,
  );
}

afterEach(() => {
  cleanup();
});

beforeEach(() => {
  mocks.catalogPdfOptions.mockReset();
  mocks.catalogPdfGenerate.mockReset();
  mocks.catalogPdfSaveSettings.mockReset();
  localStorage.clear();
});

describe("CatalogPdfPanel", () => {
  it("loads live options, seeds toggles from settings and generates a download", async () => {
    mocks.catalogPdfOptions.mockResolvedValue(optionsPayload());
    mocks.catalogPdfGenerate.mockResolvedValue({
      blob: new Blob(["%PDF-1.4"], { type: "application/pdf" }),
      filename: "catalog-en-usd-20261206-190000.pdf",
      products: 2,
      pages: 4,
      imagesEmbedded: 1,
      imagesFailed: 1,
      pricesUnavailable: 0,
      missingGlyphs: 0,
      truncated: false,
    });
    const createObjectURL = vi.fn(() => "blob:catalog");
    const revokeObjectURL = vi.fn();
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
    const click = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => undefined);

    renderPanel();
    expect(await screen.findByText("3 products available")).toBeTruthy();
    expect(screen.getByLabelText("Include price")).toHaveProperty("checked", true);
    expect(screen.getByLabelText("Include SKU")).toHaveProperty("checked", false);
    expect(screen.getByLabelText("Catalog title (optional)")).toHaveProperty("value", "Spring catalog");

    fireEvent.change(screen.getByLabelText("Category"), { target: { value: "cat-1" } });
    fireEvent.click(screen.getByText("Generate & download PDF"));

    await waitFor(() => expect(mocks.catalogPdfGenerate).toHaveBeenCalledWith(expect.objectContaining({
      category_id: "cat-1",
      locale: "en",
      currency: "USD",
      title: "Spring catalog",
      include_price: true,
      include_sku: false,
      include_description: true,
      include_image: true,
    })));
    expect(await screen.findByText(/catalog-en-usd-20261206-190000\.pdf — 2 products, 4 pages/)).toBeTruthy();
    expect(screen.getByText(/1 images embedded, 1 placeholders/)).toBeTruthy();
    expect(createObjectURL).toHaveBeenCalled();
    expect(click).toHaveBeenCalled();
    click.mockRestore();
  });

  it("reloads options when locale or currency changes and disables empty catalogs", async () => {
    mocks.catalogPdfOptions
      .mockResolvedValueOnce(optionsPayload())
      .mockResolvedValueOnce({ ...optionsPayload(0), locale: "vi", currency: "USD" })
      .mockResolvedValueOnce({ ...optionsPayload(5), locale: "vi", currency: "VND" });

    renderPanel();
    expect(await screen.findByText("3 products available")).toBeTruthy();

    fireEvent.change(screen.getByLabelText("Catalog locale"), { target: { value: "vi" } });
    await waitFor(() => expect(mocks.catalogPdfOptions).toHaveBeenCalledWith("vi", "USD"));
    expect(await screen.findByText(/No active products match/)).toBeTruthy();
    expect(screen.getByText("Generate & download PDF")).toHaveProperty("disabled", true);

    fireEvent.change(screen.getByLabelText("Catalog currency"), { target: { value: "VND" } });
    await waitFor(() => expect(mocks.catalogPdfOptions).toHaveBeenCalledWith("vi", "VND"));
    expect(await screen.findByText("5 products available")).toBeTruthy();
  });

  it("saves toggles as defaults and surfaces generate errors", async () => {
    mocks.catalogPdfOptions.mockResolvedValue(optionsPayload());
    mocks.catalogPdfSaveSettings.mockResolvedValue({ ...settings, include_image: false });
    mocks.catalogPdfGenerate.mockRejectedValue(new Error("No active products match this scope"));

    renderPanel();
    expect(await screen.findByText("3 products available")).toBeTruthy();

    fireEvent.click(screen.getByLabelText("Include image"));
    fireEvent.click(screen.getByText("Save as defaults"));
    await waitFor(() => expect(mocks.catalogPdfSaveSettings).toHaveBeenCalledWith(expect.objectContaining({
      include_image: false,
    })));
    expect(await screen.findByText("Defaults saved.")).toBeTruthy();

    fireEvent.click(screen.getByText("Generate & download PDF"));
    expect(await screen.findByText("Could not generate the catalog PDF.")).toBeTruthy();
  });

  it("ignores a stale stored locale/currency instead of wedging in error", async () => {
    localStorage.setItem("siro_locale", "fr");
    localStorage.setItem("siro_currency", "GBP");
    mocks.catalogPdfOptions.mockResolvedValue(optionsPayload());
    renderPanel();
    expect(await screen.findByText("3 products available")).toBeTruthy();
    expect(mocks.catalogPdfOptions).toHaveBeenCalledWith("en", "USD");
  });

  it("keeps scope selects usable in the error state", async () => {
    mocks.catalogPdfOptions
      .mockRejectedValueOnce(new Error("boom"))
      .mockResolvedValueOnce({ ...optionsPayload(5), locale: "vi", currency: "USD" });
    renderPanel();
    expect(await screen.findByText(/Could not load catalog options/)).toBeTruthy();
    fireEvent.change(screen.getByLabelText("Catalog locale"), { target: { value: "vi" } });
    expect(await screen.findByText("5 products available")).toBeTruthy();
  });

  it("lets a disabled catalog be re-enabled from the panel", async () => {
    const disabled = { ...optionsPayload(), settings: { ...settings, enabled: false } };
    mocks.catalogPdfOptions.mockResolvedValue(disabled);
    mocks.catalogPdfSaveSettings.mockResolvedValue({ ...settings, enabled: true });
    renderPanel();
    expect(await screen.findByText(/disabled for this store\/channel/)).toBeTruthy();
    expect(screen.getByText("Generate & download PDF")).toHaveProperty("disabled", true);
    fireEvent.click(screen.getByLabelText("Catalog PDF enabled"));
    fireEvent.click(screen.getByText("Save as defaults"));
    await waitFor(() => expect(mocks.catalogPdfSaveSettings).toHaveBeenCalledWith(
      expect.objectContaining({ enabled: true }),
    ));
    await waitFor(() => expect(screen.getByText("Generate & download PDF")).toHaveProperty("disabled", false));
  });

  it("disables generation for an empty selected category", async () => {
    const payload = optionsPayload();
    payload.categories.push({ id: "cat-empty", parent_id: null, name: "Empty", slug: "empty", product_count: 0 });
    mocks.catalogPdfOptions.mockResolvedValue(payload);
    renderPanel();
    expect(await screen.findByText("3 products available")).toBeTruthy();
    fireEvent.change(screen.getByLabelText("Category"), { target: { value: "cat-empty" } });
    expect(await screen.findByText(/No active products match/)).toBeTruthy();
    expect(screen.getByText("Generate & download PDF")).toHaveProperty("disabled", true);
  });

  it("renders German copy without English panel strings", async () => {
    localStorage.setItem("siro_locale", "de");
    localStorage.setItem("siro_currency", "EUR");
    mocks.catalogPdfOptions.mockResolvedValue({ ...optionsPayload(), locale: "de", currency: "EUR" });
    renderPanel();
    expect(await screen.findByText("Katalog-PDF erstellen")).toBeTruthy();
    expect(await screen.findByText("PDF erstellen & herunterladen")).toBeTruthy();
    expect(screen.queryByText("Generate catalog PDF")).toBeNull();
    expect(screen.queryByText("Generate & download PDF")).toBeNull();
    expect(screen.getByLabelText("Kurzbeschreibung anzeigen")).toBeTruthy();
  });
});
