import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const fetchWithAuth = vi.hoisted(() => vi.fn());
vi.mock("@/services/api", () => ({ fetchWithAuth }));

import { ApiDocsExplorer } from "@/components/api-docs-explorer";

const SPEC = {
  openapi: "3.0.0",
  info: { title: "SiroCommerce API", version: "0.3.10.16" },
  paths: {
    "/api/version": {
      get: { summary: "Version", responses: { "200": { description: "OK" } } },
    },
    "/api/v2/admin/orders/{id}/refund": {
      post: {
        summary: "Refund",
        parameters: [{ name: "id", in: "path", required: true, schema: { type: "string" } }],
        responses: { "200": { description: "OK" } },
        security: [{ bearerAuth: [] }],
      },
    },
  },
};

beforeEach(() => {
  vi.stubGlobal(
    "fetch",
    vi.fn(async () => ({ ok: true, status: 200, json: async () => SPEC })),
  );
  fetchWithAuth.mockResolvedValue({
    status: 200,
    statusText: "OK",
    text: async () => JSON.stringify({ data: { version: "0.3.10.16" } }),
  });
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
  fetchWithAuth.mockClear();
});

describe("ApiDocsExplorer", () => {
  it("loads the live contract and lists grouped operations", async () => {
    render(<ApiDocsExplorer />);
    expect(await screen.findByText("Admin · orders")).toBeInTheDocument();
    expect(screen.getAllByText("2").length).toBeGreaterThan(0);
    expect(screen.getByText(/API version 0\.3\.10\.16/)).toBeInTheDocument();
  }, 30_000);

  it("loads the contract from /api/openapi.json, falling back to the static path", async () => {
    const urls: string[] = [];
    vi.stubGlobal(
      "fetch",
      vi.fn(async (url: string) => {
        urls.push(String(url));
        return String(url).endsWith("/api/openapi.json")
          ? { ok: false, status: 404, json: async () => ({}) }
          : { ok: true, status: 200, json: async () => SPEC };
      }),
    );
    render(<ApiDocsExplorer />);
    expect(await screen.findByText("Admin · orders")).toBeInTheDocument();
    expect(urls[0]).toMatch(/\/api\/openapi\.json$/);
    expect(urls[1]).toMatch(/\/openapi\.json$/);
    expect(urls[1]).not.toMatch(/\/api\/openapi\.json$/);
  }, 30_000);

  it("searches endpoints and executes a GET with the admin session", async () => {
    render(<ApiDocsExplorer />);
    await screen.findByText("Admin · orders");
    fireEvent.change(screen.getByLabelText("Search API endpoints"), { target: { value: "version" } });
    expect(screen.getByText(/1 of 2 operations match/)).toBeInTheDocument();
    fireEvent.click(screen.getByText("/api/version"));
    fireEvent.click(screen.getByRole("button", { name: /Execute/ }));
    await waitFor(() => expect(fetchWithAuth).toHaveBeenCalledWith("/api/version", expect.anything()));
    expect(await screen.findByText(/200 OK/)).toBeInTheDocument();
    expect(screen.getAllByText(/0\.3\.10\.16/).length).toBeGreaterThan(0);
  }, 30_000);
});
