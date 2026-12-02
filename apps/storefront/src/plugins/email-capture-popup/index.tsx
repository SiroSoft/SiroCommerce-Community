"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { LiveRegion, Modal } from "@/components/ui-primitives";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";

export const EMAIL_CAPTURE_POPUP_ID = "siro/email-capture-popup";
export const EMAIL_CAPTURE_POPUP_SLOT = "footer" as const;

const SHOWN_KEY = "siro-email-capture-popup:shown";
const SUBSCRIBED_KEY = "siro-email-capture-popup:subscribed";
const SESSION_KEY = "siro-session-id";

interface PopupConfig {
  active: boolean;
  delay_ms: number;
  coupon_enabled: boolean;
  coupon_percent: number;
}

function readConfig(value: unknown): PopupConfig | null {
  if (typeof value !== "object" || value === null || Array.isArray(value)) return null;
  const record = value as Record<string, unknown>;
  const data = (typeof record.data === "object" && record.data !== null && !Array.isArray(record.data)
    ? record.data
    : record) as Record<string, unknown>;
  const delay = typeof data.delay_ms === "number" ? data.delay_ms : 8000;
  return {
    active: data.active === true,
    delay_ms: Number.isFinite(delay) && delay >= 0 ? delay : 8000,
    coupon_enabled: data.coupon_enabled === true,
    coupon_percent: typeof data.coupon_percent === "number" ? data.coupon_percent : 10,
  };
}

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): HeadersInit {
  return {
    Accept: "application/json",
    "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
    "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
    "X-Locale": process.env.NEXT_PUBLIC_STOREFRONT_LOCALE ?? "en",
    "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "VND",
  };
}

function sessionId(): string {  try {
    const existing = window.sessionStorage.getItem(SESSION_KEY);
    if (existing) return existing;
    const next = `sess-${Math.random().toString(36).slice(2)}${Date.now().toString(36)}`;
    window.sessionStorage.setItem(SESSION_KEY, next);
    return next;
  } catch {
    return `sess-${Math.random().toString(36).slice(2)}${Date.now().toString(36)}`;
  }
}

function randomKey(prefix: string): string {
  return `${prefix}-${Math.random().toString(36).slice(2)}${Date.now().toString(36)}`;
}

/**
 * Email capture popup (footer slot — renders on every page via the layout).
 *
 * Dialog behaviour (focus trap, ESC + overlay close, body scroll lock,
 * focus return) comes from the shared `Modal` primitive
 * (`@/components/ui-primitives`); form feedback is announced through
 * `LiveRegion`. No modal/focus-trap code lives in this plugin.
 *
 * Behaviour: fetches the public extension config on the client and renders
 * nothing until the trigger fires (time delay, exit-intent, or 50% scroll),
 * at most once per session. The popup never renders server-side and never
 * shifts layout (fixed overlay via a portal), so it does not touch LCP.
 * Subscribing posts the opt-in to core POST /api/consent/marketing first,
 * then to the extension subscribe endpoint; the welcome coupon is issued
 * server-side only when consent is verified.
 */
/**
 * Module-level config cache + show deadline.
 *
 * The footer slot can remount (layout re-render, navigation) while the
 * visitor is still on the page. A per-mount fetch + timer restarts the
 * 8 s delay from scratch on every remount, so the popup may never open in a
 * long session even though the config says it is active. The promise is
 * shared across mounts (never aborted on unmount) and the deadline is fixed
 * the first time the config resolves, so a remount only waits out the
 * remainder of the original delay.
 */
let configPromise: Promise<PopupConfig | null> | null = null;
let popupDeadline: number | null = null;

function loadConfig(): Promise<PopupConfig | null> {
  if (!configPromise) {
    const base = apiBase();
    configPromise =
      base === ""
        ? Promise.resolve(null)
        : fetch(`${base}/api/ext/siro/email-capture-popup/public`, { cache: "no-store", headers: scopeHeaders() })
            .then(async (response) => {
              if (!response.ok) return null;
              const parsed = readConfig(await response.json());
              if (parsed?.active) popupDeadline = Date.now() + parsed.delay_ms;
              return parsed?.active ? parsed : null;
            })
            .catch(() => null);
  }
  return configPromise;
}

/** Test-only reset (same pattern as resetSlotRegistry): drop the cached config. */
export function resetEmailCapturePopupConfig(): void {
  configPromise = null;
  popupDeadline = null;
}

