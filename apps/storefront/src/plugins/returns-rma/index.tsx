"use client";

/**
 * Returns & RMA slot components (siro/returns-rma).
 *
 * Two slots, one module (gdpr-requests precedent — see register.ts):
 *   - my-account → ReturnsRmaAccount  (create form + status lookup)
 *   - footer     → ReturnsRmaFooterLink ("Returns & exchanges" link
 *     opening the same panel in a modal for guests; the panel fetches
 *     nothing until the modal opens)
 *
 * Guest-safe: no sign-in is required in either slot — identity is the
 * order number + email pair, verified by the backend. The panel hides
 * itself when the plugin is disabled for the scope or its public
 * endpoint is unavailable. Every string comes from the `returnsRma`
 * locale block (5 locales); merchant instructions from settings are
 * shown as-is when set, otherwise the localised default is used.
 */

import { useEffect, useState, type FormEvent } from "react";
import type { SlotProps } from "@/slots";
import { fill, type StorefrontCopy } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import {
  createReturnRequest,
  fetchReturnsSettings,
  fetchReturnStatus,
  RETURN_REASONS,
  type ReturnReason,
  type ReturnRequest,
  type ReturnsSettings,
} from "./api";

type ReturnsCopy = StorefrontCopy["returnsRma"];

function formatDate(value: string | null | undefined, locale = "en"): string {
  if (!value) return "—";
  const date = new Date(value.replace(" ", "T"));
  return Number.isNaN(date.getTime())
    ? value
    : date.toLocaleDateString(locale, { year: "numeric", month: "short", day: "numeric" });
}

function stateLabel(state: string, copy: ReturnsCopy): string {
  switch (state) {
    case "requested":
      return copy.states.requested;
    case "approved":
      return copy.states.approved;
    case "rejected":
      return copy.states.rejected;
    case "received":
      return copy.states.received;
    case "refunded":
      return copy.states.refunded;
    case "closed":
      return copy.states.closed;
    default:
      return state === "" ? "—" : state;
  }
}

function reasonLabel(reason: string, copy: ReturnsCopy): string {
  switch (reason) {
    case "damaged":
      return copy.reasons.damaged;
    case "wrong-item":
      return copy.reasons.wrongItem;
    case "size":
      return copy.reasons.size;
    case "change-of-mind":
      return copy.reasons.changeOfMind;
    case "other":
      return copy.reasons.other;
    default:
      return reason === "" ? "—" : reason;
  }
}

/** Create form + status lookup, shared by both slots. Renders nothing
 * until settings load, and nothing at all when disabled/unavailable —
 * so the my-account section (heading included) disappears cleanly. */
