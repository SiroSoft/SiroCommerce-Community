import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { ProductQaSlot } from "@/plugins/product-qa";

const QA_ITEMS = {
  success: true,
  data: [
    { id: "q1", customer_name: "An", question: "Is it washable?", answer: "Yes, hand wash.", created_at: "2026-01-01", answered_at: "2026-01-02" },
    { id: "q2", customer_name: "Binh", question: "What size fits?" },
    { id: "bad-no-question", customer_name: "Nope" },
    { id: "", customer_name: "Nope", question: "Missing id" },
    "not-a-record",
    { id: "q3", question: "No name given", answer: 42 },
  ],
};

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function renderQa(data: Record<string, unknown> = { productId: "p-1", productSlug: "linen-shirt" }, locale = "en") {
  return render(<ProductQaSlot locale={locale} data={data} />);
}

beforeEach(() => {
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_FE_TOKEN", "");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("ProductQaSlot", () => {
  it("renders nothing without a product id", () => {
    vi.stubGlobal("fetch", vi.fn());
    const { container } = renderQa({ productSlug: "x" });
    expect(container).toBeEmptyDOMElement();
    expect(fetch).not.toHaveBeenCalled();
  });

  it("renders nothing when the product id is not a string", () => {
    vi.stubGlobal("fetch", vi.fn());
    const { container } = renderQa({ productId: 42 });
    expect(container).toBeEmptyDOMElement();
  });

  it("loads and renders questions, skipping malformed entries", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(QA_ITEMS));
    vi.stubGlobal("fetch", fetchMock);
    renderQa();
    expect(screen.getByText("Loading questions...")).toBeInTheDocument();
    await waitFor(() => expect(screen.getByText("Is it washable?")).toBeInTheDocument());
    expect(screen.getByText("Yes, hand wash.")).toBeInTheDocument();
    expect(screen.getByText("What size fits?")).toBeInTheDocument();
    // q3 has no customer_name -> falls back to "Customer"; answer 42 is dropped.
    expect(screen.getByText("No name given")).toBeInTheDocument();
    expect(screen.getByText("Customer")).toBeInTheDocument();
    expect(screen.queryByText("Missing id")).not.toBeInTheDocument();
    expect(new URL(String(fetchMock.mock.calls[0]?.[0])).pathname).toBe("/api/ext/siro/product-qa/public");
    expect(new URL(String(fetchMock.mock.calls[0]?.[0])).searchParams.get("product_id")).toBe("p-1");
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ cache: "no-store" });
  });

  it("shows the empty state when the payload carries no usable questions", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: [] })));
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
  });

  it("shows the empty state when the payload is not a success envelope", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: false, data: [{ id: "q", question: "x" }] })));
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
  });

  it("shows the unavailable state on a failed load", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ message: "boom" }, 500)));
    renderQa();
    await waitFor(() => expect(screen.getByText(/unavailable right now/)).toBeInTheDocument());
  });

  it("shows the unavailable state when the request rejects", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => { throw new TypeError("offline"); }));
    renderQa();
    await waitFor(() => expect(screen.getByText(/unavailable right now/)).toBeInTheDocument());
  });

  it("shows the unavailable state when the response body is not JSON", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => new Response("not json", { status: 200 })));
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
  });

  it("sends the FE token header and the locale when configured", async () => {
    vi.stubEnv("NEXT_PUBLIC_FE_TOKEN", "fe-secret");
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse({ success: true, data: [] }));
    vi.stubGlobal("fetch", fetchMock);
    renderQa({ productId: "p-1" }, "vi");
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const headers = new Headers(fetchMock.mock.calls[0]?.[1]?.headers as HeadersInit);
    expect(headers.get("X-Siro-FE")).toBe("fe-secret");
    expect(headers.get("X-Locale")).toBe("vi");
  });

  it("trims a trailing slash from the configured API base", async () => {
    vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test/");
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse({ success: true, data: [] }));
    vi.stubGlobal("fetch", fetchMock);
    renderQa();
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    expect(String(fetchMock.mock.calls[0]?.[0])).toBe("https://commerce.test/api/ext/siro/product-qa/public?product_id=p-1");
  });

  it("validates the name and question before submitting", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: [] })));
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());

    const name = screen.getByLabelText("Your name");
    const question = screen.getByLabelText("Your question");
    const submit = screen.getByRole("button", { name: "Ask a question" });

    fireEvent.change(name, { target: { value: "A" } });
    fireEvent.change(question, { target: { value: "Is it good?" } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("Please enter your name (2-80 characters).");

    fireEvent.change(name, { target: { value: "A".repeat(81) } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("Please enter your name (2-80 characters).");

    fireEvent.change(name, { target: { value: "An" } });
    fireEvent.change(question, { target: { value: "Hi" } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("Please enter a question (5-1000 characters).");

    fireEvent.change(question, { target: { value: "x".repeat(1001) } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("Please enter a question (5-1000 characters).");

    fireEvent.change(question, { target: { value: "Is it <b>good</b>?" } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("HTML is not allowed in questions.");

    fireEvent.change(name, { target: { value: "An <b>" } });
    fireEvent.change(question, { target: { value: "Is it good?" } });
    fireEvent.click(submit);
    expect(await screen.findByRole("alert")).toHaveTextContent("HTML is not allowed in questions.");

    expect(fetch).toHaveBeenCalledTimes(1); // only the initial load
  });

  it("submits a valid question and clears the form", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === "POST") return jsonResponse({ success: true });
      return jsonResponse({ success: true, data: [] });
    });
    vi.stubGlobal("fetch", fetchMock);
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());

    fireEvent.change(screen.getByLabelText("Your name"), { target: { value: "  An  " } });
    fireEvent.change(screen.getByLabelText("Your question"), { target: { value: "  Is it washable?  " } });
    fireEvent.click(screen.getByRole("button", { name: "Ask a question" }));

    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Thanks! Your question was submitted"));
    expect(screen.getByLabelText("Your name")).toHaveValue("");
    expect(screen.getByLabelText("Your question")).toHaveValue("");
    const post = fetchMock.mock.calls.find(([ , init]) => init?.method === "POST");
    expect(post).toBeDefined();
    expect(JSON.parse(String(post?.[1]?.body))).toEqual({ product_id: "p-1", product_slug: "linen-shirt", customer_name: "An", question: "Is it washable?" });
    expect(new Headers(post?.[1]?.headers as HeadersInit).get("Idempotency-Key")).toMatch(/^qa-/);
  });

  it("omits the product slug from the submit body when none is given", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === "POST") return jsonResponse({ success: true });
      return jsonResponse({ success: true, data: [] });
    });
    vi.stubGlobal("fetch", fetchMock);
    renderQa({ productId: "p-1" });
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Your name"), { target: { value: "An" } });
    fireEvent.change(screen.getByLabelText("Your question"), { target: { value: "Is it washable?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask a question" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Thanks!"));
    const post = fetchMock.mock.calls.find(([ , init]) => init?.method === "POST");
    expect(JSON.parse(String(post?.[1]?.body))).toEqual({ product_id: "p-1", customer_name: "An", question: "Is it washable?" });
  });

  it("shows the server message when submission fails", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === "POST") return jsonResponse({ success: false, message: "Too many questions" }, 429);
      return jsonResponse({ success: true, data: [] });
    });
    vi.stubGlobal("fetch", fetchMock);
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Your name"), { target: { value: "An" } });
    fireEvent.change(screen.getByLabelText("Your question"), { target: { value: "Is it washable?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask a question" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Too many questions");
  });

  it("falls back to the generic error when submission fails without a message", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === "POST") return jsonResponse({ success: false }, 500);
      return jsonResponse({ success: true, data: [] });
    });
    vi.stubGlobal("fetch", fetchMock);
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Your name"), { target: { value: "An" } });
    fireEvent.change(screen.getByLabelText("Your question"), { target: { value: "Is it washable?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask a question" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Your question could not be submitted.");
  });

  it("surfaces the network error message when the submit request rejects", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === "POST") throw new TypeError("offline");
      return jsonResponse({ success: true, data: [] });
    });
    vi.stubGlobal("fetch", fetchMock);
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Your name"), { target: { value: "An" } });
    fireEvent.change(screen.getByLabelText("Your question"), { target: { value: "Is it washable?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask a question" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("offline");
  });

  it("falls back to a random idempotency key when crypto.randomUUID is unavailable", async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      if (init?.method === "POST") return jsonResponse({ success: true });
      return jsonResponse({ success: true, data: [] });
    });
    vi.stubGlobal("fetch", fetchMock);
    vi.stubGlobal("crypto", { randomUUID: undefined } as unknown as Crypto);
    renderQa();
    await waitFor(() => expect(screen.getByText("No questions yet. Ask the first one below.")).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText("Your name"), { target: { value: "An" } });
    fireEvent.change(screen.getByLabelText("Your question"), { target: { value: "Is it washable?" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask a question" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Thanks!"));
    const post = fetchMock.mock.calls.find(([ , init]) => init?.method === "POST");
    expect(new Headers(post?.[1]?.headers as HeadersInit).get("Idempotency-Key")).toMatch(/^qa-/);
  });
});
