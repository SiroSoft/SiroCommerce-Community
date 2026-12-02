import { describe, expect, it, vi } from "vitest";
import { customersService } from "@/services/customers.service";

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}));

vi.mock("@/services/api", () => ({ default: api }));

describe("customersService.list (regression: r4 empty-list bug)", () => {
  it("returns the paginated envelope, not the bare array", async () => {
    const envelope = {
      data: [{ id: "c1", email: "a@example.test", name: "A" }],
      meta: { total: 1, page: 1, per_page: 10, last_page: 1 },
    };
    // Transport shape: api.get resolves ApiResponse where `data` IS the raw
    // body — the backend single-wraps: {data: [...], meta}.
    api.get.mockResolvedValue({ data: envelope, status: 200, headers: new Headers() });
    const result = await customersService.list({ page: 1, per_page: 10 });
    expect(api.get).toHaveBeenCalledWith("/api/admin/customers", { params: { page: 1, per_page: 10 } });
    expect(result).toEqual(envelope);
  });

  it("get() still unwraps the single object", async () => {
    const shopper = { id: "c1", email: "a@example.test" };
    api.get.mockResolvedValue({ data: { data: shopper }, status: 200, headers: new Headers() });
    await expect(customersService.get("c1")).resolves.toEqual(shopper);
  });

  it("listGroups() still returns the bare array", async () => {
    const groups = [{ id: "g1", code: "vip", name: "VIP", state: "active" }];
    api.get.mockResolvedValue({ data: { data: groups }, status: 200, headers: new Headers() });
    await expect(customersService.listGroups()).resolves.toEqual(groups);
  });
});
