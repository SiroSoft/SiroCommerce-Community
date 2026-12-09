import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { HOSTED_SEARCH_ID, HostedSearchBox } from "./index";

export const HOSTED_SEARCH_SLOT_NAME: SlotName = "header";
export const HOSTED_SEARCH_SLOT_ID = HOSTED_SEARCH_ID;

export const hostedSearchRegistration: SlotRegistration = {
  id: HOSTED_SEARCH_SLOT_ID,
  priority: 90,
  component: HostedSearchBox,
};

/**
 * Explicit opt-in registration for the header search box. Importing this
 * module has no side effect; call it once during storefront bootstrap
 * (via PLUGIN_SLOT_REGISTRY). Priority 90 keeps it before the
 * shopper-assistant header entry (200).
 */
export function registerHostedSearch(): void {
  registerSlotComponent(HOSTED_SEARCH_SLOT_NAME, hostedSearchRegistration);
}
