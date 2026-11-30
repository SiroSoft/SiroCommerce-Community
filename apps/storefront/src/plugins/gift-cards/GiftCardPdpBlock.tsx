"use client";

import { useEffect, useState } from "react";
import type { SlotProps } from "@/slots";
import { formatMinor } from "@/lib/money";
import {
  addCartLine,
  clearGiftCardScheduleDate,
  extensionBase,
  getGiftCardScheduleDate,
  newIdempotencyKey,
  readCurrentCart,
  readIntentResult,
  readProductStatus,
  scopeHeaders,
  setCartCookies,
  type GiftCardProductStatus,
} from "./api";

function readString(data: SlotProps["data"], key: string): string {
  const value = data?.[key];
  return typeof value === "string" ? value.trim() : "";
}

/**
 * Gift-card purchase block for `pdp.below-atc` (SPEC-gift-cards §5).
 *
 * The slot only carries productId/productSlug/category, so the block
 * fetches the product status: a non-gift-card product renders nothing.
 * The shopper picks a denomination (variant), names a recipient, and
 * the block's own CTA posts the intent first, then adds the variant
 * to the core cart (the intent owns the recipient, the core cart owns
 * the line). While loading, a fixed-height skeleton reserves the space
 * so the page does not shift (no CLS); a failed fetch renders nothing
 * rather than a broken block. The scheduled delivery date (Pro) is
 * read from the shared schedule-date store at submit time.
 */
