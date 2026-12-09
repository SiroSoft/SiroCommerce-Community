"use client";

/**
 * Product Auctions storefront (siro/product-auctions): PDP panel,
 * auction list/detail pages and the signed-in "my auctions" view.
 * The backend owns price rules, the countdown end and settlement;
 * this component renders the contract, ticks the countdown from the
 * server clock offset, and posts bids in integer minor units.
 */

import Link from "next/link";
import { useCallback, useEffect, useId, useRef, useState, type CSSProperties } from "react";
import type { SlotProps } from "@/slots";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { formatMinor, fromMinorUnits, toMinorUnits } from "@/lib/money";
import { hasStoredSession } from "@/lib/session-hint";
import {
  acceptOffer,
  fetchAuction,
  fetchAuctions,
  fetchAuctionsEnabled,
  fetchMine,
  isSignedIn,
  markNotificationsRead,
  newIdempotencyKey,
  placeBid,
  restoreCustomerSession,
  type AuctionNotification,
  type PublicAuction,
} from "./api";

export const PRODUCT_AUCTIONS_ID = "siro/product-auctions";

type Copy = ReturnType<typeof useCopy>["productAuctions"];

const panelStyle: CSSProperties = {
  border: "1px solid var(--line, #ddd)",
  borderRadius: "var(--radius-sm, 8px)",
  padding: "1rem",
  marginTop: "1rem",
  display: "grid",
  gap: "0.75rem",
  minWidth: 0,
};

const rowStyle: CSSProperties = {
  display: "flex",
  flexWrap: "wrap",
  gap: "0.5rem 1.5rem",
  alignItems: "baseline",
  minWidth: 0,
};

function parseServerTime(value: string): number {
  const parsed = Date.parse(value.replace(" ", "T"));
  return Number.isNaN(parsed) ? 0 : parsed;
}

/**
 * Milliseconds until target, corrected by the server clock offset.
 * The offset is captured once per server payload (when `server_now`
 * changes, i.e. on each poll) and then held: recomputing it on every
 * render would cancel Date.now() out and freeze the countdown
 * between polls. With the offset held, the 1s tick really counts down.
 */
function useCountdown(auction: PublicAuction | null): number {
  const [tick, setTick] = useState(0);
  const offsetRef = useRef(0);
  const serverNow = auction ? parseServerTime(auction.server_now) : 0;
  const seenServerNowRef = useRef(0);
  if (serverNow !== 0 && serverNow !== seenServerNowRef.current) {
    seenServerNowRef.current = serverNow;
    offsetRef.current = serverNow - Date.now();
  }
  useEffect(() => {
    const timer = window.setInterval(() => setTick((value) => value + 1), 1000);
    return () => window.clearInterval(timer);
  }, []);
  if (!auction) return 0;
  void tick;
  const target = parseServerTime(auction.phase === "scheduled" ? auction.starts_at : auction.ends_at);
  return target - (Date.now() + offsetRef.current);
}

function formatCountdown(copy: Copy, ms: number): string {
  const totalSeconds = Math.max(0, Math.floor(ms / 1000));
  const days = Math.floor(totalSeconds / 86400);
  const hours = Math.floor((totalSeconds % 86400) / 3600);
  const minutes = Math.floor((totalSeconds % 3600) / 60);
  const seconds = totalSeconds % 60;
  const parts: string[] = [];
  if (days > 0) parts.push(copy.days.replace("{count}", String(days)));
  if (days > 0 || hours > 0) parts.push(copy.hours.replace("{count}", String(hours)));
  parts.push(copy.minutes.replace("{count}", String(minutes)));
  parts.push(copy.seconds.replace("{count}", String(seconds)));
  return parts.join(" ");
}

function money(auction: PublicAuction, minor: number | null, locale: string): string {
  if (minor === null) return "—";
  try {
    return formatMinor(minor, auction.currency, locale);
  } catch {
    return `${minor} ${auction.currency}`;
  }
}

/** Locale-formatted deadline instead of the raw server timestamp. */
function formatDeadline(value: string | null, locale: string): string {
  if (!value) return "";
  const parsed = parseServerTime(value);
  if (parsed === 0) return value;
  try {
    return new Intl.DateTimeFormat(locale, { dateStyle: "medium", timeStyle: "short" }).format(parsed);
  } catch {
    return value;
  }
}

