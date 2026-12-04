import { describe, expect, it } from "vitest";
import { createCommerceScope, ScopeCoordinator, scopeHeaders } from "./index";

const one = { store_id: "store", channel_id: "web", locale: "en-US", currency: "USD" };

describe("CommerceScope coverage", () => {
  it("captures an empty coordinator as no scope at version 0", () => {
    const coordinator = new ScopeCoordinator();
    expect(coordinator.value).toBeUndefined();
    expect(coordinator.capture()).toEqual({ scope: undefined, version: 0 });
    expect(scopeHeaders(undefined)).toEqual({});
  });

  it("rejects a missing value for every scope key by name", () => {
    for (const key of ["store_id", "channel_id", "locale", "currency"] as const) {
      expect(() => createCommerceScope({ ...one, [key]: "" })).toThrow(`${key} is required`);
    }
  });

  it("capture after clear returns no scope at the new version", () => {
    const coordinator = new ScopeCoordinator();
    coordinator.set(one);
    coordinator.clear();
    expect(coordinator.capture()).toEqual({ scope: undefined, version: 2 });
    expect(coordinator.isCurrent(2)).toBe(true);
  });
});
