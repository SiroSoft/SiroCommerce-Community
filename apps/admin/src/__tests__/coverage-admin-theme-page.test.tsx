import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";

// Radix Select scrolls the selected option into view; jsdom has no scrollIntoView.
if (!Element.prototype.scrollIntoView) {
  Element.prototype.scrollIntoView = () => {};
}
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import StorefrontThemePage, { Builder } from "@/app/(dashboard)/storefront/theme/page";
import {
  addHomepageSection,
  storefrontThemeService,
  type ThemeConfig,
  type VerticalPreset,
} from "@/services/storefront-theme.service";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";

const state = vi.hoisted(() => ({
  optionsData: [] as unknown,
  revisionsData: [] as unknown,
  themeState: {} as Record<string, unknown>,
  saveMutate: vi.fn(),
  previewMutate: vi.fn(),
  applyMutate: vi.fn(),
  publishMutate: vi.fn(),
  restoreMutate: vi.fn(),
}));

vi.mock("@/hooks/use-storefront-theme", () => ({
  useStorefrontTheme: () => state.themeState,
  useStorefrontThemeOptions: () => ({ data: state.optionsData, isLoading: false }),
  useStorefrontRevisions: () => ({ data: state.revisionsData }),
  useSaveStorefrontTheme: () => ({ mutate: state.saveMutate, isPending: false }),
  usePreviewStorefrontTheme: () => ({ mutate: state.previewMutate, isPending: false }),
  useApplyStorefrontPreset: () => ({ mutate: state.applyMutate, isPending: false }),
  usePublishStorefrontTheme: () => ({ mutate: state.publishMutate, isPending: false }),
  useRestoreStorefrontRevision: () => ({ mutate: state.restoreMutate, isPending: false }),
}));

const presets: VerticalPreset[] = [
  { key: "general", name: "General", version: "1.0.0" },
  { key: "fnb", name: "Food & Beverage", version: "1.0.0" },
];

function themeConfig(): ThemeConfig {
  return {
    scope: { store_id: "store-1", channel_id: "web", locale: "en", currency: "USD" },
    theme: {
      key: "editorial",
      version: "1.0.0",
      schema_version: 1,
      tokens: {
        colors: { ink: "#1E2420", muted: "#536057", paper: "#F5F5F0", surface: "#FFFEFA", accent: "#883C29", accent_dark: "#693021" },
        typography: { display: "editorial", body: "system", density: "comfortable" },
        shape: { radius: "soft", card: "bordered" },
      },
    },
    vertical: { key: "general", version: "1.0.0" },
    brand: { name: "SiroCommerce", wordmark: "siro/commerce", logo_url: null, favicon_url: null },
    navigation: { menu_key: "primary", items: [] },
    header: { announcement: true, layout: "standard", sticky: false },
    footer: { layout: "standard", show_help: true, show_policies: true, columns: [] },
    homepage: { sections: [] },
    presentation: { product_card_variant: "editorial", product_detail_variant: "editorial", purchase_variant: "standard" },
    purchase: { quote_mode: "required" },
    policies: { shipping_url: "/shipping", returns_url: "/returns", support_url: "/contact" },
    experiments: [],
    version: 1,
  };
}

function renderBuilder(config: ThemeConfig = themeConfig()) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><Builder config={config} /></QueryClientProvider>);
}

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider><StorefrontThemePage /></I18nProvider></QueryClientProvider>);
}

function fileInputs() {
  return Array.from(document.querySelectorAll('input[type="file"]')) as HTMLInputElement[];
}

// Field inputs have unlinked labels; reach them via the label's wrapper div.
function fieldInput(label: string) {
  return screen.getByText(label).closest("div")!.querySelector("input") as HTMLInputElement;
}

beforeEach(() => {
  state.optionsData = [[], presets];
  state.revisionsData = [];
  state.themeState = { isLoading: false, isError: false, data: themeConfig(), error: null, refetch: vi.fn() };
  for (const value of Object.values(state)) {
    if (typeof value === "function" && "mockReset" in value) (value as ReturnType<typeof vi.fn>).mockReset();
  }
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  delete (URL as unknown as { createObjectURL?: unknown }).createObjectURL;
  delete (URL as unknown as { revokeObjectURL?: unknown }).revokeObjectURL;
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
});

