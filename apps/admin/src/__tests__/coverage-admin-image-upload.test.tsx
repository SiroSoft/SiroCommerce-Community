import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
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
  vi.restoreAllMocks();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

function renderUpload(props: Partial<React.ComponentProps<typeof ImageUpload>> = {}) {
  const onChange = vi.fn();
  render(
    <I18nProvider>
      <ImageUpload onChange={onChange} {...props} />
    </I18nProvider>,
  );
  return { onChange };
}

function imageFile(name = "photo.png") {
  return new File(["bytes"], name, { type: "image/png" });
}

describe("ImageUpload", () => {
  it("renders the empty state with browse and URL input", () => {
    renderUpload();
    expect(screen.getByText("Drag & drop or click to upload")).toBeVisible();
    expect(screen.getByRole("button", { name: "Browse" })).toBeEnabled();
    expect(screen.getByLabelText("Paste image URL…")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Set" })).toBeDisabled();
  });

  it("uploads a chosen file and shows the preview with remove", async () => {
    const { onChange } = renderUpload();
    const input = document.querySelector('input[type="file"]') as HTMLInputElement;
    fireEvent.change(input, { target: { files: [imageFile()] } });
    expect(await screen.findByAltText("Preview")).toHaveAttribute("src", "https://cdn.example.com/up/photo.png");
    expect(onChange).toHaveBeenCalledWith("https://cdn.example.com/up/photo.png");
    fireEvent.click(screen.getByRole("button", { name: "Remove image" }));
    expect(onChange).toHaveBeenCalledWith("");
    expect(screen.queryByAltText("Preview")).not.toBeInTheDocument();
  });

  it("uploads a dropped image and ignores a dropped non-image", async () => {
    const { onChange } = renderUpload();
    const dropzone = screen.getByText("Drag & drop or click to upload").closest("div")!;
    const nonImage = new File(["x"], "doc.pdf", { type: "application/pdf" });
    fireEvent.drop(dropzone, { dataTransfer: { files: [nonImage] } });
    expect(uploadMock).not.toHaveBeenCalled();
    fireEvent.drop(dropzone, { dataTransfer: { files: [imageFile("dropped.jpg")] } });
    expect(await screen.findByAltText("Preview")).toBeInTheDocument();
    expect(onChange).toHaveBeenCalledWith("https://cdn.example.com/up/photo.png");
  });

  it("reports an upload failure with the server message", async () => {
    const error = Object.assign(new Error("rejected"), {
      response: { data: { meta: { errors: { file: ["File too large"] } } } },
    });
    uploadMock.mockRejectedValueOnce(error);
    const consoleSpy = vi.spyOn(console, "error").mockImplementation(() => {});
    renderUpload();
    const input = document.querySelector('input[type="file"]') as HTMLInputElement;
    fireEvent.change(input, { target: { files: [imageFile()] } });
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({
      description: "File too large",
      variant: "destructive",
    })));
    expect(consoleSpy).toHaveBeenCalledWith("Upload failed", error);
  });

  it("falls back to the plain server message and then the generic description", async () => {
    const plain = Object.assign(new Error("plain"), { response: { data: { message: "Bad file" } } });
    uploadMock.mockRejectedValueOnce(plain);
    vi.spyOn(console, "error").mockImplementation(() => {});
    renderUpload();
    fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: [imageFile()] } });
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Bad file" })));
    cleanup();

    uploadMock.mockRejectedValueOnce(new Error("no response at all"));
    renderUpload();
    fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, { target: { files: [imageFile()] } });
    await waitFor(() => expect(toastMock).toHaveBeenCalledTimes(2));
    expect(toastMock.mock.calls[1][0].description).toBe("An unexpected server error occurred. Please try again later.");
  });

  it("accepts a URL and clears the input", async () => {
    const { onChange } = renderUpload();
    const urlInput = screen.getByLabelText("Paste image URL…");
    fireEvent.change(urlInput, { target: { value: "https://example.com/a.jpg" } });
    fireEvent.click(screen.getByRole("button", { name: "Set" }));
    expect(await screen.findByAltText("Preview")).toHaveAttribute("src", "https://example.com/a.jpg");
    expect(onChange).toHaveBeenCalledWith("https://example.com/a.jpg");
    expect(screen.queryByLabelText("Paste image URL…")).not.toBeInTheDocument();
  });

  it("syncs the preview when the value prop changes and shows the initial value", () => {
    const { rerender } = render(
      <I18nProvider>
        <ImageUpload value="https://example.com/first.jpg" onChange={vi.fn()} />
      </I18nProvider>,
    );
    expect(screen.getByAltText("Preview")).toHaveAttribute("src", "https://example.com/first.jpg");
    rerender(
      <I18nProvider>
        <ImageUpload value="https://example.com/second.jpg" onChange={vi.fn()} />
      </I18nProvider>,
    );
    expect(screen.getByAltText("Preview")).toHaveAttribute("src", "https://example.com/second.jpg");
  });

  it("shows an error message", () => {
    renderUpload({ error: "Cover image is required" });
    expect(screen.getByText("Cover image is required")).toBeVisible();
  });

  it("locks the control when disabled", () => {
    renderUpload({ disabled: true, value: "https://example.com/x.jpg" });
    expect(screen.queryByRole("button", { name: "Remove image" })).not.toBeInTheDocument();
    expect(screen.queryByText(/demo/i)).not.toBeInTheDocument();
  });

  it("locks the control for the demo account and explains it", () => {
    useAuthStore.setState({ user: { email: "demo@skeleton.sirophp.com", role: "admin" } as never, isAuthenticated: true });
    renderUpload();
    expect(screen.getByRole("button", { name: "Browse" })).toBeDisabled();
    expect(screen.getByLabelText("Paste image URL…")).toBeDisabled();
    expect(screen.getByText(/demo/i)).toBeVisible();
  });
});
