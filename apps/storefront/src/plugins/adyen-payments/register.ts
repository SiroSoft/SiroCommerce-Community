import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { ADYEN_ID, AdyenCheckout } from "./index";

export const ADYEN_SLOT_NAME: SlotName = "checkout";
export const ADYEN_SLOT_ID = ADYEN_ID;
export const ADYEN_PRIORITY = 114;

export const adyenRegistration: SlotRegistration = {
  id: ADYEN_SLOT_ID,
  priority: ADYEN_PRIORITY,
  component: AdyenCheckout,
};

/**
 * Explicit opt-in registration for the checkout slot (registry entry).
 * Importing this module has no side effect; call it once during
 * storefront bootstrap (via PLUGIN_SLOT_REGISTRY).
 */
export function registerAdyenPayments(): void {
  registerSlotComponent(ADYEN_SLOT_NAME, adyenRegistration);
}
