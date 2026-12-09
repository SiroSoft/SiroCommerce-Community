"use client";

/**
 * BNPL messaging slots (siro/bnpl): checkout + pdp.below-atc.
 *
 * Renders the enabled pay-later providers (Klarna / Afterpay / Affirm)
 * with their installment counts. Nothing renders until the public payload
 * confirms at least one provider is enabled for this scope and surface;
 * every label comes from the locale copy (no hard-coded strings).
 */

import { useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { fetchBnplProviders, type BnplProvider } from "./api";

export const BNPL_ID = "siro/bnpl";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const listStyle: CSSProperties = { listStyle: "none", margin: "8px 0", padding: 0, display: "grid", gap: 6 };
const itemStyle: CSSProperties = {
  padding: "10px 14px",
  border: "1px solid #e5e7eb",
  borderRadius: 12,
  fontSize: 14,
  fontWeight: 600,
};
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "6px 0 0" };

function BnplMessaging({ surface }: { surface: "checkout" | "pdp" }) {
  const copy = useCopy().bnpl;
  const [providers, setProviders] = useState<BnplProvider[]>([]);

  useEffect(() => {
    let cancelled = false;
    fetchBnplProviders()
      .then((list) => {
        if (!cancelled) {
          setProviders(
            list.filter((provider) =>
              surface === "checkout" ? provider.show_on_checkout : provider.show_on_pdp,
            ),
          );
        }
      })
      .catch(() => {
        if (!cancelled) setProviders([]);
      });
    return () => {
      cancelled = true;
    };
  }, [surface]);

  if (providers.length === 0) return null;
  const sandbox = providers.some((provider) => provider.mode !== "live");

  return (
    <section
      aria-label={surface === "checkout" ? copy.checkoutTitle : copy.pdpTitle}
      data-testid={`bnpl-${surface}`}
      style={sectionStyle}
    >
      <h2>{surface === "checkout" ? copy.checkoutTitle : copy.pdpTitle}</h2>
      <p>{copy.description}</p>
      <ul style={listStyle}>
        {providers.map((provider) => (
          <li key={provider.provider} data-testid={`bnpl-provider-${provider.provider}`} style={itemStyle}>
            {fill(copy.providerLine, { label: provider.label, installments: provider.installments })}
          </li>
        ))}
      </ul>
      <p style={noteStyle}>{copy.eligibilityNote}</p>
      {sandbox ? (
        <p data-testid="bnpl-sandbox-note" style={noteStyle}>
          {copy.sandboxNote}
        </p>
      ) : null}
    </section>
  );
}

export function BnplCheckout(_props: SlotProps) {
  return <BnplMessaging surface="checkout" />;
}

export function BnplPdp(_props: SlotProps) {
  return <BnplMessaging surface="pdp" />;
}
