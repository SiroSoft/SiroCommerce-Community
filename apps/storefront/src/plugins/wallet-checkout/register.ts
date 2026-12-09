import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { WALLET_CHECKOUT_ID, WalletCheckout } from "./index";

export const WALLET_CHECKOUT_SLOT_NAME: SlotName = "checkout";
export const WALLET_CHECKOUT_SLOT_ID = WALLET_CHECKOUT_ID;
export const WALLET_CHECKOUT_PRIORITY = 105;

export const walletCheckoutRegistration: SlotRegistration = {
  id: WALLET_CHECKOUT_SLOT_ID,
  priority: WALLET_CHECKOUT_PRIORITY,
  component: WalletCheckout,
};

/**
 * Explicit opt-in registration for the checkout slot. Importing this module
 * has no side effect; call it once during storefront bootstrap (via
 * PLUGIN_SLOT_REGISTRY). Priority 105 keeps express checkout ahead of the
 * BNPL messaging block (110).
 */
export function registerWalletCheckout(): void {
  registerSlotComponent(WALLET_CHECKOUT_SLOT_NAME, walletCheckoutRegistration);
}
