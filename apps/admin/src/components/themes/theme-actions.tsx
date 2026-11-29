"use client";

import Link from "next/link";
import { useState } from "react";
import { CheckCircle2, Paintbrush, RefreshCw } from "lucide-react";
import { ConfirmDialog } from "@/components/confirm-dialog";
import { Button } from "@/components/ui/button";
import { idempotencyKey } from "@/services/merchant.service";
import {
  storefrontThemeService,
  themeCatalogAvailability,
  type EcosystemCatalogItem,
} from "@/services/storefront-theme.service";
import { themeApplyTarget } from "./theme-catalog-utils";

export function ThemeActions({
  item,
  onDetails,
  showDetails = true,
  showUpdate = true,
}: {
  item: EcosystemCatalogItem;
  onDetails: () => void;
  showDetails?: boolean;
  showUpdate?: boolean;
}) {
  const availability = themeCatalogAvailability(item);
  const applyTarget = themeApplyTarget(item);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");

  const applyTheme = async () => {
    if (!applyTarget || busy) return;
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const current = await storefrontThemeService.getConfig();
      const applied = await storefrontThemeService.applyPreset(current.version, applyTarget, idempotencyKey());
      await storefrontThemeService.publish(applied.version, idempotencyKey());
      setNotice(`${item.name} applied and published. Review it in the theme builder.`);
    } catch {
      setError("The theme could not be applied. Check storefront access and try again.");
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center gap-2">
        {applyTarget ? (
          <Button type="button" size="sm" disabled={busy} onClick={() => setConfirmOpen(true)}>
            <Paintbrush className="mr-2 h-3.5 w-3.5" aria-hidden="true" />
            {busy ? "Applying..." : "Apply theme"}
          </Button>
        ) : availability.openable ? (
          <Button asChild size="sm">
            <Link href="/storefront/theme">
              <Paintbrush className="mr-2 h-3.5 w-3.5" aria-hidden="true" />
              Open theme builder
            </Link>
          </Button>
        ) : (
          <Button type="button" size="sm" variant="outline" disabled>
            Import
          </Button>
        )}
        {applyTarget && (
          <Button asChild size="sm" variant="outline">
            <Link href="/storefront/theme">Open theme builder</Link>
          </Button>
        )}
        {showUpdate && item.update_available && (
          <Button type="button" size="sm" variant="secondary" onClick={onDetails}>
            <RefreshCw className="mr-2 h-3.5 w-3.5" aria-hidden="true" />
            Review update
          </Button>
        )}
        {showDetails && (
          <Button
            type="button"
            size="sm"
            variant="ghost"
            aria-haspopup="dialog"
            onClick={onDetails}
          >
            Details
          </Button>
        )}
      </div>
      {notice && (
        <p role="status" className="flex flex-wrap items-center gap-1 text-xs text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 className="h-3.5 w-3.5" aria-hidden="true" />
          {notice}
        </p>
      )}
      {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
      <ConfirmDialog
        open={confirmOpen}
        title="Apply theme"
        description={`Apply ${item.name} and publish it now? This replaces the current storefront design with the ${item.name} preset.`}
        isPending={busy}
        onCancel={() => setConfirmOpen(false)}
        onConfirm={() => {
          setConfirmOpen(false);
          void applyTheme();
        }}
      />
    </div>
  );
}
