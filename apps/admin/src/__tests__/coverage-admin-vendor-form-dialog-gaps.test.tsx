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

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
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

async function openEditDialog() {
  renderWithProviders(<VendorsPage />);
  expect(await screen.findByText("North Loom")).toBeVisible();
  fireEvent.click(screen.getByRole("button", { name: "Edit North Loom" }));
  return screen.findByRole("dialog");
}

describe("vendor form dialog gaps", () => {
  it("edits every field and saves the vendor", async () => {
    const dialog = await openEditDialog();
    const form = await dialog;
    expect(within(form).getByLabelText("Commission (bps)")).toHaveValue(500);
    fireEvent.change(within(form).getByLabelText("Commission (bps)"), { target: { value: "750" } });
    fireEvent.change(within(form).getByLabelText("Contact email"), { target: { value: "hello@north.test" } });
    fireEvent.change(within(form).getByLabelText("Status"), { target: { value: "suspended" } });
    fireEvent.change(within(form).getByLabelText("Description"), { target: { value: "Updated studio" } });
    fireEvent.click(within(form).getByRole("button", { name: "Save vendor" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/admin/vendors/v-1",
      expect.objectContaining({ commission_bps: 750, contact_email: "hello@north.test", status: "suspended", description: "Updated studio" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });

  it("cancels the edit without saving", async () => {
    const dialog = await openEditDialog();
    const form = await dialog;
    fireEvent.change(within(form).getByLabelText("Commission (bps)"), { target: { value: "750" } });
    fireEvent.click(within(form).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
  });
});
