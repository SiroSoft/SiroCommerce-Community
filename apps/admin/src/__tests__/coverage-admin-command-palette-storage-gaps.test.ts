import "@testing-library/jest-dom/vitest";
import { afterEach, describe, expect, it, vi } from "vitest";
import {
  OPEN_COMMAND_PALETTE_EVENT,
  getFavoriteRoutes,
  getRecentRoutes,
  openCommandPalette,
  recordRecentRoute,
  toggleFavoriteRoute,
} from "@/components/command-palette-storage";

const route = { href: "/orders", label: "Orders" };

afterEach(() => {
  localStorage.clear();
  vi.restoreAllMocks();
});

describe("command palette storage gaps", () => {
  it("returns empty lists when storage throws", () => {
    const descriptor = Object.getOwnPropertyDescriptor(window, "localStorage");
    Object.defineProperty(window, "localStorage", {
      configurable: true,
      get() {
        throw new Error("storage blocked");
      },
    });
    try {
      expect(getFavoriteRoutes()).toEqual([]);
      expect(getRecentRoutes()).toEqual([]);
      expect(toggleFavoriteRoute(route)).toEqual([route]);
      expect(recordRecentRoute(route)).toEqual([route]);
    } finally {
      if (descriptor) Object.defineProperty(window, "localStorage", descriptor);
    }
  });

  it("dispatches the open event", () => {
    const listener = vi.fn();
    window.addEventListener(OPEN_COMMAND_PALETTE_EVENT, listener);
    try {
      openCommandPalette();
      expect(listener).toHaveBeenCalledTimes(1);
    } finally {
      window.removeEventListener(OPEN_COMMAND_PALETTE_EVENT, listener);
    }
  });
});
