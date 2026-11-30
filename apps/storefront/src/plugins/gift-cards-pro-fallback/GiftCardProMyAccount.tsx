"use client";

/**
 * Community-safe fallback for `gift-cards-pro/GiftCardProMyAccount`
 * (B1). The Pro my-account panel is never registered in this tree (see
 * `gift-cards-pro-fallback/register.ts`), so this renders nothing; it
 * exists only so the shared slot types and tests keep compiling when
 * the Pro dir is absent.
 */
export function GiftCardProMyAccount(_props: { locale?: string }) {
  return null;
}
