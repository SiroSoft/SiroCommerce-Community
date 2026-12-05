import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { OrderDetail, OrderList } from "@/modules/merchant/order-ui";
import { I18nProvider } from "@/providers/i18n-provider";

const state = vi.hoisted(() => ({
  orders: [] as Array<Record<string, unknown>>,
  ordersMeta: { page: 1, per_page: 20, total: 2, last_page: 1 },
  ordersLoading: false,
  ordersError: false,
  ordersRefetch: vi.fn(),
  lastParams: undefined as unknown,
  detail: undefined as unknown,
  detailRefetch: vi.fn(),
  transitionMutate: vi.fn(),
  bulkMutate: vi.fn(),
  bulkPending: false,
  bulkError: false,
  bulkErr: undefined as unknown,
  cancelMutate: vi.fn(),
  createMutate: vi.fn(),
  updateMutate: vi.fn(),
  refundMutateAsync: vi.fn(),
  refundRemainingMutateAsync: vi.fn(),
  refundCreditMutateAsync: vi.fn(),
}));

const ordersServiceMock = vi.hoisted(() => ({ listAll: vi.fn() }));
const downloadCsvMock = vi.hoisted(() => vi.fn());
const toastMock = vi.hoisted(() => vi.fn());
const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
const merchantServiceMock = vi.hoisted(() => ({ allocate: vi.fn() }));

vi.mock("@/hooks/use-orders", () => ({
  useOrders: (params: unknown) => {
    state.lastParams = params;
    return {
      orders: state.orders,
      meta: state.ordersMeta,
      isLoading: state.ordersLoading,
      isError: state.ordersError,
      error: state.ordersError ? new Error("list down") : null,
      refetch: state.ordersRefetch,
    };
  },
  useOrder: () => ({ data: state.detail, isLoading: false, isError: false, error: null, refetch: state.detailRefetch }),
  useOrderTransition: () => ({ mutate: state.transitionMutate, isPending: false, isError: false, error: null }),
  useBulkOrderTransition: () => ({ mutate: state.bulkMutate, isPending: state.bulkPending, isError: state.bulkError, error: state.bulkErr }),
  useCancelOrder: () => ({ mutate: state.cancelMutate, isPending: false, isError: false, error: null }),
  useCreateOrder: () => ({ mutate: state.createMutate, isPending: false }),
  useRefundOrder: () => ({ mutate: vi.fn(), mutateAsync: state.refundMutateAsync, isPending: false, isError: false, error: null }),
  useRefundRemaining: () => ({ mutate: vi.fn(), mutateAsync: state.refundRemainingMutateAsync, isPending: false, isError: false, error: null }),
  useRefundToCredit: () => ({ mutate: vi.fn(), mutateAsync: state.refundCreditMutateAsync, isPending: false, isError: false, error: null }),
  useAdminOrder: () => ({ data: state.detail, isLoading: false, isError: false }),
  useUpdateOrder: () => ({ mutate: state.updateMutate, isPending: false, isError: false }),
}));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" } }) }));
vi.mock("next/navigation", () => ({
  useSearchParams: () => ({ get: () => null }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), back: vi.fn() }),
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));
vi.mock("@/services/orders.service", () => ({ ordersService: ordersServiceMock }));
vi.mock("@/lib/csv", () => ({ downloadCsv: downloadCsvMock }));
vi.mock("@/hooks/use-toast", () => ({ toast: toastMock }));
vi.mock("@/services/api", () => ({ default: apiMock }));
vi.mock("@/services/merchant.service", () => ({ merchantService: merchantServiceMock, idempotencyKey: () => "idem-1" }));

const listOrders = [
  { id: 1, user_name: "Ada", customer_email: "ada@example.com", status: "awaiting_payment", total: 5500, created_at: "2026-11-20T10:00:00Z" },
  { id: 2, user_name: "Bob", customer_email: "bob@example.com", status: "paid", total: 1200, created_at: "2026-11-21T10:00:00Z" },
];

const detailOrder = {
  id: 42,
  status: "pending",
  customer_email: "ada@example.com",
  user_name: "Ada",
  created_at: "2026-11-20T10:00:00Z",
  total: 5500,
  tax_minor: 100,
  shipping_minor: 500,
  discount_minor: 0,
  admin_note: "orig note",
  items: [
    { id: "li-1", product_id: 10, product_name: "Widget", quantity: 2, unit_price: 1500, subtotal: 3000 },
    { id: "li-2", product_id: 11, product_name: "Gadget", quantity: 1, unit_price: 2500, subtotal: 2500 },
  ],
  payments: [{ id: "pay-1", provider: "stripe", state: "paid", amount: 5500, captured: 5500, refunded: 0 }],
  lines: [
    { id: "l1", name: "Widget", sku: "W-1", qty: 2, unit_price_minor: 1500 },
    { id: "l2", name: "Gadget", sku: "G-2", qty: 1, unit_price_minor: 2500 },
  ],
};

