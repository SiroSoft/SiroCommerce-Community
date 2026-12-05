import { afterEach, describe, expect, it, vi } from "vitest";
import {
  AuthSessionCoordinator,
  browserAuthStorage,
  isValidJwt,
  type AuthStorage,
  type AuthTokens,
} from "./index";

afterEach(() => {
  vi.unstubAllGlobals();
});

const VALID = "a.eyJleHAiOjk5OTk5OTk5OTl9.c";
const tokens: AuthTokens = { token: VALID, refresh_token: "new-refresh" };

function memoryStorage(initial: Partial<{ access: string | null; refresh: string | null }> = {}): AuthStorage & {
  values: { access: string | null; refresh: string | null };
  disposed: boolean;
} {
  const values = { access: initial.access ?? null, refresh: initial.refresh ?? null };
  const state = {
    values,
    disposed: false,
    getAccessToken: () => values.access,
    setAccessToken: (token: string) => {
      values.access = token;
    },
    getRefreshToken: () => values.refresh,
    setTokens: (t: AuthTokens) => {
      values.access = t.token;
      values.refresh = t.refresh_token;
    },
    clear: () => {
      values.access = null;
      values.refresh = null;
    },
    dispose: () => {
      state.disposed = true;
    },
  };
  return state;
}

function mapStorage(values = new Map<string, string>()): Storage {
  return {
    get length() {
      return values.size;
    },
    clear: () => values.clear(),
    getItem: (key: string) => values.get(key) ?? null,
    key: (index: number) => [...values.keys()][index] ?? null,
    removeItem: (key: string) => {
      values.delete(key);
    },
    setItem: (key: string, value: string) => {
      values.set(key, value);
    },
  };
}

class FakeBroadcastChannel {
  static instances: FakeBroadcastChannel[] = [];
  onmessage: ((event: { data: unknown }) => void) | null = null;
  posted: unknown[] = [];
  closed = false;
  constructor(public readonly name: string) {
    FakeBroadcastChannel.instances.push(this);
  }
  postMessage(message: unknown): void {
    this.posted.push(message);
  }
  close(): void {
    this.closed = true;
  }
}

function fakeChannel(): void {
  FakeBroadcastChannel.instances = [];
  vi.stubGlobal("BroadcastChannel", FakeBroadcastChannel as unknown as typeof BroadcastChannel);
}

function lastChannel(): FakeBroadcastChannel {
  return FakeBroadcastChannel.instances[FakeBroadcastChannel.instances.length - 1] as FakeBroadcastChannel;
}

describe("isValidJwt coverage", () => {
  it("rejects non-strings, wrong part counts, and empty parts", () => {
    expect(isValidJwt(42)).toBe(false);
    expect(isValidJwt(null)).toBe(false);
    expect(isValidJwt(undefined)).toBe(false);
    expect(isValidJwt({})).toBe(false);
    expect(isValidJwt("a.b")).toBe(false);
    expect(isValidJwt("a.b.c.d")).toBe(false);
    expect(isValidJwt("a..c")).toBe(false);
    expect(isValidJwt("..")).toBe(false);
  });

  it("accepts a future expiry and honours an explicit now", () => {
    expect(isValidJwt(VALID)).toBe(true);
    expect(isValidJwt(VALID, 0)).toBe(true);
    expect(isValidJwt(VALID, 9_999_999_999 * 1000 + 1)).toBe(false);
  });

  it("rejects payloads that are not JSON objects with a positive finite expiry", () => {
    expect(isValidJwt("a.bm90LWpzb24.c")).toBe(false); // "not-json" — JSON.parse throws
    expect(isValidJwt("a.MTIz.c")).toBe(false); // 123 — not an object
    expect(isValidJwt("a.bnVsbA.c")).toBe(false); // null
    expect(isValidJwt("a.e30.c")).toBe(false); // {} — no exp
    expect(isValidJwt("a.eyJleHAiOjB9.c")).toBe(false); // {"exp":0}
  });

  it("rejects payloads whose base64 cannot be decoded", () => {
    expect(isValidJwt("a.!!!.c")).toBe(false);
  });

  it("decodes via Buffer when atob is unavailable", () => {
    vi.stubGlobal("atob", undefined);
    expect(isValidJwt(VALID)).toBe(true);
    expect(isValidJwt("a.!!!.c")).toBe(false);
  });
});

