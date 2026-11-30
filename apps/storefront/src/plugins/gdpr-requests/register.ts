import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { GdprFooterLink, GdprRequestsAccount } from "./index";

export const GDPR_REQUESTS_SLOT_ID = "siro/gdpr-requests";

export const gdprAccountRegistration: SlotRegistration = {
  id: GDPR_REQUESTS_SLOT_ID,
  priority: 100,
  component: GdprRequestsAccount,
};

export const gdprFooterRegistration: SlotRegistration = {
  id: GDPR_REQUESTS_SLOT_ID,
  priority: 105,
  component: GdprFooterLink,
};

export const GDPR_REQUESTS_SLOTS: readonly SlotName[] = ["my-account", "footer"];

/**
 * Explicit opt-in registration for both GDPR slots. Importing this module
 * has no side effects; call once during storefront bootstrap when the
 * extension is enabled for the active store/channel.
 *
 * NOTE (registry shape): `PLUGIN_SLOT_REGISTRY` holds one entry per
 * extension id (the registry test forbids duplicate ids), so this module
 * registers under a single `my-account` entry and also registers the
 * footer slot here — the same shape as Loyalty Points (one `my-account`
 * entry, register fn also registers the other slots). Both registrations
 * carry the same extension id; priorities match the backend manifest
 * (§10: my-account 100, footer 105). Intended order on my-account:
 * gdpr-requests (100) then loyalty-points (100) then preorder-sales
 * (100); on footer: store-locator (80) then contact-widget (90) then
 * email-capture (95) then recently-viewed (100) then gdpr-requests (105).
 */
export function registerGdprRequests(): void {
  registerSlotComponent("my-account", gdprAccountRegistration);
  registerSlotComponent("footer", gdprFooterRegistration);
}
