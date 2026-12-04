import { describe, expect, it, vi } from "vitest";
import { ApiClientError, normalizeEnvelope, RequestCoordinator } from "./index";

const envelope = (success = true, data: unknown = { id: 1 }, meta: Record<string, unknown> = {}) => ({
  success,
  message: success ? "ok" : "bad",
  ...(success ? { data } : {}),
  meta,
});
const response = (status: number, body: unknown, headers: Record<string, string> = {}) =>
  new Response(body === "malformed" ? "{" : JSON.stringify(body), { status, headers });
const transport = (responses: Response[]) => {
  const calls: Array<{ url: string; init: RequestInit }> = [];
  const fetch = vi.fn(async (url: string | URL, init?: RequestInit) => {
    calls.push({ url: String(url), init: init ?? {} });
    return responses.shift()!;
  });
  return { fetch: fetch as typeof globalThis.fetch, calls };
};
const headersOf = (call: { init: RequestInit }) => call.init.headers as Record<string, string>;

describe("ApiClientError coverage", () => {
  it("uses the generic message and no error fields for a success envelope", () => {
    const error = new ApiClientError(503, { success: true, data: null, meta: { trace: "t" } }, "corr-x");
    expect(error.message).toBe("Request failed with status 503");
    expect(error.name).toBe("ApiClientError");
    expect(error.status).toBe(503);
    expect(error.errorCode).toBeUndefined();
    expect(error.errors).toBeUndefined();
    expect(error.correlationId).toBe("corr-x");
    expect(error.metadata).toEqual({ trace: "t" });
  });

  it("keeps envelope error fields for a failure envelope", () => {
    const error = new ApiClientError(422, envelope(false, undefined, { error_code: "BAD", errors: { sku: ["Duplicate"] } }));
    expect(error.message).toBe("bad");
    expect(error.errorCode).toBe("BAD");
    expect(error.errors).toEqual({ sku: ["Duplicate"] });
  });
});

describe("normalizeEnvelope coverage", () => {
  it("fails closed for non-object bodies", () => {
    expect(normalizeEnvelope(null)).toEqual({ ok: false, message: "Request failed", errorCode: undefined, errors: undefined, meta: {} });
    expect(normalizeEnvelope("string")).toEqual({ ok: false, message: "Request failed", errorCode: undefined, errors: undefined, meta: {} });
    expect(normalizeEnvelope(undefined)).toEqual({ ok: false, message: "Request failed", errorCode: undefined, errors: undefined, meta: {} });
  });

  it("defaults missing meta, message, and error code", () => {
    expect(normalizeEnvelope({ success: true, data: 1 })).toEqual({ ok: true, data: 1, meta: {} });
    expect(normalizeEnvelope({ success: false })).toEqual({ ok: false, message: "Request failed", errorCode: undefined, errors: undefined, meta: {} });
    expect(normalizeEnvelope({ success: false, message: 42, meta: {} })).toMatchObject({ ok: false, message: "Request failed" });
    expect(normalizeEnvelope({ success: false, message: "x", meta: { error_code: 123 } })).toMatchObject({ ok: false, errorCode: undefined });
    expect(normalizeEnvelope({ success: true, data: 1, meta: "nope" })).toEqual({ ok: true, data: 1, meta: {} });
  });

  it("keeps only well-formed string-array error entries", () => {
    expect(
      normalizeEnvelope({
        success: false,
        message: "x",
        meta: {
          errors: {
            email: ["Required"],
            bad: "not-an-array",
            mixed: ["ok", 1],
            empty: [],
          },
        },
      }),
    ).toEqual({
      ok: false,
      message: "x",
      errorCode: undefined,
      errors: { email: ["Required"], empty: [] },
      meta: {
        errors: {
          email: ["Required"],
          bad: "not-an-array",
          mixed: ["ok", 1],
          empty: [],
        },
      },
    });
    expect(normalizeEnvelope({ success: false, message: "x", meta: { errors: "nope" } })).toMatchObject({
      ok: false,
      errors: undefined,
    });
  });
});

