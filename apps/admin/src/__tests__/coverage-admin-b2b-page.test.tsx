import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import B2bPage from "@/app/(dashboard)/b2b/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));
vi.mock("next/link", () => ({
  default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => (
    <a href={href} {...props}>
      {children}
    </a>
  ),
}));

const body = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });
const ok = body;

function renderB2b() {
  return render(
    <I18nProvider>
      <B2bPage />
    </I18nProvider>,
  );
}

function goToTab(name: string) {
  fireEvent.click(screen.getByRole("tab", { name }));
}

beforeEach(() => {
  vi.clearAllMocks();
  vi.spyOn(window, "confirm").mockReturnValue(true);
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/vendors") return ok([{ id: "vendor-1", name: "Acme Supply", status: "active" }]);
    if (path === "/api/v2/admin/vendors/v-1") return ok({ id: "v-1", name: "Vendor One", status: "active" });
    if (path === "/api/v2/admin/commissions/com-1") return ok({ id: "com-1", vendor_id: "vendor-1", gross_minor: 5000, rate_bps: 1000, currency: "USD" });
    if (path === "/api/v2/admin/payouts/pay-1") return ok({ id: "pay-1", vendor_id: "vendor-1", amount_minor: 2500, currency: "USD", state: "eligible" });
    if (path === "/api/v2/b2b/quotes/q-1") return ok({ id: "q-1", state: "draft", lines: [] });
    return ok({});
  });
  apiMock.post.mockResolvedValue(ok({ id: "created-1" }));
  apiMock.put.mockResolvedValue(ok({ id: "terms-1" }));
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  useAuthStore.setState({ user: null, isAuthenticated: false, isLoading: false });
});

