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

function stateLabel(state: string): string {
  switch (state) {
    case "received":
      return "Received";
    case "identity_pending":
      return "Awaiting verification";
    case "under_review":
      return "Under review";
    case "approved":
      return "Approved";
    case "fulfilling":
      return "Fulfilling";
    case "fulfilled":
      return "Fulfilled";
    case "closed":
      return "Closed";
    case "rejected":
      return "Rejected";
    case "cancelled":
      return "Cancelled";
    case "blocked":
      return "Blocked";
    case "expired":
      return "Expired";
    default:
      return state === "" ? "—" : state;
  }
}

function typeLabel(type: string): string {
  switch (type) {
    case "export":
      return "Download my data";
    case "erasure":
      return "Delete my account";
    case "rectification":
      return "Correct my data";
    default:
      return type === "" ? "—" : type;
  }
}

const RECTIFICATION_FIELDS = [
  { value: "name", label: "Name" },
  { value: "email", label: "Email" },
  { value: "phone", label: "Phone" },
  { value: "address.label", label: "Address label" },
  { value: "address.line1", label: "Address line 1" },
  { value: "address.city", label: "Address city" },
  { value: "address.phone", label: "Address phone" },
] as const;

// ------------------------------------------------------------ my-account

export function GdprRequestsAccount({ locale = "en" }: SlotProps) {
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
        type === "erasure"
          ? "Erasure request submitted. Our team reviews it before anything is deleted — you can track it below."
          : "Request submitted. You can track it below.",
      );
    } catch {
      setSubmitError("Could not submit the request. Please try again.");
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
      setSubmitError("Could not cancel the request. Please try again.");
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
      setSubmitError("Could not confirm the request. Please try again.");
    } finally {
      setBusyId(null);
    }
  };

  const handleDownload = async (id: string) => {
    setBusyId(id);
    try {
      await downloadMyExport(id);
    } catch {
      setSubmitError("Could not download the export. Please try again.");
    } finally {
      setBusyId(null);
    }
  };

  return (
    <section aria-label="Your data" data-testid="gdpr-requests-account" className="sf-gdpr-account">
      <h2>Your data</h2>
      <p>
        Download a copy of your personal data, correct something wrong, or ask us to delete your
        account. We respond within 30 days.
      </p>
      <form onSubmit={handleSubmit} data-testid="gdpr-request-form" className="sf-gdpr-form">
        <label>
          Request type
          <select
            value={type}
            onChange={(event) => setType(event.target.value as GdprRequestType)}
            data-testid="gdpr-request-type"
          >
            <option value="export">Download my data</option>
            <option value="erasure">Delete my account</option>
            <option value="rectification">Correct my data</option>
          </select>
        </label>
        {type === "erasure" ? (
          <p data-testid="gdpr-erasure-summary">
            Deleting your account anonymises your personal data. Orders, invoices and payment
            records are kept as financial evidence, and reviews stay visible without your name.
            Gift credit with a remaining balance and legal holds block deletion until they are
            resolved. An admin reviews every deletion before it runs.
          </p>
        ) : null}
        {type === "rectification" ? (
          <>
            <label>
              Field to correct
              <select value={field} onChange={(event) => setField(event.target.value)} data-testid="gdpr-rectification-field">
                {RECTIFICATION_FIELDS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
            </label>
            <label>
              Correct value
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
            Note (optional)
            <input
              type="text"
              value={note}
              onChange={(event) => setNote(event.target.value)}
              data-testid="gdpr-request-note"
            />
          </label>
        )}
        <button type="submit" disabled={submitting} data-testid="gdpr-request-submit" className="button">
          {submitting ? "Submitting…" : "Submit request"}
        </button>
      </form>
      {submitError !== "" ? <p role="alert">{submitError}</p> : null}
      {submitMessage !== "" ? <p data-testid="gdpr-request-message">{submitMessage}</p> : null}
      <h3>My requests</h3>
      {loadError ? <p role="alert">Could not load your requests. Please refresh the page.</p> : null}
      {requests === null && !loadError ? <p>Loading…</p> : null}
      {requests !== null && requests.length === 0 ? <p>No data requests yet.</p> : null}
      {requests !== null && requests.length > 0 ? (
        <ul data-testid="gdpr-request-list">
          {requests.map((request) => (
            <li key={request.id} data-testid={`gdpr-request-${request.id}`}>
              <strong>{typeLabel(request.type)}</strong> — {stateLabel(request.state)}
              <span> · Due {formatDate(request.sla_due_at, locale)}</span>
              {request.blocked_reason ? <span> · Blocked: {request.blocked_reason}</span> : null}
              {request.rejection_reason ? <span> · {request.rejection_reason}</span> : null}
              {request.download_available ? (
                <button
                  type="button"
                  className="sf-gdpr-row-button"
                  disabled={busyId === request.id}
                  onClick={() => void handleDownload(request.id)}
                  data-testid={`gdpr-download-${request.id}`}
                >
                  Download export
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
                  Confirm receipt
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
                  Cancel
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
      setError("No order matches that number and email. Please check both and try again.");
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
      setResentMessage("Verification email resent. Please check your inbox.");
    } catch {
      setResentMessage("Could not resend yet — please wait a minute and try again.");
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
        Your data
      </button>
      {open ? (
        <div className="sf-gdpr-overlay" role="presentation">
          <div role="dialog" aria-label="Your data" data-testid="gdpr-guest-modal" className="sf-gdpr-modal">
          <h2>Your data</h2>
          {submitted === null ? (
            <form onSubmit={handleSubmit} data-testid="gdpr-guest-form" className="sf-gdpr-form">
              <p>
                Bought as a guest? Enter your order number and the email on that order to request
                a copy of your data or its deletion. We will email you a verification link first.
              </p>
              <label>
                Order number
                <input
                  type="text"
                  value={orderNumber}
                  onChange={(event) => setOrderNumber(event.target.value)}
                  required
                  data-testid="gdpr-guest-order-number"
                />
              </label>
              <label>
                Email on the order
                <input
                  type="email"
                  value={email}
                  onChange={(event) => setEmail(event.target.value)}
                  required
                  data-testid="gdpr-guest-email"
                />
              </label>
              <label>
                Request type
                <select
                  value={type}
                  onChange={(event) => setType(event.target.value as "export" | "erasure")}
                  data-testid="gdpr-guest-type"
                >
                  <option value="export">Download my data</option>
                  <option value="erasure">Delete my data</option>
                </select>
              </label>
              {error !== "" ? <p role="alert">{error}</p> : null}
              <div className="sf-gdpr-actions">
                <button type="submit" disabled={submitting} data-testid="gdpr-guest-submit" className="button">
                  {submitting ? "Submitting…" : "Submit request"}
                </button>
                <button type="button" onClick={close} className="sf-gdpr-close">
                  Close
                </button>
              </div>
            </form>
          ) : (
            <div data-testid="gdpr-guest-submitted">
              <p>
                Request submitted. We emailed a verification link to {email} — click it within 7
                days to confirm your request.
              </p>
              <div className="sf-gdpr-actions">
                <button type="button" disabled={resending} onClick={() => void handleResend()} data-testid="gdpr-guest-resend" className="button">
                  {resending ? "Resending…" : "Resend verification email"}
                </button>
                <button type="button" onClick={close} className="sf-gdpr-close">
                  Close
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
