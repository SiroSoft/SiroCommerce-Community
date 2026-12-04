import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import { PostForm } from "@/modules/posts/components/post-form";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
const toastMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));
const uploadMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/upload.service", () => ({ uploadService: { upload: uploadMock } }));
// TipTap does not process synthetic input in jsdom, and Radix Select calls
// scrollIntoView (unimplemented in jsdom). The fake editor drives PostForm's
// onChange closure (the unit under test) deterministically; the real editor
// is covered by its own tests.
vi.mock("@/components/ui/rich-text-editor", () => ({
  RichTextEditor: ({ value, onChange, disabled, error }: { value: string; onChange: (html: string) => void; disabled?: boolean; error?: string }) => (
    <div>
      <textarea aria-label="Content editor" value={value} onChange={(event) => onChange(event.target.value)} disabled={disabled} />
      {error && <p>{error}</p>}
    </div>
  ),
}));

const categories = [
  { id: 1, name: "News", slug: "news" },
  { id: 2, name: "Guides", slug: "guides" },
];
const tags = [
  { id: 11, name: "Vue" },
  { id: 12, name: "React" },
];

beforeEach(() => {
  vi.clearAllMocks();
  uploadMock.mockResolvedValue("https://cdn.example.com/up/cover.png");
  const proto = window.HTMLElement.prototype as unknown as Record<string, unknown>;
  proto.__origScrollIntoView = proto.scrollIntoView;
  proto.scrollIntoView = () => {};
  useAuthStore.setState({ user: { email: "admin@example.com", role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/categories") return Promise.resolve({ data: { data: categories, meta: {} } });
    if (path === "/api/tags") return Promise.resolve({ data: { data: tags, meta: {} } });
    return Promise.resolve({ data: { data: [] } });
  });
});

afterEach(() => {
  cleanup();
  const proto = window.HTMLElement.prototype as unknown as Record<string, unknown>;
  if (proto.__origScrollIntoView === undefined) delete proto.scrollIntoView;
  else proto.scrollIntoView = proto.__origScrollIntoView;
  delete proto.__origScrollIntoView;
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

function renderForm(props: Partial<React.ComponentProps<typeof PostForm>> = {}) {
  const onSubmit = vi.fn();
  const onDirtyChange = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <I18nProvider>
        <PostForm onSubmit={onSubmit} isPending={false} onDirtyChange={onDirtyChange} {...props} />
      </I18nProvider>
    </QueryClientProvider>,
  );
  return { onSubmit, onDirtyChange };
}

async function openSelect(index: number) {
  const triggers = await screen.findAllByRole("combobox");
  fireEvent.click(triggers[index]);
  return triggers[index];
}

describe("PostForm", () => {
  it("creates a post with title, tags, category, status and featured", async () => {
    const { onSubmit } = renderForm();
    fireEvent.change(screen.getByLabelText("Title *"), { target: { value: "Hello world" } });
    fireEvent.change(screen.getByLabelText("Excerpt"), { target: { value: "Short intro" } });
    fireEvent.change(screen.getByLabelText("Content editor"), { target: { value: "<p>Body text</p>" } });
    await openSelect(0);
    fireEvent.click(await screen.findByRole("option", { name: "Published" }));
    await openSelect(1);
    fireEvent.click(await screen.findByRole("option", { name: "Guides" }));
    fireEvent.click(screen.getByRole("button", { name: "Vue" }));
    fireEvent.click(screen.getByRole("button", { name: "React" }));
    fireEvent.click(screen.getByRole("button", { name: "React" }));
    fireEvent.click(screen.getByRole("switch"));
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    const data = onSubmit.mock.calls[0][0];
    expect(data.title).toBe("Hello world");
    expect(data.excerpt).toBe("Short intro");
    expect(data.content).toContain("Body text");
    expect(data.status).toBe("published");
    expect(data.category_id).toBe(2);
    expect(data.tag_ids).toEqual([11]);
    expect(data.featured).toBe(true);
  });

  it("reports the dirty state when the title changes", async () => {
    const { onDirtyChange } = renderForm();
    await screen.findByRole("button", { name: "Vue" });
    fireEvent.change(screen.getByLabelText("Title *"), { target: { value: "x" } });
    await waitFor(() => expect(onDirtyChange).toHaveBeenCalledWith(true));
  });

  it("validates title length and required content on submit", async () => {
    renderForm();
    await screen.findByRole("button", { name: "Vue" });
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    expect(await screen.findByText("Title must be at least 2 characters")).toBeVisible();
    expect(await screen.findByText("Content is required")).toBeVisible();
  });

  it("normalizes an empty editor paragraph to empty content in edit mode", async () => {
    const { onSubmit } = renderForm({
      post: {
        id: 5,
        title: "Old title",
        content: "<p>Old body</p>",
        excerpt: "old",
        cover_image: "https://example.com/old.jpg",
        status: "published",
        featured: true,
        category_id: 1,
        tags: [{ id: 12, name: "React" }],
      } as never,
    });
    expect(await screen.findByDisplayValue("Old title")).toBeVisible();
    expect(screen.getByAltText("Preview")).toHaveAttribute("src", "https://example.com/old.jpg");
    fireEvent.change(screen.getByLabelText("Content editor"), { target: { value: "<p></p>" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    expect(onSubmit.mock.calls[0][0].content).toBe("");
    expect(onSubmit.mock.calls[0][0].tag_ids).toEqual([12]);
    expect(onSubmit.mock.calls[0][0].featured).toBe(true);
  });

  it("uploads a cover image through the image upload control", async () => {
    const { onSubmit } = renderForm();
    await screen.findByRole("button", { name: "Vue" });
    fireEvent.change(screen.getByLabelText("Title *"), { target: { value: "With cover" } });
    fireEvent.change(screen.getByLabelText("Content editor"), { target: { value: "<p>Body</p>" } });
    fireEvent.change(document.querySelector('input[type="file"]') as HTMLInputElement, {
      target: { files: [new File(["x"], "cover.png", { type: "image/png" })] },
    });
    expect(await screen.findByAltText("Preview")).toHaveAttribute("src", "https://cdn.example.com/up/cover.png");
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    await waitFor(() => expect(onSubmit).toHaveBeenCalledTimes(1));
    expect(onSubmit.mock.calls[0][0].cover_image).toBe("https://cdn.example.com/up/cover.png");
  });

  it("shows the empty-tags state and disables the form while pending", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/categories") return Promise.resolve({ data: { data: categories, meta: {} } });
      if (path === "/api/tags") return Promise.resolve({ data: { data: [], meta: {} } });
      return Promise.resolve({ data: { data: [] } });
    });
    const { onSubmit } = renderForm({ isPending: true });
    expect(await screen.findByText("No tags available")).toBeVisible();
    expect(screen.getByLabelText("Title *")).toBeDisabled();
    const submit = screen.getByRole("button", { name: /create/i });
    expect(submit).toBeDisabled();
    expect(onSubmit).not.toHaveBeenCalled();
  });
});
