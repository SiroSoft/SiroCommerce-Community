import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { act, renderHook, waitFor } from "@testing-library/react";
import type { ReactNode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const gdprServiceMock = vi.hoisted(() => ({
  overview: vi.fn(),
  list: vi.fn(),
  get: vi.fn(),
  direct: vi.fn(),
  settings: vi.fn(),
  updateSettings: vi.fn(),
  dryRun: vi.fn(),
  approve: vi.fn(),
  reject: vi.fn(),
  block: vi.fn(),
  fulfil: vi.fn(),
  close: vi.fn(),
}));
vi.mock("@/services/gdpr-requests.service", () => ({ gdprRequestsService: gdprServiceMock }));

import {
  useGdprApprove,
  useGdprClose,
  useGdprFulfil,
  useGdprOverview,
  useGdprReject,
  useGdprRequests,
} from "@/hooks/use-gdpr-requests";

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
  return { client, wrapper };
}

beforeEach(() => {
  vi.clearAllMocks();
});

describe("F2 GDPR hooks", () => {
  it("useGdprOverview returns stats", async () => {
    gdprServiceMock.overview.mockResolvedValue({ stats: [{ label: "Overdue", value: 2 }] });
    const { result } = renderHook(() => useGdprOverview(), setup());
    await waitFor(() => expect(result.current.data?.stats).toHaveLength(1));
    expect(result.current.data?.stats[0].label).toBe("Overdue");
  });

  it("useGdprRequests returns the queue table", async () => {
    gdprServiceMock.list.mockResolvedValue({
      table: {
        columns: [{ key: "state", label: "State" }],
        rows: [{ id: "r1", requester: "guest@example.com", type: "erasure", state: "received", created_at: "2026-12-01", sla_due_at: "2026-12-31", admin_actor: "" }],
      },
    });
    const { result } = renderHook(() => useGdprRequests(), setup());
    await waitFor(() => expect(result.current.data?.table.rows).toHaveLength(1));
    expect(result.current.data?.table.rows[0].type).toBe("erasure");
  });

  it("useGdprApprove approves and invalidates the gdpr-requests queries", async () => {
    gdprServiceMock.approve.mockResolvedValue({ id: "r1", state: "approved" });
    const { client, wrapper } = setup();
    const spy = vi.spyOn(client, "invalidateQueries");
    const { result } = renderHook(() => useGdprApprove(), { wrapper });
    await act(async () => { result.current.mutate({ id: "r1", arg: "" }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(gdprServiceMock.approve).toHaveBeenCalledWith("r1");
    expect(spy).toHaveBeenCalledWith({ queryKey: ["gdpr-requests"] });
  });

  it("useGdprReject passes the reason through", async () => {
    gdprServiceMock.reject.mockResolvedValue({ id: "r1", state: "rejected" });
    const { result } = renderHook(() => useGdprReject(), setup());
    await act(async () => { result.current.mutate({ id: "r1", arg: "Out of scope" }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(gdprServiceMock.reject).toHaveBeenCalledWith("r1", "Out of scope");
  });

  it("useGdprFulfil passes the dry-run confirmation flag", async () => {
    gdprServiceMock.fulfil.mockResolvedValue({ id: "r1", state: "fulfilled" });
    const { result } = renderHook(() => useGdprFulfil(), setup());
    await act(async () => { result.current.mutate({ id: "r1", dryRunConfirmed: true }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(gdprServiceMock.fulfil).toHaveBeenCalledWith("r1", true);
  });

  it("useGdprClose closes by id", async () => {
    gdprServiceMock.close.mockResolvedValue({ id: "r1", state: "closed" });
    const { result } = renderHook(() => useGdprClose(), setup());
    await act(async () => { result.current.mutate({ id: "r1", arg: "" }); });
    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(gdprServiceMock.close).toHaveBeenCalledWith("r1");
  });
});
