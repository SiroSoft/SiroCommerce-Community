"use client";

import { useEffect, useCallback, useRef } from "react";
import { useAuth } from "@/hooks/use-auth";
import { X, LogOut } from "lucide-react";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { useI18n } from "@/providers/i18n-provider";
import { APP_NAME } from "@/lib/constants";
import { AdminNav } from "@/components/admin-nav";

interface MobileSidebarProps {
  open: boolean;
  onClose: () => void;
}

export function MobileSidebar({ open, onClose }: MobileSidebarProps) {
  const { logout } = useAuth();
  const { t } = useI18n();
  const closeButtonRef = useRef<HTMLButtonElement>(null);
  const wasOpen = useRef(false);

  const handleKeyDown = useCallback((e: KeyboardEvent) => {
    if (e.key === "Escape" && open) onClose();
  }, [open, onClose]);

  useEffect(() => {
    if (open) {
      wasOpen.current = true;
      document.addEventListener("keydown", handleKeyDown);
      closeButtonRef.current?.focus();
      return () => document.removeEventListener("keydown", handleKeyDown);
    }
    if (wasOpen.current) document.getElementById("mobile-nav-trigger")?.focus();
  }, [open, handleKeyDown]);

  return (
    <>
      {open && (
        <div className="fixed inset-0 z-50 bg-black/50 lg:hidden" onClick={onClose} aria-label={t("a11y.closeOverlay")} role="presentation" />
      )}
      <aside
        className={cn(
          "fixed inset-y-0 left-0 z-50 w-60 overflow-y-auto bg-sidebar p-4 pb-24 transition-transform lg:hidden",
          open ? "translate-x-0" : "-translate-x-full",
        )}
        aria-label={t("a11y.mobileNav")}
        aria-hidden={!open}
        aria-modal="true"
        inert={!open ? true : undefined}
        aria-labelledby="mobile-nav-title"
        role="dialog"
      >
        <div className="mb-6 flex items-center justify-between">
          <span id="mobile-nav-title" className="text-sm font-bold text-sidebar-foreground">{APP_NAME}</span>
          <Button ref={closeButtonRef} variant="ghost" size="icon" onClick={onClose} className="text-sidebar-foreground hover:bg-sidebar-accent" aria-label={t("a11y.closeNav")}>
            <X className="h-4 w-4" />
          </Button>
        </div>

        <AdminNav onNavigate={onClose} />

        <div className="fixed bottom-4 left-4 right-4 z-10 w-52">
          <button
            type="button"
            aria-label={t("common.logout")}
            onClick={() => { logout(); onClose(); }}
            className="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm font-medium text-sidebar-muted transition-colors hover:bg-sidebar-accent hover:text-sidebar-foreground active:scale-[0.98]"
          >
            <LogOut className="h-4 w-4" />
            {t("common.logout")}
          </button>
        </div>
      </aside>
    </>
  );
}
