import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import CategoriesPage from "@/app/(dashboard)/categories/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => "/categories" }));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const category = { id: 5, name: "Apparel", slug: "apparel", is_active: true, sort_order: 1, created_at: "2026-09-23T10:00:00Z" };
const category2 = { id: 6, name: "Winter", slug: "winter", is_active: true, sort_order: 2, created_at: "2026-09-24T10:00:00Z" };
const nonRetryable = () => Object.assign(new Error("categories down"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  // Radix Select calls scrollIntoView, which jsdom does not implement.
  window.HTMLElement.prototype.scrollIntoView = () => {};
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/categories") return Promise.resolve({ data: { data: [category, category2], meta: { page: 1, last_page: 1, total: 2 } }, status: 200, headers: new Headers() });
    if (path === "/api/v2/admin/saved-filters") return ok([]);
    return ok({ data: [], meta: {} });
  });
  apiMock.post.mockResolvedValue(ok({ ...category2, id: 7 }));
  apiMock.put.mockResolvedValue(ok(category));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

async function openCreateDialog() {
  renderWithProviders(<CategoriesPage />);
  expect(await screen.findByText("Apparel")).toBeVisible();
  fireEvent.click(screen.getByRole("button", { name: "Create Category" }));
  return screen.findByRole("dialog", { name: "Create Category" });
}

describe("categories page gaps", () => {
  it("creates a category through every form field", async () => {
    const dialog = await openCreateDialog();
    const form = await dialog;
    fireEvent.change(within(form).getByLabelText("Name *"), { target: { value: "Winter Gear" } });
    fireEvent.change(within(form).getByLabelText("Description"), { target: { value: "Cold gear" } });
    fireEvent.change(within(form).getByLabelText("Paste image URL…"), { target: { value: "https://example.com/icon.png" } });
    fireEvent.click(within(form).getByRole("button", { name: "Set" }));
    expect(within(form).getByLabelText("Remove image")).toBeInTheDocument();
    fireEvent.change(within(form).getByLabelText("Color"), { target: { value: "#123456" } });
    fireEvent.change(within(form).getByLabelText("Sort Order"), { target: { value: "3" } });
    fireEvent.click(within(form).getByRole("combobox"));
    fireEvent.click(await screen.findByRole("option", { name: "Apparel" }));
    fireEvent.click(within(form).getByRole("switch"));
    fireEvent.click(within(form).getByRole("button", { name: "Create" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/categories",
      expect.objectContaining({ name: "Winter Gear", description: "Cold gear", icon: "https://example.com/icon.png", color: "#123456", parent_id: 5, is_active: false }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Category" })).toBeNull());
  });

  it("edits a category and saves the update", async () => {
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Edit Apparel" }));
    const dialog = await screen.findByRole("dialog", { name: "Edit Category" });
    expect(within(dialog).getByLabelText("Name *")).toHaveValue("Apparel");
    fireEvent.change(within(dialog).getByLabelText("Color"), { target: { value: "#ff0000" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/categories/5",
      expect.objectContaining({ name: "Apparel", color: "#ff0000" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Category" })).toBeNull());
  });

  it("closes the create dialog with Escape without submitting", async () => {
    const dialog = await openCreateDialog();
    fireEvent.keyDown(await dialog, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Create Category" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("deletes a category after confirmation and cancels the dialog too", async () => {
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Delete Apparel" }));
    const dialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole("button", { name: "Delete Apparel" }));
    const confirmDialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(apiMock.delete).toHaveBeenCalledWith("/api/categories/5", expect.objectContaining({ idempotencyKey: expect.any(String) })));
  });

  it("shows the list error, retries, and restores focus to the region", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/categories") return Promise.reject(nonRetryable());
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("categories down")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/categories") return Promise.resolve({ data: { data: [category], meta: { page: 1, last_page: 1, total: 1 } }, status: 200, headers: new Headers() });
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Apparel")).toBeVisible();
    await waitFor(() => expect(document.activeElement?.getAttribute("aria-label")).toBe("Categories"));
  });

  it("pages, sorts and changes the page size", async () => {
    apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
      if (path === "/api/categories") {
        const page = Number(options?.params?.page ?? 1);
        return Promise.resolve({ data: { data: page === 1 ? [category] : [category2], meta: { page, last_page: 2, total: 2 } }, status: 200, headers: new Headers() });
      }
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Next page" }));
    expect(await screen.findByText("Winter")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Rows per page"), { target: { value: "20" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/categories", expect.objectContaining({ params: expect.objectContaining({ per_page: 20, page: 1 }) })));
    fireEvent.click(screen.getByRole("button", { name: "Name" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/categories", expect.objectContaining({ params: expect.objectContaining({ sort: "name" }) })));
  });

  it("forwards the debounced search text to the list endpoint", async () => {
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Search Categories..."), { target: { value: "app" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/categories", expect.objectContaining({ params: expect.objectContaining({ search: "app" }) })), { timeout: 3000 });
  });

  it("applies a saved quick filter", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/categories") return Promise.resolve({ data: { data: [category], meta: { page: 1, last_page: 1, total: 1 } }, status: 200, headers: new Headers() });
      if (path === "/api/v2/admin/saved-filters") return ok([{ id: "f-1", name: "Apparel only", resource: "categories", filters: { search: "Apparel" } }]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    fireEvent.click(await screen.findByRole("button", { name: "Apply quick filter Apparel only" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/categories", expect.objectContaining({ params: expect.objectContaining({ search: "Apparel" }) })));
  });

  it("opens the create dialog from the table empty state", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/categories") return Promise.resolve({ data: { data: [], meta: { page: 1, last_page: 1, total: 0 } }, status: 200, headers: new Headers() });
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return ok({ data: [], meta: {} });
    });
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("No data available")).toBeVisible();
    const buttons = screen.getAllByRole("button", { name: "Create Category" });
    expect(buttons).toHaveLength(2);
    fireEvent.click(buttons[1]);
    expect(await screen.findByRole("dialog", { name: "Create Category" })).toBeVisible();
  });

  it("closes the edit dialog with Escape without saving", async () => {
    renderWithProviders(<CategoriesPage />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Edit Apparel" }));
    expect(await screen.findByRole("dialog", { name: "Edit Category" })).toBeVisible();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit Category" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
  });
});
