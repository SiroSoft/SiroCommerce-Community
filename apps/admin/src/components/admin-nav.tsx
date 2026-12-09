"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState } from "react";
import {
  Activity,
  BarChart3,
  Blocks,
  Boxes,
  Building2,
  ChevronDown,
  CircleHelp,
  ClipboardList,
  Code2,
  CreditCard,
  FileText,
  Image,
  LayoutDashboard,
  Gavel,
  Megaphone,
  Rss,
  Package,
  Paintbrush,
  Rocket,
  Settings,
  ShieldCheck,
  ShoppingCart,
  SlidersHorizontal,
  Sparkles,
  Store,
  Tags,
  Truck,
  Upload,
  Users,
  Wallet,
  Workflow,
  Zap,
} from "lucide-react";
import { cn } from "@/lib/utils";
import { useAuth } from "@/hooks/use-auth";
import { useI18nOptional, type TranslationKey } from "@/providers/i18n-provider";
import { canOperateMerchant, canUseRoute } from "@/modules/merchant/permissions";

type Capability = Parameters<typeof canOperateMerchant>[1];
type Icon = typeof LayoutDashboard;
type NavItem = { href: string; label: string; labelKey?: TranslationKey; icon: Icon; capability?: Capability; roles?: readonly string[] };
type NavGroup = NavItem & { id: string; items: NavItem[] };

export const NAV_GROUPS: readonly NavGroup[] = [
  {
    id: "overview",
    href: "/",
    label: "Dashboard",
    icon: LayoutDashboard,
    items: [
      { href: "/action-center", label: "Action Center", icon: ClipboardList, roles: ["owner", "admin"] },
      { href: "/launch", label: "Launch checklist", icon: Rocket, capability: "products" },
      { href: "/reporting", label: "Reporting", icon: BarChart3, capability: "reports" },
    ],
  },
  {
    id: "orders",
    href: "/orders",
    label: "Orders",
    icon: ShoppingCart,
    capability: "orders",
    items: [
      { href: "/pos", label: "Point of sale", icon: Store, roles: ["owner", "admin"] },
      { href: "/fulfillment", label: "Fulfillment", icon: Truck, capability: "inventory" },
      { href: "/pickup-points", label: "Pickup points", icon: Truck, capability: "inventory" },
      { href: "/table-rate", label: "Table rate shipping", icon: Truck, roles: ["owner", "admin"] },
      { href: "/shippo-shipping", label: "Shippo shipping", icon: Truck, roles: ["owner", "admin"] },
      { href: "/sms-notifications", label: "SMS notifications", icon: Megaphone, roles: ["owner", "admin"] },
      { href: "/shopify-connector", label: "Shopify connector", icon: Store, roles: ["owner", "admin"] },
      { href: "/square-payments", label: "Square Payments", icon: CreditCard, roles: ["owner", "admin"] },
      { href: "/adyen-payments", label: "Adyen payments", labelKey: "adyen.title", icon: CreditCard, roles: ["owner", "admin"] },
    ],
  },
  {
    id: "catalog",
    href: "/products",
    label: "Catalog",
    icon: Package,
    capability: "products",
    items: [
      { href: "/categories", label: "Categories", icon: Tags, capability: "products" },
      { href: "/bulk-import", label: "Bulk product import", icon: Upload, roles: ["owner", "admin"] },
      { href: "/inventory", label: "Inventory", icon: Boxes, capability: "inventory" },
      { href: "/vendors", label: "Vendors", icon: Store, capability: "products" },
      { href: "/commerce", label: "Commerce management", icon: SlidersHorizontal, capability: "products" },
    ],
  },
  {
    id: "customers",
    href: "/customers",
    label: "Customers",
    icon: Users,
    capability: "users",
    items: [
      { href: "/users", label: "Staff users", icon: Users, capability: "users" },
      { href: "/customer-wallet", label: "Customer wallet", icon: Wallet, roles: ["owner", "admin"] },
      { href: "/b2b", label: "B2B operations", icon: Building2, capability: "b2b" },
    ],
  },
  {
    id: "marketing",
    href: "/campaigns",
    label: "Marketing",
    icon: Megaphone,
    capability: "campaigns",
    items: [
      { href: "/flash-sales", label: "Flash sales", icon: Zap, capability: "products" },
      { href: "/gift-cards", label: "Gift cards & credit", icon: CreditCard, capability: "products" },
      { href: "/ai-copilot", label: "AI copilot queue", icon: Sparkles, capability: "products" },
      { href: "/product-feeds", label: "Product feeds", labelKey: "productFeeds.title", icon: Rss, roles: ["owner", "admin"] },
    ],
  },
  {
    id: "storefront",
    href: "/storefront/theme",
    label: "Storefront",
    icon: Paintbrush,
    capability: "cms",
    items: [
      { href: "/storefront/themes", label: "Theme catalog", icon: Paintbrush, capability: "cms" },
      { href: "/pages", label: "Pages", icon: FileText, capability: "cms" },
      { href: "/posts", label: "Posts", icon: FileText, capability: "cms" },
      { href: "/blog", label: "Blog", icon: FileText, roles: ["owner", "admin"] },
      { href: "/media", label: "Media library", icon: Image, capability: "cms" },
      { href: "/search-seo", label: "Search SEO", icon: BarChart3, capability: "seo" },
      { href: "/form-builder", label: "Form builder", icon: ClipboardList, roles: ["owner", "admin"] },
    ],
  },
  {
    id: "finance",
    href: "/finance",
    label: "Finance",
    icon: CreditCard,
    roles: ["owner", "admin", "finance"],
    items: [
      { href: "/tax", label: "Tax rules", icon: CreditCard, capability: "finance" },
      { href: "/subscriptions", label: "Subscriptions", icon: CreditCard, capability: "subscriptions" },
    ],
  },
  {
    id: "system",
    href: "/extensions",
    label: "System",
    icon: Blocks,
    roles: ["owner", "admin"],
    items: [
      { href: "/extensions", label: "Extensions", icon: Blocks, roles: ["owner", "admin"] },
      { href: "/product-auctions", label: "Product auctions", labelKey: "productAuctions.title", icon: Gavel, roles: ["owner", "admin"] },
      { href: "/configuration", label: "Configuration", icon: SlidersHorizontal, roles: ["owner", "admin"] },
      { href: "/settings", label: "Settings", icon: Settings, roles: ["owner", "admin"] },
      { href: "/operations", label: "Operations", icon: Activity, capability: "operations" },
      { href: "/admin-workbench", label: "Admin workbench", icon: Workflow, capability: "admin_workbench" },
      { href: "/gdpr-requests", label: "GDPR requests", icon: ShieldCheck, roles: ["owner", "admin"] },
      { href: "/parity", label: "Parity diagnostics", icon: ShieldCheck },
      { href: "/help", label: "Help center", icon: CircleHelp },
      { href: "/api-docs", label: "API reference", icon: Code2, roles: ["owner", "admin"] },
    ],
  },
];

