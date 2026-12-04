import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import CustomersPage from "@/app/(dashboard)/customers/page";
import CustomerDetailPage from "@/app/(dashboard)/customers/[id]/page";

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
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));
vi.mock("next/navigation", () => ({
  useParams: () => ({ id: "cust-1" }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/customers/cust-1",
}));

const nonRetryable = () => Object.assign(new Error("boom"), { status: 404 });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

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

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  customersServiceMock.list.mockResolvedValue(customerList);
  customersServiceMock.listGroups.mockResolvedValue(groups);
  customersServiceMock.get.mockResolvedValue({
    id: "cust-1", name: "Ada", email: "ada@example.test", phone: "0901234567",
    created_at: "2026-11-01T10:00:00Z", group_id: "g-vip",
    group: { id: "g-vip", name: "VIP", state: "active" },
  });
  customersServiceMock.createGroup.mockResolvedValue({ id: "g-new", code: "new", name: "New", state: "active" });
  customersServiceMock.updateGroup.mockResolvedValue({ id: "g-vip", code: "vip", name: "VIP+", state: "active" });
  customersServiceMock.archiveGroup.mockResolvedValue({ id: "g-vip", code: "vip", name: "VIP", state: "archived" });
  customersServiceMock.assignGroup.mockResolvedValue({ id: "cust-1" });
  customersServiceMock.impersonate.mockResolvedValue({ token: "tok-1" });
  vi.spyOn(window, "open").mockImplementation(() => null);
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("customers list page", () => {
  it("lists customers with groups and pagination", async () => {
    renderWithProviders(<CustomersPage />);
    expect((await screen.findAllByText("ada@example.test"))[0]).toBeVisible();
    expect(screen.getByText("bob@example.test")).toBeVisible();
    expect(screen.getByText("Page 1 of 2 (12 customers)")).toBeVisible();
    expect(screen.getAllByText("VIP").length).toBeGreaterThanOrEqual(1);
    // Next page refetches with page 2
    fireEvent.click(screen.getByRole("button", { name: "Next" }));
    await waitFor(() => expect(customersServiceMock.list).toHaveBeenCalledWith(
      expect.objectContaining({ page: 2 }),
    ));
  });

  it("shows the empty state when there are no customers", async () => {
    customersServiceMock.list.mockResolvedValue({ data: [], meta: { page: 1, last_page: 1, total: 0 } });
    renderWithProviders(<CustomersPage />);
    expect(await screen.findByText(/No customers yet/)).toBeVisible();
  });

  it("shows the error state when loading fails", async () => {
    customersServiceMock.list.mockRejectedValue(nonRetryable());
    renderWithProviders(<CustomersPage />);
    expect(await screen.findByText("Failed to load customers.")).toBeVisible();
  });

  it("searches and filters by group", async () => {
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.change(screen.getByPlaceholderText("Search by name or email"), { target: { value: "ada" } });
    await waitFor(() => expect(customersServiceMock.list).toHaveBeenCalledWith(
      expect.objectContaining({ q: "ada", page: 1 }),
    ));
    fireEvent.change(screen.getByLabelText("Filter by group"), { target: { value: "g-vip" } });
    await waitFor(() => expect(customersServiceMock.list).toHaveBeenCalledWith(
      expect.objectContaining({ group_id: "g-vip" }),
    ));
  });

  it("creates a group from the groups tab and validates missing fields", async () => {
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.click(screen.getByRole("tab", { name: "Customer groups" }));
    // Missing fields: no service call
    fireEvent.click(screen.getByRole("button", { name: "Create group" }));
    expect(customersServiceMock.createGroup).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText("Code"), { target: { value: "vip2" } });
    fireEvent.change(screen.getByLabelText("Name"), { target: { value: "VIP 2" } });
    fireEvent.click(screen.getByRole("button", { name: "Create group" }));
    await waitFor(() => expect(customersServiceMock.createGroup).toHaveBeenCalledWith({ code: "vip2", name: "VIP 2" }));
  });

  it("renames and archives a group", async () => {
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.click(screen.getByRole("tab", { name: "Customer groups" }));
    expect(await screen.findByText("VIP")).toBeVisible();
    fireEvent.click(screen.getAllByRole("button", { name: "Rename" })[0]);
    const input = screen.getByLabelText("Group name");
    fireEvent.change(input, { target: { value: "VIP+" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await waitFor(() => expect(customersServiceMock.updateGroup).toHaveBeenCalledWith("g-vip", { name: "VIP+" }));
    fireEvent.click(screen.getByRole("button", { name: "Archive" }));
    await waitFor(() => expect(customersServiceMock.archiveGroup).toHaveBeenCalledWith("g-vip"));
  });

  it("shows the groups error and empty states", async () => {
    customersServiceMock.listGroups.mockRejectedValue(nonRetryable());
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.click(screen.getByRole("tab", { name: "Customer groups" }));
    expect(await screen.findByText("Failed to load groups.")).toBeVisible();

    cleanup();
    customersServiceMock.listGroups.mockResolvedValue([]);
    renderWithProviders(<CustomersPage />);
    await screen.findByText("ada@example.test");
    fireEvent.click(screen.getByRole("tab", { name: "Customer groups" }));
    expect(await screen.findByText("No groups yet.")).toBeVisible();
  });
});

describe("customer detail page", () => {
  it("shows loading then the customer with group controls", async () => {
    renderWithProviders(<CustomerDetailPage />);
    expect((await screen.findAllByText("ada@example.test"))[0]).toBeVisible();
    expect(screen.getByText("0901234567")).toBeVisible();
    const select = screen.getByLabelText("Customer group") as HTMLSelectElement;
    expect(select.value).toBe("g-vip");
    // Save group is disabled until the selection changes
    expect(screen.getByRole("button", { name: "Save group" })).toBeDisabled();
    fireEvent.change(select, { target: { value: "" } });
    fireEvent.click(screen.getByRole("button", { name: "Save group" }));
    await waitFor(() => expect(customersServiceMock.assignGroup).toHaveBeenCalledWith("cust-1", null));
  });

  it("shows the error state when the customer cannot load", async () => {
    customersServiceMock.get.mockRejectedValue(nonRetryable());
    renderWithProviders(<CustomerDetailPage />);
    expect(await screen.findByText("Customer not found.")).toBeVisible();
  });

  it("warns about archived groups and offers impersonation", async () => {
    customersServiceMock.get.mockResolvedValue({
      id: "cust-1", name: "Ada", email: "ada@example.test", phone: null, created_at: null,
      group_id: "g-old", group: { id: "g-old", name: "Legacy", state: "archived" },
    });
    renderWithProviders(<CustomerDetailPage />);
    expect(await screen.findByText(/archived group/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Login as customer" }));
    await waitFor(() => expect(customersServiceMock.impersonate).toHaveBeenCalledWith("cust-1"));
    await waitFor(() => expect(window.open).toHaveBeenCalledWith(
      expect.stringContaining("impersonate=tok-1"), "_blank", "noopener,noreferrer",
    ));
  });
});
