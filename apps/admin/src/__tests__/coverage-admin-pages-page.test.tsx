import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { AdminApiError } from "@/services/api-errors";
import { useAuthStore } from "@/store/auth.store";

const state = vi.hoisted(() => ({
  pages: [] as Array<Record<string, unknown>>,
  detail: undefined as Record<string, unknown> | undefined,
  revisions: [] as Array<Record<string, unknown>>,
  pagesIsLoading: false,
  pagesIsError: false,
  pagesError: undefined as unknown,
  detailIsLoading: false,
  detailIsError: false,
  detailError: undefined as unknown,
  refetch: vi.fn(),
  detailRefetch: vi.fn(),
  createMutate: vi.fn(),
  updateMutate: vi.fn(),
  addBlockMutate: vi.fn(),
  updateBlockMutate: vi.fn(),
  publishMutate: vi.fn(),
  restoreMutate: vi.fn(),
}));

vi.mock("@/hooks/use-cms-pages", () => ({
  useCmsPages: () => ({ pages: state.pages, isLoading: state.pagesIsLoading, isError: state.pagesIsError, error: state.pagesError, refetch: state.refetch }),
  useCmsPagePreview: () => ({ data: state.detail, isLoading: state.detailIsLoading, isError: state.detailIsError, error: state.detailError, refetch: state.detailRefetch }),
  useCmsPageRevisions: () => ({ data: state.revisions, isLoading: false, isError: false }),
  useCreateCmsPage: () => ({ mutate: state.createMutate, isPending: false }),
  useUpdateCmsPage: () => ({ mutate: state.updateMutate, isPending: false }),
  useAddCmsBlock: () => ({ mutate: state.addBlockMutate, isPending: false }),
  useUpdateCmsBlock: () => ({ mutate: state.updateBlockMutate, isPending: false }),
  usePublishCmsPage: () => ({ mutate: state.publishMutate, isPending: false }),
  useRestoreCmsRevision: () => ({ mutate: state.restoreMutate, isPending: false }),
}));

import PagesPage from "@/app/(dashboard)/pages/page";

const page = {
  id: "p1",
  slug: "about-us",
  title: "About us",
  locale: "en",
  status: "published",
  body: "<p>Hello</p>",
  version: 3,
  updated_at: "2026-01-01T10:00:00Z",
  blocks: [],
};

const twoBlocks = {
  ...page,
  blocks: [
    { id: "b1", page_id: "p1", type: "rich_text", content: '{"text":"one"}', sort: 10 },
    { id: "b2", page_id: "p1", type: "hero", content: '{"headline":"two"}', sort: 20 },
  ],
};

function renderPages() {
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true });
  return render(<PagesPage />);
}

function editAbout() {
  fireEvent.click(screen.getByRole("button", { name: "Edit About us" }));
}

function fillNewPage() {
  fireEvent.click(screen.getByRole("button", { name: "New page" }));
  fireEvent.change(screen.getByLabelText("Slug", { exact: true }), { target: { value: "contact-us" } });
  fireEvent.change(screen.getByLabelText("Title", { exact: true }), { target: { value: "Contact us" } });
}

beforeEach(() => {
  state.pages = [page];
  state.detail = page;
  state.revisions = [];
  state.pagesIsLoading = false;
  state.pagesIsError = false;
  state.pagesError = undefined;
  state.detailIsLoading = false;
  state.detailIsError = false;
  state.detailError = undefined;
  Object.values(state).forEach((value) => {
    if (typeof value === "function" && "mockReset" in value) (value as ReturnType<typeof vi.fn>).mockReset();
  });
});

afterEach(() => {
  useAuthStore.setState({ user: null, isAuthenticated: false });
  cleanup();
  vi.restoreAllMocks();
});

