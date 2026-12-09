import { readFileSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";
import { healThemeHref } from "@/lib/theme-href";

/**
 * Theme gate (audit P0-2): every href a free theme package ships must
 * resolve to a real storefront route. Nav/footer/banner hrefs used to
 * point at /collections, /size-guide, /category/clothing etc. — 404s that
 * Next prefetched on every page. Pro packages are gated by their own lane.
 */
const FREE_THEMES = ["fashion", "pharmacy", "fnb", "atelier-noir", "apothecary-calm"] as const;
const CANONICAL_CATEGORIES = new Set(["apparel", "home-living", "personal-care", "food-beverage"]);
// CMS pages the demo seed publishes (DemoSeedService::PAGE_SLUGS).
const SEEDED_PAGES = new Set([
  "about", "shipping", "returns", "contact", "support", "faq", "privacy",
  "terms", "cookie-policy", "journal", "size-guide", "delivery", "warranty", "about-us",
]);
const STATIC_ROUTES = new Set([
  "/", "/search", "/blog", "/account", "/cart", "/checkout", "/quote",
  "/register", "/forgot-password", "/offline",
]);

function isRealRoute(href: string): boolean {
  const path = href.split(/[?#]/)[0] ?? "";
  if (STATIC_ROUTES.has(path)) return true;
  if (path.startsWith("/category/")) return CANONICAL_CATEGORIES.has(path.slice("/category/".length));
  if (path.startsWith("/pages/")) return SEEDED_PAGES.has(path.slice("/pages/".length));
  if (path.startsWith("/product/")) return path.length > "/product/".length;
  if (path.startsWith("/blog/")) return path.length > "/blog/".length;
  if (path.startsWith("/media/")) return true; // preview_url asset, served from public/media
  return false;
}

function collectHrefs(value: unknown, out: string[] = []): string[] {
  if (Array.isArray(value)) {
    for (const entry of value) collectHrefs(entry, out);
  } else if (value && typeof value === "object") {
    for (const [key, entry] of Object.entries(value as Record<string, unknown>)) {
      if ((key === "href" || key.endsWith("_url")) && typeof entry === "string" && entry.startsWith("/")) out.push(entry);
      else collectHrefs(entry, out);
    }
  }
  return out;
}

function luminance(hex: string): number {
  const channels = [1, 3, 5].map((index) => parseInt(hex.slice(index, index + 2), 16) / 255)
    .map((channel) => (channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4));
  return 0.2126 * channels[0]! + 0.7152 * channels[1]! + 0.0722 * channels[2]!;
}

function contrast(a: string, b: string): number {
  const [lighter, darker] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (lighter! + 0.05) / (darker! + 0.05);
}

describe("theme packages", () => {
  it.each(FREE_THEMES)("%s ships only hrefs that resolve to real routes", (theme) => {
    const pkg = JSON.parse(readFileSync(join(process.cwd(), "..", "..", "examples", "themes", theme, "theme.json"), "utf8")) as Record<string, unknown>;
    const hrefs = collectHrefs(pkg);
    expect(hrefs.length).toBeGreaterThan(5);
    expect(hrefs.filter((href) => !isRealRoute(href))).toEqual([]);
  });

  it.each(FREE_THEMES)("%s accent meets WCAG AA contrast on paper and surface", (theme) => {
    const pkg = JSON.parse(readFileSync(join(process.cwd(), "..", "..", "examples", "themes", theme, "theme.json"), "utf8")) as {
      tokens: { colors: Record<string, string> };
    };
    const { accent, paper, surface } = pkg.tokens.colors;
    expect(contrast(accent!, surface!)).toBeGreaterThanOrEqual(4.5);
    expect(contrast(accent!, paper!)).toBeGreaterThanOrEqual(4.5);
    expect(contrast("#FFFFFF", accent!)).toBeGreaterThanOrEqual(4.5);
  });
});

describe("healThemeHref", () => {
  it("maps legacy theme hrefs to real routes", () => {
    expect(healThemeHref("/collections")).toBe("/search");
    expect(healThemeHref("/collection/tailored-layers")).toBe("/search");
    expect(healThemeHref("/collections/coffee-subscription")).toBe("/account#subscriptions");
    expect(healThemeHref("/size-guide")).toBe("/pages/size-guide");
    expect(healThemeHref("/shipping")).toBe("/pages/shipping");
    expect(healThemeHref("/pharmacist-advice")).toBe("/pages/contact");
    expect(healThemeHref("/refills")).toBe("/account#subscriptions");
    expect(healThemeHref("/pickup")).toBe("/pages/delivery");
    expect(healThemeHref("/category/clothing")).toBe("/category/apparel");
    expect(healThemeHref("/category/tailoring")).toBe("/category/apparel");
    expect(healThemeHref("/category/evening")).toBe("/category/apparel");
    expect(healThemeHref("/category/medicines")).toBe("/category/personal-care");
    expect(healThemeHref("/category/health")).toBe("/category/personal-care");
    expect(healThemeHref("/category/coffee")).toBe("/category/food-beverage");
    expect(healThemeHref("/category/unknown-thing")).toBe("/category/unknown-thing");
  });

  it("leaves real routes and external URLs untouched", () => {
    expect(healThemeHref("/category/apparel")).toBe("/category/apparel");
    expect(healThemeHref("/search?tag=new")).toBe("/search?tag=new");
    expect(healThemeHref("/pages/about")).toBe("/pages/about");
    expect(healThemeHref("https://example.com/x")).toBe("https://example.com/x");
  });
});
