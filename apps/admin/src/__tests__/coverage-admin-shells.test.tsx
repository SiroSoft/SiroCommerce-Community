import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

// next-themes reads window.matchMedia on mount; jsdom does not provide it.
if (!window.matchMedia) {
  Object.defineProperty(window, "matchMedia", {
    value: vi.fn(() => ({
      matches: false,
      media: "",
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      addListener: vi.fn(),
      removeListener: vi.fn(),
      dispatchEvent: vi.fn(),
    })),
  });
}
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import { exportStatusFixtures } from "@/modules/reporting/fixtures";

const pathnameValue = vi.hoisted(() => ({ value: "/orders" }));
const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  usePathname: () => pathnameValue.value,
  useRouter: () => ({ push: pushMock, replace: vi.fn() }),
  redirect: (url: string) => {
    throw new Error(`NEXT_REDIRECT:${url}`);
  },
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));
vi.mock("next/font/google", () => ({
  Inter: () => ({ className: "inter-mock" }),
}));
const cookieValue = vi.hoisted(() => ({ value: "vi" as string | undefined }));
vi.mock("next/headers", () => ({
  cookies: async () => ({ get: () => (cookieValue.value === undefined ? undefined : { value: cookieValue.value }) }),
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
const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: sessionMock,
  setApiScope: vi.fn(),
  clearApiScope: vi.fn(),
  scopeCoordinator: { value: null },
}));
const authHookState = vi.hoisted(() => ({ user: { role: "admin" } as { role?: string } | null, logout: vi.fn() }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: authHookState.user, logout: authHookState.logout, isLoading: false, isAuthenticated: true }) }));
vi.mock("@/services/extensions.service", () => ({ extensionsService: { views: vi.fn().mockResolvedValue([]) } }));
vi.mock("@/services/parity.service", () => ({ parityService: { notificationEvents: vi.fn().mockResolvedValue([]) } }));
vi.mock("@/services/merchant.service", () => ({
  merchantService: { actionCenter: vi.fn().mockResolvedValue([]) },
  idempotencyKey: () => "test-key",
}));
vi.mock("@/services/admin-console.service", () => ({ adminConsoleService: { search: vi.fn().mockResolvedValue({ data: [] }) } }));

import ErrorPage from "@/app/error";
import NotFoundPage from "@/app/not-found";
import RootLayout from "@/app/layout";
import AuthLayout from "@/app/(auth)/layout";
import DashboardRouteLayout from "@/app/(dashboard)/layout";
import StorefrontIndex from "@/app/(dashboard)/storefront/page";
import { Providers } from "@/providers/providers";
import ActionCenterLoading from "@/app/(dashboard)/action-center/loading";
import CampaignsLoading from "@/app/(dashboard)/campaigns/loading";
import CategoriesLoading from "@/app/(dashboard)/categories/loading";
import FlashSalesLoading from "@/app/(dashboard)/flash-sales/loading";
import FulfillmentLoading from "@/app/(dashboard)/fulfillment/loading";
import InventoryLoading from "@/app/(dashboard)/inventory/loading";
import DashboardLoading from "@/app/(dashboard)/loading";
import MediaLoading from "@/app/(dashboard)/media/loading";
import OrdersLoading from "@/app/(dashboard)/orders/loading";
import ParityLoading from "@/app/(dashboard)/parity/loading";
import PostsLoading from "@/app/(dashboard)/posts/loading";
import ProductDetailLoading from "@/app/(dashboard)/products/[id]/loading";
import ProductsLoading from "@/app/(dashboard)/products/loading";
import ProfileLoading from "@/app/(dashboard)/profile/loading";
import ReportingLoading from "@/app/(dashboard)/reporting/loading";
import SettingsLoading from "@/app/(dashboard)/settings/loading";
import TagsLoading from "@/app/(dashboard)/tags/loading";
import UserDetailLoading from "@/app/(dashboard)/users/[id]/loading";
import UsersLoading from "@/app/(dashboard)/users/loading";
import ForgotPasswordLoading from "@/app/(auth)/forgot-password/loading";
import LoginLoading from "@/app/(auth)/login/loading";
import RegisterLoading from "@/app/(auth)/register/loading";
import ResetPasswordLoading from "@/app/(auth)/reset-password/loading";
import VerifyEmailLoading from "@/app/(auth)/verify-email/loading";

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
  document.title = "";
});

const loadingScreens: Array<[string, React.ComponentType]> = [
  ["action-center", ActionCenterLoading],
  ["campaigns", CampaignsLoading],
  ["categories", CategoriesLoading],
  ["flash-sales", FlashSalesLoading],
  ["fulfillment", FulfillmentLoading],
  ["inventory", InventoryLoading],
  ["dashboard", DashboardLoading],
  ["media", MediaLoading],
  ["orders", OrdersLoading],
  ["parity", ParityLoading],
  ["posts", PostsLoading],
  ["product detail", ProductDetailLoading],
  ["products", ProductsLoading],
  ["profile", ProfileLoading],
  ["reporting", ReportingLoading],
  ["settings", SettingsLoading],
  ["tags", TagsLoading],
  ["user detail", UserDetailLoading],
  ["users", UsersLoading],
  ["forgot-password", ForgotPasswordLoading],
  ["login", LoginLoading],
  ["register", RegisterLoading],
  ["reset-password", ResetPasswordLoading],
  ["verify-email", VerifyEmailLoading],
];

