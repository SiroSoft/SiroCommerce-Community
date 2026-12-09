import { registerSlotComponent } from "@/slots";
import type { SlotName, SlotRegistration } from "@/slots";
import {
  PRODUCT_AUCTIONS_ID,
  ProductAuctionsAccountLink,
  ProductAuctionsFooterLink,
  ProductAuctionsSlot,
} from "./index";

export const PRODUCT_AUCTIONS_SLOT_NAME: SlotName = "pdp";
export const PRODUCT_AUCTIONS_SLOT_ID = PRODUCT_AUCTIONS_ID;
export const PRODUCT_AUCTIONS_PRIORITY = 130;

export const productAuctionsRegistration: SlotRegistration = {
  id: PRODUCT_AUCTIONS_SLOT_ID,
  priority: PRODUCT_AUCTIONS_PRIORITY,
  component: ProductAuctionsSlot,
};

export const productAuctionsFooterRegistration: SlotRegistration = {
  id: PRODUCT_AUCTIONS_SLOT_ID,
  priority: 118,
  component: ProductAuctionsFooterLink,
};

export const productAuctionsAccountRegistration: SlotRegistration = {
  id: PRODUCT_AUCTIONS_SLOT_ID,
  priority: 120,
  component: ProductAuctionsAccountLink,
};

export const PRODUCT_AUCTIONS_SLOTS: readonly SlotName[] = ["pdp", "footer", "my-account"];

/**
 * Explicit opt-in registration (registry entry): PDP panel after
 * Product Q&A, plus footer and my-account links so the auction list
 * and bidder view are discoverable. The registry holds one entry per
 * extension id (the pdp half); the other two slots register here —
 * the same shape as Returns & RMA. Importing this module has no side
 * effect.
 */
export function registerProductAuctions(): void {
  registerSlotComponent(PRODUCT_AUCTIONS_SLOT_NAME, productAuctionsRegistration);
  registerSlotComponent("footer", productAuctionsFooterRegistration);
  registerSlotComponent("my-account", productAuctionsAccountRegistration);
}