export function ReturnsRmaPanel({
  locale = "en",
  heading = false,
}: SlotProps & { heading?: boolean }) {
  const copy = useCopy().returnsRma;
  const [settings, setSettings] = useState<ReturnsSettings | null>(null);
  const [unavailable, setUnavailable] = useState(false);
  const [orderNumber, setOrderNumber] = useState("");
  const [email, setEmail] = useState("");
  const [reason, setReason] = useState<ReturnReason>("damaged");
  const [items, setItems] = useState("");
  const [note, setNote] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState("");
  const [created, setCreated] = useState<ReturnRequest | null>(null);
  const [lookupCode, setLookupCode] = useState("");
  const [lookupEmail, setLookupEmail] = useState("");
  const [lookingUp, setLookingUp] = useState(false);
  const [lookupError, setLookupError] = useState("");
  const [status, setStatus] = useState<ReturnRequest | null>(null);

  useEffect(() => {
    let active = true;
    void (async () => {
      try {
        const loaded = await fetchReturnsSettings();
        if (!active) return;
        if (!loaded.enabled) {
          setUnavailable(true);
          return;
        }
        setSettings(loaded);
      } catch {
        if (active) setUnavailable(true);
      }
    })();
    return () => {
      active = false;
    };
  }, []);

  if (unavailable) return null;
  if (settings === null) return null;

  const instructions =
    settings.instructions.trim() !== "" ? settings.instructions : copy.instructionsDefault;

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    setSubmitError("");
    try {
      const result = await createReturnRequest({
        orderNumber: orderNumber.trim(),
        email: email.trim(),
        reason,
        items: items.trim(),
        note: note.trim() === "" ? undefined : note.trim(),
      });
      setCreated(result);
      setLookupCode(result.rma_code);
      setLookupEmail(email.trim());
    } catch {
      setSubmitError(copy.submitFailed);
    } finally {
      setSubmitting(false);
    }
  };

  const handleLookup = async (event: FormEvent) => {
    event.preventDefault();
    setLookingUp(true);
    setLookupError("");
    setStatus(null);
    try {
      setStatus(await fetchReturnStatus(lookupCode.trim(), lookupEmail.trim()));
    } catch {
      setLookupError(copy.statusNotFound);
    } finally {
      setLookingUp(false);
    }
  };

  return (
    <section
      aria-label={copy.title}
      data-testid="returns-rma-panel"
      className="sf-returns-rma"
    >
      {heading ? <h2>{copy.title}</h2> : null}
      <p>{copy.intro}</p>
      <p>{fill(copy.windowInfo, { days: settings.return_window_days })}</p>
      {created === null ? (
        <form onSubmit={handleSubmit} data-testid="returns-rma-form" className="sf-returns-rma-form">
          <label>
            {copy.orderNumber}
            <input
              type="text"
              value={orderNumber}
              onChange={(event) => setOrderNumber(event.target.value)}
              required
              data-testid="returns-rma-order-number"
            />
          </label>
          <label>
            {copy.orderEmail}
            <input
              type="email"
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              required
              data-testid="returns-rma-email"
            />
          </label>
          <label>
            {copy.reason}
            <select
              value={reason}
              onChange={(event) => setReason(event.target.value as ReturnReason)}
              data-testid="returns-rma-reason"
            >
              {RETURN_REASONS.map((value) => (
                <option key={value} value={value}>
                  {reasonLabel(value, copy)}
                </option>
              ))}
            </select>
          </label>
          <label>
            {copy.items}
            <textarea
              value={items}
              onChange={(event) => setItems(event.target.value)}
              required
              rows={3}
              placeholder={copy.itemsHint}
              data-testid="returns-rma-items"
            />
          </label>
          <label>
            {copy.noteOptional}
            <input
              type="text"
              value={note}
              onChange={(event) => setNote(event.target.value)}
              data-testid="returns-rma-note"
            />
          </label>
          {submitError !== "" ? <p role="alert">{submitError}</p> : null}
          <button
            type="submit"
            disabled={submitting}
            data-testid="returns-rma-submit"
            className="button"
          >
            {submitting ? copy.submitting : copy.submit}
          </button>
        </form>
      ) : (
        <div data-testid="returns-rma-created">
          <p>{fill(copy.submitted, { code: created.rma_code })}</p>
          <p>
            {created.instructions.trim() !== "" ? created.instructions : instructions}
          </p>
        </div>
      )}
      <h3>{copy.statusTitle}</h3>
      <form onSubmit={handleLookup} data-testid="returns-rma-lookup-form" className="sf-returns-rma-form">
        <label>
          {copy.rmaCode}
          <input
            type="text"
            value={lookupCode}
            onChange={(event) => setLookupCode(event.target.value)}
            required
            data-testid="returns-rma-lookup-code"
          />
        </label>
        <label>
          {copy.orderEmail}
          <input
            type="email"
            value={lookupEmail}
            onChange={(event) => setLookupEmail(event.target.value)}
            required
            data-testid="returns-rma-lookup-email"
          />
        </label>
        {lookupError !== "" ? <p role="alert">{lookupError}</p> : null}
        <button
          type="submit"
          disabled={lookingUp}
          data-testid="returns-rma-lookup-submit"
          className="button"
        >
          {lookingUp ? copy.lookingUp : copy.lookup}
        </button>
      </form>
      {status !== null ? (
        <div data-testid="returns-rma-status">
          <p>
            <strong>{status.rma_code}</strong> — {stateLabel(status.state, copy)}
            <span> · {reasonLabel(status.reason, copy)}</span>
            <span> · {fill(copy.submittedOn, { date: formatDate(status.created_at, locale) })}</span>
          </p>
          {status.items.length > 0 ? (
            <ul data-testid="returns-rma-status-items">
              {status.items.map((item, index) => (
                <li key={`${item.name}-${index}`}>
                  {item.name}
                  {item.qty > 1 ? ` × ${item.qty}` : ""}
                </li>
              ))}
            </ul>
          ) : null}
          {status.rejection_reason ? (
            <p>{fill(copy.rejectionReason, { reason: status.rejection_reason })}</p>
          ) : null}
          {status.admin_note ? <p>{fill(copy.adminNote, { note: status.admin_note })}</p> : null}
          <p>{status.instructions.trim() !== "" ? status.instructions : instructions}</p>
        </div>
      ) : null}
    </section>
  );
}

// ------------------------------------------------------------ my-account

export function ReturnsRmaAccount(props: SlotProps) {
  return <ReturnsRmaPanel {...props} heading />;
}

// ----------------------------------------------------------------- footer

export function ReturnsRmaFooterLink() {
  const copy = useCopy().returnsRma;
  const [open, setOpen] = useState(false);

  return (
    <div data-testid="returns-rma-footer-link">
      <button
        type="button"
        onClick={() => setOpen(true)}
        data-testid="returns-rma-footer-open"
        className="sf-returns-rma-footer-link"
      >
        {copy.title}
      </button>
      {open ? (
        <div className="sf-returns-rma-overlay" role="presentation">
          <div
            role="dialog"
            aria-label={copy.title}
            data-testid="returns-rma-modal"
            className="sf-returns-rma-modal"
          >
            <h2>{copy.title}</h2>
            <ReturnsRmaPanel />
            <button
              type="button"
              onClick={() => setOpen(false)}
              data-testid="returns-rma-close"
              className="sf-returns-rma-close"
            >
              {copy.close}
            </button>
          </div>
        </div>
      ) : null}
    </div>
  );
}
