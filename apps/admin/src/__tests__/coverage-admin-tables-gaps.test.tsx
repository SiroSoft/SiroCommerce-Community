import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { CategoryTable } from "@/modules/categories/components/category-table";
import { OrderTable } from "@/modules/orders/components/order-table";
import { UserTable } from "@/modules/users/components/user-table";

const categoryHooks = vi.hoisted(() => ({ useCategories: vi.fn(), useDeleteCategory: vi.fn() }));
vi.mock("@/hooks/use-categories", () => categoryHooks);
const orderHooks = vi.hoisted(() => ({ useOrders: vi.fn(), useDeleteOrder: vi.fn() }));
vi.mock("@/hooks/use-orders", () => orderHooks);
const userHooks = vi.hoisted(() => ({ useUsers: vi.fn(), useDeleteUser: vi.fn() }));
vi.mock("@/hooks/use-users", () => userHooks);
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));

const categories = [
  { id: 1, name: "Apparel", slug: "apparel", description: "", icon: null, color: "#123456", sort_order: 1, is_active: true, parent_id: null, created_at: "2026-09-23T10:00:00Z" },
  { id: 2, name: "Gear", slug: "gear", description: "", icon: null, color: "#654321", sort_order: 2, is_active: true, parent_id: null, created_at: "2026-09-24T10:00:00Z" },
];
const orders = [
  { id: 1, user_name: "Ada", total: 120, status: "paid", payment_status: "paid", created_at: "2026-11-20T10:00:00Z" },
];
const users = [
  { id: 1, name: "Ada Admin", email: "ada@example.test", role: "admin", status: "active", created_at: "2026-09-23T10:00:00Z" },
];

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  categoryHooks.useCategories.mockReturnValue({
    categories, meta: { page: 1, per_page: 10, total: 12, last_page: 2 },
    isLoading: false, isError: false, error: null, refetch: vi.fn(),
  });
  categoryHooks.useDeleteCategory.mockReturnValue({ mutate: vi.fn(), isPending: false });
  orderHooks.useOrders.mockReturnValue({
    orders, meta: { page: 1, per_page: 2, total: 6, last_page: 3 },
    isLoading: false, isError: false, error: null, refetch: vi.fn(),
  });
  const deleteMutate = vi.fn();
  orderHooks.useDeleteOrder.mockReturnValue({ mutate: deleteMutate, isPending: false });
  userHooks.useUsers.mockReturnValue({
    users, meta: { page: 1, per_page: 10, total: 1, last_page: 1 },
    isLoading: false, isError: false, error: null, refetch: vi.fn(),
  });
  userHooks.useDeleteUser.mockReturnValue({ mutate: vi.fn(), isPending: false });
});

afterEach(() => {
  cleanup();
});

describe("tables gaps", () => {
  it("jumps to page 2 from the category table pager", async () => {
    const onParamsChange = vi.fn();
    renderWithProviders(<CategoryTable onEdit={vi.fn()} onCreate={vi.fn()} params={{ page: 1, per_page: 10 }} onParamsChange={onParamsChange} />);
    expect(await screen.findByText("Apparel")).toBeVisible();
    const input = screen.getByLabelText("Go to page") as HTMLInputElement;
    fireEvent.change(input, { target: { value: "2" } });
    fireEvent.submit(input.closest("form")!);
    expect(onParamsChange).toHaveBeenCalledWith(expect.objectContaining({ page: 2 }));
  });

  it("closes the order delete dialog without deleting", async () => {
    renderWithProviders(<OrderTable onEdit={vi.fn()} onCreate={vi.fn()} onView={vi.fn()} params={{ page: 1 }} onParamsChange={vi.fn()} />);
    const deleteMutate = orderHooks.useDeleteOrder.mock.results[0]!.value.mutate;
    expect(await screen.findByText("#1")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /Delete #1/ }));
    expect(await screen.findByRole("alertdialog")).toBeVisible();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(deleteMutate).not.toHaveBeenCalled();
  });

  it("closes the user delete dialog without deleting", async () => {
    renderWithProviders(<UserTable onEdit={vi.fn()} onCreate={vi.fn()} params={{ page: 1 }} onParamsChange={vi.fn()} />);
    const deleteMutate = userHooks.useDeleteUser.mock.results[0]!.value.mutate;
    expect(await screen.findByText("Ada Admin")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: /Delete Ada Admin/ }));
    expect(await screen.findByRole("alertdialog")).toBeVisible();
    fireEvent.keyDown(document, { key: "Escape" });
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(deleteMutate).not.toHaveBeenCalled();
  });
});
