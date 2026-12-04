import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { PriceRulesPanel } from "@/modules/promotions/price-rules-panel";
import { useAuthStore } from "@/store/auth.store";

const hooks = vi.hoisted(() => ({
  usePromotionRules: vi.fn(),
  useCreatePromotionRule: vi.fn(),
  useUpdatePromotionRule: vi.fn(),
  useDeletePromotionRule: vi.fn(),
  useCategories: vi.fn(),
}));
vi.mock("@/hooks/use-promotion-rules", () => ({
  usePromotionRules: hooks.usePromotionRules,
  useCreatePromotionRule: hooks.useCreatePromotionRule,
  useUpdatePromotionRule: hooks.useUpdatePromotionRule,
  useDeletePromotionRule: hooks.useDeletePromotionRule,
}));
vi.mock("@/hooks/use-categories", () => ({ useCategories: hooks.useCategories }));

const rules = [
  {
    id: "r-1", name: "Ten off", kind: "cart_percent", value: 10, min_subtotal_minor: 5000,
    category_slugs: ["skincare"], starts_at: "2026-11-01T00:00:00Z", ends_at: "2026-12-01T00:00:00Z",
    max_uses: 100, uses: 3, state: "active",
  },
];

function wire(actions: { create: ReturnType<typeof vi.fn>; update: ReturnType<typeof vi.fn>; remove: ReturnType<typeof vi.fn> }) {
  hooks.useCreatePromotionRule.mockReturnValue({ mutateAsync: actions.create, isPending: false });
  hooks.useUpdatePromotionRule.mockReturnValue({ mutateAsync: actions.update, isPending: false });
  hooks.useDeletePromotionRule.mockReturnValue({ mutate: actions.remove, isPending: false });
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  hooks.usePromotionRules.mockReturnValue({ rules, isLoading: false, isError: false, error: null, refetch: vi.fn() });
  hooks.useCategories.mockReturnValue({ categories: [{ id: 1, slug: "skincare", name: "Skincare" }] });
});

afterEach(() => {
  cleanup();
});

describe("price rules panel gaps", () => {
  it("reports a rejected create with the server message", async () => {
    const actions = { create: vi.fn().mockRejectedValue(new Error("rejected by server")), update: vi.fn(), remove: vi.fn() };
    wire(actions);
    render(<PriceRulesPanel />);
    fireEvent.click(screen.getByRole("button", { name: /New rule/ }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name *"), { target: { value: "Summer" } });
    fireEvent.change(within(dialog).getByLabelText("Value *"), { target: { value: "10" } });
    fireEvent.change(within(dialog).getByLabelText("Min subtotal (minor)"), { target: { value: "2000" } });
    fireEvent.change(within(dialog).getByLabelText("State"), { target: { value: "disabled" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Create rule" }));
    await waitFor(() => expect(actions.create).toHaveBeenCalledWith(expect.objectContaining({ min_subtotal_minor: 2000, state: "disabled" })));
    expect(await within(dialog).findByRole("alert")).toHaveTextContent("rejected by server");
  });

  it("closes the create dialog through Cancel without saving", async () => {
    const actions = { create: vi.fn().mockResolvedValue({}), update: vi.fn(), remove: vi.fn() };
    wire(actions);
    render(<PriceRulesPanel />);
    fireEvent.click(screen.getByRole("button", { name: /New rule/ }));
    const dialog = await screen.findByRole("dialog");
    fireEvent.change(within(dialog).getByLabelText("Name *"), { target: { value: "Summer" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(actions.create).not.toHaveBeenCalled();
  });

  it("cancels the delete confirmation without deleting", async () => {
    const actions = { create: vi.fn(), update: vi.fn(), remove: vi.fn() };
    wire(actions);
    render(<PriceRulesPanel />);
    fireEvent.click(screen.getByRole("button", { name: "Delete Ten off" }));
    const dialog = await screen.findByRole("dialog", { name: "Delete price rule?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Delete price rule?" })).toBeNull());
    expect(actions.remove).not.toHaveBeenCalled();
  });
});
