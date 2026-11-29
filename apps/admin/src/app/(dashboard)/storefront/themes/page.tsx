"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import { RefreshCw, RotateCcw } from "lucide-react";
import { PageHeader } from "@/components/page-header";
import { CapabilityGate } from "@/components/capability-gate";
import { ErrorState } from "@/components/error-state";
import { EmptyState } from "@/components/empty-state";
import { SearchInput } from "@/components/search-input";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { ThemeCard } from "@/components/themes/theme-card";
import { ThemeDetailDialog } from "@/components/themes/theme-detail-dialog";
import { ThemePackageInstall } from "@/components/themes/theme-package-install";
import {
  THEME_STATUS_FILTERS,
  filterThemesByStatus,
  type ThemeStatusFilter,
} from "@/components/themes/theme-catalog-utils";
import {
  storefrontThemeService,
  type EcosystemCatalogItem,
  type ThemeCatalogEdition,
} from "@/services/storefront-theme.service";

type Tab = "catalog" | "updates";
type LoadState = "idle" | "loading" | "ready" | "error";

const TABS: Array<{ id: Tab; label: string }> = [
  { id: "catalog", label: "Catalog" },
  { id: "updates", label: "Updates" },
];

const EDITIONS: Array<{ id: ThemeCatalogEdition; label: string }> = [
  { id: "all", label: "All" },
  { id: "free", label: "Free" },
  { id: "pro", label: "Pro" },
];

function LoadingState({ label }: { label: string }) {
  return (
    <div role="status" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      <span className="sr-only">{label}</span>
      {Array.from({ length: 6 }, (_, index) => (
        <Skeleton key={index} className="h-80 w-full" />
      ))}
    </div>
  );
}

function CatalogPanel({ active }: { active: boolean }) {
  const [edition, setEdition] = useState<ThemeCatalogEdition>("all");
  const [status, setStatus] = useState<ThemeStatusFilter>("all");
  const [query, setQuery] = useState("");
  const [items, setItems] = useState<EcosystemCatalogItem[]>([]);
  const [state, setState] = useState<LoadState>("idle");
  const [error, setError] = useState<unknown>();
  const [reload, setReload] = useState(0);
  const [selected, setSelected] = useState<EcosystemCatalogItem | null>(null);

  useEffect(() => {
    if (!active) return;
    let cancelled = false;
    setState("loading");
    setError(undefined);
    void storefrontThemeService.catalog({ edition, q: query.trim() || undefined })
      .then((response) => {
        if (cancelled) return;
        setItems(Array.isArray(response.items) ? response.items : []);
        setState("ready");
      })
      .catch((cause) => {
        if (cancelled) return;
        setError(cause);
        setState("error");
      });
    return () => { cancelled = true; };
  }, [active, edition, query, reload]);

  const filteredItems = useMemo(() => filterThemesByStatus(items, status), [items, status]);
  const trimmedQuery = query.trim();
  const hasFilters = edition !== "all" || status !== "all" || trimmedQuery.length > 0;
  const activeFilters = [
    edition !== "all" ? `Edition: ${edition === "pro" ? "Pro" : "Free"}` : null,
    status !== "all" ? `Status: ${THEME_STATUS_FILTERS.find((option) => option.id === status)?.label ?? status}` : null,
    trimmedQuery ? `Search: "${trimmedQuery}"` : null,
  ].filter((value): value is string => value !== null);
  const resetFilters = () => {
    setEdition("all");
    setStatus("all");
    setQuery("");
  };

  return (
    <section role="tabpanel" id="theme-panel-catalog" aria-labelledby="theme-tab-catalog" hidden={!active} className="space-y-4">
      <div className="space-y-3 rounded-xl border bg-card p-4">
        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
          <div className="flex flex-wrap items-center gap-4">
            <div role="group" aria-label="Edition filter" className="flex flex-wrap items-center gap-2">
              <span className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Edition</span>
              {EDITIONS.map((option) => (
                <Button
                  key={option.id}
                  type="button"
                  size="sm"
                  variant={edition === option.id ? "default" : "outline"}
                  aria-pressed={edition === option.id}
                  onClick={() => setEdition(option.id)}
                >
                  {option.label}
                </Button>
              ))}
            </div>
            <div role="group" aria-label="Status filter" className="flex flex-wrap items-center gap-2">
              <span className="text-xs font-medium uppercase tracking-wide text-muted-foreground">Status</span>
              {THEME_STATUS_FILTERS.map((option) => (
                <Button
                  key={option.id}
                  type="button"
                  size="sm"
                  variant={status === option.id ? "default" : "outline"}
                  aria-pressed={status === option.id}
                  onClick={() => setStatus(option.id)}
                >
                  {option.label}
                </Button>
              ))}
            </div>
          </div>
          <div className="w-full lg:max-w-xs">
            <SearchInput value={query} onChange={setQuery} placeholder="Search themes" />
          </div>
        </div>
        <div role="status" aria-live="polite" className="flex flex-col gap-2 border-t pt-3 text-xs text-muted-foreground sm:flex-row sm:items-center sm:justify-between">
          <p>
            {filteredItems.length === items.length
              ? `Showing all ${items.length} themes`
              : `Showing ${filteredItems.length} of ${items.length} themes`}
            {activeFilters.length > 0 ? ` · ${activeFilters.join(" · ")}` : ""}
          </p>
          {hasFilters && (
            <Button type="button" size="sm" variant="ghost" onClick={resetFilters}>
              <RotateCcw className="mr-2 h-3.5 w-3.5" aria-hidden="true" />
              Reset filters
            </Button>
          )}
        </div>
      </div>
      {state === "loading" && <LoadingState label="Loading theme catalog..." />}
      {state === "error" && (
        <ErrorState
          title="Unable to load theme catalog"
          message={error instanceof Error ? error.message : "The catalog request failed."}
          onRetry={() => setReload((value) => value + 1)}
        />
      )}
      {state === "ready" && items.length === 0 && (
        <EmptyState title="No theme packages" description="No themes match this edition or search." />
      )}
      {state === "ready" && items.length > 0 && filteredItems.length === 0 && (
        <EmptyState
          title="No themes match"
          description="Adjust or clear the filters to see more themes."
          action={<Button type="button" variant="outline" onClick={resetFilters}>Reset filters</Button>}
        />
      )}
      {state === "ready" && filteredItems.length > 0 && (
        <div role="list" aria-label="Theme gallery" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {filteredItems.map((item) => (
            <div role="listitem" key={item.id} className="min-w-0">
              <ThemeCard item={item} onOpen={setSelected} />
            </div>
          ))}
        </div>
      )}
      <ThemeDetailDialog
        item={selected}
        open={selected !== null}
        onOpenChange={(open) => { if (!open) setSelected(null); }}
      />
    </section>
  );
}

