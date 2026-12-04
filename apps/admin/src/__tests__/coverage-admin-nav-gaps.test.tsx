import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { MobileSidebar } from "@/layouts/mobile-sidebar";
import { Sidebar } from "@/layouts/sidebar";
import { UserNav } from "@/layouts/user-nav";

const logoutMock = vi.hoisted(() => vi.fn());
const userMock = vi.hoisted(() => ({ value: { name: "Ada Admin", email: "ada@example.test", role: "admin" } as never }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: userMock.value, logout: logoutMock }) }));
vi.mock("@/components/admin-nav", () => ({ AdminNav: () => <div>nav links</div> }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

beforeEach(() => {
  vi.clearAllMocks();
});

afterEach(() => {
  cleanup();
});

describe("nav gaps", () => {
  it("closes the mobile sidebar on Escape", () => {
    const onClose = vi.fn();
    render(<I18nProvider><MobileSidebar open onClose={onClose} /></I18nProvider>);
    fireEvent.keyDown(document, { key: "Escape" });
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it("logs out from the mobile sidebar", () => {
    const onClose = vi.fn();
    render(<I18nProvider><MobileSidebar open onClose={onClose} /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: "Logout" }));
    expect(logoutMock).toHaveBeenCalledTimes(1);
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it("logs out from the desktop sidebar", () => {
    render(<I18nProvider><Sidebar collapsed={false} onToggle={() => undefined} /></I18nProvider>);
    fireEvent.click(screen.getByRole("button", { name: "Logout" }));
    expect(logoutMock).toHaveBeenCalledTimes(1);
  });

  it("logs out from the user menu", async () => {
    render(<I18nProvider><UserNav /></I18nProvider>);
    fireEvent.pointerDown(screen.getByRole("button", { name: "User menu" }), { button: 0 });
    const item = await screen.findByText("Logout");
    fireEvent.click(item);
    expect(logoutMock).toHaveBeenCalledTimes(1);
  });
});
