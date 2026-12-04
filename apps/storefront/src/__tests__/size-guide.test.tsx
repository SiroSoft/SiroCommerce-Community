import "@testing-library/jest-dom/vitest";
import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { SizeGuideSlot } from "@/plugins/size-guide";

const CHART = {
  success: true,
  data: {
    title: "Men's shirts",
    category: "shirts",
    columns: ["Size", "Chest", "Length"],
    rows: [
      ["S", "96", "68"],
      ["M", "102", "70"],
    ],
    note: "Measurements in cm.",
  },
};

function jsonResponse(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { "Content-Type": "application/json" },
  });
}

function renderGuide(data: Record<string, unknown> = { category: "shirts" }, locale = "en") {
  return render(<SizeGuideSlot locale={locale} data={data} />);
}

beforeEach(() => {
  // jsdom has no HTMLDialogElement.showModal/close; polyfill them for the
  // test (the component's fallback branch is covered separately below).
  Object.defineProperty(HTMLDialogElement.prototype, "showModal", {
    configurable: true,
    value(this: HTMLDialogElement) { this.setAttribute("open", ""); },
  });
  Object.defineProperty(HTMLDialogElement.prototype, "close", {
    configurable: true,
    value(this: HTMLDialogElement) { this.removeAttribute("open"); },
  });
  vi.stubEnv("NEXT_PUBLIC_STOREFRONT_API_BASE_URL", "https://commerce.test");
  vi.stubEnv("NEXT_PUBLIC_FE_TOKEN", "");
});

afterEach(() => {
  vi.unstubAllEnvs();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe("SizeGuideSlot", () => {
  it("renders nothing without a category", () => {
    vi.stubGlobal("fetch", vi.fn());
    const { container } = renderGuide({ category: "   " });
    expect(container).toBeEmptyDOMElement();
    expect(fetch).not.toHaveBeenCalled();
  });

  it("renders nothing while loading and when the chart is missing", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: null })));
    const { container } = renderGuide();
    expect(container).toBeEmptyDOMElement();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("loads a chart and opens the dialog with its table", async () => {
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(CHART));
    vi.stubGlobal("fetch", fetchMock);
    renderGuide();
    const button = await screen.findByRole("button", { name: "Size guide" });
    expect(new URL(String(fetchMock.mock.calls[0]?.[0])).pathname).toBe("/api/ext/siro/size-guide/public");
    expect(new URL(String(fetchMock.mock.calls[0]?.[0])).searchParams.get("category")).toBe("shirts");
    expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ cache: "no-store" });

    fireEvent.click(button);
    expect(await screen.findByRole("heading", { name: "Men's shirts" })).toBeInTheDocument();
    expect(screen.getByText("Chest")).toBeInTheDocument();
    expect(screen.getByText("102")).toBeInTheDocument();
    expect(screen.getByText("Measurements in cm.")).toBeInTheDocument();
    expect(screen.getByRole("dialog")).toBeInTheDocument();
  });

  it("closes the dialog with the close button", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(CHART)));
    const { container } = renderGuide();
    fireEvent.click(await screen.findByRole("button", { name: "Size guide" }));
    const dialog = await screen.findByRole("dialog");
    expect(dialog).toHaveAttribute("open");
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    await waitFor(() => expect(container.querySelector("dialog")).not.toHaveAttribute("open"));
  });

  it("closes the dialog on close and cancel events", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(CHART)));
    const { container } = renderGuide();
    fireEvent.click(await screen.findByRole("button", { name: "Size guide" }));
    const dialog = await screen.findByRole("dialog");
    fireEvent(dialog, new Event("close"));
    await waitFor(() => expect(container.querySelector("dialog")).not.toHaveAttribute("open"));

    fireEvent.click(await screen.findByRole("button", { name: "Size guide" }));
    const reopened = await screen.findByRole("dialog");
    fireEvent(reopened, new Event("cancel"));
    await waitFor(() => expect(container.querySelector("dialog")).not.toHaveAttribute("open"));
  });

  it("renders nothing when the request fails", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ message: "boom" }, 500)));
    const { container } = renderGuide();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("renders nothing when the request rejects", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => { throw new TypeError("offline"); }));
    const { container } = renderGuide();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it.each([
    ["success false", { success: false, data: CHART.data }],
    ["data not a record", { success: true, data: "nope" }],
    ["missing title", { success: true, data: { ...CHART.data, title: "  " } }],
    ["missing category", { success: true, data: { ...CHART.data, category: "" } }],
    ["no columns", { success: true, data: { ...CHART.data, columns: [] } }],
    ["too many columns", { success: true, data: { ...CHART.data, columns: Array.from({ length: 9 }, (_, i) => `c${i}`) } }],
    ["non-string column", { success: true, data: { ...CHART.data, columns: ["Size", 3] } }],
    ["no rows", { success: true, data: { ...CHART.data, rows: [] } }],
    ["too many rows", { success: true, data: { ...CHART.data, rows: Array.from({ length: 51 }, () => ["S", "1", "2"]) } }],
    ["row length mismatch", { success: true, data: { ...CHART.data, rows: [["S", "96"]] } }],
    ["non-string cell", { success: true, data: { ...CHART.data, rows: [["S", 96, "68"]] } }],
    ["rows not an array", { success: true, data: { ...CHART.data, rows: "nope" } }],
  ])("renders nothing for an invalid chart payload: %s", async (_label, body) => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(body)));
    const { container } = renderGuide();
    await waitFor(() => expect(fetch).toHaveBeenCalled());
    expect(container).toBeEmptyDOMElement();
  });

  it("renders a chart without a note and trims the category", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse({ success: true, data: { ...CHART.data, note: "   " } })));
    renderGuide({ category: "  shirts  " });
    await screen.findByRole("button", { name: "Size guide" });
    fireEvent.click(screen.getByRole("button", { name: "Size guide" }));
    await screen.findByRole("heading", { name: "Men's shirts" });
    expect(screen.queryByText("Measurements in cm.")).not.toBeInTheDocument();
  });

  it("sends the FE token and locale headers", async () => {
    vi.stubEnv("NEXT_PUBLIC_FE_TOKEN", "fe-secret");
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, _init?: RequestInit) => jsonResponse(CHART));
    vi.stubGlobal("fetch", fetchMock);
    renderGuide({ category: "shirts" }, "vi");
    await screen.findByRole("button", { name: "Size guide" });
    const headers = new Headers(fetchMock.mock.calls[0]?.[1]?.headers as HeadersInit);
    expect(headers.get("X-Siro-FE")).toBe("fe-secret");
    expect(headers.get("X-Locale")).toBe("vi");
    expect(headers.get("X-Currency")).toBe("VND");
  });

  it("opens the dialog via the attribute fallback when showModal is unavailable", async () => {
    vi.stubGlobal("fetch", vi.fn(async () => jsonResponse(CHART)));
    // jsdom's dialog has showModal; hide it to exercise the fallback branch.
    const original = HTMLDialogElement.prototype.showModal;
    Object.defineProperty(HTMLDialogElement.prototype, "showModal", { configurable: true, value: undefined });
    try {
      renderGuide();
      fireEvent.click(await screen.findByRole("button", { name: "Size guide" }));
      const dialog = await screen.findByRole("dialog");
      expect(dialog).toHaveAttribute("open");
    } finally {
      Object.defineProperty(HTMLDialogElement.prototype, "showModal", { configurable: true, value: original });
    }
  });
});
