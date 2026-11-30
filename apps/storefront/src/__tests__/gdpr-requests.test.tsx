import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getSlotRegistry, resetSlotRegistry } from "@/slots";
import { setCustomerAccessToken } from "@/services/customer";
import { GdprFooterLink, GdprRequestsAccount } from "@/plugins/gdpr-requests";
import { registerGdprRequests } from "@/plugins/gdpr-requests/register";

let fetchMock: ReturnType<typeof vi.fn>;

const REQUESTS_BODY = {
  success: true,
  data: [
    {
      id: "req-1",
      type: "export",
      state: "fulfilled",
      is_guest: false,
      submitted_at: "2026-11-29 10:00:00",
      sla_due_at: "2026-12-29 10:00:00",
      fulfilled_at: "2026-11-29 11:00:00",
      closed_at: null,
      blocked_reason: null,
      rejection_reason: null,
      download_available: true,
    },
    {
      id: "req-2",
      type: "erasure",
      state: "received",
      is_guest: false,
      submitted_at: "2026-11-29 12:00:00",
      sla_due_at: "2026-12-29 12:00:00",
      fulfilled_at: null,
      closed_at: null,
      blocked_reason: null,
      rejection_reason: null,
      download_available: false,
    },
  ],
};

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

function signIn() {
  setCustomerAccessToken("test-customer-token");
}

function signOut() {
  setCustomerAccessToken("");
}

beforeEach(() => {
  resetSlotRegistry();
  signOut();
  fetchMock = routeFetch({
    "/api/ext/siro/gdpr-requests/requests": () => jsonResponse(REQUESTS_BODY),
  });
  vi.stubGlobal("fetch", fetchMock);
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
  signOut();
});