describe("b2b accounts remaining inputs", () => {
  it("fills credit currency and terms when creating a credit account", async () => {
    renderB2b();
    fireEvent.change(screen.getByLabelText("Organization ID"), { target: { value: "c-1" } });
    fireEvent.change(screen.getByLabelText("Credit limit in minor units"), { target: { value: "100000" } });
    fireEvent.change(screen.getByLabelText("Currency", { selector: "#credit-currency" }), { target: { value: "EUR" } });
    fireEvent.change(screen.getByLabelText("Payment terms (days)", { selector: "#credit-terms" }), { target: { value: "60" } });
    fireEvent.click(screen.getByRole("button", { name: "Create credit account" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/admin/b2b/companies/c-1/credit-account",
        { limit_minor: 100000, currency: "EUR", payment_terms_days: 60 },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("fills price-list currency and tier qty when saving a price tier", async () => {
    renderB2b();
    fireEvent.change(screen.getByLabelText("Organization ID"), { target: { value: "c-1" } });
    fireEvent.change(screen.getByLabelText("Price list code"), { target: { value: "ENT-EUR" } });
    fireEvent.change(screen.getByLabelText("Currency", { selector: "#price-list-currency" }), { target: { value: "EUR" } });
    fireEvent.click(screen.getByRole("button", { name: "Create price list" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/admin/b2b/companies/c-1/price-lists",
        { code: "ENT-EUR", currency: "EUR" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    const tierButton = screen.getByRole("button", { name: "Save price tier" });
    fireEvent.change(screen.getByLabelText("Price list ID (for tier)"), { target: { value: "pl-1" } });
    fireEvent.change(screen.getByLabelText("Variant ID", { selector: "#tier-variant" }), { target: { value: "v-1" } });
    fireEvent.change(screen.getByLabelText("Minimum qty", { selector: "#tier-qty" }), { target: { value: "5" } });
    fireEvent.change(screen.getByLabelText("Unit price (minor)", { selector: "#tier-price" }), { target: { value: "999" } });
    await waitFor(() => expect(tierButton).not.toBeDisabled());
    fireEvent.click(tierButton);
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/admin/b2b/price-lists/pl-1/tiers",
        { variant_id: "v-1", minimum_qty: 5, unit_price_minor: 999 },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("fills commercial terms inputs when saving terms", async () => {
    renderB2b();
    fireEvent.change(screen.getByLabelText("Organization ID"), { target: { value: "c-1" } });
    fireEvent.change(screen.getByLabelText("Min order (minor)", { selector: "#terms-min-order" }), { target: { value: "1000" } });
    fireEvent.change(screen.getByLabelText("Credit limit (minor)", { selector: "#terms-credit" }), { target: { value: "2000" } });
    fireEvent.change(screen.getByLabelText("Payment terms (days)", { selector: "#terms-days" }), { target: { value: "45" } });
    fireEvent.change(screen.getByLabelText("Currency", { selector: "#terms-currency" }), { target: { value: "EUR" } });
    fireEvent.click(screen.getByRole("button", { name: "Save commercial terms" }));
    await waitFor(() =>
      expect(apiMock.put).toHaveBeenCalledWith(
        "/api/admin/b2b/companies/c-1/terms",
        { minimum_order_minor: 1000, credit_limit_minor: 2000, payment_terms_days: 45, currency: "EUR" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("adds a catalog item from the catalog-variant input", async () => {
    renderB2b();
    fireEvent.change(screen.getByLabelText("Organization ID"), { target: { value: "c-1" } });
    fireEvent.change(screen.getByLabelText("Catalog code"), { target: { value: "ENT" } });
    fireEvent.change(screen.getByLabelText("Catalog item variant ID", { selector: "#catalog-variant" }), { target: { value: "v-9" } });
    fireEvent.click(screen.getByRole("button", { name: "Add catalog item" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/admin/b2b/companies/c-1/catalogs/ENT/items",
        { variant_id: "v-9" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("shows the accounts error state and retries", async () => {
    renderB2b();
    fireEvent.change(screen.getByLabelText("Organization name"), { target: { value: "Acme" } });
    apiMock.post.mockRejectedValueOnce(new Error("create failed"));
    fireEvent.click(screen.getByRole("button", { name: "Create organization" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });
});

describe("b2b quotes remaining flows", () => {
  it("creates a bulk quote from quoted CSV fields", async () => {
    renderB2b();
    goToTab("Quotes");
    fireEvent.change(screen.getByLabelText("Organization ID"), { target: { value: "c-1" } });
    fireEvent.change(screen.getByLabelText(/Bulk quote CSV/), { target: { value: "variant_id,qty\n\"a\"\"b\",3\n\"v,1\",2" } });
    fireEvent.click(screen.getByRole("button", { name: "Create bulk quote" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/b2b/companies/c-1/quotes",
        {
          currency: "USD",
          lines: [
            { variant_id: 'a"b', qty: 3 },
            { variant_id: "v,1", qty: 2 },
          ],
        },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    expect(await screen.findByText("Bulk quote created (2 lines).")).toBeVisible();
  });

  it("creates a quote request with no lines", async () => {
    renderB2b();
    goToTab("Quotes");
    fireEvent.change(screen.getByLabelText("Organization ID"), { target: { value: "c-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Create quote request" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/b2b/companies/c-1/quotes",
        { currency: "USD", lines: [] },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    expect(await screen.findByText("Quote request created.")).toBeVisible();
  });

  it("shows the quotes error state and retries", async () => {
    renderB2b();
    goToTab("Quotes");
    fireEvent.change(screen.getByLabelText("Quote ID"), { target: { value: "q-1" } });
    apiMock.get.mockRejectedValueOnce(new Error("quote down"));
    fireEvent.click(screen.getByRole("button", { name: "Refresh quote" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });
});

describe("b2b vendors remaining flows", () => {
  it("loads a vendor and updates its status and catalog", async () => {
    renderB2b();
    goToTab("Vendors");
    expect(await screen.findByText("Acme Supply")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Vendor ID", { selector: "#vendor-id" }), { target: { value: "v-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Load vendor" }));
    expect(await screen.findByText(/"name": "Vendor One"/)).toBeVisible();
    fireEvent.change(screen.getByLabelText("Vendor status"), { target: { value: "suspended" } });
    const statusButton = screen.getByRole("button", { name: "Update status" });
    await waitFor(() => expect(statusButton).not.toBeDisabled());
    fireEvent.click(statusButton);
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/vendors/v-1/status",
        { status: "suspended" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    const catalogButton = screen.getByRole("button", { name: "Assign catalog ownership" });
    fireEvent.change(screen.getByLabelText("Catalog product ID"), { target: { value: "prod-1" } });
    fireEvent.change(screen.getByLabelText("Catalog visibility"), { target: { value: "hidden" } });
    await waitFor(() => expect(catalogButton).not.toBeDisabled());
    fireEvent.click(catalogButton);
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/vendors/v-1/catalog",
        { product_id: "prod-1", visibility: "hidden" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("posts a commission with a custom currency and loads the entry", async () => {
    renderB2b();
    goToTab("Vendors");
    expect(await screen.findByText("Acme Supply")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Vendor ID", { selector: "#commission-vendor" }), { target: { value: "vendor-1" } });
    fireEvent.change(screen.getByLabelText("Gross (minor)"), { target: { value: "5000" } });
    fireEvent.change(screen.getByLabelText("Rate (bps)"), { target: { value: "1000" } });
    fireEvent.change(screen.getByLabelText("Currency", { selector: "#commission-currency" }), { target: { value: "EUR" } });
    fireEvent.click(screen.getByRole("button", { name: "Post commission entry" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/commissions",
        { vendor_id: "vendor-1", gross_minor: 5000, rate_bps: 1000, currency: "EUR" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    const loadButton = screen.getByRole("button", { name: "Load entry" });
    fireEvent.change(screen.getByLabelText("Commission entry ID"), { target: { value: "com-1" } });
    await waitFor(() => expect(loadButton).not.toBeDisabled());
    fireEvent.click(loadButton);
    expect(await screen.findByText(/"id": "com-1"/)).toBeVisible();
  });

  it("creates a payout with a custom currency, loads it and transitions state", async () => {
    renderB2b();
    goToTab("Vendors");
    expect(await screen.findByText("Acme Supply")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Vendor ID", { selector: "#payout-vendor" }), { target: { value: "vendor-1" } });
    fireEvent.change(screen.getByLabelText("Amount (minor)"), { target: { value: "2500" } });
    fireEvent.change(screen.getByLabelText("Currency", { selector: "#payout-currency" }), { target: { value: "EUR" } });
    fireEvent.click(screen.getByRole("button", { name: "Create payout" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/payouts",
        { vendor_id: "vendor-1", amount_minor: 2500, currency: "EUR" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    const loadButton = screen.getByRole("button", { name: "Load payout" });
    fireEvent.change(screen.getByLabelText("Payout ID"), { target: { value: "pay-1" } });
    await waitFor(() => expect(loadButton).not.toBeDisabled());
    fireEvent.click(loadButton);
    expect(await screen.findByText(/"id": "pay-1"/)).toBeVisible();
    const transitionButton = screen.getByRole("button", { name: "Transition payout" });
    await waitFor(() => expect(transitionButton).not.toBeDisabled());
    fireEvent.change(screen.getByLabelText("Payout state"), { target: { value: "held" } });
    fireEvent.click(transitionButton);
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/payouts/pay-1/transition",
        { state: "held" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("exports vendors as CSV", async () => {
    const createObjectURL = vi.fn((_blob: Blob) => "blob:vendors");
    const revokeObjectURL = vi.fn();
    const originalCreate = URL.createObjectURL;
    const originalRevoke = URL.revokeObjectURL;
    Object.defineProperty(URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
    // Assigned by the click spy below; the definite-assignment assertion keeps
    // the declared union type (an initializer would narrow it to null, since
    // TS cannot see assignments made inside the spy callback).
    let clickedLink!: HTMLAnchorElement | null;
    const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      clickedLink = this;
    });
    try {
      renderB2b();
      goToTab("Vendors");
      expect(await screen.findByText("Acme Supply")).toBeVisible();
      fireEvent.click(screen.getByRole("button", { name: "Export CSV" }));
      await waitFor(() => expect(createObjectURL).toHaveBeenCalled());
      const blob = createObjectURL.mock.calls[0][0] as Blob;
      expect(blob.type).toBe("text/csv;charset=utf-8");
      expect(await blob.text()).toContain("Acme Supply");
      if (!clickedLink) throw new Error("expected the vendors CSV download link to be clicked");
      expect(clickedLink.download).toBe("vendors.csv");
      expect(revokeObjectURL).toHaveBeenCalledWith("blob:vendors");
    } finally {
      clickSpy.mockRestore();
      Object.defineProperty(URL, "createObjectURL", { configurable: true, value: originalCreate });
      Object.defineProperty(URL, "revokeObjectURL", { configurable: true, value: originalRevoke });
    }
  });

  it("shows the vendors error state and retries", async () => {
    renderB2b();
    goToTab("Vendors");
    expect(await screen.findByText("Acme Supply")).toBeVisible();
    fireEvent.change(screen.getByLabelText("Vendor ID", { selector: "#vendor-id" }), { target: { value: "v-1" } });
    apiMock.get.mockRejectedValueOnce(new Error("vendor down"));
    fireEvent.click(screen.getByRole("button", { name: "Load vendor" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });
});

describe("b2b orders remaining flows", () => {
  it("creates a PO for a different company id than the orders card", async () => {
    renderB2b();
    goToTab("Orders");
    const companyInputs = screen.getAllByPlaceholderText("company id");
    fireEvent.change(companyInputs[0], { target: { value: "c-1" } });
    // A different value than the orders card so the PO input's onChange fires.
    fireEvent.change(companyInputs[1], { target: { value: "c-9" } });
    fireEvent.change(screen.getByPlaceholderText("PO-2026-001"), { target: { value: "PO-9" } });
    fireEvent.change(screen.getByPlaceholderText("100000"), { target: { value: "1000" } });
    fireEvent.click(screen.getByRole("button", { name: "Create PO" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/b2b/companies/c-9/purchase-orders",
        { po_number: "PO-9", total_minor: 1000 },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("shows the orders error state and retries", async () => {
    renderB2b();
    goToTab("Orders");
    fireEvent.change(screen.getByPlaceholderText("order id"), { target: { value: "o-1" } });
    apiMock.post.mockRejectedValueOnce(new Error("approve failed"));
    fireEvent.click(screen.getByRole("button", { name: "Approve" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });
});
