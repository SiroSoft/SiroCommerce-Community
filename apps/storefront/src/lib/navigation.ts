import type { StorefrontCopy } from "./i18n";

export type NavigationItem = { label: string; href: string };

/** Catalog category slugs that must always resolve to a real, localized destination. */
export const CATEGORY_NAVIGATION: readonly NavigationItem[] = [
  { label: "", href: "/category/apparel" },
  { label: "", href: "/category/home-living" },
  { label: "", href: "/category/personal-care" },
  { label: "", href: "/category/food-beverage" },
];

const slugKey = (href: string) => {
  const slug = href.split("?")[0]!.split("/").filter(Boolean).pop() ?? "";
  const key = `category_${slug.replace(/[^a-z0-9]+/gi, "_").toLowerCase()}`;
  return key as keyof StorefrontCopy["navigation"];
};

/**
 * Merchant navigation labels are authored in the catalog language. The UI locale
 * owns what a shopper reads, so labels are translated per locale when a
 * translation exists and the merchant label is kept otherwise.
 */
export function localizeNavigation(items: readonly NavigationItem[], text: StorefrontCopy["navigation"], themeCopy?: Record<string, string>): NavigationItem[] {
  return items.map((item) => {
    // Theme-authored label translation wins over the category-slug name:
    // "Clothing" -> /category/apparel should read "Quần áo", not the
    // category name "Thời trang" (and "Coffee" must not become
    // "Food & Beverage").
    const byLabel = themeCopy?.[item.label];
    if (byLabel) return { ...item, label: byLabel };
    const translated = text[slugKey(item.href)] as string | undefined;
    return translated ? { ...item, label: translated } : item;
  });
}

const CATEGORY_NAME_KEYS: Record<string, string> = {
  apparel: "apparel",
  "home-living": "homeLiving",
  "personal-care": "personalCare",
  "food-beverage": "foodBeverage",
};

/**
 * Shopper-facing category name in the UI locale — the same family as
 * localizeNavigation (header) and the category page (copy.category.names),
 * but for every other surface that shows a category: product cards, the PDP
 * buy box + breadcrumbs, the collection directory, the buyer assistant, the
 * compare table, the campaign hero and search suggestions. Merchant category
 * names are authored in the catalog language (EN); without this, a JA/VI
 * page shows an English category name next to translated copy. Falls back
 * to the navigation key, then to the merchant name, then to the slug.
 */
export function localizeCategoryName(slug: string, fallback: string | undefined, copy: StorefrontCopy): string {
  const names = copy.category.names as Record<string, string | undefined>;
  const camel = CATEGORY_NAME_KEYS[slug];
  const fromNames = camel ? names[camel] : undefined;
  if (fromNames) return fromNames;
  const fromNav = copy.navigation[slugKey(`/category/${slug}`)] as string | undefined;
  if (fromNav) return fromNav;
  return fallback ?? slug;
}

export function resolveNavigation(configured: readonly NavigationItem[] | undefined, text: StorefrontCopy["navigation"], themeCopy?: Record<string, string>): NavigationItem[] {
  const items = configured && configured.length > 0 ? configured : CATEGORY_NAVIGATION;
  return localizeNavigation(items, text, themeCopy);
}