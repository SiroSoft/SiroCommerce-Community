import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import TagsPage from "@/app/(dashboard)/tags/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => "/tags" }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const tag1 = { id: 3, name: "Summer", slug: "summer", color: "#ff0000", created_at: "2026-09-23T10:00:00Z" };
const tag2 = { id: 4, name: "Winter", slug: "winter", created_at: "2026-09-24T10:00:00Z" };
const nonRetryable = () => Object.assign(new Error("tags down"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

function listEnvelope(tags: unknown[], page = 1, lastPage = 1) {
  return Promise.resolve({ data: { data: tags, meta: { page, per_page: 10, total: tags.length, last_page: lastPage } }, status: 200, headers: new Headers() });
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
    if (path === "/api/tags") {
      const page = Number(options?.params?.page ?? 1);
      return listEnvelope(page === 1 ? [tag1, tag2] : [tag2], page, 2);
    }
    if (path === "/api/v2/admin/saved-filters") return ok([]);
    return ok({ data: [], meta: {} });
  });
  apiMock.post.mockResolvedValue(ok({ ...tag1, id: 5 }));
  apiMock.put.mockResolvedValue(ok(tag1));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

async function renderPage() {
  renderWithProviders(<TagsPage />);
  expect(await screen.findByText("Summer")).toBeVisible();
}

describe("tags page gaps", () => {
  it("creates a tag through every form field", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Create Tag" }));
    const dialog = await screen.findByRole("dialog", { name: "Create Tag" });
    fireEvent.change(within(dialog).getByLabelText("Name *"), { target: { value: "Autumn" } });
    fireEvent.change(within(dialog).getByLabelText("Color"), { target: { value: "#123456" } });
    fireEvent.change(within(dialog).getByLabelText("Description"), { target: { value: "Fall labels" } });
    fireEvent.click(within(dialog).getByRole("switch"));
    fireEvent.click(within(dialog).getByRole("button", { name: "Create" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/tags",
      expect.objectContaining({ name: "Autumn", color: "#123456", description: "Fall labels", is_active: false }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Tag" })).toBeNull());
  });

  it("edits a tag and closes the dialog with Escape", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Edit Summer" }));
    const dialog = await screen.findByRole("dialog", { name: "Edit Tag" });
    expect(within(dialog).getByLabelText("Name *")).toHaveValue("Summer");
    fireEvent.change(within(dialog).getByLabelText("Color"), { target: { value: "#00ff00" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/tags/3",
      expect.objectContaining({ name: "Summer", color: "#00ff00" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Tag" })).toBeNull());

    fireEvent.click(screen.getByRole("button", { name: "Edit Summer" }));
    const pristine = await screen.findByRole("dialog", { name: "Edit Tag" });
    fireEvent.keyDown(pristine, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Tag" })).toBeNull());
    expect(apiMock.put).toHaveBeenCalledTimes(1);
  });

  it("deletes a tag after confirmation and cancels the dialog too", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Delete Summer" }));
    const dialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Delete Summer" }));
    const confirmDialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(apiMock.delete).toHaveBeenCalledWith("/api/tags/3", expect.objectContaining({ idempotencyKey: expect.any(String) })));
  });

  it("shows the list error and retries", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/tags") return Promise.reject(nonRetryable());
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<TagsPage />);
    expect(await screen.findByText("tags down")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/tags") return listEnvelope([tag1, tag2]);
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Summer")).toBeVisible();
  });

  it("pages, changes the page size and jumps", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Next page" }));
    expect(await screen.findByText("Winter")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Rows per page"), { target: { value: "20" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/tags", expect.objectContaining({ params: expect.objectContaining({ per_page: 20, page: 1 }) })));
    fireEvent.change(await screen.findByLabelText("Go to page"), { target: { value: "2" } });
    fireEvent.click(screen.getByRole("button", { name: "Go" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/tags", expect.objectContaining({ params: expect.objectContaining({ page: 2 }) })));
  });

  it("applies a saved quick filter", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/tags") return listEnvelope([tag1, tag2]);
      if (path === "/api/v2/admin/saved-filters") return ok([{ id: "f-1", name: "Summer only", resource: "tags", filters: { search: "Summer" } }]);
      return ok({ data: [], meta: {} });
    });
    await renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Apply quick filter Summer only" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/tags", expect.objectContaining({ params: expect.objectContaining({ search: "Summer" }) })));
  });

  it("opens the create dialog from the empty state", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/tags") return listEnvelope([]);
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<TagsPage />);
    await waitFor(() => expect(screen.getAllByRole("button", { name: "Create Tag" })).toHaveLength(2));
    fireEvent.click(screen.getAllByRole("button", { name: "Create Tag" })[1]!);
    expect(await screen.findByRole("dialog", { name: "Create Tag" })).toBeInTheDocument();
  });
});
