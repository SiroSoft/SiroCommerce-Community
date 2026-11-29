import { registerSlotComponent } from "@/slots";
import { FbtCartBlock } from "./FbtCartBlock";

export const FREQUENTLY_BOUGHT_TOGETHER_SLOT_ID = "siro/frequently-bought-together";

/**
 * Explicit opt-in registration for the cart slot. Importing this module has no
 * side effects; call once during storefront bootstrap when the extension is
 * enabled for the active store/channel. Priority 110 renders after
 * `siro/free-shipping-banner` (100) on the same slot.
 */
export function registerFrequentlyBoughtTogether(): void {
  registerSlotComponent("cart", {
    id: FREQUENTLY_BOUGHT_TOGETHER_SLOT_ID,
    priority: 110,
    component: FbtCartBlock,
  });
}
