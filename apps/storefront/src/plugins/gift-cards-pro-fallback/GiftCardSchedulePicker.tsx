"use client";

import type { SlotProps } from "@/slots";

/**
 * Community-safe fallback for `gift-cards-pro/GiftCardSchedulePicker`
 * (B1). The Pro schedule picker is never registered in this tree (see
 * `gift-cards-pro-fallback/register.ts`), so this renders nothing; it
 * exists only so the shared slot types and tests keep compiling when
 * the Pro dir is absent.
 */
export function GiftCardSchedulePicker(_props: SlotProps) {
  return null;
}
