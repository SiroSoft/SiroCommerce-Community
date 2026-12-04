import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { setCustomerAccessToken } from "@/services/customer";
import { GdprFooterLink, GdprRequestsAccount } from "@/plugins/gdpr-requests";
import { confirmRequest, downloadMyExport, fetchMyRequests } from "@/plugins/gdpr-requests/api";

let fetchMock: ReturnType<typeof vi.fn>;

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function routeFetch(overrides: Record<string, (url: string, init?: RequestInit) => Response>) {
  return vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const url = String(input);
    for (const [suffix, handler] of Object.entries(overrides)) {
      if (url.includes(suffix)) return handler(url, init);
    }
    return jsonResponse({ success: true, data: {} });
  });
}

function requestRow(id: string, overrides: Record<string, unknown> = {}) {
  return {
    id,
    type: "export",
    state: "received",
    is_guest: false,
    submitted_at: "2026-11-29 10:00:00",
    sla_due_at: "2026-12-29 10:00:00",
    fulfilled_at: null,
    closed_at: null,
    blocked_reason: null,
    rejection_reason: null,
    download_available: false,
    ...overrides,
  };
}

function signIn() {
  setCustomerAccessToken("test-customer-token");
}

beforeEach(() => {
  setCustomerAccessToken("");
  fetchMock = routeFetch({
    "/api/ext/siro/gdpr-requests/requests": () => jsonResponse({ success: true, data: [] }),
  });
  vi.stubGlobal("fetch", fetchMock);
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  setCustomerAccessToken("");
});

