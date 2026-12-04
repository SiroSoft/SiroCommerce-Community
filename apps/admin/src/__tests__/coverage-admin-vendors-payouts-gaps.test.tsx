import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import VendorsPage from "@/app/(dashboard)/vendors/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useParams: () => ({}),
  usePathname: () => "/vendors",
  useSearchParams: () => new URLSearchParams(""),
}));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const vendor = { id: "v-1", name: "Acme", slug: "acme", status: "active", commission_rate: 500, created_at: "2026-09-23T10:00:00Z" };

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/vendors") return Promise.resolve({ data: { data: [vendor], meta: { page: 1, per_page: 10, total: 1, last_page: 1 } }, status: 200, headers: new Headers() });
    if (path === "/api/v2/admin/saved-filters") return body([]);
    if (path === "/api/admin/vendor-payouts") return body({ data: [], meta: { page: 1, per_page: 10, total: 0, last_page: 1 } });
    return body({});
  });
  apiMock.post.mockResolvedValue(body({}));
  apiMock.put.mockResolvedValue(body(vendor));
  apiMock.delete.mockResolvedValue(body({}));
});

afterEach(() => {
  cleanup();
});

describe("vendors gaps", () => {
  it("opens the payouts dialog for a vendor", async () => {
    renderWithProviders(<VendorsPage />);
    expect(await screen.findByText("Acme")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Manage payouts Acme" }));
    await waitFor(() => expect(screen.getByRole("dialog", { name: /payout/i })).toBeVisible());
  });
});
