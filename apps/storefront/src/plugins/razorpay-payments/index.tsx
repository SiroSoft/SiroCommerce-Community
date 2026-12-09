"use client";

/**
 * Razorpay Payments checkout slot (siro/razorpay-payments).
 *
 * Renders the Razorpay payment option messaging on checkout. Nothing
 * renders until the public payload confirms the gateway is enabled for
 * this scope and surface; every label comes from the locale copy (no
 * hard-coded strings). Opening Razorpay Checkout itself uses the
 * Checkout.js contract from the backend order-creation route (README).
 */

import { useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { fetchRazorpayPublic, type RazorpayPublic } from "./api";

export const RAZORPAY_ID = "siro/razorpay-payments";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "6px 0 0" };

export function RazorpayCheckout(_props: SlotProps) {
  const copy = useCopy().razorpay;
  const [gateway, setGateway] = useState<RazorpayPublic | null>(null);

  useEffect(() => {
    let cancelled = false;
    fetchRazorpayPublic()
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
    <section aria-label={copy.checkoutTitle} data-testid="razorpay-checkout" style={sectionStyle}>
      <h2>{copy.checkoutTitle}</h2>
      <p>{copy.description}</p>
      <p style={noteStyle}>{copy.methodsNote}</p>
      {gateway.currencies.length > 0 ? (
        <p data-testid="razorpay-currencies" style={noteStyle}>
          {fill(copy.currenciesNote, { currencies: gateway.currencies.join(", ") })}
        </p>
      ) : null}
      {gateway.mode !== "live" ? (
        <p data-testid="razorpay-test-note" style={noteStyle}>
          {copy.testNote}
        </p>
      ) : null}
    </section>
  );
}
