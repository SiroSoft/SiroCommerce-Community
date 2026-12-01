import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, renderHook, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const customersServiceMock = vi.hoisted(() => ({
  list: vi.fn(),
  get: vi.fn(),
  assignGroup: vi.fn(),
  impersonate: vi.fn(),
  listGroups: vi.fn(),
  createGroup: vi.fn(),
  updateGroup: vi.fn(),
  archiveGroup: vi.fn(),
}));
vi.mock("@/services/customers.service", () => ({ customersService: customersServiceMock }));

import {
  useArchiveCustomerGroup,
  useAssignCustomerGroup,
  useCreateCustomerGroup,
  useCustomerGroups,
  useCustomers,
  useImpersonateCustomer,
  useUpdateCustomerGroup,
} from "@/hooks/use-customers";

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  return { client, wrapper };
}

beforeEach(() => {
  vi.clearAllMocks();
});

describe("F1 customer hooks", () => {
  it("useCustomers passes search and group filters to the service", async () => {
    customersServiceMock.list.mockResolvedValue({
      data: [{ id: "c1", email: "a@example.test", name: "A", group_id: "g1", group: { id: "g1", name: "VIP" } }],
      meta: { total: 1, page: 1, per_page: 10, last_page: 1 },
    });
    const { result } = renderHook(() => useCustomers({ q: "a@example", group_id: "g1", page: 1, per_page: 10 }), setup());
    await waitFor(() => expect(result.current.customers).toHaveLength(1));
    expect(customersServiceMock.list).toHaveBeenCalledWith({ q: "a@example", group_id: "g1", page: 1, per_page: 10 });
    expect(result.current.customers[0].group?.name).toBe("VIP");
  });

  it("useCustomerGroups lists groups", async () => {
    customersServiceMock.listGroups.mockResolvedValue([{ id: "g1", code: "vip", name: "VIP", state: "active" }]);
    const { result } = renderHook(() => useCustomerGroups(), setup());
    await waitFor(() => expect(result.current.data).toHaveLength(1));
    expect(result.current.data?.[0].code).toBe("vip");
  });

  it("useCreateCustomerGroup creates and invalidates the groups query", async () => {
    customersServiceMock.createGroup.mockResolvedValue({ id: "g2", code: "ws", name: "Wholesale", state: "active" });
    const { client, wrapper } = setup();
    const spy = vi.spyOn(client, "invalidateQueries");
    const { result } = renderHook(() => useCreateCustomerGroup(), { wrapper });
    await act(async () => { result.current.mutate({ code: "ws", name: "Wholesale" }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(customersServiceMock.createGroup).toHaveBeenCalledWith({ code: "ws", name: "Wholesale" });
    expect(spy).toHaveBeenCalledWith({ queryKey: ["customer-groups"] });
  });

  it("useAssignCustomerGroup assigns and unassigns via null", async () => {
    customersServiceMock.assignGroup.mockResolvedValue({ id: "c1", email: "a@example.test", group_id: null, group: null });
    const { result } = renderHook(() => useAssignCustomerGroup(), setup());
    await act(async () => { result.current.mutate({ id: "c1", groupId: null }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(customersServiceMock.assignGroup).toHaveBeenCalledWith("c1", null);
  });

  it("useArchiveCustomerGroup archives by id", async () => {
    customersServiceMock.archiveGroup.mockResolvedValue({ id: "g1", code: "vip", name: "VIP", state: "archived" });
    const { result } = renderHook(() => useArchiveCustomerGroup(), setup());
    await act(async () => { result.current.mutate("g1"); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(customersServiceMock.archiveGroup).toHaveBeenCalledWith("g1");
  });

  it("useUpdateCustomerGroup renames by id", async () => {
    customersServiceMock.updateGroup.mockResolvedValue({ id: "g1", code: "vip", name: "Very Important", state: "active" });
    const { result } = renderHook(() => useUpdateCustomerGroup(), setup());
    await act(async () => { result.current.mutate({ id: "g1", input: { name: "Very Important" } }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(customersServiceMock.updateGroup).toHaveBeenCalledWith("g1", { name: "Very Important" });
  });

  it("useImpersonateCustomer opens the storefront with the one-time token (F3)", async () => {
    customersServiceMock.impersonate.mockResolvedValue({ token: "one-time-token", expires_at: "2026-12-01T03:30:00+00:00", customer_id: "c1" });
    const openSpy = vi.spyOn(window, "open").mockImplementation(() => null);
    const { result } = renderHook(() => useImpersonateCustomer(), setup());
    await act(async () => { result.current.mutate("c1"); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(customersServiceMock.impersonate).toHaveBeenCalledWith("c1");
    expect(openSpy).toHaveBeenCalledWith(expect.stringContaining("/account?impersonate=one-time-token"), "_blank", "noopener,noreferrer");
    openSpy.mockRestore();
  });
});
