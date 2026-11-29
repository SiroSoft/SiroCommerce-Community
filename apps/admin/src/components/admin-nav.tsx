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
  ClipboardList,
  CreditCard,
  FileText,
  Image,
  LayoutDashboard,
  Megaphone,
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
  Users,
  Workflow,
  Zap,
} from "lucide-react";
import { cn } from "@/lib/utils";
import { useAuth } from "@/hooks/use-auth";
import { canOperateMerchant, canUseRoute } from "@/modules/merchant/permissions";

type Capability = Parameters<typeof canOperateMerchant>[1];
type Icon = typeof LayoutDashboard;
type NavItem = { href: string; label: string; icon: Icon; capability?: Capability; roles?: readonly string[] };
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
      { href: "/fulfillment", label: "Fulfillment", icon: Truck, capability: "inventory" },
      { href: "/pickup-points", label: "Pickup points", icon: Truck, capability: "inventory" },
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
      { href: "/inventory", label: "Inventory", icon: Boxes, capability: "inventory" },
      { href: "/vendors", label: "Vendors", icon: Store, capability: "products" },
      { href: "/commerce", label: "Commerce management", icon: SlidersHorizontal, capability: "products" },
    ],
  },
  {
    id: "customers",
    href: "/users",
    label: "Customers",
    icon: Users,
    capability: "users",
    items: [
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
      { href: "/media", label: "Media library", icon: Image, capability: "cms" },
      { href: "/search-seo", label: "Search SEO", icon: BarChart3, capability: "seo" },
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
      { href: "/configuration", label: "Configuration", icon: SlidersHorizontal, roles: ["owner", "admin"] },
      { href: "/settings", label: "Settings", icon: Settings, roles: ["owner", "admin"] },
      { href: "/operations", label: "Operations", icon: Activity, capability: "operations" },
      { href: "/admin-workbench", label: "Admin workbench", icon: Workflow, capability: "admin_workbench" },
      { href: "/parity", label: "Parity diagnostics", icon: ShieldCheck },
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
  const { user } = useAuth();
  const visible = NAV_GROUPS.filter((group) => allowed(group, user));
  const [expanded, setExpanded] = useState<Set<string>>(() => new Set());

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
                      <span className="truncate">{item.label}</span>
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
