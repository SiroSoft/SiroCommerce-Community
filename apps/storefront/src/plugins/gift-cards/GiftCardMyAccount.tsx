"use client";

import { useEffect, useState } from "react";
import { getCustomerAccessToken } from "@/services/customer";
import { formatMinor } from "@/lib/money";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { useSessionVersion } from "@/plugins/preorder-sales/PreorderMyAccount";
import {
  extensionBase,
  newIdempotencyKey,
  readBalance,
  readMyGiftCards,
  scopeHeaders,
  type GiftCardBalance,
  type GiftCardMyCard,
} from "./api";

/**
 * "My gift cards" for the `my-account` slot (SPEC-gift-cards §5).
 *
 * Signed-in customers only: the customer access token lives in memory
 * (`@/services/customer`); without it the slot renders nothing. Codes
 * are masked — the full code is never shown here. Balance expands per
 * card (live read), and a delivery can be re-sent (rate-limited to
 * one per hour server-side). Re-reads the token whenever the session
 * changes (B-03, preorder pattern).
 */
export function GiftCardMyAccount({ locale }: { locale?: string }) {
  const copy = useCopy().giftCards;
  const [cards, setCards] = useState<GiftCardMyCard[] | null>(null);
  const [balances, setBalances] = useState<Record<string, GiftCardBalance>>({});
  const [expanded, setExpanded] = useState<string | null>(null);
  const [resent, setResent] = useState<string | null>(null);
  const [error, setError] = useState("");
  const sessionVersion = useSessionVersion();

  useEffect(() => {
    const token = getCustomerAccessToken();
    if (token === "") return;
    const controller = new AbortController();
    void (async () => {
      try {
        const response = await fetch(`${extensionBase()}/my-gift-cards`, {
          cache: "no-store",
          headers: { ...scopeHeaders(locale), Authorization: `Bearer ${token}` },
          signal: controller.signal,
        });
        if (!response.ok) throw new Error(`My gift cards request failed: ${response.status}`);
        setCards(readMyGiftCards(await response.json()));
      } catch {
        if (!controller.signal.aborted) setCards([]);
      }
    })();
    return () => controller.abort();
  }, [locale, sessionVersion]);

  if (cards === null) return null;

  const expand = async (card: GiftCardMyCard) => {
    if (expanded === card.id) {
      setExpanded(null);
      return;
    }
    setExpanded(card.id);
    if (balances[card.id]) return;
    const token = getCustomerAccessToken();
    if (token === "") return;
    try {
      const response = await fetch(`${extensionBase()}/my-gift-cards/${encodeURIComponent(card.id)}/balance`, {
        cache: "no-store",
        headers: { ...scopeHeaders(locale), Authorization: `Bearer ${token}` },
      });
      if (!response.ok) return;
      const balance = readBalance(await response.json());
      if (balance !== null) setBalances((current) => ({ ...current, [card.id]: balance }));
    } catch {
      // Balance is best-effort; the list still renders.
    }
  };

  const resend = async (card: GiftCardMyCard) => {
    const token = getCustomerAccessToken();
    if (token === "") return;
    setError("");
    try {
      const response = await fetch(`${extensionBase()}/my-gift-cards/${encodeURIComponent(card.id)}/resend`, {
        method: "POST",
        cache: "no-store",
        headers: {
          ...scopeHeaders(locale),
          Authorization: `Bearer ${token}`,
          "Content-Type": "application/json",
          "Idempotency-Key": newIdempotencyKey(),
        },
        body: JSON.stringify({}),
      });
      if (response.status === 429) {
        setError(copy.errResendRate);
        return;
      }
      if (!response.ok) {
        setError(copy.errResend);
        return;
      }
      setResent(card.id);
    } catch {
      setError(copy.errResend);
    }
  };

  return (
    <section className="gift-cards-account" aria-label={copy.myTitle} data-testid="gift-cards-my-account">
      <h2>{copy.myTitle}</h2>
      {cards.length === 0 ? (
        <p className="muted">{copy.empty}</p>
      ) : (
        <ul className="gift-cards-account__list">
          {cards.map((card) => {
            const balance = balances[card.id];
            return (
              <li key={card.id} className="gift-cards-account__item" data-testid="gift-cards-account-item">
                <span>
                  {fill(copy.amountFor, {
                    amount: formatMinor(card.amount_minor, card.currency, locale),
                    recipient: card.recipient_name ?? card.recipient_email_masked,
                    code: card.code_masked,
                  })}
                </span>
                <span className="muted">
                  {card.status}
                  {card.delivery_status ? fill(copy.deliveryStatus, { status: card.delivery_status }) : ""}
                  {card.expires_at ? fill(copy.expires, { date: card.expires_at }) : copy.doesNotExpire}
                </span>
                <button type="button" onClick={() => void expand(card)} aria-expanded={expanded === card.id}>
                  {expanded === card.id ? copy.hideBalance : copy.showBalance}
                </button>
                {expanded === card.id && balance ? (
                  <span className="muted">
                    {fill(copy.balance, {
                      balance:
                        balance.balance_minor === null
                          ? copy.balanceUnavailable
                          : formatMinor(balance.balance_minor, balance.currency, locale),
                      state: balance.state,
                    })}
                  </span>
                ) : null}
                {card.delivery_status === "sent" || card.delivery_status === "failed" ? (
                  <button type="button" onClick={() => void resend(card)}>
                    {copy.resend}
                  </button>
                ) : null}
                {resent === card.id ? (
                  <span role="status" className="muted">
                    {copy.resent}
                  </span>
                ) : null}
              </li>
            );
          })}
        </ul>
      )}
      {error !== "" ? (
        <p role="alert" className="gift-cards-account__error">
          {error}
        </p>
      ) : null}
    </section>
  );
}
