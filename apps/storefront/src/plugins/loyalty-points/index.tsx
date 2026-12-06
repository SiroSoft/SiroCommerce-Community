"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Loyalty Points slot components (siro/loyalty-points).
 *
 * Five slots, one module (Product Labels precedent — see register.ts):
 *   - my-account    → LoyaltyAccount       (live balance + history)
 *   - pdp.below-atc → LoyaltyEarnLine      (display-only earn line)
 *   - cart          → LoyaltyCartBurn      (burn picker + issue)
 *   - checkout      → LoyaltyCheckoutBurn  (burn picker + re-issue check)
 *   - order-status  → LoyaltyOrderStatus   (consume fallback + earned note)
 *
 * The balance always comes from the LIVE core endpoint via
 * `customer().getLoyalty()` — never from the `fixtureLoyalty` branch. The
 * plugin's own endpoints are called directly (see api.ts). No component
 * renders a hardcoded point number: every number comes from a backend
 * response. Signed-out shoppers see a sign-in prompt, never a number.
 *
 * "Apply to this order" is a one-tap COPY of the issued code plus guidance:
 * PurchaseFlow's coupon field is internal React state with no external
 * setter, URL param or event bridge, and this lane must not edit core
 * components — so the code cannot be auto-filled (see REPORT.md).
 */

import { useEffect, useState } from "react";
import type { SlotProps } from "@/slots";
import { readCartCookies } from "@/lib/cart-session";
import { formatMinor } from "@/lib/money";
import { fill, type StorefrontCopy } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { readScopeCookie } from "@/lib/scope-cookie";
import { hasStoredSession } from "@/lib/session-hint";
import { catalog } from "@/services/catalog";
import { customer, getCustomerAccessToken } from "@/services/customer";
import {
  burnPoints,
  clearBurnRecord,
  consumePoints,
  fetchCartSubtotal,
  fetchLatestOrderList,
  fetchLoyaltyHistory,
  fetchPublicSettings,
  readBurnRecord,
  saveBurnRecord,
  voidBurn,
  type BurnRecord,
  type LoyaltyHistoryRow,
  type LoyaltyPublicSettings,
} from "./api";

type BalanceState =
  | { status: "signed-out" }
  | { status: "loading" }
  | { status: "ready"; balance: number; state: string }
  | { status: "error" };

function useLoyaltyBalance(): BalanceState {
  const [balance, setBalance] = useState<BalanceState>({ status: "loading" });
  // The token lives in module memory and changes on sign-in/out without a
  // reload; the purchase flow dispatches `siro:session-updated` (see
  // BuyerEngagement / WishlistProvider). Without this subscription the
  // account section keeps showing "Sign in to see your loyalty points"
  // after a successful in-page sign-in.
  const sessionVersion = useSessionVersion();

  useEffect(() => {
    if (getCustomerAccessToken() === "") {
      setBalance({ status: "signed-out" });
      return;
    }
    const controller = new AbortController();
    void (async () => {
      try {
        const loyalty = await customer().getLoyalty();
        if (controller.signal.aborted) return;
        setBalance({
          status: "ready",
          balance: typeof loyalty.balance_points === "number" ? loyalty.balance_points : 0,
          state: loyalty.state ?? "active",
        });
      } catch {
        if (!controller.signal.aborted) setBalance({ status: "error" });
      }
    })();
    return () => controller.abort();
  }, [sessionVersion]);

  return balance;
}

/** Bumps whenever the customer session changes (sign-in / sign-out). */
function useSessionVersion(): number {
  const [version, setVersion] = useState(0);
  useEffect(() => {
    const bump = () => setVersion((value) => value + 1);
    // A reload restores the session asynchronously WITHOUT dispatching the
    // event (usePurchaseFlow's mount restore calls loadSession directly),
    // so a stored session gets a fallback re-check after the restore
    // window — the BuyerEngagement / MessageHistory pattern.
    const fallback = hasStoredSession() ? window.setTimeout(bump, 2500) : undefined;
    window.addEventListener("siro:session-updated", bump);
    return () => {
      if (fallback !== undefined) window.clearTimeout(fallback);
      window.removeEventListener("siro:session-updated", bump);
    };
  }, []);
  return version;
}

