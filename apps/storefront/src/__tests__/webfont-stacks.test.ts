import { describe, expect, it } from "vitest";
import { themeCss } from "@/theme/theme-css";
import { resolveWebfontStack, WEBFONT_BY_FAMILY, webfontVariablesForStacks } from "@/theme/webfont-stacks";
import { resolveTheme } from "@/theme/resolve-theme";

// Theme stacks as shipped in examples/themes/<key>/theme.json (audit M4).
const STACKS = {
  fashionDisplay: '"Bodoni 72", "Didot", "Times New Roman", serif',
  pharmacyDisplay: '"Source Sans 3", "Segoe UI", Roboto, Arial, sans-serif',
  fnbDisplay: '"Nunito", "Segoe UI", Roboto, Arial, sans-serif',
  body: '"Inter", -apple-system, "Segoe UI", Roboto, Arial, sans-serif',
} as const;

describe("T2 webfont stacks", () => {
  it("maps each theme display stack to its self-hosted webfont first", () => {
    // fashion + atelier-noir: Bodoni 72 / Didot are not on Google Fonts,
    // so the closest Google Didone (Bodoni Moda) stands in.
    // Bodoni Moda has no vietnamese subset, so Playfair Display (which
    // does) is inserted as the glyph fallback before the system stack.
    expect(resolveWebfontStack(STACKS.fashionDisplay)).toBe(
      `var(--font-bodoni-moda, "Bodoni Moda"), var(--font-playfair-display, "Playfair Display"), ${STACKS.fashionDisplay}`,
    );
    // pharmacy + apothecary-calm: Source Sans 3, self-hosted.
    expect(resolveWebfontStack(STACKS.pharmacyDisplay)).toBe(
      `var(--font-source-sans-3, "Source Sans 3"), ${STACKS.pharmacyDisplay}`,
    );
    // fnb: Nunito, self-hosted.
    expect(resolveWebfontStack(STACKS.fnbDisplay)).toBe(
      `var(--font-nunito, "Nunito"), ${STACKS.fnbDisplay}`,
    );
    // All 5 themes share the Inter body stack.
    expect(resolveWebfontStack(STACKS.body)).toBe(
      `var(--font-inter, "Inter"), ${STACKS.body}`,
    );
  });

  it("maps a Didot-first stack to Bodoni Moda and matches case-insensitively", () => {
    expect(resolveWebfontStack('"Didot", "Times New Roman", serif')).toBe(
      'var(--font-bodoni-moda, "Bodoni Moda"), var(--font-playfair-display, "Playfair Display"), "Didot", "Times New Roman", serif',
    );
    expect(resolveWebfontStack('"BODONI 72", serif')).toBe(
      'var(--font-bodoni-moda, "Bodoni Moda"), var(--font-playfair-display, "Playfair Display"), "BODONI 72", serif',
    );
  });

  it("leaves unknown families untouched (no silent restyle)", () => {
    expect(resolveWebfontStack('"Be Vietnam Pro", Arial, sans-serif')).toBe(
      '"Be Vietnam Pro", Arial, sans-serif',
    );
    expect(resolveWebfontStack("Georgia, serif")).toBe("Georgia, serif");
  });

  it("passes empty and non-family input through unchanged", () => {
    expect(resolveWebfontStack("")).toBe("");
    expect(resolveWebfontStack("   ")).toBe("   ");
    expect(resolveWebfontStack("x; background: url(evil)")).toBe("x; background: url(evil)");
  });

  it("keeps the original stack after the variable (graceful fallback)", () => {
    // If the <html> variable class is ever missing, the var() fallback
    // resolves to the named family and the rest of the stack still applies.
    const resolved = resolveWebfontStack(STACKS.fashionDisplay);
    expect(resolved.endsWith(STACKS.fashionDisplay)).toBe(true);
  });

  it("themeCss emits the webfont variable for a real theme stack", () => {
    const theme = resolveTheme({
      key: "fashion",
      tokens: {
        colors: { ink: "#111111", muted: "#222222", paper: "#333333", surface: "#444444", accent: "#555555", accent_dark: "#666666" },
        typography: { display: "editorial", body: "system", density: "comfortable", display_stack: STACKS.fashionDisplay, body_stack: STACKS.body, base_size: 16 },
        shape: { radius: "sharp", card: "flat" },
      },
    });
    expect(themeCss(theme)["--theme-font-display"]).toBe(
      `var(--font-bodoni-moda, "Bodoni Moda"), var(--font-playfair-display, "Playfair Display"), ${STACKS.fashionDisplay}`,
    );
    expect(themeCss(theme)["--theme-font-body"]).toBe(
      `var(--font-inter, "Inter"), ${STACKS.body}`,
    );
  });

  it("covers every family the five themes name", () => {
    for (const family of ["Bodoni 72", "Didot", "Source Sans 3", "Nunito", "Inter"]) {
      expect(WEBFONT_BY_FAMILY[family.toLowerCase()]).toBeDefined();
    }
  });

  it("heals legacy system-serif display stacks to self-hosted Playfair", () => {
    // Already-published configs carry the old default stack; it must not
    // keep rendering a per-OS system serif after deploy.
    const legacy = '"Iowan Old Style", "Palatino Linotype", Palatino, Georgia, serif';
    expect(resolveWebfontStack(legacy)).toBe(
      `var(--font-playfair-display, "Playfair Display"), ${legacy}`,
    );
    expect(resolveWebfontStack("Palatino, Georgia, serif")).toBe(
      'var(--font-playfair-display, "Playfair Display"), Palatino, Georgia, serif',
    );
  });

  it("self-hosts every display family the vertical presets name", () => {
    const cases: Array<[string, string]> = [
      ['"Playfair Display", Georgia, serif', "--font-playfair-display"],
      ['"Cormorant Garamond", Georgia, serif', "--font-cormorant-garamond"],
      ['"Source Serif 4", Georgia, serif', "--font-source-serif-4"],
      ['"Barlow", Arial, sans-serif', "--font-barlow"],
      ['"Quicksand", Arial, sans-serif', "--font-quicksand"],
      ['"IBM Plex Sans", Arial, sans-serif', "--font-ibm-plex-sans"],
    ];
    for (const [stack, variable] of cases) {
      expect(resolveWebfontStack(stack)).toContain(`var(${variable},`);
    }
  });
});

describe("active-theme font loading (audit 8 Dec)", () => {
  it("loads only the families the active theme uses", () => {
    expect(webfontVariablesForStacks(STACKS.fashionDisplay, STACKS.body)).toEqual([
      "--font-bodoni-moda", "--font-playfair-display", "--font-inter",
    ]);
    expect(webfontVariablesForStacks(STACKS.pharmacyDisplay, STACKS.body)).toEqual([
      "--font-source-sans-3", "--font-inter",
    ]);
    expect(webfontVariablesForStacks(STACKS.fnbDisplay, STACKS.body)).toEqual([
      "--font-nunito", "--font-inter",
    ]);
  });

  it("falls back to Playfair + Inter for the default/unknown stacks", () => {
    expect(webfontVariablesForStacks("", "")).toEqual(["--font-playfair-display", "--font-inter"]);
    expect(webfontVariablesForStacks(undefined, undefined)).toEqual(["--font-playfair-display", "--font-inter"]);
    expect(webfontVariablesForStacks('"Be Vietnam Pro", sans-serif', STACKS.body)).toEqual([
      "--font-playfair-display", "--font-inter",
    ]);
  });
});
