import "@testing-library/jest-dom/vitest";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import FulfillmentPage from "@/app/(dashboard)/fulfillment/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("@/hooks/use-auth", () => ({ useAuth: () => ({ user: { role: "admin" }, isLoading: false, isAuthenticated: true }) }));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

function renderWithProviders(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(<QueryClientProvider client={client}><I18nProvider>{ui}</I18nProvider></QueryClientProvider>);
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/admin/fulfillment/f-1/track") return body({ id: "f-1", state: "processing", carrier: "dhl" });
    if (path === "/api/v2/shipments/sh-1/tracking") return body({ id: "sh-1", status: "in_transit" });
    return body({});
  });
  apiMock.post.mockImplementation((path: string) => {
    if (path === "/api/admin/fulfillment/allocate") return body({ id: "ff-1" });
    if (path === "/api/admin/returns") return body({ id: "ret-1" });
    if (path === "/api/v2/shipping/rates") return body({ rates: [{ carrier: "dhl", amount: 5000 }] });
    if (path === "/api/v2/shipments") return body({ id: "sh-1" });
    return body({ id: "ok" });
  });
});

afterEach(() => {
  cleanup();
});

async function openPage() {
  renderWithProviders(<FulfillmentPage />);
  await screen.findByText("Allocate fulfillment");
}

async function confirmDialog(title: string) {
  const dialog = await screen.findByRole("dialog", { name: title });
  fireEvent.click(within(dialog).getByRole("button", { name: "Confirm" }));
  return dialog;
}

async function cancelDialog(title: string) {
  const dialog = await screen.findByRole("dialog", { name: title });
  fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
  await waitFor(() => expect(screen.queryByRole("dialog", { name: title })).toBeNull());
}

describe("fulfillment page coverage", () => {
  it.each([
    [{ message: "custom allocation error" }, "custom allocation error"],
    [{ data: { message: "nested allocation error" } }, "nested allocation error"],
    ["plain string failure", "The request was not accepted. Refresh before retrying."],
  ])("reports a non-Error allocation failure as %s", async (rejection, expected) => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Order ID", { selector: "#allocate-order" }), { target: { value: "o-1" } });
    apiMock.post.mockRejectedValueOnce(rejection);
    fireEvent.click(screen.getByRole("button", { name: "Allocate" }));
    await confirmDialog("Allocate fulfillment");
    expect(await screen.findByText(expected)).toBeVisible();
  });

  it("cancels the allocation confirmation without allocating", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Order ID", { selector: "#allocate-order" }), { target: { value: "o-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Allocate" }));
    await cancelDialog("Allocate fulfillment");
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/admin/fulfillment/allocate", expect.anything(), expect.anything());
  });

  it("shows the track error state when loading fails", async () => {
    await openPage();
    fireEvent.change(screen.getByPlaceholderText("Enter fulfillment ID"), { target: { value: "f-1" } });
    apiMock.get.mockRejectedValueOnce(new Error("track down"));
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    expect(await screen.findByRole("alert")).toBeVisible();
    expect(screen.queryByText(/"state": "processing"/)).toBeNull();
  });

  it("reports a failed ship action", async () => {
    await openPage();
    fireEvent.change(screen.getByPlaceholderText("Enter fulfillment ID"), { target: { value: "f-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    expect(await screen.findByText(/"state": "processing"/)).toBeVisible();
    apiMock.post.mockRejectedValueOnce(new Error("ship down"));
    fireEvent.click(screen.getByRole("button", { name: "Ship" }));
    await confirmDialog("Advance fulfillment");
    expect(await screen.findByText("ship down")).toBeVisible();
  });

  it("cancels the advance confirmation without advancing", async () => {
    await openPage();
    fireEvent.change(screen.getByPlaceholderText("Enter fulfillment ID"), { target: { value: "f-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    expect(await screen.findByText(/"state": "processing"/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Ship" }));
    await cancelDialog("Advance fulfillment");
    expect(apiMock.post).not.toHaveBeenCalledWith(expect.stringContaining("/ship"), expect.anything(), expect.anything());
  });

  it("reports a failed return approval", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Return ID for lifecycle actions"), { target: { value: "ret-1" } });
    apiMock.post.mockRejectedValueOnce(new Error("approve down"));
    fireEvent.click(screen.getByRole("button", { name: "Approve" }));
    await confirmDialog("Return approved");
    expect(await screen.findByText("approve down")).toBeVisible();
  });

  it("reports a failed return request", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Order ID", { selector: "#return-order" }), { target: { value: "o-1" } });
    fireEvent.change(screen.getByLabelText("Fulfillment ID", { selector: "#return-fulfillment" }), { target: { value: "f-1" } });
    apiMock.post.mockRejectedValueOnce(new Error("request down"));
    fireEvent.click(screen.getByRole("button", { name: "Request return" }));
    await confirmDialog("Request return");
    expect(await screen.findByText("request down")).toBeVisible();
  });

  it("reports a failed return label creation", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Return ID for lifecycle actions"), { target: { value: "ret-1" } });
    apiMock.post.mockRejectedValueOnce(new Error("label down"));
    fireEvent.click(screen.getByRole("button", { name: "Create label" }));
    await confirmDialog("Create return label");
    expect(await screen.findByText("label down")).toBeVisible();
  });

  it("requires a return id before creating a label", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "Create label" }));
    expect(await screen.findByText("Return ID is required for this action.")).toBeVisible();
    expect(apiMock.post).not.toHaveBeenCalled();
  });

  it("edits the return id and disposition inputs", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Return ID for lifecycle actions"), { target: { value: "ret-9" } });
    expect(screen.getByLabelText("Return ID for lifecycle actions")).toHaveValue("ret-9");
    fireEvent.change(screen.getByLabelText("Disposition"), { target: { value: "refund" } });
    expect(screen.getByLabelText("Disposition")).toHaveValue("refund");
  });

  it("cancels the return confirmation without calling the API", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText("Return ID for lifecycle actions"), { target: { value: "ret-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Approve" }));
    await cancelDialog("Return approved");
    expect(apiMock.post).not.toHaveBeenCalledWith(expect.stringContaining("/returns/ret-1/approve"), expect.anything(), expect.anything());
  });

  it("reports a failed shipping quote", async () => {
    await openPage();
    apiMock.post.mockRejectedValueOnce(new Error("quote down"));
    fireEvent.click(screen.getByRole("button", { name: "Quote rates" }));
    await confirmDialog("Quote shipping rates");
    expect(await screen.findByText("quote down")).toBeVisible();
  });

  it("edits the shipment JSON textareas", async () => {
    await openPage();
    fireEvent.change(screen.getByLabelText(/Rate quote JSON/), { target: { value: '{"origin":{},"destination":{},"packages":[{"weight":1}]}' } });
    expect(screen.getByLabelText(/Rate quote JSON/)).toHaveValue('{"origin":{},"destination":{},"packages":[{"weight":1}]}');
    fireEvent.change(screen.getByLabelText(/Create shipment JSON/), { target: { value: '{"shipment":{"id":"sh-9"}}' } });
    expect(screen.getByLabelText(/Create shipment JSON/)).toHaveValue('{"shipment":{"id":"sh-9"}}');
  });

  it("cancels the shipment confirmation without quoting", async () => {
    await openPage();
    fireEvent.click(screen.getByRole("button", { name: "Quote rates" }));
    await cancelDialog("Quote shipping rates");
    expect(apiMock.post).not.toHaveBeenCalledWith("/api/v2/shipping/rates", expect.anything());
  });
});
