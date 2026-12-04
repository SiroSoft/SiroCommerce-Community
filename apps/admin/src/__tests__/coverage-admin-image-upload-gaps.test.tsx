import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import { ImageUpload } from "@/components/ui/image-upload";

const toastMock = vi.hoisted(() => vi.fn());
const uploadMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));
vi.mock("@/services/upload.service", () => ({ uploadService: { upload: uploadMock } }));

beforeEach(() => {
  vi.clearAllMocks();
  uploadMock.mockResolvedValue("https://cdn.example.com/up/photo.png");
  useAuthStore.setState({ user: { email: "admin@example.com", role: "admin" } as never, isAuthenticated: true });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

describe("image upload gaps", () => {
  it("allows a dragover on the drop zone", () => {
    const { container } = render(<I18nProvider><ImageUpload onChange={vi.fn()} /></I18nProvider>);
    const dropzone = container.querySelector("div.border-dashed")!;
    expect(dropzone).toBeInTheDocument();
    // fireEvent returns false when the handler calls preventDefault().
    const event = fireEvent.dragOver(dropzone);
    expect(event).toBe(false);
  });

  it("opens the file picker when Browse is clicked", () => {
    render(<I18nProvider><ImageUpload onChange={vi.fn()} /></I18nProvider>);
    const input = document.querySelector('input[type="file"]') as HTMLInputElement;
    const listener = vi.fn();
    input.addEventListener("click", listener);
    fireEvent.click(screen.getByRole("button", { name: "Browse" }));
    expect(listener).toHaveBeenCalledTimes(1);
  });
});
