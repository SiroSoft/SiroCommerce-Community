"use client";

import { CircleHelp, ExternalLink, Menu, Moon, Sun, ChevronRight, Zap } from "lucide-react";
import { tourForPath, useTour } from "@/components/guided-tour";
import { useTheme } from "next-themes";
import { usePathname } from "next/navigation";
import { Button } from "@/components/ui/button";
import { UserNav } from "@/layouts/user-nav";
import { LocaleSwitcher } from "@/components/locale-switcher";
import { AdminScopeSwitcher } from "@/components/admin-scope-switcher";
import { useI18n } from "@/providers/i18n-provider";
import { cn } from "@/lib/utils";
import { AdminGlobalSearch } from "@/components/admin-global-search";
import { AdminNotificationsBell } from "@/components/admin-notifications-bell";
import { openCommandPalette } from "@/components/command-palette-storage";

// Same storefront base URL as the CMS pages list (pages/page.tsx).
const STOREFRONT_URL = (process.env.NEXT_PUBLIC_STOREFRONT_URL || "https://ecommerce.sirophp.com").replace(/\/+$/, "");

interface HeaderProps {
  onMenuToggle: () => void;
}

// Route segments arrive URL-encoded (e.g. an extension id "siro/abandoned-cart"
// is "siro%2Fabandoned-cart" in the path). Decode for display; a malformed
// segment falls back to the raw text instead of throwing.
function decodeSegment(segment: string): string {
  try {
    return decodeURIComponent(segment);
  } catch {
    return segment;
  }
}

export function Header({ onMenuToggle }: HeaderProps) {
  const { theme, setTheme } = useTheme();
  const pathname = usePathname();
  const { t } = useI18n();
  const tour = useTour();
  const pageTour = tourForPath(pathname);

  return (
    <header className="sticky top-0 z-30 flex h-14 items-center gap-2 border-b bg-background px-3 sm:gap-4 sm:px-4 lg:px-6">
      <Button id="mobile-nav-trigger" variant="ghost" size="icon" onClick={onMenuToggle} className="lg:hidden" aria-label={t("a11y.openNav")}>
        <Menu className="h-5 w-5" />
      </Button>

      <nav aria-label={t("a11y.breadcrumb")} className="hidden md:flex items-center gap-1 text-sm text-muted-foreground">
        <ol className="flex items-center gap-1">
          <li className="shrink-0"><a href="/" className={cn(pathname === "/" && "text-foreground font-medium")} aria-current={pathname === "/" ? "page" : undefined}>{t("common.dashboard")}</a></li>
          {pathname !== "/" && pathname.split("/").filter(Boolean).map((segment, i, arr) => {
            const label = decodeSegment(segment);
            // Humanize slugs ("action-center" -> "Action center") but never
            // mangle identifiers: a segment containing a digit is a code/id
            // ("HD26-00006"), so its hyphens are part of the identifier.
            const text = /\d/.test(label)
              ? label.charAt(0).toUpperCase() + label.slice(1)
              : label.charAt(0).toUpperCase() + label.slice(1).replace(/-/g, " ");
            const last = i === arr.length - 1;
            return (
              <li key={`${segment}-${i}`} className="flex items-center gap-1">
                <ChevronRight className="h-3 w-3 shrink-0" aria-hidden="true" />
                <span className={cn("whitespace-nowrap", last && "max-w-64 truncate text-foreground font-medium")} aria-current={last ? "page" : undefined}>
                  {text}
                </span>
              </li>
            );
          })}
        </ol>
      </nav>

      <AdminGlobalSearch />

      <Button variant="outline" size="sm" onClick={openCommandPalette} aria-label="Quick actions" className="hidden gap-2 sm:inline-flex">
        <Zap className="h-4 w-4" aria-hidden="true" />
        <span className="hidden 2xl:inline">Quick actions</span>
      </Button>

      <div className="flex-1" />

      <AdminScopeSwitcher />

      <LocaleSwitcher />

      <Button
        variant="ghost"
        size="sm"
        onClick={() => tour.start(pageTour.id, pageTour.steps)}
        aria-label="Take the guided tour"
        className="gap-2"
      >
        <CircleHelp className="h-4 w-4" />
        <span className="hidden 2xl:inline">Guide tour</span>
      </Button>

      <Button
        variant="ghost"
        size="icon"
        onClick={() => setTheme(theme === "dark" ? "light" : "dark")}
        aria-label={theme === "dark" ? t("a11y.switchToLight") : t("a11y.switchToDark")}
      >
        <Sun className={cn("h-5 w-5", theme === "dark" && "hidden")} />
        <Moon className={cn("h-5 w-5", theme !== "dark" && "hidden")} />
      </Button>

      <Button variant="ghost" size="icon" asChild>
        <a href={STOREFRONT_URL} target="_blank" rel="noopener noreferrer" aria-label="Visit shop (opens in a new tab)">
          <ExternalLink className="h-5 w-5" aria-hidden="true" />
        </a>
      </Button>

      <AdminNotificationsBell />

      <UserNav />
    </header>
  );
}
