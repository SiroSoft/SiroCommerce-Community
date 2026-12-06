"use client";

import { useEffect, useState } from "react";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { expectedDateLabel, extensionBase, readCartPreorders, readCurrentCart, scopeHeaders, type PreorderCartPayload } from "./api";

/**
 * Pre-order notice for the `cart` slot (SPEC-pre-order §2.1, D6).
 *
 * Reads the cart id/token from the `siro_cart_id` / `siro_cart_token`
 * cookies and calls the token-gated cart read. Renders nothing while
 * loading, without a cart session, or when the cart holds no preorder
 * lines. With preorder lines it shows a "Pre-order" badge per line with
 * its live expected date, plus the ship-when-whole line for mixed carts.
 */
export function PreorderCartNotice({ locale }: { locale?: string }) {
  const copy = useCopy().preorder;
  const [payload, setPayload] = useState<PreorderCartPayload | null>(null);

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
        if (!response.ok) throw new Error(`Pre-order cart request failed: ${response.status}`);
        const parsed = readCartPreorders(await response.json());
        if (parsed !== null && parsed.has_preorder) setPayload(parsed);
      } catch {
        if (!controller.signal.aborted) setPayload(null);
      }
    })();
    return () => controller.abort();
  }, [locale]);

  if (payload === null || !payload.has_preorder || payload.lines.length === 0) return null;

  return (
    <section className="preorder-cart" aria-label={copy.cartAria} data-testid="preorder-cart">
      <ul className="preorder-cart__lines">
        {payload.lines.map((line) => (
          <li key={line.cart_line_id} className="preorder-cart__line">
            <span className="preorder-cart__badge">{copy.badge}</span>
            <span>
              {line.name} × {line.qty}
            </span>
            <span className="muted">{fill(copy.expected, { date: expectedDateLabel(line.expected_date, copy.toBeConfirmed) })}</span>
            {line.expected_note !== null && line.expected_note !== "" ? <span className="muted">{line.expected_note}</span> : null}
          </li>
        ))}
      </ul>
      {payload.ship_when_whole ? (
        <p className="muted">{copy.shipWhenWhole}</p>
      ) : null}
    </section>
  );
}
