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

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(extensionsService.views).mockResolvedValue([]);
  localStorage.clear();
});

afterEach(() => {
  cleanup();
  localStorage.clear();
});

describe("global search gaps", () => {
  it("highlights an option on hover", async () => {
    vi.mocked(adminConsoleService.search).mockImplementation(async (_q: string, type?: string) => ({
      data: type === "orders" ? [
        { id: 42, number: "SO-42", state: "paid" },
        { id: 43, number: "SO-43", state: "pending" },
      ] : [],
      meta: { page: 1, per_page: 4, total: 0, last_page: 1 },
      type: type as never,
    }));
    render(<AdminGlobalSearch />);
    act(() => { fireEvent.keyDown(window, { key: "k", ctrlKey: true }); });
    expect(await screen.findByRole("dialog", { name: "Command palette" })).toBeVisible();
    const input = screen.getByPlaceholderText(/Type a command/i);
    fireEvent.change(input, { target: { value: "SO-42" } });
    const option = await screen.findByText("SO-43");
    const optionRow = option.closest("[role='option']")!;
    expect(optionRow.getAttribute("aria-selected")).toBe("false");
    fireEvent.mouseEnter(optionRow);
    await waitFor(() => expect(optionRow.getAttribute("aria-selected")).toBe("true"));
  });

  it("highlights a quick-action option on hover", async () => {
    render(<AdminGlobalSearch />);
    act(() => { fireEvent.keyDown(window, { key: "k", ctrlKey: true }); });
    expect(await screen.findByRole("dialog", { name: "Command palette" })).toBeVisible();
    const input = screen.getByPlaceholderText(/Type a command/i);
    fireEvent.change(input, { target: { value: "tour" } });
    const option = await screen.findByRole("option", { name: /Start guided tour/ });
    fireEvent.mouseEnter(option);
    await waitFor(() => expect(option.getAttribute("aria-selected")).toBe("true"));
  });
});
