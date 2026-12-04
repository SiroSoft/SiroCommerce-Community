import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import CustomersPage from "@/app/(dashboard)/customers/page";

const customersServiceMock = vi.hoisted(() => ({
  list: vi.fn(),
  get: vi.fn(),
  listGroups: vi.fn(),
  createGroup: vi.fn(),
  updateGroup: vi.fn(),
  archiveGroup: vi.fn(),
  assignGroup: vi.fn(),
  impersonate: vi.fn(),
}));
vi.mock("@/services/customers.service", () => ({ customersService: customersServiceMock }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a>,
}));
vi.mock("next/navigation", () => ({
  useParams: () => ({ id: "cust-1" }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/customers/cust-1",
}));

const groups = [
  { id: "g-vip", code: "vip", name: "VIP", state: "active" },
  { id: "g-old", code: "old", name: "Legacy", state: "archived" },
];
const customerList = {
  data: [
    { id: "c-1", name: "Ada", email: "ada@example.test", group: { id: "g-vip", name: "VIP" }, created_at: "2026-11-01T10:00:00Z" },
    { id: "c-2", name: "", email: "bob@example.test", group: null, created_at: null },
  ],
  meta: { page: 1, last_page: 2, total: 12 },
};

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  customersServiceMock.list.mockResolvedValue(customerList);
  customersServiceMock.listGroups.mockResolvedValue(groups);
  customersServiceMock.updateGroup.mockResolvedValue({ id: "g-vip", code: "vip", name: "VIP+", state: "active" });
});

afterEach(() => {
  cleanup();
});

describe("customers gaps", () => {
  it("goes back a page with the Previous button", async () => {
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.click(screen.getByRole("button", { name: "Next" }));
    await waitFor(() => expect(customersServiceMock.list).toHaveBeenCalledWith(expect.objectContaining({ page: 2 })));
    fireEvent.click(await screen.findByRole("button", { name: "Previous" }));
    await waitFor(() => expect(customersServiceMock.list).toHaveBeenCalledWith(expect.objectContaining({ page: 1 })));
  });

  it("cancels a group rename without calling the service", async () => {
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.click(screen.getByRole("tab", { name: "Customer groups" }));
    expect(await screen.findByText("VIP")).toBeVisible();
    fireEvent.click(screen.getAllByRole("button", { name: "Rename" })[0]);
    expect(screen.getByLabelText("Group name")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByLabelText("Group name")).toBeNull());
    expect(customersServiceMock.updateGroup).not.toHaveBeenCalled();
  });
});
