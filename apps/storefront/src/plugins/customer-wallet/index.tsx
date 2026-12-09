"use client";

/**
 * Customer Wallet slots (siro/customer-wallet): my-account + checkout.
 *
 * My-account shows the live balance(s) and ledger history. Checkout
 * lets the signed-in shopper select a wallet amount against their
 * cart (full or partial); nothing is debited until the order is
 * placed, when the backend debits inside the order transaction and
 * the remainder is paid with the chosen payment method. Nothing
 * renders while the backend reports the wallet disabled. Every label
 * comes from locale copy (no hard-coded strings).
 */

import { useCallback, useEffect, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { formatMinor, isSupportedCurrency, minorUnit } from "@/lib/money";
import { storefrontCurrencyId } from "@/lib/scope-env";
import { getCustomerAccessToken } from "@/services/customer";
import {
  currentCart,
  fetchMyWallet,
  fetchPublicSettings,
  fetchSelection,
  isSignedIn,
  releaseWalletAmount,
  selectWalletAmount,
  type MyWallet,
  type WalletSelection,
  type WalletSettings,
} from "./api";

export const CUSTOMER_WALLET_ID = "siro/customer-wallet";

const sectionStyle: CSSProperties = { margin: "16px 0" };
const titleStyle: CSSProperties = { fontSize: 16, fontWeight: 700, margin: "0 0 4px" };
const noteStyle: CSSProperties = { fontSize: 13, color: "#4b5563", margin: "0 0 10px" };
const balanceStyle: CSSProperties = { fontSize: 20, fontWeight: 700, margin: "4px 0" };
const rowStyle: CSSProperties = {
  display: "flex",
  gap: 8,
  flexWrap: "wrap",
  alignItems: "center",
  margin: "0 0 10px",
};
const inputStyle: CSSProperties = {
  padding: "8px 10px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#d1d5db",
  borderRadius: 8,
  fontSize: 14,
  minWidth: 0,
  flex: "1 1 140px",
};
const buttonStyle: CSSProperties = {
  padding: "8px 14px",
  borderWidth: 1,
  borderStyle: "solid",
  borderColor: "#111827",
  borderRadius: 8,
  fontSize: 14,
  fontWeight: 600,
  background: "#111827",
  color: "#ffffff",
  cursor: "pointer",
};
const ghostButtonStyle: CSSProperties = {
  ...buttonStyle,
  background: "transparent",
  color: "#111827",
};
const mutedStyle: CSSProperties = { fontSize: 13, color: "#6b7280" };
const errorStyle: CSSProperties = { fontSize: 13, color: "#b91c1c", margin: "6px 0 0" };
const entryStyle: CSSProperties = {
  display: "flex",
  justifyContent: "space-between",
  gap: 12,
  padding: "6px 0",
  borderBottomWidth: 1,
  borderBottomStyle: "solid",
  borderBottomColor: "#f3f4f6",
  fontSize: 14,
};

function money(minor: number, currency: string, locale: string): string {
  const code = isSupportedCurrency(currency) ? currency : "VND";
  return formatMinor(Math.max(0, minor), code, locale);
}

function signedMoney(deltaMinor: number, currency: string, locale: string): string {
  const sign = deltaMinor < 0 ? "−" : "+";
  return `${sign}${money(Math.abs(deltaMinor), currency, locale)}`;
}

type Copy = ReturnType<typeof useCopy>["customerWallet"];

/** Parse a typed major amount: accepts 500000, 500.000, 500,000, 12.50. */
function parseAmount(raw: string): number {
  const cleaned = raw.trim().replace(/\s/g, "");
  if (!/^\d+(?:[.,]\d+)?$/.test(cleaned)) return Number.NaN;
  const lastSep = Math.max(cleaned.lastIndexOf("."), cleaned.lastIndexOf(","));
  if (lastSep === -1) return Number(cleaned);
  const fraction = cleaned.slice(lastSep + 1);
  if (fraction.length === 3 && !cleaned.startsWith("0")) {
    return Number(cleaned.replace(/[.,]/g, ""));
  }
  return Number(cleaned.slice(0, lastSep).replace(/[.,]/g, "") + "." + fraction);
}

function kindLabel(copy: Copy, kind: string): string {
  switch (kind) {
    case "topup_admin":
      return copy.kindTopupAdmin;
    case "adjustment":
      return copy.kindAdjustment;
    case "order_payment":
      return copy.kindOrderPayment;
    case "refund_return":
      return copy.kindRefundReturn;
    case "cancel_return":
      return copy.kindCancelReturn;
    case "tender_rollback":
      return copy.kindTenderRollback;
    default:
      return kind;
  }
}


/**
 * The customer token lives in memory and changes without a remount
 * when the shopper signs in on the same page (account/checkout), so
 * the slots subscribe to the session event instead of reading the
 * token once per render.
 */
function useSignedIn(): boolean {
  const [signedIn, setSignedIn] = useState(() => isSignedIn());
  useEffect(() => {
    const refresh = () => setSignedIn(getCustomerAccessToken() !== "");
    refresh();
    window.addEventListener("siro:customer-session", refresh);
    return () => window.removeEventListener("siro:customer-session", refresh);
  }, []);
  return signedIn;
}

export function CustomerWalletAccount(_props: SlotProps) {
  const copy = useCopy().customerWallet;
  const locale = useLocale();
  const [wallet, setWallet] = useState<MyWallet | null>(null);
  const [guestEnabled, setGuestEnabled] = useState<boolean | null>(null);
  const [loadError, setLoadError] = useState(false);
  const [attempt, setAttempt] = useState(0);
  const signedIn = useSignedIn();

  useEffect(() => {
    if (!signedIn) return;
    let cancelled = false;
    fetchMyWallet()
      .then((result) => {
        if (!cancelled) {
          setWallet(result);
          setLoadError(false);
        }
      })
      .catch(() => {
        if (!cancelled) setLoadError(true);
      });
    return () => {
      cancelled = true;
    };
  }, [signedIn, attempt]);

  useEffect(() => {
    if (signedIn) return;
    let cancelled = false;
    fetchPublicSettings()
      .then((settings) => {
        if (!cancelled) setGuestEnabled(settings.enabled);
      })
      .catch(() => {
        if (!cancelled) setGuestEnabled(false);
      });
    return () => {
      cancelled = true;
    };
  }, [signedIn]);

  if (!signedIn) {
    if (guestEnabled !== true) return null;
    return (
      <section style={sectionStyle} aria-label={copy.title}>
        <h2 style={titleStyle}>{copy.title}</h2>
        <p style={noteStyle}>{copy.signInRequired}</p>
      </section>
    );
  }
  // Disabled by the merchant: balance/history stay visible (the
  // money is the customer's), with an honest note; only spending stops.
  if (loadError) {
    return (
      <section style={sectionStyle} aria-label={copy.title}>
        <h2 style={titleStyle}>{copy.title}</h2>
        <p style={errorStyle}>{copy.loadError}</p>
        <button type="button" style={ghostButtonStyle} onClick={() => setAttempt((value) => value + 1)}>
          {copy.retry}
        </button>
      </section>
    );
  }
  if (wallet === null) return null;

  return (
    <section style={sectionStyle} aria-label={copy.title}>
      <h2 style={titleStyle}>{copy.title}</h2>
      {wallet.wallets.length > 0 ? (
        wallet.wallets.map((balance) => (
          <div key={balance.id}>
            <p style={mutedStyle}>{copy.balance}</p>
            <p style={balanceStyle}>{money(balance.balance_minor, balance.currency, locale)}</p>
          </div>
        ))
      ) : (
        <p style={noteStyle}>{copy.noBalance}</p>
      )}
      <p style={noteStyle}>{wallet.settings.enabled ? copy.topupNote : copy.disabledNote}</p>
      <h3 style={{ fontSize: 14, fontWeight: 700, margin: "12px 0 4px" }}>{copy.history}</h3>
      {wallet.entries.length > 0 ? (
        <div>
          {wallet.entries.map((entry) => (
            <div key={entry.id} style={entryStyle}>
              <span>
                {kindLabel(copy, entry.kind)}
                {entry.created_at ? <span style={mutedStyle}> · {entry.created_at.slice(0, 10)}</span> : null}
              </span>
              <span>
                {signedMoney(entry.delta_minor, entry.currency, locale)}
                <span style={mutedStyle}> · {money(entry.balance_after_minor, entry.currency, locale)}</span>
              </span>
            </div>
          ))}
        </div>
      ) : (
        <p style={noteStyle}>{copy.noHistory}</p>
      )}
    </section>
  );
}

export function CustomerWalletCheckout(_props: SlotProps) {
  const copy = useCopy().customerWallet;
  const locale = useLocale();
  const currency = storefrontCurrencyId();
  const [settings, setSettings] = useState<WalletSettings | null>(null);
  const [balanceMinor, setBalanceMinor] = useState<number | null>(null);
  const [selection, setSelection] = useState<WalletSelection | null>(null);
  const [expiredSelection, setExpiredSelection] = useState(false);
  const [amount, setAmount] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(false);
  const signedIn = useSignedIn();

  const load = useCallback(async () => {
    const nextSettings = await fetchPublicSettings();
    setSettings(nextSettings);
    if (!nextSettings.enabled || !signedIn) return;
    const mine = await fetchMyWallet(1, 0);
    const balance = mine.wallets.find((wallet) => wallet.currency === currency);
    setBalanceMinor(balance ? balance.balance_minor : 0);
    const cart = currentCart();
    if (cart.cartId) {
      const existing = await fetchSelection(cart.cartId, cart.cartToken).catch(() => null);
      if (existing && existing.state === "selected") {
        setSelection(existing);
        setBalanceMinor(existing.balance_minor);
      } else if (existing && existing.state === "expired") {
        setExpiredSelection(true);
      }
    }
  }, [currency, signedIn]);

  useEffect(() => {
    let cancelled = false;
    load().catch(() => {
      if (!cancelled) setSettings(null);
    });
    return () => {
      cancelled = true;
    };
  }, [load]);

  if (settings === null || !settings.enabled) return null;

  if (!signedIn) {
    return (
      <section style={sectionStyle} aria-label={copy.checkoutTitle}>
        <h2 style={titleStyle}>{copy.checkoutTitle}</h2>
        <p style={noteStyle}>{copy.signInRequired}</p>
      </section>
    );
  }
  if (balanceMinor === null || balanceMinor <= 0) return null;

  const units = isSupportedCurrency(currency) ? minorUnit(currency) : 0;
  const toMinorAmount = (major: number) => Math.round(major * 10 ** units);
  const selectedMinor = selection?.selected_minor ?? 0;

  const apply = async (amountMinor: number) => {
    const cart = currentCart();
    if (!cart.cartId || amountMinor <= 0) {
      setError(true);
      return;
    }
    setBusy(true);
    setError(false);
    try {
      const next = await selectWalletAmount(cart.cartId, amountMinor, cart.cartToken);
      setSelection(next);
      setExpiredSelection(false);
      setBalanceMinor(next.balance_minor);
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    const cart = currentCart();
    if (!cart.cartId) return;
    setBusy(true);
    setError(false);
    try {
      await releaseWalletAmount(cart.cartId, cart.cartToken);
      setSelection(null);
      setAmount("");
    } catch {
      setError(true);
    } finally {
      setBusy(false);
    }
  };

  return (
    <section style={sectionStyle} aria-label={copy.checkoutTitle}>
      <h2 style={titleStyle}>{copy.checkoutTitle}</h2>
      <p style={noteStyle}>
        {fill(copy.available, { amount: money(balanceMinor, currency, locale) })}
        {" · "}
        {settings.allow_partial ? copy.partialNote : copy.fullOnlyNote}
      </p>
      {settings.allow_partial ? (
        <div style={rowStyle}>
          <input
            style={inputStyle}
            inputMode="decimal"
            aria-label={copy.amountLabel}
            placeholder={copy.amountLabel}
            value={amount}
            onChange={(event) => setAmount(event.target.value)}
          />
          <button
            type="button"
            style={ghostButtonStyle}
            disabled={busy}
            onClick={() => setAmount(String(balanceMinor / 10 ** units))}
          >
            {copy.useMax}
          </button>
          <button
            type="button"
            style={buttonStyle}
            disabled={busy}
            onClick={() => apply(toMinorAmount(parseAmount(amount)))}
          >
            {copy.apply}
          </button>
        </div>
      ) : (
        <div style={rowStyle}>
          <button type="button" style={buttonStyle} disabled={busy} onClick={() => apply(balanceMinor)}>
            {copy.apply}
          </button>
        </div>
      )}
      {selection ? (
        <div>
          <p style={{ fontSize: 14, fontWeight: 600, margin: "8px 0 0" }}>
            {fill(copy.selected, { amount: money(selectedMinor, currency, locale) })}
          </p>
          <p style={mutedStyle}>
            {fill(copy.remainingBalance, {
              amount: money(Math.max(0, balanceMinor - selectedMinor), currency, locale),
            })}
          </p>
          <button type="button" style={ghostButtonStyle} disabled={busy} onClick={remove}>
            {copy.remove}
          </button>
        </div>
      ) : null}
      {expiredSelection && !selection ? <p style={errorStyle}>{copy.expiredNote}</p> : null}
      {error ? <p style={errorStyle}>{copy.error}</p> : null}
    </section>
  );
}
