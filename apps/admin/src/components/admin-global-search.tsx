"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { Search, Star } from "lucide-react";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { adminConsoleService, type AdminSearchResult, type SearchType } from "@/services/admin-console.service";
import { extensionsService } from "@/services/extensions.service";
import { useAuth } from "@/hooks/use-auth";
import { canOperateMerchant, canUseRoute } from "@/modules/merchant/permissions";
import { tourForPath, useTour } from "@/components/guided-tour";
import {
  PALETTE_GROUPS,
  PALETTE_QUICK_ACTIONS,
  fuzzyMatch,
  type PaletteEntry,
  type PaletteQuickAction,
} from "@/components/command-palette-data";
import {
  OPEN_COMMAND_PALETTE_EVENT,
  getFavoriteRoutes,
  getRecentRoutes,
  recordRecentRoute,
  toggleFavoriteRoute,
  type PaletteRoute,
} from "@/components/command-palette-storage";

const recordLinks: Record<SearchType, string> = { catalog: "/products", orders: "/orders", customers: "/users" };

type PaletteItem =
  | { kind: "action"; id: string; label: string; hint: string; href?: string; tour?: boolean }
  | { kind: "page"; id: string; label: string; hint: string; href: string }
  | { kind: "record"; id: string; label: string; hint: string; href: string };

interface PaletteSection {
  id: string;
  label: string;
  items: PaletteItem[];
}

type Permissioned = { capability?: string; roles?: readonly string[] };

