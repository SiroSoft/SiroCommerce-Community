import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { BNPL_ID, BnplCheckout, BnplPdp } from "./index";

export const BNPL_SLOT_NAME: SlotName = "checkout";
export const BNPL_SLOT_ID = BNPL_ID;
export const BNPL_PRIORITY = 110;
export const BNPL_PDP_PRIORITY = 140;

export const bnplRegistration: SlotRegistration = {
  id: BNPL_SLOT_ID,
  priority: BNPL_PRIORITY,
  component: BnplCheckout,
};

/**
 * Explicit opt-in registration for the checkout slot (registry entry) plus
 * the pdp.below-atc messaging half with the same extension id. Importing
 * this module has no side effect; call it once during storefront bootstrap
 * (via PLUGIN_SLOT_REGISTRY).
 */
export function registerBnpl(): void {
  registerSlotComponent(BNPL_SLOT_NAME, bnplRegistration);
  registerSlotComponent("pdp.below-atc", {
    id: BNPL_SLOT_ID,
    priority: BNPL_PDP_PRIORITY,
    component: BnplPdp,
  });
}
