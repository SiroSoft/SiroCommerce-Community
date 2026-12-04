import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock("@/services/api", () => ({ default: apiMock }));
vi.mock("@/services/merchant.service", () => ({ idempotencyKey: () => "idem" }));

import { BookingSlotsManager } from "@/modules/products/components/booking-slots-manager";

const variants = [
  { id: "v-1", sku: "SKU-1", price_minor: 5000 },
  { id: "v-2", sku: "SKU-2", price_minor: 7000 },
];
const slots = [
  { id: "s-1", variant_id: "v-1", starts_at: "2026-12-01T09:00:00Z", ends_at: "2026-12-01T10:00:00Z", capacity: 10, price_minor: 5000, currency: "VND" },
];

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockImplementation((path: string) => {
    if (path.endsWith("/variants")) return Promise.resolve({ data: { data: variants } });
    if (path.endsWith("/booking-slots")) return Promise.resolve({ data: { data: slots } });
    return Promise.resolve({ data: {} });
  });
  apiMock.post.mockResolvedValue({ data: { data: { id: "s-new" } } });
});

afterEach(() => {
  cleanup();
});

describe("booking slots gaps", () => {
  it("counts a rejected bulk line as failed and keeps importing the rest", async () => {
    render(<BookingSlotsManager productId={1} />);
    await screen.findByText(/SKU-1/);
    fireEvent.change(screen.getByPlaceholderText(/2026-10-06T09:00/), {
      target: { value: "2026-12-06T09:00,2026-12-06T10:00,6,1000\n2026-12-06T10:00,2026-12-06T11:00,8" },
    });
    apiMock.post.mockRejectedValueOnce(new Error("slot down"));
    await waitFor(() => expect(screen.getByRole("button", { name: "Import CSV" })).toBeEnabled());
    fireEvent.click(screen.getByRole("button", { name: "Import CSV" }));
    expect(await screen.findByText("Bulk: 1 created, 1 failed")).toBeTruthy();
    expect(apiMock.post).toHaveBeenCalledTimes(2);
  });
});
