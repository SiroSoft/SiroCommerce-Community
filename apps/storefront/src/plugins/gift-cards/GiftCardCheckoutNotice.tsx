"use client";

import { useEffect, useState } from "react";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { deliverAtLabel, extensionBase, readCartGiftCards, readCurrentCart, scopeHeaders, type GiftCardCart } from "./api";

/**
 * Gift-card summary for the `checkout` slot (SPEC-gift-cards §5, G12).
 *
 * Read-only summary: "Gift card(s) in this order will be emailed to
 * <recipient> after payment." The slot is a sibling after the flow and
 * writes nothing into the place payload. Renders nothing without a
 * cart session or when the cart holds no gift-card lines.
 */
export function GiftCardCheckoutNotice({ locale }: { locale?: string }) {
  const copy = useCopy().giftCards;
  const [payload, setPayload] = useState<GiftCardCart | null>(null);

  useEffect(() => {
    const current = readCurrentCart();
    const cartId = current.cartId;
    const cartToken = current.cartToken;
    if (!cartId || !cartToken) return;
    const controller = new AbortController();
    void (async () => {
      try {
        const response = await fetch(
          `${extensionBase()}/cart/${encodeURIComponent(cartId)}?token=${encodeURIComponent(cartToken)}`,
          { cache: "no-store", headers: scopeHeaders(locale), signal: controller.signal },
        );
        if (!response.ok) throw new Error(`Gift card cart request failed: ${response.status}`);
        const parsed = readCartGiftCards(await response.json());
        if (parsed !== null && parsed.has_gift_cards) setPayload(parsed);
      } catch {
        if (!controller.signal.aborted) setPayload(null);
      }
    })();
    return () => controller.abort();
  }, [locale]);

  if (payload === null || !payload.has_gift_cards || payload.lines.length === 0) return null;

  return (
    <section className="gift-cards-checkout" aria-label={copy.checkoutAria} data-testid="gift-cards-checkout">
      <ul className="gift-cards-checkout__lines">
        {payload.lines.map((line) => (
          <li key={line.cart_line_id}>
            {fill(copy.checkoutLine, {
              recipient: line.recipient_name ?? line.recipient_email,
              email: line.recipient_email,
              when: deliverAtLabel(line.deliver_at, copy.rightAfterPayment),
            })}
          </li>
        ))}
      </ul>
    </section>
  );
}
