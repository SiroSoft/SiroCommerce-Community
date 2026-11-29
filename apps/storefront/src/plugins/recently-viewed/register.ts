import { registerSlotComponent } from "@/slots";
import { LazyRecentlyViewedStrip } from "./lazy";

export const RECENTLY_VIEWED_SLOT_ID = "siro/recently-viewed";

/**
 * Explicit opt-in registration for the footer slot. Importing this module has
 * no side effects; call once during storefront bootstrap when the extension
 * is enabled for the active store/channel. The strip self-hides when its
 * public endpoint is disabled or unavailable.
 */
export function registerRecentlyViewed(): void {
  registerSlotComponent("footer", {
    id: RECENTLY_VIEWED_SLOT_ID,
    priority: 100,
    component: LazyRecentlyViewedStrip,
  });
}
