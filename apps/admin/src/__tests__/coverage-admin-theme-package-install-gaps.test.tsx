import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ThemePackageInstall } from "@/components/themes/theme-package-install";

const themeServiceMock = vi.hoisted(() => ({ importThemeArchive: vi.fn() }));
vi.mock("@/services/storefront-theme.service", () => ({ storefrontThemeService: themeServiceMock }));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

beforeEach(() => {
  vi.clearAllMocks();
  themeServiceMock.importThemeArchive.mockResolvedValue({});
});

afterEach(() => {
  cleanup();
});

describe("theme package install gaps", () => {
  it("opens the file picker when the install button is clicked", () => {
    render(<ThemePackageInstall />);
    const input = screen.getByLabelText("Theme package zip") as HTMLInputElement;
    const listener = vi.fn();
    input.addEventListener("click", listener);
    fireEvent.click(screen.getByRole("button", { name: "Install theme package" }));
    expect(listener).toHaveBeenCalledTimes(1);
  });

  it("shows an error when the import fails", async () => {
    themeServiceMock.importThemeArchive.mockRejectedValue(new Error("import down"));
    render(<ThemePackageInstall />);
    const input = screen.getByLabelText("Theme package zip") as HTMLInputElement;
    const zip = new File(["pk"], "theme.zip", { type: "application/zip" });
    fireEvent.change(input, { target: { files: [zip] } });
    expect(await screen.findByText("The theme package could not be imported. Check the archive and license, then try again.")).toBeVisible();
  });
});
