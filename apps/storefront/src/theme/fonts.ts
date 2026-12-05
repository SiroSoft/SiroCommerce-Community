/**
 * T2 — self-hosted webfonts for the storefront themes (next/font).
 *
 * next/font downloads these from Google Fonts at BUILD time and serves
 * the woff2 files from /_next/static/media — no runtime request to
 * Google Fonts ever leaves the visitor's browser. Each loader exposes a
 * CSS variable; the root layout applies all four variable classes to
 * <html>, and ./webfont-stacks.ts rewrites each theme's font stack so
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
import {
  Barlow,
  Bodoni_Moda,
  Cormorant_Garamond,
  IBM_Plex_Sans,
  Inter,
  Nunito,
  Playfair_Display,
  Quicksand,
  Source_Sans_3,
  Source_Serif_4,
} from "next/font/google";

export const bodoniModa = Bodoni_Moda({
  subsets: ["latin", "latin-ext"],
  variable: "--font-bodoni-moda",
  display: "swap",
});

export const sourceSans3 = Source_Sans_3({
  subsets: ["latin", "vietnamese"],
  variable: "--font-source-sans-3",
  display: "swap",
});

export const nunito = Nunito({
  subsets: ["latin", "vietnamese"],
  variable: "--font-nunito",
  display: "swap",
});

export const inter = Inter({
  subsets: ["latin", "vietnamese"],
  variable: "--font-inter",
  display: "swap",
});

/**
 * Default editorial display serif. The shipped default theme used to name
 * a system serif stack ("Iowan Old Style", Palatino, Georgia) that is not
 * installed consistently across visitor machines and has no guaranteed
 * Vietnamese coverage, so headlines rendered in a different serif per OS
 * and Vietnamese diacritics fell back mid-word. Playfair Display is
 * self-hosted with the vietnamese subset and is what legacy
 * Iowan/Palatino-first stacks now resolve to (see webfont-stacks.ts).
 */
export const playfairDisplay = Playfair_Display({
  subsets: ["latin", "vietnamese"],
  variable: "--font-playfair-display",
  display: "swap",
});

/** Preset display families named by the vertical preset catalog. */
export const cormorantGaramond = Cormorant_Garamond({
  subsets: ["latin", "vietnamese"],
  variable: "--font-cormorant-garamond",
  display: "swap",
});

export const sourceSerif4 = Source_Serif_4({
  subsets: ["latin", "vietnamese"],
  variable: "--font-source-serif-4",
  display: "swap",
});

export const barlow = Barlow({
  subsets: ["latin", "vietnamese"],
  weight: ["400", "500", "600", "700"],
  variable: "--font-barlow",
  display: "swap",
});

export const quicksand = Quicksand({
  subsets: ["latin", "vietnamese"],
  variable: "--font-quicksand",
  display: "swap",
});

export const ibmPlexSans = IBM_Plex_Sans({
  subsets: ["latin", "vietnamese"],
  weight: ["400", "500", "600", "700"],
  variable: "--font-ibm-plex-sans",
  display: "swap",
});

/** All variable classes, applied to <html> by the root layout. */
export const storefrontFontVariables = [
  bodoniModa.variable,
  sourceSans3.variable,
  nunito.variable,
  inter.variable,
  playfairDisplay.variable,
  cormorantGaramond.variable,
  sourceSerif4.variable,
  barlow.variable,
  quicksand.variable,
  ibmPlexSans.variable,
].join(" ");
