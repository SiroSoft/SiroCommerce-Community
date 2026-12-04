import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import SettingsPage from "@/app/(dashboard)/settings/page";
import ProfilePage from "@/app/(dashboard)/profile/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
const themeMock = vi.hoisted(() => ({ theme: "light", setTheme: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next-themes", () => ({ useTheme: () => ({ theme: themeMock.theme, setTheme: themeMock.setTheme }) }));
const authMock = vi.hoisted(() => ({ user: { id: 1, name: "Owner One", email: "owner@example.test", role: "owner", avatar: "", email_verified_at: null as string | null, created_at: "2026-01-02T03:04:05Z" } }));
const authUser = authMock.user;
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: authMock.user, isLoading: false, isAuthenticated: true }) }));
const toastMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const settingsPayload = {
  app_name: "Siro Admin",
  app_description: "Commerce control plane",
  language: "en",
  timezone: "UTC",
  currency: "USD",
  pagination_per_page: 15,
  maintenance_mode: false,
  email_notifications: true,
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  themeMock.theme = "light";
  authMock.user = { ...authMock.user, name: "Owner One", email: "owner@example.test", email_verified_at: null };
  useAuthStore.setState({ user: { role: "owner", name: "Owner One", email: "owner@example.test" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/settings") return body(settingsPayload);
    if (path === "/api/server/info") return body({ php_version: "8.3.1", server: "nginx", db_driver: "pgsql", current_time: "2026-02-03 10:00:00" });
    return body({});
  });
  apiMock.put.mockImplementation((path: string) => {
    if (path === "/api/settings") return body({ ...settingsPayload, app_name: "Shop Admin" });
    if (path === "/api/profile") return body({ ...authUser, name: "Owner Two" });
    if (path === "/api/profile/password") return body(null);
    return body({});
  });
  apiMock.post.mockResolvedValue(body(null));
  window.HTMLElement.prototype.scrollIntoView = () => {};
});

afterEach(() => {
  cleanup();
});

async function openSelect(comboboxName: string, optionName: string) {
  fireEvent.click(screen.getByRole("combobox", { name: comboboxName }));
  fireEvent.click(await screen.findByRole("option", { name: optionName }));
}

describe("settings page gaps", () => {
  it("changes the language through the select and saves it", async () => {
    renderWithProviders(<SettingsPage />);
    await screen.findByDisplayValue("Siro Admin");
    await openSelect("Language", "Tiếng Việt");
    const nameInput = screen.getByLabelText("App Name");
    fireEvent.submit(nameInput.closest("form") as HTMLFormElement);
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/settings",
      expect.objectContaining({ language: "vi" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });

  it("reports a failed settings save", async () => {
    apiMock.put.mockImplementation((path: string) => {
      if (path === "/api/settings") return Promise.reject(new Error("save down"));
      return body({});
    });
    renderWithProviders(<SettingsPage />);
    const nameInput = await screen.findByLabelText("App Name");
    fireEvent.change(nameInput, { target: { value: "Shop Admin" } });
    fireEvent.submit(nameInput.closest("form") as HTMLFormElement);
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to save settings." })));
  });

  it("turns maintenance mode on with confirmation and off without it", async () => {
    renderWithProviders(<SettingsPage />);
    await screen.findByDisplayValue("Siro Admin");
    const maintenanceSwitch = screen.getAllByRole("switch")[0]!;
    fireEvent.click(maintenanceSwitch);
    const confirmDialog = await screen.findByRole("alertdialog", { name: "Maintenance Mode" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() => expect(maintenanceSwitch).toHaveAttribute("data-state", "checked"));
    fireEvent.click(maintenanceSwitch);
    await waitFor(() => expect(maintenanceSwitch).toHaveAttribute("data-state", "unchecked"));
    expect(screen.queryByRole("alertdialog", { name: "Maintenance Mode" })).toBeNull();
    const nameInput = screen.getByLabelText("App Name");
    fireEvent.submit(nameInput.closest("form") as HTMLFormElement);
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/settings",
      expect.objectContaining({ maintenance_mode: false }),
      expect.anything(),
    ));
  });

  it("reports failed profile and password updates from the settings forms", async () => {
    apiMock.put.mockImplementation((path: string) => {
      if (path === "/api/profile") return Promise.reject(new Error("profile down"));
      if (path === "/api/profile/password") return Promise.reject(new Error("password down"));
      return body({});
    });
    renderWithProviders(<SettingsPage />);
    const profileName = await screen.findByLabelText("Name");
    fireEvent.change(profileName, { target: { value: "Owner Two" } });
    fireEvent.submit(profileName.closest("form") as HTMLFormElement);
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to update profile." })));
    fireEvent.change(screen.getByLabelText("Current password", { selector: "#s-current" }), { target: { value: "old-password" } });
    fireEvent.change(screen.getByLabelText("New password", { selector: "#s-new" }), { target: { value: "long-enough-1" } });
    fireEvent.change(screen.getByLabelText("Confirm", { selector: "#s-confirm" }), { target: { value: "long-enough-1" } });
    fireEvent.submit(screen.getByLabelText("Confirm", { selector: "#s-confirm" }).closest("form") as HTMLFormElement);
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to change password." })));
  });

  it("retries a failed settings load", async () => {
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/settings") return Promise.reject(Object.assign(new Error("settings down"), { status: 422 }));
      return body({});
    });
    renderWithProviders(<SettingsPage />);
    expect(await screen.findByRole("alert")).toBeVisible();
    apiMock.get.mockImplementation((path: string) => {
      if (path === "/api/settings") return body(settingsPayload);
      if (path === "/api/server/info") return body({ php_version: "8.3.1", server: "nginx", db_driver: "pgsql", current_time: "2026-02-03 10:00:00" });
      return body({});
    });
    fireEvent.click(screen.getByRole("button", { name: /Try again/ }));
    expect(await screen.findByDisplayValue("Siro Admin")).toBeVisible();
  });
});

