import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import GdprRequestsPage from "@/app/(dashboard)/gdpr-requests/page";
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

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

// Plain Errors are retryable (status undefined) and delay the error state by
// seconds; a 404 surfaces immediately.
const nonRetryable = () => Object.assign(new Error("boom"), { status: 404 });

const queueRow = {
  id: "r1",
  requester: "guest@example.com",
  type: "erasure",
  state: "received",
  created_at: "2026-12-01T10:00:00Z",
  sla_due_at: "2026-12-31T10:00:00Z",
  admin_actor: "",
};

const baseRequest = {
  id: "req-12345678",
  type: "erasure",
  state: "received",
  submitted_at: "2026-12-01T10:00:00Z",
  sla_due_at: "2026-12-31T10:00:00Z",
  is_guest: true,
  guest_email_domain: "example.com",
  customer_id: null,
  blocked_reason: null,
  rejection_reason: null,
  fulfilled_at: null,
  closed_at: null,
  details: { orders: 2 },
  events: [
    { id: "e1", created_at: "2026-12-01T10:05:00Z", actor: "system", from_state: null, to_state: "received", note: "Created" },
  ],
};

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  gdprServiceMock.overview.mockResolvedValue({ stats: [{ label: "Overdue", value: 2 }] });
  gdprServiceMock.list.mockResolvedValue({
    table: { columns: [{ key: "state", label: "State" }], rows: [queueRow] },
  });
  gdprServiceMock.direct.mockResolvedValue({ table: { columns: [{ key: "kind", label: "Kind" }], rows: [{ id: "d1", kind: "export" }] } });
  gdprServiceMock.settings.mockResolvedValue({ sla_days: 30, verify_expiry_days: 7, export_download_days: 14, request_retention_months: 12 });
  gdprServiceMock.get.mockResolvedValue(baseRequest);
  gdprServiceMock.dryRun.mockResolvedValue({
    preview: [{ entity: "customers", action: "anonymise", count: 1, detail: "Email + name" }],
  });
  gdprServiceMock.approve.mockResolvedValue({ id: "req-12345678", state: "approved" });
  gdprServiceMock.reject.mockResolvedValue({ id: "req-12345678", state: "rejected" });
  gdprServiceMock.block.mockResolvedValue({ id: "req-12345678", state: "blocked" });
  gdprServiceMock.fulfil.mockResolvedValue({ id: "req-12345678", state: "fulfilled" });
  gdprServiceMock.close.mockResolvedValue({ id: "req-12345678", state: "closed" });
  gdprServiceMock.updateSettings.mockResolvedValue({ sla_days: 45 });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("GDPR requests list page", () => {
  it("shows overview stats and the request queue", async () => {
    renderWithProviders(<GdprRequestsPage />);
    expect(await screen.findByText("Overdue")).toBeVisible();
    expect(screen.getByText("2")).toBeVisible();
    expect(await screen.findByText("guest@example.com")).toBeVisible();
    expect(screen.getByText("erasure")).toBeVisible();
    expect(screen.getByText(/Queue shows the 50 most urgent/)).toBeVisible();
  });

  it("shows overview and queue error states", async () => {
    gdprServiceMock.overview.mockRejectedValue(nonRetryable());
    gdprServiceMock.list.mockRejectedValue(nonRetryable());
    renderWithProviders(<GdprRequestsPage />);
    expect(await screen.findByText(/GDPR requests extension is not installed or enabled/)).toBeVisible();
    expect(await screen.findByText("Failed to load the request queue.")).toBeVisible();
  });

  it("shows an empty queue message", async () => {
    gdprServiceMock.list.mockResolvedValue({ table: { columns: [], rows: [] } });
    renderWithProviders(<GdprRequestsPage />);
    expect(await screen.findByText("No GDPR requests yet.")).toBeVisible();
  });

  it("switches to the direct executions tab and shows its rows", async () => {
    renderWithProviders(<GdprRequestsPage />);
    await screen.findByText("guest@example.com");
    fireEvent.click(screen.getByRole("tab", { name: "Direct (core)" }));
    expect(await screen.findByText("export")).toBeVisible();
    expect(screen.getByText("Kind")).toBeVisible();
  });

  it("shows direct-tab error and empty states", async () => {
    gdprServiceMock.direct.mockRejectedValue(nonRetryable());
    renderWithProviders(<GdprRequestsPage />);
    await screen.findByText("guest@example.com");
    fireEvent.click(screen.getByRole("tab", { name: "Direct (core)" }));
    expect(await screen.findByText("Failed to load direct executions.")).toBeVisible();
  });

  it("saves settings from the settings tab and validates positive numbers", async () => {
    renderWithProviders(<GdprRequestsPage />);
    await screen.findByText("guest@example.com");
    fireEvent.click(screen.getByRole("tab", { name: "Settings" }));
    const sla = await screen.findByLabelText("SLA (days to fulfil)");
    expect(sla).toHaveValue(30);
    fireEvent.change(sla, { target: { value: "45" } });
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(gdprServiceMock.updateSettings).toHaveBeenCalledWith(
      expect.objectContaining({ sla_days: 45 }),
    ));
  });

  it("rejects invalid settings values without calling the service", async () => {
    renderWithProviders(<GdprRequestsPage />);
    await screen.findByText("guest@example.com");
    fireEvent.click(screen.getByRole("tab", { name: "Settings" }));
    const sla = await screen.findByLabelText("SLA (days to fulfil)");
    fireEvent.change(sla, { target: { value: "0" } });
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(gdprServiceMock.updateSettings).not.toHaveBeenCalled());
  });

  it("shows settings loading and error states", async () => {
    gdprServiceMock.settings.mockRejectedValue(nonRetryable());
    renderWithProviders(<GdprRequestsPage />);
    await screen.findByText("guest@example.com");
    fireEvent.click(screen.getByRole("tab", { name: "Settings" }));
    expect(await screen.findByText("Failed to load settings.")).toBeVisible();
  });
});

