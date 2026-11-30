import { registerSlotComponent } from "@/slots";
import { GIFT_CARDS_SLOT_ID } from "./api";
import { GiftCardCartNotice } from "./GiftCardCartNotice";
import { GiftCardCheckoutNotice } from "./GiftCardCheckoutNotice";
import { GiftCardMyAccount } from "./GiftCardMyAccount";
import { GiftCardOrderStatus } from "./GiftCardOrderStatus";
import { GiftCardPdpBlock } from "./GiftCardPdpBlock";

/**
 * Explicit opt-in registration for all five gift-card slots, priority
 * 100 each (SPEC-gift-cards §2.1 + §5 — the manifest lists
 * pdp.below-atc, cart, my-account, order-status; §5 adds the checkout
 * summary, so the manifest carries `checkout` too). Importing this
 * module has no side effects; call once during storefront bootstrap
 * when the extension is enabled for the active store/channel.
 *
 * Intended order on the shared slots (X-06, id-sort): pdp.below-atc
 * gift-cards (100) then preorder-sales (100) then sticky-add-to-cart
 * (100), then loyalty-points (120); cart free-shipping-banner (100)
 * then gift-cards (100) then loyalty-points (100) then preorder-sales
 * (100), then frequently-bought-together (110); checkout gift-cards
 * (100) then loyalty-points (100); my-account gift-cards (100) then
 * loyalty-points (100) then preorder-sales (100); order-status
 * gift-cards (100) then loyalty-points (100).
 */
export function registerGiftCards(): void {
  registerSlotComponent("pdp.below-atc", {
    id: GIFT_CARDS_SLOT_ID,
    priority: 100,
    component: GiftCardPdpBlock,
  });
  registerSlotComponent("cart", {
    id: GIFT_CARDS_SLOT_ID,
    priority: 100,
    component: GiftCardCartNotice,
  });
  registerSlotComponent("checkout", {
    id: GIFT_CARDS_SLOT_ID,
    priority: 100,
    component: GiftCardCheckoutNotice,
  });
  registerSlotComponent("my-account", {
    id: GIFT_CARDS_SLOT_ID,
    priority: 100,
    component: GiftCardMyAccount,
  });
  registerSlotComponent("order-status", {
    id: GIFT_CARDS_SLOT_ID,
    priority: 100,
    component: GiftCardOrderStatus,
  });
}
