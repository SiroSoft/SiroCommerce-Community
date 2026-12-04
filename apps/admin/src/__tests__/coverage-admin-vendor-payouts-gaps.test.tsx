import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }));
const fetchWithAuthMock = vi.hoisted(() => vi.fn());
vi.mock("@/services/api", () => ({
  default: apiMock,
  fetchWithAuth: fetchWithAuthMock,
  scopeCoordinator: { value: null },
}));

import { VendorPayoutsDialog } from "@/modules/vendors/components/vendor-payouts-dialog";
import type { Vendor } from "@/services/vendors.service";

const vendor: Vendor = {
  id: "v-1",
  name: "North Loom",
  slug: "north-loom",
  status: "active",
  commission_bps: 500,
};

const ledger = {
  vendor_id: "v-1",
  entries: [{
    id: "l-1", vendor_id: "v-1", type: "sale", gross_minor: 2000, commission_minor: 100,
    net_minor: 1900, currency: "VND", state: "available", created_at: "2026-11-20T10:00:00Z",
  }],
  totals: { gross: 2000, commission: 100, net: 1900, pending: 0, available: 1900, paid: 0 },
};

const payout = {
  id: "p-1", vendor_id: "v-1", amount_minor: 1900, currency: "VND", state: "pending",
  period_start: "2026-11-01 00:00:00", period_end: "2026-11-21 23:59:59", entries_count: 1,
  created_at: "2026-11-21T10:00:00Z", paid_at: null, cancelled_at: null,
};

function renderDialog() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <VendorPayoutsDialog open vendor={vendor} onOpenChange={() => undefined} />
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockImplementation((path: string) => {
    if (path.endsWith("/ledger")) return Promise.resolve({ data: { data: ledger } });
    if (path.endsWith("/payouts")) return Promise.resolve({ data: { data: [payout] } });
    return Promise.resolve({ data: { data: [] } });
  });
  apiMock.post.mockResolvedValue({ data: { data: { matched: 1, unmatched: 0, errors: [] } } });
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("vendor payouts dialog gaps", () => {
  it("reconciles payouts from an uploaded bank CSV", async () => {
    renderDialog();
    expect(await screen.findByText("Payout history")).toBeVisible();
    const file = new File(["payout_id,amount\np-1,1900\n"], "bank.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText("Reconcile vendor payouts CSV"), { target: { files: [file] } });
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/admin/vendor-payouts/reconcile",
      expect.objectContaining({ csv: "payout_id,amount\np-1,1900\n" }),
      expect.objectContaining({ idempotencyKey: expect.any(String) }),
    ));
  });

  it("cancels the mark-paid confirmation without marking paid", async () => {
    renderDialog();
    expect(await screen.findByText("Payout history")).toBeVisible();
    fireEvent.click(await screen.findByRole("button", { name: "Mark payout p-1 paid" }));
    const dialog = await screen.findByRole("dialog", { name: "Mark payout paid?" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Mark payout paid?" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalled();
  });
});
