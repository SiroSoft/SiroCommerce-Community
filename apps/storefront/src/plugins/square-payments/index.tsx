"use client";

/**
 * Square Payments checkout slot (siro/square-payments).
 *
 * Renders only when the backend public payload confirms Square is enabled
 * for this scope. The shopper pays a placed order (order number + email,
 * verified server-side) with a card tokenized by the Square Web Payments
 * SDK; amount/currency always come from the order. In sandbox mode
 * without application/location IDs a deterministic test source is used so
 * the fake-transport flow can be exercised end to end. Every label comes
 * from the locale copy (no hard-coded strings).
 */

import { useEffect, useRef, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { useCopy } from "@/lib/i18n-client";
import { createSquarePayment, fetchSquareConfig, type SquarePublicConfig } from "./api";

export const SQUARE_PAYMENTS_ID = "siro/square-payments";
export const SQUARE_SANDBOX_SOURCE = "cnon:card-nonce-ok";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const formStyle: CSSProperties = { display: "grid", gap: 10, maxWidth: 480 };
const fieldStyle: CSSProperties = { display: "grid", gap: 4, fontSize: 14, fontWeight: 600 };
const inputStyle: CSSProperties = {
  padding: "10px 12px",
  border: "1px solid #d1d5db",
  borderRadius: 10,
  fontSize: 14,
  fontWeight: 400,
  width: "100%",
  boxSizing: "border-box",
};
const buttonStyle: CSSProperties = {
  padding: "11px 16px",
  border: "none",
  borderRadius: 10,
  background: "#111827",
  color: "#fff",
  fontSize: 14,
  fontWeight: 700,
  cursor: "pointer",
};
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "6px 0 0" };
const errorStyle: CSSProperties = { fontSize: 13, color: "#b91c1c", margin: "6px 0 0" };
const successStyle: CSSProperties = { fontSize: 13, color: "#047857", margin: "6px 0 0", fontWeight: 600 };

interface SquareCard {
  attach: (selector: string) => Promise<void>;
  tokenize: () => Promise<{ status: string; token?: string }>;
  destroy?: () => Promise<void>;
}

interface SquarePaymentsSdk {
  card: () => Promise<SquareCard>;
}

interface SquareGlobal {
  payments: (applicationId: string, locationId: string) => Promise<SquarePaymentsSdk>;
}

function squareGlobal(): SquareGlobal | null {
  if (typeof window === "undefined") return null;
  const candidate = (window as unknown as { Square?: SquareGlobal }).Square;
  return candidate && typeof candidate.payments === "function" ? candidate : null;
}

function loadSquareSdk(mode: string): Promise<SquareGlobal> {
  const existing = squareGlobal();
  if (existing) return Promise.resolve(existing);
  const src = mode === "production"
    ? "https://web.squarecdn.com/v1/square.js"
    : "https://sandbox.web.squarecdn.com/v1/square.js";
  return new Promise((resolve, reject) => {
    const script = document.createElement("script");
    script.src = src;
    script.async = true;
    script.onload = () => {
      const sdk = squareGlobal();
      if (sdk) resolve(sdk);
      else reject(new Error("Square SDK unavailable"));
    };
    script.onerror = () => reject(new Error("Square SDK failed to load"));
    document.head.appendChild(script);
  });
}

