import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import SearchSeoPage from "@/app/(dashboard)/search-seo/page";
import ConfigurationPage from "@/app/(dashboard)/configuration/page";
import AdminWorkbenchPage from "@/app/(dashboard)/admin-workbench/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "owner", name: "Owner", email: "owner@example.test" }, isLoading: false, isAuthenticated: true }) }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const nested = (data: unknown) => Promise.resolve({ data: { data: { data } }, status: 200, headers: new Headers() });

const groups = [{
  key: "sales",
  name: "Sales",
  sections: [{
    key: "general",
    name: "General",
    fields: [
      { key: "app_name", type: "text", label: "App name", default: "Siro", required: true },
      { key: "enabled", type: "boolean", label: "Enabled", default: true },
    ],
  }],
}];

const workbench = {
  capabilities: ["*", "orders", "products"],
  roles: ["owner", "admin", "viewer"],
  permission_sets: { owner: ["*"], admin: ["orders"], viewer: [] },
  saved_views: [{ id: "v-1", name: "Needs review", resource: "orders", filters: {}, columns: [] }],
  approval_workflows: [{ id: "w-1", name: "Refund review", resource: "orders", action: "refund", steps: ["owner"] }],
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "owner" } as never, isAuthenticated: true });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("admin pages gaps", () => {
  it("toggles a boolean configuration field and saves it", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/configuration") return body({ groups, values: { "sales.general.app_name": "Siro" } });
      if (path === "/api/admin/configuration/sales/general") return body({ version: 3 });
      return body({});
    });
    apiMock.put.mockResolvedValue(body({ values: { app_name: "Siro" }, version: 4 }));
    renderWithProviders(<ConfigurationPage />);
    expect(await screen.findByText("Sales")).toBeVisible();
    const box = screen.getByLabelText("Enabled") as HTMLInputElement;
    expect(box.checked).toBe(true);
    // fireEvent.change does not trigger React's onChange on this controlled
    // checkbox in jsdom; a real click toggles it and runs the onChange arrow.
    fireEvent.click(box);
    expect(box.checked).toBe(false);
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/admin/configuration/sales/general",
      { values: expect.objectContaining({ enabled: false }), expected_version: 3 },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });

  it("creates a 302 URL rewrite", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/search-seo/url-rewrites") return nested([{ id: "r-1", request_path: "/old-path", target_path: "/new-path", redirect_type: 301 }]);
      return body({});
    });
    apiMock.post.mockResolvedValue(body({ id: "created" }));
    renderWithProviders(<SearchSeoPage />);
    expect(await screen.findByText(/\/old-path/)).toBeVisible();
    fireEvent.change(screen.getByPlaceholderText("/old"), { target: { value: "/legacy" } });
    fireEvent.change(screen.getByPlaceholderText("/new or https://"), { target: { value: "/modern" } });
    fireEvent.change(screen.getByRole("combobox"), { target: { value: "302" } });
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/search-seo/url-rewrites",
      { request_path: "/legacy", target_path: "/modern", redirect_type: 302 },
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });

  it("cancels a saved-view delete without calling the API", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/v2/admin/workbench") return body(workbench);
      return body({});
    });
    apiMock.post.mockResolvedValue(body({ id: "created" }));
    apiMock.delete.mockResolvedValue({ data: { data: null }, status: 200, headers: new Headers() });
    renderWithProviders(<AdminWorkbenchPage />);
    expect(await screen.findByText("Admin workbench")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    const dialog = await screen.findByRole("dialog", { name: "Delete saved view" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Delete saved view" })).toBeNull());
    expect(apiMock.delete).not.toHaveBeenCalled();
  });
});
