import { describe, expect, it } from "vitest";
import { productCopyFor, productCopySlugs } from "@/lib/product-copy";

// The 30 seeded demo products (B2cCatalogSeeder slugs). Every non-English
// locale must carry a name + description for each, or that locale falls
// back to English product copy inside localized chrome.
const SEEDED_SLUGS = [
  "broad-spectrum-spf50-sunscreen",
  "brushed-wool-throw-blanket",
  "calming-rosehip-body-wash",
  "ceremonial-grade-matcha",
  "dried-lotus-seed-tea",
  "fsc-oak-desk-tray",
  "gentle-green-tea-facial-cleanser",
  "gift-wrapping-service",
  "hand-thrown-stoneware-bowl",
  "home-brew-guide-ebook",
  "jasmine-oolong-tea",
  "lined-leather-utility-sling",
  "linen-mandarin-shirt",
  "linen-starter-set",
  "linen-tie-front-blouse",
  "melange-wool-overshirt",
  "morning-ritual-gift-set",
  "natural-latex-mattress",
  "organic-cotton-crew-tee",
  "packable-rope-sun-hat",
  "refillable-bamboo-toothbrush-set",
  "rigid-indigo-denim-trousers",
  "shea-repair-hand-cream",
  "single-origin-arabica-coffee",
  "single-origin-cacao-drinking-chocolate",
  "speckled-stoneware-serving-jug",
  "stainless-steel-flask-500ml",
  "stonewashed-linen-bedding-set",
  "structured-canvas-tote",
  "wildflower-honey-jar",
];

describe("demo product copy overlay", () => {
  it("covers every seeded slug in vi/ja/de/zh with non-empty copy", () => {
    for (const locale of ["vi", "ja", "de", "zh"] as const) {
      const slugs = productCopySlugs(locale);
      expect(slugs.length).toBe(30);
      for (const slug of slugs) {
        const entry = productCopyFor(slug, locale);
        expect(entry?.name.trim()).toBeTruthy();
        expect(entry?.description.trim()).toBeTruthy();
      }
    }
  });

  it("keeps the same slug set across all four overlay locales", () => {
    const sets = (["vi", "ja", "de", "zh"] as const).map((locale) =>
      [...productCopySlugs(locale)].sort(),
    );
    const first = sets[0] ?? [];
    for (const set of sets.slice(1)) expect(set).toEqual(first);
    for (const slug of SEEDED_SLUGS) {
      if (first.includes(slug)) continue;
      // A seeded slug missing from the overlay would show English copy;
      // fail loudly so the overlay is extended with the seed.
      throw new Error(`seeded slug missing from product-copy overlay: ${slug}`);
    }
  });

  it("localizes the gift wrapping service the home editorial features", () => {
    expect(productCopyFor("gift-wrapping-service", "vi")?.name).toBe("Dịch vụ gói quà");
    expect(productCopyFor("gift-wrapping-service", "vi")?.description).toContain("giấy linen");
  });

  it("leaves English and unknown slugs to database copy", () => {
    expect(productCopyFor("gift-wrapping-service", "en")).toBeUndefined();
    expect(productCopyFor("merchant-own-product", "vi")).toBeUndefined();
  });
});