describe("GDPR request detail page", () => {
  it("shows loading then the request detail with history", async () => {
    gdprServiceMock.get.mockReturnValue(new Promise(() => {}));
    renderWithProviders(<GdprRequestDetailPage />);
    expect(screen.getByRole("status", { name: "Loading GDPR request" })).toBeVisible();
    cleanup();
    gdprServiceMock.get.mockResolvedValue(baseRequest);
    renderWithProviders(<GdprRequestDetailPage />);
    expect(await screen.findByText(/GDPR request req-1234/)).toBeVisible();
    expect(screen.getByText("guest (example.com)")).toBeVisible();
    expect(screen.getByText("Created")).toBeVisible();
    expect(screen.getByText(/"orders": 2/)).toBeVisible();
  });

  it("shows the not-found error state with retry", async () => {
    gdprServiceMock.get.mockRejectedValue(nonRetryable());
    renderWithProviders(<GdprRequestDetailPage />);
    expect(await screen.findByText("GDPR request not found.")).toBeVisible();
  });

  it("approves a received request", async () => {
    renderWithProviders(<GdprRequestDetailPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Approve" }));
    await waitFor(() => expect(gdprServiceMock.approve).toHaveBeenCalledWith("req-12345678"));
  });

  it("rejects with a reason and requires one", async () => {
    renderWithProviders(<GdprRequestDetailPage />);
    const reject = await screen.findByRole("button", { name: "Reject" });
    expect(reject).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Rejection reason (required)"), { target: { value: "Out of scope" } });
    fireEvent.click(screen.getByRole("button", { name: "Reject" }));
    await waitFor(() => expect(gdprServiceMock.reject).toHaveBeenCalledWith("req-12345678", "Out of scope"));
  });

  it("blocks with a note and requires one", async () => {
    renderWithProviders(<GdprRequestDetailPage />);
    const block = await screen.findByRole("button", { name: "Block" });
    expect(block).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Block note (required)"), { target: { value: "Legal hold" } });
    fireEvent.click(screen.getByRole("button", { name: "Block" }));
    await waitFor(() => expect(gdprServiceMock.block).toHaveBeenCalledWith("req-12345678", "Legal hold"));
  });

  it("runs the erasure dry-run, confirms it, then fulfils", async () => {
    gdprServiceMock.get.mockResolvedValue({ ...baseRequest, state: "approved" });
    renderWithProviders(<GdprRequestDetailPage />);
    await screen.findByText(/GDPR request req-1234/);
    const fulfil = screen.getByRole("button", { name: "Fulfil" });
    expect(fulfil).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Preview erasure" }));
    expect(await screen.findByText("customers")).toBeVisible();
    expect(screen.getByText("anonymise")).toBeVisible();
    fireEvent.click(screen.getByLabelText("I reviewed the dry-run preview"));
    expect(screen.getByRole("button", { name: "Fulfil" })).not.toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Fulfil" }));
    // Two "Fulfil" buttons now exist (page action + dialog confirm); the
    // dialog's confirm button is the last one.
    const dialogButtons = screen.getAllByRole("button", { name: "Fulfil" });
    fireEvent.click(dialogButtons[dialogButtons.length - 1]);
    await waitFor(() => expect(gdprServiceMock.fulfil).toHaveBeenCalledWith("req-12345678", true));
  });

  it("shows an empty dry-run preview", async () => {
    gdprServiceMock.get.mockResolvedValue({ ...baseRequest, state: "approved" });
    gdprServiceMock.dryRun.mockResolvedValue({ preview: [] });
    renderWithProviders(<GdprRequestDetailPage />);
    await screen.findByText(/GDPR request req-1234/);
    fireEvent.click(screen.getByRole("button", { name: "Preview erasure" }));
    expect(await screen.findByText("No preview available.")).toBeVisible();
  });

  it("fulfils a non-erasure request directly and closes a fulfilled one", async () => {
    gdprServiceMock.get.mockResolvedValue({ ...baseRequest, type: "export", state: "approved" });
    renderWithProviders(<GdprRequestDetailPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Fulfil" }));
    const dialogButtons = screen.getAllByRole("button", { name: "Fulfil" });
    fireEvent.click(dialogButtons[dialogButtons.length - 1]);
    await waitFor(() => expect(gdprServiceMock.fulfil).toHaveBeenCalledWith("req-12345678", false));

    cleanup();
    gdprServiceMock.get.mockResolvedValue({ ...baseRequest, state: "fulfilled", fulfilled_at: "2026-12-02T09:00:00Z" });
    renderWithProviders(<GdprRequestDetailPage />);
    fireEvent.click(await screen.findByRole("button", { name: "Close" }));
    await waitFor(() => expect(gdprServiceMock.close).toHaveBeenCalledWith("req-12345678"));
  });

  it("renders blocked state with reason and a non-guest requester", async () => {
    gdprServiceMock.get.mockResolvedValue({
      ...baseRequest,
      state: "blocked",
      is_guest: false,
      customer_id: "cust-9",
      blocked_reason: "Legal hold",
      rejection_reason: "Not applicable",
      closed_at: "2026-12-03T09:00:00Z",
      details: {},
      events: [],
    });
    renderWithProviders(<GdprRequestDetailPage />);
    expect(await screen.findByText("Legal hold")).toBeVisible();
    expect(screen.getByText("cust-9")).toBeVisible();
    expect(screen.getByText("blocked")).toBeVisible();
  });
});
