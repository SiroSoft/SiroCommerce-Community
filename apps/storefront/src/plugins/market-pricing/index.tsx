"use client";

/**
 * Market Pricing slot (siro/market-pricing): pdp.below-atc.
 *
 * Shows the resolved price for the shopper's selected market (explicit
 * market price or converted + rounded by the backend) with a market
 * selector when more than one market is enabled. Nothing renders until
 * the public contract confirms the plugin is enabled with markets;
 * `unavailable` prices (merchant opted out of base fallback) are hidden,
 * `base_fallback` prices render with an explanatory note. Every label
 * comes from locale copy (no hard-coded strings).
 */

import { useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { formatMinor, isSupportedCurrency } from "@/lib/money";
import { fetchMarkets, fetchProductMarketPrices, type Market, type MarketPrice } from "./api";

export const MARKET_PRICING_ID = "siro/market-pricing";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const rowStyle: CSSProperties = { display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" };
const selectStyle: CSSProperties = {
  padding: "6px 10px",
  border: "1px solid #e5e7eb",
  borderRadius: 10,
  fontSize: 14,
  background: "transparent",
};
const priceStyle: CSSProperties = { fontSize: 18, fontWeight: 700 };
const compareStyle: CSSProperties = { fontSize: 14, color: "#6b7280", textDecoration: "line-through" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "6px 0 0" };

function productIdFrom(props: SlotProps): string {
  const value = props.data?.productId;
  return typeof value === "string" ? value : "";
}

export function MarketPricingPdp(props: SlotProps) {
  const copy = useCopy().marketPricing;
  const locale = useLocale();
  const productId = productIdFrom(props);
  const [markets, setMarkets] = useState<Market[]>([]);
  const [marketCode, setMarketCode] = useState("");
  const [prices, setPrices] = useState<MarketPrice[]>([]);

  useEffect(() => {
    let cancelled = false;
    fetchMarkets()
      .then((result) => {
        if (cancelled) return;
        if (!result.enabled || result.markets.length === 0) {
          setMarkets([]);
          return;
        }
        setMarkets(result.markets);
        const first = result.markets[0];
        if (first) {
          setMarketCode((current) =>
            result.markets.some((market) => market.market_code === current)
              ? current
              : first.market_code,
          );
        }
      })
      .catch(() => {
        if (!cancelled) setMarkets([]);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    if (marketCode === "" || productId === "") {
      setPrices([]);
      return;
    }
    let cancelled = false;
    fetchProductMarketPrices(marketCode, productId)
      .then((list) => {
        if (!cancelled) setPrices(list);
      })
      .catch(() => {
        if (!cancelled) setPrices([]);
      });
    return () => {
      cancelled = true;
    };
  }, [marketCode, productId]);

  const visible = prices.filter((price) => price.source !== "unavailable" && isSupportedCurrency(price.currency));
  if (markets.length === 0 || visible.length === 0) return null;

  const market = markets.find((entry) => entry.market_code === marketCode) ?? markets[0];
  if (!market) return null;
  const amounts = visible.map((price) => price.price_minor);
  const min = Math.min(...amounts);
  const max = Math.max(...amounts);
  const firstPrice = visible[0];
  if (!firstPrice) return null;
  const currency = firstPrice.currency;
  const compare = visible.length === 1 ? firstPrice.compare_price_minor : null;
  const isFallback = visible.every((price) => price.source === "base_fallback");
  const priceText =
    min === max
      ? formatMinor(min, currency, locale)
      : fill(copy.priceRange, {
          min: formatMinor(min, currency, locale),
          max: formatMinor(max, currency, locale),
        });

  return (
    <section aria-label={copy.title} data-testid="market-pricing-pdp" style={sectionStyle}>
      <div style={rowStyle}>
        <span>{fill(copy.priceIn, { market: market.name })}</span>
        <span data-testid="market-pricing-price" style={priceStyle}>
          {priceText}
        </span>
        {compare !== null && compare > min ? (
          <span data-testid="market-pricing-compare" style={compareStyle}>
            {formatMinor(compare, currency, locale)}
          </span>
        ) : null}
        {markets.length > 1 ? (
          <label>
            <span className="sr-only">{copy.marketLabel}</span>
            <select
              aria-label={copy.marketLabel}
              data-testid="market-pricing-select"
              style={selectStyle}
              value={marketCode}
              onChange={(event) => setMarketCode(event.target.value)}
            >
              {markets.map((entry) => (
                <option key={entry.market_code} value={entry.market_code}>
                  {fill(copy.marketOption, { market: entry.name, currency: entry.currency })}
                </option>
              ))}
            </select>
          </label>
        ) : null}
      </div>
      {isFallback ? (
        <p data-testid="market-pricing-fallback-note" style={noteStyle}>
          {copy.fallbackNote}
        </p>
      ) : null}
    </section>
  );
}
