import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { BLOG_ID, BlogFooterLink } from "./index";

export const BLOG_SLOT_NAME: SlotName = "footer";
export const BLOG_SLOT_ID = BLOG_ID;
export const BLOG_PRIORITY = 120;

export const blogRegistration: SlotRegistration = {
  id: BLOG_SLOT_ID,
  priority: BLOG_PRIORITY,
  component: BlogFooterLink,
};

/**
 * Explicit opt-in registration for the footer slot (registry entry),
 * after the returns-rma footer link. Importing this module has no side
 * effect; call it once during storefront bootstrap (via
 * PLUGIN_SLOT_REGISTRY).
 */
export function registerBlog(): void {
  registerSlotComponent(BLOG_SLOT_NAME, blogRegistration);
}
