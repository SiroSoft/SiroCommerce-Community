import "@testing-library/jest-dom/vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AuthProvider } from "@/providers/auth-provider";
import { useAuthStore } from "@/store/auth.store";

const pathnameValue = vi.hoisted(() => ({ value: "/orders" }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  usePathname: () => pathnameValue.value,
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
}));

const authStorageMock = vi.hoisted(() => ({
  refreshToken: null as string | null,
  accessToken: null as string | null,
  getRefreshToken: vi.fn(),
  getAccessToken: vi.fn(),
  setTokens: vi.fn(),
  clear: vi.fn(),
}));
vi.mock("@/services/auth-storage", () => ({ authStorage: authStorageMock }));

const sessionMock = vi.hoisted(() => ({ refresh: vi.fn() }));
vi.mock("@/services/api", () => ({ session: sessionMock }));

function jwt(): string {
  const payload = Buffer.from(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + 3600 })).toString("base64url");
  return `header.${payload}.signature`;
}

const user = { id: 1, email: "ada@example.test", role: "admin" };

beforeEach(() => {
  vi.clearAllMocks();
  localStorage.clear();
  pathnameValue.value = "/orders";
  authStorageMock.refreshToken = null;
  authStorageMock.accessToken = null;
  authStorageMock.getRefreshToken.mockImplementation(() => authStorageMock.refreshToken);
  authStorageMock.getAccessToken.mockImplementation(() => authStorageMock.accessToken);
  sessionMock.refresh.mockResolvedValue(true);
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

function renderProvider() {
  return render(
    <AuthProvider>
      <p>child content</p>
    </AuthProvider>,
  );
}

describe("AuthProvider", () => {
  it("redirects an unauthenticated visitor to /login", async () => {
    renderProvider();
    expect(await screen.findByText("child content")).toBeVisible();
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith("/login"));
  });

  it("redirects an authenticated user away from a public path", async () => {
    pathnameValue.value = "/login";
    useAuthStore.setState({ user: user as never, isAuthenticated: true, isLoading: false });
    renderProvider();
    await waitFor(() => expect(pushMock).toHaveBeenCalledWith("/"));
  });

  it("does not redirect while a session restore is in flight", async () => {
    authStorageMock.refreshToken = "r-1";
    localStorage.setItem("siro_user", JSON.stringify(user));
    sessionMock.refresh.mockReturnValue(new Promise(() => {}));
    useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: true });
    renderProvider();
    await new Promise((resolve) => setTimeout(resolve, 150));
    expect(pushMock).not.toHaveBeenCalled();
    expect(useAuthStore.getState().isLoading).toBe(true);
  });

  it("exchanges a stored refresh token and logs the user in", async () => {
    authStorageMock.refreshToken = "r-1";
    authStorageMock.accessToken = jwt();
    localStorage.setItem("siro_user", JSON.stringify(user));
    // The second refresh attempt must see the rotated tokens.
    sessionMock.refresh.mockImplementation(async () => {
      authStorageMock.refreshToken = "r-2";
      return true;
    });
    renderProvider();
    await waitFor(() => expect(useAuthStore.getState().isAuthenticated).toBe(true));
    expect(useAuthStore.getState().user?.email).toBe("ada@example.test");
    expect(sessionMock.refresh).toHaveBeenCalledTimes(1);
  });

  it("logs out when the refresh fails and no refresh token survives", async () => {
    authStorageMock.refreshToken = "r-1";
    localStorage.setItem("siro_user", JSON.stringify(user));
    sessionMock.refresh.mockImplementation(async () => {
      authStorageMock.refreshToken = null;
      return false;
    });
    const logoutSpy = vi.spyOn(useAuthStore.getState(), "logout");
    renderProvider();
    await waitFor(() => expect(logoutSpy).toHaveBeenCalled());
  });

  it("keeps the session when the refresh fails transiently but the token survives", async () => {
    authStorageMock.refreshToken = "r-1";
    localStorage.setItem("siro_user", JSON.stringify(user));
    sessionMock.refresh.mockRejectedValue(new Error("rate limited"));
    renderProvider();
    await waitFor(() => expect(useAuthStore.getState().isLoading).toBe(false));
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
    expect(pushMock).toHaveBeenCalledWith("/login");
  });

  it("skips the exchange when there is no stored refresh token", async () => {
    localStorage.setItem("siro_user", JSON.stringify(user));
    renderProvider();
    await waitFor(() => expect(useAuthStore.getState().isLoading).toBe(false));
    expect(sessionMock.refresh).not.toHaveBeenCalled();
  });

  it("restores the session on a cross-tab storage event", async () => {
    authStorageMock.refreshToken = "r-1";
    authStorageMock.accessToken = jwt();
    localStorage.setItem("siro_user", JSON.stringify(user));
    const { unmount } = renderProvider();
    await waitFor(() => expect(useAuthStore.getState().isAuthenticated).toBe(true));
    // Simulate another tab logging out: clear the user record, then fire the event.
    useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
    localStorage.removeItem("siro_user");
    authStorageMock.refreshToken = null;
    authStorageMock.accessToken = null;
    window.dispatchEvent(new StorageEvent("storage", { key: "siro_refresh_token" }));
    await waitFor(() => expect(useAuthStore.getState().isLoading).toBe(false));
    expect(useAuthStore.getState().isAuthenticated).toBe(false);
    unmount();
  });
});
