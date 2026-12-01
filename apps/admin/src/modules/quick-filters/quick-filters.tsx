"use client";

import { useCallback, useEffect, useState } from "react";
import { X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { savedFiltersService, type SavedFilter } from "@/services/saved-filters.service";
import { toast } from "@/hooks/use-toast";

export type QuickFilterValues = Record<string, unknown>;

/** Drop empty values so a saved view only carries the filters that are set. */
export function normalizeQuickFilters(filters: QuickFilterValues): QuickFilterValues {
  const out: QuickFilterValues = {};
  for (const [key, value] of Object.entries(filters)) {
    if (value === undefined || value === null || value === "") continue;
    out[key] = value;
  }
  return out;
}

function sameFilters(a: QuickFilterValues, b: QuickFilterValues): boolean {
  return JSON.stringify(normalizeQuickFilters(a)) === JSON.stringify(normalizeQuickFilters(b));
}

interface QuickFiltersProps {
  /** Resource key stored on the saved filter (e.g. "products"). The backend
   * scopes the list by ?resource= server-side. */
  resource: string;
  /** The list's current filter state. Empty values are omitted when saving. */
  filters: QuickFilterValues;
  /** Apply a saved filter's filters to the list (parent resets the page). */
  onApply: (filters: QuickFilterValues) => void;
}

/**
 * Named quick filters for a list, backed by the first-class per-list
 * saved-filters endpoint (GET/POST/DELETE /api/v2/admin/saved-filters).
 * Renders a Quick Filters section in the list's filter area: saved-filter
 * chips (click to apply, x to delete) plus a name field to save the current
 * filters. Fails soft: if the read fails, the section is hidden and the
 * list keeps working.
 */
export function QuickFilters({ resource, filters, onApply }: QuickFiltersProps) {
  const [views, setViews] = useState<SavedFilter[] | null>(null);
  const [name, setName] = useState("");
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    void savedFiltersService
      .list(resource)
      // Fail soft (same contract as the old Workbench-backed read, which
      // defaulted a missing saved_views to []): a malformed payload must
      // render "no quick filters saved", never crash the whole list page.
      .then((data) => setViews(Array.isArray(data) ? data : []))
      .catch(() => setViews(null));
  }, [resource]);

  useEffect(load, [load]);

  if (views === null) return null;

  const current = normalizeQuickFilters(filters);

  const save = () => {
    const trimmed = name.trim();
    if (!trimmed || busy) return;
    setBusy(true);
    void savedFiltersService
      .save({ name: trimmed, resource, filters: current })
      .then(() => {
        setName("");
        toast({ title: "Quick filter saved", description: `"${trimmed}" will now appear under Quick Filters.` });
        load();
      })
      .catch((error: Error) => toast({ title: "Could not save quick filter", description: error.message, variant: "destructive" }))
      .finally(() => setBusy(false));
  };

  const remove = (view: SavedFilter) => {
    if (busy) return;
    setBusy(true);
    void savedFiltersService
      .delete(view.id)
      .then(() => {
        toast({ title: "Quick filter deleted", description: `"${view.name}" was removed.` });
        load();
      })
      .catch((error: Error) => toast({ title: "Could not delete quick filter", description: error.message, variant: "destructive" }))
      .finally(() => setBusy(false));
  };

  return (
    <div className="space-y-2 rounded-md border p-3" aria-label="Quick filters">
      <p className="text-sm font-medium">Quick Filters</p>
      {views.length === 0 ? (
        <p className="text-sm text-muted-foreground">No quick filters saved yet. Set the filters above, give them a name, and save them here.</p>
      ) : (
        <div className="flex flex-wrap items-center gap-2">
          {views.map((view) => {
            const active = sameFilters(view.filters ?? {}, current);
            return (
              <span key={view.id} className="inline-flex items-center gap-1">
                <Button
                  type="button"
                  size="sm"
                  variant={active ? "default" : "outline"}
                  aria-pressed={active}
                  aria-label={`Apply quick filter ${view.name}`}
                  onClick={() => onApply({ ...(view.filters ?? {}) })}
                >
                  {view.name}
                </Button>
                <Button
                  type="button"
                  size="sm"
                  variant="ghost"
                  className="h-8 w-8 px-0"
                  aria-label={`Delete quick filter ${view.name}`}
                  disabled={busy}
                  onClick={() => remove(view)}
                >
                  <X className="h-4 w-4" />
                </Button>
              </span>
            );
          })}
        </div>
      )}
      <div className="flex flex-wrap items-center gap-2">
        <Input
          aria-label="Quick filter name"
          value={name}
          onChange={(event) => setName(event.target.value)}
          placeholder="Name this filter…"
          className="h-9 w-56"
          disabled={busy}
          onKeyDown={(event) => {
            if (event.key === "Enter") {
              event.preventDefault();
              save();
            }
          }}
        />
        <Button type="button" size="sm" variant="outline" disabled={!name.trim() || busy} onClick={save}>
          {busy ? "Saving…" : "Save current filter"}
        </Button>
      </div>
    </div>
  );
}
