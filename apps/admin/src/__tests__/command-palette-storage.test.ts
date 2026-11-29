import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
  PALETTE_FAVORITES_KEY,
  PALETTE_RECENT_KEY,
  getFavoriteRoutes,
  getRecentRoutes,
  isFavoriteRoute,
  recordRecentRoute,
  toggleFavoriteRoute,
} from "@/components/command-palette-storage";

describe("command palette storage", () => {
  beforeEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it("ignores corrupted or unsafe stored values", () => {
    localStorage.setItem(PALETTE_FAVORITES_KEY, "{not json");
    expect(getFavoriteRoutes()).toEqual([]);

    localStorage.setItem(
      PALETTE_RECENT_KEY,
      JSON.stringify([{ href: "orders" }, { href: "/orders", label: "Orders" }, { label: "No href" }]),
    );
    expect(getRecentRoutes()).toEqual([{ href: "/orders", label: "Orders" }]);
  });

  it("dedupes recent routes and caps the list at six", () => {
    for (let index = 0; index < 8; index += 1) {
      recordRecentRoute({ href: `/page-${index}`, label: `Page ${index}` });
    }
    recordRecentRoute({ href: "/page-3", label: "Page 3" });

    const recent = getRecentRoutes();
    expect(recent).toHaveLength(6);
    expect(recent[0]).toEqual({ href: "/page-3", label: "Page 3" });
    expect(recent.filter((route) => route.href === "/page-3")).toHaveLength(1);
  });

  it("toggles favorites on and off", () => {
    const route = { href: "/orders", label: "Orders" };

    expect(toggleFavoriteRoute(route)).toEqual([route]);
    expect(isFavoriteRoute("/orders")).toBe(true);

    expect(toggleFavoriteRoute(route)).toEqual([]);
    expect(isFavoriteRoute("/orders")).toBe(false);
  });

  it("stays usable when private mode blocks localStorage writes", () => {
    vi.spyOn(Storage.prototype, "setItem").mockImplementation(() => {
      throw new Error("storage blocked");
    });

    expect(() => recordRecentRoute({ href: "/orders", label: "Orders" })).not.toThrow();
    expect(getRecentRoutes()).toEqual([]);
  });
});
