import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import GdprRequestDetailPage from "@/app/(dashboard)/gdpr-requests/[id]/page";

const gdprServiceMock = vi.hoisted(() => ({
  overview: vi.fn(),
  list: vi.fn(),
  get: vi.fn(),
  direct: vi.fn(),
  settings: vi.fn(),
  updateSettings: vi.fn(),
  dryRun: vi.fn(),
  approve: vi.fn(),
  reject: vi.fn(),
  block: vi.fn(),
  fulfil: vi.fn(),
  close: vi.fn(),
}));
vi.mock("@/services/gdpr-requests.service", () => ({ gdprRequestsService: gdprServiceMock }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));
vi.mock("next/navigation", () => ({
  useParams: () => ({ id: "req-12345678" }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/gdpr-requests/req-12345678",
}));

const baseRequest = {
  id: "req-12345678",
  type: "export",
  state: "approved",
  submitted_at: "2026-12-01T10:00:00Z",
  sla_due_at: "2026-12-31T10:00:00Z",
  requester: "guest@example.com",
  events: [],
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  gdprServiceMock.get.mockResolvedValue(baseRequest);
  gdprServiceMock.fulfil.mockResolvedValue({});
});

afterEach(() => {
  cleanup();
});

describe("gdpr request detail gaps", () => {
  it("cancels the fulfil confirmation without fulfilling", async () => {
    renderWithProviders(<GdprRequestDetailPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Fulfil" }));
    const dialog = await screen.findByRole("dialog", { name: "Fulfil this GDPR request?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Fulfil this GDPR request?" })).toBeNull());
    expect(gdprServiceMock.fulfil).not.toHaveBeenCalled();
  });
});
