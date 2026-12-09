/**
 * Theme packages and older published configs carry hrefs that do not match
 * storefront routes (audit P0-2: /collections, /size-guide, /shipping,
 * /pharmacist-advice, /category/clothing all 404, and Next prefetches them
 * on every page). The packages are fixed at the source and a link-check
 * test guards them; this heal covers configs already published with the
 * old hrefs so shoppers never land on a 404 from nav/footer/banner links.
 *
 * Route truth: canonical categories are apparel / home-living /
 * personal-care / food-beverage (app/category/[slug]); CMS policy pages
 * live at /pages/<seeded slug>; everything else maps to the closest real
 * destination (search, account subscriptions, blog, contact page).
 */
const CMS_PAGE_SLUGS = new Set([
  "shipping", "returns", "contact", "about", "faq", "privacy",
  "cookie-policy", "support", "terms", "journal", "size-guide",
  "delivery", "warranty", "about-us",
]);

const EXACT_HEALS: Record<string, string> = {
  "/collections": "/search",
  "/categories": "/search",
  "/pharmacist-advice": "/pages/contact",
  "/health-guides": "/blog",
  "/refills": "/account#subscriptions",
  "/subscriptions": "/account#subscriptions",
  "/pickup": "/pages/delivery",
};

const CATEGORY_ALIASES: Record<string, string> = {
  clothing: "apparel",
  tailoring: "apparel",
  evening: "apparel",
  accessories: "personal-care",
  medicines: "personal-care",
  health: "personal-care",
  skincare: "personal-care",
  makeup: "personal-care",
  fragrance: "personal-care",
  coffee: "food-beverage",
  pantry: "food-beverage",
  gifts: "food-beverage",
  home: "home-living",
  living: "home-living",
};

const CANONICAL_CATEGORIES = new Set(["apparel", "home-living", "personal-care", "food-beverage"]);

export function healThemeHref(href: string): string {
  if (!href.startsWith("/") || href.startsWith("//")) return href;
  const [pathAndQuery, hash] = href.split("#", 2);
  const [path, query] = (pathAndQuery ?? "").split("?", 2);
  const suffix = `${query ? `?${query}` : ""}${hash ? `#${hash}` : ""}`;
  const exact = EXACT_HEALS[path ?? ""];
  if (exact) return exact;
  const bareSlug = (path ?? "").slice(1);
  if (CMS_PAGE_SLUGS.has(bareSlug)) return `/pages/${bareSlug}${suffix}`;
  if (path?.startsWith("/collection/") || path?.startsWith("/collections/")) {
    return path.includes("subscription") ? "/account#subscriptions" : "/search";
  }
  if (path?.startsWith("/category/")) {
    const slug = path.slice("/category/".length);
    if (CANONICAL_CATEGORIES.has(slug)) return href;
    const alias = CATEGORY_ALIASES[slug];
    // Unknown category slugs stay untouched: a merchant may route them
    // elsewhere; only the known theme-vertical aliases are healed. The
    // package link-check test keeps shipped themes on canonical slugs.
    return alias ? `/category/${alias}${suffix}` : href;
  }
  return href;
}
