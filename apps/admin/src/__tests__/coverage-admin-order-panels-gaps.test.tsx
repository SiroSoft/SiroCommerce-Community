import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { OrderDownloadPanel, OrderReturnPanel } from "@/app/(dashboard)/orders/[id]/panels";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
const authState = vi.hoisted(() => ({ role: "admin" }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: authState.role }, isLoading: false, isAuthenticated: true }) }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

beforeEach(() => {
  vi.clearAllMocks();
  authState.role = "admin";
  apiMock.post.mockResolvedValue(body({ ok: true }));
});

afterEach(() => {
  cleanup();
});

function renderWithProviders(ui: React.ReactElement) {
  return render(<I18nProvider>{ui}</I18nProvider>);
}

describe("order panels confirm cancels", () => {
  it("cancels a return request without calling the service", async () => {
    renderWithProviders(<OrderReturnPanel orderId={"o-1" as never} />);
    fireEvent.change(screen.getByLabelText("Fulfillment ID"), { target: { value: "f-1" } });
    fireEvent.change(screen.getByLabelText("Lines JSON"), { target: { value: '[{"line_id":"l1","qty":1}]' } });
    fireEvent.click(screen.getByRole("button", { name: "Request return" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/admin/returns", expect.anything(), expect.anything());
  });

  it("cancels a download issue without calling the service", async () => {
    renderWithProviders(<OrderDownloadPanel orderId={"o-1" as never} />);
    fireEvent.change(screen.getByLabelText("Asset ID"), { target: { value: "a-9" } });
    fireEvent.click(screen.getByRole("button", { name: "Issue download" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/admin/orders/o-1/downloads", expect.anything(), expect.anything());
  });
});