describe("route loading shells", () => {
  it.each(loadingScreens)("renders the %s loading shell", (_name, Component) => {
    const { container } = render(<Component />);
    expect(container.firstElementChild).not.toBeNull();
    expect(container.innerHTML.length).toBeGreaterThan(0);
  });

  it("renders the flash-sales loading copy", () => {
    render(<FlashSalesLoading />);
    expect(screen.getByRole("status")).toHaveTextContent("Loading flash sales...");
  });

  it("renders the settings and profile loading grids", () => {
    const { container: settings } = render(<SettingsLoading />);
    expect(settings.querySelectorAll("div").length).toBeGreaterThan(10);
    cleanup();
    const { container: profile } = render(<ProfileLoading />);
    expect(profile.querySelectorAll("div").length).toBeGreaterThan(10);
  });
});

describe("error and not-found shells", () => {
  it("shows the error copy and calls reset on retry", () => {
    const reset = vi.fn();
    render(<ErrorPage error={new Error("boom")} reset={reset} />);
    expect(screen.getByRole("heading", { name: "Something went wrong!" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(reset).toHaveBeenCalledTimes(1);
  });

  it("shows the 404 page with a home link", () => {
    render(<NotFoundPage />);
    expect(screen.getByRole("heading", { name: "404" })).toBeInTheDocument();
    expect(screen.getByText("Page not found")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Go home" })).toHaveAttribute("href", "/");
  });
});

describe("auth layout", () => {
  it.each([
    ["/login", "auth.signIn"],
    ["/register", "auth.signUp"],
    ["/forgot-password", "auth.forgotPassword"],
    ["/reset-password", "auth.resetTitle"],
    ["/verify-email", "auth.verifyTitle"],
    ["/unknown-path", "auth.signIn"],
  ])("sets the document title for %s", async (path, _key) => {
    pathnameValue.value = path;
    render(
      <I18nProvider>
        <AuthLayout>
          <p>auth child</p>
        </AuthLayout>
      </I18nProvider>,
    );
    expect(screen.getByText("auth child")).toBeInTheDocument();
    await waitFor(() => expect(document.title).toContain("Siro Admin"));
  });
});

describe("dashboard route layout", () => {
  it("renders children inside the dashboard layout", async () => {
    render(
      <Providers>
        <DashboardRouteLayout>
          <p>dashboard child</p>
        </DashboardRouteLayout>
      </Providers>,
    );
    expect(await screen.findByText("dashboard child")).toBeInTheDocument();
  });

  it("reads the collapsed sidebar state from localStorage and toggles it", async () => {
    localStorage.setItem("siro_sidebar_collapsed", "1");
    render(
      <Providers>
        <DashboardRouteLayout>
          <p>dashboard child 2</p>
        </DashboardRouteLayout>
      </Providers>,
    );
    expect(await screen.findByText("dashboard child 2")).toBeInTheDocument();
    const toggle = screen.getByRole("button", { name: /expand sidebar/i });
    fireEvent.click(toggle);
    expect(localStorage.getItem("siro_sidebar_collapsed")).toBe("0");
    // Open the mobile sidebar via the header menu button, then close it.
    fireEvent.click(screen.getByRole("button", { name: "Open navigation" }));
    expect(await screen.findByRole("button", { name: "Close navigation" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Close navigation" }));
    await waitFor(() => expect(screen.queryByRole("button", { name: "Close navigation" })).not.toBeInTheDocument());
  });
});

describe("storefront index redirect", () => {
  it("redirects to the theme builder", () => {
    expect(() => StorefrontIndex()).toThrow("/storefront/theme");
  });
});

describe("root layout", () => {
  it("resolves a supported locale from the cookie", async () => {
    cookieValue.value = "vi";
    const element = await RootLayout({ children: <p>root child</p> });
    expect(element.props.lang).toBe("vi");
    render(element);
    expect(screen.getByText("root child")).toBeInTheDocument();
    expect(screen.getByText("Skip to content")).toBeInTheDocument();
  });

  it("falls back to en for an unsupported or missing locale", async () => {
    cookieValue.value = "xx";
    expect((await RootLayout({ children: null })).props.lang).toBe("en");
    cookieValue.value = undefined;
    expect((await RootLayout({ children: null })).props.lang).toBe("en");
  });
});

describe("providers composition", () => {
  it("renders children through theme, query, i18n and auth providers", async () => {
    render(
      <Providers>
        <p>provided child</p>
      </Providers>,
    );
    expect(await screen.findByText("provided child")).toBeVisible();
  });
});

describe("reporting fixtures", () => {
  it("exposes the export-status fixture rows", () => {
    expect(exportStatusFixtures).toHaveLength(2);
    expect(exportStatusFixtures.map((row) => row.status)).toEqual(["completed", "queued"]);
  });
});
