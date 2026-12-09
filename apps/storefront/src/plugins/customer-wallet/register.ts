import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import {
  CUSTOMER_WALLET_ID,
  CustomerWalletAccount,
  CustomerWalletCheckout,
} from "./index";

export const CUSTOMER_WALLET_SLOT_ID = CUSTOMER_WALLET_ID;

export const customerWalletAccountRegistration: SlotRegistration = {
  id: CUSTOMER_WALLET_SLOT_ID,
  priority: 110,
  component: CustomerWalletAccount,
};

export const customerWalletCheckoutRegistration: SlotRegistration = {
  id: CUSTOMER_WALLET_SLOT_ID,
  priority: 95,
  component: CustomerWalletCheckout,
};

export const CUSTOMER_WALLET_SLOTS: readonly SlotName[] = ["my-account", "checkout"];

/**
 * Explicit opt-in registration for both wallet slots. Importing this
 * module has no side effects. PLUGIN_SLOT_REGISTRY holds one entry per
 * extension id, so the registry entry is the my-account slot and this
 * register fn also registers checkout (LoyaltyPoints shape).
 */
export function registerCustomerWallet(): void {
  registerSlotComponent("my-account", customerWalletAccountRegistration);
  registerSlotComponent("checkout", customerWalletCheckoutRegistration);
}
