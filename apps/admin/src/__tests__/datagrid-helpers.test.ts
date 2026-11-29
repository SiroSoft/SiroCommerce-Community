import { describe, expect, it, vi } from "vitest";
import { collectAllPages } from "@/services/paginated";
import { csvCell } from "@/lib/csv";

describe("datagrid export helpers", () => {
  it("collects every page instead of only the visible page", async () => {
    const load = vi.fn(async (page: number) => ({
      data: page === 1 ? [{ id: 1 }, { id: 2 }] : [{ id: 3 }],
      meta: { last_page: 2, total: 3 },
    }));

    await expect(collectAllPages(load)).resolves.toEqual([{ id: 1 }, { id: 2 }, { id: 3 }]);
    expect(load).toHaveBeenNthCalledWith(1, 1);
    expect(load).toHaveBeenNthCalledWith(2, 2);
  });

  it("caps runaway page counts and escapes CSV cells", async () => {
    const load = vi.fn(async (page: number) => ({ data: [{ page }], meta: { last_page: 500 } }));
    const rows = await collectAllPages(load, 3);
    expect(rows).toEqual([{ page: 1 }, { page: 2 }, { page: 3 }]);
    expect(csvCell('Linen, "overshirt"')).toBe('"Linen, ""overshirt"""');
    expect(csvCell(null)).toBe("");
  });
});
