import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import LaunchPage from "@/app/(dashboard)/launch/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));

const status = {
  ready: false,
  score: 38,
  checks: [
    { key: "catalog", state: "fail", hint: "Add at least one active product.", href: "/products", weight: 0, detail: "active products: 0" },
    { key: "shipping", state: "ok", hint: "Native shipping rates are configured.", href: "/settings", weight: 1, detail: "provider: native" },
  ],
} as const;
const providers = {
  payment: { provider: "stripe", mode: "sandbox", configured: false },
  shipping: { provider: "native", mode: "sandbox", configured: true },
  mail: { provider: "smtp", configured: false },
  search: { provider: "native", url_configured: false, configured: true },
  ai: { provider: "unavailable", budget_configured: false, configured: false },
};
const seedResult = {
  created: { theme: 3, categories: 3, products: 6, variants: 6, inventory: 6, prices: 6, pages: 3, menus: 1, menu_items: 4 },
  skipped: { theme: 0, categories: 0, products: 0, variants: 0, inventory: 0, prices: 0, pages: 0, menus: 0, menu_items: 0 },
};

const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/launch/status") return ok(status);
    if (path === "/api/admin/providers/status") return ok(providers);
    return ok({});
  });
  apiMock.post.mockResolvedValue(ok(seedResult));
});

afterEach(() => {
  cleanup();
});

describe("launch page gaps", () => {
  it("renders without the providers card when the providers fetch fails", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/launch/status") return ok(status);
      if (path === "/api/admin/providers/status") return Promise.reject(new Error("providers down"));
      return ok({});
    });
    render(<LaunchPage />);
    expect(await screen.findByText("Action needed")).toBeVisible();
    expect(screen.queryByText("Providers")).not.toBeInTheDocument();
    expect(screen.getByText("catalog")).toBeVisible();
  });

  it("shows the error state and retries when the status fetch fails", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/launch/status") return Promise.reject(Object.assign(new Error("status down"), { status: 500 }));
      return ok({});
    });
    render(<LaunchPage />);
    expect(await screen.findByText("Service unavailable")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/admin/launch/status") return ok(status);
      if (path === "/api/admin/providers/status") return ok(providers);
      return ok({});
    });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Action needed")).toBeVisible();
  });

  it("cancels the seed confirmation without seeding", async () => {
    render(<LaunchPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Seed demo data" }));
    const dialog = await screen.findByRole("dialog", { name: "Seed demo data" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Seed demo data" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("reports a failed seed", async () => {
    apiMock.post.mockRejectedValueOnce(Object.assign(new Error("seed down"), { status: 500 }));
    render(<LaunchPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Seed demo data" }));
    const dialog = await screen.findByRole("dialog", { name: "Seed demo data" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Seed demo data" }));
    expect(await screen.findByText("Service unavailable")).toBeVisible();
  });
});
