import "@testing-library/jest-dom/vitest";
import fs from "node:fs";
import path from "node:path";
import { useState } from "react";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { SearchInput } from "@/components/search-input";
import { Checkbox } from "@/components/ui/checkbox";

function readSrc(rel: string): string {
  return fs.readFileSync(path.resolve(__dirname, "..", ...rel.split("/")), "utf8");
}

afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("shared-layer one-liners — regression tests through the user path", () => {
  describe("SearchInput onChange ref footgun", () => {
    beforeEach(() => {
      vi.useFakeTimers();
    });

    it("calls an inline onChange once per debounced value, not once per parent render", () => {
      const calls: string[] = [];
      // The user path: a list page passes an inline arrow that stores the
      // value in state, so the callback identity changes on every render.
      function Harness() {
        const [value, setValue] = useState("");
        return (
          <SearchInput
            value={value}
            onChange={(next) => {
              calls.push(next);
              setValue(next);
            }}
            placeholder="Search products"
          />
        );
      }
      render(
        <I18nProvider>
          <Harness />
        </I18nProvider>,
      );
      const input = screen.getByLabelText("Search products");
      // Mount fires once with the initial value.
      expect(calls).toEqual([""]);
      fireEvent.change(input, { target: { value: "a" } });
      fireEvent.change(input, { target: { value: "ab" } });
      fireEvent.change(input, { target: { value: "abc" } });
      act(() => {
        vi.advanceTimersByTime(300);
      });
      // Exactly one call for the debounced value. Before the fix the effect
      // depended on the inline onChange identity, so every parent render
      // re-fired onChange("abc") — an extra call (and, in pages that refetch
      // on change, a render loop).
      expect(calls).toEqual(["", "abc"]);
    });

    it("still calls the latest onChange after the parent re-renders for another reason", () => {
      const calls: string[] = [];
      function Harness({ extra }: { extra: string }) {
        const [value, setValue] = useState("");
        return (
          <div>
            <span>{extra}</span>
            <SearchInput
              value={value}
              onChange={(next) => {
                calls.push(next);
                setValue(next);
              }}
              placeholder="Search products"
            />
          </div>
        );
      }
      const { rerender } = render(
        <I18nProvider>
          <Harness extra="one" />
        </I18nProvider>,
      );
      rerender(
        <I18nProvider>
          <Harness extra="two" />
        </I18nProvider>,
      );
      fireEvent.change(screen.getByLabelText("Search products"), { target: { value: "x" } });
      act(() => {
        vi.advanceTimersByTime(300);
      });
      expect(calls).toEqual(["", "x"]);
    });
  });

  describe("mobile checkbox pills (globals.css touch-target rule)", () => {
    it("excludes the small Radix toggle controls from the mobile min-height rule", () => {
      const css = readSrc("app/globals.css");
      const rule = css.match(/@media \(max-width: 640px\) \{[^}]*\}/)?.[0] ?? "";
      expect(rule).toContain('[role="checkbox"]');
      expect(rule).toContain('[role="radio"]');
      expect(rule).toContain('[role="switch"]');
      expect(rule).toContain("min-height: 2.75rem");
    });

    it("renders the list checkbox at its h-4 w-4 size class (not stretched by the rule)", () => {
      render(<Checkbox aria-label="Select order 1" />);
      const box = screen.getByRole("checkbox", { name: "Select order 1" });
      expect(box.className).toContain("h-4");
      expect(box.className).toContain("w-4");
    });
  });
});
