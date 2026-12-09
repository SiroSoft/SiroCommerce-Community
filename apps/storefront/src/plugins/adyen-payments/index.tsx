"use client";

/**
 * Adyen Payments checkout slot (siro/adyen-payments).
 *
 * Renders the Adyen payment option messaging on checkout. Nothing
 * renders until the public payload confirms the gateway is enabled for
 * this scope and surface; every label comes from the locale copy (no
 * hard-coded strings). Opening Adyen Checkout itself uses the
 * hosted-checkout redirect from the backend session route (README).
 */

import { useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { fetchAdyenPublic, type AdyenPublic } from "./api";

export const ADYEN_ID = "siro/adyen-payments";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "6px 0 0" };

export function AdyenCheckout(_props: SlotProps) {
  const copy = useCopy().adyen;
  const [gateway, setGateway] = useState<AdyenPublic | null>(null);

  useEffect(() => {
    let cancelled = false;
    fetchAdyenPublic()
      .then((data) => {
        if (!cancelled) {
          setGateway(data !== null && data.show_on_checkout ? data : null);
        }
      })
      .catch(() => {
        if (!cancelled) setGateway(null);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  if (gateway === null) return null;

  return (
    <section aria-label={copy.checkoutTitle} data-testid="adyen-checkout" style={sectionStyle}>
      <h2>{copy.checkoutTitle}</h2>
      <p>{copy.description}</p>
      <p style={noteStyle}>{copy.methodsNote}</p>
      {gateway.currencies.length > 0 ? (
        <p data-testid="adyen-currencies" style={noteStyle}>
          {fill(copy.currenciesNote, { currencies: gateway.currencies.join(", ") })}
        </p>
      ) : null}
      {gateway.mode !== "live" ? (
        <p data-testid="adyen-sandbox-note" style={noteStyle}>
          {copy.sandboxNote}
        </p>
      ) : null}
    </section>
  );
}
