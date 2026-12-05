import { NAV_GROUPS } from "@/components/admin-nav";

export interface PaletteEntry {
  href: string;
  label: string;
  keywords: string;
  groupId: string;
  groupLabel: string;
  capability?: string;
  roles?: readonly string[];
}

export interface PaletteGroup {
  id: string;
  label: string;
  entries: PaletteEntry[];
}

export interface PaletteQuickAction {
  id: string;
  label: string;
  keywords: string;
  href?: string;
  tour?: boolean;
  capability?: string;
  roles?: readonly string[];
}

const EXTRA_KEYWORDS: Record<string, string> = {
  "/": "home overview stats",
  "/action-center": "rescue smart execute",
  "/launch": "setup onboarding checklist",
  "/reporting": "analytics funnel export",
  "/orders": "sales purchase fulfill refund",
  "/fulfillment": "ship track pack allocate",
  "/pickup-points": "click collect handover counter",
  "/products": "catalog items sku create new",
  "/categories": "taxonomy",
  "/inventory": "stock warehouse levels",
  "/vendors": "suppliers",
  "/commerce": "coupons promotions lifecycle",
  "/users": "customers accounts people",
  "/b2b": "companies quotes wholesale",
  "/campaigns": "marketing messages",
  "/flash-sales": "deals promo",
  "/gift-cards": "gift voucher wallet store credit",
  "/ai-copilot": "ai suggestions",
  "/storefront/theme": "theme builder design tokens publish storefront",
  "/storefront/themes": "theme catalog templates",
  "/pages": "cms content",
  "/posts": "blog cms content",
  "/media": "images files upload",
  "/search-seo": "sitemap synonyms redirects",
  "/finance": "payments invoices reconcile money",
  "/tax": "tax rules vat",
  "/subscriptions": "recurring plans renew",
  "/extensions": "plugins modules affiliate install",
  "/configuration": "settings scope",
  "/settings": "preferences",
  "/operations": "jobs reconcile scheduled",
  "/help": "help guide tour faq shortcuts support docs",
  "/api-docs": "api docs openapi swagger reference endpoints developer",
  "/admin-workbench": "bulk workflows approvals",
  "/parity": "health checks diagnostics",
};

const EXTRA_ENTRIES: Record<string, Array<{ href: string; label: string; keywords: string }>> = {
  storefront: [
    { href: "/storefront/theme", label: "Theme builder", keywords: "theme builder design tokens publish storefront" },
  ],
};

function entry(
  groupId: string,
  groupLabel: string,
  href: string,
  label: string,
  keywords: string,
  capability?: string,
  roles?: readonly string[],
): PaletteEntry {
  return { href, label, keywords, groupId, groupLabel, capability, roles };
}

function uniqueByRoute(entries: PaletteEntry[]): PaletteEntry[] {
  const seen = new Set<string>();
  return entries.filter((item) => {
    const key = `${item.href}|${item.label}`;
    if (seen.has(key)) return false;
    seen.add(key);
    return true;
  });
}

export const PALETTE_GROUPS: readonly PaletteGroup[] = NAV_GROUPS.map((group) => {
  const entries: PaletteEntry[] = [
    entry(
      group.id,
      group.label,
      group.href,
      `${group.label} overview`,
      `${group.id} ${group.label} ${group.href} ${EXTRA_KEYWORDS[group.href] ?? ""}`,
      group.capability,
      group.roles,
    ),
  ];

  for (const item of group.items) {
    entries.push(
      entry(
        group.id,
        group.label,
        item.href,
        item.label,
        `${item.label} ${group.label} ${item.href} ${EXTRA_KEYWORDS[item.href] ?? ""}`,
        item.capability,
        item.roles,
      ),
    );
  }

  for (const extra of EXTRA_ENTRIES[group.id] ?? []) {
    entries.push(
      entry(
        group.id,
        group.label,
        extra.href,
        extra.label,
        `${extra.keywords} ${group.label} ${extra.href}`,
        group.capability,
        group.roles,
      ),
    );
  }

  return { id: group.id, label: group.label, entries: uniqueByRoute(entries) };
});

export const PALETTE_QUICK_ACTIONS: readonly PaletteQuickAction[] = [
  { id: "new-order", label: "New order", keywords: "create order draft cs", href: "/orders", capability: "orders" },
  { id: "new-product", label: "New product", keywords: "create catalog item", href: "/products", capability: "products" },
  { id: "new-coupon", label: "New coupon", keywords: "create promotion discount", href: "/commerce", capability: "coupons" },
  { id: "publish-theme", label: "Publish theme", keywords: "theme go live publish", href: "/storefront/theme", capability: "cms" },
  { id: "reconcile-payments", label: "Reconcile payments", keywords: "finance capture fix", href: "/finance", capability: "finance" },
  { id: "run-scheduled-ops", label: "Run scheduled ops", keywords: "jobs retry ops", href: "/operations", capability: "operations" },
  { id: "create-product", label: "Create product", keywords: "new product add catalog item", href: "/products", capability: "products" },
  { id: "view-orders", label: "View orders", keywords: "orders sales list fulfil", href: "/orders", capability: "orders" },
  { id: "open-extensions", label: "Open extensions", keywords: "extensions plugins modules install", href: "/extensions", roles: ["owner", "admin"] },
  { id: "open-theme-builder", label: "Open theme builder", keywords: "theme builder design storefront publish", href: "/storefront/theme", capability: "cms" },
  { id: "guided-tour", label: "Start guided tour", keywords: "tour guide walkthrough help onboarding", tour: true },
  { id: "open-help", label: "Open help center", keywords: "help guide faq shortcuts support", href: "/help" },
  { id: "open-api-docs", label: "Open API reference", keywords: "api docs openapi swagger endpoints developer", href: "/api-docs", roles: ["owner", "admin"] },
];

export function fuzzyMatch(haystack: string, needle: string): boolean {
  const text = haystack.toLowerCase();
  const query = needle.toLowerCase().trim();
  if (!query) return true;
  if (text.includes(query)) return true;
  let position = 0;
  for (const char of query) {
    position = text.indexOf(char, position);
    if (position === -1) return false;
    position += 1;
  }
  return true;
}
