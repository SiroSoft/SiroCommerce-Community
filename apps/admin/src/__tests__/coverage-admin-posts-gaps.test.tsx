import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import PostsPage from "@/app/(dashboard)/posts/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => "/posts" }));
vi.mock("@/components/ui/rich-text-editor", () => ({
  RichTextEditor: ({ value, onChange, disabled, error }: { value: string; onChange: (html: string) => void; disabled?: boolean; error?: string }) => (
    <div>
      <textarea aria-label="Content editor" value={value} onChange={(event) => onChange(event.target.value)} disabled={disabled} />
      {error && <p>{error}</p>}
    </div>
  ),
}));
const uploadMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/upload.service", () => ({ uploadService: { upload: uploadMock } }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const post1 = { id: 5, title: "Hello world", content: "<p>Body text</p>", author_name: "Admin", status: "published", featured: false, category_name: "Guides", category_id: 2, created_at: "2026-09-23T10:00:00Z" };
const post2 = { id: 6, title: "Second post", content: "<p>More</p>", author_name: "Admin", status: "draft", featured: true, category_name: "News", category_id: 1, created_at: "2026-09-24T10:00:00Z" };
const categories = [{ id: 1, name: "News", slug: "news" }, { id: 2, name: "Guides", slug: "guides" }];
const tags = [{ id: 11, name: "Vue" }, { id: 12, name: "React" }];
const nonRetryable = () => Object.assign(new Error("posts down"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

function listEnvelope(posts: unknown[], page = 1, lastPage = 1) {
  return Promise.resolve({ data: { data: posts, meta: { page, per_page: 10, total: posts.length, last_page: lastPage } }, status: 200, headers: new Headers() });
}

beforeEach(() => {
  vi.clearAllMocks();
  uploadMock.mockResolvedValue("https://cdn.example.com/up/cover.png");
  window.HTMLElement.prototype.scrollIntoView = () => {};
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
    if (path === "/api/posts") {
      const page = Number(options?.params?.page ?? 1);
      return listEnvelope(page === 1 ? [post1, post2] : [post2], page, 2);
    }
    if (path === "/api/categories") return ok(categories);
    if (path === "/api/tags") return ok(tags);
    if (path === "/api/v2/admin/saved-filters") return ok([]);
    return ok({ data: [], meta: {} });
  });
  apiMock.post.mockResolvedValue(ok({ ...post1, id: 7 }));
  apiMock.put.mockResolvedValue(ok(post1));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

async function renderPage() {
  renderWithProviders(<PostsPage />);
  expect(await screen.findByText("Hello world")).toBeVisible();
}

async function openSelect(dialog: HTMLElement, index: number) {
  const triggers = await within(dialog).findAllByRole("combobox");
  fireEvent.click(triggers[index]!);
}

describe("posts page gaps", () => {
  it("creates a post through the header button and the form", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Create Post" }));
    const dialog = await screen.findByRole("dialog", { name: "Create Post" });
    fireEvent.change(within(dialog).getByLabelText("Title *"), { target: { value: "Hello world" } });
    fireEvent.change(within(dialog).getByLabelText("Excerpt"), { target: { value: "Short intro" } });
    fireEvent.change(within(dialog).getByLabelText("Content editor"), { target: { value: "<p>Body text</p>" } });
    await openSelect(dialog, 0);
    fireEvent.click(await screen.findByRole("option", { name: "Published" }));
    await openSelect(dialog, 1);
    fireEvent.click(await screen.findByRole("option", { name: "Guides" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Vue" }));
    fireEvent.click(within(dialog).getByRole("switch"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/posts",
      expect.objectContaining({ title: "Hello world", excerpt: "Short intro", content: expect.stringContaining("Body text"), status: "published", category_id: 2, tag_ids: [11], featured: true }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Post" })).toBeNull());
  });

  it("edits a post and closes the pristine dialog with Escape", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Edit Hello world" }));
    const dialog = await screen.findByRole("dialog", { name: "Edit Post" });
    expect(within(dialog).getByLabelText("Title *")).toHaveValue("Hello world");
    fireEvent.change(within(dialog).getByLabelText("Title *"), { target: { value: "Hello world v2" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/posts/5",
      expect.objectContaining({ title: "Hello world v2" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Post" })).toBeNull());

    fireEvent.click(screen.getByRole("button", { name: "Edit Hello world" }));
    const pristine = await screen.findByRole("dialog", { name: "Edit Post" });
    fireEvent.keyDown(pristine, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Post" })).toBeNull());
    expect(apiMock.put).toHaveBeenCalledTimes(1);
  });

  it("guards a dirty post form against closing and discards on confirmation", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Create Post" }));
    const dialog = await screen.findByRole("dialog", { name: "Create Post" });
    fireEvent.change(within(dialog).getByLabelText("Title *"), { target: { value: "Dirty" } });
    fireEvent.keyDown(dialog, { key: "Escape" });
    const confirmDialog = await screen.findByRole("dialog", { name: "Discard unsaved changes?" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull());
    expect(screen.getByRole("dialog", { name: "Create Post" })).toBeInTheDocument();
    fireEvent.pointerDown(document.body);
    expect(screen.getByRole("dialog", { name: "Create Post" })).toBeInTheDocument();
    fireEvent.keyDown(dialog, { key: "Escape" });
    const confirmAgain = await screen.findByRole("dialog", { name: "Discard unsaved changes?" });
    fireEvent.click(within(confirmAgain).getByRole("button", { name: "Discard" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Post" })).toBeNull());
  });

  it("deletes a post after confirmation and cancels the dialog too", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Delete Hello world" }));
    const dialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Delete Hello world" }));
    const confirmDialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(apiMock.delete).toHaveBeenCalledWith("/api/posts/5", expect.objectContaining({ idempotencyKey: expect.any(String) })));
  });

  it("shows the list error and retries", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/posts") return Promise.reject(nonRetryable());
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<PostsPage />);
    expect(await screen.findByText("posts down")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/posts") return listEnvelope([post1, post2]);
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Hello world")).toBeVisible();
  });

  it("pages, changes the page size and jumps", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Next page" }));
    expect(await screen.findByText("Second post")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Rows per page"), { target: { value: "20" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/posts", expect.objectContaining({ params: expect.objectContaining({ per_page: 20, page: 1 }) })));
    fireEvent.change(await screen.findByLabelText("Go to page"), { target: { value: "2" } });
    fireEvent.click(screen.getByRole("button", { name: "Go" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/posts", expect.objectContaining({ params: expect.objectContaining({ page: 2 }) })));
  });

  it("applies a saved quick filter", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/posts") return listEnvelope([post1, post2]);
      if (path === "/api/v2/admin/saved-filters") return ok([{ id: "f-1", name: "Published only", resource: "posts", filters: { status: "published" } }]);
      return ok({ data: [], meta: {} });
    });
    await renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Apply quick filter Published only" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/posts", expect.objectContaining({ params: expect.objectContaining({ status: "published" }) })));
  });

  it("opens the create dialog from the empty state", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/posts") return listEnvelope([]);
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<PostsPage />);
    await waitFor(() => expect(screen.getAllByRole("button", { name: "Create Post" })).toHaveLength(2));
    const buttons = screen.getAllByRole("button", { name: "Create Post" });
    fireEvent.click(buttons[1]!);
    expect(await screen.findByRole("dialog", { name: "Create Post" })).toBeInTheDocument();
  });
});
