import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { SQUARE_PAYMENTS_ID, SquarePaymentsCheckout } from "./index";

export const SQUARE_PAYMENTS_SLOT_NAME: SlotName = "checkout";
export const SQUARE_PAYMENTS_SLOT_ID = SQUARE_PAYMENTS_ID;
export const SQUARE_PAYMENTS_PRIORITY = 108;

export const squarePaymentsRegistration: SlotRegistration = {
  id: SQUARE_PAYMENTS_SLOT_ID,
  priority: SQUARE_PAYMENTS_PRIORITY,
  component: SquarePaymentsCheckout,
};

/**
 * Explicit opt-in registration for the checkout slot (registry entry).
 * Importing this module has no side effect; call it once during
 * storefront bootstrap (via PLUGIN_SLOT_REGISTRY).
 */
export function registerSquarePayments(): void {
  registerSlotComponent(SQUARE_PAYMENTS_SLOT_NAME, squarePaymentsRegistration);
}