describe("gdpr-requests storefront plugin", () => {
  it("registers my-account (100) and footer (105) under one extension id", () => {
    registerGdprRequests();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({ id: item.id, priority: item.priority }));
    expect(bySlot("my-account")).toEqual([{ id: "siro/gdpr-requests", priority: 100 }]);
    expect(bySlot("footer")).toEqual([{ id: "siro/gdpr-requests", priority: 105 }]);
  });

  it("renders nothing on my-account when signed out", () => {
    const { container } = render(<GdprRequestsAccount />);
    expect(container).toBeEmptyDOMElement();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("lists the signed-in shopper's requests with state and due date", async () => {
    signIn();
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    // "Download my data" / "Delete my account" also appear as <option>
    // labels, so assert on the list rows instead of getByText.
    expect(screen.getByTestId("gdpr-request-req-1")).toHaveTextContent("Download my data");
    expect(screen.getByTestId("gdpr-request-req-1")).toHaveTextContent("Fulfilled");
    expect(screen.getByTestId("gdpr-request-req-2")).toHaveTextContent("Delete my account");
    expect(screen.getByTestId("gdpr-request-req-2")).toHaveTextContent("Received");
    expect(fetchMock).toHaveBeenCalledWith(
      expect.stringContaining("/api/ext/siro/gdpr-requests/requests"),
      expect.objectContaining({ headers: expect.objectContaining({ Authorization: "Bearer test-customer-token" }) }),
    );
  });

  it("shows the erasure summary when erasure is selected", async () => {
    signIn();
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    expect(screen.queryByTestId("gdpr-erasure-summary")).not.toBeInTheDocument();
    fireEvent.change(screen.getByTestId("gdpr-request-type"), { target: { value: "erasure" } });
    expect(screen.getByTestId("gdpr-erasure-summary")).toBeInTheDocument();
    expect(screen.getByTestId("gdpr-erasure-summary")).toHaveTextContent("Gift credit");
  });

  it("shows the rectification field picker when rectification is selected", async () => {
    signIn();
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("gdpr-request-type"), { target: { value: "rectification" } });
    expect(screen.getByTestId("gdpr-rectification-field")).toBeInTheDocument();
    expect(screen.getByTestId("gdpr-rectification-value")).toBeInTheDocument();
  });

  it("submits a request with an Idempotency-Key and prepends it to the list", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": (url, init) => {
        if (init?.method === "POST") {
          return jsonResponse({
            success: true,
            data: {
              id: "req-3",
              type: "export",
              state: "received",
              is_guest: false,
              submitted_at: "2026-11-29 13:00:00",
              sla_due_at: "2026-12-29 13:00:00",
              download_available: false,
            },
          });
        }
        return jsonResponse(REQUESTS_BODY);
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    fireEvent.click(screen.getByTestId("gdpr-request-submit"));
    await waitFor(() => expect(screen.getByTestId("gdpr-request-req-3")).toBeInTheDocument());
    const postCall = fetchMock.mock.calls.find((call) => (call[1] as RequestInit | undefined)?.method === "POST");
    expect(postCall).toBeDefined();
    const headers = (postCall?.[1] as RequestInit)?.headers as Record<string, string>;
    expect(headers["Idempotency-Key"]).toMatch(/^gdpr-submit-/);
    expect(JSON.parse(String((postCall?.[1] as RequestInit)?.body ?? "{}"))).toEqual({ type: "export" });
  });

  it("offers download for a fulfilled export and cancel for an open request", async () => {
    signIn();
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    expect(screen.getByTestId("gdpr-download-req-1")).toBeInTheDocument();
    expect(screen.queryByTestId("gdpr-download-req-2")).not.toBeInTheDocument();
    expect(screen.getByTestId("gdpr-cancel-req-2")).toBeInTheDocument();
    expect(screen.queryByTestId("gdpr-cancel-req-1")).not.toBeInTheDocument();
  });

  it("cancels an open request", async () => {
    signIn();
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/requests": (url, init) => {
        if (url.includes("/req-2/cancel")) {
          return jsonResponse({
            success: true,
            data: { ...REQUESTS_BODY.data[1], state: "cancelled" },
          });
        }
        return jsonResponse(REQUESTS_BODY);
      },
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprRequestsAccount />);
    await waitFor(() => expect(screen.getByTestId("gdpr-request-list")).toBeInTheDocument());
    fireEvent.click(screen.getByTestId("gdpr-cancel-req-2"));
    await waitFor(() => expect(screen.getByText("Cancelled", { exact: false })).toBeInTheDocument());
  });

  it("footer link opens the guest modal without fetching anything", async () => {
    render(<GdprFooterLink />);
    expect(screen.getByTestId("gdpr-footer-open")).toBeInTheDocument();
    expect(screen.queryByTestId("gdpr-guest-modal")).not.toBeInTheDocument();
    fireEvent.click(screen.getByTestId("gdpr-footer-open"));
    expect(screen.getByTestId("gdpr-guest-modal")).toBeInTheDocument();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("guest modal submits by order number + email and offers a resend", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/gdpr-requests/public/requests": () =>
        jsonResponse({
          success: true,
          data: {
            id: "req-g1",
            type: "export",
            state: "identity_pending",
            is_guest: true,
            submitted_at: "2026-11-29 13:00:00",
            sla_due_at: "2026-12-29 13:00:00",
            download_available: false,
          },
        }),
      "/api/ext/siro/gdpr-requests/public/resend-verify": () =>
        jsonResponse({ success: true, data: { resent: true } }),
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<GdprFooterLink />);
    fireEvent.click(screen.getByTestId("gdpr-footer-open"));
    fireEvent.change(screen.getByTestId("gdpr-guest-order-number"), { target: { value: "ORD-G1" } });
    fireEvent.change(screen.getByTestId("gdpr-guest-email"), { target: { value: "guest@test.local" } });
    fireEvent.click(screen.getByTestId("gdpr-guest-submit"));
    await waitFor(() => expect(screen.getByTestId("gdpr-guest-submitted")).toBeInTheDocument());
    expect(screen.getByTestId("gdpr-guest-submitted")).toHaveTextContent("verification link");
    const submitCall = fetchMock.mock.calls.find((call) => String(call[0]).includes("/public/requests"));
    expect(submitCall).toBeDefined();
    expect(JSON.parse(String((submitCall?.[1] as RequestInit)?.body ?? "{}"))).toEqual({
      order_number: "ORD-G1",
      email: "guest@test.local",
      type: "export",
    });
    fireEvent.click(screen.getByTestId("gdpr-guest-resend"));
    await waitFor(() => expect(screen.getByText(/Verification email resent/)).toBeInTheDocument());
    const resendCall = fetchMock.mock.calls.find((call) => String(call[0]).includes("/public/resend-verify"));
    expect(resendCall).toBeDefined();
    expect(JSON.parse(String((resendCall?.[1] as RequestInit)?.body ?? "{}"))).toEqual({
      request_id: "req-g1",
      email: "guest@test.local",
    });
  });
});
