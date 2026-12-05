import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import ActionCenterPage from "@/app/(dashboard)/action-center/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/smart/action-center") return body({ urgent: [{ id: "a-1", title: "Failed payment", description: "Retry capture", action: "Retry capture", evidence: "1 order" }], important: [], growth: [] });
    return body({});
  });
  apiMock.post.mockResolvedValue(body({ ok: true }));
});

afterEach(() => {
  cleanup();
});

describe("action center gaps", () => {
  it("shows the error state and retries into the loaded list", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/smart/action-center") return Promise.reject(Object.assign(new Error("center down"), { status: 404 }));
      return body({});
    });
    renderWithProviders(<ActionCenterPage />);
    expect(await screen.findByText("Not found")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/smart/action-center") return body({ urgent: [{ id: "a-1", title: "Failed payment", description: "Retry capture", action: "Retry capture", evidence: "1 order" }], important: [], growth: [] });
      return body({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Failed payment")).toBeVisible();
  });

  it("cancels a rescue confirmation without calling the service", async () => {
    renderWithProviders(<ActionCenterPage />);
    expect(await screen.findByText("Failed payment")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Run rescue" }));
    const dialog = await screen.findByRole("dialog", { name: "Run rescue" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Run rescue" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/admin/smart/rescue/a-1");
  });
});
