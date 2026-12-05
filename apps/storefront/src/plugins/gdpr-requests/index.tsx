"use client";

/**
 * GDPR Data Requests slot components (siro/gdpr-requests).
 *
 * Two slots, one module (loyalty-points precedent — see register.ts):
 *   - my-account → GdprRequestsAccount (signed-in only: request form +
 *     "My requests" status list with SLA due dates and download links)
 *   - footer     → GdprFooterLink      ("Your data" link opening the guest
 *     modal; the modal fetches nothing on open — only submit / resend)
 *
 * Every row comes from a live backend response (see api.ts). Signed-out
 * shoppers see nothing on my-account (the account page itself requires
 * sign-in); guests use the footer modal with an order number + email.
 */

import { useEffect, useState, type FormEvent } from "react";
import type { SlotProps } from "@/slots";
import { hasStoredSession } from "@/lib/session-hint";
import { fill, type StorefrontCopy } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { getCustomerAccessToken } from "@/services/customer";
import {
  cancelRequest,
  confirmRequest,
  downloadMyExport,
  fetchMyRequests,
  resendGuestVerify,
  submitGuestRequest,
  submitRequest,
  type GdprRequest,
  type GdprRequestType,
} from "./api";

/** Bumps whenever the customer session changes (sign-in / sign-out). */
function useSessionVersion(): number {
  const [version, setVersion] = useState(0);
  useEffect(() => {
    const bump = () => setVersion((value) => value + 1);
    const fallback = hasStoredSession() ? window.setTimeout(bump, 2500) : undefined;
    window.addEventListener("siro:session-updated", bump);
    return () => {
      if (fallback !== undefined) window.clearTimeout(fallback);
      window.removeEventListener("siro:session-updated", bump);
    };
  }, []);
  return version;
}

function formatDate(value: string | null | undefined, locale = "en"): string {
  if (!value) return "—";
  const date = new Date(value.replace(" ", "T"));
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString(locale, { year: "numeric", month: "short", day: "numeric" });
}

type GdprCopy = StorefrontCopy["gdpr"];

function stateLabel(state: string, copy: GdprCopy): string {
  switch (state) {
    case "received":
      return copy.states.received;
    case "identity_pending":
      return copy.states.identityPending;
    case "under_review":
      return copy.states.underReview;
    case "approved":
      return copy.states.approved;
    case "fulfilling":
      return copy.states.fulfilling;
    case "fulfilled":
      return copy.states.fulfilled;
    case "closed":
      return copy.states.closed;
    case "rejected":
      return copy.states.rejected;
    case "cancelled":
      return copy.states.cancelled;
    case "blocked":
      return copy.states.blocked;
    case "expired":
      return copy.states.expired;
    default:
      return state === "" ? "—" : state;
  }
}

function typeLabel(type: string, copy: GdprCopy): string {
  switch (type) {
    case "export":
      return copy.typeExport;
    case "erasure":
      return copy.typeErasureAccount;
    case "rectification":
      return copy.typeRectification;
    default:
      return type === "" ? "—" : type;
  }
}

const RECTIFICATION_FIELDS = [
  { value: "name", labelKey: "name" },
  { value: "email", labelKey: "email" },
  { value: "phone", labelKey: "phone" },
  { value: "address.label", labelKey: "addressLabel" },
  { value: "address.line1", labelKey: "addressLine1" },
  { value: "address.city", labelKey: "addressCity" },
  { value: "address.phone", labelKey: "addressPhone" },
] as const;

// ------------------------------------------------------------ my-account

