import { readFileSync } from "node:fs";
import { resolve } from "node:path";
import { describe, expect, it } from "vitest";
import { getCopy } from "@/lib/i18n";
import { resolveNavigation } from "@/lib/navigation";
import { resolveHomepageSections } from "@/homepage/resolve-homepage";
import { verticalCopyFor } from "@/lib/theme-copy";

const FREE_THEMES = ["fashion", "pharmacy", "fnb", "atelier-noir", "apothecary-calm"] as const;
const LOCALIZABLE = new Set(["label", "title", "eyebrow", "description", "subtitle", "question", "answer", "copy", "badge", "note", "ctaLabel", "browseLabel", "exploreLabel"]);

function themePackage(key: string): Record<string, unknown> {
  return JSON.parse(readFileSync(resolve(process.cwd(), "..", "..", "examples", "themes", key, "theme.json"), "utf8")) as Record<string, unknown>;
}

function collectStrings(value: unknown, key: string | undefined, out: Set<string>): void {
  if (typeof value === "string") {
    if (key && LOCALIZABLE.has(key) && value.trim()) out.add(value);
    return;
  }
  if (Array.isArray(value)) { value.forEach((item) => collectStrings(item, undefined, out)); return; }
  if (value && typeof value === "object") {
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) collectStrings(v, k, out);
  }
}

describe("theme copy i18n (free-theme audit: nav/copy hard-coded English)", () => {
  it("every shipped theme string has a translation in all 5 locales", () => {
    const strings = new Set<string>();
    for (const key of FREE_THEMES) {
      const pkg = themePackage(key);
      collectStrings(pkg.navigation, undefined, strings);
      collectStrings(pkg.footer, undefined, strings);
      collectStrings(pkg.homepage, undefined, strings);
    }
    expect(strings.size).toBeGreaterThan(80);
    for (const locale of ["en", "vi", "ja", "de", "zh"] as const) {
      const dictionary = getCopy(locale).themeCopy as Record<string, string>;
      for (const value of strings) {
        expect(dictionary[value], `${locale} missing themeCopy for ${JSON.stringify(value)}`).toBeTruthy();
      }
    }
  });

  it("nav labels translate by label, not by category slug", () => {
    const vi = getCopy("vi");
    const nav = resolveNavigation(
      [{ label: "Clothing", href: "/category/apparel" }, { label: "Coffee", href: "/category/food-beverage" }, { label: "Refills", href: "/account#subscriptions" }],
      vi.navigation, vi.themeCopy,
    );
    expect(nav.map((item) => item.label)).toEqual(["Quần áo", "Cà phê", "Mua lại"]);
    const de = getCopy("de");
    expect(resolveNavigation([{ label: "Medicines", href: "/category/personal-care" }], de.navigation, de.themeCopy)[0]?.label).toBe("Medikamente");
  });

  it("homepage section copy localizes for the shopper locale", () => {
    const sections = resolveHomepageSections(
      [{ id: "b", type: "banner_grid", enabled: true, order: 20, props: { title: "From the daily table", banners: [{ title: "Coffee subscription", subtitle: "Freshly roasted beans delivered on your schedule.", href: "/account#subscriptions" }] } }],
      "vi",
    );
    const props = sections[0]?.props as { title: string; banners: { title: string; subtitle: string }[] };
    expect(props.title).toBe("Từ bàn ăn hằng ngày");
    expect(props.banners[0]?.title).toBe("Đăng ký cà phê định kỳ");
    expect(props.banners[0]?.subtitle).toBe("Hạt rang mới giao theo lịch của bạn.");
  });

  it("pharmacy and F&B get their own footer/search copy, not fashion copy", () => {
    const en = getCopy("en");
    const pharmacy = verticalCopyFor("pharmacy", "pharmacy", en);
    const fnb = verticalCopyFor("fnb", "fnb", en);
    expect(pharmacy.footerHeading).toContain("Health essentials");
    expect(pharmacy.searchTitle).toContain("medicines");
    expect(fnb.footerHeading).toContain("pantry");
    expect(fnb.bannerTitle).toBe("From the daily table");
    expect(verticalCopyFor("fashion", "fashion", en).footerHeading).toContain("edit");
    expect(verticalCopyFor("atelier-noir", "fashion", en).footerHeading).toContain("black");
    expect(verticalCopyFor("apothecary-calm", "pharmacy", en).footerHeading).toContain("pharmacist");
    for (const locale of ["vi", "ja", "de", "zh"] as const) {
      const copy = getCopy(locale);
      expect(verticalCopyFor("pharmacy", "pharmacy", copy).footerHeading).not.toBe(en.verticalCopy.pharmacy.footerHeading);
      expect(verticalCopyFor("fnb", "fnb", copy).searchTitle).not.toBe(en.verticalCopy.fnb.searchTitle);
    }
  });

  it("shared surfaces carry vertical copy, not fashion copy (re-audit P1-3)", () => {
    const en = getCopy("en");
    const leaks = ["Featured in this edit", "pieces", "selected for everyday living", "saved pieces", "Search the collection", "distinct edits", "quieter way to choose", "piece may no longer"];
    for (const key of ["pharmacy", "fnb", "apothecary-calm"] as const) {
      const vertical = verticalCopyFor(key, undefined, en);
      const surface = [vertical.categoryFeatured, vertical.catalogUnits, vertical.catalogSelectedFor, vertical.accountIntro, vertical.accountNote, vertical.searchPlaceholder, vertical.collectionDistinct, vertical.assistantTitle, vertical.notFoundCopy, vertical.searchCta].join(" ");
      for (const leak of leaks) expect(surface.toLowerCase(), `${key} leaks ${leak}`).not.toContain(leak.toLowerCase());
    }
    expect(verticalCopyFor("pharmacy", undefined, en).searchPlaceholder).toContain("medicines");
    expect(verticalCopyFor("fnb", undefined, en).categoryFeatured).toContain("menu");
    expect(verticalCopyFor("apothecary-calm", undefined, en).catalogUnits).toBe("items");
    // Every locale ships the shared-surface keys for every theme.
    for (const locale of ["en", "vi", "ja", "de", "zh"] as const) {
      const copy = getCopy(locale);
      for (const key of FREE_THEMES) {
        const vertical = verticalCopyFor(key, undefined, copy);
        for (const field of ["categoryPrefix", "categoryFeatured", "catalogUnits", "catalogSelectedFor", "accountIntro", "searchPlaceholder", "collectionTitle", "assistantTitle", "notFoundCopy", "searchCta"] as const) {
          expect(vertical[field], `${locale}/${key}/${field}`).toBeTruthy();
        }
      }
    }
  });
});
