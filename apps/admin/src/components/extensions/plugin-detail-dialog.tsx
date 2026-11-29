"use client";

import { useCallback, useEffect, useId, useRef, type ReactNode } from "react";
import { createPortal } from "react-dom";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { cn } from "@/lib/utils";
import type { CatalogItem, ExtensionItem } from "@/services/extensions.service";
import {
  CatalogBadges,
  actionReasonFor,
  licenseAllowsItem,
  licenseLabel,
  pluginInitial,
  safeCatalogHref,
} from "./catalog-utils";

const FOCUSABLE =
  'a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])';

function MetaRow({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className="space-y-0.5">
      <dt className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</dt>
      <dd className="text-sm">{children}</dd>
    </div>
  );
}

function ChipList({ label, values }: { label: string; values: string[] }) {
  if (values.length === 0) return null;
  return (
    <div className="space-y-1">
      <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">{label}</p>
      <div className="flex flex-wrap gap-1">
        {values.map((value) => (
          <Badge key={value} variant="outline">
            {value}
          </Badge>
        ))}
      </div>
    </div>
  );
}

export function PluginDetailDialog({
  open,
  item,
  installed,
  busy,
  onClose,
  onInstall,
  onUpdate,
}: {
  open: boolean;
  item: CatalogItem | null;
  installed?: ExtensionItem;
  busy: boolean;
  onClose: () => void;
  onInstall: (id: string) => void;
  onUpdate: (id: string) => void;
}) {
  const titleId = useId();
  const descriptionId = useId();
  const dialogRef = useRef<HTMLDivElement>(null);
  const closeRef = useRef<HTMLButtonElement>(null);
  const restoreFocusRef = useRef<HTMLElement | null>(null);

  useEffect(() => {
    if (!open) return;
    restoreFocusRef.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const timer = window.setTimeout(() => closeRef.current?.focus(), 0);
    return () => {
      window.clearTimeout(timer);
      const target = restoreFocusRef.current;
      if (target && document.contains(target)) target.focus();
    };
  }, [open]);

  const onKeyDown = useCallback(
    (event: React.KeyboardEvent<HTMLDivElement>) => {
      if (event.key === "Escape") {
        event.preventDefault();
        event.stopPropagation();
        if (!busy) onClose();
        return;
      }
      if (event.key !== "Tab") return;

      const node = dialogRef.current;
      if (!node) return;
      const focusable = Array.from(node.querySelectorAll<HTMLElement>(FOCUSABLE));
      if (focusable.length === 0) {
        event.preventDefault();
        node.focus();
        return;
      }

      const first = focusable[0];
      const last = focusable[focusable.length - 1];
      const active = document.activeElement;
      if (event.shiftKey) {
        if (active === first || !(active instanceof Node) || !node.contains(active)) {
          event.preventDefault();
          last.focus();
        }
      } else if (active === last || !(active instanceof Node) || !node.contains(active)) {
        event.preventDefault();
        first.focus();
      }
    },
    [busy, onClose],
  );

  if (!open || !item || typeof document === "undefined") return null;

  const canInstall = item.installable && licenseAllowsItem(item);
  const canUpdate = item.can_update && licenseAllowsItem(item);
  const reason = actionReasonFor(item, canInstall, canUpdate);
  const preview = safeCatalogHref(item.preview_url);
  const changelogLink = safeCatalogHref(item.changelog_url);
  const capabilities = installed?.capabilities ?? [];
  const permissions = installed?.permissions ?? [];
  const requires = installed ? Object.entries(installed.requires ?? {}) : [];

  return createPortal(
    <div className="fixed inset-0 z-50 flex justify-end">
      <div
        className="absolute inset-0 bg-black/50 backdrop-blur-sm"
        aria-hidden="true"
        onClick={() => {
          if (!busy) onClose();
        }}
      />
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        aria-describedby={item.description ? descriptionId : undefined}
        tabIndex={-1}
        onKeyDown={onKeyDown}
        className={cn(
          "relative z-10 flex h-full w-full max-w-xl flex-col overflow-y-auto border-l bg-background p-6 shadow-xl",
          "focus:outline-none",
        )}
      >
        <div className="flex items-start justify-between gap-4">
          <div className="flex min-w-0 items-start gap-3">
            <div
              aria-hidden="true"
              className="flex h-12 w-12 shrink-0 items-center justify-center rounded-md bg-primary/10 text-base font-semibold text-primary"
            >
              {pluginInitial(item)}
            </div>
            <div className="min-w-0">
              <h2 id={titleId} className="text-lg font-semibold">
                {item.name}
              </h2>
              <p className="text-xs text-muted-foreground">
                {item.id} · {item.vendor} · {item.type}
              </p>
            </div>
          </div>
          <Button ref={closeRef} type="button" size="sm" variant="outline" aria-label="Close details" onClick={onClose} disabled={busy}>
            Close
          </Button>
        </div>

        <div className="mt-4">
          <CatalogBadges item={item} />
        </div>

        {item.description && (
          <p id={descriptionId} className="mt-4 text-sm">
            {item.description}
          </p>
        )}

        <dl className="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-2">
          <MetaRow label="Latest version">v{item.latest_version}</MetaRow>
          <MetaRow label="Installed version">{item.installed_version ? `v${item.installed_version}` : "Not installed"}</MetaRow>
          <MetaRow label="State">{item.installed_state}</MetaRow>
          <MetaRow label="Edition">{item.edition === "pro" ? "Pro" : "Free"}</MetaRow>
          <MetaRow label="Compatibility">{item.compatible ? "Compatible" : "Incompatible"}</MetaRow>
          <MetaRow label="License">{licenseLabel(item.license_status)}</MetaRow>
          <MetaRow label="License SKU">{item.license_sku ?? "Not required"}</MetaRow>
          <MetaRow label="Minimum core">{item.min_core ?? "—"}</MetaRow>
          <MetaRow label="Minimum commerce">{item.min_commerce ?? "—"}</MetaRow>
        </dl>

        <ChipList label="Tags" values={item.tags} />
        {capabilities.length > 0 && (
          <div className="mt-4">
            <ChipList label="Capabilities" values={capabilities} />
          </div>
        )}
        {permissions.length > 0 && (
          <div className="mt-4">
            <ChipList label="Permissions" values={permissions} />
          </div>
        )}
        {requires.length > 0 && (
          <div className="mt-4 space-y-1">
            <p className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Requires</p>
            <ul className="list-disc pl-5 text-sm">
              {requires.map(([name, version]) => (
                <li key={name}>
                  {name} {version}
                </li>
              ))}
            </ul>
          </div>
        )}

        <div className="mt-5 space-y-1">
          <h3 className="text-sm font-semibold">Changelog</h3>
          {item.changelog ? (
            <p className="whitespace-pre-line text-sm text-muted-foreground">{item.changelog}</p>
          ) : (
            <p className="text-sm text-muted-foreground">No changelog was provided for this version.</p>
          )}
          {changelogLink && (
            <a className="inline-block text-xs underline" href={changelogLink} target="_blank" rel="noreferrer">
              Open full changelog
            </a>
          )}
        </div>

        {reason && (
          <p role="alert" className="mt-5 rounded-md border border-amber-500/30 bg-amber-500/5 p-2 text-xs text-amber-900 dark:text-amber-200">
            {reason}
          </p>
        )}

        <div className="mt-auto flex flex-wrap items-center gap-2 pt-6">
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
          {preview && (
            <a className="text-xs underline" href={preview} target="_blank" rel="noreferrer">
              Preview
            </a>
          )}
        </div>
      </div>
    </div>,
    document.body,
  );
}
