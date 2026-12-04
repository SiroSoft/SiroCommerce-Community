import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const apiClientMock = vi.hoisted(() => {
  class FakeApiClientError extends Error {
    status: number;
    constructor(status: number, message = "Request failed") {
      super(message);
      this.name = "ApiClientError";
      this.status = status;
    }
  }
  return { request: vi.fn(), FakeApiClientError };
});
const requestMock = apiClientMock.request;
vi.mock("@sirocommerce/api-client", () => ({
  RequestCoordinator: class {
    request = apiClientMock.request;
  },
  ApiClientError: apiClientMock.FakeApiClientError,
}));
vi.mock("next/server", () => ({
  NextResponse: {
    json: (body: unknown, init?: { status?: number }) =>
      new Response(JSON.stringify(body), {
        status: init?.status ?? 200,
        headers: { "Content-Type": "application/json" },
      }),
  },
  NextRequest: class {},
}));

import { POST } from "@/app/api/auth/refresh/route";

function req({ origin, referer, ip, body, jsonThrows }: {
  origin?: string; referer?: string; ip?: string; body?: unknown; jsonThrows?: boolean;
} = {}) {
  const headers = new Headers();
  if (origin) headers.set("origin", origin);
  if (referer) headers.set("referer", referer);
  if (ip) headers.set("x-forwarded-for", ip);
  return {
    headers,
    json: jsonThrows
      ? async () => { throw new Error("bad json"); }
      : async () => body,
  } as never;
}

async function read(res: Response) {
  return { status: res.status, body: await res.json() as Record<string, unknown> };
}

beforeEach(() => {
  vi.clearAllMocks();
  requestMock.mockResolvedValue({
    status: 200,
    body: { success: true, data: { token: "new-access", refresh_token: "new-refresh" } },
  });
});

afterEach(() => {
  vi.restoreAllMocks();
});

describe("POST /api/auth/refresh", () => {
  it("proxies a valid refresh to the backend and returns its body", async () => {
    const res = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.1", body: { refresh_token: "r-1" } }));
    const { status, body } = await read(res);
    expect(status).toBe(200);
    expect((body as { data: { token: string } }).data.token).toBe("new-access");
    expect(requestMock).toHaveBeenCalledWith("/api/auth/refresh", {
      method: "POST",
      body: { refresh_token: "r-1" },
      retry: false,
    });
  });

  it("accepts the origin from the referer when no origin header is present", async () => {
    const res = await POST(req({ referer: "http://127.0.0.1:8090/login", ip: "10.0.0.2", body: { refresh_token: "r-1" } }));
    expect((await read(res)).status).toBe(200);
  });

  it("rejects disallowed origins with 403", async () => {
    const res = await POST(req({ origin: "https://evil.example.com", ip: "10.0.0.3", body: { refresh_token: "r-1" } }));
    const { status, body } = await read(res);
    expect(status).toBe(403);
    expect((body as { meta: { error_code: string } }).meta.error_code).toBe("FORBIDDEN");
    expect(requestMock).not.toHaveBeenCalled();
  });

  it("rejects a malformed referer with 403", async () => {
    const res = await POST(req({ referer: "not a url :::", ip: "10.0.0.4", body: { refresh_token: "r-1" } }));
    expect((await read(res)).status).toBe(403);
  });

  it("rate-limits after 10 requests from one IP", async () => {
    for (let i = 0; i < 10; i++) {
      const res = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.5", body: { refresh_token: "r-1" } }));
      expect(res.status).toBe(200);
    }
    const limited = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.5", body: { refresh_token: "r-1" } }));
    const { status, body } = await read(limited);
    expect(status).toBe(429);
    expect((body as { meta: { error_code: string } }).meta.error_code).toBe("RATE_LIMITED");
  });

  it("returns 422 for a missing or invalid refresh token", async () => {
    const empty = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.6", body: {} }));
    const emptyRead = await read(empty);
    expect(emptyRead.status).toBe(422);
    expect((emptyRead.body as { meta: { error_code: string } }).meta.error_code).toBe("VALIDATION_ERROR");

    const badJson = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.7", jsonThrows: true }));
    expect((await read(badJson)).status).toBe(422);

    const blank = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.8", body: { refresh_token: "   " } }));
    expect((await read(blank)).status).toBe(422);
  });

  it("maps an upstream ApiClientError to REFRESH_FAILED with its status", async () => {
    requestMock.mockRejectedValue(new apiClientMock.FakeApiClientError(401, "refresh expired"));
    const res = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.9", body: { refresh_token: "r-1" } }));
    const { status, body } = await read(res);
    expect(status).toBe(401);
    expect((body as { meta: { error_code: string } }).meta.error_code).toBe("REFRESH_FAILED");
  });

  it("returns 500 for unexpected upstream failures", async () => {
    requestMock.mockRejectedValue(new Error("network down"));
    const res = await POST(req({ origin: "http://localhost:3005", ip: "10.0.0.10", body: { refresh_token: "r-1" } }));
    const { status, body } = await read(res);
    expect(status).toBe(500);
    expect((body as { meta: { error_code: string } }).meta.error_code).toBe("INTERNAL_ERROR");
  });
});
