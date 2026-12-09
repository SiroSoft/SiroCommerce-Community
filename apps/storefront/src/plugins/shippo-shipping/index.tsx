"use client";

/**
 * Shippo Shipping cart/checkout slot (siro/shippo-shipping).
 *
 * The shopper enters a destination country and parcel weight and sees the
 * enabled carriers' options from the public quote endpoint. Rates are
 * estimates (fake transport until a Shippo token is configured and live-verified)
 * and the copy says so. Nothing is fetched until the form submits; every
 * label comes from the locale copy (no hard-coded strings).
 */

import { useState, type CSSProperties, type FormEvent } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { formatMinor } from "@/lib/money";
import { requestShippoQuote, type ShippoRate } from "./api";

export const SHIPPO_SHIPPING_ID = "siro/shippo-shipping";

const sectionStyle: CSSProperties = { margin: "24px 0" };
const formStyle: CSSProperties = { display: "flex", flexWrap: "wrap", gap: 12, alignItems: "end", margin: "12px 0" };
const labelStyle: CSSProperties = { display: "flex", flexDirection: "column", gap: 4, fontSize: 14, fontWeight: 600 };
const inputStyle: CSSProperties = {
  padding: "8px 10px",
  borderRadius: 8,
  border: "1px solid #d1d5db",
  fontSize: 14,
  minWidth: 160,
};
const buttonStyle: CSSProperties = {
  padding: "8px 16px",
  borderRadius: 999,
  border: "1px solid #111827",
  background: "#111827",
  color: "#ffffff",
  fontSize: 14,
  fontWeight: 600,
  cursor: "pointer",
};
const listStyle: CSSProperties = { listStyle: "none", margin: "12px 0", padding: 0, display: "grid", gap: 8 };
const itemStyle: CSSProperties = {
  display: "flex",
  flexWrap: "wrap",
  gap: 12,
  alignItems: "center",
  justifyContent: "space-between",
  padding: "12px 16px",
  border: "1px solid #e5e7eb",
  borderRadius: 12,
};
const metaStyle: CSSProperties = { fontSize: 13, color: "#4b5563" };
const errorStyle: CSSProperties = { fontSize: 14, fontWeight: 600, color: "#b91c1c" };

export function ShippoShippingQuote({ locale = "en" }: SlotProps) {
  const copy = useCopy().shippoShipping;
  const [destination, setDestination] = useState("");
  const [weightKg, setWeightKg] = useState("1");
  const [results, setResults] = useState<ShippoRate[] | null>(null);
  const [loading, setLoading] = useState(false);
  const [failed, setFailed] = useState(false);

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    const weight = Number.parseFloat(weightKg.replace(",", "."));
    if (!/^[A-Za-z]{2}$/.test(destination.trim()) || !Number.isFinite(weight) || weight <= 0) {
      setResults(null);
      setFailed(true);
      return;
    }
    setLoading(true);
    setFailed(false);
    try {
      setResults(await requestShippoQuote(destination.trim().toUpperCase(), weight));
    } catch {
      setResults(null);
      setFailed(true);
    } finally {
      setLoading(false);
    }
  };

  return (
    <section aria-label={copy.title} data-testid="shippo-shipping-quote" style={sectionStyle}>
      <h2>{copy.title}</h2>
      <p>{copy.description}</p>
      <form onSubmit={handleSubmit} data-testid="shippo-shipping-form" style={formStyle}>
        <label style={labelStyle}>
          {copy.destinationCountry}
          <input
            type="text"
            value={destination}
            onChange={(event) => setDestination(event.target.value)}
            placeholder={copy.destinationPlaceholder}
            required
            maxLength={2}
            autoComplete="country"
            data-testid="shippo-shipping-destination"
            style={inputStyle}
          />
        </label>
        <label style={labelStyle}>
          {copy.weightKg}
          <input
            type="text"
            inputMode="decimal"
            value={weightKg}
            onChange={(event) => setWeightKg(event.target.value)}
            placeholder={copy.weightPlaceholder}
            required
            data-testid="shippo-shipping-weight"
            style={inputStyle}
          />
        </label>
        <button type="submit" disabled={loading} data-testid="shippo-shipping-submit" style={buttonStyle}>
          {loading ? copy.quoting : copy.quote}
        </button>
      </form>
      {failed ? (
        <p role="alert" data-testid="shippo-shipping-error" style={errorStyle}>
          {copy.error}
        </p>
      ) : null}
      {results !== null && results.length === 0 ? <p data-testid="shippo-shipping-empty">{copy.empty}</p> : null}
      {results !== null && results.length > 0 ? (
        <>
          <ul data-testid="shippo-shipping-results" style={listStyle}>
            {results.map((rate) => (
              <li key={`${rate.carrier}:${rate.service}`} style={itemStyle}>
                <div>
                  <strong>{rate.service_label}</strong>
                  <div style={metaStyle}>
                    {fill(copy.etaDays, { min: rate.eta_days_min, max: rate.eta_days_max })}
                  </div>
                </div>
                <strong>{formatMinor(rate.amount_minor, rate.currency, locale)}</strong>
              </li>
            ))}
          </ul>
          <p style={metaStyle}>{copy.estimateNote}</p>
        </>
      ) : null}
    </section>
  );
}