export function GiftCardPdpBlock({ locale, data }: SlotProps) {
  const productId = readString(data, "productId");
  const [status, setStatus] = useState<GiftCardProductStatus | null>(null);
  const [loaded, setLoaded] = useState(false);
  const [variantId, setVariantId] = useState("");
  const [qty, setQty] = useState(1);
  const [recipientName, setRecipientName] = useState("");
  const [recipientEmail, setRecipientEmail] = useState("");
  const [message, setMessage] = useState("");
  const [adding, setAdding] = useState(false);
  const [added, setAdded] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (productId === "") {
      setLoaded(true);
      return;
    }
    const base = extensionBase();
    if (base === "") {
      setLoaded(true);
      return;
    }
    const controller = new AbortController();
    void (async () => {
      try {
        const response = await fetch(`${base}/product-status?product_id=${encodeURIComponent(productId)}`, {
          cache: "no-store",
          headers: scopeHeaders(locale),
          signal: controller.signal,
        });
        if (!response.ok) throw new Error(`Gift card status request failed: ${response.status}`);
        const parsed = readProductStatus(await response.json());
        setStatus(parsed);
        const first = (parsed?.denominations ?? []).find((entry) => entry.purchasable);
        if (first) setVariantId(first.variant_id);
      } catch {
        if (!controller.signal.aborted) setStatus(null);
      } finally {
        if (!controller.signal.aborted) setLoaded(true);
      }
    })();
    return () => controller.abort();
  }, [productId, locale]);

  if (!loaded) {
    return (
      <div
        className="gift-cards-pdp gift-cards-pdp--loading"
        style={{ minHeight: 96 }}
        aria-busy="true"
        aria-label="Loading gift card options"
        data-testid="gift-cards-pdp-skeleton"
      />
    );
  }

  if (status === null || !status.is_gift_card || status.denominations.length === 0) return null;

  const purchasable = status.denominations.filter((entry) => entry.purchasable);
  const selected = status.denominations.find((entry) => entry.variant_id === variantId) ?? purchasable[0];
  const currency = "VND";

  const addGiftCard = async () => {
    if (adding || !selected) return;
    if (recipientEmail.trim() === "" || !recipientEmail.includes("@")) {
      setError("Enter the recipient's email address.");
      return;
    }
    if (message.length > 500) {
      setError("The message must be 500 characters or fewer.");
      return;
    }
    setError("");
    setAdding(true);
    try {
      const current = readCurrentCart();
      const intentBody: Record<string, unknown> = {
        variant_id: selected.variant_id,
        recipient_name: recipientName.trim() === "" ? undefined : recipientName.trim(),
        recipient_email: recipientEmail.trim(),
        message: message.trim() === "" ? undefined : message.trim(),
      };
      const deliverAt = getGiftCardScheduleDate();
      if (deliverAt !== null) intentBody.deliver_at = deliverAt;
      if (current.cartId) {
        intentBody.cart_id = current.cartId;
        if (current.cartToken) intentBody.cart_token = current.cartToken;
      }
      const intentResponse = await fetch(`${extensionBase()}/intents`, {
        method: "POST",
        cache: "no-store",
        headers: {
          ...scopeHeaders(locale),
          "Content-Type": "application/json",
          "Idempotency-Key": newIdempotencyKey(),
        },
        body: JSON.stringify(intentBody),
      });
      if (intentResponse.status === 429) {
        setError("Too many attempts. Please try again later.");
        return;
      }
      if (!intentResponse.ok) {
        const body: unknown = await intentResponse.json().catch(() => undefined);
        const detail =
          typeof body === "object" && body !== null && "message" in body && typeof body.message === "string"
            ? body.message
            : "Could not save the gift card. Please try again.";
        setError(detail);
        return;
      }
      const intent = readIntentResult(await intentResponse.json());
      if (intent === null) {
        setError("Could not save the gift card. Please try again.");
        return;
      }
      const addedLine = await addCartLine(intent.cart_id, intent.access_token, selected.variant_id, qty);
      if (!addedLine) {
        setError("Could not add the gift card to your bag. Please try again.");
        return;
      }
      setCartCookies(intent.cart_id, intent.access_token);
      clearGiftCardScheduleDate();
      setAdded(true);
    } catch {
      setError("Could not add the gift card to your bag. Please try again.");
    } finally {
      setAdding(false);
    }
  };

  return (
    <section className="gift-cards-pdp" aria-label="Buy a gift card" data-testid="gift-cards-pdp">
      <h2>Give a gift card</h2>
      <p className="muted">
        Pick an amount, name the recipient, and the code is emailed to them after payment
        {getGiftCardScheduleDate() !== null ? ` on ${getGiftCardScheduleDate()}` : ""}.
      </p>
      <label>
        Amount
        <select
          value={selected?.variant_id ?? ""}
          onChange={(event) => setVariantId(event.target.value)}
          aria-label="Gift card amount"
        >
          {status.denominations.map((entry) => (
            <option key={entry.variant_id} value={entry.variant_id} disabled={!entry.purchasable}>
              {formatMinor(entry.price_minor, currency, locale)}
              {!entry.purchasable ? " (unavailable)" : ""}
            </option>
          ))}
        </select>
      </label>
      <label>
        Quantity
        <select value={qty} onChange={(event) => setQty(Number(event.target.value))} aria-label="Gift card quantity">
          {[1, 2, 3, 4, 5].map((value) => (
            <option key={value} value={value}>
              {value}
            </option>
          ))}
        </select>
      </label>
      <label>
        Recipient&rsquo;s name
        <input
          type="text"
          value={recipientName}
          onChange={(event) => setRecipientName(event.target.value)}
          placeholder="Friend's name"
          autoComplete="off"
        />
      </label>
      <label>
        Recipient&rsquo;s email
        <input
          type="email"
          value={recipientEmail}
          onChange={(event) => setRecipientEmail(event.target.value)}
          placeholder="friend@example.com"
          autoComplete="off"
          required
        />
      </label>
      <label>
        Message (optional)
        <textarea
          value={message}
          onChange={(event) => setMessage(event.target.value)}
          maxLength={500}
          rows={2}
          placeholder="Happy birthday!"
        />
      </label>
      {error !== "" ? (
        <p role="alert" className="gift-cards-pdp__error">
          {error}
        </p>
      ) : null}
      {added ? (
        <p role="status" className="gift-cards-pdp__added">
          Gift card added to your bag. <a href="/cart">View bag</a>
        </p>
      ) : null}
      <button
        type="button"
        className="button"
        onClick={() => void addGiftCard()}
        disabled={adding || selected === undefined}
        aria-busy={adding}
      >
        {adding ? "Adding…" : "Add gift card to bag"}
      </button>
    </section>
  );
}
