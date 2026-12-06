import "@testing-library/jest-dom/vitest";
import { cleanup, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const apiGet = vi.fn();
const setApiScope = vi.fn();
vi.mock("@/services/api", () => ({
  default: { get: (...args: unknown[]) => apiGet(...args) },
  setApiScope: (...args: unknown[]) => setApiScope(...args),
}));

import { AdminScopeSwitcher } from "@/components/admin-scope-switcher";
import {
  deriveDefaultScope,
  orderScopeCandidates,
  readPersistedScopeId,
} from "@/lib/admin-scope";

const reload = vi.fn();

beforeEach(() => {
  vi.clearAllMocks();
  window.HTMLElement.prototype.scrollIntoView = () => {};
  window.localStorage.clear();
  window.sessionStorage.clear();
  Object.defineProperty(window, "location", {
    value: { ...window.location, reload },
    writable: true,
  });
});

afterEach(() => {
  cleanup();
  window.localStorage.clear();
  window.sessionStorage.clear();
});

/** Route the mocked API by path + probed scope, like the real backend. */
function mockBackend({
  stores,
  channels,
  productTotals = {},
  orders = {},
}: {
  stores: unknown[];
  channels: Record<string, unknown[]>;
  /** "store:channel:currency" -> product total in that scope. */
  productTotals?: Record<string, number>;
  /** "store:channel" -> first order row in that scope. */
  orders?: Record<string, { currency?: string }>;
}) {
  apiGet.mockImplementation(async (path: string, options?: { scope?: Record<string, string> }) => {
    if (path === "/api/admin/stores") return { data: { data: stores } };
    const channelMatch = path.match(/^\/api\/admin\/stores\/(.+)\/channels$/);
    if (channelMatch) return { data: { data: channels[decodeURIComponent(channelMatch[1])] ?? [] } };
    const scope = options?.scope ?? {};
    if (path === "/api/admin/products") {
      const total = productTotals[`${scope.store_id}:${scope.channel_id}:${scope.currency}`] ?? 0;
      return { data: { data: total ? [{ id: "p1" }] : [], meta: { total } } };
    }
    if (path === "/api/admin/orders") {
      const first = orders[`${scope.store_id}:${scope.channel_id}`];
      return { data: { data: first ? [first] : [], meta: { total: first ? 1 : 0 } } };
    }
    throw new Error(`unexpected path ${path}`);
  });
}

const demoStores = [{ id: "default", code: "default", name: "Default Store", status: "active", is_default: true }];
const demoChannels = {
  default: [
    { id: "default", code: "default", name: "Default Channel", status: "active", is_default: true },
    { id: "web", code: "web", name: "Web Storefront", status: "active", is_default: false },
  ],
};

describe("admin default scope derivation", () => {
  it("first login lands on the backend scope that holds data (demo VND), persists it and reloads once", async () => {
    mockBackend({
      stores: demoStores,
      channels: demoChannels,
      productTotals: { "default:default:VND": 12 },
      orders: { "default:default": { currency: "VND" } },
    });
    render(<AdminScopeSwitcher />);

    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(window.localStorage.getItem("siro_store_id")).toBe("default");
    expect(window.localStorage.getItem("siro_channel_id")).toBe("default");
    expect(window.localStorage.getItem("siro_currency")).toBe("VND");
    expect(setApiScope).toHaveBeenCalledWith(
      expect.objectContaining({ store_id: "default", channel_id: "default", currency: "VND" }),
    );
    expect(await screen.findByText("Default Store / Default Channel / VND")).toBeVisible();
  });

  it("prefers the web channel when only it holds data", async () => {
    mockBackend({
      stores: demoStores,
      channels: demoChannels,
      productTotals: { "default:web:USD": 5 },
    });
    render(<AdminScopeSwitcher />);

    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(window.localStorage.getItem("siro_channel_id")).toBe("web");
    expect(window.localStorage.getItem("siro_currency")).toBe("USD");
  });

  it("uses the order currency when a scope holds orders but no products", async () => {
    mockBackend({
      stores: demoStores,
      channels: demoChannels,
      orders: { "default:web": { currency: "USD" } },
    });
    render(<AdminScopeSwitcher />);

    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(window.localStorage.getItem("siro_channel_id")).toBe("web");
    expect(window.localStorage.getItem("siro_currency")).toBe("USD");
  });

  it("applies the backend default store/channel when no scope holds data yet", async () => {
    mockBackend({ stores: demoStores, channels: demoChannels });
    render(<AdminScopeSwitcher />);

    await waitFor(() => expect(reload).toHaveBeenCalledTimes(1));
    expect(window.localStorage.getItem("siro_store_id")).toBe("default");
    expect(window.localStorage.getItem("siro_channel_id")).toBe("default");
    expect(window.localStorage.getItem("siro_currency")).toBe("VND");
  });

  it("keeps the static fallback and persists nothing when the backend has no scopes", async () => {
    mockBackend({ stores: [], channels: {} });
    render(<AdminScopeSwitcher />);

    expect(await screen.findByText("Default / default / USD")).toBeVisible();
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith("/api/admin/stores"));
    expect(readPersistedScopeId(window.localStorage)).toBeNull();
    expect(reload).not.toHaveBeenCalled();
  });

  it("keeps the static fallback and persists nothing when the API errors", async () => {
    apiGet.mockRejectedValue(new Error("backend down"));
    render(<AdminScopeSwitcher />);

    expect(await screen.findByText("Default / default / USD")).toBeVisible();
    await waitFor(() => expect(apiGet).toHaveBeenCalled());
    expect(readPersistedScopeId(window.localStorage)).toBeNull();
    expect(reload).not.toHaveBeenCalled();
  });

  it("never overrides a persisted operator choice, even when data lives elsewhere", async () => {
    window.localStorage.setItem("siro_store_id", "default");
    window.localStorage.setItem("siro_channel_id", "web");
    window.localStorage.setItem("siro_currency", "USD");
    mockBackend({
      stores: demoStores,
      channels: demoChannels,
      productTotals: { "default:default:VND": 12 },
    });
    render(<AdminScopeSwitcher />);

    expect(await screen.findByText("Default Store / Web Storefront / USD")).toBeVisible();
    expect(window.localStorage.getItem("siro_channel_id")).toBe("web");
    expect(window.localStorage.getItem("siro_currency")).toBe("USD");
    expect(reload).not.toHaveBeenCalled();
    const probed = apiGet.mock.calls.map(([path]) => path);
    expect(probed).not.toContain("/api/admin/products");
    expect(probed).not.toContain("/api/admin/orders");
  });

  it("shows a persisted scope the backend no longer lists instead of a scope it is not sending", async () => {
    window.localStorage.setItem("siro_store_id", "gone-store");
    window.localStorage.setItem("siro_channel_id", "gone-channel");
    window.localStorage.setItem("siro_currency", "EUR");
    mockBackend({ stores: demoStores, channels: demoChannels });
    render(<AdminScopeSwitcher />);

    expect(await screen.findByText("gone-store / gone-channel / EUR")).toBeVisible();
    expect(readPersistedScopeId(window.localStorage)).toBe("gone-store:gone-channel:EUR");
    expect(reload).not.toHaveBeenCalled();
  });
});

describe("admin-scope helpers", () => {
  it("orders candidates by default store, default channel, then web", () => {
    const candidates = orderScopeCandidates(
      [
        { id: "outlet", name: "Outlet" },
        { id: "main", name: "Main", is_default: true },
      ],
      new Map([
        ["outlet", [{ id: "pos" }]],
        ["main", [{ id: "pos" }, { id: "web", code: "web" }, { id: "default", is_default: true }]],
      ]),
    );
    expect(candidates).toEqual([
      { storeId: "main", channelId: "default" },
      { storeId: "main", channelId: "web" },
      { storeId: "main", channelId: "pos" },
      { storeId: "outlet", channelId: "pos" },
    ]);
  });

  it("treats partial persisted keys as no choice", () => {
    window.localStorage.setItem("siro_currency", "USD");
    expect(readPersistedScopeId(window.localStorage)).toBeNull();
  });

  it("returns null when a probe fails so nothing is persisted on a guess", async () => {
    await expect(
      deriveDefaultScope([{ storeId: "default", channelId: "default" }], async () => {
        throw new Error("probe down");
      }),
    ).resolves.toBeNull();
    await expect(deriveDefaultScope([], async () => "VND")).resolves.toBeNull();
  });
});
