import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import UsersPage from "@/app/(dashboard)/users/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
const toastMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const ada = { id: 1, name: "Ada Admin", email: "ada@example.test", role: "admin", status: "active", created_at: "2026-09-23T10:00:00Z" };
const bob = { id: 2, name: "Bob Builder", email: "bob@example.test", role: "support", status: "inactive", created_at: "2026-09-24T10:00:00Z" };
const meta = { page: 1, per_page: 10, total: 2, last_page: 2 };

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/users") return Promise.resolve({ data: { data: [ada, bob], meta }, status: 200, headers: new Headers() });
    return body({});
  });
  apiMock.post.mockResolvedValue(body(ada));
  apiMock.put.mockResolvedValue(body(ada));
  apiMock.delete.mockResolvedValue({ data: { data: null }, status: 200, headers: new Headers() });
  Object.assign(URL, { createObjectURL: vi.fn(() => "blob:test"), revokeObjectURL: vi.fn() });
});

afterEach(() => {
  cleanup();
});

describe("users directory gaps", () => {
  it("selects all, deselects one row, and clears the bulk bar", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    fireEvent.click(screen.getByRole("checkbox", { name: "Select all" }));
    expect(await screen.findByText("2 selected")).toBeVisible();
    const rowBoxes = screen.getAllByRole("checkbox", { name: "Select row" });
    fireEvent.click(rowBoxes[1]);
    expect(await screen.findByText("1 selected")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Clear" }));
    await waitFor(() => expect(screen.queryByText(/selected/)).not.toBeInTheDocument());
    // Select-all off clears as well.
    fireEvent.click(screen.getByRole("checkbox", { name: "Select all" }));
    expect(await screen.findByText("2 selected")).toBeVisible();
    fireEvent.click(screen.getByRole("checkbox", { name: "Select all" }));
    await waitFor(() => expect(screen.queryByText(/selected/)).not.toBeInTheDocument());
  });

  it("edits a user through the table and closes the dialog on save", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    fireEvent.click(screen.getByRole("button", { name: "Edit Ada Admin" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByDisplayValue("Ada Admin")).toBeVisible();
    fireEvent.click(within(dialog).getByRole("button", { name: /^Save$/i }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/users/1",
      expect.objectContaining({ name: "Ada Admin" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  });

  it("closes the edit dialog without saving", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    fireEvent.click(screen.getByRole("button", { name: "Edit Ada Admin" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiMock.put).not.toHaveBeenCalled();
  });

  it("deletes a user from the table after confirmation", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Bob Builder");
    fireEvent.click(screen.getByRole("button", { name: "Delete Bob Builder" }));
    const dialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(apiMock.delete).toHaveBeenCalledWith(
      "/api/users/2",
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });

  it("shows the table error state, refocuses, and retries", async () => {
    apiMock.get.mockRejectedValueOnce(Object.assign(new Error("users down"), { status: 404 }));
    renderWithProviders(<UsersPage />);
    expect(await screen.findByText("users down")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Ada Admin")).toBeVisible();
    await waitFor(() => expect(document.activeElement).toHaveAttribute("aria-label", "Users"));
  });

  it("filters by role and status and applies the quick filters", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    fireEvent.change(screen.getByLabelText("Filter users by role"), { target: { value: "support" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.objectContaining({ role: "support" }) })));
    fireEvent.change(screen.getByLabelText("Filter users by status"), { target: { value: "inactive" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.objectContaining({ status: "inactive" }) })));
    fireEvent.click(screen.getByRole("button", { name: "Admins" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.objectContaining({ role: "admin" }) })));
    fireEvent.click(screen.getByRole("button", { name: "Active" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.objectContaining({ status: "active" }) })));
    fireEvent.click(screen.getByRole("button", { name: "Reset" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.not.objectContaining({ role: expect.anything(), status: expect.anything() }) })));
  });

  it("pages and sorts through the table controls", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    // Sorting by name: the data table renders sortable headers as buttons.
    fireEvent.click(screen.getByRole("button", { name: "Name" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.objectContaining({ sort: "name" }) })));
    // The sort changes the query key, so the new query briefly has no meta.
    fireEvent.click(await screen.findByRole("button", { name: "Page 2" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/users", expect.objectContaining({ params: expect.objectContaining({ page: 2 }) })));
  });

  it("reports a failed bulk delete", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    apiMock.delete.mockRejectedValueOnce(new Error("delete down"));
    fireEvent.click(screen.getAllByRole("checkbox", { name: "Select row" })[0]);
    fireEvent.click(await screen.findByRole("button", { name: /^Delete$/ }));
    const dialog = await screen.findByRole("alertdialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({
      title: "Error",
      description: "Failed to delete some users.",
      variant: "destructive",
    })));
  });

  it("reports a failed export", async () => {
    renderWithProviders(<UsersPage />);
    await screen.findByText("Ada Admin");
    apiMock.get.mockRejectedValueOnce(new Error("export down"));
    fireEvent.click(screen.getByRole("button", { name: /Export/ }));
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({
      title: "Export failed",
      variant: "destructive",
    })));
  });

  it("opens the create dialog from the table empty state", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/users") return Promise.resolve({ data: { data: [], meta: { page: 1, per_page: 10, total: 0, last_page: 1 } }, status: 200, headers: new Headers() });
      return body({});
    });
    renderWithProviders(<UsersPage />);
    expect(await screen.findByText("No data available")).toBeVisible();
    const buttons = screen.getAllByRole("button", { name: "Create User" });
    expect(buttons).toHaveLength(2);
    fireEvent.click(buttons[1]);
    expect(await screen.findByRole("dialog", { name: "Create User" })).toBeVisible();
  });
});