export function EmailCapturePopup() {
  // Localized copy (same pattern as product-qa): the popup used to render
  // hardcoded English on every locale, so a VI/JA/DE/ZH visitor saw an
  // English modal on a translated page.
  const copy = useCopy().emailCapture;
  const [config, setConfig] = useState<PopupConfig | null>(null);
  const [open, setOpen] = useState(false);
  const [email, setEmail] = useState("");
  const [error, setError] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [coupon, setCoupon] = useState<string | null>(null);
  const [done, setDone] = useState(false);
  const openedRef = useRef(false);

  useEffect(() => {
    let cancelled = false;
    try {
      if (window.sessionStorage.getItem(SUBSCRIBED_KEY)) return;
    } catch {
      // Storage unavailable — still show the popup; submission still works.
    }
    void loadConfig().then((parsed) => {
      if (!cancelled && parsed) setConfig(parsed);
    });
    return () => {
      cancelled = true;
    };
  }, []);

  const show = useCallback(() => {
    if (openedRef.current) return;
    openedRef.current = true;
    try {
      if (window.sessionStorage.getItem(SHOWN_KEY)) return;
      window.sessionStorage.setItem(SHOWN_KEY, "1");
    } catch {
      // Ignore storage failures; the popup still shows once per mount.
    }
    setOpen(true);
  }, []);

  useEffect(() => {
    if (config === null) return;
    // A remount waits out only the remainder of the original delay.
    const remaining = popupDeadline === null ? config.delay_ms : Math.max(0, popupDeadline - Date.now());
    const timer = window.setTimeout(show, remaining);
    const onExitIntent = (event: MouseEvent) => {
      if (event.clientY <= 0 && !event.relatedTarget) show();
    };
    const onScroll = () => {
      const total = document.documentElement.scrollHeight - window.innerHeight;
      if (total > 0 && window.scrollY / total >= 0.5) show();
    };
    document.addEventListener("mouseout", onExitIntent);
    window.addEventListener("scroll", onScroll, { passive: true });
    return () => {
      window.clearTimeout(timer);
      document.removeEventListener("mouseout", onExitIntent);
      window.removeEventListener("scroll", onScroll);
    };
  }, [config, show]);

  const close = useCallback(() => {
    setOpen(false);
  }, []);

  async function submit(event: React.FormEvent): Promise<void> {
    event.preventDefault();
    const trimmed = email.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(trimmed)) {
      setError(copy.invalidEmail);
      return;
    }
    setError("");
    setSubmitting(true);
    try {
      const base = apiBase();
      const sid = sessionId();
      const consent = await fetch(`${base}/api/consent/marketing`, {
        method: "POST",
        headers: { ...scopeHeaders(), "Content-Type": "application/json", "X-Session-Id": sid, "Idempotency-Key": randomKey("consent") },
        body: JSON.stringify({ marketing: true, session_id: sid, email: trimmed }),
      });
      if (!consent.ok) throw new Error("consent");
      const response = await fetch(`${base}/api/ext/siro/email-capture-popup/subscribe`, {
        method: "POST",
        headers: { ...scopeHeaders(), "Content-Type": "application/json", "X-Session-Id": sid, "Idempotency-Key": randomKey("popup") },
        body: JSON.stringify({ email: trimmed, source: "popup", session_id: sid }),
      });
      if (!response.ok) throw new Error("subscribe");
      const payload = (await response.json()) as { data?: { coupon_code?: string } };
      const code = typeof payload.data?.coupon_code === "string" && payload.data.coupon_code !== "" ? payload.data.coupon_code : null;
      setCoupon(code);
      setDone(true);
      try {
        window.sessionStorage.setItem(SUBSCRIBED_KEY, "1");
      } catch {
        // Ignore storage failures.
      }
    } catch {
      setError(copy.submitError);
    } finally {
      setSubmitting(false);
    }
  }

  if (config === null) return null;

  return (
    <Modal
      open={open}
      onClose={close}
      title={done ? copy.doneTitle : fill(copy.title, { percent: config.coupon_percent })}
      description={done ? copy.doneDescription : copy.description}
      // Focus the close button on open: focusing the email input makes the
      // global :focus-visible accent outline read as a red error frame on a
      // pristine, untouched field. The input only shows a danger border on a
      // real validation error (aria-invalid below).
      initialFocus="close"
    >
      {done ? (
        <div>
          <LiveRegion
            message={
              coupon
                ? fill(copy.subscribedWithCoupon, { coupon })
                : copy.subscribedNoCoupon
            }
          />
          {coupon ? (
            <p>
              {copy.couponLabel} <strong data-testid="email-capture-popup-coupon">{coupon}</strong>
            </p>
          ) : null}
          <div className="ui-modal-actions">
            <button type="button" className="button secondary-button" onClick={close}>
              {copy.continueShopping}
            </button>
          </div>
        </div>
      ) : (
        <form noValidate onSubmit={(event) => void submit(event)}>
          <label htmlFor="email-capture-popup-email">{copy.emailLabel}</label>
          <input
            id="email-capture-popup-email"
            name="email"
            type="email"
            autoComplete="email"
            required
            aria-invalid={error !== ""}
            value={email}
            onChange={(event) => setEmail(event.target.value)}
            data-testid="email-capture-popup-email"
          />
          <LiveRegion message={error} politeness="assertive" visible />
          <div className="ui-modal-actions">
            <button type="submit" className="button" disabled={submitting}>
              {submitting ? copy.subscribing : copy.claim}
            </button>
          </div>
          <p>{copy.consentNote}</p>
        </form>
      )}
    </Modal>
  );
}
