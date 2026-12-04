import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import ParityPage from "@/app/(dashboard)/parity/page";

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

function renderParity() {
  return render(
    <I18nProvider>
      <ParityPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockResolvedValue(body({ ok: true }));
  apiMock.post.mockResolvedValue(body({ ok: true }));
  apiMock.put.mockResolvedValue(body({ ok: true }));
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe("parity jobs", () => {
  it("enqueues jobs, fetches a job and runs a job action", async () => {
    renderParity();
    fireEvent.change(screen.getByPlaceholderText("job id"), { target: { value: "job-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Get job" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/jobs/job-1"));
    expect(await screen.findByText(/"ok": true/)).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Action" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/jobs/job-1/retry",
        {},
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    fireEvent.click(screen.getByRole("button", { name: "Enqueue job" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/jobs",
        { type: "reindex", payload: { force: false } },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("rejects an invalid job payload as JSON before calling the API", async () => {
    renderParity();
    fireEvent.change(screen.getByDisplayValue('{"force":false}'), { target: { value: "not-json" } });
    fireEvent.click(screen.getByRole("button", { name: "Enqueue job" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    expect(apiMock.post).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });
});

describe("parity audit and sellers", () => {
  it("loads audit logs, exports audit, loads notification events and seller orders", async () => {
    renderParity();
    fireEvent.click(screen.getByRole("button", { name: "Load audit logs" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/audit-logs", { params: { per_page: 5 } }));
    fireEvent.click(screen.getByRole("button", { name: "Export audit" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/audit-logs/export", { params: { format: "csv" } }));
    fireEvent.click(screen.getByRole("button", { name: "Notification events" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/notification-events", { params: { per_page: 5 } }));
    fireEvent.click(screen.getByRole("button", { name: "Seller orders" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/seller-orders", { params: { per_page: 5 } }));
  });
});

describe("parity seo and redirects", () => {
  function seoIdInput() {
    const boxes = screen.getAllByRole("textbox") as HTMLInputElement[];
    const found = boxes.find((el) => el.tagName === "INPUT" && el.value === "" && !el.placeholder);
    expect(found).toBeDefined();
    return found as HTMLInputElement;
  }

  it("checks SEO health, gets, schemas, puts and creates redirects", async () => {
    renderParity();
    fireEvent.click(screen.getByRole("button", { name: "SEO health" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/seo/health"));
    fireEvent.change(seoIdInput(), { target: { value: "seo-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Get" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/seo/product/seo-1"));
    fireEvent.click(screen.getByRole("button", { name: "Schema" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/seo/product/seo-1/schema"));
    fireEvent.click(screen.getByRole("button", { name: "PUT SEO" }));
    await waitFor(() =>
      expect(apiMock.put).toHaveBeenCalledWith(
        "/api/admin/seo/product/seo-1",
        { title: "Test SEO" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    fireEvent.click(screen.getByRole("button", { name: "Create redirect" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/admin/redirects",
        { source: "/old", target: "/new" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("rejects an invalid SEO PUT body as JSON before calling the API", async () => {
    renderParity();
    fireEvent.change(seoIdInput(), { target: { value: "seo-1" } });
    fireEvent.change(screen.getByDisplayValue('{"title":"Test SEO"}'), { target: { value: "bad json" } });
    fireEvent.click(screen.getByRole("button", { name: "PUT SEO" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    expect(apiMock.put).not.toHaveBeenCalled();
  });
});

describe("parity analytics and smart", () => {
  it("loads funnel, events, export, smart endpoints and the direct operations list", async () => {
    renderParity();
    fireEvent.click(screen.getByRole("button", { name: "Funnel" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/analytics/funnel", { params: {} }));
    fireEvent.click(screen.getByRole("button", { name: "Events" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/analytics/events", { params: { per_page: 5 } }));
    fireEvent.click(screen.getByRole("button", { name: "Export" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/analytics/export", { params: { format: "csv" } }));
    fireEvent.click(screen.getByRole("button", { name: "Smart inventory" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/smart/inventory", { params: {} }));
    fireEvent.click(screen.getByRole("button", { name: "Smart conversion" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/smart/conversion", { params: {} }));
    fireEvent.click(screen.getByRole("button", { name: "Setup guide" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/admin/smart/setup-guide"));
    fireEvent.click(screen.getByRole("button", { name: "Operations list (direct)" }));
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith("/api/v2/admin/operations", { params: { per_page: 3 } }));
  });
});

describe("parity erp", () => {
  it("evaluates the loyalty tier and renews a subscription", async () => {
    renderParity();
    fireEvent.click(screen.getByRole("button", { name: "Evaluate tier" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/erp/loyalty-evaluate",
        { customer_id: "cust-1", order_id: "order-1", order_total_minor: 50000 },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
    fireEvent.change(screen.getByPlaceholderText("sub id"), { target: { value: "sub-1" } });
    fireEvent.click(screen.getByRole("button", { name: "Renew via ERP" }));
    await waitFor(() =>
      expect(apiMock.post).toHaveBeenCalledWith(
        "/api/v2/admin/erp/subscriptions/sub-1/renew",
        { period: "2026-10" },
        expect.objectContaining({ idempotencyKey: expect.any(String) }),
      ),
    );
  });

  it("shows the error state and retries after a failed run", async () => {
    renderParity();
    apiMock.get.mockRejectedValueOnce(new Error("seo down"));
    fireEvent.click(screen.getByRole("button", { name: "SEO health" }));
    expect(await screen.findByText("Something went wrong")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(screen.queryByText("Something went wrong")).toBeNull());
  });
});
