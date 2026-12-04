import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { Header } from "@/layouts/header";

const pathnameMock = vi.hoisted(() => ({ value: "/orders" }));
const setThemeMock = vi.hoisted(() => vi.fn());
const tourStartMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({
  usePathname: () => pathnameMock.value,
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  useParams: () => ({}),
  useSearchParams: () => new URLSearchParams(""),
}));
vi.mock("next-themes", () => ({ useTheme: () => ({ theme: "light", setTheme: setThemeMock }) }));
vi.mock("@/components/guided-tour", () => ({
  useTour: () => ({ start: tourStartMock }),
  tourForPath: () => ({ id: "orders-tour", steps: [{ title: "Orders" }] }),
}));
vi.mock("@/components/admin-global-search", () => ({ AdminGlobalSearch: () => <div>search</div> }));
vi.mock("@/components/admin-notifications-bell", () => ({ AdminNotificationsBell: () => <div>bell</div> }));
vi.mock("@/layouts/user-nav", () => ({ UserNav: () => <div>user nav</div> }));
vi.mock("@/components/locale-switcher", () => ({ LocaleSwitcher: () => <div>locale</div> }));
vi.mock("@/components/admin-scope-switcher", () => ({ AdminScopeSwitcher: () => <div>scope</div> }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

beforeEach(() => {
  vi.clearAllMocks();
  pathnameMock.value = "/orders";
});

afterEach(() => {
  cleanup();
});

describe("header gaps", () => {
  it("falls back to the raw segment when a breadcrumb segment is malformed", () => {
    pathnameMock.value = "/orders/%E0%A4%A";
    render(<I18nProvider><Header onMenuToggle={() => undefined} /></I18nProvider>);
    expect(screen.getByText("%E0%A4%A")).toBeVisible();
  });

  it("starts the guided tour for the current page", () => {
    render(<I18nProvider><Header onMenuToggle={() => undefined} /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: "Take the guided tour" }));
    expect(tourStartMock).toHaveBeenCalledWith("orders-tour", [{ title: "Orders" }]);
  });

  it("toggles the theme to dark", () => {
    render(<I18nProvider><Header onMenuToggle={() => undefined} /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: /Switch to dark/i }));
    expect(setThemeMock).toHaveBeenCalledWith("dark");
  });
});
