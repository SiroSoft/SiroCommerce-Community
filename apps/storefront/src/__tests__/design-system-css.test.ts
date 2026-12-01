import { readFileSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";

const css = readFileSync(join(process.cwd(), "src/app/globals.css"), "utf8");
const rootEnd = css.indexOf("}", css.indexOf(":root {"));
const outsideRoot = css.slice(rootEnd + 1);

describe("storefront craft-floor design system", () => {
  it("ships the spacing, type, shadow and measure tokens", () => {
    for (const token of ["--space-1", "--space-6", "--space-12", "--text-xs", "--text-3xl", "--leading-loose", "--shadow-sm", "--shadow-md", "--shadow-lg", "--measure"]) {
      expect(css).toContain(`${token}:`);
    }
    expect(css).toMatch(/--measure:\s*6[5-9]ch|--measure:\s*7[0-5]ch/);
  });

  it("raises small type to a readable floor", () => {
    const sizes = [...outsideRoot.matchAll(/font-size:\s*(\d*\.?\d+)rem/g)].map((m) => Number(m[1]));
    expect(sizes.filter((value) => value < 0.75)).toEqual([]);
    expect(css).toContain("font-size: var(--text-xs)");
    expect(css).toContain("font-size: var(--text-sm)");
  });

  it("keeps responsive breakpoints in descending order", () => {
    const first1180 = css.indexOf("@media (max-width: 1180px)");
    const first1100 = css.indexOf("@media (max-width: 1100px)");
    expect(first1180).toBeGreaterThan(-1);
    expect(first1100).toBeGreaterThan(first1180);
  });

  it("covers native browser surfaces and accessible focus", () => {
    for (const marker of ["scrollbar-width", "::-webkit-scrollbar", "caret-color", "font-variant-numeric: tabular-nums", "text-wrap: balance", "text-wrap: pretty", "font-synthesis: none", ":focus-visible", "prefers-reduced-motion:reduce"]) {
      expect(css).toContain(marker);
    }
  });

  it("keeps hard-coded hex colours inside :root", () => {
    expect(outsideRoot).not.toMatch(/#[0-9a-fA-F]{3,8}\b/);
  });

  it("collapses recommendation grids to one column at <=480px (M6)", () => {
    // The list-grid-wide rule is 3 columns with no mobile override of its
    // own, so pharmacy/fnb/noir/apothecary showed 3 ~110px cards at 390px.
    expect(css).toContain(".recommendation-surface .product-grid");
    expect(css).toContain(".editorial-collection .product-grid");
    expect(css).toContain('.editorial-collection .product-grid[data-list-layout="list-grid-wide"]');
    expect(css).toContain("grid-template-columns: minmax(0, 1fr);");
  });

  it("keeps the QUICK ADD pill a pill at every width (M6)", () => {
    // The old <=700px override set white-space: normal, letting QUICK ADD
    // wrap into a circle on narrow cards. The base nowrap rule must stand.
    expect(css).not.toContain(".sf-quick-add { white-space: normal; }");
    expect(css).toContain(".sf-quick-add { flex-shrink: 0; white-space: nowrap; }");
  });

  it("collapses the page-gallery-left PDP to one column at <=1100px (M6-adjacent)", () => {
    // The page-gallery-left variant (fashion, jewelry, furniture, flowers)
    // re-declares .detail-main as 2-col (300px-min buybox) and
    // .detail-supporting as 3-col with a higher-specificity selector, so the
    // base <=1100px collapse never applied to it: at 390px the gallery
    // measured 2px wide and the buybox ~105px. The variant-qualified
    // collapse below 1100px restores the single column.
    expect(css).toContain('.detail[data-detail-variant="page-gallery-left"] .detail-main { grid-template-columns: minmax(0, 1fr); }');
    expect(css).toContain('.detail[data-detail-variant="page-gallery-left"] .detail-supporting { grid-template-columns: minmax(0, 1fr); }');
  });

  it("gives spotlight product cards their own treatment (M5)", () => {
    // The spotlight variant (Pro: atelier-noir, apothecary-calm) had no CSS
    // rules of its own and rendered exactly like editorial.
    expect(css).toContain(".product-card.sf-card-spotlight");
    expect(css).toContain("border-bottom: 2px solid var(--accent);");
  });
});