describe("storefront theme page coverage gaps", () => {
  it("shows revision diff field changes and the no-changes state", async () => {
    state.revisionsData = [
      { id: "r2", version: 2, action: "publish", created_at: "2026-01-02T00:00:00Z" },
      { id: "r1", version: 1, action: "restore", created_at: "2026-01-01T00:00:00Z" },
    ];
    const diffSpy = vi.spyOn(storefrontThemeService, "diff").mockResolvedValue({
      changes: [{ field: "brand.name", from: "Old", to: "New" }],
    } as never);
    renderBuilder();
    const compareTrigger = screen.getByText("Compare revision").closest("div")!.querySelector('button[role="combobox"]') as HTMLElement;
    fireEvent.click(compareTrigger);
    fireEvent.click(await screen.findByRole("option", { name: /v2 · publish/ }));
    expect(diffSpy).toHaveBeenCalledWith("r1", "r2");
    expect(await screen.findByText("brand.name")).toBeInTheDocument();
    expect(screen.getByText(/Old → New/)).toBeInTheDocument();
    // Selecting the oldest revision has no predecessor, so the diff is empty.
    fireEvent.click(compareTrigger);
    fireEvent.click(await screen.findByRole("option", { name: /v1 · restore/ }));
    expect(await screen.findByText("No field changes.")).toBeInTheDocument();
  });

  it("resets tokens to the saved preset values", async () => {
    renderBuilder();
    fireEvent.change(screen.getByLabelText("ink hex"), { target: { value: "#000000" } });
    expect(screen.getByLabelText("ink hex")).toHaveValue("#000000");
    fireEvent.click(screen.getByRole("button", { name: "Reset tokens" }));
    expect(screen.getByLabelText("ink hex")).toHaveValue("#1E2420");
    expect(await screen.findByText("Tokens reset to the saved preset values.")).toBeInTheDocument();
  });

  it("warns when ink/paper contrast drops below the minimum", () => {
    renderBuilder();
    fireEvent.change(screen.getByLabelText("paper hex"), { target: { value: "#1E2420" } });
    expect(screen.getByText(/Low contrast between Ink and Paper/)).toBeInTheDocument();
  });

  it("shows the preset preview fallback when preview fails", async () => {
    state.previewMutate.mockImplementation((_body: unknown, options?: { onError?: () => void }) => options?.onError?.());
    renderBuilder();
    fireEvent.click(screen.getByRole("button", { name: "Food & Beverage preset" }));
    expect(await screen.findByText(/Preview is unavailable, but you can still apply it/)).toBeInTheDocument();
  });

  it("applies a preset after confirmation and cancels the dialog too", async () => {
    state.applyMutate.mockImplementation((_body: unknown, options?: { onSuccess?: (value: unknown) => void }) => options?.onSuccess?.(themeConfig()));
    renderBuilder();
    fireEvent.click(screen.getByRole("button", { name: "Food & Beverage preset" }));
    fireEvent.click(screen.getByRole("button", { name: "Apply preset" }));
    const dialog = await screen.findByRole("dialog", { name: "Apply preset" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    expect(state.applyMutate).not.toHaveBeenCalled();
    expect(screen.queryByRole("dialog", { name: "Apply preset" })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Apply preset" }));
    const dialog2 = await screen.findByRole("dialog", { name: "Apply preset" });
    fireEvent.click(within(dialog2).getByRole("button", { name: "Confirm" }));
    expect(state.applyMutate).toHaveBeenCalledWith(expect.objectContaining({ vertical_key: "fnb" }), expect.any(Object));
    expect(await screen.findByText("Preset applied to draft.")).toBeInTheDocument();
  });

  it("edits theme key, extends, and brand fields", () => {
    renderBuilder();
    fireEvent.change(fieldInput("Theme key"), { target: { value: "minimal" } });
    expect(fieldInput("Theme key")).toHaveValue("minimal");
    fireEvent.change(fieldInput("Extends (parent preset, optional)"), { target: { value: "editorial" } });
    expect(fieldInput("Extends (parent preset, optional)")).toHaveValue("editorial");
    fireEvent.change(fieldInput("Wordmark"), { target: { value: "siro" } });
    expect(fieldInput("Wordmark")).toHaveValue("siro");
    fireEvent.change(fieldInput("Logo URL"), { target: { value: "https://example.test/logo.png" } });
    expect(fieldInput("Logo URL")).toHaveValue("https://example.test/logo.png");
    fireEvent.change(fieldInput("Favicon URL"), { target: { value: "https://example.test/favicon.ico" } });
    expect(fieldInput("Favicon URL")).toHaveValue("https://example.test/favicon.ico");
  });

  it("changes typography and shape selects and the base size", async () => {
    renderBuilder();
    fireEvent.click(screen.getByRole("combobox", { name: "Display font" }));
    fireEvent.click(await screen.findByRole("option", { name: "System" }));
    fireEvent.click(screen.getByRole("combobox", { name: "Density" }));
    fireEvent.click(await screen.findByRole("option", { name: "Compact" }));
    const baseSize = fieldInput("Base size (px, 12-22)");
    fireEvent.change(baseSize, { target: { value: "18" } });
    expect(baseSize).toHaveValue(18);
    fireEvent.click(screen.getByRole("combobox", { name: "Card" }));
    fireEvent.click(await screen.findByRole("option", { name: "Flat" }));
  });

  it("rejects draft imports with invalid JSON and invalid shape", async () => {
    renderBuilder();
    const [draftInput] = fileInputs();
    fireEvent.change(draftInput, { target: { files: [{ text: () => Promise.resolve("not-json") } as unknown as File] } });
    expect(await screen.findByRole("alert")).toHaveTextContent("Import file is not valid JSON.");
    fireEvent.change(draftInput, { target: { files: [{ text: () => Promise.resolve(JSON.stringify({})) } as unknown as File] } });
    expect(await screen.findByRole("alert")).toHaveTextContent(/version|theme|scope/i);
  });

  it("imports a valid Siro theme package and rejects bad packages", async () => {
    const importSpy = vi.spyOn(storefrontThemeService, "importThemePackage").mockResolvedValue(themeConfig());
    renderBuilder();
    const [, packageInput] = fileInputs();
    fireEvent.change(packageInput, { target: { files: [{ text: () => Promise.resolve("nope") } as unknown as File] } });
    expect(await screen.findByRole("alert")).toHaveTextContent("Theme package is not valid JSON.");
    fireEvent.change(packageInput, { target: { files: [{ text: () => Promise.resolve(JSON.stringify({ schema: "wrong" })) } as unknown as File] } });
    expect(await screen.findByRole("alert")).toHaveTextContent("Theme package schema must be siro.theme/1.");
    const valid = {
      schema: "siro.theme/1",
      id: "siro/editorial",
      name: "Editorial",
      version: "1.0.0",
      homepage: { sections: [{ id: "s1", type: "faq", order: 10, enabled: true, props: {} }] },
    };
    fireEvent.change(packageInput, { target: { files: [{ text: () => Promise.resolve(JSON.stringify(valid)) } as unknown as File] } });
    await waitFor(() => expect(importSpy).toHaveBeenCalledWith(valid, 1, expect.any(String)));
    expect(await screen.findByText("Siro theme package imported as draft. Review, then save or publish.")).toBeInTheDocument();
  });

  it("imports a theme archive file", async () => {
    const importSpy = vi.spyOn(storefrontThemeService, "importThemeArchive").mockResolvedValue(themeConfig());
    renderBuilder();
    const [, , archiveInput] = fileInputs();
    const file = new File(["zip"], "theme.zip", { type: "application/zip" });
    fireEvent.change(archiveInput, { target: { files: [file] } });
    await waitFor(() => expect(importSpy).toHaveBeenCalledWith(file, 1, expect.any(String)));
    expect(await screen.findByText("Theme archive imported as draft with local assets. Review, then save or publish.")).toBeInTheDocument();
  });

  it("exports the theme package with a slugified filename and falls back to draft values", async () => {
    const createObjectURL = vi.fn((_blob: Blob) => "blob:pkg");
    const revokeObjectURL = vi.fn();
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
    // Assigned by the click spy below; the definite-assignment assertion keeps
    // the declared union type (an initializer would narrow it to null, since
    // TS cannot see assignments made inside the spy callback).
    let clickedLink!: HTMLAnchorElement | null;
    const click = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      clickedLink = this;
    });
    const exportSpy = vi.spyOn(storefrontThemeService, "exportThemePackage").mockResolvedValue({ id: "siro/editorial", version: "2.3.0" } as never);
    renderBuilder();
    fireEvent.click(screen.getByRole("button", { name: /Export Siro theme/i }));
    await waitFor(() => expect(exportSpy).toHaveBeenCalled());
    expect(click).toHaveBeenCalled();
    expect(revokeObjectURL).toHaveBeenCalledWith("blob:pkg");
    expect(await screen.findByText("Siro theme package exported.")).toBeInTheDocument();
    const blob = createObjectURL.mock.calls[0][0] as Blob;
    expect(blob.type).toBe("application/json");
    if (!clickedLink) throw new Error("expected the theme export link to be clicked");
    expect(clickedLink.download).toBe("siro-editorial-v2.3.0.siro-theme.json");

    cleanup();
    exportSpy.mockResolvedValue({} as never);
    renderBuilder();
    fireEvent.click(screen.getByRole("button", { name: /Export Siro theme/i }));
    await waitFor(() => expect(createObjectURL).toHaveBeenCalledTimes(2));
    if (!clickedLink) throw new Error("expected the theme export link to be clicked");
    expect(clickedLink.download).toBe("editorial-v1.0.0.siro-theme.json");
  });

  it("exports the theme archive as a zip download", async () => {
    const createObjectURL = vi.fn((_blob: Blob) => "blob:zip");
    const revokeObjectURL = vi.fn();
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => {});
    const exportSpy = vi.spyOn(storefrontThemeService, "exportThemeArchive").mockResolvedValue({ blob: new Blob(["zip"]), filename: "theme-v1.zip" });
    renderBuilder();
    fireEvent.click(screen.getByRole("button", { name: /Export theme archive/i }));
    await waitFor(() => expect(exportSpy).toHaveBeenCalled());
    expect(createObjectURL).toHaveBeenCalled();
    expect(await screen.findByText("Siro theme archive exported with local assets.")).toBeInTheDocument();
  });

  it("previews every homepage section variant including the generic fallback", () => {
    const sections = [
      ...addHomepageSection([], "campaign_hero"),
      ...addHomepageSection([], "banner_grid"),
      ...addHomepageSection([], "product_collection"),
      ...addHomepageSection([], "faq"),
      ...addHomepageSection([], "collection_directory"),
    ];
    const config = themeConfig();
    config.homepage.sections = sections;
    renderBuilder(config);
    const preview = screen.getByTestId("homepage-live-preview");
    expect(within(preview).getByText("Shop now")).toBeInTheDocument();
    expect(within(preview).getAllByText("Promotion tile")).toHaveLength(2);
    expect(within(preview).getByText("Common question 1")).toBeInTheDocument();
    expect(within(preview).getByText("Collection Directory")).toBeInTheDocument();
  });

  it("exercises remaining token, presentation, header and footer controls", async () => {
    renderBuilder();
    // Color picker (not the hex text input) for ink.
    const colorPicker = document.querySelector('input[type="color"]') as HTMLInputElement;
    fireEvent.change(colorPicker, { target: { value: "#000000" } });
    expect(colorPicker).toHaveValue("#000000");
    // Body font, font stacks, radius.
    fireEvent.click(screen.getByRole("combobox", { name: "Body font" }));
    fireEvent.click(await screen.findByRole("option", { name: "Editorial" }));
    fireEvent.change(fieldInput("Display font stack (CSS font-family)"), { target: { value: "Georgia, serif" } });
    expect(fieldInput("Display font stack (CSS font-family)")).toHaveValue("Georgia, serif");
    fireEvent.change(fieldInput("Body font stack"), { target: { value: "Arial, sans-serif" } });
    expect(fieldInput("Body font stack")).toHaveValue("Arial, sans-serif");
    fireEvent.click(screen.getByRole("combobox", { name: "Radius" }));
    fireEvent.click(await screen.findByRole("option", { name: "Round" }));
    // Presentation variants.
    fireEvent.click(screen.getByRole("combobox", { name: "Product card" }));
    fireEvent.click(await screen.findByRole("option", { name: "Minimal" }));
    fireEvent.click(screen.getByRole("combobox", { name: "Product detail" }));
    fireEvent.click(await screen.findByRole("option", { name: "Focused" }));
    fireEvent.click(screen.getByRole("combobox", { name: "Product list" }));
    fireEvent.click(await screen.findByRole("option", { name: /list-grid-wide/i }));
    fireEvent.click(screen.getByRole("combobox", { name: "Purchase" }));
    fireEvent.click(await screen.findByRole("option", { name: "Compact" }));
    fireEvent.click(screen.getByRole("combobox", { name: "Quote mode" }));
    fireEvent.click(await screen.findByRole("option", { name: "Auto quote" }));
    // Header and footer chrome.
    fireEvent.click(screen.getByRole("combobox", { name: "Header layout" }));
    fireEvent.click(await screen.findByRole("option", { name: "Minimal" }));
    fireEvent.click(screen.getByRole("switch", { name: "Announcement" }));
    fireEvent.click(screen.getByRole("switch", { name: "Sticky" }));
    fireEvent.click(screen.getByRole("combobox", { name: "Footer layout" }));
    fireEvent.click(await screen.findByRole("option", { name: "Mega" }));
    fireEvent.click(screen.getByRole("switch", { name: "Help links" }));
    fireEvent.click(screen.getByRole("switch", { name: "Policy links" }));
  }, 15000);

  it("moves, removes, drags, and retypes homepage sections", async () => {
    const sections = addHomepageSection(addHomepageSection([], "campaign_hero"), "faq");
    const config = themeConfig();
    config.homepage.sections = sections;
    const { container } = renderBuilder(config);

    // Keyboard reorder: ArrowDown on the first grip moves it down.
    const grips = screen.getAllByRole("button", { name: /Drag .* section/ });
    fireEvent.keyDown(grips[0], { key: "ArrowDown" });
    const rows = container.querySelectorAll(".space-y-3.rounded-lg.border.p-3");
    expect(rows.length).toBe(2);

    // Drag-and-drop: drag the first row onto the second (re-query grips after the move).
    const freshGrips = screen.getAllByRole("button", { name: /Drag .* section/ });
    const dataTransfer = { effectAllowed: "", dropEffect: "", setData: vi.fn(), getData: () => "" };
    fireEvent.dragStart(freshGrips[0], { dataTransfer });
    const dropTarget = container.querySelectorAll(".space-y-3.rounded-lg.border.p-3")[1];
    fireEvent.dragOver(dropTarget, { dataTransfer });
    fireEvent.drop(dropTarget, { dataTransfer });
    fireEvent.dragEnd(freshGrips[0]);
    // The drop reordered the sections back: the Campaign Hero row is first again.
    expect(screen.getByLabelText("Campaign Hero title")).toBeInTheDocument();
    expect(screen.getAllByLabelText("Section order")[0]).toHaveValue(10);
    expect(rows.length).toBe(2);
    // Keyboard ArrowUp on the second grip moves it up; the Move down button moves it back.
    const gripsAfter = screen.getAllByRole("button", { name: /Drag .* section/ });
    fireEvent.keyDown(gripsAfter[1], { key: "ArrowUp" });
    fireEvent.click(screen.getAllByRole("button", { name: "Move section down" })[0]);

    // Retype the section, edit subtitle/eyebrow, then remove it.
    fireEvent.click(screen.getAllByRole("combobox", { name: "Section type" })[0]);
    fireEvent.click(await screen.findByRole("option", { name: "Banner Grid" }));
    fireEvent.change(screen.getByLabelText("Banner Grid subtitle"), { target: { value: "Deals" } });
    expect(screen.getByLabelText("Banner Grid subtitle")).toHaveValue("Deals");
    fireEvent.change(screen.getByLabelText("Banner Grid eyebrow"), { target: { value: "Sale" } });
    expect(screen.getByLabelText("Banner Grid eyebrow")).toHaveValue("Sale");
    fireEvent.click(screen.getByRole("button", { name: "Remove Banner Grid" }));
    expect(screen.queryByRole("button", { name: "Remove Banner Grid" })).not.toBeInTheDocument();
  });

  it("adds a section of the chosen type", async () => {
    const config = themeConfig();
    config.homepage.sections = addHomepageSection([], "campaign_hero");
    renderBuilder(config);
    fireEvent.click(screen.getByRole("combobox", { name: "New section type" }));
    fireEvent.click(await screen.findByRole("option", { name: "Faq" }));
    fireEvent.click(screen.getByRole("button", { name: "Add section" }));
    expect(screen.getAllByLabelText("Section order")).toHaveLength(2);
  });

  it("shows loading, error with retry, empty, and loaded page states", async () => {
    state.themeState = { isLoading: true };
    const { unmount } = renderPage();
    expect(document.querySelector(".animate-shimmer")).toBeInTheDocument();
    unmount();

    const refetch = vi.fn();
    state.themeState = { isLoading: false, isError: true, error: new Error("load failed"), refetch };
    const { unmount: unmount2 } = renderPage();
    expect(screen.getByText("load failed")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: /try again/i }));
    expect(refetch).toHaveBeenCalled();
    unmount2();

    state.themeState = { isLoading: false, isError: false, data: null };
    const { unmount: unmount3 } = renderPage();
    expect(screen.getByText("Theme configuration is empty")).toBeInTheDocument();
    unmount3();

    state.themeState = { isLoading: false, isError: false, data: themeConfig() };
    renderPage();
    expect(screen.getByText("Theme tokens")).toBeInTheDocument();
  });
});
