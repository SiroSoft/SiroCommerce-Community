import { readFileSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";

const css = readFileSync(join(process.cwd(), "src/app/globals.css"), "utf8");
const extras = readFileSync(join(process.cwd(), "src/app/site-extras.css"), "utf8");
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

  it("keeps one font system: :root --sans falls back to the next/font Inter stack (enterprise)", () => {
    // Body-inherited text resolved --sans from :root (plain system stack)
    // while theme-div text resolved the next/font Inter stack — two renders
    // of "Inter" on one page. The :root fallback now starts with the same
    // next/font variable, so both compute the identical stack.
    expect(css).toContain('--sans: var(--theme-font-body, var(--font-inter, "Inter"), "Inter", -apple-system, "Segoe UI", Roboto, Arial, sans-serif);');
    expect(css).not.toContain('"Segoe UI Variable Text"');
  });

  it("keeps one font system: --serif falls back to self-hosted Playfair, never a system serif first", () => {
    // The default display stack used to name "Iowan Old Style"/Palatino/
    // Georgia: a different serif per visitor OS, with no guaranteed
    // Vietnamese coverage. Both token blocks (:root and the density
    // scope) must resolve the same self-hosted Playfair stack.
    const serif = '--serif: var(--theme-font-display, var(--font-playfair-display, "Playfair Display"), "Playfair Display", Georgia, "Times New Roman", serif);';
    expect(css.split(serif).length - 1).toBe(2);
    expect(css).not.toContain("Iowan Old Style");
    expect(css).not.toContain("Palatino");
    // Form controls inherit the UI font; textarea was missing and fell
    // back to the UA monospace-ish default.
    expect(css).toContain("button, input, select, textarea { color: inherit; font: inherit; }");
  });

  it("keeps the buybox action stack gapped and the price pair spaced (enterprise)", () => {
    // The stepper→ATC gap measured 0px: .detail-add-form had margin 0 while
    // a dead `.detail-add { margin-top: 1.25rem }` (always overridden by the
    // flex-form rule) pretended to provide it. The gap now lives on the form.
    expect(css).toContain(".detail-add-form { margin: var(--space-2) 0 0; }");
    expect(css).not.toContain(".detail-add { margin-top: 1.25rem;");
    // The current/compare price pair measured a 12px gap and read as touching.
    expect(css).toContain(".price del { color: var(--muted); font-size: .85em; margin-left: var(--space-2); }");
    expect(css).toContain(".compare-price { color: var(--muted); font-weight: 400; margin-left: var(--space-2); }");
  });

  it("keeps .secondary-button a real button even when used alone (enterprise)", () => {
    // .secondary-button used to be a colour-only modifier, so its five
    // alone usages (consent banner, account privacy, delivery retry)
    // rendered as unstyled native buttons (0px radius, 44px, weight 400).
    // The geometry now lives on the shared `.button, .secondary-button`
    // selector, so alone and combined usages render the same pill.
    expect(css).toContain(".button, .secondary-button { align-items: center;");
    // CTA radius follows the theme shape token (sharp Noir != pill).
    expect(css).toContain("border-radius: var(--radius-button); display: inline-flex;");
    expect(css).toContain(".secondary-button { background: transparent; border-color: var(--line-strong); color: var(--ink); }");
  });

  it("keeps the buybox wishlist and compare toggle on the shared button system (enterprise)", () => {
    // The buybox had four button treatments: ATC/Buy now (pill 40px/600),
    // wishlist (radius-md, 50px, 400), compare (radius-sm, 24px, 400).
    // Both outliers are now secondary pills at control height.
    expect(css).toContain("border: 1px solid var(--line-strong); border-radius: 999px; box-shadow: none; font-size: var(--text-sm); font-weight: 600;");
    expect(css).toContain(".detail-purchase-column .wishlist-button { background: transparent;");
    expect(extras).toContain("border-radius: 999px;");
    expect(extras).toMatch(/\.sf-compare-toggle \{[^}]*min-height: var\(--control-h\);[^}]*text-transform: uppercase;/s);
  });

  it("collapses the cart purchase flow to one column at narrow widths (enterprise)", () => {
    // The 1100px rule collapsed quote/checkout but omitted cart, so at
    // 390px the cart kept minmax(0, 1.55fr) minmax(300px, 1fr): the
    // 300px-minimum summary left ~10px for the items panel (vertical
    // letter-by-letter text, 208px-tall wrapped buttons). The cart must
    // collapse like the other flows, and its primary action must move to
    // column 1 or it forces an implicit second track.
    expect(css).toMatch(/\.purchase-flow\[data-step="quote"\], \.purchase-flow\[data-step="checkout"\], \.purchase-flow\[data-step="cart"\] \{ grid-template-columns: minmax\(0, 1fr\); \}/);
    expect(css).toMatch(/\.purchase-flow\[data-step="cart"\] > \.order-review \{ grid-column: 1; position: static; \}/);
    expect(css).toContain(".purchase-flow[data-step=\"cart\"] > .purchase-primary-action { grid-column: 1; }");
  });

  it("lets the cart line item wrap at narrow widths instead of crushing the name (enterprise)", () => {
    // The base .cart-item is a no-wrap flex (96px image + nowrap total),
    // which at 390px left ~56px for the name ("Ceremonial" broke
    // mid-word over 5 lines, remove button 125px tall). At <=700px the
    // row wraps, the thumb shrinks, and the total drops to its own
    // right-aligned line.
    expect(css).toContain(".cart-item { flex-wrap: wrap; gap: .75rem 1rem; }");
    expect(css).toContain(".cart-item-image { height: 4rem; width: 4rem; }");
    expect(css).toContain(".cart-item-main { flex: 1 1 10rem; overflow-wrap: break-word; }");
    expect(css).toContain(".cart-item-total { margin-left: auto; }");
  });

  it("keeps the mobile sticky buy bar clear of the fixed Ask toggle (enterprise)", () => {
    // P6 reserved 4.75rem (76px) for Ask, but the real Ask button is
    // 82px wide and sits 98px from the right edge, so 2px of BUY NOW
    // tucked under it at 390px. The bar must reserve 6.5rem (104px).
    expect(css).toMatch(/\.mobile-add \{[^}]*right: 6\.5rem;/s);
  });
});