export function AdminGlobalSearch() {
  const [open, setOpen] = useState(false);
  const [term, setTerm] = useState("");
  const [active, setActive] = useState(0);
  const [records, setRecords] = useState<Array<{ type: SearchType; rows: AdminSearchResult[] }>>([]);
  const [loading, setLoading] = useState(false);
  const [favorites, setFavorites] = useState<PaletteRoute[]>([]);
  const [recent, setRecent] = useState<PaletteRoute[]>([]);
  const [extensionNav, setExtensionNav] = useState<PaletteEntry[]>([]);
  const { user } = useAuth();
  const router = useRouter();
  const pathname = usePathname() || "/";
  const tour = useTour();
  const inputRef = useRef<HTMLInputElement>(null);
  const containerRef = useRef<HTMLDivElement>(null);
  const listId = "admin-command-listbox";

  const allowed = (entry: Permissioned): boolean =>
    (!entry.capability || canOperateMerchant(user, entry.capability)) && (!entry.roles || canUseRoute(user, entry.roles));

  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "k") {
        event.preventDefault();
        setOpen((value) => !value);
        return;
      }
      if (event.key === "Escape" && open) {
        event.preventDefault();
        setOpen(false);
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open]);

  useEffect(() => {
    const onOpen = () => setOpen(true);
    window.addEventListener(OPEN_COMMAND_PALETTE_EVENT, onOpen);
    return () => window.removeEventListener(OPEN_COMMAND_PALETTE_EVENT, onOpen);
  }, []);

  useEffect(() => {
    if (!open) return;
    const onPointerDown = (event: MouseEvent) => {
      if (containerRef.current && !containerRef.current.contains(event.target as Node)) setOpen(false);
    };
    document.addEventListener("mousedown", onPointerDown);
    return () => document.removeEventListener("mousedown", onPointerDown);
  }, [open]);

  useEffect(() => {
    if (open) {
      setActive(0);
      setFavorites(getFavoriteRoutes());
      setRecent(getRecentRoutes());
      const timer = window.setTimeout(() => inputRef.current?.focus(), 30);
      return () => window.clearTimeout(timer);
    }
    setTerm("");
    setRecords([]);
  }, [open]);

  useEffect(() => {
    if (!open || term.trim().length < 2) {
      setRecords([]);
      setLoading(false);
      return;
    }
    setLoading(true);
    let cancelled = false;
    const timer = window.setTimeout(() => {
      const query = term.trim();
      void Promise.all((["catalog", "orders", "customers"] as SearchType[]).map((type) => adminConsoleService.search(query, type, 1, 4).then(
        (response) => ({ type, rows: response.data }),
        () => ({ type, rows: [] as AdminSearchResult[] }),
      ))).then((results) => {
        if (!cancelled) {
          setRecords(results);
          setLoading(false);
        }
      });
    }, 200);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
  }, [term, open]);

  useEffect(() => {
    if (!open || !canUseRoute(user, ["owner", "admin"])) return;
    void extensionsService.views()
      .then((views) =>
        setExtensionNav(
          views.map((view) => ({
            href: `/extensions/${encodeURIComponent(view.id)}`,
            label: view.label,
            keywords: `extension ${view.id} ${view.section} panels`,
            groupId: "system",
            groupLabel: "System",
            roles: ["owner", "admin"] as const,
          })),
        ),
      )
      .catch(() => setExtensionNav([]));
  }, [open, user]);

  const groups = useMemo(
    () =>
      PALETTE_GROUPS.map((group) => (group.id === "system" && extensionNav.length > 0 ? { ...group, entries: [...group.entries, ...extensionNav] } : group)),
    [extensionNav],
  );

  const sections = useMemo<PaletteSection[]>(() => {
    const query = term.trim();
    const result: PaletteSection[] = [];

    if (!query) {
      const favoriteItems: PaletteItem[] = favorites.map((route, index) => ({
        kind: "page",
        id: `favorite-${index}`,
        label: route.label,
        hint: "Favorite",
        href: route.href,
      }));
      if (favoriteItems.length > 0) result.push({ id: "favorites", label: "Favorites", items: favoriteItems });

      const recentItems: PaletteItem[] = recent.map((route, index) => ({
        kind: "page",
        id: `recent-${index}`,
        label: route.label,
        hint: "Recent",
        href: route.href,
      }));
      if (recentItems.length > 0) result.push({ id: "recent", label: "Recent", items: recentItems });
    }

    const actionItems: PaletteItem[] = PALETTE_QUICK_ACTIONS.filter(
      (action: PaletteQuickAction) => allowed(action) && fuzzyMatch(`${action.label} ${action.keywords}`, term),
    ).map((action) => ({
      kind: "action",
      id: `action-${action.id}`,
      label: action.label,
      hint: action.tour ? "Tour" : "Action",
      href: action.href,
      tour: action.tour,
    }));
    if (actionItems.length > 0) result.push({ id: "actions", label: "Quick actions", items: actionItems });

    for (const group of groups) {
      const items: PaletteItem[] = group.entries
        .filter((entry) => allowed(entry) && fuzzyMatch(`${entry.label} ${entry.keywords} ${entry.href}`, term))
        .map((entry, index) => ({
          kind: "page",
          id: `group-${group.id}-${index}`,
          label: entry.label,
          hint: "Go to",
          href: entry.href,
        }));
      if (items.length > 0) result.push({ id: `group-${group.id}`, label: group.label, items });
    }

    if (query.length >= 2) {
      const recordItems: PaletteItem[] = [];
      for (const group of records) {
        for (const row of group.rows.slice(0, 4)) {
          recordItems.push({
            kind: "record",
            id: `record-${group.type}-${String(row.id)}`,
            label: String(row.name || row.number || row.email_masked || row.slug || row.id),
            hint: group.type === "catalog" ? "Product" : group.type === "orders" ? `Order${row.state ? ` · ${row.state}` : ""}` : "Customer",
            href: `${recordLinks[group.type]}/${row.id}`,
          });
        }
      }
      if (recordItems.length > 0) result.push({ id: "records", label: "Search results", items: recordItems.slice(0, 30) });
    }

    return result;
  }, [term, user, favorites, recent, groups, records]); // eslint-disable-line react-hooks/exhaustive-deps

  const flat = useMemo(() => sections.flatMap((section) => section.items), [sections]);

  useEffect(() => setActive(0), [flat.length]);

  const go = (item: PaletteItem) => {
    if (item.kind === "action" && item.tour) {
      setOpen(false);
      const pageTour = tourForPath(pathname);
      tour.start(pageTour.id, pageTour.steps);
      return;
    }
    if (item.href) {
      setRecent(recordRecentRoute({ href: item.href, label: item.label }));
    }
    setOpen(false);
    if (item.href) router.push(item.href);
  };

  const toggleFavorite = (item: PaletteItem) => {
    if (item.kind !== "page") return;
    setFavorites(toggleFavoriteRoute({ href: item.href, label: item.label }));
  };

  const onInputKey = (event: React.KeyboardEvent) => {
    if (event.key === "ArrowDown") {
      event.preventDefault();
      setActive((current) => (flat.length ? (current + 1) % flat.length : 0));
    } else if (event.key === "ArrowUp") {
      event.preventDefault();
      setActive((current) => (flat.length ? (current - 1 + flat.length) % flat.length : 0));
    } else if (event.key === "Home") {
      event.preventDefault();
      setActive(0);
    } else if (event.key === "End") {
      event.preventDefault();
      setActive(flat.length ? flat.length - 1 : 0);
    } else if (event.key === "Enter") {
      const item = flat[active];
      if (item) {
        event.preventDefault();
        go(item);
      }
    } else if (event.key === "Escape") {
      setOpen(false);
    }
  };

  const optionClasses = (index: number) =>
    cn(
      "flex flex-1 items-center justify-between gap-2 rounded p-2 text-sm",
      index === active ? "bg-primary text-primary-foreground" : "hover:bg-muted",
    );

  const hintClasses = (index: number) => cn("shrink-0 text-xs", index === active ? "text-primary-foreground/80" : "text-muted-foreground");

  return (
    <div ref={containerRef} className="relative w-full min-w-10 sm:min-w-40 sm:max-w-xs" data-tour="global-search">
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="flex w-full min-w-0 items-center justify-center gap-2 rounded-md border bg-background px-3 py-2 text-sm text-muted-foreground hover:bg-muted sm:justify-start"
        aria-label="Open command palette"
      >
        <Search className="h-4 w-4 shrink-0" aria-hidden="true" />
        <span className="hidden min-w-0 flex-1 truncate whitespace-nowrap text-left sm:inline">Search pages, actions, orders…</span>
        <kbd className="hidden shrink-0 rounded border px-1.5 py-0.5 text-[10px] 2xl:inline">Ctrl+K</kbd>
      </button>
      {open && (
        <div className="fixed left-4 right-4 top-14 z-50 rounded-md border bg-popover p-2 shadow-lg sm:absolute sm:left-0 sm:right-auto sm:top-11 sm:w-full" role="dialog" aria-label="Command palette">
          <Input
            ref={inputRef}
            aria-label="Command palette search"
            aria-controls={listId}
            aria-activedescendant={flat[active] ? `palette-option-${flat[active].id}` : undefined}
            role="combobox"
            aria-expanded="true"
            aria-autocomplete="list"
            placeholder="Type a command, page, order #, product, or customer…"
            value={term}
            onChange={(event) => setTerm(event.target.value)}
            onKeyDown={onInputKey}
            autoComplete="off"
          />
          <div role="listbox" id={listId} aria-label="Results" className="mt-2 max-h-80 overflow-auto">
            {loading && <p className="p-2 text-sm text-muted-foreground" role="status">Searching…</p>}
            {!loading && flat.length === 0 && <p className="p-2 text-sm text-muted-foreground">No matches. Try an order number, SKU, or page name.</p>}
            {sections.map((section) => (
              <div key={section.id} role="group" aria-label={section.label} className="py-0.5">
                <p className="px-2 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wide text-muted-foreground">{section.label}</p>
                {section.items.map((item) => {
                  const index = flat.findIndex((candidate) => candidate.id === item.id);
                  const favorite = item.kind === "page" && favorites.some((route) => route.href === item.href);
                  if (item.kind === "action") {
                    return (
                      <button
                        key={item.id}
                        type="button"
                        role="option"
                        id={`palette-option-${item.id}`}
                        aria-selected={index === active}
                        onClick={() => go(item)}
                        onMouseEnter={() => setActive(index)}
                        className={cn("flex w-full items-center justify-between gap-2 rounded p-2 text-left text-sm", index === active ? "bg-primary text-primary-foreground" : "hover:bg-muted")}
                      >
                        <span className="truncate font-medium">{item.label}</span>
                        <span className={hintClasses(index)}>{item.hint}</span>
                      </button>
                    );
                  }
                  return (
                    <div key={item.id} className="flex items-center gap-1">
                      <Link
                        id={`palette-option-${item.id}`}
                        href={item.href}
                        role="option"
                        aria-selected={index === active}
                        onClick={(event) => {
                          event.preventDefault();
                          go(item);
                        }}
                        onMouseEnter={() => setActive(index)}
                        className={optionClasses(index)}
                      >
                        <span className="truncate font-medium">{item.label}</span>
                        <span className={hintClasses(index)}>{item.hint}</span>
                      </Link>
                      {item.kind === "page" && (
                        <button
                          type="button"
                          aria-label={`${favorite ? "Remove" : "Add"} ${item.label} ${favorite ? "from" : "to"} favorites`}
                          aria-pressed={favorite}
                          onClick={() => toggleFavorite(item)}
                          className="rounded p-1.5 text-muted-foreground hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                          <Star className={cn("h-3.5 w-3.5", favorite && "fill-current text-amber-500")} aria-hidden="true" />
                        </button>
                      )}
                    </div>
                  );
                })}
              </div>
            ))}
          </div>
          <p className="mt-1 px-2 text-[11px] text-muted-foreground">↑↓ navigate · Enter open · Esc close · Ctrl/Cmd+K toggle · ★ save favorite</p>
        </div>
      )}
    </div>
  );
}
