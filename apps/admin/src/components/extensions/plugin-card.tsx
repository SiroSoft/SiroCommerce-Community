"use client";

import { Button } from "@/components/ui/button";
import { Card, CardContent } from "@/components/ui/card";
import type { CatalogItem } from "@/services/extensions.service";
import {
  CatalogBadges,
  actionReasonFor,
  licenseAllowsItem,
  licenseLabel,
  pluginInitial,
  safeCatalogHref,
} from "./catalog-utils";

function PluginAvatar({ item }: { item: CatalogItem }) {
  return (
    <div
      aria-hidden="true"
      className="flex h-10 w-10 shrink-0 items-center justify-center rounded-md bg-primary/10 text-sm font-semibold text-primary"
    >
      {pluginInitial(item)}
    </div>
  );
}

function PluginNameButton({ item, onOpen }: { item: CatalogItem; onOpen: (item: CatalogItem) => void }) {
  return (
    <button
      type="button"
      aria-haspopup="dialog"
      onClick={() => onOpen(item)}
      className="rounded-sm text-left font-medium hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
    >
      {item.name}
    </button>
  );
}

export function PluginCard({
  item,
  busy,
  onOpen,
  onInstall,
  onUpdate,
}: {
  item: CatalogItem;
  busy: boolean;
  onOpen: (item: CatalogItem) => void;
  onInstall: (id: string) => void;
  onUpdate: (id: string) => void;
}) {
  const preview = safeCatalogHref(item.preview_url);
  const changelogLink = safeCatalogHref(item.changelog_url);
  const canInstall = item.installable && licenseAllowsItem(item);
  const canUpdate = item.can_update && licenseAllowsItem(item);
  const reason = actionReasonFor(item, canInstall, canUpdate);

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="flex min-w-52 flex-1 items-start gap-3">
            <PluginAvatar item={item} />
            <div className="min-w-0">
              <PluginNameButton item={item} onOpen={onOpen} />
              <p className="text-xs text-muted-foreground">
                {item.id} · {item.vendor} · {item.type}
              </p>
              {item.description && <p className="mt-1 line-clamp-2 text-sm text-muted-foreground">{item.description}</p>}
            </div>
          </div>
          <CatalogBadges item={item} />
        </div>
        <p className="text-xs text-muted-foreground">
          latest v{item.latest_version} · installed {item.installed_version ? `v${item.installed_version}` : "not installed"} · state: {item.installed_state}
        </p>
        <p className="text-xs text-muted-foreground">
          {licenseLabel(item.license_status)}
          {item.license_sku ? ` · SKU ${item.license_sku}` : ""}
        </p>
        {!item.compatible && (
          <p className="text-xs text-destructive">
            Requires core {item.min_core ?? "—"} · commerce {item.min_commerce ?? "—"}.
          </p>
        )}
        {reason && (
          <p role="alert" className="rounded-md border border-amber-500/30 bg-amber-500/5 p-2 text-xs text-amber-900 dark:text-amber-200">
            {reason}
          </p>
        )}
        {item.tags.length > 0 && <p className="line-clamp-1 text-xs text-muted-foreground">Tags: {item.tags.join(", ")}</p>}
        <div className="flex flex-wrap items-center gap-2">
          {canInstall && (
            <Button size="sm" disabled={busy} onClick={() => onInstall(item.id)}>
              Install
            </Button>
          )}
          {canUpdate && (
            <Button size="sm" variant="outline" disabled={busy} onClick={() => onUpdate(item.id)}>
              Update
            </Button>
          )}
          <Button size="sm" variant="ghost" disabled={busy} onClick={() => onOpen(item)}>
            Details
          </Button>
          {preview && (
            <a className="text-xs underline" href={preview} target="_blank" rel="noreferrer">
              Preview
            </a>
          )}
          {changelogLink && (
            <a className="text-xs underline" href={changelogLink} target="_blank" rel="noreferrer">
              Changelog
            </a>
          )}
        </div>
      </CardContent>
    </Card>
  );
}

export function UpdatePluginCard({
  item,
  busy,
  onOpen,
  onUpdate,
}: {
  item: CatalogItem;
  busy: boolean;
  onOpen: (item: CatalogItem) => void;
  onUpdate: (id: string) => void;
}) {
  const canUpdate = item.can_update && licenseAllowsItem(item);
  const reason = actionReasonFor(item, false, canUpdate);

  return (
    <Card>
      <CardContent className="space-y-3 p-4">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="flex min-w-52 flex-1 items-start gap-3">
            <PluginAvatar item={item} />
            <div className="min-w-0">
              <PluginNameButton item={item} onOpen={onOpen} />
              <p className="text-xs text-muted-foreground">
                {item.id} · {item.vendor} · {item.type}
              </p>
            </div>
          </div>
          <CatalogBadges item={item} />
        </div>
        <p className="text-sm">
          v{item.installed_version ?? "—"} → v{item.latest_version}
        </p>
        <p className="text-xs text-muted-foreground">
          {licenseLabel(item.license_status)}
          {item.license_sku ? ` · SKU ${item.license_sku}` : ""}
        </p>
        {!item.compatible && (
          <p className="text-xs text-destructive">
            Requires core {item.min_core ?? "—"} · commerce {item.min_commerce ?? "—"}.
          </p>
        )}
        {reason && (
          <p role="alert" className="rounded-md border border-amber-500/30 bg-amber-500/5 p-2 text-xs text-amber-900 dark:text-amber-200">
            {reason}
          </p>
        )}
        <div className="flex flex-wrap items-center gap-2">
          {canUpdate && (
            <Button size="sm" variant="outline" disabled={busy} onClick={() => onUpdate(item.id)}>
              Update
            </Button>
          )}
          <Button size="sm" variant="ghost" disabled={busy} onClick={() => onOpen(item)}>
            Details
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}
