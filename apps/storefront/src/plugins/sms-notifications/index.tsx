"use client";

/**
 * SMS Notifications slots (siro/sms-notifications): checkout + my-account.
 *
 * Checkout: phone + explicit consent checkbox; the consent is linked
 * to the current cart (guest) or account (member) by the backend, so
 * order-event SMS resolve the right phone. My-account: current
 * consent status, opt-in form and opt-out. Nothing renders until the
 * backend confirms the plugin is enabled for the scope. Every label
 * comes from locale copy (no hard-coded strings).
 */

import { useCallback, useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import {
  fetchMyConsent,
  fetchSmsConfig,
  optInSms,
  optOutSms,
  type SmsConsent,
} from "./api";

export const SMS_NOTIFICATIONS_ID = "siro/sms-notifications";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const titleStyle: CSSProperties = { fontSize: 16, fontWeight: 700, margin: "0 0 4px" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "0 0 10px" };
const rowStyle: CSSProperties = {
  display: "flex",
  gap: 8,
  flexWrap: "wrap",
  alignItems: "center",
  margin: "0 0 10px",
};
const inputStyle: CSSProperties = {
  flex: "1 1 200px",
  minWidth: 0,
  padding: "9px 12px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#d1d5db",
  borderRadius: 10,
  fontSize: 14,
  background: "transparent",
};
const buttonStyle: CSSProperties = {
  padding: "9px 16px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#111827",
  borderRadius: 999,
  fontSize: 14,
  fontWeight: 600,
  background: "#111827",
  color: "#ffffff",
  cursor: "pointer",
};
const buttonDisabledStyle: CSSProperties = {
  ...buttonStyle,
  opacity: 0.5,
  cursor: "not-allowed",
};
const ghostButtonStyle: CSSProperties = {
  ...buttonStyle,
  background: "transparent",
  color: "inherit",
  borderColor: "#d1d5db",
};
const consentStyle: CSSProperties = {
  display: "flex",
  gap: 8,
  alignItems: "flex-start",
  fontSize: 13,
  margin: "0 0 10px",
};
const errorStyle: CSSProperties = { fontSize: 13, color: "#b91c1c", margin: "6px 0 0" };
const savedStyle: CSSProperties = { fontSize: 14, fontWeight: 600, margin: "8px 0 0" };

function useSmsEnabled(): boolean | null {
  const [enabled, setEnabled] = useState<boolean | null>(null);
  useEffect(() => {
    let cancelled = false;
    fetchSmsConfig()
      .then((config) => {
        if (!cancelled) setEnabled(config.enabled);
      })
      .catch(() => {
        if (!cancelled) setEnabled(false);
      });
    return () => {
      cancelled = true;
    };
  }, []);
  return enabled;
}

function OptInForm({ source }: { source: "checkout" | "account" }) {
  const copy = useCopy().smsNotifications;
  const locale = useLocale();
  const [phone, setPhone] = useState("");
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState<SmsConsent | null>(null);
  const [error, setError] = useState(false);

  const canSave = phone.trim() !== "" && consent && !busy;

  async function save() {
    if (!canSave) return;
    setBusy(true);
    setError(false);
    try {
      const result = await optInSms(phone.trim(), locale, source);
      setSaved(result);
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  }

  if (saved !== null) {
    return (
      <p style={savedStyle} role="status">
        {fill(copy.saved, { phone: saved.phone })}
      </p>
    );
  }

  return (
    <div>
      <div style={rowStyle}>
        <label htmlFor={`sms-phone-${source}`} style={{ fontSize: 14, fontWeight: 600 }}>
          {copy.phoneLabel}
        </label>
        <input
          id={`sms-phone-${source}`}
          style={inputStyle}
          type="tel"
          autoComplete="tel"
          placeholder={copy.phonePlaceholder}
          value={phone}
          onChange={(event) => setPhone(event.target.value)}
        />
      </div>
      <p style={noteStyle}>{copy.phoneHelp}</p>
      <label style={consentStyle}>
        <input
          type="checkbox"
          checked={consent}
          onChange={(event) => setConsent(event.target.checked)}
        />
        <span>{copy.consentLabel}</span>
      </label>
      <button
        type="button"
        style={canSave ? buttonStyle : buttonDisabledStyle}
        disabled={!canSave}
        onClick={() => void save()}
      >
        {busy ? copy.saving : copy.save}
      </button>
      {error ? (
        <p style={errorStyle} role="alert">
          {copy.error}
        </p>
      ) : null}
    </div>
  );
}

export function SmsNotificationsCheckout(_props: SlotProps) {
  const copy = useCopy().smsNotifications;
  const enabled = useSmsEnabled();
  if (enabled !== true) return null;
  return (
    <section style={sectionStyle} aria-label={copy.title}>
      <h3 style={titleStyle}>{copy.title}</h3>
      <p style={noteStyle}>{copy.description}</p>
      <OptInForm source="checkout" />
    </section>
  );
}

export function SmsNotificationsAccount(_props: SlotProps) {
  const copy = useCopy().smsNotifications;
  const [consent, setConsent] = useState<SmsConsent | null>(null);
  const [enabled, setEnabled] = useState<boolean | null>(null);
  const [phone, setPhone] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const [optedOut, setOptedOut] = useState(false);

  const load = useCallback(async () => {
    try {
      const result = await fetchMyConsent();
      setConsent(result.consent);
      setEnabled(result.config.enabled);
    } catch {
      setEnabled(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  if (enabled !== true) return null;

  const optedIn = consent !== null && consent.status === "opted_in" && !optedOut;

  async function turnOff() {
    if (phone.trim() === "" || busy) return;
    setBusy(true);
    setError(false);
    try {
      await optOutSms(phone.trim());
      setOptedOut(true);
      setConsent(null);
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  }

  return (
    <section style={sectionStyle} aria-label={copy.accountTitle}>
      <h3 style={titleStyle}>{copy.accountTitle}</h3>
      <p style={noteStyle}>{copy.accountDescription}</p>
      <p style={savedStyle} role="status">
        {optedOut
          ? copy.optOutDone
          : optedIn && consent !== null
            ? fill(copy.statusOptedIn, { phone: consent.phone })
            : consent !== null
              ? copy.statusOptedOut
              : copy.statusNone}
      </p>
      <OptInForm source="account" />
      <div style={{ ...rowStyle, marginTop: 12 }}>
        <label htmlFor="sms-optout-phone" style={{ fontSize: 14, fontWeight: 600 }}>
          {copy.phoneLabel}
        </label>
        <input
          id="sms-optout-phone"
          style={inputStyle}
          type="tel"
          autoComplete="tel"
          placeholder={copy.phonePlaceholder}
          value={phone}
          onChange={(event) => setPhone(event.target.value)}
        />
        <button
          type="button"
          style={ghostButtonStyle}
          disabled={busy || phone.trim() === ""}
          onClick={() => void turnOff()}
        >
          {copy.optOut}
        </button>
      </div>
      {error ? (
        <p style={errorStyle} role="alert">
          {copy.error}
        </p>
      ) : null}
    </section>
  );
}
