import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { QuickFilters } from "@/modules/quick-filters/quick-filters";
import { savedFiltersService } from "@/services/saved-filters.service";
import { toast } from "@/hooks/use-toast";

vi.mock("@/services/saved-filters.service", () => ({
  savedFiltersService: { list: vi.fn(), save: vi.fn(), delete: vi.fn() },
}));
vi.mock("@/hooks/use-toast", () => ({
  toast: vi.fn(),
}));

const view = { id: "v-1", name: "Draft only", resource: "products", filters: { status: "draft" }, columns: [] };

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(savedFiltersService.list).mockResolvedValue([view]);
  vi.mocked(savedFiltersService.save).mockResolvedValue({ id: "v-3" } as never);
  vi.mocked(savedFiltersService.delete).mockResolvedValue(undefined as never);
});

afterEach(() => {
  cleanup();
});

describe("quick filters gaps", () => {
  it("renders nothing when the saved-filters request fails", async () => {
    vi.mocked(savedFiltersService.list).mockRejectedValueOnce(new Error("filters down"));
    const { container } = render(<QuickFilters resource="products" filters={{ status: "" }} onApply={vi.fn()} />);
    await waitFor(() => expect(savedFiltersService.list).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("defaults a malformed payload to the empty state", async () => {
    vi.mocked(savedFiltersService.list).mockResolvedValueOnce({} as never);
    render(<QuickFilters resource="products" filters={{ status: "" }} onApply={vi.fn()} />);
    expect(await screen.findByText(/No quick filters saved yet/)).toBeVisible();
  });

  it("deletes a saved filter and reloads the list", async () => {
    render(<QuickFilters resource="products" filters={{ status: "" }} onApply={vi.fn()} />);
    await screen.findByLabelText("Apply quick filter Draft only");
    fireEvent.click(screen.getByLabelText("Delete quick filter Draft only"));
    await waitFor(() => expect(savedFiltersService.delete).toHaveBeenCalledWith("v-1"));
    expect(toast).toHaveBeenCalledWith(expect.objectContaining({ title: "Quick filter deleted" }));
    await waitFor(() => expect(vi.mocked(savedFiltersService.list).mock.calls.length).toBeGreaterThan(1));
  });

  it("reports a failed delete", async () => {
    vi.mocked(savedFiltersService.delete).mockRejectedValueOnce(new Error("delete down"));
    render(<QuickFilters resource="products" filters={{ status: "" }} onApply={vi.fn()} />);
    await screen.findByLabelText("Apply quick filter Draft only");
    fireEvent.click(screen.getByLabelText("Delete quick filter Draft only"));
    await waitFor(() => expect(toast).toHaveBeenCalledWith(expect.objectContaining({ title: "Could not delete quick filter", description: "delete down", variant: "destructive" })));
  });

  it("reports a failed save", async () => {
    vi.mocked(savedFiltersService.save).mockRejectedValueOnce(new Error("save down"));
    render(<QuickFilters resource="products" filters={{ status: "draft" }} onApply={vi.fn()} />);
    await screen.findByLabelText("Apply quick filter Draft only");
    fireEvent.change(screen.getByLabelText("Quick filter name"), { target: { value: "My draft" } });
    fireEvent.click(screen.getByText("Save current filter"));
    await waitFor(() => expect(toast).toHaveBeenCalledWith(expect.objectContaining({ title: "Could not save quick filter", description: "save down", variant: "destructive" })));
  });

  it("saves with the Enter key and ignores other keys", async () => {
    render(<QuickFilters resource="products" filters={{ status: "draft" }} onApply={vi.fn()} />);
    await screen.findByLabelText("Apply quick filter Draft only");
    const input = screen.getByLabelText("Quick filter name");
    fireEvent.change(input, { target: { value: "My draft" } });
    fireEvent.keyDown(input, { key: "a" });
    expect(savedFiltersService.save).not.toHaveBeenCalled();
    fireEvent.keyDown(input, { key: "Enter" });
    await waitFor(() => expect(savedFiltersService.save).toHaveBeenCalledWith({ name: "My draft", resource: "products", filters: { status: "draft" } }));
    expect(toast).toHaveBeenCalledWith(expect.objectContaining({ title: "Quick filter saved" }));
  });
});