describe("profile page gaps", () => {
  it("reports failed profile and password updates", async () => {
    apiMock.put.mockImplementation((path: string) => {
      if (path === "/api/profile") return Promise.reject(new Error("profile down"));
      if (path === "/api/profile/password") return Promise.reject(new Error("password down"));
      return body({});
    });
    renderWithProviders(<ProfilePage />);
    const nameInput = await screen.findByLabelText("Name");
    fireEvent.change(nameInput, { target: { value: "Owner Two" } });
    fireEvent.submit(nameInput.closest("form") as HTMLFormElement);
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to update profile." })));
    fireEvent.change(screen.getByLabelText("Current password", { selector: "#current_password" }), { target: { value: "old-password" } });
    fireEvent.change(screen.getByLabelText("New password", { selector: "#new_password" }), { target: { value: "long-enough-1" } });
    fireEvent.change(screen.getByLabelText("Confirm"), { target: { value: "long-enough-1" } });
    fireEvent.submit(screen.getByLabelText("Confirm").closest("form") as HTMLFormElement);
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ description: "Failed to change password." })));
  });

  it("reports a failed verification-email resend", async () => {
    apiMock.post.mockImplementation((path: string) => {
      if (path === "/api/auth/verify-email/resend") return Promise.reject(new Error("mail down"));
      return body(null);
    });
    renderWithProviders(<ProfilePage />);
    await screen.findByText("Owner One");
    fireEvent.click(screen.getByRole("button", { name: /Resend/i }));
    await waitFor(() => expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ variant: "destructive" })));
  });

  it("sets the avatar through the image uploader and saves it", async () => {
    renderWithProviders(<ProfilePage />);
    const nameInput = await screen.findByLabelText("Name");
    const urlInput = screen.getByLabelText(/Paste image URL/i);
    fireEvent.change(urlInput, { target: { value: "https://cdn.example.test/avatar.png" } });
    fireEvent.click(screen.getByRole("button", { name: /Set/i }));
    expect(await screen.findByAltText("Preview")).toBeVisible();
    fireEvent.submit(nameInput.closest("form") as HTMLFormElement);
    await waitFor(() => expect(apiMock.put).toHaveBeenCalledWith(
      "/api/profile",
      expect.objectContaining({ avatar: "https://cdn.example.test/avatar.png" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });
});
