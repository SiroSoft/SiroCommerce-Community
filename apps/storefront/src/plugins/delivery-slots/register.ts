import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { DELIVERY_SLOTS_ID, DeliverySlotsCheckout } from "./index";

export const DELIVERY_SLOTS_SLOT_NAME: SlotName = "checkout";
export const DELIVERY_SLOTS_SLOT_ID = DELIVERY_SLOTS_ID;
export const DELIVERY_SLOTS_PRIORITY = 90;

export const deliverySlotsRegistration: SlotRegistration = {
  id: DELIVERY_SLOTS_SLOT_ID,
  priority: DELIVERY_SLOTS_PRIORITY,
  component: DeliverySlotsCheckout,
};

/**
 * Explicit opt-in registration for the checkout slot (registry
 * entry), ahead of the payment widgets: the delivery window is
 * chosen before paying. Importing this module has no side effect;
 * call it once during storefront bootstrap (via PLUGIN_SLOT_REGISTRY).
 */
export function registerDeliverySlots(): void {
  registerSlotComponent(DELIVERY_SLOTS_SLOT_NAME, deliverySlotsRegistration);
}
