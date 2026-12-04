import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ThemeActions } from "@/components/themes/theme-actions";
import type { EcosystemCatalogItem } from "@/services/storefront-theme.service";

const themeServiceMock = vi.hoisted(() => ({ getConfig: vi.fn(), applyPreset: vi.fn(), publish: vi.fn() }));
vi.mock("@/services/storefront-theme.service", () => ({
  storefrontThemeService: themeServiceMock,
  themeCatalogAvailability: () => ({ installable: true, reason: null }),
}));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

const item = {
  id: "siro/fashion",
  name: "Fashion",
  edition: "free",
  status: "published",
  type: "theme",
  license_status: "valid",
  preview_url: "https://example.com/preview",
} as unknown as EcosystemCatalogItem;

beforeEach(() => {
  vi.clearAllMocks();
  themeServiceMock.getConfig.mockResolvedValue({ version: 3 });
  themeServiceMock.applyPreset.mockResolvedValue({ version: 4 });
  themeServiceMock.publish.mockResolvedValue({});
});

afterEach(() => {
  cleanup();
});

describe("theme actions gaps", () => {
  it("cancels the apply confirmation without calling the service", async () => {
    render(<ThemeActions item={item} onDetails={() => undefined} />);
    fireEvent.click(screen.getByRole("button", { name: /Apply/ }));
    const dialog = await screen.findByRole("dialog", { name: "Apply theme" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Apply theme" })).toBeNull());
    expect(themeServiceMock.getConfig).not.toHaveBeenCalled();
  });

  it("shows an error when applying the theme fails", async () => {
    themeServiceMock.applyPreset.mockRejectedValue(new Error("apply down"));
    render(<ThemeActions item={item} onDetails={() => undefined} />);
    fireEvent.click(screen.getByRole("button", { name: /Apply/ }));
    const dialog = await screen.findByRole("dialog", { name: "Apply theme" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("The theme could not be applied. Check storefront access and try again.")).toBeVisible();
  });
});
