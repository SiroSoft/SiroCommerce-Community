"use client";

/**
 * Delivery Slots slot (siro/delivery-slots): checkout.
 *
 * Date + window picker backed by the public availability contract.
 * Picking a window holds one seat against the cart (backend atomic
 * capacity claim); the hold converts to a booking on order.placed
 * and the optional fee is charged through the shipping quote. Full /
 * cutoff / blackout windows render disabled with the reason. The
 * store timezone is shown explicitly. Nothing renders until the
 * backend confirms the plugin is enabled with windows. Every label
 * comes from locale copy (no hard-coded strings).
 */

import { useCallback, useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { formatMinor, isSupportedCurrency } from "@/lib/money";
import {
  currentCart,
  fetchAvailability,
  fetchSelection,
  releaseSlot,
  selectSlot,
  type DeliveryAvailability,
  type DeliveryDay,
  type DeliverySelection,
  type DeliverySlotOption,
} from "./api";

export const DELIVERY_SLOTS_ID = "siro/delivery-slots";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const titleStyle: CSSProperties = { fontSize: 16, fontWeight: 700, margin: "0 0 4px" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "0 0 10px" };
const rowStyle: CSSProperties = {
  display: "flex",
  gap: 8,
  flexWrap: "wrap",
  margin: "0 0 10px",
};
const chipStyle: CSSProperties = {
  padding: "6px 12px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#e5e7eb",
  borderRadius: 999,
  fontSize: 14,
  background: "transparent",
  cursor: "pointer",
};
const chipActiveStyle: CSSProperties = {
  ...chipStyle,
  borderColor: "#111827",
  fontWeight: 700,
};
const slotStyle: CSSProperties = {
  display: "flex",
  alignItems: "center",
  gap: 10,
  flexWrap: "wrap",
  padding: "8px 12px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#e5e7eb",
  borderRadius: 10,
  fontSize: 14,
  background: "transparent",
  cursor: "pointer",
  textAlign: "left",
};
const slotActiveStyle: CSSProperties = {
  ...slotStyle,
  borderColor: "#111827",
  fontWeight: 700,
};
const mutedStyle: CSSProperties = { fontSize: 13, color: "#6b7280" };
const errorStyle: CSSProperties = { fontSize: 13, color: "#b91c1c", margin: "6px 0 0" };
const selectedStyle: CSSProperties = { fontSize: 14, fontWeight: 600, margin: "8px 0 0" };

function dateLabel(date: string, locale: string): string {
  const parsed = new Date(`${date}T12:00:00Z`);
  if (Number.isNaN(parsed.getTime())) return date;
  return new Intl.DateTimeFormat(locale, {
    weekday: "short",
    day: "numeric",
    month: "short",
    timeZone: "UTC",
  }).format(parsed);
}

export function DeliverySlotsCheckout(_props: SlotProps) {
  const copy = useCopy().deliverySlots;
  const locale = useLocale();
  const [availability, setAvailability] = useState<DeliveryAvailability | null>(null);
  const [selectedDate, setSelectedDate] = useState("");
  const [selection, setSelection] = useState<DeliverySelection | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const [loadError, setLoadError] = useState(false);
  const [loadAttempt, setLoadAttempt] = useState(0);

  useEffect(() => {
    let cancelled = false;
    fetchAvailability()
      .then(async (result) => {
        if (cancelled) return;
        setLoadError(false);
        setAvailability(result);
        const firstWithSlots = result.days.find((day) => day.slots.length > 0);
        if (firstWithSlots) setSelectedDate(firstWithSlots.date);
        const cart = currentCart();
        if (result.enabled && cart.cartId && cart.cartToken) {
          const existing = await fetchSelection(cart.cartId, cart.cartToken).catch(
            () => null,
          );
          if (!cancelled && existing) {
            setSelection(existing);
            setSelectedDate(existing.slot_date);
          }
        }
      })
      .catch(() => {
        // A failed availability read must not silently hide a required
        // picker: the shopper would place the order and only then be
        // rejected. Show the error with a retry instead.
        if (!cancelled) setLoadError(true);
      });
    return () => {
      cancelled = true;
    };
  }, [loadAttempt]);

  const refreshAvailability = useCallback(async () => {
    const refreshed = await fetchAvailability().catch(() => null);
    if (refreshed) setAvailability(refreshed);
  }, []);

  if (loadError) {
    return (
      <section aria-label={copy.title} data-testid="delivery-slots-checkout" style={sectionStyle}>
        <h3 style={titleStyle}>{copy.title}</h3>
        <p data-testid="delivery-slots-load-error" role="alert" style={errorStyle}>
          {copy.error}{" "}
          <button
            type="button"
            data-testid="delivery-slots-retry"
            style={{ ...chipStyle, padding: "2px 10px", fontSize: 13 }}
            onClick={() => setLoadAttempt((value) => value + 1)}
          >
            {copy.retry}
          </button>
        </p>
      </section>
    );
  }
  if (availability === null || !availability.enabled) return null;
  const daysWithSlots = availability.days.filter((day) => day.slots.length > 0);
  if (daysWithSlots.length === 0) {
    return (
      <section aria-label={copy.title} data-testid="delivery-slots-checkout" style={sectionStyle}>
        <h3 style={titleStyle}>{copy.title}</h3>
        <p data-testid="delivery-slots-empty" style={noteStyle}>{copy.noSlots}</p>
      </section>
    );
  }

  const day: DeliveryDay | undefined =
    daysWithSlots.find((entry) => entry.date === selectedDate) ?? daysWithSlots[0];
  if (!day) return null;

  const reasonLabel = (slot: DeliverySlotOption): string => {
    if (slot.unavailable_reason === "full") return copy.full;
    if (slot.unavailable_reason === "cutoff") return copy.cutoff;
    if (slot.unavailable_reason === "blackout") return copy.blackout;
    return "";
  };

  const feeLabel = (slot: DeliverySlotOption): string => {
    if (slot.fee_minor <= 0) return copy.free;
    if (!isSupportedCurrency(slot.currency)) return "";
    return fill(copy.fee, {
      amount: formatMinor(slot.fee_minor, slot.currency, locale),
    });
  };

  const pick = async (slot: DeliverySlotOption) => {
    const cart = currentCart();
    if (!cart.cartId || !cart.cartToken || busy) return;
    setBusy(true);
    setError(false);
    try {
      const held = await selectSlot(cart.cartId, cart.cartToken, day.date, slot.window_id);
      setSelection(held);
      // The slot fee rides the shipping quote: tell the purchase flow
      // to re-quote so the displayed total includes it before placing,
      // and refresh remaining counts (our own hold consumed a seat).
      window.dispatchEvent(new Event("siro:checkout-quote-refresh"));
      await refreshAvailability();
    } catch {
      setError(true);
      await refreshAvailability();
    } finally {
      setBusy(false);
    }
  };

  const release = async () => {
    const cart = currentCart();
    if (!cart.cartId || !cart.cartToken || busy) return;
    setBusy(true);
    try {
      await releaseSlot(cart.cartId, cart.cartToken);
      setSelection(null);
      window.dispatchEvent(new Event("siro:checkout-quote-refresh"));
      await refreshAvailability();
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section
      aria-label={copy.title}
      data-testid="delivery-slots-checkout"
      style={sectionStyle}
    >
      <h3 style={titleStyle}>{copy.title}</h3>
      <p style={noteStyle}>
        {fill(copy.timezoneNote, { timezone: availability.timezone })}
        {" · "}
        {availability.require_slot ? copy.required : copy.optional}
      </p>
      <div role="group" aria-label={copy.chooseDate} style={rowStyle}>
        {daysWithSlots.map((entry) => (
          <button
            key={entry.date}
            type="button"
            data-testid={`delivery-slots-date-${entry.date}`}
            aria-pressed={entry.date === day.date}
            style={entry.date === day.date ? chipActiveStyle : chipStyle}
            onClick={() => setSelectedDate(entry.date)}
          >
            {dateLabel(entry.date, locale)}
          </button>
        ))}
      </div>
      <div role="group" aria-label={copy.chooseSlot} style={rowStyle}>
        {day.slots.map((slot) => {
          const isSelected =
            selection !== null &&
            selection.slot_date === day.date &&
            selection.window_id === slot.window_id;
          return (
            <button
              key={slot.window_id}
              type="button"
              data-testid={`delivery-slots-slot-${slot.window_id}`}
              aria-pressed={isSelected}
              disabled={!slot.available || busy}
              style={isSelected ? slotActiveStyle : slotStyle}
              onClick={() => void pick(slot)}
            >
              <span>
                {slot.label !== "" ? `${slot.label} · ` : ""}
                {slot.start_time}–{slot.end_time}
              </span>
              <span style={mutedStyle}>{feeLabel(slot)}</span>
              {slot.available ? (
                <span style={mutedStyle}>
                  {fill(copy.remaining, { count: slot.remaining })}
                </span>
              ) : (
                <span style={mutedStyle}>{reasonLabel(slot)}</span>
              )}
            </button>
          );
        })}
      </div>
      {selection !== null ? (
        <>
          <p data-testid="delivery-slots-selected" style={selectedStyle}>
            {fill(copy.selected, {
              date: dateLabel(selection.slot_date, locale),
              start: selection.start_time,
              end: selection.end_time,
            })}
          </p>
          <p style={noteStyle}>
            {fill(copy.heldNote, { minutes: availability.hold_minutes })}{" "}
            <button
              type="button"
              data-testid="delivery-slots-release"
              disabled={busy}
              style={{ ...chipStyle, padding: "2px 10px", fontSize: 13 }}
              onClick={() => void release()}
            >
              {copy.release}
            </button>
          </p>
        </>
      ) : null}
      {error ? (
        <p data-testid="delivery-slots-error" role="alert" style={errorStyle}>
          {copy.error}
        </p>
      ) : null}
    </section>
  );
}
