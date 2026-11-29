import "@testing-library/jest-dom/vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { AdminGlobalSearch } from "@/components/admin-global-search";
import { PALETTE_FAVORITES_KEY, PALETTE_RECENT_KEY } from "@/components/command-palette-storage";

const pushMock = vi.hoisted(() => vi.fn());

vi.mock("next/navigation", () => ({ useRouter: () => ({ push: pushMock }), usePathname: () => "/" }));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "owner" } }) }));
vi.mock("@/services/extensions.service", () => ({ extensionsService: { views: vi.fn().mockResolvedValue([]) } }));
vi.mock("@/services/admin-console.service", () => ({
  adminConsoleService: {
    search: vi.fn(async () => ({ data: [], meta: { page: 1, per_page: 4, total: 0, last_page: 1 }, type: "orders" })),
  },
}));

function openPalette() {
  act(() => {
    fireEvent.keyDown(window, { key: "k", ctrlKey: true });
  });
}

function dialog() {
  return screen.findByRole("dialog", { name: "Command palette" });
}

describe("command palette navigation", () => {
  beforeEach(() => {
    localStorage.clear();
    vi.clearAllMocks();
  });

  it("groups all eight navigation areas with key child routes", async () => {
    render(<AdminGlobalSearch />);
    openPalette();
    await dialog();

    for (const group of ["Dashboard", "Orders", "Catalog", "Customers", "Marketing", "Storefront", "Finance", "System"]) {
      expect(screen.getByRole("group", { name: group })).toBeInTheDocument();
    }

    const catalog = screen.getByRole("group", { name: "Catalog" });
    expect(within(catalog).getByRole("option", { name: /Inventory/ })).toBeInTheDocument();

    const storefront = screen.getByRole("group", { name: "Storefront" });
    expect(within(storefront).getByRole("option", { name: /Theme builder/ })).toBeInTheDocument();
  });

  it("records recent pages and shows them on the next open", async () => {
    render(<AdminGlobalSearch />);
    openPalette();
    await dialog();

    const catalog = screen.getByRole("group", { name: "Catalog" });
    fireEvent.click(within(catalog).getByRole("option", { name: /Catalog overview/ }));

    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Command palette" })).toBeNull());
    expect(pushMock).toHaveBeenCalledWith("/products");

    const stored = JSON.parse(localStorage.getItem(PALETTE_RECENT_KEY) ?? "[]");
    expect(stored[0]).toMatchObject({ href: "/products", label: "Catalog overview" });

    openPalette();
    await dialog();
    const recent = screen.getByRole("group", { name: "Recent" });
    expect(within(recent).getByRole("option", { name: /Catalog overview/ })).toBeInTheDocument();
  });

  it("persists favorites across remounts and can remove them", async () => {
    const first = render(<AdminGlobalSearch />);
    openPalette();
    await dialog();

    fireEvent.click(screen.getByRole("button", { name: "Add Orders overview to favorites" }));
    const stored = JSON.parse(localStorage.getItem(PALETTE_FAVORITES_KEY) ?? "[]");
    expect(stored[0]).toMatchObject({ href: "/orders", label: "Orders overview" });
    first.unmount();

    render(<AdminGlobalSearch />);
    openPalette();
    await dialog();

    const favorites = screen.getByRole("group", { name: "Favorites" });
    expect(within(favorites).getByRole("option", { name: /Orders overview/ })).toBeInTheDocument();

    fireEvent.click(within(favorites).getByRole("button", { name: "Remove Orders overview from favorites" }));
    await waitFor(() => expect(screen.queryByRole("group", { name: "Favorites" })).toBeNull());
  });

  it("supports keyboard navigation and opens the active grouped result", async () => {
    render(<AdminGlobalSearch />);
    openPalette();

    const input = await screen.findByLabelText("Command palette search");
    fireEvent.change(input, { target: { value: "inventory" } });
    await waitFor(() => expect(screen.getByRole("option", { name: /Inventory/ })).toBeInTheDocument());

    expect(input.getAttribute("aria-activedescendant")).toBeTruthy();
    fireEvent.keyDown(input, { key: "ArrowDown" });
    fireEvent.keyDown(input, { key: "ArrowUp" });
    fireEvent.keyDown(input, { key: "Enter" });

    await waitFor(() => expect(pushMock).toHaveBeenCalledWith("/inventory"));
  });

  it("opens from the header quick actions event and includes the required actions", async () => {
    render(<AdminGlobalSearch />);
    act(() => {
      window.dispatchEvent(new CustomEvent("siro:open-command-palette"));
    });
    await dialog();

    for (const label of ["Create product", "View orders", "Open extensions", "Open theme builder", "Start guided tour"]) {
      expect(screen.getByRole("option", { name: new RegExp(label) })).toBeInTheDocument();
    }
  });
});
