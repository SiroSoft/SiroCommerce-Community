"use client";

/**
 * Hosted Search header slot (siro/hosted-search).
 *
 * A search box backed by the plugin's public contract (Algolia/Typesense
 * when configured, native catalog search as fallback). Nothing is
 * fetched until the shopper submits or types at least two characters;
 * every label comes from locale copy (no hard-coded strings).
 */

import { useEffect, useRef, useState, type CSSProperties, type FormEvent } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { searchProducts, type HostedSearchItem } from "./api";

export const HOSTED_SEARCH_ID = "siro/hosted-search";

type SearchState =
  | { kind: "idle" }
  | { kind: "loading" }
  | { kind: "error" }
  | { kind: "done"; query: string; total: number; items: HostedSearchItem[] };

const wrapStyle: CSSProperties = { position: "relative", minWidth: 220 };
const formStyle: CSSProperties = { display: "flex", gap: 8, alignItems: "center" };
const inputStyle: CSSProperties = {
  padding: "8px 10px",
  borderRadius: 999,
  border: "1px solid #d1d5db",
  fontSize: 14,
  minWidth: 180,
};
const buttonStyle: CSSProperties = {
  padding: "8px 14px",
  borderRadius: 999,
  border: "1px solid #111827",
  background: "#111827",
  color: "#ffffff",
  fontSize: 14,
  fontWeight: 600,
  cursor: "pointer",
};
const panelStyle: CSSProperties = {
  position: "absolute",
  top: "calc(100% + 8px)",
  left: 0,
  right: 0,
  zIndex: 40,
  background: "#ffffff",
  border: "1px solid #e5e7eb",
  borderRadius: 12,
  boxShadow: "0 12px 32px rgba(17, 24, 39, 0.16)",
  padding: 8,
  display: "grid",
  gap: 4,
};
const itemStyle: CSSProperties = {
  display: "flex",
  justifyContent: "space-between",
  gap: 12,
  padding: "8px 10px",
  borderRadius: 8,
  color: "#111827",
  textDecoration: "none",
  fontSize: 14,
};
const metaStyle: CSSProperties = { fontSize: 13, color: "#4b5563", whiteSpace: "nowrap" };
const messageStyle: CSSProperties = { padding: "8px 10px", fontSize: 14, color: "#374151" };
const errorStyle: CSSProperties = { ...messageStyle, color: "#b91c1c", fontWeight: 600 };

function formatPrice(item: HostedSearchItem, locale: string): string {
  if (item.price_minor <= 0 || item.currency === "") return "";
  try {
    return new Intl.NumberFormat(locale, { style: "currency", currency: item.currency }).format(
      item.price_minor / 100,
    );
  } catch {
    return `${(item.price_minor / 100).toFixed(2)} ${item.currency}`;
  }
}

export function HostedSearchBox({ locale = "en" }: SlotProps) {
  const copy = useCopy().hostedSearch;
  const [query, setQuery] = useState("");
  const [state, setState] = useState<SearchState>({ kind: "idle" });
  const requestSeq = useRef(0);

  useEffect(() => {
    const trimmed = query.trim();
    if (trimmed.length < 2) {
      setState({ kind: "idle" });
      return;
    }
    const seq = ++requestSeq.current;
    const timer = setTimeout(() => {
      setState({ kind: "loading" });
      searchProducts(trimmed)
        .then((result) => {
          if (requestSeq.current === seq) {
            setState({ kind: "done", query: trimmed, total: result.total, items: result.items });
          }
        })
        .catch(() => {
          if (requestSeq.current === seq) setState({ kind: "error" });
        });
    }, 300);
    return () => clearTimeout(timer);
  }, [query]);

  function onSubmit(event: FormEvent) {
    event.preventDefault();
    const trimmed = query.trim();
    if (trimmed === "") return;
    window.location.href = `/search?q=${encodeURIComponent(trimmed)}`;
  }

  const showPanel = state.kind !== "idle";

  return (
    <div style={wrapStyle} data-testid="hosted-search">
      <form style={formStyle} onSubmit={onSubmit} role="search" data-testid="hosted-search-form">
        <label className="sr-only" htmlFor="hosted-search-input">
          {copy.label}
        </label>
        <input
          id="hosted-search-input"
          data-testid="hosted-search-input"
          style={inputStyle}
          type="search"
          value={query}
          placeholder={copy.placeholder}
          onChange={(event) => setQuery(event.target.value)}
          autoComplete="off"
        />
        <button type="submit" style={buttonStyle} data-testid="hosted-search-submit">
          {copy.submit}
        </button>
      </form>
      {showPanel ? (
        <div style={panelStyle} data-testid="hosted-search-panel">
          {state.kind === "loading" ? <p style={messageStyle}>{copy.searching}</p> : null}
          {state.kind === "error" ? (
            <p style={errorStyle} role="alert">
              {copy.error}
            </p>
          ) : null}
          {state.kind === "done" && state.items.length === 0 ? (
            <p style={messageStyle}>{fill(copy.empty, { query: state.query })}</p>
          ) : null}
          {state.kind === "done"
            ? state.items.map((item) => (
                <a key={item.id} href={`/product/${item.slug}`} style={itemStyle} data-testid="hosted-search-item">
                  <span>{item.name}</span>
                  <span style={metaStyle}>
                    {formatPrice(item, locale)} · {item.in_stock ? copy.inStock : copy.outOfStock}
                  </span>
                </a>
              ))
            : null}
          {state.kind === "done" && state.total > state.items.length ? (
            <a href={`/search?q=${encodeURIComponent(state.query)}`} style={itemStyle}>
              <span>{copy.viewAll}</span>
            </a>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
