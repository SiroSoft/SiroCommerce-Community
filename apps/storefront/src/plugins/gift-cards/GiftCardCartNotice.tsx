"use client";

import { useEffect, useState } from "react";
import { formatMinor } from "@/lib/money";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import {
  deliverAtLabel,
  extensionBase,
  newIdempotencyKey,
  readCartGiftCards,
  readCurrentCart,
  scopeHeaders,
  type GiftCardCart,
} from "./api";

/**
 * Gift-card notice for the `cart` slot (SPEC-gift-cards §5).
 *
 * Reads the cart id/token from the `siro_cart_id` / `siro_cart_token`
 * cookies and calls the token-gated cart read. Renders nothing while
 * loading, without a cart session, or when the cart holds no gift-card
 * lines. With gift-card lines it shows "Gift card for <recipient>" per
 * line plus the scheduled delivery date, and lets the shopper edit the
 * recipient before placing (PUT intents).
 */
export function GiftCardCartNotice({ locale }: { locale?: string }) {
  const copy = useCopy().giftCards;
  const [payload, setPayload] = useState<GiftCardCart | null>(null);
  const [editing, setEditing] = useState<string | null>(null);
  const [editName, setEditName] = useState("");
  const [editEmail, setEditEmail] = useState("");
  const [editMessage, setEditMessage] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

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

  const saveRecipient = async (variantId: string) => {
    if (saving) return;
    if (editEmail.trim() === "" || !editEmail.includes("@")) {
      setError(copy.errRecipientEmail);
      return;
    }
    setError("");
    setSaving(true);
    try {
      const current = readCurrentCart();
      const response = await fetch(`${extensionBase()}/intents`, {
        method: "PUT",
        cache: "no-store",
        headers: {
          ...scopeHeaders(locale),
          "Content-Type": "application/json",
          "Idempotency-Key": newIdempotencyKey(),
        },
        body: JSON.stringify({
          cart_id: payload.cart_id,
          token: current.cartToken ?? "",
          variant_id: variantId,
          recipient_name: editName.trim() === "" ? undefined : editName.trim(),
          recipient_email: editEmail.trim(),
          message: editMessage.trim() === "" ? undefined : editMessage.trim(),
        }),
      });
      if (!response.ok) {
        setError(copy.errUpdateRecipient);
        return;
      }
      setPayload({
        ...payload,
        lines: payload.lines.map((line) =>
          line.variant_id === variantId
            ? {
                ...line,
                recipient_name: editName.trim() === "" ? null : editName.trim(),
                recipient_email: editEmail.trim(),
                message: editMessage.trim() === "" ? null : editMessage.trim(),
              }
            : line,
        ),
      });
      setEditing(null);
    } catch {
      setError(copy.errUpdateRecipient);
    } finally {
      setSaving(false);
    }
  };

  return (
    <section className="gift-cards-cart" aria-label={copy.cartAria} data-testid="gift-cards-cart">
      <ul className="gift-cards-cart__lines">
        {payload.lines.map((line) => (
          <li key={line.cart_line_id} className="gift-cards-cart__line">
            <span>
              {fill(copy.cartLine, {
                recipient: line.recipient_name ?? line.recipient_email,
                amount: formatMinor(line.unit_price_minor, "VND", locale),
                qty: line.qty,
              })}
            </span>
            <span className="muted">
              {fill(copy.delivered, { when: deliverAtLabel(line.deliver_at, copy.rightAfterPayment) })}
              {line.message ? ` · “${line.message}”` : ""}
            </span>
            {editing === line.variant_id ? (
              <span className="gift-cards-cart__edit">
                <label>
                  {copy.recipientName}
                  <input type="text" value={editName} onChange={(event) => setEditName(event.target.value)} />
                </label>
                <label>
                  {copy.recipientEmail}
                  <input type="email" value={editEmail} onChange={(event) => setEditEmail(event.target.value)} required />
                </label>
                <label>
                  {copy.message}
                  <input type="text" value={editMessage} onChange={(event) => setEditMessage(event.target.value)} maxLength={500} />
                </label>
                {error !== "" ? (
                  <span role="alert" className="gift-cards-cart__error">
                    {error}
                  </span>
                ) : null}
                <button type="button" onClick={() => void saveRecipient(line.variant_id)} disabled={saving} aria-busy={saving}>
                  {saving ? copy.saving : copy.saveRecipient}
                </button>
                <button type="button" onClick={() => setEditing(null)}>
                  {copy.cancel}
                </button>
              </span>
            ) : (
              <button
                type="button"
                onClick={() => {
                  setEditing(line.variant_id);
                  setEditName(line.recipient_name ?? "");
                  setEditEmail(line.recipient_email);
                  setEditMessage(line.message ?? "");
                  setError("");
                }}
              >
                {copy.editRecipient}
              </button>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}