function SignInPrompt() {
  const copy = useCopy().loyaltyPoints;
  return (
    <p data-testid="loyalty-sign-in-prompt">
      <a className="text-link" href="/account">
        {copy.signIn}
      </a>{" "}
      {copy.signInPrompt}
    </p>
  );
}

type LoyaltyCopy = StorefrontCopy["loyaltyPoints"];

function operationLabel(operation: string, copy: LoyaltyCopy): string {
  switch (operation) {
    case "earn":
      return copy.opEarn;
    case "redeem":
      return copy.opRedeem;
    case "refund":
      return copy.opRefund;
    case "expire":
      return copy.opExpire;
    default:
      return operation === "" ? "—" : operation;
  }
}

function formatDate(value: string | null | undefined, locale = "en"): string {
  if (!value) return "—";
  const date = new Date(value.replace(" ", "T"));
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString(locale, { year: "numeric", month: "short", day: "numeric" });
}

// ------------------------------------------------------------ my-account

export function LoyaltyAccount({ locale = "en" }: SlotProps) {
  const copy = useCopy().loyaltyPoints;
  const balance = useLoyaltyBalance();
  const [history, setHistory] = useState<LoyaltyHistoryRow[] | null>(null);
  const [settings, setSettings] = useState<LoyaltyPublicSettings | null>(null);
  const [historyError, setHistoryError] = useState(false);

  useEffect(() => {
    if (balance.status !== "ready") return;
    const controller = new AbortController();
    void (async () => {
      try {
        const [rows, publicSettings] = await Promise.all([
          fetchLoyaltyHistory(),
          fetchPublicSettings(),
        ]);
        if (controller.signal.aborted) return;
        setHistory(rows);
        setSettings(publicSettings);
      } catch {
        if (!controller.signal.aborted) setHistoryError(true);
      }
    })();
    return () => controller.abort();
  }, [balance.status]);

  if (balance.status === "signed-out") {
    return (
      <section aria-label={copy.title} data-testid="loyalty-account">
        <h2>{copy.title}</h2>
        <SignInPrompt />
      </section>
    );
  }

  if (balance.status === "loading") {
    return (
      <section aria-label={copy.title} data-testid="loyalty-account">
        <h2>{copy.title}</h2>
        <p>{copy.loadingPoints}</p>
      </section>
    );
  }

  if (balance.status === "error") {
    return (
      <section aria-label={copy.title} data-testid="loyalty-account">
        <h2>{copy.title}</h2>
        <p role="status">{copy.loadError}</p>
      </section>
    );
  }

  const moneyValue =
    settings !== null ? balance.balance * settings.points_value_minor : null;

  return (
    <section aria-label={copy.title} data-testid="loyalty-account">
      <h2>{copy.title}</h2>
      <p data-testid="loyalty-balance">
        {copy.youHave} <strong>{fill(copy.pointsCount, { points: balance.balance })}</strong>
        {moneyValue !== null && moneyValue > 0
          ? fill(copy.worthAbout, { amount: formatMinor(moneyValue, "VND", locale) })
          : ""}
        {balance.state !== "active" ? fill(copy.accountState, { state: balance.state }) : ""}
      </p>
      <p className="muted">
        {copy.earnRule}
      </p>
      {historyError ? (
        <p role="status">{copy.historyError}</p>
      ) : history === null ? (
        <p>{copy.loadingHistory}</p>
      ) : history.length === 0 ? (
        <p>{copy.noActivity}</p>
      ) : (
        <table data-testid="loyalty-history">
          <thead>
            <tr>
              <th scope="col">{copy.colDate}</th>
              <th scope="col">{copy.colActivity}</th>
              <th scope="col">{copy.colPoints}</th>
              <th scope="col">{copy.colOrder}</th>
              <th scope="col">{copy.colExpires}</th>
            </tr>
          </thead>
          <tbody>
            {history.map((row, index) => (
              <tr key={String(row.id ?? `${row.operation}-${index}`)}>
                <td>{formatDate(row.created_at, locale)}</td>
                <td>{operationLabel(row.operation, copy)}</td>
                <td>{row.points > 0 ? `+${row.points}` : String(row.points)}</td>
                <td>{row.order_id ?? "—"}</td>
                <td>
                  {row.operation === "earn" && row.expires_at
                    ? fill(copy.expiresOn, { date: formatDate(row.expires_at, locale) })
                    : row.expired_at
                      ? fill(copy.expiredOn, { date: formatDate(row.expired_at, locale) })
                      : "—"}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  );
}

// ------------------------------------------------------------ pdp.below-atc

export function LoyaltyEarnLine({ locale = "en", data }: SlotProps) {
  const copy = useCopy().loyaltyPoints;
  const [points, setPoints] = useState<number | null>(null);
  const [currency, setCurrency] = useState<string | null>(null);
  const [settings, setSettings] = useState<LoyaltyPublicSettings | null>(null);
  // Re-render on sign-in/out so the copy flips between the guest and the
  // signed-in variant without a reload (same session event as the balance).
  useSessionVersion();

  useEffect(() => {
    const slug =
      typeof data?.productSlug === "string" && data.productSlug !== ""
        ? data.productSlug
        : typeof data?.productId === "string"
          ? data.productId
          : "";
    if (slug === "") return;
    const controller = new AbortController();
    void (async () => {
      try {
        // The PDP server passes requestScope() to catalog(), but a client
        // component gets no scope by default: apiScope() returns undefined
        // without store/channel env vars, so the API falls back to its
        // unscoped defaults and the product 404s. Pass the same scope the
        // server resolves (cookie currency/locale, env store/channel).
        const cookieScope = readScopeCookie();
        const product = await catalog({
          store_id: storefrontStoreId(),
          channel_id: storefrontChannelId(),
          locale: cookieScope.locale ?? storefrontLocaleId(),
          currency: cookieScope.currency ?? storefrontCurrencyId(),
        }).getProduct(slug, controller.signal);
        if (controller.signal.aborted || !product) return;
        const earned = Math.floor((product.price ?? 0) / 100);
        if (earned < 1) return;
        setPoints(earned);
        setCurrency(typeof product.currency === "string" && product.currency !== "" ? product.currency : "USD");
        try {
          setSettings(await fetchPublicSettings());
        } catch {
          // A slow or failed settings fetch degrades to "Earn N points"
          // with no money value — never a blocked hero or a layout shift.
          setSettings(null);
        }
      } catch {
        // No product price, no earn line.
      }
    })();
    return () => controller.abort();
  }, [data?.productId, data?.productSlug]);

  if (points === null) return null;

  const moneyValue = settings !== null ? points * settings.points_value_minor : null;
  const signedIn = getCustomerAccessToken() !== "";

  return (
    <p data-testid="loyalty-earn-line">
      {signedIn
        ? fill(copy.earnLine, {
            points,
            worth:
              moneyValue !== null && moneyValue > 0
                ? fill(copy.earnWorth, { amount: formatMinor(moneyValue, currency ?? "USD", locale) })
                : "",
          })
        : fill(copy.earnLineGuest, { points })}
    </p>
  );
}

// ------------------------------------------------------------ cart / checkout burn

function LoyaltyBurnForm({ locale = "en", variant }: SlotProps & { variant: "cart" | "checkout" }) {
  const copy = useCopy().loyaltyPoints;
  const balance = useLoyaltyBalance();
  const [settings, setSettings] = useState<LoyaltyPublicSettings | null>(null);
  const [cartId, setCartId] = useState<string | null>(null);
  const [pointsInput, setPointsInput] = useState("");
  const [issued, setIssued] = useState<BurnRecord | null>(null);
  const [stale, setStale] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [copied, setCopied] = useState(false);

  useEffect(() => {
    const { cartId: id } = readCartCookies();
    setCartId(id ?? null);
    const record = readBurnRecord();
    if (record !== null) setIssued(record);
    void (async () => {
      try {
        setSettings(await fetchPublicSettings());
      } catch {
        setSettings(null);
      }
    })();
  }, []);

  // Checkout re-validation (§3.2): if the cart shrank below the issued
  // coupon value, place would throw — offer a re-issue at the correct value.
  useEffect(() => {
    if (variant !== "checkout" || issued === null || cartId === null) return;
    const { cartToken } = readCartCookies();
    void (async () => {
      try {
        const subtotal = await fetchCartSubtotal(cartId, cartToken);
        if (subtotal !== null && issued.value_minor > subtotal) setStale(true);
      } catch {
        // Unknown cart state: never flag stale on a failed read.
      }
    })();
  }, [variant, issued, cartId]);

  if (balance.status === "signed-out") {
    return (
      <section aria-label={copy.burnAria} data-testid="loyalty-burn">
        <h2>{copy.useYourPoints}</h2>
        <SignInPrompt />
      </section>
    );
  }

  if (balance.status === "loading" || balance.status === "error") {
    return (
      <section aria-label={copy.burnAria} data-testid="loyalty-burn">
        <h2>{copy.useYourPoints}</h2>
        {balance.status === "loading" ? (
          <p>{copy.loadingPoints}</p>
        ) : (
          <p role="status">{copy.loadError}</p>
        )}
      </section>
    );
  }

  if (cartId === null) return null;

  const burnEnabled = settings === null ? true : settings.burn_enabled;
  const minBurn = settings?.min_burn_points ?? 100;
  const maxBurn =
    settings !== null && settings.max_burn_points_per_order > 0
      ? Math.min(balance.balance, settings.max_burn_points_per_order)
      : balance.balance;

  async function issueBurn(points: number): Promise<void> {
    setBusy(true);
    setError("");
    try {
      // The cart token proves the shopper holds this cart: platform carts
      // carry no customer_id until place time, so the token is the
      // ownership proof for a guest (unclaimed) cart.
      const { cartToken } = readCartCookies();
      const redemption = await burnPoints(cartId as string, points, cartToken);
      const record: BurnRecord = {
        coupon_code: redemption.coupon_code,
        cart_id: cartId as string,
        points: redemption.points,
        value_minor: redemption.value_minor,
        currency: redemption.currency,
        expires_at: redemption.expires_at ?? null,
      };
      saveBurnRecord(record);
      setIssued(record);
      setStale(false);
    } catch {
      setError(copy.errIssue);
    } finally {
      setBusy(false);
    }
  }

  async function voidIssued(): Promise<void> {
    if (issued === null) return;
    setBusy(true);
    setError("");
    try {
      await voidBurn(issued.coupon_code);
    } catch {
      // Best effort: the server may already have voided it on disable.
    } finally {
      clearBurnRecord();
      setIssued(null);
      setStale(false);
      setBusy(false);
    }
  }

  async function copyCode(): Promise<void> {
    if (issued === null) return;
    try {
      await navigator.clipboard.writeText(issued.coupon_code);
      setCopied(true);
    } catch {
      setCopied(false);
      setError(copy.errCopy);
    }
  }

  const moneyValue =
    settings !== null ? balance.balance * settings.points_value_minor : null;

  return (
    <section aria-label={copy.burnAria} data-testid="loyalty-burn">
      <h2>{copy.useYourPoints}</h2>
      <p data-testid="loyalty-burn-balance">
        {copy.youHave} <strong>{fill(copy.pointsCount, { points: balance.balance })}</strong>
        {moneyValue !== null && moneyValue > 0
          ? fill(copy.burnWorth, { amount: formatMinor(moneyValue, "VND", locale) })
          : ""}
      </p>

      {issued !== null ? (
        <div role="status" data-testid="loyalty-burn-issued">
          <p>
            {copy.couponPrefix}{" "}
            <code tabIndex={0} data-testid="loyalty-burn-code">
              {issued.coupon_code}
            </code>{" "}
            {fill(copy.couponSuffix, {
              points: issued.points,
              amount: formatMinor(issued.value_minor, issued.currency, locale),
            })}
          </p>
          {stale ? (
            <p>
              {copy.staleNote}
            </p>
          ) : variant === "checkout" ? (
            <p>{copy.pasteCodeNote}</p>
          ) : (
            <p>{copy.applyAtCheckout}</p>
          )}
          <p>
            <button className="button" type="button" onClick={() => void copyCode()} data-testid="loyalty-burn-copy">
              {copied ? copy.copied : copy.copyCode}
            </button>{" "}
            {stale ? (
              <button
                className="button"
                type="button"
                disabled={busy}
                onClick={() => void (async () => { await voidIssued(); await issueBurn(issued.points); })()}
                data-testid="loyalty-burn-reissue"
              >
                {copy.reissue}
              </button>
            ) : (
              <button
                className="text-button"
                type="button"
                disabled={busy}
                onClick={() => void voidIssued()}
                data-testid="loyalty-burn-void"
              >
                {copy.voidCode}
              </button>
            )}
          </p>
        </div>
      ) : (
        <form
          noValidate
          onSubmit={(event) => {
            event.preventDefault();
            const points = Number(pointsInput);
            if (!Number.isSafeInteger(points) || points < minBurn) {
              setError(fill(copy.errMinPoints, { min: minBurn }));
              return;
            }
            if (points > balance.balance) {
              setError(copy.errTooManyPoints);
              return;
            }
            void issueBurn(points);
          }}
        >
          <label htmlFor={`loyalty-burn-points-${variant}`}>
            {fill(copy.pointsToUse, {
              min: minBurn,
              max:
                settings !== null && settings.max_burn_points_per_order > 0
                  ? fill(copy.pointsToUseMax, { max: settings.max_burn_points_per_order })
                  : "",
            })}
            <input
              id={`loyalty-burn-points-${variant}`}
              data-testid="loyalty-burn-input"
              type="number"
              min={minBurn}
              max={maxBurn}
              step={1}
              value={pointsInput}
              placeholder={String(minBurn)}
              onChange={(event) => setPointsInput(event.target.value)}
              disabled={busy || !burnEnabled}
            />
          </label>{" "}
          <button
            className="button"
            type="submit"
            disabled={busy || !burnEnabled}
            data-testid="loyalty-burn-submit"
          >
            {busy ? copy.issuing : copy.usePoints}
          </button>
          {!burnEnabled && <p role="status">{copy.burnOff}</p>}
          {error !== "" && <p role="status">{error}</p>}
        </form>
      )}
      {error !== "" && issued !== null && <p role="status">{error}</p>}
    </section>
  );
}

export function LoyaltyCartBurn(props: SlotProps) {
  return <LoyaltyBurnForm {...props} variant="cart" />;
}

export function LoyaltyCheckoutBurn(props: SlotProps) {
  return <LoyaltyBurnForm {...props} variant="checkout" />;
}

// ------------------------------------------------------------ order-status

export function LoyaltyOrderStatus() {
  const copy = useCopy().loyaltyPoints;
  const [message, setMessage] = useState<"cod" | "settle" | null>(null);
  const [earned, setEarned] = useState<number | null>(null);
  const sessionVersion = useSessionVersion();

  useEffect(() => {
    if (getCustomerAccessToken() === "") return;
    const controller = new AbortController();
    void (async () => {
      try {
        const orders = await fetchLatestOrderList();
        if (controller.signal.aborted || orders.length === 0) return;
        const order = orders[0] as (typeof orders)[number];
        const record = readBurnRecord();
        if (record !== null) {
          try {
            // Fallback consume (§8.2 Step 3): the order.placed listener
            // usually already consumed it — this call is a no-op then.
            await consumePoints(order.id, record.coupon_code);
            clearBurnRecord();
          } catch {
            // Primary path may have consumed it, or the order did not use
            // the code — either way the reservation stays as it is.
          }
        }
        if (controller.signal.aborted) return;
        const rows = await fetchLoyaltyHistory(50, 0);
        if (controller.signal.aborted) return;
        const earnRow = rows.find(
          (row) => row.operation === "earn" && row.order_id === order.id,
        );
        if (earnRow) {
          setEarned(earnRow.points);
          return;
        }
        const isCod =
          order.payment_method === "cash_on_delivery" ||
          order.payment_method === "cod";
        setMessage(isCod ? "cod" : "settle");
      } catch {
        // The order-result page must never break on a loyalty read failure.
      }
    })();
    return () => controller.abort();
  }, [sessionVersion]);

  if (earned !== null) {
    return (
      <p role="status" data-testid="loyalty-order-status">
        {fill(copy.earnedOnOrder, { points: earned })}
      </p>
    );
  }

  if (message !== null) {
    return (
      <p role="status" data-testid="loyalty-order-status">
        {message === "cod" ? copy.pointsAfterCapture : copy.pointsAfterSettle}
      </p>
    );
  }

  return null;
}
