import "@testing-library/jest-dom/vitest";
import { readdirSync, readFileSync } from "node:fs";
import { join } from "node:path";
import { beforeEach, describe, expect, it } from "vitest";
import { getSlotRegistry, resetSlotRegistry } from "@/slots";
import { PLUGIN_SLOT_REGISTRY } from "@/plugins/registry";
import { GIFT_CARDS_PRO_AVAILABLE } from "@/plugins/gift-cards-pro/register";
import { registerAllPluginSlots } from "@/plugins/SlotPluginBootstrap";
import { registerLoyaltyPoints } from "@/plugins/loyalty-points/register";
import { registerProductCompare } from "@/plugins/product-compare/register";

/**
 * B1: in trees without the Pro storefront module (Community mirror) the
 * Pro entry is absent from the registry by design, so the expected slot
 * contents drop the `siro/gift-cards-pro` rows there. In trees that ship
 * Pro this is the identity function and the expectations are unchanged.
 */
function withoutProRows<T extends { id: string }>(rows: readonly T[]): T[] {
  return GIFT_CARDS_PRO_AVAILABLE
    ? [...rows]
    : rows.filter((row) => row.id !== "siro/gift-cards-pro");
}
import { registerWishlistSharing } from "@/plugins/wishlist-sharing/register";

/**
 * PLAN §2.2: the storefront slot registry is data-driven from the backend
 * manifests. This test enforces the mapping three ways:
 *   backend manifest.json `slots.storefront`
 *     <-> `PLUGIN_SLOT_REGISTRY` entry (extension id + slot + priority)
 *     <-> the plugin module's register fn (actual slot + id + priority).
 * Adding a plugin = one module + one registry entry; the bootstrap and core
 * components are never edited for registration.
 */

const BACKEND_EXTENSIONS_DIR = join(
  process.cwd(),
  "..",
  "..",
  "backend",
  "app",
  "Extensions",
  "Siro",
);

interface BackendManifest {
  id: string;
  slots?: { storefront?: unknown };
}

function backendManifests(): BackendManifest[] {
  const out: BackendManifest[] = [];
  for (const dir of readdirSync(BACKEND_EXTENSIONS_DIR)) {
    const path = join(BACKEND_EXTENSIONS_DIR, dir, "manifest.json");
    try {
      out.push(JSON.parse(readFileSync(path, "utf-8")) as BackendManifest);
    } catch {
      // Not every directory ships a manifest; only manifest-backed ones count.
    }
  }
  return out;
}

