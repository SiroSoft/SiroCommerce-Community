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
});

afterEach(() => {
  cleanup();
});

async function openEditDialog() {
  renderWithProviders(<UsersPage />);
  expect(await screen.findByText("Ada Admin")).toBeVisible();
  fireEvent.click(screen.getByRole("button", { name: "Edit Ada Admin" }));
  return screen.findByRole("dialog", { name: "Edit User" });
}

describe("user form dialog gaps", () => {
  it("closes a pristine form through its Cancel button", async () => {
    const dialog = await openEditDialog();
    expect(within(await dialog).getByLabelText("Name *")).toHaveValue("Ada Admin");
    fireEvent.click(within(await dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit User" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
  });

  it("guards a dirty form against closing and discards on confirmation", async () => {
    const dialog = await openEditDialog();
    const form = await dialog;
    fireEvent.change(within(form).getByLabelText("Name *"), { target: { value: "Ada Lovelace" } });
    fireEvent.keyDown(form, { key: "Escape" });
    const confirmDialog = await screen.findByRole("dialog", { name: "Discard unsaved changes?" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Discard unsaved changes?" })).toBeNull());
    expect(screen.getByRole("dialog", { name: "Edit User" })).toBeInTheDocument();
    fireEvent.pointerDown(document.body);
    expect(screen.getByRole("dialog", { name: "Edit User" })).toBeInTheDocument();
    fireEvent.keyDown(form, { key: "Escape" });
    const confirmAgain = await screen.findByRole("dialog", { name: "Discard unsaved changes?" });
    fireEvent.click(within(confirmAgain).getByRole("button", { name: "Discard" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Edit User" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
  });
});
