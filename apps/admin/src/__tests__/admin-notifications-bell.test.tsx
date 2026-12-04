import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { describe, expect, it, vi, beforeEach } from "vitest";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({ default: apiMock }));
vi.mock("next/navigation", () => ({ useRouter: () => ({ push: vi.fn() }), usePathname: () => "/" }));

import { AdminNotificationsBell } from "@/components/admin-notifications-bell";

const EVENTS = [
  { id: "evt-1", event_name: "order.placed", order_id: "ord-1", state: "queued", created_at: "2026-12-03T10:00:00Z", is_read: false },
  { id: "evt-2", event_name: "stock.low", order_id: null, state: "queued", created_at: "2026-12-03T11:00:00Z", is_read: false },
];

describe("admin notifications bell — mark as read (N12)", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    apiMock.get.mockResolvedValue({ data: { data: EVENTS } });
    apiMock.post.mockResolvedValue({ data: { data: {} } });
  });

  it("lists unread-only events and counts only unread in the badge", async () => {
    render(<AdminNotificationsBell />);

    await waitFor(() => expect(screen.getByLabelText("2 unread notifications")).toBeInTheDocument());
    expect(apiMock.get).toHaveBeenCalledWith(
      "/api/v2/admin/notification-events",
      expect.objectContaining({ params: expect.objectContaining({ unread_only: 1 }) }),
    );
    fireEvent.click(screen.getByLabelText("Open notifications"));
    await waitFor(() => expect(screen.getByText("order.placed")).toBeInTheDocument());
    expect(screen.getByText("stock.low")).toBeInTheDocument();
  });

  it("dismissing an event marks it read and removes it from the list", async () => {
    render(<AdminNotificationsBell />);
    fireEvent.click(screen.getByLabelText("Open notifications"));
    await waitFor(() => expect(screen.getByText("order.placed")).toBeInTheDocument());

    fireEvent.click(screen.getByLabelText("Dismiss notification: order.placed"));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/notification-events/evt-1/read",
        {},
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    await waitFor(() => expect(screen.queryByText("order.placed")).toBeNull());
    expect(screen.getByText("stock.low")).toBeInTheDocument();
    expect(screen.getByLabelText("1 unread notifications")).toBeInTheDocument();
  });

  it("mark all as read clears the list and the badge", async () => {
    render(<AdminNotificationsBell />);
    fireEvent.click(screen.getByLabelText("Open notifications"));
    await waitFor(() => expect(screen.getByText("order.placed")).toBeInTheDocument());

    fireEvent.click(screen.getByText("Mark all as read"));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/notification-events/read-all",
        {},
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    await waitFor(() => expect(screen.queryByText("order.placed")).toBeNull());
    expect(screen.queryByText("stock.low")).toBeNull();
    expect(screen.queryByLabelText(/unread notifications/)).toBeNull();
    expect(screen.getByText("No notification events yet.")).toBeInTheDocument();
  });
});
