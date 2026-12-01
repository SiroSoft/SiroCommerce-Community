import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { ListPager } from "@/modules/list-controls/list-pager";
import { QuickFilters, normalizeQuickFilters } from "@/modules/quick-filters/quick-filters";

vi.mock("@/services/saved-filters.service", () => ({
  savedFiltersService: {
    list: vi.fn(async (resource: string) => (resource === "products"
      ? [{ id: "v-1", name: "Draft only", resource: "products", filters: { status: "draft" }, columns: [] }]
      : [])),
    save: vi.fn(async () => ({ id: "v-3" })),
    delete: vi.fn(async () => undefined),
  },
}));

vi.mock("@/hooks/use-toast", () => ({
  toast: vi.fn(),
}));

describe("normalizeQuickFilters", () => {
  it("drops empty values and keeps set ones, including 0", () => {
    expect(normalizeQuickFilters({ search: "", status: "draft", min_price: 0, max_price: undefined, category_id: null })).toEqual({
      status: "draft",
      min_price: 0,
    });
  });
});

describe("ListPager", () => {
  it("offers 10-50 rows per page and reports the new size", () => {
    const onPerPageChange = vi.fn();
    render(<ListPager page={1} lastPage={2} perPage={10} onPerPageChange={onPerPageChange} onPageChange={vi.fn()} />);
    fireEvent.change(screen.getByLabelText("Rows per page"), { target: { value: "50" } });
    expect(onPerPageChange).toHaveBeenCalledWith(50);
  });

  it("clamps a typed jump to the last page", () => {
    const onPageChange = vi.fn();
    render(<ListPager page={1} lastPage={2} perPage={10} onPerPageChange={vi.fn()} onPageChange={onPageChange} />);
    const input = screen.getByLabelText("Go to page");
    fireEvent.change(input, { target: { value: "99" } });
    fireEvent.submit(input.closest("form")!);
    expect(onPageChange).toHaveBeenCalledWith(2);
  });

  it("does not jump on an empty page number", () => {
    const onPageChange = vi.fn();
    render(<ListPager page={1} lastPage={2} perPage={10} onPerPageChange={vi.fn()} onPageChange={onPageChange} />);
    const input = screen.getByLabelText("Go to page");
    fireEvent.change(input, { target: { value: "" } });
    fireEvent.submit(input.closest("form")!);
    expect(onPageChange).not.toHaveBeenCalled();
  });

  it("hides the jump form on a single-page list but keeps the per-page selector", () => {
    render(<ListPager page={1} lastPage={1} perPage={10} onPerPageChange={vi.fn()} onPageChange={vi.fn()} />);
    expect(screen.queryByLabelText("Go to page")).toBeNull();
    expect(screen.getByLabelText("Rows per page")).toBeTruthy();
  });
});

describe("QuickFilters", () => {
  it("shows this list's saved filters (scoped server-side) and applies one on click", async () => {
    const onApply = vi.fn();
    render(<QuickFilters resource="products" filters={{ status: "" }} onApply={onApply} />);
    expect(await screen.findByLabelText("Apply quick filter Draft only")).toBeTruthy();
    expect(screen.queryByLabelText("Apply quick filter Pending orders")).toBeNull();
    fireEvent.click(screen.getByLabelText("Apply quick filter Draft only"));
    expect(onApply).toHaveBeenCalledWith({ status: "draft" });
  });

  it("saves the current filters with empty values omitted", async () => {
    const { savedFiltersService } = await import("@/services/saved-filters.service");
    render(<QuickFilters resource="products" filters={{ status: "draft", search: "" }} onApply={vi.fn()} />);
    await screen.findByLabelText("Apply quick filter Draft only");
    fireEvent.change(screen.getByLabelText("Quick filter name"), { target: { value: "My draft" } });
    fireEvent.click(screen.getByText("Save current filter"));
    expect(savedFiltersService.save).toHaveBeenCalledWith(
      { name: "My draft", resource: "products", filters: { status: "draft" } },
    );
  });
});
