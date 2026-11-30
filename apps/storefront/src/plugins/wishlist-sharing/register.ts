import { registerSlotComponent } from "@/slots";
import type { SlotRegistration } from "@/slots";
import { LazyWishlistSharePanel, LazyWishlistSharedView } from "./lazy";

export const WISHLIST_SHARING_SLOT_ID = "siro/wishlist-sharing";

export const wishlistSharingAccountRegistration: SlotRegistration = {
  id: WISHLIST_SHARING_SLOT_ID,
  priority: 100,
  component: LazyWishlistSharePanel,
};

export const wishlistSharingFooterRegistration: SlotRegistration = {
  id: WISHLIST_SHARING_SLOT_ID,
  priority: 100,
  component: LazyWishlistSharedView,
};

/**
 * Explicit opt-in registration for both wishlist-sharing slots.
 * Importing this module has no side effects; call once during
 * storefront bootstrap when the extension is enabled for the active
 * store/channel.
 *
 * NOTE (registry shape): `PLUGIN_SLOT_REGISTRY` holds one entry per
 * extension id (the registry test forbids duplicate ids), so this
 * module registers under a single `my-account` entry and also registers
 * the `footer` half here — the same shape as Loyalty Points (one
 * `my-account` entry, register fn also registers the other four).
 * Intended order on `my-account` (all priority 100, id-sort):
 * loyalty-points → preorder-sales → wishlist-sharing (this plugin's
 * share controls render last among the account panels). On `footer`
 * (all priority 100, id-sort): store-locator (80) → contact-widget
 * (90) → email-capture-popup (95) → recently-viewed → wishlist-sharing
 * (the takeover component returns null without the `wishlist-share`
 * parameter, so the order is visible only when a shared view is active
 * — and then the takeover replaces the page content).
 */
export function registerWishlistSharing(): void {
  registerSlotComponent("my-account", wishlistSharingAccountRegistration);
  registerSlotComponent("footer", wishlistSharingFooterRegistration);
}