export function SquarePaymentsCheckout(_props: SlotProps) {
  const copy = useCopy().squarePayments;
  const [config, setConfig] = useState<SquarePublicConfig | null>(null);
  const [orderNumber, setOrderNumber] = useState("");
  const [email, setEmail] = useState("");
  const [country, setCountry] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [resultState, setResultState] = useState("");
  const cardRef = useRef<SquareCard | null>(null);
  const cardReadyRef = useRef(false);

  useEffect(() => {
    let cancelled = false;
    fetchSquareConfig()
      .then((value) => {
        if (!cancelled) {
          setConfig(value);
          if (value && value.countries.length > 0) setCountry(value.countries[0] ?? "");
        }
      })
      .catch(() => {
        if (!cancelled) setConfig(null);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  const hasSdkIds = Boolean(config?.application_id && config?.location_id);

  useEffect(() => {
    if (!config || !hasSdkIds) return;
    let cancelled = false;
    loadSquareSdk(config.mode)
      .then((sdk) => sdk.payments(config.application_id, config.location_id))
      .then((payments) => payments.card())
      .then(async (card) => {
        if (cancelled) return;
        await card.attach("#square-card-container");
        cardRef.current = card;
        cardReadyRef.current = true;
      })
      .catch(() => {
        cardReadyRef.current = false;
      });
    return () => {
      cancelled = true;
      cardReadyRef.current = false;
      const card = cardRef.current;
      cardRef.current = null;
      if (card?.destroy) void card.destroy().catch(() => undefined);
    };
  }, [config, hasSdkIds]);

  if (config === null || !config.enabled || !config.show_on_checkout) return null;
  const sandbox = config.mode !== "production";
  const useTestSource = sandbox && !hasSdkIds;
  const blocked = !config.configured || (!hasSdkIds && !sandbox);

  async function onPay() {
    if (!config || busy) return;
    setBusy(true);
    setError("");
    setResultState("");
    try {
      let sourceId = SQUARE_SANDBOX_SOURCE;
      if (hasSdkIds) {
        if (!cardRef.current || !cardReadyRef.current) throw new Error(copy.error);
        const tokenized = await cardRef.current.tokenize();
        if (tokenized.status !== "OK" || !tokenized.token) throw new Error(copy.error);
        sourceId = tokenized.token;
      }
      const result = await createSquarePayment({
        orderNumber: orderNumber.trim(),
        email: email.trim(),
        sourceId,
        country,
      });
      if (result.state === "failed") {
        setError(copy.declined);
      } else {
        setResultState(result.state);
      }
    } catch (caught) {
      setError(caught instanceof Error && caught.message ? caught.message : copy.error);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section aria-label={copy.title} data-testid="square-payments" style={sectionStyle}>
      <h2>{copy.title}</h2>
      <p>{copy.description}</p>
      <div style={formStyle}>
        <label style={fieldStyle}>
          {copy.orderNumber}
          <input
            data-testid="square-order-number"
            style={inputStyle}
            value={orderNumber}
            onChange={(event) => setOrderNumber(event.target.value)}
            autoComplete="off"
          />
        </label>
        <label style={fieldStyle}>
          {copy.email}
          <input
            data-testid="square-email"
            style={inputStyle}
            type="email"
            value={email}
            onChange={(event) => setEmail(event.target.value)}
            autoComplete="email"
          />
        </label>
        {config.countries.length > 0 ? (
          <label style={fieldStyle}>
            {copy.country}
            <select
              data-testid="square-country"
              style={inputStyle}
              value={country}
              onChange={(event) => setCountry(event.target.value)}
            >
              {config.countries.map((code) => (
                <option key={code} value={code}>
                  {code}
                </option>
              ))}
            </select>
          </label>
        ) : null}
        {hasSdkIds ? (
          <div>
            <span style={{ fontSize: 14, fontWeight: 600 }}>{copy.cardLabel}</span>
            <div id="square-card-container" data-testid="square-card-container" style={{ marginTop: 4 }} />
          </div>
        ) : null}
        <button
          type="button"
          data-testid="square-pay-button"
          style={{ ...buttonStyle, opacity: blocked || busy ? 0.6 : 1 }}
          disabled={blocked || busy || orderNumber.trim() === "" || email.trim() === ""}
          onClick={() => void onPay()}
        >
          {busy ? copy.paying : copy.payButton}
        </button>
      </div>
      {blocked ? <p style={noteStyle}>{copy.notConfigured}</p> : null}
      {useTestSource ? (
        <p data-testid="square-test-source-note" style={noteStyle}>
          {copy.testSourceNote}
        </p>
      ) : null}
      {sandbox ? (
        <p data-testid="square-sandbox-note" style={noteStyle}>
          {copy.sandboxNote}
        </p>
      ) : null}
      {error ? (
        <p role="alert" data-testid="square-error" style={errorStyle}>
          {error}
        </p>
      ) : null}
      {resultState ? (
        <p role="status" data-testid="square-success" style={successStyle}>
          {resultState === "authorized" ? copy.authorized : copy.success}
        </p>
      ) : null}
    </section>
  );
}
