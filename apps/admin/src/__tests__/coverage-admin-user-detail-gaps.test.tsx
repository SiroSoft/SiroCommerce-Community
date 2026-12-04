import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import UserDetailPage from "@/app/(dashboard)/users/[id]/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
const routeParams = vi.hoisted(() => ({ id: "1" }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
  useParams: () => ({ id: routeParams.id }),
  usePathname: () => "/users/1",
}));

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const user = { id: 1, name: "Ada Admin", email: "ada@example.test", role: "admin", status: "active", created_at: "2026-09-23T10:00:00Z" };

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  routeParams.id = "1";
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/users/1") return ok(user);
    return ok({});
  });
  apiMock.put.mockResolvedValue(ok(user));
  apiMock.delete.mockResolvedValue({ data: {}, status: 204, headers: new Headers() });
});

afterEach(() => {
  cleanup();
});

describe("user detail gaps", () => {
  it("shows the error state and retries into the loaded user", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/users/1") return Promise.reject(Object.assign(new Error("user down"), { status: 404 }));
      return ok({});
    });
    renderWithProviders(<UserDetailPage />);
    expect(await screen.findByText("user down")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/users/1") return ok(user);
      return ok({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("ada@example.test")).toBeVisible();
  });

  it("shows the empty state when the user does not exist", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/users/1") return ok(null);
      return ok({});
    });
    renderWithProviders(<UserDetailPage />);
    expect(await screen.findByText("No data available")).toBeVisible();
  });
});
