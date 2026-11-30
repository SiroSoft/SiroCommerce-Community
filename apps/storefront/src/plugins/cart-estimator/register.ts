import { registerSlotComponent } from "@/slots";
import { CartEstimatorBlock } from "./CartEstimatorBlock";

export const CART_ESTIMATOR_SLOT_ID = "siro/cart-estimator";

/**
 * Explicit opt-in registration for the cart slot. Importing this module has no
 * side effects; call once during storefront bootstrap when the extension is
 * enabled for the active store/channel. Priority 100 renders first on the
 * shared `cart` slot, directly under the purchase flow (spec §5.1 intended
 * order: cart-estimator → free-shipping-banner → gift-cards →
 * loyalty-points → preorder-sales, then frequently-bought-together at 110;
 * the id-sort already yields this order, so no priority change is needed).
 */
export function registerCartEstimator(): void {
  registerSlotComponent("cart", {
    id: CART_ESTIMATOR_SLOT_ID,
    priority: 100,
    component: CartEstimatorBlock,
  });
}