function allowed(item: NavItem, user: ReturnType<typeof useAuth>["user"]): boolean {
  return (!item.capability || canOperateMerchant(user, item.capability)) && (!item.roles || canUseRoute(user, item.roles));
}

function isActive(pathname: string, href: string): boolean {
  return pathname === href || (href !== "/" && pathname.startsWith(href + "/"));
}

export function AdminNav({ collapsed = false, onNavigate }: { collapsed?: boolean; onNavigate?: () => void }) {
  const pathname = usePathname() || "/";
  const { user, isLoading } = useAuth();
  const i18n = useI18nOptional();
  const itemLabel = (item: NavItem): string =>
    item.labelKey && i18n ? i18n.t(item.labelKey) : item.label;
  const [expanded, setExpanded] = useState<Set<string>>(() => new Set());
  const visible = NAV_GROUPS.filter((group) => allowed(group, user));

  useEffect(() => {
    const active = visible.filter((group) => isActive(pathname, group.href) || group.items.some((item) => isActive(pathname, item.href)));
    if (active.length === 0) return;
    setExpanded((previous) => {
      const next = new Set(previous);
      active.forEach((group) => next.add(group.id));
      return next;
    });
    // `visible` is derived from stable group definitions and the current user.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pathname, user]);

  const toggle = (id: string) => {
    setExpanded((previous) => {
      const next = new Set(previous);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  };

  // The access token is memory-only: after a full reload `user` is null
  // until the refresh + me exchange completes, and filtering the nav on a
  // null user would briefly show a Dashboard-only sidebar. Render nothing
  // until auth resolves instead of flashing the wrong nav. (Only the
  // null-user window waits: once a user is set, the nav renders on that
  // user immediately. This return must stay AFTER every hook above — an
  // early return before useState / useEffect breaks the Rules of Hooks
  // once isLoading flips.)
  if (!user && isLoading) return null;

  return (
    <div className="space-y-1">
      {visible.map((group) => {
        const Icon = group.icon;
        const items = group.items.filter((item) => allowed(item, user));
        const groupActive = isActive(pathname, group.href) || items.some((item) => isActive(pathname, item.href));
        const open = !collapsed && (expanded.has(group.id) || groupActive);
        return (
          <div key={group.id}>
            <div className={cn("flex items-center rounded-lg", groupActive && "bg-sidebar-accent text-sidebar-foreground")}>
              <Link
                href={group.href}
                onClick={onNavigate}
                aria-label={collapsed ? group.label : undefined}
                title={collapsed ? group.label : undefined}
                aria-current={pathname === group.href ? "page" : undefined}
                className={cn(
                  "flex min-w-0 flex-1 items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium transition-all duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring active:scale-[0.98]",
                  groupActive ? "text-sidebar-foreground" : "text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-foreground",
                  collapsed && "justify-center px-2",
                )}
              >
                <Icon className="h-4 w-4 shrink-0" />
                {!collapsed && <span className="truncate">{group.label}</span>}
              </Link>
              {!collapsed && items.length > 0 && (
                <button
                  type="button"
                  aria-label={`${open ? "Collapse" : "Expand"} ${group.label}`}
                  aria-expanded={open}
                  onClick={() => toggle(group.id)}
                  className="mr-1 rounded-md p-1.5 text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <ChevronDown className={cn("h-3.5 w-3.5 transition-transform", open && "rotate-180")} />
                </button>
              )}
            </div>
            {open && (
              <div className="mt-1 space-y-1 border-l border-sidebar-border pl-3">
                {items.map((item) => {
                  const ChildIcon = item.icon;
                  const active = isActive(pathname, item.href);
                  return (
                    <Link
                      key={item.href}
                      href={item.href}
                      onClick={onNavigate}
                      aria-current={active ? "page" : undefined}
                      className={cn(
                        "flex items-center gap-3 rounded-lg px-3 py-1.5 text-sm transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring",
                        active ? "bg-sidebar-accent text-sidebar-foreground" : "text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-foreground",
                      )}
                    >
                      <ChildIcon className="h-3.5 w-3.5 shrink-0" />
                      <span className="truncate">{itemLabel(item)}</span>
                    </Link>
                  );
                })}
              </div>
            )}
          </div>
        );
      })}
    </div>
  );
}