export function GdprRequestsAccount({ locale = "en" }: SlotProps) {
  const copy = useCopy().gdpr;
  const sessionVersion = useSessionVersion();
  const [signedIn, setSignedIn] = useState(false);
  const [requests, setRequests] = useState<GdprRequest[] | null>(null);
  const [loadError, setLoadError] = useState(false);
  const [type, setType] = useState<GdprRequestType>("export");
  const [field, setField] = useState<string>("name");
  const [value, setValue] = useState("");
  const [note, setNote] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState("");
  const [submitMessage, setSubmitMessage] = useState("");
  const [busyId, setBusyId] = useState<string | null>(null);

  useEffect(() => {
    if (getCustomerAccessToken() === "") {
      setSignedIn(false);
      setRequests(null);
      return;
    }
    setSignedIn(true);
    const controller = new AbortController();
    void (async () => {
      try {
        const rows = await fetchMyRequests();
        if (controller.signal.aborted) return;
        setRequests(rows);
      } catch {
        if (!controller.signal.aborted) setLoadError(true);
      }
    })();
    return () => controller.abort();
    // Re-check after sign-in/out without a reload.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [sessionVersion]);

  if (!signedIn) return null;

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    setSubmitError("");
    setSubmitMessage("");
    try {
      const details: Record<string, string> =
        type === "rectification" ? { field, value } : note.trim() !== "" ? { note: note.trim() } : {};
      const created = await submitRequest(type, details);
      setRequests((current) => [created, ...(current ?? [])]);
      setValue("");
      setNote("");
      setSubmitMessage(
        type === "erasure" ? copy.submittedErasure : copy.submitted,
      );
    } catch {
      setSubmitError(copy.submitFailed);
    } finally {
      setSubmitting(false);
    }
  };

  const handleCancel = async (id: string) => {
    setBusyId(id);
    try {
      const updated = await cancelRequest(id);
      setRequests((current) => (current ?? []).map((row) => (row.id === id ? updated : row)));
    } catch {
      setSubmitError(copy.cancelFailed);
    } finally {
      setBusyId(null);
    }
  };

  const handleConfirm = async (id: string) => {
    setBusyId(id);
    try {
      const updated = await confirmRequest(id);
      setRequests((current) => (current ?? []).map((row) => (row.id === id ? updated : row)));
    } catch {
      setSubmitError(copy.confirmFailed);
    } finally {
      setBusyId(null);
    }
  };

  const handleDownload = async (id: string) => {
    setBusyId(id);
    try {
      await downloadMyExport(id);
    } catch {
      setSubmitError(copy.downloadFailed);
    } finally {
      setBusyId(null);
    }
  };

  return (
    <section aria-label={copy.title} data-testid="gdpr-requests-account" className="sf-gdpr-account">
      <h2>{copy.title}</h2>
      <p>{copy.accountIntro}</p>
      <form onSubmit={handleSubmit} data-testid="gdpr-request-form" className="sf-gdpr-form">
        <label>
          {copy.requestType}
          <select
            value={type}
            onChange={(event) => setType(event.target.value as GdprRequestType)}
            data-testid="gdpr-request-type"
          >
            <option value="export">{copy.typeExport}</option>
            <option value="erasure">{copy.typeErasureAccount}</option>
            <option value="rectification">{copy.typeRectification}</option>
          </select>
        </label>
        {type === "erasure" ? (
          <p data-testid="gdpr-erasure-summary">{copy.erasureSummary}</p>
        ) : null}
        {type === "rectification" ? (
          <>
            <label>
              {copy.fieldToCorrect}
              <select value={field} onChange={(event) => setField(event.target.value)} data-testid="gdpr-rectification-field">
                {RECTIFICATION_FIELDS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {copy.fields[option.labelKey]}
                  </option>
                ))}
              </select>
            </label>
            <label>
              {copy.correctValue}
              <input
                type="text"
                value={value}
                onChange={(event) => setValue(event.target.value)}
                required
                data-testid="gdpr-rectification-value"
              />
            </label>
          </>
        ) : (
          <label>
            {copy.noteOptional}
            <input
              type="text"
              value={note}
              onChange={(event) => setNote(event.target.value)}
              data-testid="gdpr-request-note"
            />
          </label>
        )}
        <button type="submit" disabled={submitting} data-testid="gdpr-request-submit" className="button">
          {submitting ? copy.submitting : copy.submitRequest}
        </button>
      </form>
      {submitError !== "" ? <p role="alert">{submitError}</p> : null}
      {submitMessage !== "" ? <p data-testid="gdpr-request-message">{submitMessage}</p> : null}
      <h3>{copy.myRequests}</h3>
      {loadError ? <p role="alert">{copy.loadFailed}</p> : null}
      {requests === null && !loadError ? <p>{copy.loading}</p> : null}
      {requests !== null && requests.length === 0 ? <p>{copy.noRequests}</p> : null}
      {requests !== null && requests.length > 0 ? (
        <ul data-testid="gdpr-request-list">
          {requests.map((request) => (
            <li key={request.id} data-testid={`gdpr-request-${request.id}`}>
              <strong>{typeLabel(request.type, copy)}</strong> — {stateLabel(request.state, copy)}
              <span> · {fill(copy.due, { date: formatDate(request.sla_due_at, locale) })}</span>
              {request.blocked_reason ? <span> · {fill(copy.blocked, { reason: request.blocked_reason })}</span> : null}
              {request.rejection_reason ? <span> · {request.rejection_reason}</span> : null}
              {request.download_available ? (
                <button
                  type="button"
                  className="sf-gdpr-row-button"
                  disabled={busyId === request.id}
                  onClick={() => void handleDownload(request.id)}
                  data-testid={`gdpr-download-${request.id}`}
                >
                  {copy.downloadExport}
                </button>
              ) : null}
              {request.state === "fulfilled" ? (
                <button
                  type="button"
                  className="sf-gdpr-row-button"
                  disabled={busyId === request.id}
                  onClick={() => void handleConfirm(request.id)}
                  data-testid={`gdpr-confirm-${request.id}`}
                >
                  {copy.confirmReceipt}
                </button>
              ) : null}
              {["received", "identity_pending", "under_review", "approved"].includes(request.state) ? (
                <button
                  type="button"
                  className="sf-gdpr-row-button"
                  disabled={busyId === request.id}
                  onClick={() => void handleCancel(request.id)}
                  data-testid={`gdpr-cancel-${request.id}`}
                >
                  {copy.cancel}
                </button>
              ) : null}
            </li>
          ))}
        </ul>
      ) : null}
    </section>
  );
}

