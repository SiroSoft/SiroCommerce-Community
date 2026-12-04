import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import VendorsPage from "@/app/(dashboard)/vendors/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const envelope = (body: unknown) => Promise.resolve({ data: body, status: 200, headers: new Headers() });
const vendor = { id: "v-1", name: "North Loom", slug: "north-loom", status: "active", commission_bps: 500, contact_email: null, description: "Independent studio", products_count: 2, created_at: "2026-11-20T10:00:00Z" };
const vendor2 = { id: "v-2", name: "Second Loom", slug: "second-loom", status: "suspended", commission_bps: 300, contact_email: null, description: "", products_count: 0, created_at: "2026-11-21T10:00:00Z" };

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  // isAuthenticated stays false: the vendors page never calls useAuth, so
  // the gate reads the store user directly.
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/vendors") return envelope({ data: [vendor], meta: { page: 1, per_page: 20, total: 1, last_page: 1 } });
    if (path === "/api/v2/admin/saved-filters") return ok([]);
    return envelope({ data: [], meta: { page: 1, per_page: 20, total: 0, last_page: 1 } });
  });
  apiMock.post.mockResolvedValue(ok({ ...vendor, id: "v-2", name: "Second Loom", slug: "second-loom" }));
  apiMock.put.mockResolvedValue(ok({ ...vendor, status: "suspended" }));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

describe("vendors page gaps", () => {
  it("forwards the debounced search text to the list endpoint", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Search vendors..."), { target: { value: "loom" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/vendors", expect.objectContaining({ params: expect.objectContaining({ q: "loom" }) })), { timeout: 3000 });
  });

  it("forwards the status filter to the list endpoint", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Filter vendors by status"), { target: { value: "suspended" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/vendors", expect.objectContaining({ params: expect.objectContaining({ status: "suspended" }) })));
  });

  it("applies a saved quick filter", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/vendors") return envelope({ data: [vendor], meta: { page: 1, per_page: 20, total: 1, last_page: 1 } });
      if (path === "/api/v2/admin/saved-filters") return ok([{ id: "f-1", name: "Suspended only", resource: "vendors", filters: { status: "suspended" } }]);
      return envelope({ data: [], meta: { page: 1, per_page: 20, total: 0, last_page: 1 } });
    });
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.click(await screen.findByRole("button", { name: "Apply quick filter Suspended only" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/vendors", expect.objectContaining({ params: expect.objectContaining({ status: "suspended" }) })));
  });

  it("shows the load error and retries", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/vendors") return Promise.reject(new Error("vendors down"));
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return envelope({ data: [], meta: {} });
    });
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("vendors down")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/vendors") return envelope({ data: [vendor], meta: { page: 1, per_page: 20, total: 1, last_page: 1 } });
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return envelope({ data: [], meta: {} });
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("North Loom")).toBeVisible();
  });

  it("edits a vendor through the dialog and saves the update", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Edit North Loom" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByLabelText("Name")).toHaveValue("North Loom");
    fireEvent.change(within(dialog).getByLabelText("Name"), { target: { value: "North Loom Studio" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /save/i }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith("/api/admin/vendors/v-1", expect.objectContaining({ name: "North Loom Studio" }), expect.objectContaining({ idempotencyKey: expect.any(String) })));
  });

  it("pages forward and back when the list spans pages", async () => {
    apiMock.get.mockImplementation((path: string, options?: { params?: Record<string, unknown> }) => {
      if (path === "/api/admin/vendors") {
        const page = Number(options?.params?.page ?? 1);
        return envelope({ data: page === 1 ? [vendor] : [vendor2], meta: { page, per_page: 20, total: 2, last_page: 2 } });
      }
      if (path === "/api/v2/admin/saved-filters") return ok([]);
      return envelope({ data: [], meta: {} });
    });
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    expect(screen.getByText("Page 1 of 2")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Next" }));
    expect(await screen.findByText("Second Loom")).toBeVisible();
    expect(screen.getByText("Page 2 of 2")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Previous" }));
    expect(await screen.findByText("North Loom")).toBeVisible();
  });

  it("changes the rows-per-page through the list pager", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Rows per page"), { target: { value: "50" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/vendors", expect.objectContaining({ params: expect.objectContaining({ per_page: 50, page: 1 }) })));
  });

  it("cancels the delete dialog without calling the endpoint", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("North Loom")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Delete North Loom" }));
    const dialog = await screen.findByRole("dialog", { name: "Delete vendor?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Delete vendor?" })).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();
  });
});
