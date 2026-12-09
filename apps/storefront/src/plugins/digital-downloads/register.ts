import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { DIGITAL_DOWNLOADS_ID, DigitalDownloadsAccount } from "./index";

export const DIGITAL_DOWNLOADS_SLOT_NAME: SlotName = "my-account";
export const DIGITAL_DOWNLOADS_SLOT_ID = DIGITAL_DOWNLOADS_ID;

export const digitalDownloadsRegistration: SlotRegistration = {
  id: DIGITAL_DOWNLOADS_SLOT_ID,
  priority: 110,
  component: DigitalDownloadsAccount,
};

/**
 * Explicit opt-in registration for the my-account downloads lookup.
 * Importing this module has no side effect; call it once during
 * storefront bootstrap (via PLUGIN_SLOT_REGISTRY). Priority 110 keeps
 * it after the priority-100 account panels.
 */
export function registerDigitalDownloads(): void {
  registerSlotComponent(DIGITAL_DOWNLOADS_SLOT_NAME, digitalDownloadsRegistration);
}
