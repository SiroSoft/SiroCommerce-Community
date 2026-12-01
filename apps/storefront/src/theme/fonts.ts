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
 * Subsets: the storefront ships en/vi/ja/de/zh locales, so the three
 * fonts that offer a vietnamese subset carry it (otherwise Vietnamese
 * copy falls back to a system sans). Bodoni Moda has no vietnamese
 * subset on Google Fonts, so it carries latin + latin-ext. No italics:
 * the storefront CSS uses no font-style: italic.
 *
 * SERVER ONLY: next/font loaders must live outside client components —
 * import this module from the root layout (a server component) only.
 */
import { Bodoni_Moda, Inter, Nunito, Source_Sans_3 } from "next/font/google";

export const bodoniModa = Bodoni_Moda({
  subsets: ["latin", "latin-ext"],
  weight: ["400", "500", "600", "700"],
  variable: "--font-bodoni-moda",
  display: "swap",
});

export const sourceSans3 = Source_Sans_3({
  subsets: ["latin", "vietnamese"],
  weight: ["400", "600", "700"],
  variable: "--font-source-sans-3",
  display: "swap",
});

export const nunito = Nunito({
  subsets: ["latin", "vietnamese"],
  weight: ["400", "600", "700", "800"],
  variable: "--font-nunito",
  display: "swap",
});

export const inter = Inter({
  subsets: ["latin", "vietnamese"],
  weight: ["400", "500", "600", "700"],
  variable: "--font-inter",
  display: "swap",
});

/** All four variable classes, applied to <html> by the root layout. */
export const storefrontFontVariables = [
  bodoniModa.variable,
  sourceSans3.variable,
  nunito.variable,
  inter.variable,
].join(" ");
