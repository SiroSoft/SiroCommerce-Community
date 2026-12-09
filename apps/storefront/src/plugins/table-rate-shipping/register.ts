import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { TABLE_RATE_ID, TableRateShippingSlot } from "./index";

export const TABLE_RATE_SLOT_NAME: SlotName = "checkout";
export const TABLE_RATE_CART_SLOT_NAME: SlotName = "cart";
export const TABLE_RATE_SLOT_ID = TABLE_RATE_ID;
export const TABLE_RATE_PRIORITY = 85;
export const TABLE_RATE_CART_PRIORITY = 115;

export const tableRateRegistration: SlotRegistration = {
  id: TABLE_RATE_SLOT_ID,
  priority: TABLE_RATE_PRIORITY,
  component: TableRateShippingSlot,
};

export const tableRateCartRegistration: SlotRegistration = {
  id: TABLE_RATE_SLOT_ID,
  priority: TABLE_RATE_CART_PRIORITY,
  component: TableRateShippingSlot,
};

/**
 * Explicit opt-in registration (registry entry): checkout ahead of
 * the delivery-slot picker (the shipping method is chosen before the
 * delivery window), plus the same picker on cart. Importing this
 * module has no side effect; call it once during storefront
 * bootstrap (via PLUGIN_SLOT_REGISTRY).
 */
export function registerTableRateShipping(): void {
  registerSlotComponent(TABLE_RATE_SLOT_NAME, tableRateRegistration);
  registerSlotComponent(TABLE_RATE_CART_SLOT_NAME, tableRateCartRegistration);
}
