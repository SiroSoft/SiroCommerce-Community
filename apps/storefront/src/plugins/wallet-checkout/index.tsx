"use client";

/**
 * Wallet Checkout slot (siro/wallet-checkout): checkout surface.
 *
 * Shows the enabled wallets (Apple Pay / Google Pay) with honest device
 * capability detection. The actual payment sheet confirms the backend
 * PaymentIntent client secret with Stripe.js at order placement (see the
 * plugin README); this surface never invents availability the browser
 * cannot support. Every label comes from the locale copy.
 */

import { useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { useCopy } from "@/lib/i18n-client";
import { fetchWalletConfig, type WalletPublicConfig } from "./api";

export const WALLET_CHECKOUT_ID = "siro/wallet-checkout";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const listStyle: CSSProperties = { listStyle: "none", margin: "8px 0", padding: 0, display: "grid", gap: 6 };
const itemStyle: CSSProperties = {
  display: "flex",
  flexWrap: "wrap",
  gap: 8,
  alignItems: "center",
  justifyContent: "space-between",
  padding: "10px 14px",
  border: "1px solid #e5e7eb",
  borderRadius: 12,
  fontSize: 14,
};
const nameStyle: CSSProperties = { fontWeight: 700 };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "6px 0 0" };

interface ApplePaySessionLike {
  canMakePayments?: () => boolean;
}

/** Apple Pay needs Safari's ApplePaySession; Google Pay rides PaymentRequest. */
export function walletDeviceSupport(): { applePay: boolean; googlePay: boolean } {
  if (typeof window === "undefined") return { applePay: false, googlePay: false };
  const applePaySession = (window as unknown as { ApplePaySession?: ApplePaySessionLike }).ApplePaySession;
  let applePay = false;
  try {
    applePay = typeof applePaySession?.canMakePayments === "function" && applePaySession.canMakePayments() === true;
  } catch {
    applePay = false;
  }
  const googlePay = typeof window.PaymentRequest === "function";
  return { applePay, googlePay };
}

export function WalletCheckout(_props: SlotProps) {
  const copy = useCopy().walletCheckout;
  const [config, setConfig] = useState<WalletPublicConfig | null>(null);
  const [support, setSupport] = useState({ applePay: false, googlePay: false });

  useEffect(() => {
    setSupport(walletDeviceSupport());
    let cancelled = false;
    fetchWalletConfig()
      .then((value) => {
        if (!cancelled) setConfig(value);
      })
      .catch(() => {
        if (!cancelled) setConfig(null);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  if (config === null || !config.enabled || !config.show_on_checkout) return null;
  const wallets = [
    ...(config.apple_pay_enabled
      ? [{ key: "apple_pay", label: copy.applePay, available: support.applePay }]
      : []),
    ...(config.google_pay_enabled
      ? [{ key: "google_pay", label: copy.googlePay, available: support.googlePay }]
      : []),
  ];
  if (wallets.length === 0) return null;

  return (
    <section aria-label={copy.title} data-testid="wallet-checkout" style={sectionStyle}>
      <h2>{copy.title}</h2>
      <p>{copy.description}</p>
      <ul style={listStyle}>
        {wallets.map((wallet) => (
          <li key={wallet.key} data-testid={`wallet-${wallet.key}`} style={itemStyle}>
            <span style={nameStyle}>{wallet.label}</span>
            <span>{wallet.available ? copy.available : copy.unavailable}</span>
          </li>
        ))}
      </ul>
      <p style={noteStyle}>{copy.checkoutNote}</p>
      {config.mode !== "live" ? (
        <p data-testid="wallet-sandbox-note" style={noteStyle}>
          {copy.sandboxNote}
        </p>
      ) : null}
    </section>
  );
}
