import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import FlashSalesPage from "@/app/(dashboard)/flash-sales/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const sale = {
  id: "s-1",
  name: "Gio vang 20h",
  state: "draft",
  starts_at: "2026-06-01T12:00:00Z",
  ends_at: "2026-06-01T14:00:00Z",
  min_tier: "gold",
  items: [{ id: "i-1", variant_id: "v-1", sale_price_minor: 99000, cap_qty: 10, sold_qty: 2 }],
};
const memberPrice = { id: "mp-1", variant_id: "v-1", tier: "gold", price_minor: 88000, currency: "VND" };
const deal = { id: "d-1", name: "Summer tier", kind: "tier_window", min_tier: "silver", percent_off: 15, starts_at: null, ends_at: null, state: "active" };

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/flash-sales") return body([sale]);
    if (path === "/api/admin/member-prices") return body([memberPrice]);
    if (path === "/api/admin/member-deals") return body([deal]);
    return body([]);
  });
  apiMock.post.mockResolvedValue(body({ ok: true }));
  apiMock.put.mockResolvedValue(body({ ...sale, state: "active" }));
});

afterEach(() => {
  cleanup();
});

describe("flash sales gaps", () => {
  it("cancels a flash sale activation without calling the service", async () => {
    render(<I18nProvider><FlashSalesPage /></I18nProvider>);
    await screen.findByText("Gio vang 20h");
    fireEvent.click(screen.getByRole("button", { name: "Activate" }));
    const dialog = await screen.findByRole("dialog", { name: "Update flash sale" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Update flash sale" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalledWith("/api/admin/flash-sales/s-1", expect.anything(), expect.anything());
  });

  it("cancels a member deal toggle without calling the service", async () => {
    render(<I18nProvider><FlashSalesPage /></I18nProvider>);
    await screen.findByText("Summer tier");
    fireEvent.click(screen.getByRole("button", { name: "Disable" }));
    const dialog = await screen.findByRole("dialog", { name: "Update member deal" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Update member deal" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalledWith("/api/admin/member-deals/d-1", expect.anything(), expect.anything());
  });
});
