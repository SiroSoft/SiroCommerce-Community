import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import AiCopilotPage from "@/app/(dashboard)/ai-copilot/page";

const apiMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), patch: vi.fn(), delete: vi.fn() }));
vi.mock("@/services/api", () => ({
  default: apiMock,
  session: { accessToken: undefined },
  scopeCoordinator: { value: null },
}));

const row = { id: "q-1", task: "product_description", product_id: "12", state: "pending", suggestion: { title: "New title" }, provider: "acme", model: "m-1", reason: null, reviewed_by: null, created_at: "2026-12-01T10:00:00Z" };
const ok = (data: unknown) => Promise.resolve({ data: { data }, status: 200, headers: new Headers() });

beforeEach(() => {
  vi.clearAllMocks();
  apiMock.get.mockImplementation((path: string) => {
    if (path === "/api/v2/admin/ai/copilot/queue") return ok([row]);
    return ok({});
  });
  apiMock.post.mockResolvedValue(ok({ ...row, state: "queued" }));
});

afterEach(() => {
  cleanup();
});

async function loadQueue() {
  render(<I18nProvider><AiCopilotPage /></I18nProvider>);
  fireEvent.click(screen.getByRole("button", { name: "Refresh queue" }));
  expect(await screen.findByText("product description")).toBeVisible();
}

describe("ai copilot page gaps", () => {
  it("changes the task and generates a draft for a topic", async () => {
    await loadQueue();
    fireEvent.change(screen.getByLabelText("Copilot task"), { target: { value: "catalog_enrichment" } });
    fireEvent.change(screen.getByLabelText("Topic or brief"), { target: { value: "Summer sale" } });
    fireEvent.click(screen.getByRole("button", { name: "Generate draft" }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith(
      "/api/v2/admin/ai/copilot/tasks",
      expect.objectContaining({ task: "catalog_enrichment", input: { topic: "Summer sale" }, max_cost_minor: 50 }),
    ));
    expect(await screen.findByText("Draft queued. Review it below.")).toBeVisible();
  });

  it("cancels a review decision without applying it", async () => {
    await loadQueue();
    fireEvent.click(screen.getByRole("button", { name: "Reject" }));
    const dialog = await screen.findByRole("dialog", { name: "Reject draft" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Reject draft" })).toBeNull());
    expect(apiMock.post).not.toHaveBeenCalledWith(expect.stringContaining("/approve"), expect.anything());
    expect(apiMock.post).not.toHaveBeenCalledWith(expect.stringContaining("/reject"), expect.anything());
  });

  it("reports a failed review action", async () => {
    await loadQueue();
    apiMock.post.mockImplementation((path: string) => {
      if (path.includes("/approve")) return Promise.reject(new Error("review down"));
      return ok({ ...row, state: "queued" });
    });
    fireEvent.click(screen.getByRole("button", { name: "Approve" }));
    const dialog = await screen.findByRole("dialog", { name: "Approve draft" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Approve" }));
    expect(await screen.findByText("Review action failed.")).toBeVisible();
  });
});