describe("gdpr-requests coverage gaps", () => {
  it("labels every request state and type, including unknown and empty ones", async () => {
    const states = ["received", "identity_pending", "under_review", "approved", "fulfilling", "fulfilled", "closed", "rejected", "cancelled", "blocked", "expired", "mystery", ""];
    const rows = states.map((state, i) => requestRow(`req-${i}`, { state, type: i % 3 === 0 ? "export" : i % 3 === 1 ? "erasure" : "rectification" }));
    rows.push(requestRow("req-weird", { state: "received", type: "weird" }));
    rows.push(requestRow("req-empty", { state: "", type: "" }));
    rows.push(requestRow("req-blocked", { state: "blocked", blocked_reason: "Legal hold", rejection_reason: "Needs review", sla_due_at: "not-a-date" }));
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": () => jsonResponse({ success: true, data: rows }),
    });
    vi.stubGlobal("fetch", fetchMock);
    signIn();
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    const list = screen.getByTestId("gdpr-request-list").textContent ?? "";
    for (const label of ["Received", "Awaiting verification", "Under review", "Approved", "Fulfilling", "Fulfilled", "Closed", "Rejected", "Cancelled", "Blocked", "Expired", "mystery"]) {
      expect(list).toContain(label);
    }
    expect(list).toContain("Download my data");
    expect(list).toContain("Delete my account");
    expect(list).toContain("Correct my data");
    expect(list).toContain("weird");
    expect(screen.getByTestId("gdpr-request-req-blocked")).toHaveTextContent("Blocked: Legal hold");
    expect(screen.getByTestId("gdpr-request-req-blocked")).toHaveTextContent("Needs review");
    expect(screen.getByTestId("gdpr-request-req-blocked")).toHaveTextContent("not-a-date");
    expect(screen.getByTestId("gdpr-request-req-0")).toHaveTextContent("Dec 29, 2026");
  });

  it("shows the load error when the requests request fails", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": () => jsonResponse({ success: false }, 500),
    });
    vi.stubGlobal("fetch", fetchMock);
    signIn();
    render(<GdprRequestsAccount />);
    expect(await screen.findByRole("alert")).toHaveTextContent("Could not load your requests. Please refresh the page.");
  });

  it("submits a rectification with the chosen field and value", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": (url, init) => {
        if (init?.method === "POST") {
          return jsonResponse({ success: true, data: requestRow("req-3", { type: "rectification", state: "received" }) });
        }
        return jsonResponse({ success: true, data: [] });
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByText("No data requests yet.")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("gdpr-request-type"), { target: { value: "rectification" } });
    fireEvent.change(screen.getByTestId("gdpr-rectification-field"), { target: { value: "address.city" } });
    fireEvent.change(screen.getByTestId("gdpr-rectification-value"), { target: { value: "Hanoi" } });
    fireEvent.click(screen.getByTestId("gdpr-request-submit"));
    await waitFor(() => expect(screen.getByTestId("gdpr-request-req-3")).toBeInTheDocument());
    const postCall = fetchMock.mock.calls.find((call) => (call[1] as RequestInit | undefined)?.method === "POST");
    expect(JSON.parse(String((postCall?.[1] as RequestInit)?.body ?? "{}"))).toEqual({ type: "rectification", field: "address.city", value: "Hanoi" });
    expect(screen.getByTestId("gdpr-request-message")).toHaveTextContent("Request submitted. You can track it below.");
  });

  it("submits an erasure with the erasure message and the note", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": (url, init) => {
        if (init?.method === "POST") {
          return jsonResponse({ success: true, data: requestRow("req-3", { type: "erasure", state: "received" }) });
        }
        return jsonResponse({ success: true, data: [] });
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByText("No data requests yet.")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("gdpr-request-type"), { target: { value: "erasure" } });
    fireEvent.change(screen.getByTestId("gdpr-request-note"), { target: { value: "  Leaving the store  " } });
    fireEvent.click(screen.getByTestId("gdpr-request-submit"));
    await waitFor(() => expect(screen.getByTestId("gdpr-request-req-3")).toBeInTheDocument());
    const postCall = fetchMock.mock.calls.find((call) => (call[1] as RequestInit | undefined)?.method === "POST");
    expect(JSON.parse(String((postCall?.[1] as RequestInit)?.body ?? "{}"))).toEqual({ type: "erasure", note: "Leaving the store" });
    expect(screen.getByTestId("gdpr-request-message")).toHaveTextContent("Erasure request submitted. Our team reviews it before anything is deleted");
  });

  it("reports submit, cancel, confirm and download failures", async () => {
    signIn();
    fetchMock = routeFetch({
      "/download": () => jsonResponse({ success: false }, 500),
      "/api/ext/siro/gdpr-requests/requests": (url, init) => {
        if (init?.method === "POST") return jsonResponse({ success: false }, 500);
        return jsonResponse({
          success: true,
          data: [
            requestRow("req-1", { state: "fulfilled", download_available: true }),
            requestRow("req-2", { state: "received" }),
          ],
        });
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());

    fireEvent.click(screen.getByTestId("gdpr-request-submit"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Could not submit the request. Please try again.");

    fireEvent.click(screen.getByTestId("gdpr-cancel-req-2"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Could not cancel the request. Please try again.");

    fireEvent.click(screen.getByTestId("gdpr-confirm-req-1"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Could not confirm the request. Please try again.");

    fireEvent.click(screen.getByTestId("gdpr-download-req-1"));
    await waitFor(() =>
      expect(screen.getByRole("alert")).toHaveTextContent("Could not download the export. Please try again."),
    );
  });

  it("downloads the export through a temporary anchor", async () => {
    const createObjectURL = vi.fn(() => "blob:fake-export");
    const revokeObjectURL = vi.fn();
    Object.defineProperty(window.URL, "createObjectURL", { configurable: true, value: createObjectURL });
    Object.defineProperty(window.URL, "revokeObjectURL", { configurable: true, value: revokeObjectURL });
    const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(() => undefined);
    signIn();
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": (url) => {
        if (url.includes("/download")) {
          return new Response(JSON.stringify({ personal: true }), { status: 200, headers: { "Content-Type": "application/json" } });
        }
        return jsonResponse({ success: true, data: [requestRow("req-1", { state: "fulfilled", download_available: true })] });
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    fireEvent.click(screen.getByTestId("gdpr-download-req-1"));
    await waitFor(() => expect(createObjectURL).toHaveBeenCalled());
    expect(clickSpy).toHaveBeenCalled();
    expect(revokeObjectURL).toHaveBeenCalledWith("blob:fake-export");
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining("/api/ext/siro/gdpr-requests/requests/req-1/download"),
      expect.objectContaining({ headers: expect.objectContaining({ Authorization: "Bearer test-customer-token" }) }),
    );
  });

  it("confirms receipt of a fulfilled request", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": (url, init) => {
        if (url.includes("/req-1/confirm")) {
          return jsonResponse({ success: true, data: requestRow("req-1", { state: "closed" }) });
        }
        return jsonResponse({ success: true, data: [requestRow("req-1", { state: "fulfilled", download_available: true })] });
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    fireEvent.click(screen.getByTestId("gdpr-confirm-req-1"));
    await waitFor(() => expect(screen.getByTestId("gdpr-request-req-1")).toHaveTextContent("Closed"));
    expect(screen.queryByTestId("gdpr-confirm-req-1")).not.toBeInTheDocument();
  });

  it("guest modal reports a mismatch and switches request type", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/public/requests": () => jsonResponse({ success: false }, 404),
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprFooterLink />);
    fireEvent.click(screen.getByTestId("gdpr-footer-open"));
    fireEvent.change(screen.getByTestId("gdpr-guest-order-number"), { target: { value: "SO-404" } });
    fireEvent.change(screen.getByTestId("gdpr-guest-email"), { target: { value: "ghost@example.com" } });
    fireEvent.change(screen.getByTestId("gdpr-guest-type"), { target: { value: "erasure" } });
    fireEvent.click(screen.getByTestId("gdpr-guest-submit"));
    expect(await screen.findByRole("alert")).toHaveTextContent("No order matches that number and email. Please check both and try again.");
    const postCall = fetchMock.mock.calls.find((call) => (call[1] as RequestInit | undefined)?.method === "POST");
    expect(JSON.parse(String((postCall?.[1] as RequestInit)?.body ?? "{}"))).toEqual({ order_number: "SO-404", email: "ghost@example.com", type: "erasure" });
  });

  it("guest modal reports a failed resend and resets on close", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/public/requests": () =>
        jsonResponse({ success: true, data: requestRow("req-g1", { type: "export", state: "identity_pending", is_guest: true }) }),
      "/api/ext/siro/gdpr-requests/public/resend-verify": () => jsonResponse({ success: false }, 429),
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprFooterLink />);
    fireEvent.click(screen.getByTestId("gdpr-footer-open"));
    fireEvent.change(screen.getByTestId("gdpr-guest-order-number"), { target: { value: "SO-1" } });
    fireEvent.change(screen.getByTestId("gdpr-guest-email"), { target: { value: "buyer@example.com" } });
    fireEvent.click(screen.getByTestId("gdpr-guest-submit"));
    await waitFor(() => expect(screen.getByTestId("gdpr-guest-submitted")).toBeInTheDocument());
    fireEvent.click(screen.getByTestId("gdpr-guest-resend"));
    expect(await screen.findByText("Could not resend yet — please wait a minute and try again.")).toBeInTheDocument();
    fireEvent.click(screen.getByText("Close", { selector: ".sf-gdpr-close" }));
    expect(screen.queryByTestId("gdpr-guest-modal")).not.toBeInTheDocument();
    // Reopening shows a fresh form, not the submitted state.
    fireEvent.click(screen.getByTestId("gdpr-footer-open"));
    expect(screen.getByTestId("gdpr-guest-form")).toBeInTheDocument();
    expect(screen.queryByTestId("gdpr-guest-submitted")).not.toBeInTheDocument();
  });
});

describe("gdpr-requests api errors", () => {
  it("throws when a request fails with a non-OK status", async () => {
    setCustomerAccessToken("test-customer-token");
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 500)));
    await expect(fetchMyRequests()).rejects.toThrow("GDPR request failed: 500");
  });

  it("throws when the confirm payload has no request", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: {} })));
    await expect(confirmRequest("req-1")).rejects.toThrow("GDPR request could not be confirmed");
  });

  it("throws when the export download fails", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false }, 500)));
    await expect(downloadMyExport("req-1")).rejects.toThrow("GDPR download failed: 500");
  });

  it("returns an empty list when signed out without fetching", async () => {
    const fetchSpy = vi.fn(async () => jsonResponse({ success: true, data: [] }));
    vi.stubGlobal("fetch", fetchSpy);
    setCustomerAccessToken("");
    await expect(fetchMyRequests()).resolves.toEqual([]);
    expect(fetchSpy).not.toHaveBeenCalled();
  });
});