/**
 * Map known backend error messages to localized copy; unknown errors
 * fall back to the generic localized message, never raw English.
 */
function localizedError(copy: Copy, cause: unknown, fallback: string, auction?: PublicAuction, locale?: string): string {
  const message = cause instanceof Error ? cause.message : "";
  const minimum = /bid must be at least (\d+)/i.exec(message);
  if (minimum && auction && locale) {
    return copy.bidTooLow.replace("{amount}", money(auction, Number(minimum[1]), locale));
  }
  if (/disabled/i.test(message)) return copy.errorDisabled;
  if (/already the highest/i.test(message)) return copy.errorHighest;
  if (/has ended|not accepting bids/i.test(message)) return copy.errorEnded;
  if (/not started/i.test(message)) return copy.errorNotStarted;
  if (/offer has expired/i.test(message)) return copy.errorOfferExpired;
  if (/offer is not available/i.test(message)) return copy.errorOfferUnavailable;
  if (/sign-in is required/i.test(message)) return copy.signInToBid;
  return fallback;
}

/** Enabled gate for discoverability links (footer / my-account). */
function useAuctionsEnabled(): boolean {
  const [enabled, setEnabled] = useState(false);
  useEffect(() => {
    let active = true;
    void fetchAuctionsEnabled().then((value) => {
      if (active) setEnabled(value);
    });
    return () => {
      active = false;
    };
  }, []);
  return enabled;
}

/**
 * Signed-in state that survives reload: restore from the persisted
 * refresh token on mount and follow later session changes.
 */
function useSessionRestore(): { signedIn: boolean; restoring: boolean } {
  const [signedIn, setSignedIn] = useState(() => isSignedIn());
  const [restoring, setRestoring] = useState(() => !isSignedIn() && hasStoredSession());
  useEffect(() => {
    let active = true;
    const sync = () => {
      if (active) setSignedIn(isSignedIn());
    };
    sync();
    window.addEventListener("siro:customer-session", sync);
    void restoreCustomerSession().then(() => {
      sync();
      if (active) setRestoring(false);
    });
    return () => {
      active = false;
      window.removeEventListener("siro:customer-session", sync);
    };
  }, []);
  return { signedIn, restoring };
}

/** Light polling while an auction can still change under the viewer. */
function useAuctionPolling(active: boolean, load: () => Promise<void>): void {
  useEffect(() => {
    if (!active) return;
    const timer = window.setInterval(() => {
      if (!document.hidden) void load();
    }, 15000);
    return () => window.clearInterval(timer);
  }, [active, load]);
}

function auctionIsActive(auction: PublicAuction | null): boolean {
  return (
    auction !== null &&
    (auction.phase === "live" ||
      auction.phase === "scheduled" ||
      auction.settlement_status === "awaiting_payment" ||
      auction.settlement_status === "awaiting_verification" ||
      auction.settlement_status === "offered_next")
  );
}

function AuctionSummary({ auction, copy, locale }: { auction: PublicAuction; copy: Copy; locale: string }) {
  const remaining = useCountdown(auction);
  return (
    <div style={{ display: "grid", gap: "0.5rem", minWidth: 0 }}>
      <div style={rowStyle}>
        <strong style={{ fontSize: "1.25rem", overflowWrap: "anywhere" }}>
          {auction.current_bid_minor === null
            ? money(auction, auction.start_price_minor, locale)
            : money(auction, auction.current_bid_minor, locale)}
        </strong>
        <span>
          {auction.current_bid_minor === null ? copy.startPrice : copy.currentBid} ·{" "}
          {copy.bidCount.replace("{count}", String(auction.bid_count))}
        </span>
      </div>
      <div style={rowStyle}>
        {auction.phase === "scheduled" ? (
          <span>{copy.startsIn.replace("{time}", formatCountdown(copy, remaining))}</span>
        ) : auction.phase === "live" ? (
          <span role="timer">{copy.endsIn.replace("{time}", formatCountdown(copy, remaining))}</span>
        ) : (
          <span>{copy.ended}</span>
        )}
        {auction.has_reserve ? (
          <span>{auction.reserve_met ? copy.reserveMet : copy.reserveNotMet}</span>
        ) : null}
        {auction.extended && auction.phase === "live" ? <span>{copy.extended}</span> : null}
      </div>
      {auction.is_highest_bidder && auction.phase === "live" ? (
        <p role="status" style={{ margin: 0 }}>{copy.youAreHighest}</p>
      ) : null}
      {auction.is_winner && auction.settlement_status === "awaiting_payment" ? (
        <div style={{ display: "grid", gap: "0.5rem" }}>
          <p role="status" style={{ margin: 0 }}>
            {copy.youWon}{" "}
            {copy.orderAwaitingPayment
              .replace("{order}", auction.order_number ?? "")
              .replace("{deadline}", formatDeadline(auction.payment_deadline_at, locale))}
          </p>
          {auction.order_id ? (
            <div>
              <Link
                className="button"
                href={`/account?order=${encodeURIComponent(auction.order_id)}#orders`}
              >
                {copy.payForOrder.replace("{order}", auction.order_number ?? "")}
              </Link>
            </div>
          ) : null}
        </div>
      ) : null}
      {auction.is_winner && auction.settlement_status === "awaiting_verification" ? (
        <p role="status" style={{ margin: 0 }}>
          {copy.youWon}{" "}
          {copy.proofAwaitingVerification.replace("{order}", auction.order_number ?? "")}
        </p>
      ) : null}
      {auction.settlement_status === "no_sale" ? <p style={{ margin: 0 }}>{copy.settlementNoSale}</p> : null}
      {auction.settlement_status === "failed" ? <p style={{ margin: 0 }}>{copy.settlementFailed}</p> : null}
    </div>
  );
}

