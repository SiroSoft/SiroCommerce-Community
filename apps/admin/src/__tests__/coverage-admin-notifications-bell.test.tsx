import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AdminNotificationsBell } from "@/components/admin-notifications-bell";

const parityServiceMock = vi.hoisted(() => ({ notificationEvents: vi.fn() }));
vi.mock("@/services/parity.service", () => ({ parityService: parityServiceMock }));
const merchantServiceMock = vi.hoisted(() => ({ actionCenter: vi.fn() }));
vi.mock("@/services/merchant.service", () => ({ merchantService: merchantServiceMock }));

const pushMock = vi.hoisted(() => vi.fn());
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: pushMock }) }));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>{children}</a>
  ),
}));

const events = [
  { id: 1, event_name: "order.placed", order_id: 42, state: "placed", created_at: "2026-12-01T10:00:00Z" },
  { id: 2, event: "stock.low", order_id: null, status: "warning", created_at: "not-a-date" },
  { id: 3, order_id: "", created_at: null },
];

beforeEach(() => {
  vi.clearAllMocks();
  parityServiceMock.notificationEvents.mockResolvedValue(events);
  merchantServiceMock.actionCenter.mockResolvedValue({
    urgent: [{ title: "Fix payout", action: "review", evidence: "ledger" }],
    important: [{ title: "Review refunds" }],
    growth: [],
  });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

function openBell() {
  render(<AdminNotificationsBell />);
  fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
}

describe("AdminNotificationsBell", () => {
  it("shows the badge count and lists events", async () => {
    render(<AdminNotificationsBell />);
    expect(await screen.findByLabelText("3 unread notifications")).toBeVisible();
    // N12 bell fetches unread events only (unread_only: 1); the pre-N12
    // expectation { limit: 5 } is stale.
    expect(parityServiceMock.notificationEvents).toHaveBeenCalledWith({ limit: 5, unread_only: 1 });
    fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
    expect(await screen.findByText("order.placed")).toBeVisible();
    expect(screen.getByText("stock.low")).toBeVisible();
    expect(screen.getByText("Event")).toBeVisible();
    expect(screen.getByText(/not-a-date/)).toBeVisible();
  });

  it("opens the order when an event with an order id is clicked", async () => {
    openBell();
    fireEvent.click(await screen.findByRole("button", { name: /Open order 42/ }));
    expect(pushMock).toHaveBeenCalledWith("/orders/42");
    expect(screen.queryByRole("dialog", { name: "Notifications" })).not.toBeInTheDocument();
  });

  it("shows the empty state when there are no events", async () => {
    parityServiceMock.notificationEvents.mockResolvedValue([]);
    render(<AdminNotificationsBell />);
    await waitFor(() => expect(parityServiceMock.notificationEvents).toHaveBeenCalled());
    fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
    expect(await screen.findByText("No notification events yet.")).toBeVisible();
  });

  it("shows the error state and retries", async () => {
    parityServiceMock.notificationEvents.mockRejectedValueOnce(new Error("boom"));
    render(<AdminNotificationsBell />);
    fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
    expect(await screen.findByText(/Couldn't load notifications/)).toBeVisible();
    parityServiceMock.notificationEvents.mockResolvedValue(events);
    fireEvent.click(screen.getByRole("button", { name: "Retry" }));
    expect(await screen.findByText("order.placed")).toBeVisible();
  });

  it("loads the action center lazily on first open", async () => {
    openBell();
    expect(await screen.findByText("Fix payout")).toBeVisible();
    expect(screen.getByText("Review refunds")).toBeVisible();
    expect(screen.getByText("Urgent")).toBeVisible();
    expect(screen.getByText("Important")).toBeVisible();
    expect(merchantServiceMock.actionCenter).toHaveBeenCalledTimes(1);
    // Closing and reopening does not refetch the action center.
    fireEvent.click(screen.getByRole("button", { name: "Close notifications" }));
    fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
    expect(merchantServiceMock.actionCenter).toHaveBeenCalledTimes(1);
  });

  it("accepts the legacy flat actions shape", async () => {
    merchantServiceMock.actionCenter.mockResolvedValue({
      actions: [{ title: "Old action" }],
    });
    openBell();
    expect(await screen.findByText("Old action")).toBeVisible();
    expect(screen.getByText("Action")).toBeVisible();
  });

  it("shows the action-center error and empty states", async () => {
    merchantServiceMock.actionCenter.mockRejectedValue(new Error("boom"));
    openBell();
    expect(await screen.findByText(/Couldn't load the action center/)).toBeVisible();

    cleanup();
    merchantServiceMock.actionCenter.mockResolvedValue({});
    openBell();
    expect(await screen.findByText("Nothing needs attention.")).toBeVisible();
  });

  it("closes on Escape and on outside click, and refreshes on demand", async () => {
    openBell();
    expect(await screen.findByText("order.placed")).toBeVisible();
    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.queryByRole("dialog", { name: "Notifications" })).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
    expect(await screen.findByText("order.placed")).toBeVisible();
    fireEvent.mouseDown(document.body);
    expect(screen.queryByRole("dialog", { name: "Notifications" })).not.toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Open notifications" }));
    await screen.findByText("order.placed");
    fireEvent.click(screen.getByRole("button", { name: "Refresh" }));
    await waitFor(() => expect(parityServiceMock.notificationEvents).toHaveBeenCalledTimes(2));
  });

  it("links to the full notification events list", async () => {
    openBell();
    const link = await screen.findByText("View all notification events");
    expect(link.closest("a")).toHaveAttribute("href", "/parity");
    fireEvent.click(link);
    expect(screen.queryByRole("dialog", { name: "Notifications" })).not.toBeInTheDocument();
  });
});
