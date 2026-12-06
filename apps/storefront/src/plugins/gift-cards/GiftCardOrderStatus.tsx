"use client";

import { useEffect, useState } from "react";
import { getCustomerAccessToken } from "@/services/customer";
import { formatMinor } from "@/lib/money";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { useSessionVersion } from "@/plugins/preorder-sales/PreorderMyAccount";
import { extensionBase, readOrderGiftCards, scopeHeaders, type GiftCardOrderStatus } from "./api";

/**
 * Gift-card panel for the `order-status` slot (SPEC-gift-cards §5).
 *
 * Reads `order` + `guest_token` from the URL (the storefront guest
 * order-link format) and calls the token-gated order-status endpoint.
 * Signed-in customers right after placing have no guest token in the
 * URL — the customer token is sent instead. Delivery status per
 * gift-card line + masked recipient email — never the code. Renders
 * nothing when there is no order id, no usable credential, or no gift
 * card on the order.
 */
export function GiftCardOrderStatus({ locale }: { locale?: string }) {
  const copy = useCopy().giftCards;
  const [status, setStatus] = useState<GiftCardOrderStatus | null>(null);
  // Same B-03 race as PreorderMyAccount: re-read the customer token when
  // the session changes, so signed-in customers landing on order-status
  // after a fresh load see their gift cards.
  const sessionVersion = useSessionVersion();

  useEffect(() => {
    if (typeof window === "undefined") return;
    const params = new URLSearchParams(window.location.search);
    const orderId = (params.get("order") ?? params.get("order_id") ?? "").trim();
    const guestToken = (params.get("guest_token") ?? "").trim();
    const customerToken = getCustomerAccessToken();
    if (orderId === "" || (guestToken === "" && customerToken === "")) return;
    const controller = new AbortController();
    void (async () => {
      try {
        const query = new URLSearchParams({ order_id: orderId });
        if (guestToken !== "") query.set("guest_token", guestToken);
        const headers = scopeHeaders(locale);
        if (guestToken === "" && customerToken !== "") headers.Authorization = `Bearer ${customerToken}`;
        const response = await fetch(`${extensionBase()}/order-status?${query.toString()}`, {
          cache: "no-store",
          headers,
          signal: controller.signal,
        });
        if (!response.ok) throw new Error(`Order gift cards request failed: ${response.status}`);
        setStatus(readOrderGiftCards(await response.json()));
      } catch {
        if (!controller.signal.aborted) setStatus(null);
      }
    })();
    return () => controller.abort();
  }, [locale, sessionVersion]);

  if (status === null || status.cards.length === 0) return null;

  return (
    <section className="gift-cards-order-status" aria-label={copy.orderTitle} data-testid="gift-cards-order-status">
      <h2>{copy.orderTitle}</h2>
      <ul className="gift-cards-order-status__list">
        {status.cards.map((card) => (
          <li key={card.id} data-testid="gift-cards-order-status-item">
            <span>
              {fill(copy.amountForRecipient, {
                amount: formatMinor(card.amount_minor, card.currency, locale),
                recipient: card.recipient_email_masked,
              })}
            </span>
            <span className="muted">
              {card.status}
              {card.delivery_status ? fill(copy.deliveryStatus, { status: card.delivery_status }) : ""}
              {card.deliver_at ? fill(copy.delivers, { date: card.deliver_at }) : ""}
            </span>
          </li>
        ))}
      </ul>
    </section>
  );
}
