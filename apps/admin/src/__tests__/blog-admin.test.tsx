import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import BlogPage from "@/app/(dashboard)/blog/page";
import { toast } from "@/hooks/use-toast";

const serviceMock = vi.hoisted(() => ({
  settings: vi.fn(),
  updateSettings: vi.fn(),
  posts: vi.fn(),
  post: vi.fn(),
  createPost: vi.fn(),
  updatePost: vi.fn(),
  deletePost: vi.fn(),
  categories: vi.fn(),
  saveCategory: vi.fn(),
  deleteCategory: vi.fn(),
  tags: vi.fn(),
  deleteTag: vi.fn(),
}));
vi.mock("@/services/blog.service", () => ({ blogService: serviceMock }));
vi.mock("@/hooks/use-toast", () => ({ toast: vi.fn() }));
vi.mock("@/components/ui/rich-text-editor", () => ({
  RichTextEditor: ({
    value,
    onChange,
  }: {
    value: string;
    onChange: (html: string) => void;
  }) => (
    <textarea
      aria-label="Body editor"
      value={value}
      onChange={(event) => onChange(event.target.value)}
    />
  ),
}));

const POST = {
  id: "post-1",
  slug: "hello-world",
  title: "Hello world",
  excerpt: "Excerpt",
  body: "<p>Body</p>",
  cover_image_url: "",
  category: { id: "cat-1", slug: "guides", name: "Guides" },
  category_id: "cat-1",
  tags: [{ name: "Sale", slug: "sale" }],
  status: "published" as const,
  is_live: true,
  published_at: "2026-12-01 10:00:00",
  author_name: "Felix",
  featured: false,
  reading_minutes: 1,
  seo_title: "",
  seo_description: "",
  seo_keywords: "",
  og_image_url: "",
  canonical_url: "",
  created_at: null,
  updated_at: null,
};

function primeMocks() {
  serviceMock.settings.mockResolvedValue({
    id: "s1",
    enabled: true,
    title: "Journal",
    description: "Store stories",
    posts_per_page: 12,
  });
  serviceMock.categories.mockResolvedValue({
    categories: [{ id: "cat-1", slug: "guides", name: "Guides", description: "", sort: 0, posts: 1 }],
  });
  serviceMock.tags.mockResolvedValue({ tags: [{ name: "Sale", slug: "sale", posts: 1 }] });
  serviceMock.posts.mockResolvedValue({ posts: [POST], total: 1, page: 1, per_page: 20, pages: 1 });
  serviceMock.createPost.mockResolvedValue(POST);
  serviceMock.updatePost.mockResolvedValue(POST);
  serviceMock.deletePost.mockResolvedValue({ id: "post-1", deleted: true });
  serviceMock.saveCategory.mockResolvedValue({ id: "cat-2", slug: "news", name: "News", description: "", sort: 0, posts: 0 });
  serviceMock.deleteCategory.mockResolvedValue({ slug: "guides", deleted: true, posts_uncategorized: 1 });
  serviceMock.deleteTag.mockResolvedValue({ slug: "sale", deleted: true, posts_updated: 1 });
  serviceMock.updateSettings.mockImplementation(async (input: unknown) => input);
}

beforeEach(() => {
  vi.clearAllMocks();
  primeMocks();
  useAuthStore.setState({
    user: { email: "admin@example.com", role: "admin" } as never,
    isAuthenticated: true,
    isLoading: false,
  } as never);
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false } as never);
});

function renderPage() {
  return render(
    <I18nProvider>
      <BlogPage />
    </I18nProvider>,
  );
}