function renderList() {
  return render(
    <I18nProvider>
      <OrderList />
    </I18nProvider>,
  );
}

// The list renders both a desktop table and mobile cards, so row controls
// exist twice — scope row queries to the desktop table.
function desktopTable() {
  return within(screen.getByRole("table"));
}

function renderDetail() {
  return render(
    <I18nProvider>
      <OrderDetail id={42} />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  state.orders = [...listOrders];
  state.ordersLoading = false;
  state.ordersError = false;
  state.detail = detailOrder;
  state.bulkPending = false;
  state.bulkError = false;
  state.bulkErr = undefined;
  state.lastParams = undefined;
  state.transitionMutate.mockReset();
  state.bulkMutate.mockReset();
  state.cancelMutate.mockReset();
  state.updateMutate.mockReset();
  state.refundMutateAsync.mockResolvedValue({});
  state.refundRemainingMutateAsync.mockResolvedValue({});
  state.refundCreditMutateAsync.mockResolvedValue({});
  merchantServiceMock.allocate.mockResolvedValue({});
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/admin/invoices") return Promise.resolve({ data: { data: { id: "inv-1" } } });
    if (path.includes("/issue")) return Promise.resolve({ data: { data: { id: "inv-1" } } });
    return Promise.resolve({ data: { data: {} } });
  });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("order list row quick action", () => {
  it("toasts when a row transition fails", async () => {
    state.transitionMutate.mockImplementation((_status: unknown, options?: { onError?: () => void }) => options?.onError?.());
    renderList();
    fireEvent.click(desktopTable().getByRole("button", { name: "Mark paid" }));
    await waitFor(() =>
      expect(toastMock).toHaveBeenCalledWith(
        expect.objectContaining({ title: "Order was not updated", variant: "destructive" }),
      ),
    );
    expect(state.transitionMutate).toHaveBeenCalledWith("paid", expect.any(Object));
  });
});

describe("order list error recovery", () => {
  it("refocuses the orders region after the list recovers from an error", async () => {
    state.ordersError = true;
    state.orders = [];
    const { rerender } = renderList();
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    state.ordersError = false;
    state.orders = [...listOrders];
    rerender(
      <I18nProvider>
        <OrderList />
      </I18nProvider>,
    );
    await waitFor(() => expect(document.activeElement?.getAttribute("aria-label")).toBe("Orders"));
  });

  it("retries the list load from the error state", async () => {
    state.ordersError = true;
    state.orders = [];
    renderList();
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(state.ordersRefetch).toHaveBeenCalled();
  });
});

describe("order list export", () => {
  it("exports the filtered orders as CSV", async () => {
    ordersServiceMock.listAll.mockResolvedValue([...listOrders]);
    renderList();
    fireEvent.click(screen.getByRole("button", { name: "Export filtered" }));
    await waitFor(() => expect(ordersServiceMock.listAll).toHaveBeenCalled());
    await waitFor(() => expect(downloadCsvMock).toHaveBeenCalled());
    const filename = downloadCsvMock.mock.calls[0][0] as string;
    expect(filename).toMatch(/^orders-\d{4}-\d{2}-\d{2}\.csv$/);
    expect(toastMock).toHaveBeenCalledWith(
      expect.objectContaining({ title: "Orders exported", description: "2 orders exported with the current filters." }),
    );
  });

  it("toasts when the export fails", async () => {
    ordersServiceMock.listAll.mockRejectedValue(new Error("export down"));
    renderList();
    fireEvent.click(screen.getByRole("button", { name: "Export filtered" }));
    await waitFor(() =>
      expect(toastMock).toHaveBeenCalledWith(
        expect.objectContaining({ title: "Export failed", variant: "destructive" }),
      ),
    );
    expect(downloadCsvMock).not.toHaveBeenCalled();
  });
});

describe("order list filters", () => {
  it("applies from/to dates and the Today, Needs action and Reset shortcuts", async () => {
    renderList();
    const today = new Date().toISOString().slice(0, 10);
    fireEvent.change(screen.getByLabelText("Orders from date"), { target: { value: "2026-01-01" } });
    expect(state.lastParams).toMatchObject({ from: "2026-01-01" });
    fireEvent.change(screen.getByLabelText("Orders to date"), { target: { value: "2026-01-31" } });
    expect(state.lastParams).toMatchObject({ to: "2026-01-31" });
    fireEvent.click(screen.getByRole("button", { name: "Today" }));
    expect(state.lastParams).toMatchObject({ from: today, to: today, status: undefined });
    fireEvent.click(screen.getByRole("button", { name: "Needs action" }));
    expect(state.lastParams).toMatchObject({ status: "pending", from: undefined, to: undefined });
    fireEvent.click(screen.getByRole("button", { name: "Reset" }));
    expect(state.lastParams).toMatchObject({ search: undefined, status: undefined, from: undefined, to: undefined });
  });
});

