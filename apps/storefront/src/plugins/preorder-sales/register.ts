import { registerSlotComponent } from "@/slots";
import { PreorderCartNotice } from "./PreorderCartNotice";
import { PreorderMyAccount } from "./PreorderMyAccount";
import { PreorderOrderStatus } from "./PreorderOrderStatus";
import { PreorderPdpBlock } from "./PreorderPdpBlock";
import { PREORDER_SALES_SLOT_ID } from "./api";

/**
 * Explicit opt-in registration for all four preorder slots, priority 100
 * each (SPEC-pre-order §2.1 / manifest `slots.storefront`). Importing this
 * module has no side effects; call once during storefront bootstrap when
 * the extension is enabled for the active store/channel.
 *
 * Intended order on the shared slots (ties resolve by id): pdp.below-atc
 * preorder-sales (100) then sticky-add-to-cart (100); cart
 * free-shipping-banner (100) then preorder-sales (100).
 */
export function registerPreorderSales(): void {
  registerSlotComponent("pdp.below-atc", {
    id: PREORDER_SALES_SLOT_ID,
    priority: 100,
    component: PreorderPdpBlock,
  });
  registerSlotComponent("cart", {
    id: PREORDER_SALES_SLOT_ID,
    priority: 100,
    component: PreorderCartNotice,
  });
  registerSlotComponent("my-account", {
    id: PREORDER_SALES_SLOT_ID,
    priority: 100,
    component: PreorderMyAccount,
  });
  registerSlotComponent("order-status", {
    id: PREORDER_SALES_SLOT_ID,
    priority: 100,
    component: PreorderOrderStatus,
  });
}
