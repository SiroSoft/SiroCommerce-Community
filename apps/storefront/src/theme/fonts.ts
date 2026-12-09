/**
 * T2 — self-hosted webfonts for the storefront themes (next/font).
 *
 * next/font downloads these from Google Fonts at BUILD time and serves
 * the woff2 files from /_next/static/media — no runtime request to
 * Google Fonts ever leaves the visitor's browser. Each loader exposes a
 * CSS variable; the root layout applies the active theme's variable
 * classes to <html>, and ./webfont-stacks.ts rewrites each theme's font stack so
 * the variable resolves first.
 *
 * Per-theme mapping (see the theme audit, M4):
 *   fashion, atelier-noir  display "Bodoni 72"/Didot -> Bodoni Moda
 *   pharmacy, apothecary   display "Source Sans 3"    -> Source Sans 3
 *   fnb                    display "Nunito"           -> Nunito
 *   all 5 themes           body "Inter"               -> Inter
 *
 * Subsets: the storefront ships en/vi/ja/de/zh locales, so every font
 * that offers a vietnamese subset carries it (otherwise Vietnamese copy
 * falls back to a system font mid-word). Bodoni Moda has no vietnamese
 * subset on Google Fonts, so it carries latin + latin-ext and its stack
 * falls through to Playfair Display for Vietnamese glyphs (see
 * webfont-stacks.ts). No italics: the CSS uses no font-style: italic.
 * Loaders omit `weight` where Google Fonts ships a variable axis, so
 * the intermediate CSS weights (550/650/750) render as designed instead
 * of snapping to the nearest static file; Barlow and IBM Plex Sans are
 * static-only families and pin 400-700.
 *
 * SERVER ONLY: next/font loaders must live outside client components —
 * import this module from the root layout (a server component) only.
 */
import { webfontVariablesForStacks } from "./webfont-stacks";

/**
 * One module per family, loaded on demand: next/font emits preload
 * links for every loader in an imported module, so a single module
 * with all ten families preloaded 16 files / ~388KB on every page
 * even when only two variable classes were applied (measured in the
 * theme-bar round 2 rig). Dynamic-importing only the active theme's
 * family modules keeps preloads to that theme's families.
 */
const FONT_MODULE_BY_VARIABLE: Record<string, () => Promise<{ font: { variable: string } }>> = {
  "--font-bodoni-moda": () => import("./font-families/bodoni-moda"),
  "--font-source-sans-3": () => import("./font-families/source-sans-3"),
  "--font-nunito": () => import("./font-families/nunito"),
  "--font-inter": () => import("./font-families/inter"),
  "--font-playfair-display": () => import("./font-families/playfair-display"),
  "--font-cormorant-garamond": () => import("./font-families/cormorant-garamond"),
  "--font-source-serif-4": () => import("./font-families/source-serif-4"),
  "--font-barlow": () => import("./font-families/barlow"),
  "--font-quicksand": () => import("./font-families/quicksand"),
  "--font-ibm-plex-sans": () => import("./font-families/ibm-plex-sans"),
};

export async function fontVariablesForTheme(theme: { tokens: { typography: { display_stack?: string; body_stack?: string } } }, locale?: string): Promise<string> {
  const typography = theme.tokens.typography;
  const variables = webfontVariablesForStacks(typography.display_stack, typography.body_stack, locale);
  const modules = await Promise.all(
    variables.map((variable) => FONT_MODULE_BY_VARIABLE[variable]?.()).filter(Boolean),
  );
  return modules.map((mod) => mod!.font.variable).join(" ");
}
