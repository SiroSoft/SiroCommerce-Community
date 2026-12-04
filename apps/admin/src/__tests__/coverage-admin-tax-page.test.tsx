import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import TaxPage from "@/app/(dashboard)/tax/page";
import { useAuthStore } from "@/store/auth.store";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

const envelope = (body: unknown) => Promise.resolve({ data: body, status: 200, headers: new Headers() });
const rule = {
  id: "t-1",
  code: "vn-standard",
  destination_country: "VN",
  destination_region: "HCM",
  destination_postal_code: null,
  tax_class: "standard",
  rate_basis_points: 1000,
  priority: 1,
  state: "active",
  compound: 0,
  effective_at: "2026-01-01 00:00:00",
  expires_at: null,
};
const oddRule = {
  id: "t-2",
  code: "odd-rule",
  destination_country: null,
  destination_region: null,
  destination_postal_code: null,
  tax_class: "reduced",
  rate_basis_points: 1050,
  priority: 3,
  state: "disabled",
  compound: 1,
  effective_at: "garbage",
  expires_at: "2026-06-01T00:00:00Z",
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "finance" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation(() => envelope({ data: [rule, oddRule] }));
  apiMock.post.mockResolvedValue({ data: { data: { ...rule, id: "t-3" } }, status: 201, headers: new Headers() });
  apiMock.put.mockResolvedValue({ data: { data: { ...rule, compound: 1 } }, status: 200, headers: new Headers() });
  apiMock.delete.mockResolvedValue({ data: { data: null }, status: 200, headers: new Headers() });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

async function openPage() {
  renderWithProviders(<TaxPage />);
  await screen.findByText("vn-standard");
}

describe("tax page coverage gaps", () => {
  it("edits a rule through the dialog, prefilling odd values", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "Edit odd-rule" }));
    const dialog = await screen.findByRole("dialog");
    expect(within(dialog).getByLabelText("Code *")).toHaveValue("odd-rule");
    expect(within(dialog).getByLabelText("Tax class")).toHaveValue("reduced");
    expect(within(dialog).getByLabelText("Effective at")).toHaveValue("");
    expect(within(dialog).getByLabelText("Expires at")).toHaveValue("2026-06-01T00:00");
    expect(within(dialog).getByLabelText("State")).toHaveValue("disabled");
    // Change every remaining field, then save.
    fireEvent.change(within(dialog).getByLabelText("Tax class"), { target: { value: "luxury" } });
    fireEvent.change(within(dialog).getByLabelText("Region"), { target: { value: "HN" } });
    fireEvent.change(within(dialog).getByLabelText("Postal code"), { target: { value: "10000" } });
    fireEvent.change(within(dialog).getByLabelText("Priority"), { target: { value: "5" } });
    fireEvent.change(within(dialog).getByLabelText("State"), { target: { value: "active" } });
    fireEvent.change(within(dialog).getByLabelText("Effective at"), { target: { value: "2026-01-01T00:00" } });
    fireEvent.change(within(dialog).getByLabelText("Expires at"), { target: { value: "2026-12-31T23:59" } });
    fireEvent.click(within(dialog).getByLabelText(/Compound: sum every matching rule/));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save rule" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/admin/tax-rules/t-2",
      expect.objectContaining({
        code: "odd-rule",
        tax_class: "luxury",
        destination_region: "HN",
        destination_postal_code: "10000",
        priority: 5,
        state: "active",
        compound: false,
        effective_at: "2026-01-01T00:00:00.000Z",
        expires_at: "2026-12-31T23:59:00.000Z",
      }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
  });

  it("rejects an inverted date window", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "New tax rule" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Code *"), { target: { value: "x-1" } });
    fireEvent.change(within(dialog).getByLabelText("Effective at"), { target: { value: "2026-12-31T23:59" } });
    fireEvent.change(within(dialog).getByLabelText("Expires at"), { target: { value: "2026-01-01T00:00" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create rule" }));
    expect(await within(dialog).findByRole("alert")).toHaveTextContent("Effective date must be before the expires date.");
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("creates a rule with a date window and reports a failed save", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "New tax rule" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Code *"), { target: { value: "dated" } });
    fireEvent.change(within(dialog).getByLabelText("Effective at"), { target: { value: "2026-01-01T00:00" } });
    fireEvent.change(within(dialog).getByLabelText("Expires at"), { target: { value: "2026-12-31T23:59" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create rule" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/tax-rules",
      expect.objectContaining({ effective_at: "2026-01-01T00:00:00.000Z", expires_at: "2026-12-31T23:59:00.000Z" }),
      expect.anything(),
    ));

    cleanup();
    apiMock.post.mockRejectedValueOnce(new Error("save down"));
    renderWithProviders(<TaxPage />);
    await screen.findByText("vn-standard");
    fireEvent.click(screen.getByRole("button", { name: "New tax rule" }));
    const dialog2 = await screen.findByRole("dialog");
    fireEvent.change(within(dialog2).getByLabelText("Code *"), { target: { value: "boom" } });
    fireEvent.click(within(dialog2).getByRole("button", { name: "Create rule" }));
    expect(await within(dialog2).findByRole("alert")).toHaveTextContent("save down");
  });

  it("cancels the dialog without saving", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "New tax rule" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Code *"), { target: { value: "nope" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("filters by state, country and tax class", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Filter tax rules by state"), { target: { value: "disabled" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith(
      "/api/admin/tax-rules",
      expect.objectContaining({ params: expect.objectContaining({ state: "disabled" }) }),
    ));
    fireEvent.change(screen.getByLabelText("Filter tax rules by country"), { target: { value: "vn" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith(
      "/api/admin/tax-rules",
      expect.objectContaining({ params: expect.objectContaining({ country: "VN" }) }),
    ));
    fireEvent.change(screen.getByLabelText("Filter tax rules by tax class"), { target: { value: "reduced" } });
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith(
      "/api/admin/tax-rules",
      expect.objectContaining({ params: expect.objectContaining({ tax_class: "reduced" }) }),
    ));
  });

  it("shows the load error state and retries", async () => {
    apiMock.get.mockRejectedValueOnce(Object.assign(new Error("load down"), { status: 404 }));
    renderWithProviders(<TaxPage />);
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("vn-standard")).toBeVisible();
  });

  it("cancels the delete confirmation without deleting", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "Delete vn-standard" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).not.toBeInTheDocument());
    expect(apiMock.delete).not.toHaveBeenCalled();
  });
});
