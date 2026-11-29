import { act, renderHook } from "@testing-library/react";
import { beforeEach, describe, expect, it } from "vitest";
import { COMPARE_KEY, COMPARE_MAX, useCompare } from "@/components/compare-store";

describe("guest compare store", () => {
  beforeEach(() => {
    window.localStorage.clear();
  });

  it("persists up to four products without login and clears them", () => {
    const { result } = renderHook(() => useCompare());
    act(() => { result.current.clear(); });

    for (let index = 0; index < COMPARE_MAX; index += 1) {
      act(() => {
        const toggled = result.current.toggle({ id: `p-${index}`, slug: `product-${index}` });
        expect(toggled.saved).toBe(true);
      });
    }

    expect(result.current.count).toBe(COMPARE_MAX);
    const stored = JSON.parse(window.localStorage.getItem(COMPARE_KEY) ?? "[]") as Array<{ slug: string }>;
    expect(stored.map((entry) => entry.slug)).toEqual(["product-0", "product-1", "product-2", "product-3"]);

    act(() => {
      const fifth = result.current.toggle({ id: "p-4", slug: "product-4" });
      expect(fifth).toEqual({ saved: false, full: true });
      expect(result.current.isCompared({ id: "p-1", slug: "product-1" })).toBe(true);
      result.current.toggle({ id: "p-1", slug: "product-1" });
    });
    expect(result.current.count).toBe(3);

    act(() => { result.current.clear(); });
    expect(result.current.count).toBe(0);
    expect(JSON.parse(window.localStorage.getItem(COMPARE_KEY) ?? "[]")).toEqual([]);
  });
});
