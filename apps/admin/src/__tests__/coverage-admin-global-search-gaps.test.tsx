import "@testing-library/jest-dom/vitest";
import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AdminGlobalSearch } from "@/components/admin-global-search";
import { adminConsoleService } from "@/services/admin-console.service";
import { extensionsService } from "@/services/extensions.service";

const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: pushMock }), usePathname: () => "/" }));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "owner" } }) }));
vi.mock("@/services/admin-console.service", () => ({
  adminConsoleService: { search: vi.fn(async () => ({ data: [], meta: { page: 1, per_page: 4, total: 0, last_page: 1 }, type: "orders" })) },
}));
vi.mock("@/services/extensions.service", () => ({
  extensionsService: { views: vi.fn(async () => []) },
}));

function openPalette() {
  fireEvent.keyDown(window, { key: "k", ctrlKey: true });
}

beforeEach(() => {
  vi.clearAllMocks();
  // clearAllMocks keeps implementations: reset the views mock explicitly so
  // the extension-nav test's fixture cannot leak into later tests and reset
  // the active option via the flat-length effect.
  vi.mocked(extensionsService.views).mockResolvedValue([]);
  localStorage.clear();
});

afterEach(() => {
  cleanup();
  localStorage.clear();
});

describe("command palette gaps", () => {
  it("opens from the search button", async () => {
    render(<AdminGlobalSearch />);
    fireEvent.click(screen.getByRole("button", { name: "Open command palette" }));
    expect(await screen.findByRole("dialog", { name: "Command palette" })).toBeVisible();
  });

  it("closes when clicking outside the palette", async () => {
    render(<AdminGlobalSearch />);
    act(() => openPalette());
    expect(await screen.findByRole("dialog", { name: "Command palette" })).toBeVisible();
    fireEvent.mouseDown(document.body);
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Command palette" })).toBeNull());
  });

  it("shows results even when one search scope rejects", async () => {
    vi.mocked(adminConsoleService.search).mockImplementation(async (_q: string, type?: string) => {
      if (type === "customers") throw new Error("customers down");
      return {
        data: type === "orders" ? [{ id: 42, number: "SO-42", state: "paid" }] : [],
        meta: { page: 1, per_page: 4, total: 0, last_page: 1 },
        type: type as never,
      };
    });
    render(<AdminGlobalSearch />);
    act(() => openPalette());
    const input = await screen.findByLabelText("Command palette search");
    fireEvent.change(input, { target: { value: "42" } });
    expect(await screen.findByText("SO-42")).toBeVisible();
  });

  it("lists extension admin views in the system group", async () => {
    vi.mocked(extensionsService.views).mockResolvedValue([
      { id: "siro/staff-assistant", label: "Staff Assistant", section: "Operations", href: "/extensions/siro%2Fstaff-assistant", panels: [] },
    ]);
    render(<AdminGlobalSearch />);
    act(() => openPalette());
    const input = await screen.findByLabelText("Command palette search");
    fireEvent.change(input, { target: { value: "staff" } });
    expect(await screen.findByText("Staff Assistant")).toBeVisible();
    fireEvent.click(screen.getByText("Staff Assistant"));
    expect(pushMock).toHaveBeenCalledWith("/extensions/siro%2Fstaff-assistant");
  });

  it("starts the guided tour from the tour action", async () => {
    render(<AdminGlobalSearch />);
    act(() => openPalette());
    const input = await screen.findByLabelText("Command palette search");
    fireEvent.change(input, { target: { value: "tour" } });
    const tourButton = await screen.findByRole("option", { name: /Start guided tour/ });
    fireEvent.click(tourButton);
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Command palette" })).toBeNull());
    expect(pushMock).not.toHaveBeenCalled();
  });

  it("navigates an action button and tracks the active option on hover", async () => {
    render(<AdminGlobalSearch />);
    act(() => openPalette());
    const input = await screen.findByLabelText("Command palette search");
    fireEvent.click(await screen.findByRole("option", { name: /New order/ }));
    expect(pushMock).toHaveBeenCalledWith("/orders");
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Command palette" })).toBeNull());

    // Reopen and hover a page link: the active descendant follows the hover.
    act(() => openPalette());
    const search = await screen.findByLabelText("Command palette search");
    const ordersLink = await screen.findByRole("option", { name: /^Orders/ });
    fireEvent.mouseEnter(ordersLink);
    expect(search).toHaveAttribute("aria-activedescendant", ordersLink.id);
  });

  it("jumps with Home and End keys", async () => {
    render(<AdminGlobalSearch />);
    act(() => openPalette());
    const input = await screen.findByLabelText("Command palette search");
    fireEvent.keyDown(input, { key: "End" });
    const options = screen.getAllByRole("option");
    const last = options[options.length - 1];
    expect(input).toHaveAttribute("aria-activedescendant", last.id);
    fireEvent.keyDown(input, { key: "Home" });
    expect(input).toHaveAttribute("aria-activedescendant", options[0].id);
    fireEvent.keyDown(input, { key: "Enter" });
    expect(pushMock).toHaveBeenCalledWith("/orders");
  });
});
