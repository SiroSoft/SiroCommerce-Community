"use client";

import { useCopy } from "@/lib/i18n-client";

/**
 * Community-safe fallback for `gift-cards-pro/GiftCardPrintablePage`
 * (B1). The Pro printable endpoint does not exist in this tree, so a
 * `/gift-card/<id>` link can never resolve to a card here: render the
 * same not-found state the Pro page shows for a wrong or revoked
 * token (same section, test id and copy), with no fetch and no code.
 */
export function GiftCardPrintablePage() {
  const copy = useCopy().giftCards;
  return (
    <section className="gift-card-printable" data-testid="gift-card-printable-missing">
      <h1>{copy.notFoundTitle}</h1>
      <p className="muted">{copy.notFoundBody}</p>
    </section>
  );
}
