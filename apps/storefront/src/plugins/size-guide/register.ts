import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { SizeGuideSlot } from "./index";

/**
 * Size guide trigger for the buy box. It lives on `pdp.below-atc` (directly
 * under Add to cart), next to the size choice it explains — NOT on the `pdp`
 * slot tail: there it rendered as a second brown pill stacked directly under
 * the Q&A submit button, reading as a duplicated control.
 */
export const SIZE_GUIDE_SLOT_NAME: SlotName = "pdp.below-atc";
export const SIZE_GUIDE_SLOT_ID = "siro/size-guide";

export const sizeGuideRegistration: SlotRegistration = {
  id: SIZE_GUIDE_SLOT_ID,
  priority: 130,
  component: SizeGuideSlot,
};

/**
 * Explicit opt-in registration for the PDP size guide slot.
 * Importing this module has no side effect; call it once during bootstrap.
 */
export function registerSizeGuide(): void {
  registerSlotComponent(SIZE_GUIDE_SLOT_NAME, sizeGuideRegistration);
}