describe("browserAuthStorage coverage", () => {
  it("works with no window at all: memory-only, no listeners", () => {
    expect("window" in globalThis).toBe(false);
    const state = browserAuthStorage();
    expect(state.getAccessToken()).toBeNull();
    expect(state.getRefreshToken()).toBeNull();
    state.setTokens(tokens);
    expect(state.getAccessToken()).toBe(VALID);
    expect(state.getRefreshToken()).toBeNull();
    expect(() => state.dispose?.()).not.toThrow();
  });

  it("honours an explicitly provided Storage instead of window.localStorage", () => {
    const provided = new Map<string, string>();
    const windowValues = new Map<string, string>();
    vi.stubGlobal("window", {
      localStorage: mapStorage(windowValues),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage("siro_", { storage: mapStorage(provided) });
    state.setTokens(tokens);
    expect(provided.get("siro_refresh_token")).toBe("new-refresh");
    expect(provided.get("siro_access_token")).toBeUndefined();
    expect(windowValues.size).toBe(0);
    expect(state.getRefreshToken()).toBe("new-refresh");
    state.dispose?.();
  });

  it("falls back to window.localStorage when storage is explicitly null", () => {
    const windowValues = new Map<string, string>();
    vi.stubGlobal("window", {
      localStorage: mapStorage(windowValues),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage("siro_", { storage: null });
    state.setTokens(tokens);
    expect(windowValues.get("siro_refresh_token")).toBe("new-refresh");
    state.dispose?.();
  });

  it("stores a valid access token in memory and clears it for an invalid one", () => {
    const values = new Map<string, string>();
    vi.stubGlobal("window", {
      localStorage: mapStorage(values),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage();
    state.setAccessToken(VALID);
    expect(state.getAccessToken()).toBe(VALID);
    state.setAccessToken("not-a-jwt");
    expect(state.getAccessToken()).toBeNull();
    state.dispose?.();
  });

  it("honours a custom access-token validator", () => {
    const values = new Map<string, string>();
    vi.stubGlobal("window", {
      localStorage: mapStorage(values),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage("siro_", { validateAccessToken: (token) => token === "custom-ok" });
    state.setAccessToken("custom-ok");
    expect(state.getAccessToken()).toBe("custom-ok");
    state.setAccessToken(VALID);
    expect(state.getAccessToken()).toBeNull();
    state.dispose?.();
  });

  it("returns null when the stored refresh token cannot be read", () => {
    const throwing = mapStorage();
    throwing.getItem = () => {
      throw new Error("unavailable");
    };
    vi.stubGlobal("window", {
      localStorage: throwing,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage();
    expect(state.getRefreshToken()).toBeNull();
    state.dispose?.();
  });

  it("treats a blank stored refresh token as absent and clears local state", () => {
    const values = new Map<string, string>([["siro_refresh_token", "   "]]);
    vi.stubGlobal("window", {
      localStorage: mapStorage(values),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage();
    state.setAccessToken(VALID);
    expect(state.getRefreshToken()).toBeNull();
    expect(state.getAccessToken()).toBeNull();
    expect(values.has("siro_refresh_token")).toBe(false);
    state.dispose?.();
  });

  it("rejects invalid token sets", () => {
    const values = new Map<string, string>();
    vi.stubGlobal("window", {
      localStorage: mapStorage(values),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage();
    expect(() => state.setTokens({ token: "bad", refresh_token: "x" })).toThrow("Invalid auth tokens");
    expect(() => state.setTokens({ token: VALID, refresh_token: "" })).toThrow("Invalid auth tokens");
    expect(() => state.setTokens({ token: VALID, refresh_token: "   " })).toThrow("Invalid auth tokens");
    expect(() =>
      state.setTokens({ token: VALID, refresh_token: 42 as unknown as string }),
    ).toThrow("Invalid auth tokens");
    state.dispose?.();
  });

  it("does not throw when storage removal fails", () => {
    const values = new Map<string, string>([["siro_refresh_token", "refresh"]]);
    const storage = mapStorage(values);
    storage.removeItem = () => {
      throw new Error("denied");
    };
    vi.stubGlobal("window", {
      localStorage: storage,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    });
    const state = browserAuthStorage();
    expect(() => state.clear()).not.toThrow();
    state.dispose?.();
  });

  it("clears in-memory access on a refresh-token removal event and ignores other events", () => {
    const values = new Map<string, string>();
    const listeners = new Set<(event: StorageEvent) => void>();
    vi.stubGlobal("window", {
      localStorage: mapStorage(values),
      addEventListener: (_name: string, listener: (event: StorageEvent) => void) => {
        listeners.add(listener);
      },
      removeEventListener: (_name: string, listener: (event: StorageEvent) => void) => {
        listeners.delete(listener);
      },
    });
    const fire = (event: StorageEvent) => {
      for (const listener of listeners) listener(event);
    };
    const state = browserAuthStorage();
    state.setTokens(tokens);
    expect(state.getAccessToken()).toBe(VALID);

    fire({ key: "unrelated", newValue: "x" } as StorageEvent);
    expect(state.getAccessToken()).toBe(VALID);

    fire({ key: "siro_refresh_token", newValue: "rotated" } as StorageEvent);
    expect(state.getAccessToken()).toBe(VALID);

    fire({ key: "siro_logout_event", newValue: "" } as StorageEvent);
    expect(state.getAccessToken()).toBe(VALID);

    fire({ key: "siro_refresh_token", newValue: null } as StorageEvent);
    expect(state.getAccessToken()).toBeNull();

    state.setAccessToken(VALID);
    fire({ key: "siro_logout_event", newValue: "logout-1" } as StorageEvent);
    expect(state.getAccessToken()).toBeNull();
    state.dispose?.();
  });
});

describe("AuthSessionCoordinator coverage", () => {
  it("exposes tokens set through the coordinator and undefined when empty", () => {
    const state = memoryStorage();
    const auth = new AuthSessionCoordinator(state, { refresh: vi.fn() });
    expect(auth.accessToken).toBeUndefined();
    auth.setTokens(tokens);
    expect(auth.accessToken).toBe(VALID);
    expect(state.values).toEqual({ access: VALID, refresh: "new-refresh" });
    auth.dispose();
  });

  it("disposes the channel and the storage", () => {
    fakeChannel();
    const state = memoryStorage({ access: "old", refresh: "refresh" });
    const auth = new AuthSessionCoordinator(state, { refresh: vi.fn() });
    const channel = lastChannel();
    expect(channel).toBeDefined();
    auth.dispose();
    expect(channel.closed).toBe(true);
    expect(state.disposed).toBe(true);
  });

  it("works with no BroadcastChannel and no storage dispose", async () => {
    vi.stubGlobal("BroadcastChannel", undefined);
    const bare: AuthStorage = {
      getAccessToken: () => null,
      setAccessToken: () => {},
      getRefreshToken: () => null,
      setTokens: () => {},
      clear: () => {},
    };
    const auth = new AuthSessionCoordinator(bare, { refresh: vi.fn() });
    expect(() => auth.dispose()).not.toThrow();
    await expect(auth.logout()).resolves.toBeUndefined();
  });

  it("passes the abort signal through to the transport refresh", async () => {
    const controller = new AbortController();
    const refresh = vi.fn(async () => tokens);
    const state = memoryStorage({ refresh: "refresh" });
    const auth = new AuthSessionCoordinator(state, { refresh });
    await expect(auth.refresh(controller.signal)).resolves.toBe(true);
    expect(refresh).toHaveBeenCalledWith("refresh", controller.signal);
    auth.dispose();
  });

  it("runs a second refresh after the first flight settles", async () => {
    const refresh = vi.fn(async () => tokens);
    const state = memoryStorage({ refresh: "refresh" });
    const auth = new AuthSessionCoordinator(state, { refresh });
    expect(await auth.refresh()).toBe(true);
    expect(await auth.refresh()).toBe(true);
    expect(refresh).toHaveBeenCalledTimes(2);
    auth.dispose();
  });

  it("rejects invalid refresh responses and clears the session", async () => {
    const bad = memoryStorage({ access: "old", refresh: "refresh" });
    const invalid = new AuthSessionCoordinator(bad, {
      refresh: async () => ({ token: "bad", refresh_token: "x" }),
    });
    expect(await invalid.refresh()).toBe(false);
    expect(bad.values).toEqual({ access: null, refresh: null });
    invalid.dispose();

    const empty = memoryStorage({ access: "old", refresh: "refresh" });
    const missing = new AuthSessionCoordinator(empty, {
      refresh: async () => undefined as unknown as AuthTokens,
    });
    expect(await missing.refresh()).toBe(false);
    expect(empty.values).toEqual({ access: null, refresh: null });
    missing.dispose();
  });

  it("keeps the session on transient refresh failure, clears on definitive rejection", async () => {
    const transient = memoryStorage({ access: "old", refresh: "refresh" });
    const aborted = new AuthSessionCoordinator(transient, {
      refresh: async () => { throw new DOMException("aborted", "AbortError"); },
    });
    expect(await aborted.refresh()).toBe(false);
    expect(transient.values).toEqual({ access: "old", refresh: "refresh" });
    aborted.dispose();

    const serverError = memoryStorage({ access: "old", refresh: "refresh" });
    const fivexx = new AuthSessionCoordinator(serverError, {
      refresh: async () => { throw Object.assign(new Error("boom"), { status: 503 }); },
    });
    expect(await fivexx.refresh()).toBe(false);
    expect(serverError.values).toEqual({ access: "old", refresh: "refresh" });
    fivexx.dispose();

    const rejected = memoryStorage({ access: "old", refresh: "refresh" });
    const unauthorized = new AuthSessionCoordinator(rejected, {
      refresh: async () => { throw Object.assign(new Error("expired"), { status: 401 }); },
    });
    expect(await unauthorized.refresh()).toBe(false);
    expect(rejected.values).toEqual({ access: null, refresh: null });
    unauthorized.dispose();
  });

  it("does not let a stale refresh response overwrite a rotated token", async () => {
    const state = memoryStorage({ access: "old", refresh: "old-refresh" });
    let resolve!: (value: AuthTokens) => void;
    const auth = new AuthSessionCoordinator(state, {
      refresh: () => new Promise<AuthTokens>((r) => { resolve = r; }),
    });
    const pending = auth.refresh();
    // The stored token rotates out-of-band without bumping the generation.
    state.setTokens({ token: VALID, refresh_token: "rotated-refresh" });
    resolve({ token: "stale", refresh_token: "stale-refresh" });
    expect(await pending).toBe(false);
    expect(state.values).toEqual({ access: VALID, refresh: "rotated-refresh" });
    auth.dispose();
  });

  it("does not clear a newer session when a pending refresh fails after logout", async () => {
    const state = memoryStorage({ access: "old", refresh: "old-refresh" });
    let reject!: (reason: unknown) => void;
    const auth = new AuthSessionCoordinator(state, {
      refresh: () => new Promise<AuthTokens>((_r, rj) => { reject = rj; }),
    });
    const pending = auth.refresh();
    await auth.logout();
    auth.setTokens({ token: VALID, refresh_token: "new-refresh" });
    reject(new Error("expired"));
    expect(await pending).toBe(false);
    expect(state.values).toEqual({ access: VALID, refresh: "new-refresh" });
    auth.dispose();
  });

  it("logs out without a remote logout method", async () => {
    const state = memoryStorage({ access: "access", refresh: "refresh" });
    const auth = new AuthSessionCoordinator(state, { refresh: vi.fn() });
    await expect(auth.logout()).resolves.toBeUndefined();
    expect(state.values).toEqual({ access: null, refresh: null });
    auth.dispose();
  });

  it("does not clear a session set while remote logout is in flight", async () => {
    fakeChannel();
    const state = memoryStorage({ access: "old", refresh: "old-refresh" });
    let resolveLogout!: () => void;
    const logout = vi.fn(() => new Promise<void>((r) => { resolveLogout = r; }));
    const auth = new AuthSessionCoordinator(state, { refresh: vi.fn(), logout });
    const channel = lastChannel();
    const pending = auth.logout();
    auth.setTokens({ token: VALID, refresh_token: "new-refresh" });
    resolveLogout();
    await pending;
    expect(state.values).toEqual({ access: VALID, refresh: "new-refresh" });
    expect(channel.posted).toEqual([{ type: "logout" }]);
    auth.dispose();
  });

  it("clears local state on logout broadcast messages and ignores other messages", () => {
    fakeChannel();
    const state = memoryStorage({ access: "access", refresh: "refresh" });
    const auth = new AuthSessionCoordinator(state, { refresh: vi.fn() });
    const channel = lastChannel();
    const onmessage = channel.onmessage;
    expect(onmessage).not.toBeNull();

    onmessage!({ data: "other" });
    expect(state.values.access).toBe("access");
    onmessage!({ data: { type: "other" } });
    expect(state.values.access).toBe("access");
    onmessage!({ data: { type: "logout" } });
    expect(state.values).toEqual({ access: null, refresh: null });

    state.setTokens(tokens);
    onmessage!({ data: "logout" });
    expect(state.values).toEqual({ access: null, refresh: null });
    auth.dispose();
  });
});
