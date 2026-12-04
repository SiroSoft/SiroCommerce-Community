import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { useAuthStore } from "@/store/auth.store";
import { STORAGE_KEYS } from "@/lib/constants";

const user = { id: 1, name: "Ada", email: "ada@example.test", role: "admin", status: "active" } as never;

beforeEach(() => {
  localStorage.clear();
  useAuthStore.setState({ user: null, isAuthenticated: false });
});

afterEach(() => {
  vi.restoreAllMocks();
  localStorage.clear();
});

describe("auth store gaps", () => {
  it("clears the persisted session when storage throws on save", () => {
    localStorage.setItem(STORAGE_KEYS.ACCESS_TOKEN, "tok-1");
    const setItemSpy = vi.spyOn(Storage.prototype, "setItem");
    setItemSpy.mockImplementation(() => {
      throw new Error("quota exceeded");
    });
    const header = Buffer.from(JSON.stringify({ alg: "none" })).toString("base64url");
    const payload = Buffer.from(JSON.stringify({ exp: Math.floor(Date.now() / 1000) + 3600 })).toString("base64url");
    const token = `${header}.${payload}.sig`;
    expect(useAuthStore.getState().login(user, token, "refresh-1")).toBe(true);
    expect(localStorage.getItem(STORAGE_KEYS.USER)).toBeNull();
    expect(localStorage.getItem(STORAGE_KEYS.ACCESS_TOKEN)).toBeNull();
    expect(useAuthStore.getState().user).toBe(user);
  });
});