describe("pages editor remaining flows", () => {
  it("cancels the create form and resets it", () => {
    renderPages();
    fillNewPage();
    expect(screen.getByRole("heading", { name: "Create page" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(screen.queryByRole("heading", { name: "Create page" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Create page" })).toBeNull();
    expect(screen.queryByLabelText("Slug", { exact: true })).toBeNull();
  });

  it("reloads from the stale-state banner after a 409", async () => {
    state.updateMutate.mockImplementation((_payload: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new AdminApiError({ message: "changed", status: 409 })),
    );
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/stale page state/i);
    fireEvent.click(screen.getByRole("button", { name: "Reload" }));
    expect(state.refetch).toHaveBeenCalled();
    expect(state.detailRefetch).toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole("alert")).toBeNull());
  });

  it("surfaces a non-409 save error on the form", async () => {
    state.updateMutate.mockImplementation((_payload: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new AdminApiError({ message: "Save exploded.", status: 500 })),
    );
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Save changes" }));
    expect(await screen.findByText("Save exploded.")).toBeInTheDocument();
  });

  it("creates a page with a changed locale", () => {
    renderPages();
    fillNewPage();
    fireEvent.change(screen.getByLabelText("Locale", { exact: true }), { target: { value: "vi" } });
    fireEvent.click(screen.getByRole("button", { name: "Create page" }));
    expect(state.createMutate).toHaveBeenCalledTimes(1);
    expect(state.createMutate.mock.calls[0][0]).toMatchObject({ locale: "vi" });
  });

  it("creates a scheduled page with a scheduled date", () => {
    renderPages();
    fillNewPage();
    fireEvent.change(screen.getByLabelText("Status"), { target: { value: "scheduled" } });
    fireEvent.change(screen.getByLabelText("Scheduled at"), { target: { value: "2026-12-01T10:00" } });
    fireEvent.click(screen.getByRole("button", { name: "Create page" }));
    expect(state.createMutate).toHaveBeenCalledTimes(1);
    expect(state.createMutate.mock.calls[0][0]).toMatchObject({ status: "scheduled", scheduled_at: "2026-12-01T10:00" });
  });
});

describe("pages blocks remaining flows", () => {
  it("adds a block successfully and resets the form", async () => {
    state.addBlockMutate.mockImplementation((_value: unknown, options?: { onSuccess?: () => void }) => options?.onSuccess?.());
    renderPages();
    editAbout();
    fireEvent.change(screen.getByLabelText("Sort", { exact: true }), { target: { value: "25" } });
    fireEvent.click(screen.getByRole("button", { name: "Add block" }));
    expect(state.addBlockMutate).toHaveBeenCalledWith(
      { type: "rich_text", content: '{\n  "text": ""\n}', sort: 25 },
      expect.any(Object),
    );
    expect(await screen.findByText("Block added.")).toBeInTheDocument();
  });

  it("surfaces a block save error", async () => {
    state.detail = { ...page, blocks: [{ id: "b1", page_id: "p1", type: "rich_text", content: '{"text":"one"}', sort: 10 }] };
    state.updateBlockMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new Error("boom")),
    );
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Save rich_text block" }));
    expect(await screen.findByText("The block could not be saved.")).toBeInTheDocument();
  });

  it("surfaces a block reorder error", async () => {
    state.detail = twoBlocks;
    state.updateBlockMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new Error("move failed")),
    );
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Move hero block up" }));
    expect(await screen.findByText("The block order could not be saved.")).toBeInTheDocument();
  });

  it("moves a block down", async () => {
    state.detail = twoBlocks;
    state.updateBlockMutate.mockImplementation((_value: unknown, options?: { onSuccess?: () => void }) => options?.onSuccess?.());
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Move rich_text block down" }));
    await waitFor(() => expect(state.updateBlockMutate).toHaveBeenCalledTimes(2));
    expect(state.updateBlockMutate).toHaveBeenCalledWith({ id: "b1", data: { sort: 20 } }, expect.any(Object));
    expect(state.updateBlockMutate).toHaveBeenCalledWith({ id: "b2", data: { sort: 10 } }, expect.any(Object));
    expect(await screen.findByText("Block order updated.")).toBeInTheDocument();
  });

  it("retries the block detail load after an error", async () => {
    state.detailIsError = true;
    state.detailError = new AdminApiError({ message: "detail down", status: 500 });
    renderPages();
    editAbout();
    expect(await screen.findByText("Service unavailable")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(state.detailRefetch).toHaveBeenCalled();
  });
});

describe("pages publish and restore remaining flows", () => {
  it("publishes successfully and shows the notice", async () => {
    state.publishMutate.mockImplementation((_value: unknown, options?: { onSuccess?: () => void }) => options?.onSuccess?.());
    renderPages();
    fireEvent.click(screen.getByRole("button", { name: "Publish About us" }));
    const dialog = await screen.findByRole("dialog", { name: "Publish page" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Publish" }));
    expect(await screen.findByText("Page published.")).toBeInTheDocument();
  });

  it("cancels the publish confirmation without publishing", async () => {
    renderPages();
    fireEvent.click(screen.getByRole("button", { name: "Publish About us" }));
    const dialog = await screen.findByRole("dialog", { name: "Publish page" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Cancel" }));
    await waitFor(() => expect(screen.queryByRole("dialog", { name: "Publish page" })).toBeNull());
    expect(state.publishMutate).not.toHaveBeenCalled();
  });

  it("surfaces a non-409 publish error as a notice", async () => {
    state.publishMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new Error("publish boom")),
    );
    renderPages();
    fireEvent.click(screen.getByRole("button", { name: "Publish About us" }));
    const dialog = await screen.findByRole("dialog", { name: "Publish page" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Publish" }));
    expect(await screen.findByText("The page could not be published.")).toBeInTheDocument();
  });

  it("shows the stale-state banner when publish returns 409", async () => {
    state.publishMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new AdminApiError({ message: "changed", status: 409 })),
    );
    renderPages();
    fireEvent.click(screen.getByRole("button", { name: "Publish About us" }));
    const dialog = await screen.findByRole("dialog", { name: "Publish page" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Publish" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/stale page state/i);
  });

  it("surfaces a non-409 restore error as a notice", async () => {
    state.revisions = [{ id: "r1", version: 2, action: "publish", created_at: "2026-01-01T10:00:00Z" }];
    state.restoreMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new Error("restore boom")),
    );
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Restore v2" }));
    const dialog = await screen.findByRole("dialog", { name: "Restore revision" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Restore" }));
    expect(await screen.findByText("The revision could not be restored.")).toBeInTheDocument();
  });

  it("shows the stale-state banner when restore returns 409", async () => {
    state.revisions = [{ id: "r1", version: 2, action: "publish", created_at: "2026-01-01T10:00:00Z" }];
    state.restoreMutate.mockImplementation((_value: unknown, options?: { onError?: (error: unknown) => void }) =>
      options?.onError?.(new AdminApiError({ message: "changed", status: 409 })),
    );
    renderPages();
    editAbout();
    fireEvent.click(screen.getByRole("button", { name: "Restore v2" }));
    const dialog = await screen.findByRole("dialog", { name: "Restore revision" });
    fireEvent.click(within(dialog).getByRole("button", { name: "Restore" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(/stale page state/i);
  });
});

describe("pages list remaining flows", () => {
  it("retries the pages list load after an error", async () => {
    state.pagesIsError = true;
    state.pagesError = new AdminApiError({ message: "list down", status: 500 });
    renderPages();
    expect(await screen.findByText("Service unavailable")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(state.refetch).toHaveBeenCalled();
  });
});
