import "@testing-library/jest-dom/vitest";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import api, { clearApiScope, fetchWithAuth, session, setApiScope } from "@/services/api";
import { authStorage } from "@/services/auth-storage";
import { useAuthStore } from "@/store/auth.store";

function jwt(expSecondsFromNow = 3600): string {
  const payload = btoa(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + expSecondsFromNow })).replace(/=+$/, "");
  return `eyJhbGciOiJub25lIn0.${payload}.signature`;
}

function envelope(data: unknown, status = 200) {
  return new Response(JSON.stringify({ success: true, message: "ok", data, meta: {} }), { status });
}

function unauthorized() {
  return new Response(JSON.stringify({ success: false, message: "unauthorized", data: null }), { status: 401 });
}

let fetchCalls: string[] = [];
let fetchImpl: (input: string) => Promise<Response>;

beforeEach(() => {
  fetchCalls = [];
  authStorage.clear();
  clearApiScope();
  const originalFetch = globalThis.fetch;
  globalThis.fetch = (async (input: unknown) => {
    const url = String(input);
    fetchCalls.push(url);
    return fetchImpl(url);
  }) as typeof fetch;
  (globalThis as unknown as { __restoreFetch: unknown }).__restoreFetch = originalFetch;
});

afterEach(() => {
  globalThis.fetch = (globalThis as unknown as { __restoreFetch: typeof fetch }).__restoreFetch;
  authStorage.clear();
  clearApiScope();
  vi.restoreAllMocks();
});

function login(refreshToken = "refresh-1") {
  session.setTokens({ token: jwt(), refresh_token: refreshToken });
}

describe("services/api session refresh and logout", () => {
  it("refreshes tokens and stores the new pair", async () => {
    login("refresh-a");
    fetchImpl = async (url) => {
      if (url.includes("/api/auth/refresh")) return envelope({ token: jwt(), refresh_token: "refresh-b", token_type: "Bearer", expires_in: 3600 });
      return envelope({});
    };
    expect(await session.refresh()).toBe(true);
    expect(session.accessToken).toBeTruthy();
    expect(fetchCalls.some((u) => u.includes("/api/auth/refresh"))).toBe(true);
  });

  it("returns false when the refresh response has no tokens", async () => {
    login("refresh-b");
    fetchImpl = async () => envelope({});
    expect(await session.refresh()).toBe(false);
    expect(session.accessToken).toBeUndefined();
  });

  it("returns false when the refresh completes after logout", async () => {
    login("refresh-c");
    let releaseRefresh!: (res: Response) => void;
    const refreshGate = new Promise<Response>((resolve) => { releaseRefresh = resolve; });
    fetchImpl = async (url) => {
      if (url.includes("/api/auth/refresh")) return refreshGate;
      if (url.includes("/api/auth/logout")) return envelope({});
      return envelope({});
    };
    const refreshing = session.refresh();
    await session.logout();
    releaseRefresh(envelope({ token: jwt(), refresh_token: "refresh-d" }));
    expect(await refreshing).toBe(false);
  });

  it("posts to the logout endpoint when an access token exists", async () => {
    login("refresh-e");
    fetchImpl = async () => envelope({});
    await session.logout();
    expect(fetchCalls.some((u) => u.includes("/api/auth/logout"))).toBe(true);
    expect(session.accessToken).toBeUndefined();
  });

  it("skips the logout endpoint when there is no access token", async () => {
    fetchImpl = async () => envelope({});
    await session.logout();
    expect(fetchCalls).toHaveLength(0);
  });
});

describe("fetchWithAuth", () => {
  it("refreshes on 401 and retries the request", async () => {
    login("refresh-f");
    let targetCalls = 0;
    fetchImpl = async (url) => {
      if (url.includes("/api/auth/refresh")) return envelope({ token: jwt(), refresh_token: "refresh-g" });
      targetCalls += 1;
      return targetCalls === 1 ? unauthorized() : envelope({ ok: true });
    };
    const response = await fetchWithAuth("/api/probe");
    expect(response.status).toBe(200);
    expect(targetCalls).toBe(2);
  });

  it("returns the 401 when no refresh token is stored", async () => {
    fetchImpl = async () => unauthorized();
    const response = await fetchWithAuth("/api/probe");
    expect(response.status).toBe(401);
  });
});

