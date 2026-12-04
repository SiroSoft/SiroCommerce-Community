import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import GdprRequestsPage from "@/app/(dashboard)/gdpr-requests/page";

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
  usePathname: () => "/gdpr-requests",
}));

const queueRow = {
  id: "r1",
  requester: "guest@example.com",
  type: "erasure",
  state: "received",
  created_at: "2026-12-01T10:00:00Z",
  sla_due_at: "2026-12-31T10:00:00Z",
  admin_actor: "",
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  gdprServiceMock.overview.mockResolvedValue({ stats: [{ label: "Overdue", value: 2 }] });
  gdprServiceMock.list.mockResolvedValue({ table: { columns: [{ key: "state", label: "State" }], rows: [queueRow] } });
  gdprServiceMock.direct.mockResolvedValue({ table: { columns: [{ key: "kind", label: "Kind" }], rows: [{ id: "d1", kind: "export" }] } });
  gdprServiceMock.settings.mockResolvedValue({ sla_days: 30, verify_expiry_days: 7, export_download_days: 14, request_retention_months: 12 });
  gdprServiceMock.updateSettings.mockResolvedValue({ sla_days: 45 });
});

afterEach(() => {
  cleanup();
});

describe("gdpr settings gaps", () => {
  it("saves the remaining settings fields", async () => {
    renderWithProviders(<GdprRequestsPage />);
    await screen.findByText("guest@example.com");
    fireEvent.click(screen.getByRole("tab", { name: "Settings" }));
    fireEvent.change(await screen.findByLabelText("Verification link expiry (days)"), { target: { value: "10" } });
    fireEvent.change(screen.getByLabelText("Export download availability (days)"), { target: { value: "21" } });
    fireEvent.change(screen.getByLabelText("Request retention (months)"), { target: { value: "24" } });
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(gdprServiceMock.updateSettings).toHaveBeenCalledWith(
      expect.objectContaining({ verify_expiry_days: 10, export_download_days: 21, request_retention_months: 24 }),
    ));
  });
});