describe("plugin slot registry (PLAN §2.2)", () => {
  beforeEach(() => {
    resetSlotRegistry();
  });

  it("registers each entry on the exact slot, id and priority it declares", () => {
    for (const entry of PLUGIN_SLOT_REGISTRY) {
      resetSlotRegistry();
      entry.register();
      const registrations = getSlotRegistry()[entry.slot] ?? [];
      expect(registrations).toHaveLength(1);
      expect(registrations[0]?.id).toBe(entry.extensionId);
      expect(registrations[0]?.priority).toBe(entry.priority);
    }
  });

  it("matches every entry to its backend manifest slots.storefront", () => {
    const manifests = backendManifests();
    expect(manifests.length).toBeGreaterThan(0);
    for (const entry of PLUGIN_SLOT_REGISTRY) {
      const manifest = manifests.find((item) => item.id === entry.extensionId);
      expect(
        manifest,
        `no backend manifest.json for registry entry ${entry.extensionId}`,
      ).toBeDefined();
      const storefront = manifest?.slots?.storefront;
      expect(Array.isArray(storefront)).toBe(true);
      expect(storefront).toContain(entry.slot);
    }
  });

  it("covers every backend manifest that declares a storefront slot", () => {
    const manifests = backendManifests();
    const covered = new Set(PLUGIN_SLOT_REGISTRY.map((entry) => entry.extensionId));
    for (const manifest of manifests) {
      const storefront = manifest.slots?.storefront;
      if (!Array.isArray(storefront) || storefront.length === 0) continue;
      expect(
        covered.has(manifest.id),
        `backend manifest ${manifest.id} declares storefront slots ${JSON.stringify(storefront)} but has no registry entry`,
      ).toBe(true);
    }
  });

  it("has no duplicate extension ids", () => {
    const ids = PLUGIN_SLOT_REGISTRY.map((entry) => entry.extensionId);
    expect(new Set(ids).size).toBe(ids.length);
  });

  it("registerAllPluginSlots registers the legacy plugins plus gift cards in the intended order (X-06)", () => {
    resetSlotRegistry();
    registerAllPluginSlots();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("cart")).toEqual([
      { id: "siro/cart-estimator", priority: 100 },
      { id: "siro/free-shipping-banner", priority: 100 },
      { id: "siro/gift-cards", priority: 100 },
      { id: "siro/loyalty-points", priority: 100 },
      { id: "siro/preorder-sales", priority: 100 },
      { id: "siro/frequently-bought-together", priority: 110 },
      { id: "siro/table-rate-shipping", priority: 115 },
      { id: "siro/intl-carriers", priority: 120 },
      { id: "siro/shippo-shipping", priority: 125 },
    ]);
    expect(bySlot("pdp.below-atc")).toEqual(
      withoutProRows([
        { id: "siro/gift-cards", priority: 100 },
        { id: "siro/gift-cards-pro", priority: 100 },
        { id: "siro/preorder-sales", priority: 100 },
        { id: "siro/product-compare", priority: 100 },
        { id: "siro/sticky-add-to-cart", priority: 100 },
        { id: "siro/loyalty-points", priority: 120 },
        { id: "siro/size-guide", priority: 130 },
        { id: "siro/bnpl", priority: 140 },
        { id: "siro/market-pricing", priority: 150 },
      ]),
    );
    expect(bySlot("checkout")).toEqual([
      { id: "siro/table-rate-shipping", priority: 85 },
      { id: "siro/shippo-shipping", priority: 88 },
      { id: "siro/delivery-slots", priority: 90 },
      { id: "siro/customer-wallet", priority: 95 },
      { id: "siro/gift-cards", priority: 100 },
      { id: "siro/loyalty-points", priority: 100 },
      { id: "siro/wallet-checkout", priority: 105 },
      { id: "siro/square-payments", priority: 108 },
      { id: "siro/bnpl", priority: 110 },
      { id: "siro/razorpay-payments", priority: 112 },
      { id: "siro/adyen-payments", priority: 114 },
      { id: "siro/sms-notifications", priority: 120 },
    ]);
    expect(bySlot("my-account")).toEqual(
      withoutProRows([
        { id: "siro/gdpr-requests", priority: 100 },
        { id: "siro/gift-cards", priority: 100 },
        { id: "siro/gift-cards-pro", priority: 100 },
        { id: "siro/loyalty-points", priority: 100 },
        { id: "siro/preorder-sales", priority: 100 },
        { id: "siro/wishlist-sharing", priority: 100 },
        { id: "siro/customer-wallet", priority: 110 },
        { id: "siro/digital-downloads", priority: 110 },
        { id: "siro/returns-rma", priority: 110 },
        { id: "siro/product-auctions", priority: 120 },
        { id: "siro/sms-notifications", priority: 120 },
      ]),
    );
    expect(bySlot("order-status")).toEqual([
      { id: "siro/gift-cards", priority: 100 },
      { id: "siro/loyalty-points", priority: 100 },
      { id: "siro/preorder-sales", priority: 100 },
    ]);
    expect(bySlot("header")).toEqual([
      { id: "siro/hosted-search", priority: 90 },
      { id: "siro/shopper-assistant", priority: 200 },
    ]);
    expect(bySlot("pdp")).toEqual([
      { id: "siro/social-share", priority: 110 },
      { id: "siro/product-qa", priority: 120 },
      { id: "siro/product-auctions", priority: 130 },
    ]);
    expect(bySlot("footer")).toEqual([
      { id: "siro/analytics-pixels", priority: 70 },
      { id: "siro/store-locator", priority: 80 },
      { id: "siro/contact-widget", priority: 90 },
      { id: "siro/email-capture-popup", priority: 95 },
      { id: "siro/recently-viewed", priority: 100 },
      { id: "siro/wishlist-sharing", priority: 100 },
      { id: "siro/gdpr-requests", priority: 105 },
      { id: "siro/product-compare", priority: 110 },
      { id: "siro/returns-rma", priority: 115 },
      { id: "siro/product-auctions", priority: 118 },
      { id: "siro/blog", priority: 120 },
      { id: "siro/form-builder", priority: 120 },
    ]);
  });

  it("registerProductCompare registers all three compare slots", () => {
    resetSlotRegistry();
    registerProductCompare();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("footer")).toEqual([{ id: "siro/product-compare", priority: 110 }]);
    expect(bySlot("product-card.actions")).toEqual([{ id: "siro/product-compare", priority: 100 }]);
    expect(bySlot("pdp.below-atc")).toEqual([{ id: "siro/product-compare", priority: 100 }]);
  });

  it("registerLoyaltyPoints registers all five loyalty slots", () => {
    resetSlotRegistry();
    registerLoyaltyPoints();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("my-account")).toEqual([{ id: "siro/loyalty-points", priority: 100 }]);
    expect(bySlot("pdp.below-atc")).toEqual([{ id: "siro/loyalty-points", priority: 120 }]);
    expect(bySlot("cart")).toEqual([{ id: "siro/loyalty-points", priority: 100 }]);
    expect(bySlot("checkout")).toEqual([{ id: "siro/loyalty-points", priority: 100 }]);
    expect(bySlot("order-status")).toEqual([{ id: "siro/loyalty-points", priority: 100 }]);
  });

  it("registerGiftCards registers all five gift-card slots", async () => {
    const { registerGiftCards } = await import("@/plugins/gift-cards/register");
    resetSlotRegistry();
    registerGiftCards();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("pdp.below-atc")).toEqual([{ id: "siro/gift-cards", priority: 100 }]);
    expect(bySlot("cart")).toEqual([{ id: "siro/gift-cards", priority: 100 }]);
    expect(bySlot("checkout")).toEqual([{ id: "siro/gift-cards", priority: 100 }]);
    expect(bySlot("my-account")).toEqual([{ id: "siro/gift-cards", priority: 100 }]);
    expect(bySlot("order-status")).toEqual([{ id: "siro/gift-cards", priority: 100 }]);
  });

  // B1: asserts the real Pro module; skipped in trees without it
  // (Community mirror), where the fallback registers nothing.
  it.skipIf(!GIFT_CARDS_PRO_AVAILABLE)("registerGiftCardsPro registers both Pro slots", async () => {
    const { registerGiftCardsPro } = await import("@/plugins/gift-cards-pro/register");
    resetSlotRegistry();
    registerGiftCardsPro();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("pdp.below-atc")).toEqual([{ id: "siro/gift-cards-pro", priority: 100 }]);
    expect(bySlot("my-account")).toEqual([{ id: "siro/gift-cards-pro", priority: 100 }]);
  });

  it("registerWishlistSharing registers both the my-account panel and the footer takeover", () => {
    resetSlotRegistry();
    registerWishlistSharing();
    const registry = getSlotRegistry();
    const bySlot = (slot: string) =>
      (registry[slot as keyof typeof registry] ?? []).map((item) => ({
        id: item.id,
        priority: item.priority,
      }));
    expect(bySlot("my-account")).toEqual([{ id: "siro/wishlist-sharing", priority: 100 }]);
    expect(bySlot("footer")).toEqual([{ id: "siro/wishlist-sharing", priority: 100 }]);
  });
});