describe("api request paths", () => {
  it("appends params to a path that already has a query string", async () => {
    let seenUrl = "";
    fetchImpl = async (url) => {
      seenUrl = url;
      return envelope({ hello: "world" });
    };
    const res = await api.get("/api/items?y=1", { params: { a: "1", b: undefined, c: null } });
    expect(seenUrl).toContain("y=1&a=1");
    expect(seenUrl).not.toContain("b=");
    expect(res.data).toEqual({ success: true, message: "ok", data: { hello: "world" }, meta: {} });
  });

  it("throws when the response belongs to an outdated scope", async () => {
    setApiScope({ store_id: "s1", channel_id: "c1", locale: "en", currency: "USD" });
    let release!: (res: Response) => void;
    const gate = new Promise<Response>((resolve) => { release = resolve; });
    fetchImpl = async () => gate;
    const pending = api.get("/api/items");
    // Change the scope while the request is in flight.
    setApiScope({ store_id: "s2", channel_id: "c1", locale: "en", currency: "USD" });
    release(envelope({ hello: "world" }));
    await expect(pending).rejects.toThrow("The response belongs to an outdated commerce scope");
  });

  it("retries after a 401 when the session refresh succeeds", async () => {
    login("refresh-h");
    let targetCalls = 0;
    fetchImpl = async (url) => {
      if (url.includes("/api/auth/refresh")) return envelope({ token: jwt(), refresh_token: "refresh-i" });
      targetCalls += 1;
      return targetCalls === 1 ? unauthorized() : envelope({ value: 42 });
    };
    const res = await api.get("/api/items");
    expect(targetCalls).toBe(2);
    expect((res.data as { data: { value: number } }).data.value).toBe(42);
  });

  it("signs out through the store when refresh is unavailable on a 401", async () => {
    const logoutSpy = vi.fn();
    const originalLogout = useAuthStore.getState().logout;
    useAuthStore.setState({ logout: logoutSpy });
    fetchImpl = async () => unauthorized();
    await expect(api.get("/api/items")).rejects.toMatchObject({ status: 401 });
    expect(logoutSpy).toHaveBeenCalledTimes(1);
    useAuthStore.setState({ logout: originalLogout });
  });

  it("keeps the session when the refresh request fails transiently on a 401", async () => {
    login("refresh-j");
    const logoutSpy = vi.fn();
    const originalLogout = useAuthStore.getState().logout;
    useAuthStore.setState({ logout: logoutSpy });
    fetchImpl = async (url) => {
      if (url.includes("/api/auth/refresh")) return Promise.reject(new Error("network down"));
      return unauthorized();
    };
    await expect(api.get("/api/items")).rejects.toMatchObject({ status: 401 });
    expect(logoutSpy).not.toHaveBeenCalled();
    useAuthStore.setState({ logout: originalLogout });
  });

  it("runs the unauthorized catch path when the store logout throws mid-refresh", async () => {
    const originalLogout = useAuthStore.getState().logout;
    const logoutSpy = vi.fn()
      .mockImplementationOnce(() => { throw new Error("logout crashed"); })
      .mockImplementation(() => undefined);
    useAuthStore.setState({ logout: logoutSpy as never });
    fetchImpl = async () => unauthorized();
    await expect(api.get("/api/items")).rejects.toMatchObject({ status: 401 });
    expect(logoutSpy).toHaveBeenCalledTimes(1);
    useAuthStore.setState({ logout: originalLogout });
  });

  it("sends post, put, patch and delete through the request wrapper", async () => {
    fetchImpl = async () => envelope({ ok: true });
    const posted = await api.post("/api/items", { name: "x" });
    expect((posted.data as { data: { ok: boolean } }).data.ok).toBe(true);
    const put = await api.put("/api/items/1", { name: "y" });
    expect(put.status).toBe(200);
    const patched = await api.patch("/api/items/1", { name: "z" });
    expect(patched.status).toBe(200);
    const deleted = await api.delete("/api/items/1");
    expect(deleted.status).toBe(200);
    expect(fetchCalls.filter((u) => u.includes("/api/items"))).toHaveLength(4);
  });
});
