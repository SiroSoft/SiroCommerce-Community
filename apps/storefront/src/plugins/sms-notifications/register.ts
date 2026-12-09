import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import {
  SMS_NOTIFICATIONS_ID,
  SmsNotificationsAccount,
  SmsNotificationsCheckout,
} from "./index";

export const SMS_NOTIFICATIONS_SLOT_ID = SMS_NOTIFICATIONS_ID;

export const smsCheckoutRegistration: SlotRegistration = {
  id: SMS_NOTIFICATIONS_SLOT_ID,
  priority: 120,
  component: SmsNotificationsCheckout,
};

export const smsAccountRegistration: SlotRegistration = {
  id: SMS_NOTIFICATIONS_SLOT_ID,
  priority: 120,
  component: SmsNotificationsAccount,
};

export const SMS_NOTIFICATIONS_SLOTS: readonly SlotName[] = ["checkout", "my-account"];

/**
 * Explicit opt-in registration for both SMS slots. Importing this
 * module has no side effects; call once during storefront bootstrap
 * when the extension is enabled for the active store/channel.
 *
 * NOTE (registry shape): `PLUGIN_SLOT_REGISTRY` holds one entry per
 * extension id, so this module registers under a single `checkout`
 * entry and also registers the my-account slot here — the same shape
 * as GDPR Requests. Checkout priority 120 sits after delivery slots
 * (90) and payment widgets: consent is asked once the order details
 * are settled, before placing the order.
 */
export function registerSmsNotifications(): void {
  registerSlotComponent("checkout", smsCheckoutRegistration);
  registerSlotComponent("my-account", smsAccountRegistration);
}
