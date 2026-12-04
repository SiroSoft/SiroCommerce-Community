import { afterEach, describe, expect, it, vi } from "vitest";

vi.mock("@sirocommerce/api-client", () => ({
  RequestCoordinator: class {
    async request() {
      return { status: 200, body: { success: true, data: { access_token: "new-token" } } };
    }
  },
  ApiClientError: class ApiClientError extends Error {
    status: number;
    constructor(status: number, message = "api error") {
      super(message);
      this.status = status;
    }
  },
}));

afterEach(() => {
  vi.resetModules();
  vi.unstubAllEnvs();
});

describe("auth refresh route", () => {
  it("imports with extra allowed origins and refreshes a token", async () => {
    vi.stubEnv("ALLOWED_ORIGINS", "https://admin.example.test, https://other.example.test");
    const route = await import("@/app/api/auth/refresh/route");
    expect(typeof route.POST).toBe("function");
    const { NextRequest } = await import("next/server");
    const req = new NextRequest("https://admin.example.test/api/auth/refresh", {
      method: "POST",
      headers: { "content-type": "application/json", origin: "https://admin.example.test" },
      body: JSON.stringify({ refresh_token: "tok-123" }),
    });
    const res = await route.POST(req);
    expect(res.status).toBe(200);
    const json = await res.json();
    expect(json.data.access_token).toBe("new-token");
  });

  it("rejects a request from a disallowed origin", async () => {
    const route = await import("@/app/api/auth/refresh/route");
    const { NextRequest } = await import("next/server");
    const req = new NextRequest("https://evil.example.test/api/auth/refresh", {
      method: "POST",
      headers: { "content-type": "application/json", origin: "https://evil.example.test" },
      body: JSON.stringify({ refresh_token: "tok-123" }),
    });
    const res = await route.POST(req);
    expect(res.status).toBe(403);
    const json = await res.json();
    expect(json.meta.error_code).toBe("FORBIDDEN");
  });
});
