import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { MARKET_PRICING_ID, MarketPricingPdp } from "./index";

export const MARKET_PRICING_SLOT_NAME: SlotName = "pdp.below-atc";
export const MARKET_PRICING_SLOT_ID = MARKET_PRICING_ID;
export const MARKET_PRICING_PRIORITY = 150;

export const marketPricingRegistration: SlotRegistration = {
  id: MARKET_PRICING_SLOT_ID,
  priority: MARKET_PRICING_PRIORITY,
  component: MarketPricingPdp,
};

/**
 * Explicit opt-in registration for the pdp.below-atc slot (registry
 * entry), after BNPL messaging. Importing this module has no side
 * effect; call it once during storefront bootstrap (via
 * PLUGIN_SLOT_REGISTRY).
 */
export function registerMarketPricing(): void {
  registerSlotComponent(MARKET_PRICING_SLOT_NAME, marketPricingRegistration);
}
