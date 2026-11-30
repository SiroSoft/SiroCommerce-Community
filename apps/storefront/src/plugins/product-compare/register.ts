import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import { CompareCardToggle, ComparePdpToggle } from "./index";
import { LazyCompareTray } from "./lazy";

export const PRODUCT_COMPARE_SLOT_ID = "siro/product-compare";
export const PRODUCT_COMPARE_CARD_SLOT: SlotName = "product-card.actions";
export const PRODUCT_COMPARE_PDP_SLOT: SlotName = "pdp.below-atc";
export const PRODUCT_COMPARE_FOOTER_SLOT: SlotName = "footer";

export const productCompareTrayRegistration: SlotRegistration = {
  id: PRODUCT_COMPARE_SLOT_ID,
  priority: 110,
  component: LazyCompareTray,
};

export const productCompareCardRegistration: SlotRegistration = {
  id: PRODUCT_COMPARE_SLOT_ID,
  priority: 100,
  component: CompareCardToggle,
};

export const productComparePdpRegistration: SlotRegistration = {
  id: PRODUCT_COMPARE_SLOT_ID,
  priority: 100,
  component: ComparePdpToggle,
};

export const PRODUCT_COMPARE_SLOTS: readonly SlotName[] = [
  PRODUCT_COMPARE_FOOTER_SLOT,
  PRODUCT_COMPARE_CARD_SLOT,
  PRODUCT_COMPARE_PDP_SLOT,
];

/**
 * Explicit opt-in registration for all three compare slots. Importing this
 * module has no side effects; call once during storefront bootstrap when
 * the extension is enabled for the active store/channel.
 *
 * NOTE (registry shape): `PLUGIN_SLOT_REGISTRY` holds one entry per
 * extension id (the registry test forbids duplicate ids), so this module
 * registers under a single `footer` entry and also registers the other
 * two slots here — the same shape as Loyalty Points (one `my-account`
 * entry, register fn also registers the other four). All three
 * registrations carry the same extension id; priorities match the backend
 * manifest (footer 110, product-card.actions 100, pdp.below-atc 100).
 * Intended order on `pdp.below-atc` (all priority 100, id-sort):
 * gift-cards → preorder-sales → product-compare → sticky-add-to-cart,
 * then loyalty-points at 120. On `footer`: recently-viewed (100) then
 * product-compare (110).
 */
export function registerProductCompare(): void {
  registerSlotComponent(PRODUCT_COMPARE_FOOTER_SLOT, productCompareTrayRegistration);
  registerSlotComponent(PRODUCT_COMPARE_CARD_SLOT, productCompareCardRegistration);
  registerSlotComponent(PRODUCT_COMPARE_PDP_SLOT, productComparePdpRegistration);
}
