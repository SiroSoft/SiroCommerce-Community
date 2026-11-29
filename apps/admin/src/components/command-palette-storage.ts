export interface PaletteRoute {
  href: string;
  label: string;
}

export const PALETTE_FAVORITES_KEY = "siro.admin.palette.favorites";
export const PALETTE_RECENT_KEY = "siro.admin.palette.recent";
export const OPEN_COMMAND_PALETTE_EVENT = "siro:open-command-palette";

const FAVORITE_LIMIT = 12;
const RECENT_LIMIT = 6;

function safeStorage(): Storage | null {
  try {
    if (typeof window === "undefined") return null;
    return window.localStorage ?? null;
  } catch {
    // Private mode or blocked storage: favorites/recent simply do not persist.
    return null;
  }
}

function isRoute(value: unknown): value is PaletteRoute {
  if (!value || typeof value !== "object") return false;
  const candidate = value as { href?: unknown; label?: unknown };
  return typeof candidate.href === "string" && candidate.href.startsWith("/") && typeof candidate.label === "string" && candidate.label.length > 0;
}

function readRoutes(key: string, limit: number): PaletteRoute[] {
  const store = safeStorage();
  if (!store) return [];
  try {
    const raw = store.getItem(key);
    if (!raw) return [];
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) return [];
    return parsed.filter(isRoute).slice(0, limit);
  } catch {
    return [];
  }
}

function writeRoutes(key: string, routes: PaletteRoute[]): void {
  const store = safeStorage();
  if (!store) return;
  try {
    store.setItem(key, JSON.stringify(routes));
  } catch {
    // Private mode or quota exceeded — keep the in-memory list usable.
  }
}

export function getFavoriteRoutes(): PaletteRoute[] {
  return readRoutes(PALETTE_FAVORITES_KEY, FAVORITE_LIMIT);
}

export function getRecentRoutes(): PaletteRoute[] {
  return readRoutes(PALETTE_RECENT_KEY, RECENT_LIMIT);
}

export function isFavoriteRoute(href: string): boolean {
  return getFavoriteRoutes().some((route) => route.href === href);
}

export function toggleFavoriteRoute(route: PaletteRoute): PaletteRoute[] {
  const current = getFavoriteRoutes();
  const exists = current.some((item) => item.href === route.href);
  const next = exists ? current.filter((item) => item.href !== route.href) : [route, ...current].slice(0, FAVORITE_LIMIT);
  writeRoutes(PALETTE_FAVORITES_KEY, next);
  return next;
}

export function recordRecentRoute(route: PaletteRoute): PaletteRoute[] {
  const current = getRecentRoutes().filter((item) => item.href !== route.href);
  const next = [route, ...current].slice(0, RECENT_LIMIT);
  writeRoutes(PALETTE_RECENT_KEY, next);
  return next;
}

export function openCommandPalette(): void {
  if (typeof window === "undefined") return;
  window.dispatchEvent(new CustomEvent(OPEN_COMMAND_PALETTE_EVENT));
}
