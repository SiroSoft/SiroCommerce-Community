import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { ANALYTICS_PIXELS_ID, AnalyticsPixels } from "./index";

export const ANALYTICS_PIXELS_SLOT_NAME: SlotName = "footer";
export const ANALYTICS_PIXELS_SLOT_ID = ANALYTICS_PIXELS_ID;

export const analyticsPixelsRegistration: SlotRegistration = {
  id: ANALYTICS_PIXELS_SLOT_ID,
  priority: 70,
  component: AnalyticsPixels,
};

/**
 * Explicit opt-in registration for the footer slot (the loader is invisible
 * and must mount on every page). Importing this module has no side effect;
 * call it once during storefront bootstrap.
 */
export function registerAnalyticsPixels(): void {
  registerSlotComponent(ANALYTICS_PIXELS_SLOT_NAME, analyticsPixelsRegistration);
}
