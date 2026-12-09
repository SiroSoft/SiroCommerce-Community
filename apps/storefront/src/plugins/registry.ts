import type { SlotName } from "@/slots";
import { registerGiftCards } from "./gift-cards/register";
import { registerHostedSearch } from "./hosted-search/register";
// Pro import via the `@/` alias, NOT a relative path: in the Community
// mirror `gift-cards-pro/` is excluded from the export and this resolves
// to the Community-safe fallback (`gift-cards-pro-fallback/register`),
// which exports `GIFT_CARDS_PRO_AVAILABLE = false` and a no-op register
// fn. A static `import()` would NOT fix this — webpack/Turbopack still
// resolves the target at build time and fails the Community build when
// the dir is absent — so the import resolves conditionally at build
// time instead (tsconfig `paths` fallback + vitest alias; see
// `gift-cards-pro-fallback/register.ts`).
import {
  GIFT_CARDS_PRO_AVAILABLE,
  registerGiftCardsPro,
} from "@/plugins/gift-cards-pro/register";
import { registerAnalyticsPixels } from "./analytics-pixels/register";
import { registerAdyenPayments } from "./adyen-payments/register";
import { registerBnpl } from "./bnpl/register";
import { registerRazorpayPayments } from "./razorpay-payments/register";
import { registerSquarePayments } from "./square-payments/register";
import { registerBlog } from "./blog/register";
import { registerCartEstimator } from "./cart-estimator/register";
import { registerDigitalDownloads } from "./digital-downloads/register";
import { registerIntlCarriers } from "./intl-carriers/register";
import { registerContactWidget } from "./contact-widget/register";
import { registerEmailCapturePopup } from "./email-capture-popup/register";
import { registerFreeShippingBannerSlot } from "./free-shipping-banner/register";
import { registerFormBuilder } from "./form-builder/register";
import { registerFrequentlyBoughtTogether } from "./frequently-bought-together/register";
import { registerGdprRequests } from "./gdpr-requests/register";
import { registerLoyaltyPoints } from "./loyalty-points/register";
import { registerDeliverySlots } from "./delivery-slots/register";
import { registerCustomerWallet } from "./customer-wallet/register";
import { registerTableRateShipping } from "./table-rate-shipping/register";
import { registerSmsNotifications } from "./sms-notifications/register";
import { registerShippoShipping } from "./shippo-shipping/register";
import { registerMarketPricing } from "./market-pricing/register";
import { registerPreorderSales } from "./preorder-sales/register";
import { registerProductLabels } from "./product-labels/register";
import { registerProductPhotoReviews } from "./product-photo-reviews/register";
import { registerProductQa } from "./product-qa/register";
import { registerProductAuctions } from "./product-auctions/register";
import { registerProductCompare } from "./product-compare/register";
import { registerRecentlyViewed } from "./recently-viewed/register";
import { registerReturnsRma } from "./returns-rma/register";
import { registerSizeGuide } from "./size-guide/register";
import { registerSocialShare } from "./social-share/register";
import { registerShopperAssistant } from "./shopper-assistant/register";
import { registerStickyAddToCart } from "./sticky-add-to-cart/register";
import { registerStoreLocator } from "./store-locator/register";
import { registerWalletCheckout } from "./wallet-checkout/register";
import { registerWishlistSharing } from "./wishlist-sharing/register";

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
    extensionId: "siro/cart-estimator",
    slot: "cart",
    priority: 100,
    register: registerCartEstimator,
  },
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
    // Gift Cards renders on FIVE slots (pdp.below-atc, cart, checkout,
    // my-account, order-status) but the registry holds one entry per
    // extension id: the entry below is the pdp.below-atc half, and
    // registerGiftCards() also registers the other four slots with the
    // same id (see register.ts). Intended order on pdp.below-atc:
    // gift-cards (100) then gift-cards-pro (100) then preorder-sales
    // (100) then sticky-add-to-cart (100), then loyalty-points (120).
    extensionId: "siro/gift-cards",
    slot: "pdp.below-atc",
    priority: 100,
    register: registerGiftCards,
  },
  // Gift Cards Pro renders on TWO slots (pdp.below-atc schedule
  // picker, my-account scheduled/printable panel) but the registry
  // holds one entry per extension id: the entry below is the
  // pdp.below-atc half, and registerGiftCardsPro() also registers
  // my-account with the same id (see register.ts). The entry exists
  // only when the Pro storefront module is present in this tree
  // (`GIFT_CARDS_PRO_AVAILABLE`): the Community mirror excludes the
  // Pro dir, so the entry — and the Pro slots — are absent there.
  ...(GIFT_CARDS_PRO_AVAILABLE
    ? [
        {
          extensionId: "siro/gift-cards-pro",
          slot: "pdp.below-atc",
          priority: 100,
          register: registerGiftCardsPro,
        } satisfies PluginSlotEntry,
      ]
    : []),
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
    slot: "pdp.below-atc",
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
    // GDPR Data Requests renders on TWO slots (my-account, footer) but
    // the registry holds one entry per extension id: the entry below is
    // the my-account half, and registerGdprRequests() also registers the
    // footer slot with the same id (see register.ts).
    extensionId: "siro/gdpr-requests",
    slot: "my-account",
    priority: 100,
    register: registerGdprRequests,
  },
  {
    // Returns & RMA renders on TWO slots (my-account, footer) but the
    // registry holds one entry per extension id: the entry below is
    // the my-account half, and registerReturnsRma() also registers the
    // footer slot with the same id (see register.ts).
    extensionId: "siro/returns-rma",
    slot: "my-account",
    priority: 110,
    register: registerReturnsRma,
  },
  {
    extensionId: "siro/recently-viewed",
    slot: "footer",
    priority: 100,
    register: registerRecentlyViewed,
  },
  {
    // Product Compare renders on THREE slots (footer tray + modal,
    // product-card.actions toggle, pdp.below-atc toggle) but the registry
    // holds one entry per extension id: the entry below is the footer
    // half, and registerProductCompare() also registers the other two
    // slots with the same id (see register.ts).
    extensionId: "siro/product-compare",
    slot: "footer",
    priority: 110,
    register: registerProductCompare,
  },
  {
    // Wishlist Sharing renders on TWO slots (my-account + footer) but the
    // registry holds one entry per extension id: the entry below is the
    // my-account half, and registerWishlistSharing() also registers the
    // footer half with the same id (see register.ts).
    extensionId: "siro/wishlist-sharing",
    slot: "my-account",
    priority: 100,
    register: registerWishlistSharing,
  },
  {
    // Analytics Pixels is an invisible consent-gated loader; it mounts on
    // the footer slot so it runs on every page without blocking render.
    extensionId: "siro/analytics-pixels",
    slot: "footer",
    priority: 70,
    register: registerAnalyticsPixels,
  },
  {
    // Hosted Search renders the header search box (Algolia/Typesense with
    // native fallback) before the shopper-assistant header entry.
    extensionId: "siro/hosted-search",
    slot: "header",
    priority: 90,
    register: registerHostedSearch,
  },
  {
    extensionId: "siro/shopper-assistant",
    slot: "header",
    priority: 200,
    register: registerShopperAssistant,
  },
  {
    // Digital Downloads: order-number + email lookup panel on
    // my-account, after the priority-100 account panels.
    extensionId: "siro/digital-downloads",
    slot: "my-account",
    priority: 110,
    register: registerDigitalDownloads,
  },
  {
    // Wallet Checkout (Apple Pay / Google Pay via Stripe) renders the
    // express-checkout surface on checkout, ahead of BNPL messaging.
    extensionId: "siro/wallet-checkout",
    slot: "checkout",
    priority: 105,
    register: registerWalletCheckout,
  },
  {
    // BNPL renders on TWO slots (checkout + pdp.below-atc messaging); the
    // registry holds one entry per extension id: the entry below is the
    // checkout half, and registerBnpl() also registers pdp.below-atc at
    // priority 140 with the same id (see register.ts).
    extensionId: "siro/bnpl",
    slot: "checkout",
    priority: 110,
    register: registerBnpl,
  },
  {
    // Razorpay Payments renders the Razorpay checkout messaging on
    // checkout, after BNPL and before SMS notifications.
    extensionId: "siro/razorpay-payments",
    slot: "checkout",
    priority: 112,
    register: registerRazorpayPayments,
  },
  {
    // Square Payments renders the card payment form on checkout, after
    // wallet express checkout (105) and before BNPL messaging (110).
    extensionId: "siro/square-payments",
    slot: "checkout",
    priority: 108,
    register: registerSquarePayments,
  },
  {
    // Adyen Payments renders the Adyen hosted-checkout messaging on
    // checkout, after BNPL and before SMS notifications.
    extensionId: "siro/adyen-payments",
    slot: "checkout",
    priority: 114,
    register: registerAdyenPayments,
  },
  {
    // International Carriers: destination + weight quote panel on cart,
    // after the cart estimator / free-shipping banner.
    extensionId: "siro/intl-carriers",
    slot: "cart",
    priority: 120,
    register: registerIntlCarriers,
  },
  {
    // Form Builder links published forms from the footer embed to
    // their /forms/<slug> pages, after Returns & RMA.
    extensionId: "siro/form-builder",
    slot: "footer",
    priority: 120,
    register: registerFormBuilder,
  },
  {
    // Blog renders a footer link to /blog, only while the backend
    // public contract confirms the blog is enabled.
    extensionId: "siro/blog",
    slot: "footer",
    priority: 120,
    register: registerBlog,
  },
  {
    // Market Pricing renders the resolved per-market price with a market
    // selector on pdp.below-atc, after BNPL messaging.
    extensionId: "siro/market-pricing",
    slot: "pdp.below-atc",
    priority: 150,
    register: registerMarketPricing,
  },
  {
    // Delivery Slots renders the date + window picker on checkout,
    // ahead of the payment widgets (window chosen before paying).
    extensionId: "siro/delivery-slots",
    slot: "checkout",
    priority: 90,
    register: registerDeliverySlots,
  },
  {
    // Customer Wallet renders on TWO slots (my-account, checkout) but
    // the registry holds one entry per extension id: the entry below
    // is the my-account half, and registerCustomerWallet() also
    // registers the checkout slot with the same id (see register.ts).
    extensionId: "siro/customer-wallet",
    slot: "my-account",
    priority: 110,
    register: registerCustomerWallet,
  },
  {
    // Table Rate Shipping renders the destination + rate picker on
    // checkout (ahead of delivery slots) and on cart.
    extensionId: "siro/table-rate-shipping",
    slot: "checkout",
    priority: 85,
    register: registerTableRateShipping,
  },
  {
    // Product Auctions renders the open auction (current bid,
    // countdown, bid form) on the PDP, after Product Q&A.
    extensionId: "siro/product-auctions",
    slot: "pdp",
    priority: 130,
    register: registerProductAuctions,
  },
  {
    // SMS Notifications renders on TWO slots (checkout, my-account) but
    // the registry holds one entry per extension id: the entry below is
    // the checkout half, and registerSmsNotifications() also registers
    // the my-account slot with the same id (see register.ts). Checkout
    // priority 120 sits after delivery slots (90) and payment widgets.
    extensionId: "siro/sms-notifications",
    slot: "checkout",
    priority: 120,
    register: registerSmsNotifications,
  },
  {
    // Shippo Shipping renders on TWO slots (cart, checkout) but the
    // registry holds one entry per extension id: the entry below is the
    // cart half, and registerShippoShipping() also registers checkout at
    // priority 88 with the same id (see register.ts).
    extensionId: "siro/shippo-shipping",
    slot: "cart",
    priority: 125,
    register: registerShippoShipping,
  },
];
