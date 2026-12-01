"use client";

import Link from "next/link";
import { ChevronLeft, LogOut } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { Separator } from "@/components/ui/separator";
import { useAuth } from "@/hooks/use-auth";
import { useI18n } from "@/providers/i18n-provider";
import { APP_NAME, LOGO_SRC } from "@/lib/constants";
import { AdminNav } from "@/components/admin-nav";

interface SidebarProps {
  collapsed: boolean;
  onToggle: () => void;
}

export function Sidebar({ collapsed, onToggle }: SidebarProps) {
  const { logout } = useAuth();
  const { t } = useI18n();

  return (
    <aside
      data-tour="sidebar"
      className={cn(
        "fixed left-0 top-0 z-40 hidden h-screen flex-col border-r bg-sidebar transition-all duration-300 lg:flex",
        collapsed ? "w-16" : "w-60",
      )}
    >
      <div className={cn("flex h-14 items-center border-b border-sidebar-border px-4 gap-2", collapsed && "justify-center")}>
        <Link href="/" className="flex items-center gap-2 truncate">
          <img src={LOGO_SRC} alt={t("a11y.appLogo")} className="h-7 w-7 shrink-0" />
          {!collapsed && <span className="text-sm font-bold text-sidebar-foreground">{APP_NAME}</span>}
        </Link>
        <Button
          variant="ghost"
          size="icon"
          onClick={onToggle}
          className={cn("ml-auto text-sidebar-foreground hover:bg-sidebar-accent", collapsed && "ml-0")}
          aria-label={collapsed ? t("a11y.expandSidebar") : t("a11y.collapseSidebar")}
        >
          <ChevronLeft className={cn("h-4 w-4 transition-transform", collapsed && "rotate-180")} />
        </Button>
      </div>

      <nav className="flex-1 overflow-y-auto p-2">
        <AdminNav collapsed={collapsed} />
      </nav>

      <Separator className="bg-sidebar-border" />

      <div className="p-2">
        <Button
          variant="ghost"
          size="sm"
          onClick={() => logout()}
          className={cn(
            "w-full justify-start text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-foreground active:scale-[0.98]",
            collapsed && "justify-center px-2",
          )}
        >
          <LogOut className="h-4 w-4 shrink-0" />
          {!collapsed && <span className="ml-3">{t("common.logout")}</span>}
        </Button>
      </div>
    </aside>
  );
}