function BidForm({
  auction,
  copy,
  locale,
  signedIn,
  restoring,
  onPlaced,
  onExpire,
}: {
  auction: PublicAuction;
  copy: Copy;
  locale: string;
  signedIn: boolean;
  restoring: boolean;
  onPlaced: (next: PublicAuction | null) => void;
  onExpire?: () => void;
}) {
  const inputId = useId();
  const [amount, setAmount] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [placed, setPlaced] = useState(false);
  // One key per bid attempt: a retry after a network error replays
  // the same bid instead of placing a second one.
  const keyRef = useRef<string>("");
  const remaining = useCountdown(auction);
  const expiredRef = useRef(false);
  useEffect(() => {
    if (auction.phase === "live" && remaining <= 0 && !expiredRef.current) {
      expiredRef.current = true;
      onExpire?.();
    }
    if (remaining > 0) expiredRef.current = false;
  }, [auction.phase, remaining, onExpire]);

  if (auction.phase !== "live" || remaining <= 0) return null;
  if (restoring) {
    return (
      <p role="status" style={{ margin: 0 }}>
        {copy.loading}
      </p>
    );
  }
  if (!signedIn) {
    return (
      <p style={{ margin: 0 }}>
        <Link href="/account">{copy.signInToBid}</Link>
      </p>
    );
  }
  if (auction.is_highest_bidder) return null;

  const submit = async (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (submitting) return;
    const minor = toMinorUnits(amount, auction.currency);
    if (!Number.isSafeInteger(minor) || minor < auction.minimum_next_bid_minor) {
      setError(copy.bidTooLow.replace("{amount}", money(auction, auction.minimum_next_bid_minor, locale)));
      return;
    }
    if (keyRef.current === "") keyRef.current = newIdempotencyKey();
    setSubmitting(true);
    setError("");
    try {
      const result = await placeBid(auction.id, minor, keyRef.current);
      keyRef.current = "";
      setPlaced(true);
      setAmount("");
      onPlaced(result.auction);
    } catch (cause) {
      setError(localizedError(copy, cause, copy.bidError, auction, locale));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <form onSubmit={(event) => void submit(event)} style={{ display: "grid", gap: "0.5rem" }}>
      <label htmlFor={inputId}>
        {copy.yourBid} ({copy.minimumNextBid}: {money(auction, auction.minimum_next_bid_minor, locale)})
      </label>
      <div style={{ display: "flex", flexWrap: "wrap", gap: "0.5rem" }}>
        <input
          id={inputId}
          inputMode="decimal"
          value={amount}
          placeholder={String(fromMinorUnits(auction.minimum_next_bid_minor, auction.currency))}
          onChange={(event) => setAmount(event.target.value)}
          style={{ flex: "1 1 10rem", minWidth: 0, minHeight: "2.75rem", padding: "0.5rem 0.75rem" }}
        />
        <button type="submit" className="button" disabled={submitting} style={{ minHeight: "2.75rem" }}>
          {submitting ? copy.bidding : copy.placeBid}
        </button>
      </div>
      <small>{copy.amountHelp.replace("{currency}", auction.currency)}</small>
      {placed ? <p role="status" style={{ margin: 0 }}>{copy.bidPlaced}</p> : null}
      {error ? (
        <p role="alert" style={{ margin: 0 }}>
          {error}
        </p>
      ) : null}
    </form>
  );
}

function OfferBox({
  auction,
  copy,
  locale,
  onAccepted,
}: {
  auction: PublicAuction;
  copy: Copy;
  locale: string;
  onAccepted: (next: PublicAuction | null) => void;
}) {
  const [accepting, setAccepting] = useState(false);
  const [error, setError] = useState("");
  const [accepted, setAccepted] = useState(false);
  if (!auction.is_offered && !accepted) return null;
  if (accepted) {
    return (
      <p role="status" style={{ margin: 0 }}>
        {copy.offerAccepted}
      </p>
    );
  }
  const accept = async () => {
    if (accepting) return;
    setAccepting(true);
    setError("");
    try {
      const next = await acceptOffer(auction.id);
      setAccepted(true);
      onAccepted(next);
    } catch (cause) {
      setError(localizedError(copy, cause, copy.offerError));
    } finally {
      setAccepting(false);
    }
  };
  return (
    <div style={{ display: "grid", gap: "0.5rem" }}>
      <strong>{copy.offerTitle}</strong>
      <p style={{ margin: 0 }}>
        {copy.offerBody
          .replace("{amount}", money(auction, auction.offered_amount_minor, locale))
          .replace("{deadline}", formatDeadline(auction.offer_deadline_at, locale))}
      </p>
      <div>
        <button type="button" className="button" disabled={accepting} onClick={() => void accept()}>
          {accepting ? copy.accepting : copy.acceptOffer}
        </button>
      </div>
      {error ? (
        <p role="alert" style={{ margin: 0 }}>
          {error}
        </p>
      ) : null}
    </div>
  );
}

function BidHistory({ auction, copy, locale }: { auction: PublicAuction; copy: Copy; locale: string }) {
  const bids = auction.bids ?? [];
  return (
    <div style={{ display: "grid", gap: "0.5rem", minWidth: 0 }}>
      <strong>{copy.history}</strong>
      {bids.length === 0 ? (
        <p style={{ margin: 0 }}>{copy.noBids}</p>
      ) : (
        <ul style={{ listStyle: "none", margin: 0, padding: 0, display: "grid", gap: "0.25rem" }}>
          {bids.map((bid, index) => (
            <li
              key={`${bid.created_at ?? ""}-${index}`}
              style={{ display: "flex", flexWrap: "wrap", justifyContent: "space-between", gap: "0.25rem 1rem" }}
            >
              <span style={{ overflowWrap: "anywhere" }}>
                {bid.bidder}
                {bid.is_mine ? ` (${copy.yourBid})` : ""}
              </span>
              <span>{money(auction, bid.amount_minor, locale)}</span>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

function readSlotString(data: SlotProps["data"], key: string): string {
  const value = data?.[key];
  return typeof value === "string" ? value.trim() : "";
}

/** PDP panel: the open auction for this product, if any. */
export function ProductAuctionsSlot({ locale, data }: SlotProps) {
  const copy = useCopy().productAuctions;
  const productId = readSlotString(data, "productId");
  const [auction, setAuction] = useState<PublicAuction | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const { signedIn, restoring } = useSessionRestore();
  const headingId = useId();
  const effectiveLocale = locale?.trim() || "en";

  const load = useCallback(async () => {
    if (!productId) {
      setState("ready");
      return;
    }
    try {
      const list = await fetchAuctions(productId);
      const open = list.find((entry) => entry.phase === "live" || entry.phase === "scheduled") ?? list[0] ?? null;
      if (open) {
        setAuction(await fetchAuction(open.id));
      } else {
        setAuction(null);
      }
      setState("ready");
    } catch {
      setState("error");
    }
  }, [productId]);

  useEffect(() => {
    void load();
  }, [load, signedIn]);
  useAuctionPolling(auctionIsActive(auction), load);

  if (!productId || state === "loading") return null;
  if (state === "error" || auction === null) return null;
  // An ended auction only matters on the PDP to its winner/offered
  // bidder; everyone else sees the normal product page.
  if (auction.phase === "ended" && !auction.is_winner && !auction.is_offered) return null;
  return (
    <section style={panelStyle} data-testid="product-auctions" aria-labelledby={headingId}>
      <h2 id={headingId} style={{ margin: 0, fontSize: "1.1rem", overflowWrap: "anywhere" }}>
        {copy.title}: {auction.title}
      </h2>
      <AuctionSummary auction={auction} copy={copy} locale={effectiveLocale} />
      <BidForm
        auction={auction}
        copy={copy}
        locale={effectiveLocale}
        signedIn={signedIn}
        restoring={restoring}
        onPlaced={(next) => {
          if (next) setAuction({ ...next, bids: auction.bids });
          void load();
        }}
        onExpire={() => void load()}
      />
      <OfferBox auction={auction} copy={copy} locale={effectiveLocale} onAccepted={() => void load()} />
      <Link href={`/auctions/${auction.id}`}>{copy.viewAuction}</Link>
    </section>
  );
}

/** Full auction page body (/auctions/[id]). */
export function AuctionDetail({ id }: { id: string }) {
  const copy = useCopy().productAuctions;
  const locale = useLocale();
  const [auction, setAuction] = useState<PublicAuction | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "missing" | "error">("loading");
  const { signedIn, restoring } = useSessionRestore();

  const load = useCallback(async () => {
    try {
      const result = await fetchAuction(id);
      if (result === null) {
        setState("missing");
        return;
      }
      setAuction(result);
      setState("ready");
    } catch {
      setState("error");
    }
  }, [id]);

  useEffect(() => {
    void load();
  }, [load, signedIn]);
  useAuctionPolling(auctionIsActive(auction), load);

  if (state === "loading") return <p role="status">{copy.loading}</p>;
  if (state === "missing") return <p role="alert">{copy.notFound}</p>;
  if (state === "error" || auction === null) {
    return (
      <div>
        <p role="alert">{copy.loadError}</p>
        <button type="button" className="button" onClick={() => void load()}>
          {copy.retry}
        </button>
      </div>
    );
  }
  return (
    <section style={panelStyle} data-testid="auction-detail">
      <h1 style={{ margin: 0, overflowWrap: "anywhere" }}>{auction.title}</h1>
      {auction.product_name ? (
        <p style={{ margin: 0, overflowWrap: "anywhere" }}>
          {auction.product_slug ? (
            <Link href={`/product/${auction.product_slug}`}>{auction.product_name}</Link>
          ) : (
            auction.product_name
          )}
          {auction.sku ? ` · ${auction.sku}` : ""}
        </p>
      ) : (
        <p style={{ margin: 0 }}>{copy.productUnavailable}</p>
      )}
      <AuctionSummary auction={auction} copy={copy} locale={locale} />
      <BidForm
        auction={auction}
        copy={copy}
        locale={locale}
        signedIn={signedIn}
        restoring={restoring}
        onPlaced={() => void load()}
        onExpire={() => void load()}
      />
      <OfferBox auction={auction} copy={copy} locale={locale} onAccepted={() => void load()} />
      <BidHistory auction={auction} copy={copy} locale={locale} />
    </section>
  );
}

/** Auction list page body (/auctions). */
export function AuctionList() {
  const copy = useCopy().productAuctions;
  const locale = useLocale();
  const [auctions, setAuctions] = useState<PublicAuction[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const { signedIn } = useSessionRestore();

  const load = useCallback(async () => {
    try {
      setAuctions(await fetchAuctions());
      setState("ready");
    } catch {
      setState("error");
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load, signedIn]);
  useAuctionPolling(auctions.some((auction) => auctionIsActive(auction)), load);

  if (state === "loading") return <p role="status">{copy.loading}</p>;
  if (state === "error") {
    return (
      <div>
        <p role="alert">{copy.loadError}</p>
        <button type="button" className="button" onClick={() => void load()}>
          {copy.retry}
        </button>
      </div>
    );
  }
  if (auctions.length === 0) return <p>{copy.noAuctions}</p>;
  return (
    <div style={{ display: "grid", gap: "1rem" }}>
      {auctions.map((auction) => (
        <article key={auction.id} style={panelStyle}>
          <h2 style={{ margin: 0, fontSize: "1.1rem", overflowWrap: "anywhere" }}>
            <Link href={`/auctions/${auction.id}`}>{auction.title}</Link>
          </h2>
          <AuctionSummary auction={auction} copy={copy} locale={locale} />
        </article>
      ))}
    </div>
  );
}

/** Signed-in auctions + notifications (/account/auctions). */
export function MyAuctions() {
  const copy = useCopy().productAuctions;
  const locale = useLocale();
  const [auctions, setAuctions] = useState<PublicAuction[]>([]);
  const [notifications, setNotifications] = useState<AuctionNotification[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error" | "guest">("loading");
  const { signedIn, restoring } = useSessionRestore();

  const load = useCallback(async () => {
    if (!isSignedIn()) {
      setState("guest");
      return;
    }
    try {
      const result = await fetchMine();
      setAuctions(result.auctions);
      setNotifications(result.notifications);
      setState("ready");
    } catch {
      setState("error");
    }
  }, []);

  useEffect(() => {
    if (!restoring) void load();
  }, [load, signedIn, restoring]);
  useAuctionPolling(auctions.some((auction) => auctionIsActive(auction)), load);

  if (state === "loading" || restoring) return <p role="status">{copy.loading}</p>;
  if (state === "guest") {
    return (
      <p>
        <Link href="/account">{copy.signInToBid}</Link>
      </p>
    );
  }
  if (state === "error") {
    return (
      <div>
        <p role="alert">{copy.loadError}</p>
        <button type="button" className="button" onClick={() => void load()}>
          {copy.retry}
        </button>
      </div>
    );
  }
  const unread = notifications.some((note) => note.read_at === null);
  return (
    <div style={{ display: "grid", gap: "1.5rem", minWidth: 0 }}>
      <section style={{ display: "grid", gap: "1rem" }}>
        <h2 style={{ margin: 0 }}>{copy.myAuctions}</h2>
        {auctions.length === 0 ? (
          <p style={{ margin: 0 }}>{copy.noAuctions}</p>
        ) : (
          auctions.map((auction) => (
            <article key={auction.id} style={panelStyle}>
              <h3 style={{ margin: 0, overflowWrap: "anywhere" }}>
                <Link href={`/auctions/${auction.id}`}>{auction.title}</Link>
              </h3>
              <AuctionSummary auction={auction} copy={copy} locale={locale} />
              <OfferBox auction={auction} copy={copy} locale={locale} onAccepted={() => void load()} />
            </article>
          ))
        )}
      </section>
      <section style={{ display: "grid", gap: "0.75rem" }}>
        <div style={rowStyle}>
          <h2 style={{ margin: 0 }}>{copy.notifications}</h2>
          {unread ? (
            <button
              type="button"
              className="button"
              onClick={() => {
                void markNotificationsRead().then(load);
              }}
            >
              {copy.markAllRead}
            </button>
          ) : null}
        </div>
        {notifications.length === 0 ? (
          <p style={{ margin: 0 }}>{copy.noNotifications}</p>
        ) : (
          <ul style={{ listStyle: "none", margin: 0, padding: 0, display: "grid", gap: "0.5rem" }}>
            {notifications.map((note) => (
              <li key={note.id} style={{ ...panelStyle, marginTop: 0, opacity: note.read_at ? 0.75 : 1 }}>
                <strong style={{ overflowWrap: "anywhere" }}>{note.title}</strong>
                <span style={{ overflowWrap: "anywhere" }}>{note.body}</span>
              </li>
            ))}
          </ul>
        )}
      </section>
    </div>
  );
}

/** Footer link so the auction list is discoverable. */
export function ProductAuctionsFooterLink() {
  const copy = useCopy().productAuctions;
  const enabled = useAuctionsEnabled();
  if (!enabled) return null;
  return (
    <div data-testid="product-auctions-footer-link">
      <Link href="/auctions">{copy.title}</Link>
    </div>
  );
}

/** My-account link to the signed-in bidder view. */
export function ProductAuctionsAccountLink() {
  const copy = useCopy().productAuctions;
  const enabled = useAuctionsEnabled();
  if (!enabled) return null;
  return (
    <div data-testid="product-auctions-account-link" style={panelStyle}>
      <h2 style={{ margin: 0 }}>{copy.myAuctions}</h2>
      <Link href="/account/auctions">{copy.viewAuction}</Link>
    </div>
  );
}