// ----------------------------------------------------------------- footer

export function GdprFooterLink() {
  const copy = useCopy().gdpr;
  const [open, setOpen] = useState(false);
  const [orderNumber, setOrderNumber] = useState("");
  const [email, setEmail] = useState("");
  const [type, setType] = useState<"export" | "erasure">("export");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [submitted, setSubmitted] = useState<GdprRequest | null>(null);
  const [resending, setResending] = useState(false);
  const [resentMessage, setResentMessage] = useState("");

  const handleSubmit = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    setError("");
    setResentMessage("");
    try {
      const created = await submitGuestRequest(orderNumber.trim(), email.trim(), type);
      setSubmitted(created);
    } catch {
      setError(copy.guestNoMatch);
    } finally {
      setSubmitting(false);
    }
  };

  const handleResend = async () => {
    if (submitted === null) return;
    setResending(true);
    setResentMessage("");
    try {
      await resendGuestVerify(submitted.id, email.trim());
      setResentMessage(copy.resent);
    } catch {
      setResentMessage(copy.resendFailed);
    } finally {
      setResending(false);
    }
  };

  const close = () => {
    setOpen(false);
    setSubmitted(null);
    setError("");
    setResentMessage("");
  };

  return (
    <div data-testid="gdpr-footer-link">
      <button type="button" onClick={() => setOpen(true)} data-testid="gdpr-footer-open" className="sf-gdpr-footer-link">
        {copy.title}
      </button>
      {open ? (
        <div className="sf-gdpr-overlay" role="presentation">
          <div role="dialog" aria-label={copy.title} data-testid="gdpr-guest-modal" className="sf-gdpr-modal">
          <h2>{copy.title}</h2>
          {submitted === null ? (
            <form onSubmit={handleSubmit} data-testid="gdpr-guest-form" className="sf-gdpr-form">
              <p>{copy.guestIntro}</p>
              <label>
                {copy.orderNumber}
                <input
                  type="text"
                  value={orderNumber}
                  onChange={(event) => setOrderNumber(event.target.value)}
                  required
                  data-testid="gdpr-guest-order-number"
                />
              </label>
              <label>
                {copy.orderEmail}
                <input
                  type="email"
                  value={email}
                  onChange={(event) => setEmail(event.target.value)}
                  required
                  data-testid="gdpr-guest-email"
                />
              </label>
              <label>
                {copy.requestType}
                <select
                  value={type}
                  onChange={(event) => setType(event.target.value as "export" | "erasure")}
                  data-testid="gdpr-guest-type"
                >
                  <option value="export">{copy.typeExport}</option>
                  <option value="erasure">{copy.typeErasureGuest}</option>
                </select>
              </label>
              {error !== "" ? <p role="alert">{error}</p> : null}
              <div className="sf-gdpr-actions">
                <button type="submit" disabled={submitting} data-testid="gdpr-guest-submit" className="button">
                  {submitting ? copy.submitting : copy.submitRequest}
                </button>
                <button type="button" onClick={close} className="sf-gdpr-close">
                  {copy.close}
                </button>
              </div>
            </form>
          ) : (
            <div data-testid="gdpr-guest-submitted">
              <p>{fill(copy.guestSubmitted, { email })}</p>
              <div className="sf-gdpr-actions">
                <button type="button" disabled={resending} onClick={() => void handleResend()} data-testid="gdpr-guest-resend" className="button">
                  {resending ? copy.resending : copy.resendEmail}
                </button>
                <button type="button" onClick={close} className="sf-gdpr-close">
                  {copy.close}
                </button>
              </div>
              {resentMessage !== "" ? <p>{resentMessage}</p> : null}
            </div>
          )}
          </div>
        </div>
      ) : null}
    </div>
  );
}
