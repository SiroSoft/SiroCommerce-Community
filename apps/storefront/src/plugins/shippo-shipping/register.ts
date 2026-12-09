import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { SHIPPO_SHIPPING_ID, ShippoShippingQuote } from "./index";

export const SHIPPO_SHIPPING_SLOT_NAME: SlotName = "cart";
export const SHIPPO_SHIPPING_CHECKOUT_SLOT_NAME: SlotName = "checkout";
export const SHIPPO_SHIPPING_SLOT_ID = SHIPPO_SHIPPING_ID;
export const SHIPPO_SHIPPING_PRIORITY = 125;
export const SHIPPO_SHIPPING_CHECKOUT_PRIORITY = 88;

export const shippoShippingRegistration: SlotRegistration = {
  id: SHIPPO_SHIPPING_SLOT_ID,
  priority: SHIPPO_SHIPPING_PRIORITY,
  component: ShippoShippingQuote,
};

export const shippoShippingCheckoutRegistration: SlotRegistration = {
  id: SHIPPO_SHIPPING_SLOT_ID,
  priority: SHIPPO_SHIPPING_CHECKOUT_PRIORITY,
  component: ShippoShippingQuote,
};

/**
 * Explicit opt-in registration (registry entry): the rate quote panel on
 * cart (after international carriers) and on checkout (ahead of delivery
 * slots, alongside table-rate shipping). Importing this module has no
 * side effect; call it once during storefront bootstrap (via
 * PLUGIN_SLOT_REGISTRY).
 */
export function registerShippoShipping(): void {
  registerSlotComponent(SHIPPO_SHIPPING_SLOT_NAME, shippoShippingRegistration);
  registerSlotComponent(SHIPPO_SHIPPING_CHECKOUT_SLOT_NAME, shippoShippingCheckoutRegistration);
}
