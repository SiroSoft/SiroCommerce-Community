/**
 * T2 — webfont mapping for theme font stacks.
 *
 * Theme stacks name families that are not installed on visitor machines
 * ("Bodoni 72", "Didot") or that we want self-hosted instead of left to
 * system fallbacks ("Source Sans 3", "Nunito", "Inter"). The loaders in
 * ./fonts.ts download the Google Fonts equivalents at build time via
 * next/font and serve them from /_next/static/media; each loader exposes
 * one CSS variable (applied to <html> by the root layout).
 *
 * This module is pure string logic (no next/font import) so it stays
 * importable from the client-side ThemeProvider chain and unit-testable.
 * It rewrites a stack so the webfont variable resolves FIRST, with the
 * named family as the var() fallback — if the variable class is ever
 * missing, the stack degrades to exactly what it was before T2.
 *
 * Family substitutions (Google Fonts has no "Bodoni 72" or "Didot"):
 *   "Bodoni 72" / "Didot" -> "Bodoni Moda" (closest Google Didone)
 *   "Source Sans 3"       -> "Source Sans 3" (same family, self-hosted)
 *   "Nunito"              -> "Nunito" (same family, self-hosted)
 *   "Inter"               -> "Inter" (same family, self-hosted)
 *
 * Keep the variable names below in sync with the literals in ./fonts.ts
 * (next/font requires literal loader options, so the names are spelled
 * out in both places). The Playwright font probe in the lane report is
 * the live guard: a mismatch shows up as an unresolved webfont there.
 */

export interface WebfontMapping {
  /** CSS variable the next/font loader sets on <html>. */
  variable: string;
  /** Google Fonts family the loader downloads. */
  family: string;
  /**
   * Optional second webfont inserted after the primary variable, for
   * families whose subsets cannot cover every locale (Bodoni Moda has
   * no vietnamese subset: Vietnamese glyphs must fall through to the
   * self-hosted Playfair Display, not to a per-OS system serif).
   */
  fallbackVariable?: string;
  fallbackFamily?: string;
}

/** First-family-name (lowercased, unquoted) -> webfont to resolve it to. */
export const WEBFONT_BY_FAMILY: Readonly<Record<string, WebfontMapping>> = {
  "bodoni 72": { variable: "--font-bodoni-moda", family: "Bodoni Moda", fallbackVariable: "--font-playfair-display", fallbackFamily: "Playfair Display" },
  didot: { variable: "--font-bodoni-moda", family: "Bodoni Moda", fallbackVariable: "--font-playfair-display", fallbackFamily: "Playfair Display" },
  "source sans 3": { variable: "--font-source-sans-3", family: "Source Sans 3" },
  nunito: { variable: "--font-nunito", family: "Nunito" },
  inter: { variable: "--font-inter", family: "Inter" },
  // Default editorial display serif, self-hosted with Vietnamese subset.
  "playfair display": { variable: "--font-playfair-display", family: "Playfair Display" },
  // Legacy default stacks named system serifs that render differently per
  // OS and lack guaranteed Vietnamese coverage; already-published configs
  // carrying them heal to the self-hosted display serif on read.
  "iowan old style": { variable: "--font-playfair-display", family: "Playfair Display" },
  "palatino linotype": { variable: "--font-playfair-display", family: "Playfair Display" },
  palatino: { variable: "--font-playfair-display", family: "Playfair Display" },
  // Remaining display families named by the vertical preset catalog.
  "cormorant garamond": { variable: "--font-cormorant-garamond", family: "Cormorant Garamond" },
  "source serif 4": { variable: "--font-source-serif-4", family: "Source Serif 4" },
  barlow: { variable: "--font-barlow", family: "Barlow" },
  quicksand: { variable: "--font-quicksand", family: "Quicksand" },
  "ibm plex sans": { variable: "--font-ibm-plex-sans", family: "IBM Plex Sans" },
};

/**
 * Prepend the webfont variable reference to a font stack when its first
 * family is one we self-host. Unknown families (e.g. "Be Vietnam Pro")
 * pass through untouched; empty / malformed input is returned as-is.
 */
export function resolveWebfontStack(stack: string): string {
  if (typeof stack !== "string" || stack.trim() === "") return stack;
  const first = stack.split(",")[0]?.trim() ?? "";
  // First entry is a family name, optionally quoted. Anything else (a
  // bare keyword, a var(), garbage) is not a mappable family.
  const name = first.replace(/^["']|["']$/g, "").trim().toLowerCase();
  if (name === "") return stack;
  const mapping = WEBFONT_BY_FAMILY[name];
  if (!mapping) return stack;
  const primary = `var(${mapping.variable}, "${mapping.family}")`;
  const fallback = mapping.fallbackVariable
    ? `, var(${mapping.fallbackVariable}, "${mapping.fallbackFamily}")`
    : "";
  return `${primary}${fallback}, ${stack}`;
}

/**
 * CSS variables of the webfonts a theme actually uses, from its display
 * and body stacks. The root layout applies only these variable classes,
 * so a page no longer downloads all ten self-hosted families (59 woff2
 * files) for a theme that renders with two. Empty stacks are the default
 * theme: Playfair Display display + Inter body (the --serif/--sans
 * fallbacks in globals.css). An unknown display family keeps the Playfair
 * fallback; an unknown body family keeps Inter, matching those fallbacks.
 */
export function webfontVariablesForStacks(displayStack: string | undefined, bodyStack: string | undefined, locale?: string): string[] {
  const variables: string[] = [];
  const add = (variable: string | undefined) => {
    if (variable && !variables.includes(variable)) variables.push(variable);
  };
  const mappingFor = (stack: string | undefined) => {
    if (!stack || stack.trim() === "") return undefined;
    const name = (stack.split(",")[0]?.trim() ?? "").replace(/^["']|["']$/g, "").trim().toLowerCase();
    return WEBFONT_BY_FAMILY[name];
  };
  const display = mappingFor(displayStack);
  if (display) {
    add(display.variable);
    // The fallback family (Playfair for Bodoni) only renders Vietnamese
    // glyphs; loading its variable class on every locale added 2 preload
    // files to every page. Only vi needs it.
    if (!locale || locale === "vi") add(display.fallbackVariable);
  } else {
    add("--font-playfair-display");
  }
  const body = mappingFor(bodyStack);
  if (body) {
    add(body.variable);
    if (!locale || locale === "vi") add(body.fallbackVariable);
  } else {
    add("--font-inter");
  }
  return variables;
}
