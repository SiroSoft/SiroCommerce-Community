/**
 * Community-safe fallback for `gift-cards-pro/register` (B1).
 *
 * The Community mirror excludes `apps/storefront/src/plugins/gift-cards-pro/`
 * (Pro source must never ship in the public repo), so imports of
 * `@/plugins/gift-cards-pro/*` resolve here instead — via the
 * `tsconfig.json` paths fallback (typecheck + Next build) and the
 * conditional alias in `vitest.config.mts` (tests). This module exports
 * the same names with the same signatures, but registers nothing and
 * reports the Pro UI as unavailable: `registry.ts` omits the Pro entry
 * when `GIFT_CARDS_PRO_AVAILABLE` is false, and the printable page
 * renders the not-found state.
 *
 * No Pro feature code lives here: no schedule picker, no my-account
 * panel, no printable card, no Pro API calls.
 */
export const GIFT_CARDS_PRO_AVAILABLE = false as const;

export function registerGiftCardsPro(): void {
  // No-op: there is no Pro storefront module in this tree.
}
