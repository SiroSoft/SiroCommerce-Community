import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import {
  LoyaltyAccount,
  LoyaltyCartBurn,
  LoyaltyCheckoutBurn,
  LoyaltyEarnLine,
  LoyaltyOrderStatus,
} from "./index";

export const LOYALTY_POINTS_SLOT_ID = "siro/loyalty-points";

export const loyaltyAccountRegistration: SlotRegistration = {
  id: LOYALTY_POINTS_SLOT_ID,
  priority: 100,
  component: LoyaltyAccount,
};

export const loyaltyEarnLineRegistration: SlotRegistration = {
  id: LOYALTY_POINTS_SLOT_ID,
  priority: 120,
  component: LoyaltyEarnLine,
};

export const loyaltyCartBurnRegistration: SlotRegistration = {
  id: LOYALTY_POINTS_SLOT_ID,
  priority: 100,
  component: LoyaltyCartBurn,
};

export const loyaltyCheckoutBurnRegistration: SlotRegistration = {
  id: LOYALTY_POINTS_SLOT_ID,
  priority: 100,
  component: LoyaltyCheckoutBurn,
};

export const loyaltyOrderStatusRegistration: SlotRegistration = {
  id: LOYALTY_POINTS_SLOT_ID,
  priority: 100,
  component: LoyaltyOrderStatus,
};

export const LOYALTY_POINTS_SLOTS: readonly SlotName[] = [
  "my-account",
  "pdp.below-atc",
  "cart",
  "checkout",
  "order-status",
];

/**
 * Explicit opt-in registration for all five loyalty slots. Importing this
 * module has no side effects; call once during storefront bootstrap when the
 * extension is enabled for the active store/channel.
 *
 * NOTE (registry shape): `PLUGIN_SLOT_REGISTRY` holds one entry per
 * extension id (the registry test forbids duplicate ids), so this module
 * registers under a single `my-account` entry and also registers the other
 * four slots here — the same shape as Product Labels (one `product-card`
 * entry, register fn also registers `pdp.title`). All five registrations
 * carry the same extension id; priorities match the backend manifest
 * (§10: my-account 100, pdp.below-atc 120, cart 100, checkout 100,
 * order-status 100). The registry test enforces the my-account half, and
 * `loyalty-points.test.tsx` covers the other four.
 */
export function registerLoyaltyPoints(): void {
  registerSlotComponent("my-account", loyaltyAccountRegistration);
  registerSlotComponent("pdp.below-atc", loyaltyEarnLineRegistration);
  registerSlotComponent("cart", loyaltyCartBurnRegistration);
  registerSlotComponent("checkout", loyaltyCheckoutBurnRegistration);
  registerSlotComponent("order-status", loyaltyOrderStatusRegistration);
}
