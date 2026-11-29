"use client";

import type { ReactNode } from "react";
import { ExternalLink } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import type { EcosystemCatalogItem } from "@/services/storefront-theme.service";
import { ThemeActions } from "./theme-actions";
import {
  THEME_LICENSE_LABELS,
  safeThemeUrl,
  themeLicenseVariant,
  themePreviewUrl,
  themeStatusLabel,
  themeStatusVariant,
} from "./theme-catalog-utils";
import { ThemePreview } from "./theme-preview";

function MetaRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="space-y-0.5">
      <dt className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</dt>
      <dd className="text-sm">{children}</dd>
    </div>
  );
}

export function ThemeDetailDialog({
  item,
  open,
  onOpenChange,
}: {
  item: EcosystemCatalogItem | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}) {
  if (!item) return null;

  const preview = themePreviewUrl(item);
  const changelog = safeThemeUrl(item.changelog_url);

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader>
          <DialogTitle>{item.name}</DialogTitle>
          <DialogDescription>
            {item.description || `${item.vendor} · ${item.id}`}
          </DialogDescription>
        </DialogHeader>

        <div className="aspect-[16/9] overflow-hidden rounded-lg border bg-muted">
          <ThemePreview item={item} />
        </div>

        <div className="flex flex-wrap items-center gap-1">
          <Badge variant={item.edition === "pro" ? "default" : "secondary"}>
            {item.edition === "pro" ? "Pro" : "Free"}
          </Badge>
          <Badge variant={themeStatusVariant(item.status)}>{themeStatusLabel(item.status)}</Badge>
          <Badge variant={item.compatible ? "success" : "destructive"}>
            {item.compatible ? "Compatible" : "Incompatible"}
          </Badge>
          <Badge variant={themeLicenseVariant(item.license_status)}>
            {THEME_LICENSE_LABELS[item.license_status] ?? `License ${item.license_status}`}
          </Badge>
          {item.update_available && <Badge variant="warning">Update available</Badge>}
        </div>

        <dl className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <MetaRow label="Vendor">{item.vendor}</MetaRow>
          <MetaRow label="Package ID">{item.id}</MetaRow>
          <MetaRow label="Latest version">v{item.latest_version}</MetaRow>
          <MetaRow label="Installed version">{item.installed_version ? `v${item.installed_version}` : "Not installed"}</MetaRow>
          <MetaRow label="State">{item.installed_state}</MetaRow>
          <MetaRow label="Minimum core">{item.min_core ?? "—"}</MetaRow>
          <MetaRow label="Minimum commerce">{item.min_commerce ?? "—"}</MetaRow>
          <MetaRow label="License SKU">{item.license_sku ?? "Not required"}</MetaRow>
        </dl>

        {item.tags.length > 0 && (
          <div className="space-y-1">
            <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Tags</p>
            <div className="flex flex-wrap gap-1">
              {item.tags.map((tag) => (
                <Badge key={tag} variant="outline" className="font-normal">
                  {tag}
                </Badge>
              ))}
            </div>
          </div>
        )}

        <div className="space-y-1">
          <h3 className="text-sm font-semibold">Changelog</h3>
          {item.changelog ? (
            <p className="whitespace-pre-line text-sm text-muted-foreground">{item.changelog}</p>
          ) : (
            <p className="text-sm text-muted-foreground">No changelog was provided for this version.</p>
          )}
          {changelog && (
            <a
              className="inline-flex items-center gap-1 text-xs text-primary hover:underline"
              href={changelog}
              target="_blank"
              rel="noopener noreferrer"
            >
              Open full changelog <ExternalLink className="h-3 w-3" aria-hidden="true" />
            </a>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-3 border-t pt-4">
          {preview ? (
            <a
              href={preview}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-1 text-sm text-primary hover:underline"
            >
              Preview <ExternalLink className="h-3 w-3" aria-hidden="true" />
            </a>
          ) : (
            <span className="text-xs text-muted-foreground">Preview unavailable</span>
          )}
          <ThemeActions item={item} onDetails={() => undefined} showDetails={false} showUpdate={false} />
        </div>
      </DialogContent>
    </Dialog>
  );
}
