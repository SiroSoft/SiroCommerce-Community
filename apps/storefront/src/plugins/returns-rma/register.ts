import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { ReturnsRmaAccount, ReturnsRmaFooterLink } from "./index";

export const RETURNS_RMA_SLOT_ID = "siro/returns-rma";

export const returnsRmaAccountRegistration: SlotRegistration = {
  id: RETURNS_RMA_SLOT_ID,
  priority: 110,
  component: ReturnsRmaAccount,
};

export const returnsRmaFooterRegistration: SlotRegistration = {
  id: RETURNS_RMA_SLOT_ID,
  priority: 115,
  component: ReturnsRmaFooterLink,
};

export const RETURNS_RMA_SLOTS: readonly SlotName[] = ["my-account", "footer"];

/**
 * Explicit opt-in registration for both Returns & RMA slots. Importing
 * this module has no side effects; call once during storefront
 * bootstrap when the extension is enabled for the active
 * store/channel.
 *
 * NOTE (registry shape): `PLUGIN_SLOT_REGISTRY` holds one entry per
 * extension id (the registry test forbids duplicate ids), so this
 * module registers under a single `my-account` entry (priority 110,
 * after the priority-100 account panels) and also registers the
 * footer slot here (priority 115, after gdpr-requests 105 and
 * product-compare 110) — the same shape as GDPR Data Requests.
 */
export function registerReturnsRma(): void {
  registerSlotComponent("my-account", returnsRmaAccountRegistration);
  registerSlotComponent("footer", returnsRmaFooterRegistration);
}
