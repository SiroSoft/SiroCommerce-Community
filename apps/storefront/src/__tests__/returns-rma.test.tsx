import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { getSlotRegistry, resetSlotRegistry } from "@/slots";
import { ReturnsRmaAccount, ReturnsRmaFooterLink } from "@/plugins/returns-rma";
import { registerReturnsRma } from "@/plugins/returns-rma/register";

let fetchMock: ReturnType<typeof vi.fn>;

const SETTINGS_BODY = {
  success: true,
  data: {
    enabled: true,
    return_window_days: 30,
    instructions: "",
    reasons: ["damaged", "wrong-item", "size", "change-of-mind", "other"],
  },
};

const CREATED_BODY = {
  success: true,
  data: {
    rma_code: "RMA-ABC234XYZ9",
    order_number: "ORD-1001",
    reason: "damaged",
    items: [{ name: "Blue shirt", qty: 1 }],
    state: "requested",
    rejection_reason: null,
    admin_note: null,
    created_at: "2026-12-06 10:00:00",
    updated_at: "2026-12-06 10:00:00",
    instructions: "",
    return_window_days: 30,
  },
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

beforeEach(() => {
  resetSlotRegistry();
  fetchMock = routeFetch({
    "/api/ext/siro/returns-rma/public/requests": () => jsonResponse(CREATED_BODY, 201),
    "/api/ext/siro/returns-rma/public/status": () => jsonResponse(CREATED_BODY),
    "/api/ext/siro/returns-rma/public": () => jsonResponse(SETTINGS_BODY),
  });
  vi.stubGlobal("fetch", fetchMock);
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("returns-rma storefront plugin", () => {
  it("registers my-account (110) and footer (115) under one extension id", () => {
    registerReturnsRma();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("my-account")).toEqual([{ id: "siro/returns-rma", priority: 110 }]);
    expect(bySlot("footer")).toEqual([{ id: "siro/returns-rma", priority: 115 }]);
  });

  it("renders the create form with localised reasons and the return window", async () => {
    render(<ReturnsRmaAccount />);
    await waitFor(() => expect(screen.getByTestId("returns-rma-form")).toBeInTheDocument());
    expect(screen.getByText("Returns & exchanges")).toBeInTheDocument();
    expect(
      screen.getByText("Returns are accepted within 30 days of ordering."),
    ).toBeInTheDocument();
    const reasonSelect = screen.getByTestId("returns-rma-reason");
    expect(reasonSelect).toHaveTextContent("Arrived damaged");
    expect(reasonSelect).toHaveTextContent("Wrong item sent");
    expect(reasonSelect).toHaveTextContent("Wrong size / fit");
    expect(reasonSelect).toHaveTextContent("Changed my mind");
  });

  it("submits order number + email and shows the RMA code with default instructions", async () => {
    render(<ReturnsRmaAccount />);
    await waitFor(() => expect(screen.getByTestId("returns-rma-form")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("returns-rma-order-number"), {
      target: { value: "ORD-1001" },
    });
    fireEvent.change(screen.getByTestId("returns-rma-email"), {
      target: { value: "guest@example.com" },
    });
    fireEvent.change(screen.getByTestId("returns-rma-items"), {
      target: { value: "Blue shirt" },
    });
    fireEvent.click(screen.getByTestId("returns-rma-submit"));
    await waitFor(() => expect(screen.getByTestId("returns-rma-created")).toBeInTheDocument());
    expect(screen.getByTestId("returns-rma-created")).toHaveTextContent("RMA-ABC234XYZ9");
    expect(screen.getByTestId("returns-rma-created")).toHaveTextContent(
      "Pack the items securely",
    );
    const createCall = fetchMock.mock.calls.find(([url]) =>
      String(url).includes("/public/requests"),
    );
    expect(createCall).toBeDefined();
    const init = createCall?.[1] as RequestInit;
    expect(JSON.parse(String(init.body))).toMatchObject({
      order_number: "ORD-1001",
      email: "guest@example.com",
      reason: "damaged",
      items: "Blue shirt",
    });
    expect(init.headers).toMatchObject({
      "Idempotency-Key": expect.stringContaining("rma-create-"),
    });
    // The lookup form is prefilled with the new code + email.
    expect(screen.getByTestId("returns-rma-lookup-code")).toHaveValue("RMA-ABC234XYZ9");
    expect(screen.getByTestId("returns-rma-lookup-email")).toHaveValue("guest@example.com");
  });

  it("shows the localised failure when the order/email pair does not match", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/returns-rma/public/requests": () =>
        jsonResponse({ success: false, message: "No order matches that number and email" }, 422),
      "/api/ext/siro/returns-rma/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<ReturnsRmaAccount />);
    await waitFor(() => expect(screen.getByTestId("returns-rma-form")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("returns-rma-order-number"), {
      target: { value: "ORD-9999" },
    });
    fireEvent.change(screen.getByTestId("returns-rma-email"), {
      target: { value: "guest@example.com" },
    });
    fireEvent.change(screen.getByTestId("returns-rma-items"), {
      target: { value: "Blue shirt" },
    });
    fireEvent.click(screen.getByTestId("returns-rma-submit"));
    await waitFor(() => expect(screen.getByRole("alert")).toBeInTheDocument());
    expect(screen.getByRole("alert")).toHaveTextContent("Could not submit the request");
    expect(screen.queryByTestId("returns-rma-created")).not.toBeInTheDocument();
  });

  it("looks up status by RMA code + email and renders the state", async () => {
    render(<ReturnsRmaAccount />);
    await waitFor(() => expect(screen.getByTestId("returns-rma-lookup-form")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("returns-rma-lookup-code"), {
      target: { value: "RMA-ABC234XYZ9" },
    });
    fireEvent.change(screen.getByTestId("returns-rma-lookup-email"), {
      target: { value: "guest@example.com" },
    });
    fireEvent.click(screen.getByTestId("returns-rma-lookup-submit"));
    await waitFor(() => expect(screen.getByTestId("returns-rma-status")).toBeInTheDocument());
    expect(screen.getByTestId("returns-rma-status")).toHaveTextContent("RMA-ABC234XYZ9");
    expect(screen.getByTestId("returns-rma-status")).toHaveTextContent("Requested");
    expect(screen.getByTestId("returns-rma-status-items")).toHaveTextContent("Blue shirt");
  });

  it("shows the generic not-found message on a lookup mismatch", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/returns-rma/public/status": () =>
        jsonResponse({ success: false, message: "Return request not found" }, 404),
      "/api/ext/siro/returns-rma/public": () => jsonResponse(SETTINGS_BODY),
    });
    vi.stubGlobal("fetch", fetchMock);
    render(<ReturnsRmaAccount />);
    await waitFor(() => expect(screen.getByTestId("returns-rma-lookup-form")).toBeInTheDocument());
    fireEvent.change(screen.getByTestId("returns-rma-lookup-code"), {
      target: { value: "RMA-XXXXXXXXXX" },
    });
    fireEvent.change(screen.getByTestId("returns-rma-lookup-email"), {
      target: { value: "guest@example.com" },
    });
    fireEvent.click(screen.getByTestId("returns-rma-lookup-submit"));
    await waitFor(() => expect(screen.getByRole("alert")).toBeInTheDocument());
    expect(screen.getByRole("alert")).toHaveTextContent(
      "No return request matches that code and email",
    );
  });

  it("renders nothing when the plugin is disabled for the scope", async () => {
    fetchMock = routeFetch({
      "/api/ext/siro/returns-rma/public": () =>
        jsonResponse({
          success: true,
          data: { enabled: false, return_window_days: 30, instructions: "", reasons: [] },
        }),
    });
    vi.stubGlobal("fetch", fetchMock);
    const { container } = render(<ReturnsRmaAccount />);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    await waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it("footer link fetches nothing until the modal opens", async () => {
    render(<ReturnsRmaFooterLink />);
    expect(screen.getByTestId("returns-rma-footer-open")).toHaveTextContent(
      "Returns & exchanges",
    );
    expect(fetchMock).not.toHaveBeenCalled();
    fireEvent.click(screen.getByTestId("returns-rma-footer-open"));
    await waitFor(() => expect(screen.getByTestId("returns-rma-form")).toBeInTheDocument());
    expect(screen.getByTestId("returns-rma-modal")).toBeInTheDocument();
    fireEvent.click(screen.getByTestId("returns-rma-close"));
    expect(screen.queryByTestId("returns-rma-modal")).not.toBeInTheDocument();
  });
});
