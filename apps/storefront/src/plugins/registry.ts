import type { SlotName } from "@/slots";
import { registerContactWidget } from "./contact-widget/register";
import { registerEmailCapturePopup } from "./email-capture-popup/register";
import { registerFreeShippingBannerSlot } from "./free-shipping-banner/register";
import { registerFrequentlyBoughtTogether } from "./frequently-bought-together/register";
import { registerLoyaltyPoints } from "./loyalty-points/register";
import { registerPreorderSales } from "./preorder-sales/register";
import { registerProductLabels } from "./product-labels/register";
import { registerProductPhotoReviews } from "./product-photo-reviews/register";
import { registerProductQa } from "./product-qa/register";
import { registerRecentlyViewed } from "./recently-viewed/register";
import { registerSizeGuide } from "./size-guide/register";
import { registerSocialShare } from "./social-share/register";
import { registerShopperAssistant } from "./shopper-assistant/register";
import { registerStickyAddToCart } from "./sticky-add-to-cart/register";
import { registerStoreLocator } from "./store-locator/register";

/**
 * Manifest-driven slot registry (PLAN §2.2).
 *
 * Each entry maps one backend extension id to the local first-party module
 * that renders its slot. The `slot` here MUST match `slots.storefront` in
 * that extension's backend `manifest.json` — `plugin-registry.test.tsx`
 * enforces the mapping both ways, and `ExtensionManifest::fromArray`
 * rejects unknown slot names at install time (422).
 *
 * The backend enables/disables extensions; it never ships render code. The
 * React code stays first-party, bundled in this repo. Adding a new plugin
 * means adding its module plus ONE entry here — `SlotPluginBootstrap.tsx`
 * and core components are never touched again for registration.
 *
 * Dynamic JS loading from outside the repo is P2 and deliberately not done.
 */
export interface PluginSlotEntry {
  /** Backend extension id, e.g. `siro/free-shipping-banner`. */
  extensionId: string;
  /** Storefront slot, as declared in the backend manifest. */
  slot: SlotName;
  /** Render priority (ascending renders first); kept with the register fn. */
  priority: number;
  /** Opt-in register call from the plugin module; no side effect on import. */
  register: () => void;
}

export const PLUGIN_SLOT_REGISTRY: readonly PluginSlotEntry[] = [
  {
    extensionId: "siro/free-shipping-banner",
    slot: "cart",
    priority: 100,
    register: registerFreeShippingBannerSlot,
  },
  {
    extensionId: "siro/frequently-bought-together",
    slot: "cart",
    priority: 110,
    register: registerFrequentlyBoughtTogether,
  },
  {
    extensionId: "siro/product-photo-reviews",
    slot: "pdp.below-gallery",
    priority: 100,
    register: registerProductPhotoReviews,
  },
  {
    extensionId: "siro/product-qa",
    slot: "pdp",
    priority: 120,
    register: registerProductQa,
  },
  {
    // Product Labels renders on TWO slots (product-card + pdp.title) but the
    // registry holds one entry per extension id: the entry below is the
    // product-card half, and registerProductLabels() also registers
    // pdp.title with the same id and priority (see register.ts).
    extensionId: "siro/product-labels",
    slot: "product-card",
    priority: 100,
    register: registerProductLabels,
  },
  {
    extensionId: "siro/contact-widget",
    slot: "footer",
    priority: 90,
    register: registerContactWidget,
  },
  {
    extensionId: "siro/email-capture-popup",
    slot: "footer",
    priority: 95,
    register: registerEmailCapturePopup,
  },
  {
    extensionId: "siro/social-share",
    slot: "pdp",
    priority: 110,
    register: registerSocialShare,
  },
  {
    extensionId: "siro/size-guide",
    slot: "pdp",
    priority: 130,
    register: registerSizeGuide,
  },
  {
    extensionId: "siro/sticky-add-to-cart",
    slot: "pdp.below-atc",
    priority: 100,
    register: registerStickyAddToCart,
  },
  {
    // Pre-order Sales renders on FOUR slots; the entry below is the
    // pdp.below-atc half, and registerPreorderSales() also registers
    // cart, my-account and order-status with the same id and priority
    // (see register.ts). Intended order on pdp.below-atc: preorder-sales
    // (100) then sticky-add-to-cart (100); on cart: free-shipping-banner
    // (100) then preorder-sales (100).
    extensionId: "siro/preorder-sales",
    slot: "pdp.below-atc",
    priority: 100,
    register: registerPreorderSales,
  },
  {
    extensionId: "siro/store-locator",
    slot: "footer",
    priority: 80,
    register: registerStoreLocator,
  },
  {
    // Loyalty Points renders on FIVE slots (my-account, pdp.below-atc, cart,
    // checkout, order-status) but the registry holds one entry per extension
    // id: the entry below is the my-account half, and registerLoyaltyPoints()
    // also registers the other four slots with the same id (see register.ts).
    extensionId: "siro/loyalty-points",
    slot: "my-account",
    priority: 100,
    register: registerLoyaltyPoints,
  },
  {
    extensionId: "siro/recently-viewed",
    slot: "footer",
    priority: 100,
    register: registerRecentlyViewed,
  },
  {
    extensionId: "siro/shopper-assistant",
    slot: "header",
    priority: 200,
    register: registerShopperAssistant,
  },
];