describe("Blog admin page", () => {
  it("lists posts with status/live badge and category", { timeout: 30000 }, async () => {
    renderPage();
    expect(await screen.findByText("Hello world")).toBeInTheDocument();
    expect(screen.getByText(/Published · Live/)).toBeInTheDocument();
    expect(screen.getByText("/blog/hello-world")).toBeInTheDocument();
  });

  it("creates a scheduled post with category, tags and SEO fields", { timeout: 30000 }, async () => {
    renderPage();
    await screen.findByText("Hello world");
    fireEvent.click(screen.getByRole("button", { name: /New post/ }));
    fireEvent.change(screen.getByLabelText("Title"), { target: { value: "Launch notes" } });
    fireEvent.change(screen.getByLabelText("Body editor"), { target: { value: "<p>Soon</p>" } });
    fireEvent.change(screen.getByLabelText("Category", { selector: "select" }), { target: { value: "guides" } });
    fireEvent.change(screen.getByLabelText("Tags"), { target: { value: "sale, launch" } });
    fireEvent.change(screen.getByLabelText("Status", { selector: "select" }), { target: { value: "scheduled" } });
    fireEvent.change(screen.getByLabelText("Publish at"), { target: { value: "2026-12-24T09:00" } });
    fireEvent.change(screen.getByLabelText("SEO title"), { target: { value: "Launch SEO" } });
    fireEvent.click(screen.getByRole("button", { name: "Save post" }));
    await waitFor(() => expect(serviceMock.createPost).toHaveBeenCalledTimes(1));
    expect(serviceMock.createPost).toHaveBeenCalledWith(
      expect.objectContaining({
        title: "Launch notes",
        body: "<p>Soon</p>",
        category_slug: "guides",
        tags: ["sale", "launch"],
        status: "scheduled",
        published_at: "2026-12-24 09:00:00",
        seo_title: "Launch SEO",
      }),
    );
  });

  it("edits and deletes a post", { timeout: 30000 }, async () => {
    vi.stubGlobal("confirm", vi.fn(() => true));
    renderPage();
    await screen.findByText("Hello world");
    fireEvent.click(screen.getByRole("button", { name: "Edit" }));
    expect(screen.getByLabelText("Title")).toHaveValue("Hello world");
    fireEvent.change(screen.getByLabelText("Title"), { target: { value: "Hello again" } });
    fireEvent.click(screen.getByRole("button", { name: "Save post" }));
    await waitFor(() =>
      expect(serviceMock.updatePost).toHaveBeenCalledWith(
        "post-1",
        expect.objectContaining({ title: "Hello again", slug: "hello-world" }),
      ),
    );
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(serviceMock.deletePost).toHaveBeenCalledWith("post-1"));
    vi.unstubAllGlobals();
  });

  it("manages categories, tags and settings", { timeout: 30000 }, async () => {
    vi.stubGlobal("confirm", vi.fn(() => true));
    renderPage();
    await screen.findByText("Hello world");
    fireEvent.click(screen.getByRole("button", { name: "Categories & tags" }));
    expect(await screen.findByText("Guides")).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Name"), { target: { value: "News" } });
    fireEvent.click(screen.getByRole("button", { name: "Save category" }));
    await waitFor(() =>
      expect(serviceMock.saveCategory).toHaveBeenCalledWith(
        expect.objectContaining({ name: "News" }),
      ),
    );
    fireEvent.click(screen.getByRole("button", { name: "Delete tag: Sale" }));
    await waitFor(() => expect(serviceMock.deleteTag).toHaveBeenCalledWith("sale"));

    fireEvent.click(screen.getByRole("button", { name: "Settings" }));
    expect(await screen.findByLabelText("Blog title")).toHaveValue("Journal");
    fireEvent.change(screen.getByLabelText("Blog title"), { target: { value: "Stories" } });
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    await waitFor(() =>
      expect(serviceMock.updateSettings).toHaveBeenCalledWith(
        expect.objectContaining({ title: "Stories", enabled: true }),
      ),
    );
    vi.unstubAllGlobals();
  });

  it("debounces search and ignores stale responses", { timeout: 30000 }, async () => {
    renderPage();
    await screen.findByText("Hello world");
    const callsAfterLoad = serviceMock.posts.mock.calls.length;
    const input = screen.getByLabelText("Search posts…");
    fireEvent.change(input, { target: { value: "h" } });
    fireEvent.change(input, { target: { value: "he" } });
    fireEvent.change(input, { target: { value: "hel" } });
    // No request per keystroke: the 300ms debounce has not fired yet,
    // and taxonomy/settings are not refetched for a search either.
    expect(serviceMock.posts.mock.calls.length).toBe(callsAfterLoad);
    expect(serviceMock.settings).toHaveBeenCalledTimes(1);
    await waitFor(() =>
      expect(serviceMock.posts).toHaveBeenCalledWith(
        expect.objectContaining({ search: "hel", page: 1 }),
      ),
    );
    expect(serviceMock.settings).toHaveBeenCalledTimes(1);
    expect(serviceMock.categories).toHaveBeenCalledTimes(1);
  });

  it("a slow earlier search cannot overwrite a newer result", { timeout: 30000 }, async () => {
    renderPage();
    await screen.findByText("Hello world");
    let resolveSlow: ((value: unknown) => void) | undefined;
    serviceMock.posts.mockImplementationOnce(
      () => new Promise((resolve) => { resolveSlow = resolve; }),
    );
    serviceMock.posts.mockResolvedValueOnce({
      posts: [{ ...POST, id: "post-2", slug: "newer", title: "Newer result" }],
      total: 1, page: 1, per_page: 20, pages: 1,
    });
    fireEvent.click(screen.getByRole("button", { name: "Draft" }));
    fireEvent.click(screen.getByRole("button", { name: "Published" }));
    expect(await screen.findByText("Newer result")).toBeInTheDocument();
    resolveSlow?.({ posts: [POST], total: 1, page: 1, per_page: 20, pages: 1 });
    await waitFor(() => expect(screen.getByText("Newer result")).toBeInTheDocument());
    expect(screen.queryByText("Hello world")).not.toBeInTheDocument();
  });

  it("delete and save failures toast the right label with the server message", { timeout: 30000 }, async () => {
    vi.stubGlobal("confirm", vi.fn(() => true));
    serviceMock.deletePost.mockRejectedValueOnce(
      Object.assign(new Error("Post is locked"), { status: 409 }),
    );
    serviceMock.createPost.mockRejectedValueOnce(
      Object.assign(new Error("slug is already in use by another category: guides"), { status: 422 }),
    );
    renderPage();
    await screen.findByText("Hello world");
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    await waitFor(() =>
      expect(toast).toHaveBeenCalledWith(
        expect.objectContaining({ title: "Could not delete. Please try again.", description: "Post is locked" }),
      ),
    );
    fireEvent.click(screen.getByRole("button", { name: /New post/ }));
    fireEvent.change(screen.getByLabelText("Title"), { target: { value: "Clash" } });
    fireEvent.click(screen.getByRole("button", { name: "Save post" }));
    await waitFor(() =>
      expect(toast).toHaveBeenCalledWith(
        expect.objectContaining({
          title: "Could not save. Check the fields and try again.",
          description: "slug is already in use by another category: guides",
        }),
      ),
    );
    vi.unstubAllGlobals();
  });

  it("tag delete asks for confirmation first", { timeout: 30000 }, async () => {
    const confirmMock = vi.fn(() => false);
    vi.stubGlobal("confirm", confirmMock);
    renderPage();
    await screen.findByText("Hello world");
    fireEvent.click(screen.getByRole("button", { name: "Categories & tags" }));
    fireEvent.click(await screen.findByRole("button", { name: "Delete tag: Sale" }));
    expect(confirmMock).toHaveBeenCalled();
    expect(serviceMock.deleteTag).not.toHaveBeenCalled();
    vi.unstubAllGlobals();
  });

  it("shows a Retry button (not the tab label) on load failure", { timeout: 30000 }, async () => {
    serviceMock.settings.mockRejectedValue(Object.assign(new Error("boom"), { status: 500 }));
    renderPage();
    expect(await screen.findByRole("button", { name: "Retry" })).toBeInTheDocument();
    expect(screen.getByText("Failed to load the blog.")).toBeInTheDocument();
  });

  it("shows the not-installed state on a backend 404", { timeout: 30000 }, async () => {
    serviceMock.settings.mockRejectedValue(Object.assign(new Error("missing"), { status: 404 }));
    renderPage();
    expect(await screen.findByText(/not installed or enabled/)).toBeInTheDocument();
  });
});
