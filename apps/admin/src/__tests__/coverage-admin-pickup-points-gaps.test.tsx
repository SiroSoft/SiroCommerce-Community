import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import PickupPointsPage from "@/app/(dashboard)/pickup-points/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

const point = { code: "HN-01", name: "Hoan Kiem Store", state: "active", source_id: "default", sla_hours: 2, city: "Ha Noi" };
const disabledPoint = { ...point, code: "SG-01", name: "Saigon Store", state: "disabled", city: "Ho Chi Minh City" };
const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/pickup-points") return ok([point, disabledPoint]);
    return ok({});
  });
  apiMock.post.mockResolvedValue(ok({ ...point, code: "DN-01" }));
  apiMock.put.mockResolvedValue(ok({ ...point, state: "disabled" }));
});

afterEach(() => {
  cleanup();
});

async function renderPage() {
  render(<I18nProvider><PickupPointsPage /></I18nProvider>);
  expect(await screen.findByText("HN-01")).toBeVisible();
}

describe("pickup points page gaps", () => {
  it("creates a point and shows the notice", async () => {
    await renderPage();
    fireEvent.change(screen.getByLabelText("Point code"), { target: { value: "dn-01" } });
    fireEvent.change(screen.getByLabelText("Point name"), { target: { value: "Da Nang Store" } });
    fireEvent.change(screen.getByLabelText("City"), { target: { value: "Da Nang" } });
    fireEvent.click(screen.getByRole("button", { name: "Add point" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/pickup-points",
      expect.objectContaining({ code: "DN-01", name: "Da Nang Store", city: "Da Nang" }),
      expect.objectContaining({ idempotencyKey: "idem-1" }),
    ));
    expect(await screen.findByText("DN-01 is taking pickup orders.")).toBeVisible();
  });

  it("shows the error banner when creation fails", async () => {
    await renderPage();
    apiMock.post.mockRejectedValueOnce(Object.assign(new Error("create down"), { status: 500 }));
    fireEvent.change(screen.getByLabelText("Point code"), { target: { value: "DN-01" } });
    fireEvent.change(screen.getByLabelText("Point name"), { target: { value: "Da Nang Store" } });
    fireEvent.click(screen.getByRole("button", { name: "Add point" }));
    expect(await screen.findByText("Service unavailable")).toBeVisible();
  });

  it("enables a disabled point directly without confirmation", async () => {
    await renderPage();
    const enableButtons = screen.getAllByRole("button", { name: "Enable" });
    fireEvent.click(enableButtons[0]!);
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/admin/pickup-points/SG-01",
      { state: "active" },
      expect.objectContaining({ idempotencyKey: "idem-1" }),
    ));
    expect(await screen.findByText("SG-01 active.")).toBeVisible();
  });

  it("disables a point after confirmation and cancels the dialog too", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("button", { name: "Disable" }));
    const dialog = await screen.findByRole("dialog", { name: "Disable pickup point" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Disable pickup point" })).toBeNull());
    expect(apiMock.put).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Disable" }));
    const confirmDialog = await screen.findByRole("dialog", { name: "Disable pickup point" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/admin/pickup-points/HN-01",
      { state: "disabled" },
      expect.objectContaining({ idempotencyKey: "idem-1" }),
    ));
    expect(await screen.findByText("HN-01 disabled.")).toBeVisible();
  });

  it("shows the error banner when a toggle fails", async () => {
    await renderPage();
    apiMock.put.mockRejectedValueOnce(Object.assign(new Error("toggle down"), { status: 500 }));
    fireEvent.click(screen.getAllByRole("button", { name: "Enable" })[0]!);
    expect(await screen.findByText("Service unavailable")).toBeVisible();
  });
});