describe("order list bulk transition", () => {
  function selectFirstOrder() {
    fireEvent.click(desktopTable().getByRole("checkbox", { name: "Select order #1" }));
    expect(screen.getByText("1 selected")).toBeInTheDocument();
  }

  function openBulkConfirm() {
    selectFirstOrder();
    fireEvent.click(screen.getByRole("button", { name: "Apply to selected" }));
    return screen.getByRole("dialog", { name: "Bulk order transition" });
  }

  it("applies the bulk transition and reports the summary", async () => {
    state.bulkMutate.mockImplementation((_value: unknown, options?: { onSuccess?: (result: unknown) => void }) =>
      options?.onSuccess?.({ succeeded: [1], failed: [] }),
    );
    renderList();
    expect(screen.queryByRole("dialog", { name: "Bulk order transition" })).toBeNull();
    openBulkConfirm();
    const confirmDialog = screen.getByRole("dialog", { name: "Bulk order transition" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Confirm" }));
    await waitFor(() =>
      expect(state.bulkMutate).toHaveBeenCalledWith(
        { ids: ["1"], to: "paid", useBulkEndpoint: expect.any(Boolean) },
        expect.any(Object),
      ),
    );
    expect(await screen.findByText("Bulk result: 1 succeeded, 0 failed")).toBeInTheDocument();
  });

  it("reports bulk failures and aborts the selection", async () => {
    state.bulkError = true;
    state.bulkErr = new Error("bulk down");
    state.bulkMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.({ failures: [1] }),
    );
    renderList();
    openBulkConfirm();
    const confirmDialog = screen.getByRole("dialog", { name: "Bulk order transition" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Confirm" }));
    expect(await screen.findByText("Bulk result: 0 succeeded, 1 failed")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Abort" }));
    await waitFor(() => expect(screen.getByText("0 selected")).toBeInTheDocument());
  });

  it("cancels the bulk confirmation without mutating", async () => {
    renderList();
    openBulkConfirm();
    const confirmDialog = screen.getByRole("dialog", { name: "Bulk order transition" });
    fireEvent.click(within(confirmDialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Bulk order transition" })).toBeNull());
    expect(state.bulkMutate).not.toHaveBeenCalled();
  });
});

describe("order list quick view", () => {
  it("opens and closes the quick view", async () => {
    renderList();
    fireEvent.click(desktopTable().getByRole("button", { name: "Preview order #1" }));
    expect(await screen.findByRole("dialog", { name: /Order #/ })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Close dialog" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: /Order #/ })).toBeNull());
  });
});

describe("order detail remaining flows", () => {
  it("cancels the cancel-order confirmation without cancelling", async () => {
    renderDetail();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    const dialog = await screen.findByRole("dialog", { name: "Cancel order" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Cancel order" })).toBeNull());
    expect(state.cancelMutate).not.toHaveBeenCalled();
  });

  it("saves an edit from the dialog and reports the update", async () => {
    state.updateMutate.mockImplementation((_patch: unknown, options?: { onSuccess?: () => void }) => options?.onSuccess?.());
    renderDetail();
    fireEvent.click(screen.getByRole("button", { name: "Edit order" }));
    expect(await screen.findByRole("dialog", { name: "Edit order #42" })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText("Admin note"), { target: { value: "updated note" } });
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    await waitFor(() => expect(state.updateMutate).toHaveBeenCalledWith({ admin_note: "updated note" }, expect.any(Object)));
    expect(await screen.findByText("Order updated.")).toBeInTheDocument();
    expect(state.detailRefetch).toHaveBeenCalled();
  });

  it("creates and issues an invoice from the actions drawer and refreshes", async () => {
    renderDetail();
    fireEvent.click(screen.getByRole("button", { name: "Order actions" }));
    fireEvent.click(await screen.findByRole("button", { name: "Create & issue invoice" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith("/api/admin/invoices", { order_id: "42", payment_id: "pay-1" }, { idempotencyKey: "idem-1" }));
    expect(await screen.findByText("Invoice inv-1 created and issued.")).toBeVisible();
    expect(state.detailRefetch).toHaveBeenCalled();
  });
});