describe("RequestCoordinator coverage", () => {
  it("sends a 204 as a synthetic success envelope", async () => {
    const t = transport([new Response(null, { status: 204, headers: { "X-Correlation-Id": "c204" } })]);
    const result = await new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch }).request("/empty");
    expect(result).toMatchObject({ status: 204, correlationId: "c204", body: { success: true, message: "", data: undefined, meta: {} }, metadata: {} });
  });

  it("passes FormData through without a JSON content type", async () => {
    const form = new FormData();
    form.append("file", new Blob(["x"]), "x.txt");
    const t = transport([response(200, envelope())]);
    await new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch }).request("/upload", { method: "POST", body: form });
    expect(t.calls[0].init.body).toBe(form);
    expect(headersOf(t.calls[0])).not.toHaveProperty("Content-Type");
  });

  it("omits the JSON content type for a POST with no body", async () => {
    const t = transport([response(200, envelope())]);
    await new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch }).request("/ping", { method: "POST" });
    expect(t.calls[0].init.body).toBeUndefined();
    expect(headersOf(t.calls[0])).not.toHaveProperty("Content-Type");
  });

  it("uses the default v1 accept version and no correlation id when absent", async () => {
    const t = transport([response(200, envelope())]);
    const result = await new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch }).request("/ping");
    expect(headersOf(t.calls[0]).Accept).toBe("application/json; version=v1");
    expect(headersOf(t.calls[0])["X-Correlation-Id"]).toMatch(/^req_/);
    expect(result.correlationId).toBeUndefined();
  });

  it("skips undefined query values and serializes 0 and true", async () => {
    const t = transport([response(200, envelope())]);
    await new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch }).request("/list", {
      query: { skip: undefined, zero: 0, yes: true },
    });
    expect(t.calls[0].url).toBe("https://api.test/list?zero=0&yes=true");
  });

  it("merges dynamic default headers and request token over the stored token", async () => {
    const t = transport([response(200, envelope())]);
    await new RequestCoordinator({
      baseUrl: "https://api.test",
      fetch: t.fetch,
      getAccessToken: () => "stored",
      getDefaultHeaders: () => ({ "X-Dynamic": "d" }),
    }).request("/ping", { accessToken: "request-token" });
    expect(headersOf(t.calls[0])).toMatchObject({ "X-Dynamic": "d", Authorization: "Bearer request-token" });
  });

  it("sends no Authorization header when the token getter returns undefined", async () => {
    const t = transport([response(200, envelope())]);
    await new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch, getAccessToken: () => undefined }).request("/ping");
    expect(headersOf(t.calls[0])).not.toHaveProperty("Authorization");
  });

  it("passes credentials through and lets the request override the options", async () => {
    const t = transport([response(200, envelope()), response(200, envelope())]);
    const client = new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch, credentials: "include" });
    await client.request("/a");
    expect(t.calls[0].init.credentials).toBe("include");
    await client.request("/b", { credentials: "omit" });
    expect(t.calls[1].init.credentials).toBe("omit");
  });

  it("does not require CSRF for cookie-authenticated reads or non-include writes", async () => {
    const t = transport([response(200, envelope()), response(200, envelope())]);
    const client = new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch, credentials: "include" });
    await expect(client.request("/read")).resolves.toMatchObject({ status: 200 });
    const other = transport([response(200, envelope())]);
    await expect(
      new RequestCoordinator({ baseUrl: "https://api.test", fetch: other.fetch, credentials: "same-origin" }).request("/write", { method: "POST", body: {} }),
    ).resolves.toMatchObject({ status: 200 });
    expect(other.fetch).toHaveBeenCalledTimes(1);
  });

  it("sends the CSRF token from the request and from the options getter", async () => {
    const byRequest = transport([response(200, envelope())]);
    await new RequestCoordinator({ baseUrl: "https://api.test", fetch: byRequest.fetch, credentials: "include" }).request("/write", {
      method: "POST",
      body: {},
      csrfToken: "csrf-req",
    });
    expect(headersOf(byRequest.calls[0])["X-CSRF-Token"]).toBe("csrf-req");

    const byGetter = transport([response(200, envelope())]);
    await new RequestCoordinator({
      baseUrl: "https://api.test",
      fetch: byGetter.fetch,
      credentials: "include",
      getCsrfToken: () => "csrf-opt",
    }).request("/write", { method: "POST", body: {} });
    expect(headersOf(byGetter.calls[0])["X-CSRF-Token"]).toBe("csrf-opt");
  });

  it("rejects CSRF_REQUIRED when the options getter returns no token", async () => {
    const t = transport([response(200, envelope())]);
    const client = new RequestCoordinator({
      baseUrl: "https://api.test",
      fetch: t.fetch,
      credentials: "include",
      getCsrfToken: () => undefined,
    });
    await expect(client.request("/write", { method: "POST", body: {} })).rejects.toMatchObject({ errorCode: "CSRF_REQUIRED" });
    expect(t.fetch).not.toHaveBeenCalled();
  });

  it("reports a generic message when an HTTP error carries a success envelope", async () => {
    const t = transport([response(500, envelope(true, { id: 1 }))]);
    await expect(new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch }).request("/boom")).rejects.toMatchObject({
      status: 500,
      message: "Request failed with status 500",
      errorCode: undefined,
      errors: undefined,
    });
  });

  it("propagates non-ApiClientError failures without retrying", async () => {
    const failing = vi.fn(async () => {
      throw new TypeError("network down");
    }) as typeof globalThis.fetch;
    const onUnauthorized = vi.fn(async () => true);
    await expect(new RequestCoordinator({ baseUrl: "https://api.test", fetch: failing, onUnauthorized }).request("/x")).rejects.toThrow("network down");
    expect(onUnauthorized).not.toHaveBeenCalled();
  });

  it("does not refresh when retry is false or no handler is configured", async () => {
    const onUnauthorized = vi.fn(async () => true);
    const refused = transport([response(401, envelope(false))]);
    await expect(
      new RequestCoordinator({ baseUrl: "https://api.test", fetch: refused.fetch, onUnauthorized }).request("/x", { retry: false }),
    ).rejects.toMatchObject({ status: 401 });
    expect(onUnauthorized).not.toHaveBeenCalled();

    const bare = transport([response(401, envelope(false))]);
    await expect(new RequestCoordinator({ baseUrl: "https://api.test", fetch: bare.fetch }).request("/x")).rejects.toMatchObject({ status: 401 });
    expect(bare.fetch).toHaveBeenCalledTimes(1);
  });

  it("keeps an explicit correlation id across the 401 retry", async () => {
    const t = transport([response(401, envelope(false)), response(200, envelope(true, { ok: true }))]);
    const client = new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch, onUnauthorized: async () => true });
    await client.request("/item", { correlationId: "corr-9" });
    expect(headersOf(t.calls[0])["X-Correlation-Id"]).toBe("corr-9");
    expect(headersOf(t.calls[1])["X-Correlation-Id"]).toBe("corr-9");
  });

  it("reuses the error response correlation id across the 401 retry", async () => {
    const t = transport([
      response(401, envelope(false), { "X-Correlation-Id": "corr-resp" }),
      response(200, envelope(true, { ok: true })),
    ]);
    const client = new RequestCoordinator({ baseUrl: "https://api.test", fetch: t.fetch, onUnauthorized: async () => true });
    await client.request("/item");
    expect(headersOf(t.calls[1])["X-Correlation-Id"]).toBe("corr-resp");
  });
});
