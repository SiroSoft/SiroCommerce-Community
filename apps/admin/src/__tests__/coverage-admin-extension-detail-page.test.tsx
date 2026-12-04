import { Suspense } from "react";
import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import ExtensionDetailPage from "@/app/(dashboard)/extensions/[id]/page";

const extensionsMock = vi.hoisted(() => ({ views: vi.fn(), panel: vi.fn(), assistantAsk: vi.fn() }));
vi.mock("@/services/extensions.service", () => ({ extensionsService: extensionsMock }));
vi.mock("next/link", () => ({ default: ({ children, href, ...props }: { children: React.ReactNode; href: string }) => <a href={href} {...props}>{children}</a> }));

const view = {
  id: "siro/staff-assistant",
  label: "Staff Assistant",
  section: "Operations",
  href: "/extensions/siro%2Fstaff-assistant",
  panels: [
    { key: "stats", title: "Overview stats", type: "stats", endpoint: "admin/stats", permission: "admin" },
    { key: "table", title: "Recent rows", type: "table", endpoint: "admin/table", permission: "admin" },
    { key: "ask", title: "Ask the assistant", type: "assistant", endpoint: "assistant/ask", permission: "admin" },
  ],
};

beforeEach(() => {
  vi.clearAllMocks();
  extensionsMock.views.mockResolvedValue([view]);
  extensionsMock.panel.mockImplementation((_id: string, endpoint: string) => {
    if (endpoint === "admin/stats") return Promise.resolve({ stats: [{ label: "Orders", value: 12 }, { label: "Refunds", value: "3" }] });
    if (endpoint === "admin/table") return Promise.resolve({ table: { columns: [{ key: "id", label: "ID" }, { key: "state", label: "State" }], rows: [{ id: "r1", state: "open" }, { id: "r2", state: "closed" }] } });
    return Promise.resolve({});
  });
  extensionsMock.assistantAsk.mockResolvedValue({ status: "ok", answer: "The order ships tomorrow.", sources: [{ label: "Order o-1", url: "/orders/o-1" }] });
});

afterEach(() => {
  cleanup();
});

function renderPage(id: string) {
  // React's use() returns synchronously for an instrumented thenable; a
  // plain Promise.resolve never retries out of Suspense in this jsdom setup.
  const params = Promise.resolve({ id }) as Promise<{ id: string }> & { status?: string; value?: { id: string } };
  params.status = "fulfilled";
  params.value = { id };
  return render(
    <I18nProvider>
      <Suspense fallback={<p role="status">Resolving route…</p>}>
        <ExtensionDetailPage params={params} />
      </Suspense>
    </I18nProvider>,
  );
}

describe("extension detail page", () => {
  it("shows the loading state while views resolve", async () => {
    let resolveViews!: (views: unknown[]) => void;
    extensionsMock.views.mockReturnValueOnce(new Promise((resolve) => { resolveViews = resolve; }));
    renderPage("siro%2Fstaff-assistant");
    expect(screen.getByRole("status")).toHaveTextContent("Loading extension…");
    resolveViews([view]);
    expect(await screen.findByText("Staff Assistant")).toBeVisible();
  });

  it("renders stats, table and assistant panels for a ready view", async () => {
    renderPage("siro%2Fstaff-assistant");
    expect(await screen.findByText("Staff Assistant")).toBeVisible();
    expect(screen.getByText("siro/staff-assistant · Operations")).toBeVisible();
    expect(screen.getByText("enabled")).toBeVisible();
    expect(await screen.findByText("Orders")).toBeVisible();
    expect(screen.getByText("12")).toBeVisible();
    expect(screen.getByText("r1")).toBeVisible();
    expect(screen.getByText("open")).toBeVisible();
    expect(screen.getByText("Ask the assistant")).toBeVisible();
  });

  it("asks the assistant and shows the reply with sources", async () => {
    renderPage("siro%2Fstaff-assistant");
    await screen.findByText("Ask the assistant");
    fireEvent.change(screen.getByLabelText("Assistant question"), { target: { value: "Where is order o-1?" } });
    fireEvent.change(screen.getByLabelText("Order ID"), { target: { value: "o-1" } });
    fireEvent.change(screen.getByLabelText("Product ID"), { target: { value: "p-9" } });
    fireEvent.change(screen.getByLabelText("Customer ID"), { target: { value: "c-3" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask assistant" }));
    expect(await screen.findByText("The order ships tomorrow.")).toBeVisible();
    expect(screen.getByRole("link", { name: "Order o-1" })).toHaveAttribute("href", "/orders/o-1");
    expect(extensionsMock.assistantAsk).toHaveBeenCalledWith(
      "siro/staff-assistant",
      "assistant/ask",
      { question: "Where is order o-1?", order_id: "o-1", product_id: "p-9", customer_id: "c-3" },
    );
  });

  it("reports an unavailable assistant and ignores short questions", async () => {
    renderPage("siro%2Fstaff-assistant");
    await screen.findByText("Ask the assistant");
    fireEvent.change(screen.getByLabelText("Assistant question"), { target: { value: "hi" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask assistant" }));
    expect(extensionsMock.assistantAsk).not.toHaveBeenCalled();
    extensionsMock.assistantAsk.mockRejectedValueOnce(new Error("down"));
    fireEvent.change(screen.getByLabelText("Assistant question"), { target: { value: "a real question" } });
    fireEvent.click(screen.getByRole("button", { name: "Ask assistant" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("The assistant is unavailable right now.");
  });

  it("shows the no-panels state for a view without panels", async () => {
    extensionsMock.views.mockResolvedValue([{ ...view, panels: [] }]);
    renderPage("siro%2Fstaff-assistant");
    expect(await screen.findByText("No panels declared.")).toBeVisible();
  });

  it("shows the missing state for an unknown extension id", async () => {
    extensionsMock.views.mockResolvedValue([]);
    renderPage("siro%2Fghost");
    expect(await screen.findByText("siro/ghost")).toBeVisible();
    expect(screen.getByText(/no admin views/i)).toBeVisible();
  });

  it("shows the error state and retries", async () => {
    extensionsMock.views.mockRejectedValueOnce(Object.assign(new Error("views down"), { status: 404 }));
    renderPage("siro%2Fstaff-assistant");
    expect(await screen.findByText("Not found")).toBeVisible();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(await screen.findByText("Staff Assistant")).toBeVisible();
  });

  it("derives table columns from rows when none are declared", async () => {
    extensionsMock.panel.mockImplementation((_id: string, endpoint: string) => {
      if (endpoint === "admin/stats") return Promise.resolve({ stats: [] });
      return Promise.resolve({ table: { rows: [{ alpha: "a", beta: 2 }] } });
    });
    renderPage("siro%2Fstaff-assistant");
    expect(await screen.findByText("alpha")).toBeVisible();
    expect(screen.getByText("beta")).toBeVisible();
    expect(screen.getByText("a")).toBeVisible();
  });

  it("shows the empty table state and the panel error state", async () => {
    extensionsMock.panel.mockImplementation((_id: string, endpoint: string) => {
      if (endpoint === "admin/stats") return Promise.reject(Object.assign(new Error("stats down"), { status: 404 }));
      return Promise.resolve({ table: { rows: [] } });
    });
    renderPage("siro%2Fstaff-assistant");
    expect(await screen.findByText("Not found")).toBeVisible();
    expect(screen.getByText("No rows.")).toBeVisible();
  });
});
