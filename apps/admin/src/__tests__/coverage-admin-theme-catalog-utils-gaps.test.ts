import "@testing-library/jest-dom/vitest";
import { describe, expect, it } from "vitest";
import { safeThemeUrl, themeLicenseVariant } from "@/components/themes/theme-catalog-utils";

describe("theme catalog utils gaps", () => {
  it("falls back to the outline variant for an unknown license status", () => {
    expect(themeLicenseVariant("mystery" as never)).toBe("outline");
    expect(themeLicenseVariant("valid")).toBe("success");
    expect(themeLicenseVariant("grace")).toBe("warning");
    expect(themeLicenseVariant("missing")).toBe("destructive");
  });

  it("rejects invalid and non-https urls", () => {
    expect(safeThemeUrl("not a url")).toBeNull();
    expect(safeThemeUrl("http://example.com/theme")).toBeNull();
    expect(safeThemeUrl("https://user:pass@example.com/theme")).toBeNull();
    expect(safeThemeUrl("https://example.com/theme")).toBe("https://example.com/theme");
    expect(safeThemeUrl(null)).toBeNull();
  });
});
