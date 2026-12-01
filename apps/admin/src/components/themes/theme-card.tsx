"use client";

import { ExternalLink } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import {
  themeCatalogAvailability,
  type EcosystemCatalogItem,
} from "@/services/storefront-theme.service";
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

export function ThemeCard({
  item,
  onOpen,
}: {
  item: EcosystemCatalogItem;
  onOpen: (item: EcosystemCatalogItem) => void;
}) {
  const preview = themePreviewUrl(item);
  const changelog = safeThemeUrl(item.changelog_url);
  const availability = themeCatalogAvailability(item);

  return (
    <Card className="flex h-full flex-col overflow-hidden">
      <div className="relative aspect-[16/10] overflow-hidden border-b bg-muted">
        <ThemePreview item={item} />
      </div>
      <CardHeader className="space-y-1 p-4 pb-2">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div className="min-w-0">
            <CardTitle className="text-base">
              <button
                type="button"
                aria-haspopup="dialog"
                onClick={() => onOpen(item)}
                className="rounded-sm text-left hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
              >
                {item.name}
              </button>
            </CardTitle>
            <CardDescription>
              {item.vendor} - {item.id}
            </CardDescription>
          </div>
          <div className="flex flex-wrap justify-end gap-1">
            <Badge variant={item.edition === "pro" ? "default" : "secondary"}>
              {item.edition === "pro" ? "Pro" : "Free"}
            </Badge>
            <Badge variant={themeStatusVariant(item.status)}>{themeStatusLabel(item.status)}</Badge>
            {item.license_required && <Badge variant="warning">License required</Badge>}
            {item.update_available && <Badge variant="warning">Update available</Badge>}
          </div>
        </div>
      </CardHeader>
      <CardContent className="flex flex-1 flex-col gap-3 p-4 pt-0">
        {item.description && (
          <p className="line-clamp-2 text-sm text-muted-foreground">{item.description}</p>
        )}
        {item.license_required && (
          <p className="text-xs text-muted-foreground">
            License SKU: {item.license_sku ?? "Pro"} - import and publish stay locked until a valid license is activated.
          </p>
        )}
        <div className="flex flex-wrap gap-2">
          <Badge variant="outline">Latest v{item.latest_version}</Badge>
          {item.installed_version && <Badge variant="outline">Installed v{item.installed_version}</Badge>}
          <Badge variant={item.compatible ? "success" : "destructive"}>
            {item.compatible ? "Compatible" : "Incompatible"}
          </Badge>
          <Badge variant={themeLicenseVariant(item.license_status)}>
            {THEME_LICENSE_LABELS[item.license_status] ?? `License ${item.license_status}`}
          </Badge>
        </div>
        <p className="text-xs text-muted-foreground">
          Core {item.min_core ?? "any"} - Commerce {item.min_commerce ?? "any"} - Installed state: {item.installed_state}
        </p>
        {item.changelog && (
          <p className="line-clamp-3 whitespace-pre-line text-xs text-muted-foreground">{item.changelog}</p>
        )}
        {(item.tags ?? []).length > 0 && (
          <div className="flex flex-wrap gap-1">
            {(item.tags ?? []).map((tag) => (
              <Badge key={tag} variant="outline" className="font-normal">
                {tag}
              </Badge>
            ))}
          </div>
        )}
        {!availability.openable && availability.reason && (
          <p
            role="note"
            className="rounded-md border border-amber-500/30 bg-amber-500/5 p-2 text-xs text-amber-900 dark:text-amber-200"
          >
            {availability.reason}
          </p>
        )}
        <div className="mt-auto space-y-3">
          <div className="flex flex-wrap items-center gap-4 text-sm">
            {preview ? (
              <a
                href={preview}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 text-primary hover:underline"
              >
                Preview <ExternalLink className="h-3 w-3" aria-hidden="true" />
              </a>
            ) : (
              <span className="text-xs text-muted-foreground">Preview unavailable</span>
            )}
            {changelog && (
              <a
                href={changelog}
                target="_blank"
                rel="noopener noreferrer"
                className="inline-flex items-center gap-1 text-primary hover:underline"
              >
                Changelog <ExternalLink className="h-3 w-3" aria-hidden="true" />
              </a>
            )}
          </div>
          <ThemeActions item={item} onDetails={() => onOpen(item)} />
        </div>
      </CardContent>
    </Card>
  );
}
