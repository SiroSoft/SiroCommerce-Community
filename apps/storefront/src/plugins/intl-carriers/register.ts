import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { INTL_CARRIERS_ID, IntlCarriersQuote } from "./index";

export const INTL_CARRIERS_SLOT_NAME: SlotName = "cart";
export const INTL_CARRIERS_SLOT_ID = INTL_CARRIERS_ID;

export const intlCarriersRegistration: SlotRegistration = {
  id: INTL_CARRIERS_SLOT_ID,
  priority: 120,
  component: IntlCarriersQuote,
};

/**
 * Explicit opt-in registration for the cart shipping-options panel.
 * Importing this module has no side effect; call it once during storefront
 * bootstrap (via PLUGIN_SLOT_REGISTRY). Priority 120 keeps it after the
 * cart estimator and free-shipping banner on the shared cart slot.
 */
export function registerIntlCarriers(): void {
  registerSlotComponent(INTL_CARRIERS_SLOT_NAME, intlCarriersRegistration);
}
