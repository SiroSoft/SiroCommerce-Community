"use client";

/**
 * Table Rate Shipping slot (siro/table-rate-shipping): cart + checkout.
 *
 * On checkout the destination IS the checkout delivery address (passed
 * via slot data): there is no second country/region form to disagree
 * with it, and address or cart changes invalidate the shown selection
 * and re-load rates for the new destination. On cart (no address yet)
 * the shopper enters a destination, defaulted from the store
 * configuration / locale / currency — never hard-coded.
 *
 * Picking a rate binds it to the cart and asks the purchase flow to
 * re-quote, so the displayed total is the charged total. When a
 * previously picked rate no longer applies (destination/cart changed),
 * the backend quote falls back to the highest-priority applicable
 * rate; the slot says so instead of still showing "Selected".
 * Nothing renders without a cart; a failed rate load shows an error
 * with retry instead of silently hiding shipping. Every label comes
 * from locale copy (no hard-coded strings).
 */

import { useCallback, useEffect, useRef, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { formatMinor, isSupportedCurrency } from "@/lib/money";
import { storefrontCountryId, storefrontCurrencyId } from "@/lib/scope-env";
import {
  currentCart,
  fetchRates,
  selectRate,
  type TableRateOption,
  type TableRateQuote,
} from "./api";

export const TABLE_RATE_ID = "siro/table-rate-shipping";

/**
 * Announced after a rate is bound to the cart (and on load when one is
 * already bound and still applicable) so the order summary can show
 * the picked rate and its backend-priced shipping fee before a full
 * server quote exists. Detail: { label, amount_minor, currency }, or
 * null when the selection stops applying (destination/cart changed,
 * fallback pricing) so the summary drops the stale pick.
 */
export const SHIPPING_RATE_SELECTED_EVENT = "siro:shipping-rate-selected";

function announceSelectedRate(rate: TableRateOption) {
  window.dispatchEvent(
    new CustomEvent(SHIPPING_RATE_SELECTED_EVENT, {
      detail: { label: rate.label, amount_minor: rate.amount_minor, currency: rate.currency },
    }),
  );
}

function announceSelectionCleared() {
  window.dispatchEvent(
    new CustomEvent(SHIPPING_RATE_SELECTED_EVENT, { detail: null }),
  );
}

const sectionStyle: CSSProperties = { margin: "16px 0" };
const titleStyle: CSSProperties = { fontSize: 16, fontWeight: 700, margin: "0 0 4px" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "0 0 10px" };
const formStyle: CSSProperties = {
  display: "flex",
  gap: 8,
  flexWrap: "wrap",
  alignItems: "end",
  margin: "0 0 10px",
};
const fieldStyle: CSSProperties = { display: "grid", gap: 4, fontSize: 13, fontWeight: 600 };
const inputStyle: CSSProperties = {
  padding: "8px 10px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#d1d5db",
  borderRadius: 8,
  fontSize: 14,
  background: "transparent",
  color: "inherit",
  minWidth: 0,
};
const buttonStyle: CSSProperties = {
  padding: "8px 14px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#111827",
  borderRadius: 8,
  fontSize: 14,
  fontWeight: 600,
  background: "transparent",
  cursor: "pointer",
};
const rateStyle: CSSProperties = {
  display: "flex",
  alignItems: "center",
  justifyContent: "space-between",
  gap: 10,
  flexWrap: "wrap",
  width: "100%",
  padding: "10px 12px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#e5e7eb",
  borderRadius: 10,
  fontSize: 14,
  background: "transparent",
  cursor: "pointer",
  textAlign: "left",
};
const rateActiveStyle: CSSProperties = {
  ...rateStyle,
  borderColor: "#111827",
  fontWeight: 700,
};
const listStyle: CSSProperties = { display: "grid", gap: 8, margin: 0, padding: 0, listStyle: "none" };
const mutedStyle: CSSProperties = { fontSize: 13, color: "#6b7280" };
const errorStyle: CSSProperties = { fontSize: 13, color: "#b91c1c", margin: "6px 0 0" };
const selectedStyle: CSSProperties = { fontSize: 14, fontWeight: 600, margin: "8px 0 0" };
const fallbackStyle: CSSProperties = { fontSize: 13, color: "#92400e", margin: "8px 0 0" };

function dataString(data: Record<string, unknown> | undefined, key: string): string {
  const value = data?.[key];
  return typeof value === "string" ? value : "";
}

export function TableRateShippingSlot(props: SlotProps) {
  const copy = useCopy().tableRate;
  const locale = useLocale();
  const defaultCountry = storefrontCountryId(locale, storefrontCurrencyId());

  // Checkout passes the delivery address through slot data; the slot
  // then has no destination form of its own to drift from it.
  const isCheckout = props.data?.checkoutDestination === true;
  const addressCountry = dataString(props.data, "destinationCountry").trim().toUpperCase();
  const checkoutCountry = /^[A-Z]{2}$/.test(addressCountry) ? addressCountry : defaultCountry;
  const checkoutRegion = dataString(props.data, "destinationRegion").trim();

  const [manualCountry, setManualCountry] = useState(defaultCountry);
  const [manualRegion, setManualRegion] = useState("");
  const country = isCheckout ? checkoutCountry : manualCountry;
  const region = isCheckout ? checkoutRegion : manualRegion;

  const [quote, setQuote] = useState<TableRateQuote | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const [hasCart, setHasCart] = useState(false);
  const requestSeq = useRef(0);

  const load = useCallback(async (nextCountry: string, nextRegion: string) => {
    const cart = currentCart();
    if (!cart.cartId || !cart.cartToken) {
      setHasCart(false);
      return;
    }
    setHasCart(true);
    const seq = ++requestSeq.current;
    setBusy(true);
    setError(false);
    try {
      const nextQuote = await fetchRates(cart.cartId, cart.cartToken, nextCountry, nextRegion);
      if (requestSeq.current !== seq) return;
      setQuote(nextQuote);
      const bound = nextQuote.rates.find((rate) => rate.selected);
      if (bound) announceSelectedRate(bound);
      else announceSelectionCleared();
    } catch {
      if (requestSeq.current !== seq) return;
      setError(true);
      announceSelectionCleared();
    } finally {
      if (requestSeq.current === seq) setBusy(false);
    }
  }, []);

  // Destination/cart invalidation: when the checkout address or the
  // cart fingerprint changes, the previously shown selection may no
  // longer apply (or may price differently). Drop it immediately —
  // including the order-summary announcement — then re-load rates for
  // the new destination/cart (debounced while the shopper types).
  const cartKey = JSON.stringify([
    props.data?.cartId ?? null,
    props.data?.cartSubtotalMinor ?? null,
    props.data?.lineQuantities ?? null,
    props.data?.lineVariantIds ?? null,
  ]);
  const syncKey = isCheckout ? `${country}|${region}` : "manual";
  const firstSync = useRef(true);
  useEffect(() => {
    if (firstSync.current) {
      firstSync.current = false;
      void load(country, region);
      return;
    }
    requestSeq.current += 1;
    setQuote(null);
    setError(false);
    announceSelectionCleared();
    const timer = window.setTimeout(() => void load(country, region), 350);
    return () => window.clearTimeout(timer);
    // country/region are captured through syncKey; cartKey covers cart edits.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [syncKey, cartKey, load]);

  // Cart edits elsewhere on the page (quantity steppers) announce via
  // the bag event; re-price the selection against the new cart.
  const destinationRef = useRef({ country, region });
  destinationRef.current = { country, region };
  useEffect(() => {
    const onBagUpdated = () => {
      requestSeq.current += 1;
      setQuote(null);
      announceSelectionCleared();
      void load(destinationRef.current.country, destinationRef.current.region);
    };
    window.addEventListener("siro:bag-updated", onBagUpdated);
    return () => window.removeEventListener("siro:bag-updated", onBagUpdated);
  }, [load]);

  if (!hasCart && quote === null && !error) return null;

  const amountLabel = (rate: TableRateOption): string => {
    if (rate.free || rate.amount_minor <= 0) return copy.free;
    if (!isSupportedCurrency(rate.currency)) return "";
    return formatMinor(rate.amount_minor, rate.currency, locale);
  };

  const editManualDestination = (nextCountry: string, nextRegion: string) => {
    setManualCountry(nextCountry);
    setManualRegion(nextRegion);
    // Rates on screen price the old destination: invalidate the
    // selection until the shopper asks for rates for the new one.
    requestSeq.current += 1;
    setQuote(null);
    setError(false);
    announceSelectionCleared();
  };

  const pick = async (rate: TableRateOption) => {
    const cart = currentCart();
    if (!cart.cartId || !cart.cartToken || busy) return;
    const seq = ++requestSeq.current;
    setBusy(true);
    setError(false);
    try {
      const rates = await selectRate(
        cart.cartId,
        cart.cartToken,
        rate.rate_id,
        country.trim().toUpperCase(),
        region.trim(),
      );
      if (requestSeq.current !== seq) return;
      setQuote((current) =>
        current === null
          ? current
          : {
              ...current,
              rates,
              selection: {
                rate_id: rate.rate_id,
                amount_minor: rate.amount_minor,
                currency: rate.currency,
              },
            },
      );
      // Name the pick (with the amount the backend just recomputed) in
      // the order summary right away, then re-quote so the displayed
      // total includes it before placing the order.
      announceSelectedRate(rates.find((entry) => entry.selected) ?? rate);
      window.dispatchEvent(new Event("siro:checkout-quote-refresh"));
    } catch {
      if (requestSeq.current !== seq) return;
      setError(true);
    } finally {
      if (requestSeq.current === seq) setBusy(false);
    }
  };

  const selectedRate = quote?.rates.find((rate) => rate.selected) ?? null;
  // A stored pick exists but does not apply to this destination/cart:
  // checkout will charge the first (highest-priority) rate instead.
  const fallbackRate =
    quote !== null && quote.selection !== null && selectedRate === null && quote.rates.length > 0
      ? (quote.rates[0] ?? null)
      : null;

  return (
    <section
      aria-label={copy.title}
      aria-busy={busy}
      data-testid="table-rate-shipping"
      style={sectionStyle}
    >
      <h3 style={titleStyle}>{copy.title}</h3>
      {isCheckout ? (
        <p style={noteStyle} data-testid="table-rate-destination">
          {copy.checkoutDestinationNote}{" "}
          <strong>
            {country}
            {region !== "" ? ` · ${region}` : ""}
          </strong>
        </p>
      ) : (
        <>
          <p style={noteStyle}>{copy.destinationNote}</p>
          <form
            style={formStyle}
            onSubmit={(event) => {
              event.preventDefault();
              void load(country.trim().toUpperCase(), region.trim());
            }}
          >
            <label style={fieldStyle}>
              {copy.country}
              <input
                data-testid="table-rate-country"
                style={{ ...inputStyle, width: 72 }}
                maxLength={2}
                value={manualCountry}
                onChange={(event) =>
                  editManualDestination(event.target.value.toUpperCase(), manualRegion)
                }
              />
            </label>
            <label style={{ ...fieldStyle, flex: "1 1 160px" }}>
              {copy.region}
              <input
                data-testid="table-rate-region"
                style={inputStyle}
                value={manualRegion}
                onChange={(event) => editManualDestination(manualCountry, event.target.value)}
              />
            </label>
            <button type="submit" data-testid="table-rate-show" style={buttonStyle} disabled={busy}>
              {copy.showRates}
            </button>
          </form>
        </>
      )}

      {quote !== null ? (
        <p style={mutedStyle}>
          {fill(copy.weightNote, { weight: quote.weight_g, count: quote.item_count })}
        </p>
      ) : null}

      {error ? (
        <p data-testid="table-rate-error" role="alert" style={errorStyle}>
          {copy.error}{" "}
          <button
            type="button"
            data-testid="table-rate-retry"
            style={{ ...buttonStyle, padding: "2px 10px", fontSize: 13 }}
            onClick={() => void load(country.trim().toUpperCase(), region.trim())}
          >
            {copy.retry}
          </button>
        </p>
      ) : null}

      {quote !== null && quote.rates.length === 0 && !error ? (
        <p data-testid="table-rate-empty" style={noteStyle}>
          {copy.noRates}
        </p>
      ) : null}

      {quote !== null && quote.rates.length > 0 ? (
        <ul style={listStyle} role="group" aria-label={copy.chooseRate}>
          {quote.rates.map((rate) => (
            <li key={rate.rate_id}>
              <button
                type="button"
                data-testid={`table-rate-option-${rate.rate_id}`}
                aria-pressed={rate.selected}
                disabled={busy}
                style={rate.selected ? rateActiveStyle : rateStyle}
                onClick={() => void pick(rate)}
              >
                <span>
                  {rate.label}
                  {rate.zone_name !== "" ? <span style={mutedStyle}> · {rate.zone_name}</span> : null}
                </span>
                <span>{amountLabel(rate)}</span>
              </button>
            </li>
          ))}
        </ul>
      ) : null}

      {selectedRate !== null ? (
        <p data-testid="table-rate-selected" style={selectedStyle}>
          {fill(copy.selected, { label: selectedRate.label })} · {amountLabel(selectedRate)}
        </p>
      ) : null}

      {fallbackRate !== null ? (
        <p data-testid="table-rate-fallback" role="status" style={fallbackStyle}>
          {fill(copy.fallbackSelected, { label: fallbackRate.label })} · {amountLabel(fallbackRate)}
        </p>
      ) : null}
    </section>
  );
}
