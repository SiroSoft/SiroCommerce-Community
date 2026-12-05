import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { OrderQuickView } from "@/modules/orders/components/order-quick-view";

const hookMocks = vi.hoisted(() => ({ useOrder: vi.fn(), useOrderTransition: vi.fn() }));
vi.mock("@/hooks/use-orders", () => hookMocks);
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" }, isLoading: false, isAuthenticated: true }) }));
const toastMock = vi.hoisted(() => vi.fn());
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href}>{children}</a> }));

const order = {
  id: 7,
  status: "awaiting_payment",
  customer_email: "ada@example.test",
  created_at: "2026-09-23T10:00:00Z",
  total: 5000,
  items: [{ id: 1, product_name: "Widget", product_id: 1, quantity: 2, subtotal: 5000 }],
};

beforeEach(() => {
  vi.clearAllMocks();
});

afterEach(() => {
  cleanup();
});

function renderView(queryOverrides: Record<string, unknown> = {}, transitionOverrides: Record<string, unknown> = {}) {
  const refetch = vi.fn();
  hookMocks.useOrder.mockReturnValue({ data: order, isLoading: false, isError: false, error: null, refetch, ...queryOverrides });
  const mutate = vi.fn();
  hookMocks.useOrderTransition.mockReturnValue({ mutate, isPending: false, ...transitionOverrides });
  render(
    <I18nProvider>
      <OrderQuickView orderId={7} open onOpenChange={vi.fn()} canOperate />
    </I18nProvider>,
  );
  return { refetch, mutate };
}

describe("order quick view gaps", () => {
  it("shows the error state and retries the load", async () => {
    const refetch = vi.fn();
    hookMocks.useOrder.mockReturnValue({ data: undefined, isLoading: false, isError: true, error: Object.assign(new Error("gone"), { status: 404 }), refetch });
    hookMocks.useOrderTransition.mockReturnValue({ mutate: vi.fn(), isPending: false });
    render(<I18nProvider><OrderQuickView orderId={7} open onOpenChange={vi.fn()} canOperate /></I18nProvider>);
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(refetch).toHaveBeenCalledTimes(1);
  });

  it("runs the next transition and refetches on success", async () => {
    const { refetch, mutate } = renderView();
    const confirmButton = await screen.findByRole("button", { name: "Mark paid" });
    fireEvent.click(confirmButton);
    expect(mutate).toHaveBeenCalledWith("paid", expect.objectContaining({ onSuccess: expect.any(Function), onError: expect.any(Function) }));
    const options = mutate.mock.calls[0]![1] as { onSuccess: () => void; onError: () => void };
    options.onSuccess();
    expect(refetch).toHaveBeenCalledTimes(1);
  });

  it("toasts when the transition fails", async () => {
    const { mutate } = renderView();
    fireEvent.click(await screen.findByRole("button", { name: "Mark paid" }));
    const options = mutate.mock.calls[0]![1] as { onSuccess: () => void; onError: () => void };
    options.onError();
    expect(toastMock).toHaveBeenCalledWith(expect.objectContaining({ title: "Order was not updated", variant: "destructive" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Mark paid" })).toBeVisible());
  });
});