function UpdatesPanel({ active }: { active: boolean }) {
  const [items, setItems] = useState<EcosystemCatalogItem[]>([]);
  const [state, setState] = useState<LoadState>("idle");
  const [error, setError] = useState<unknown>();
  const [reload, setReload] = useState(0);
  const [selected, setSelected] = useState<EcosystemCatalogItem | null>(null);

  useEffect(() => {
    if (!active) return;
    let cancelled = false;
    setState("loading");
    setError(undefined);
    void storefrontThemeService.updates()
      .then((response) => {
        if (cancelled) return;
        const themes = (Array.isArray(response.items) ? response.items : [])
          .filter((item) => item.type === "theme" && item.update_available);
        setItems(themes);
        setState("ready");
      })
      .catch((cause) => {
        if (cancelled) return;
        setError(cause);
        setState("error");
      });
    return () => { cancelled = true; };
  }, [active, reload]);

  return (
    <section role="tabpanel" id="theme-panel-updates" aria-labelledby="theme-tab-updates" hidden={!active} className="space-y-4">
      {state === "loading" && <LoadingState label="Loading theme updates..." />}
      {state === "error" && (
        <ErrorState
          title="Unable to load theme updates"
          message={error instanceof Error ? error.message : "The updates request failed."}
          onRetry={() => setReload((value) => value + 1)}
        />
      )}
      {state === "ready" && items.length === 0 && (
        <EmptyState title="No theme updates" description="Installed themes are up to date." />
      )}
      {state === "ready" && items.length > 0 && (
        <div role="list" aria-label="Theme updates" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {items.map((item) => (
            <div role="listitem" key={item.id} className="min-w-0">
              <ThemeCard item={item} onOpen={setSelected} />
            </div>
          ))}
        </div>
      )}
      <ThemeDetailDialog
        item={selected}
        open={selected !== null}
        onOpenChange={(open) => { if (!open) setSelected(null); }}
      />
    </section>
  );
}

function ThemeCatalogContent() {
  const [tab, setTab] = useState<Tab>("catalog");
  const tabRefs = useRef<Record<Tab, HTMLButtonElement | null>>({ catalog: null, updates: null });

  const onTabKeyDown = (event: React.KeyboardEvent<HTMLDivElement>) => {
    if (!["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)) return;
    event.preventDefault();
    const index = TABS.findIndex((item) => item.id === tab);
    const nextIndex = event.key === "Home" ? 0
      : event.key === "End" ? TABS.length - 1
      : event.key === "ArrowLeft" ? (index - 1 + TABS.length) % TABS.length
      : (index + 1) % TABS.length;
    const next = TABS[nextIndex];
    setTab(next.id);
    tabRefs.current[next.id]?.focus();
  };

  return (
    <div className="space-y-6">
      <PageHeader title="Theme catalog" description="Free and Pro theme packages, compatibility, licenses, and updates.">
        <ThemePackageInstall />
      </PageHeader>
      <div role="tablist" aria-label="Theme catalog sections" className="flex max-w-full gap-2 overflow-x-auto border-b pb-2" onKeyDown={onTabKeyDown}>
        {TABS.map((item) => (
          <button
            key={item.id}
            ref={(element) => { tabRefs.current[item.id] = element; }}
            type="button"
            role="tab"
            id={`theme-tab-${item.id}`}
            aria-selected={tab === item.id}
            aria-controls={`theme-panel-${item.id}`}
            tabIndex={tab === item.id ? 0 : -1}
            onClick={() => setTab(item.id)}
            className={`rounded-md px-3 py-2 text-sm font-medium ${tab === item.id ? "bg-primary text-primary-foreground" : "hover:bg-muted"}`}
          >
            {item.label}
          </button>
        ))}
      </div>
      <CatalogPanel active={tab === "catalog"} />
      <UpdatesPanel active={tab === "updates"} />
      <p className="flex items-center gap-2 text-xs text-muted-foreground">
        <RefreshCw className="h-3 w-3" aria-hidden="true" />
        Catalog data is read-only. Import a signed .zip above or open a theme in Theme builder; imports stay drafts until reviewed.
      </p>
    </div>
  );
}

export default function ThemeCatalogPage() {
  return <CapabilityGate capability="cms"><ThemeCatalogContent /></CapabilityGate>;
}
