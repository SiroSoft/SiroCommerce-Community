import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { FORM_BUILDER_ID, FormBuilderFooter } from "./index";

export const FORM_BUILDER_SLOT_NAME: SlotName = "footer";
export const FORM_BUILDER_SLOT_ID = FORM_BUILDER_ID;
export const FORM_BUILDER_PRIORITY = 120;

export const formBuilderRegistration: SlotRegistration = {
  id: FORM_BUILDER_SLOT_ID,
  priority: FORM_BUILDER_PRIORITY,
  component: FormBuilderFooter,
};

/**
 * Explicit opt-in registration for the footer slot (registry entry),
 * after Returns & RMA. The footer embed links published forms to
 * /forms/<slug>. Importing this module has no side effect; call it
 * once during storefront bootstrap (via PLUGIN_SLOT_REGISTRY).
 */
export function registerFormBuilder(): void {
  registerSlotComponent(FORM_BUILDER_SLOT_NAME, formBuilderRegistration);
}
