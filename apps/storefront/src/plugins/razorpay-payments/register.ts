import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { RAZORPAY_ID, RazorpayCheckout } from "./index";

export const RAZORPAY_SLOT_NAME: SlotName = "checkout";
export const RAZORPAY_SLOT_ID = RAZORPAY_ID;
export const RAZORPAY_PRIORITY = 112;

export const razorpayRegistration: SlotRegistration = {
  id: RAZORPAY_SLOT_ID,
  priority: RAZORPAY_PRIORITY,
  component: RazorpayCheckout,
};

/**
 * Explicit opt-in registration for the checkout slot (registry entry).
 * Importing this module has no side effect; call it once during
 * storefront bootstrap (via PLUGIN_SLOT_REGISTRY).
 */
export function registerRazorpayPayments(): void {
  registerSlotComponent(RAZORPAY_SLOT_NAME, razorpayRegistration);
}
