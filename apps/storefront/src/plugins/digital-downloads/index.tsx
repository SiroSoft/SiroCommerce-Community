"use client";

/**
 * Digital Downloads my-account slot (siro/digital-downloads).
 *
 * The shopper enters the order number + email from their order and
 * gets their downloadable files with signed, count-limited links
 * minted by the backend. Nothing is fetched until the form submits;
 * every label comes from the locale copy (no hard-coded strings).
 */

import { useState, type CSSProperties, type FormEvent } from "react";
import type { SlotProps } from "@/slots";
import { fill, type StorefrontCopy } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { lookupDownloads, type DownloadEntitlement } from "./api";

export const DIGITAL_DOWNLOADS_ID = "siro/digital-downloads";

type DownloadsCopy = StorefrontCopy["digitalDownloads"];

function stateLabel(state: string, copy: DownloadsCopy): string {
  switch (state) {
    case "active":
      return copy.states.active;
    case "revoked":
      return copy.states.revoked;
    case "expired":
      return copy.states.expired;
    case "exhausted":
      return copy.states.exhausted;
    case "disabled":
      return copy.states.disabled;
    default:
      return state;
  }
}

function formatDate(value: string | null, locale: string): string {
  if (!value) return "";
  const date = new Date(value.replace(" ", "T"));
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleDateString(locale, { year: "numeric", month: "short", day: "numeric" });
}

const sectionStyle: CSSProperties = { margin: "24px 0" };
const formStyle: CSSProperties = { display: "flex", flexWrap: "wrap", gap: 12, alignItems: "end", margin: "12px 0" };
const labelStyle: CSSProperties = { display: "flex", flexDirection: "column", gap: 4, fontSize: 14, fontWeight: 600 };
const inputStyle: CSSProperties = {
  padding: "8px 10px",
  borderRadius: 8,
  border: "1px solid #d1d5db",
  fontSize: 14,
  minWidth: 220,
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
const downloadStyle: CSSProperties = { ...buttonStyle, textDecoration: "none", display: "inline-block" };
const errorStyle: CSSProperties = { fontSize: 14, fontWeight: 600, color: "#b91c1c" };

export function DigitalDownloadsAccount({ locale = "en" }: SlotProps) {
  const copy = useCopy().digitalDownloads;
  const [orderNumber, setOrderNumber] = useState("");
  const [email, setEmail] = useState("");
  const [results, setResults] = useState<DownloadEntitlement[] | null>(null);
  const [loading, setLoading] = useState(false);
  const [failed, setFailed] = useState(false);

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setLoading(true);
    setFailed(false);
    try {
      setResults(await lookupDownloads(orderNumber.trim(), email.trim()));
    } catch {
      setResults(null);
      setFailed(true);
    } finally {
      setLoading(false);
    }
  };

  return (
    <section aria-label={copy.title} data-testid="digital-downloads-account" style={sectionStyle}>
      <h2>{copy.title}</h2>
      <p>{copy.description}</p>
      <form onSubmit={handleSubmit} data-testid="digital-downloads-form" style={formStyle}>
        <label style={labelStyle}>
          {copy.orderNumber}
          <input
            type="text"
            value={orderNumber}
            onChange={(event) => setOrderNumber(event.target.value)}
            placeholder={copy.orderNumberPlaceholder}
            required
            autoComplete="off"
            data-testid="digital-downloads-order-number"
            style={inputStyle}
          />
        </label>
        <label style={labelStyle}>
          {copy.email}
          <input
            type="email"
            value={email}
            onChange={(event) => setEmail(event.target.value)}
            placeholder={copy.emailPlaceholder}
            required
            autoComplete="email"
            data-testid="digital-downloads-email"
            style={inputStyle}
          />
        </label>
        <button type="submit" disabled={loading} data-testid="digital-downloads-submit" style={buttonStyle}>
          {loading ? copy.lookingUp : copy.lookup}
        </button>
      </form>
      {failed ? (
        <p role="alert" data-testid="digital-downloads-error" style={errorStyle}>
          {copy.error}
        </p>
      ) : null}
      {results !== null && results.length === 0 ? <p data-testid="digital-downloads-empty">{copy.empty}</p> : null}
      {results !== null && results.length > 0 ? (
        <ul data-testid="digital-downloads-results" style={listStyle}>
          {results.map((entitlement) => (
            <li key={entitlement.id} style={itemStyle}>
              <div>
                <strong>{entitlement.asset_name}</strong>
                <div style={metaStyle}>
                  {stateLabel(entitlement.state, copy)}
                  {" · "}
                  {entitlement.downloads_remaining === null
                    ? copy.unlimited
                    : fill(copy.remaining, { count: entitlement.downloads_remaining })}
                  {entitlement.expires_at
                    ? ` · ${fill(copy.expires, { date: formatDate(entitlement.expires_at, locale) })}`
                    : ""}
                </div>
              </div>
              {entitlement.download_url ? (
                <a
                  href={entitlement.download_url}
                  data-testid="digital-downloads-download"
                  style={downloadStyle}
                >
                  {copy.download}
                </a>
              ) : null}
            </li>
          ))}
        </ul>
      ) : null}
    </section>
  );
}
