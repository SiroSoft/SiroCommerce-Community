import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import CampaignsPage from "@/app/(dashboard)/campaigns/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn(), replace: vi.fn() }), usePathname: () => "/campaigns" }));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem-1" }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const saved = { enabled: false, max_messages_per_day: 1000, quiet_hours_start: 21, quiet_hours_end: 8, allowed_channels: ["email"] };

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: false });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/campaign-automation") return body(saved);
    return body({});
  });
  apiMock.put.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/campaign-automation") return body({ ...saved, enabled: true });
    return body({});
  });
});

afterEach(() => {
  cleanup();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

async function renderPage() {
  renderWithProviders(<CampaignsPage />);
  expect(await screen.findByText("Enable campaign automation")).toBeVisible();
}

describe("campaigns page gaps", () => {
  it("enables automation, edits quiet hours and channels, and saves", async () => {
    await renderPage();
    fireEvent.click(screen.getByRole("switch"));
    fireEvent.change(screen.getByLabelText("Quiet hours end (0-23)"), { target: { value: "7" } });
    fireEvent.click(screen.getByRole("checkbox", { name: "SMS" }));
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/v2/admin/campaign-automation",
      expect.objectContaining({ enabled: true, max_messages_per_day: 1000, quiet_hours_start: 21, quiet_hours_end: 7, allowed_channels: ["email", "sms"] }),
      expect.objectContaining({ idempotencyKey: "idem-1" }),
    ));
    expect(await screen.findByText("Saved. Changes apply only to this commerce scope.")).toBeVisible();
  });

  it("reports a failed save and retries from the notice", async () => {
    await renderPage();
    apiMock.put.mockRejectedValueOnce(new Error("save down"));
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    expect(await screen.findByText("Settings could not be saved.")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledTimes(2));
    expect(await screen.findByText("Saved. Changes apply only to this commerce scope.")).toBeVisible();
  });

  it("validates the cap and quiet hours before saving", async () => {
    await renderPage();
    fireEvent.change(screen.getByLabelText("Daily message cap"), { target: { value: "abc" } });
    fireEvent.change(screen.getByLabelText("Quiet hours start (0-23)"), { target: { value: "24" } });
    fireEvent.click(screen.getByRole("button", { name: "Save settings" }));
    expect(await screen.findByText("Daily message cap must be a whole number between 0 and 100000.")).toBeVisible();
    expect(screen.getByText("Quiet hours start must be a whole number between 0 and 23.")).toBeVisible();
    expect(apiMock.put).not.toHaveBeenCalled();
  });
});
