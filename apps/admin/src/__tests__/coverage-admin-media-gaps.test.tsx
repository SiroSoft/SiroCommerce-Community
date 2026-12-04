import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import MediaPage from "@/app/(dashboard)/media/page";

const mediaServiceMock = vi.hoisted(() => ({
  list: vi.fn(),
  upload: vi.fn(),
  remove: vi.fn(),
}));
vi.mock("@/services/media-library.service", () => ({ mediaLibraryService: mediaServiceMock }));

const asset = {
  id: "a-1",
  url: "https://cdn.example.test/hero.jpg",
  type: "image",
  mime_type: "image/jpeg",
  title: "Hero image",
  alt: "Hero",
  size_bytes: 1234,
};

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  mediaServiceMock.list.mockResolvedValue({ items: [asset], total: 1 });
  mediaServiceMock.remove.mockResolvedValue(undefined);
  Object.assign(navigator, { clipboard: { writeText: vi.fn().mockResolvedValue(undefined) } });
});

afterEach(() => {
  cleanup();
});

async function renderPage() {
  render(<I18nProvider><MediaPage /></I18nProvider>);
  expect(await screen.findByText("Hero image")).toBeVisible();
}

describe("media page gaps", () => {
  it("copies the asset URL to the clipboard", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Copy URL" }));
    await waitFor(() => expect(navigator.clipboard.writeText).toHaveBeenCalledWith("https://cdn.example.test/hero.jpg"));
    expect(await screen.findByText("URL copied")).toBeVisible();
  });

  it("falls back to showing the URL when the clipboard write fails", async () => {
    (navigator.clipboard.writeText as unknown as ReturnType<typeof vi.fn>).mockRejectedValueOnce(new Error("denied"));
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Copy URL" }));
    expect(await screen.findByText("https://cdn.example.test/hero.jpg")).toBeVisible();
  });

  it("marks a broken image as unavailable", async () => {
    await renderPage();
    fireEvent.error(screen.getByAltText("Hero"));
    expect(await screen.findByText("image unavailable · image/jpeg")).toBeVisible();
  });

  it("cancels the delete confirmation without removing the asset", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    const dialog = await screen.findByRole("dialog", { name: "Delete media asset" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Delete media asset" })).toBeNull());
    expect(mediaServiceMock.remove).not.toHaveBeenCalled();
  });
});
