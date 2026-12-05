"use client";

/**
 * Wishlist Sharing storefront components (siro/wishlist-sharing).
 *
 * `WishlistSharePanel` renders in the `my-account` slot: owner controls
 * (visibility toggle, copy-link, native share sheet, message, expiry,
 * regenerate, revoke). Guests see a sign-in prompt only — guest lists
 * live in browser localStorage and have no server row to anchor a token
 * to (SPEC §1.1).
 *
 * `WishlistSharedView` renders in the `footer` slot: when the URL
 * carries `?wishlist-share=<token>` it takes over the page with the
 * read-only shared list; without the parameter it renders nothing
 * (zero visual or layout effect on normal pages, zero LCP cost).
 *
 * The raw token is never stored server-side, so the owner panel shows
 * the full link only from the create/regenerate response (kept in this
 * browser's localStorage, like any bookmark). On another device the
 * owner regenerates a fresh link.
 */

import { useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { catalog } from "@/services/catalog";
import { getCustomerAccessToken } from "@/services/customer";
import type { SlotProps } from "@/slots";
import type { Product } from "@/types";
import { fill } from "@/lib/i18n";
import { useCopy, useLocale } from "@/lib/i18n-client";
import { formatMinor } from "@/lib/money";
import { preferRasterRendition } from "@/lib/product-image";
import { hasStoredSession } from "@/lib/session-hint";
import {
  addAllToCart,
  clearStoredShareLink,
  fetchMyShare,
  fetchSharedList,
  readShareTokenFromUrl,
  readStoredShareLink,
  regenerateMyShare,
  revokeMyShare,
  sendConvertedBeacon,
  storeShareLink,
  updateMyShare,
  type MyShareResponse,
  type SharedWishlistItem,
  type WishlistShareState,
} from "./api";

export const WISHLIST_SHARING_SLOT_ID = "siro/wishlist-sharing";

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

function isSignedIn(): boolean {
  return getCustomerAccessToken() !== "";
}

function expirySelectValue(share: WishlistShareState | null): string {
  if (share?.expires_at === null || share?.expires_at === undefined) return "none";
  const expires = Date.parse(share.expires_at);
  if (Number.isNaN(expires)) return "none";
  const days = Math.round((expires - Date.now()) / 86400000);
  if (Math.abs(days - 7) <= 1) return "7";
  if (Math.abs(days - 30) <= 1) return "30";
  if (Math.abs(days - 90) <= 1) return "90";
  return "none";
}

async function copyText(text: string): Promise<boolean> {
  try {
    await navigator.clipboard.writeText(text);
    return true;
  } catch {
    try {
      const area = document.createElement("textarea");
      area.value = text;
      area.setAttribute("readonly", "");
      area.style.position = "absolute";
      area.style.left = "-9999px";
      document.body.appendChild(area);
      area.select();
      const ok = document.execCommand("copy");
      document.body.removeChild(area);
      return ok;
    } catch {
      return false;
    }
  }
}

// -------------------------------------------------------------- owner panel

type PanelState =
  | { status: "signed-out" }
  | { status: "loading" }
  | { status: "ready"; data: MyShareResponse }
  | { status: "error" };

export function WishlistSharePanel(_props: SlotProps) {
  const copy = useCopy();
  const text = copy.wishlistSharing;
  const sessionVersion = useSessionVersion();
  const [panel, setPanel] = useState<PanelState>({ status: "loading" });
  const [reloadToken, setReloadToken] = useState(0);
  const [link, setLink] = useState<string | null>(null);
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [confirming, setConfirming] = useState<"regenerate" | "revoke" | null>(null);
  const [messageDraft, setMessageDraft] = useState("");
  const [messageSaved, setMessageSaved] = useState(false);

  useEffect(() => {
    if (!isSignedIn()) {
      setPanel({ status: "signed-out" });
      return;
    }
    let active = true;
    setPanel({ status: "loading" });
    setNotice("");
    fetchMyShare()
      .then((data) => {
        if (!active) return;
        setPanel({ status: "ready", data });
        if (data.link !== null) {
          setLink(data.link);
          storeShareLink(data.link);
        } else if (data.share?.has_token) {
          setLink(readStoredShareLink());
        } else {
          setLink(null);
        }
        setMessageDraft(data.share?.message ?? "");
        setMessageSaved(false);
      })
      .catch(() => {
        if (active) setPanel({ status: "error" });
      });
    return () => {
      active = false;
    };
  }, [sessionVersion, reloadToken]);

  const applyResponse = useCallback((data: MyShareResponse) => {
    setPanel({ status: "ready", data });
    if (data.link !== null) {
      setLink(data.link);
      storeShareLink(data.link);
    }
    setMessageDraft(data.share?.message ?? "");
    setMessageSaved(false);
  }, []);

  async function run(action: () => Promise<MyShareResponse>, onDone?: () => void): Promise<void> {
    if (busy) return;
    setBusy(true);
    setNotice("");
    try {
      const data = await action();
      applyResponse(data);
      onDone?.();
    } catch {
      setNotice(text.errorGeneric);
    } finally {
      setBusy(false);
    }
  }

  if (panel.status === "signed-out") {
    return (
      <section className="account-panel sf-wishlist-panel" aria-labelledby="wishlist-sharing-title">
        <h3 id="wishlist-sharing-title">{text.title}</h3>
        <p className="muted">{text.signInPrompt}</p>
      </section>
    );
  }

  if (panel.status === "loading") {
    return (
      <section className="account-panel sf-wishlist-panel" aria-labelledby="wishlist-sharing-title">
        <h3 id="wishlist-sharing-title">{text.title}</h3>
        <p className="muted" role="status" aria-live="polite">
          {text.loading}
        </p>
      </section>
    );
  }

  if (panel.status === "error") {
    return (
      <section className="account-panel sf-wishlist-panel" aria-labelledby="wishlist-sharing-title">
        <h3 id="wishlist-sharing-title">{text.title}</h3>
        <p className="form-error" role="alert">
          {text.loadFailed}
        </p>
        <button className="text-button" type="button" onClick={() => setReloadToken((v) => v + 1)}>
          {text.retry}
        </button>
      </section>
    );
  }

  const { data } = panel;
  const share: WishlistShareState | null = data.share;
  const sharingOn = share?.visibility === "link_only";
  const disabledByStore = data.settings.enabled !== true;

  return (
    <section className="account-panel sf-wishlist-panel" aria-labelledby="wishlist-sharing-title">
      <div className="account-section-heading">
        <h3 id="wishlist-sharing-title">{text.title}</h3>
        {sharingOn && share ? (
          <span className="muted">{fill(text.viewsLabel, { count: share.views_count })}</span>
        ) : null}
      </div>

      {disabledByStore ? (
        <p className="muted">{text.disabledNotice}</p>
      ) : !sharingOn ? (
        <>
          <p className="muted">{text.privateExplainer}</p>
          <button
            className="button"
            type="button"
            disabled={busy}
            onClick={() => void run(() => updateMyShare({ visibility: "link_only" }))}
          >
            {text.enableButton}
          </button>
        </>
      ) : (
        <>
          <p className="muted">{text.sharingOn}</p>
          {link !== null ? (
            <div className="sf-wishlist-link-row">
              <label htmlFor="wishlist-share-link">{text.linkLabel}</label>
              <input id="wishlist-share-link" type="text" readOnly value={link} />
              <div className="sf-wishlist-link-actions">
                <button
                  className="button"
                  type="button"
                  disabled={busy}
                  onClick={() => {
                    void copyText(link).then((ok) =>
                      setNotice(ok ? text.copied : text.shareFailed),
                    );
                  }}
                >
                  {text.copyButton}
                </button>
                <button
                  className="text-button"
                  type="button"
                  disabled={busy}
                  onClick={() => {
                    if (typeof navigator.share === "function") {
                      void navigator
                        .share({ url: link, title: text.title })
                        .catch(() => setNotice(text.shareFailed));
                    } else {
                      void copyText(link).then((ok) =>
                        setNotice(ok ? text.copied : text.shareFailed),
                      );
                    }
                  }}
                >
                  {text.shareButton}
                </button>
              </div>
            </div>
          ) : (
            <p className="muted">{text.linkUnavailableNote}</p>
          )}

          <div className="sf-wishlist-field">
            <label htmlFor="wishlist-share-message">{text.messageLabel}</label>
            <textarea
              id="wishlist-share-message"
              value={messageDraft}
              maxLength={data.settings.message_max_length}
              placeholder={text.messagePlaceholder}
              onChange={(event) => {
                setMessageDraft(event.target.value);
                setMessageSaved(false);
              }}
            />
            <button
              className="text-button"
              type="button"
              disabled={busy}
              onClick={() =>
                void run(() => updateMyShare({ message: messageDraft }), () =>
                  setMessageSaved(true),
                )
              }
            >
              {text.messageSave}
            </button>
            {messageSaved && (
              <span className="form-notice" role="status">
                {text.messageSaved}
              </span>
            )}
          </div>

          <div className="sf-wishlist-field">
            <label htmlFor="wishlist-share-expiry">{text.expiryLabel}</label>
            <select
              id="wishlist-share-expiry"
              value={expirySelectValue(share)}
              disabled={busy}
              onChange={(event) => {
                const value = event.target.value;
                void run(() =>
                  updateMyShare({ expiry_days: value === "none" ? null : Number(value) }),
                );
              }}
            >
              <option value="none">{text.expiryNone}</option>
              <option value="7">{text.expiry7}</option>
              <option value="30">{text.expiry30}</option>
              <option value="90">{text.expiry90}</option>
            </select>
            {share?.expires_at ? (
              <span className="muted">
                {fill(text.expiryCurrent, { date: share.expires_at })}
              </span>
            ) : null}
          </div>

          <div className="sf-wishlist-danger">
            {confirming === "regenerate" ? (
              <p>
                {text.regenerateConfirm}{" "}
                <button
                  className="button"
                  type="button"
                  disabled={busy}
                  onClick={() => {
                    setConfirming(null);
                    void run(() => regenerateMyShare());
                  }}
                >
                  {text.regenerateButton}
                </button>{" "}
                <button
                  className="text-button"
                  type="button"
                  onClick={() => setConfirming(null)}
                >
                  {text.cancel}
                </button>
              </p>
            ) : (
              <button
                className="text-button"
                type="button"
                disabled={busy}
                onClick={() => setConfirming("regenerate")}
              >
                {text.regenerateButton}
              </button>
            )}
            {confirming === "revoke" ? (
              <p>
                {text.revokeConfirm}{" "}
                <button
                  className="button"
                  type="button"
                  disabled={busy}
                  onClick={() => {
                    setConfirming(null);
                    void run(() => revokeMyShare(), () => {
                      setLink(null);
                      clearStoredShareLink();
                    });
                  }}
                >
                  {text.revokeButton}
                </button>{" "}
                <button
                  className="text-button"
                  type="button"
                  onClick={() => setConfirming(null)}
                >
                  {text.cancel}
                </button>
              </p>
            ) : (
              <button
                className="text-button"
                type="button"
                disabled={busy}
                onClick={() => setConfirming("revoke")}
              >
                {text.revokeButton}
              </button>
            )}
          </div>

          <p>
            <a className="text-link" href="/account/wishlist">
              {text.viewWishlistLink}
            </a>
          </p>
        </>
      )}

      {notice !== "" && (
        <p className="form-notice" role="status">
          {notice}
        </p>
      )}
    </section>
  );
}

// -------------------------------------------------------------- shared view

type SharedRow = {
  item: SharedWishlistItem;
  product?: Product;
  unavailableReason?: string;
};

type SharedState =
  | { status: "idle" }
  | { status: "loading" }
  | { status: "ready"; message: string | null; rows: SharedRow[] }
  | { status: "empty"; message: string | null }
  | { status: "error" };

function formatPrice(product: Product, locale: string): string | undefined {
  try {
    return formatMinor(product.price, product.currency, locale);
  } catch {
    return undefined;
  }
}

export function WishlistSharedView(_props: SlotProps) {
  const copy = useCopy();
  const text = copy.wishlistSharing;
  const locale = useLocale();
  const [token, setToken] = useState<string | null>(null);
  const [closed, setClosed] = useState(false);
  const [state, setState] = useState<SharedState>({ status: "idle" });
  const [adding, setAdding] = useState(false);
  const [report, setReport] = useState<{
    added: number;
    total: number;
    skipped: { label: string; reason: string }[];
  } | null>(null);
  const headingRef = useRef<HTMLHeadingElement>(null);

  useEffect(() => {
    const found = readShareTokenFromUrl();
    setToken(found);
    if (found === null) return;
    let active = true;
    setState({ status: "loading" });
    fetchSharedList(found)
      .then(async (list) => {
        const rows: SharedRow[] = await Promise.all(
          list.items.map(async (item): Promise<SharedRow> => {
            if (item.slug === null) {
              return { item, unavailableReason: "no-longer-available" };
            }
            try {
              const product = await catalog().getProduct(item.slug);
              if (!product) return { item, unavailableReason: "no-longer-available" };
              return { item, product };
            } catch {
              return { item, unavailableReason: "no-longer-available" };
            }
          }),
        );
        if (!active) return;
        setState(
          rows.length === 0
            ? { status: "empty", message: list.message }
            : { status: "ready", message: list.message, rows },
        );
      })
      .catch(() => {
        if (active) setState({ status: "error" });
      });
    return () => {
      active = false;
    };
  }, []);

  useEffect(() => {
    if (token !== null && state.status !== "idle" && state.status !== "loading") {
      headingRef.current?.focus();
    }
  }, [token, state.status]);

  const close = useCallback(() => {
    const url = new URL(window.location.href);
    url.searchParams.delete("wishlist-share");
    window.history.replaceState(null, "", url.toString());
    setClosed(true);
    const mainHeading = document.querySelector("main h1, h1");
    if (mainHeading instanceof HTMLElement) {
      if (!mainHeading.hasAttribute("tabindex")) mainHeading.setAttribute("tabindex", "-1");
      mainHeading.focus();
    }
  }, []);

  useEffect(() => {
    if (token === null) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") close();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [token, close]);

  if (token === null || closed) return null;

  const availableRows = (rows: SharedRow[]): SharedRow[] =>
    rows.filter((row) => row.product !== undefined && row.unavailableReason === undefined);

  function resolveVariant(row: SharedRow): { variantId: string | null; reason?: string } {
    const product = row.product;
    if (!product) return { variantId: null, reason: "no-longer-available" };
    if (product.status === "out_of_stock") return { variantId: null, reason: "out-of-stock" };
    const options = product.variantOptions ?? [];
    const saved = row.item.variant_id;
    if (saved !== null && options.some((option) => option.variantId === saved)) {
      return { variantId: saved };
    }
    if (product.defaultVariantId) return { variantId: product.defaultVariantId };
    if (saved !== null) return { variantId: null, reason: "variant-unavailable" };
    return { variantId: null, reason: "variant-unavailable" };
  }

  function reasonText(reason: string | undefined): string {
    if (reason === "out-of-stock") return text.outOfStock;
    if (reason === "variant-unavailable") return text.variantUnavailable;
    return text.noLongerAvailable;
  }

  async function addAll(rows: SharedRow[]): Promise<void> {
    if (adding) return;
    setAdding(true);
    setReport(null);
    const lines: { variantId: string; label: string }[] = [];
    const skipped: { label: string; reason: string }[] = [];
    for (const row of rows) {
      const name = row.product?.name ?? row.item.product_id;
      if (row.product === undefined || row.unavailableReason !== undefined) {
        skipped.push({ label: name, reason: reasonText(row.unavailableReason) });
        continue;
      }
      const resolved = resolveVariant(row);
      if (resolved.variantId === null) {
        skipped.push({ label: name, reason: reasonText(resolved.reason) });
        continue;
      }
      lines.push({ variantId: resolved.variantId, label: name });
    }
    const result = await addAllToCart(lines, text.addFailed);
    const total = rows.length;
    setReport({
      added: result.added,
      total,
      skipped: [...skipped, ...result.skipped.map((entry) => ({ label: entry.label, reason: entry.reason }))],
    });
    setAdding(false);
    await sendConvertedBeacon(token ?? "", result.added, total - result.added);
  }

  return (
    <div className="sf-wishlist-shared">
      <div className="sf-wishlist-shared-inner">
        <button className="text-button sf-wishlist-back" type="button" onClick={close}>
          {text.backToStore}
        </button>
        <h1 ref={headingRef} tabIndex={-1} id="wishlist-shared-title">
          {text.sharedTitle}
        </h1>

        {state.status === "loading" ? (
          <p className="muted" role="status" aria-live="polite">
            {text.loading}
          </p>
        ) : state.status === "error" ? (
          <>
            <p className="form-error" role="alert">
              {text.notFoundTitle}
            </p>
            <p className="muted">{text.notFoundCopy}</p>
          </>
        ) : state.status === "empty" ? (
          <>
            {state.message ? (
              <blockquote className="sf-wishlist-message">{state.message}</blockquote>
            ) : null}
            <p className="muted">{text.emptyCopy}</p>
          </>
        ) : state.status === "ready" ? (
          <>
            {state.message ? (
              <blockquote className="sf-wishlist-message">{state.message}</blockquote>
            ) : null}
            <ul className="wishlist-items sf-wishlist-shared-list" aria-label={text.sharedTitle}>
              {state.rows.map((row) => {
                const key = row.item.product_id;
                const name = row.product?.name ?? key;
                const price = row.product ? formatPrice(row.product, locale) : undefined;
                const resolved =
                  row.product !== undefined && row.unavailableReason === undefined
                    ? resolveVariant(row)
                    : null;
                const unavailable =
                  row.unavailableReason !== undefined || resolved?.variantId === null;
                const reason = row.unavailableReason ?? resolved?.reason;
                return (
                  <li key={key} className="sf-wishlist-shared-row">
                    {row.product?.image ? (
                      <img
                        src={preferRasterRendition(row.product.image)}
                        alt={row.product.imageAlt || name}
                        width={72}
                        height={72}
                      />
                    ) : null}
                    <div className="sf-wishlist-shared-info">
                      <strong>
                        {row.product ? (
                          <Link className="text-link" href={`/product/${row.product.slug}`}>
                            {name}
                          </Link>
                        ) : (
                          name
                        )}
                      </strong>
                      {price ? (
                        <span className="muted">{price}</span>
                      ) : (
                        <span className="muted">{text.detailsUnavailable}</span>
                      )}
                      {row.product?.status === "backorder" && !unavailable ? (
                        <span className="muted">{text.backorder}</span>
                      ) : null}
                      {unavailable ? (
                        <span className="form-error">{reasonText(reason)}</span>
                      ) : null}
                    </div>
                    {!unavailable && resolved?.variantId ? (
                      <form method="post" action="/cart/add">
                        <input type="hidden" name="product_id" value={resolved.variantId} />
                        <input type="hidden" name="quantity" value="1" />
                        <button
                          className="button"
                          type="submit"
                          aria-label={`${text.addToCart}: ${name}`}
                        >
                          {text.addToCart}
                        </button>
                      </form>
                    ) : null}
                  </li>
                );
              })}
            </ul>
            {availableRows(state.rows).length > 0 ? (
              <button
                className="button sf-wishlist-add-all"
                type="button"
                disabled={adding}
                onClick={() => void addAll(state.rows)}
              >
                {adding ? text.adding : text.addAll}
              </button>
            ) : null}
            {report ? (
              <div className="sf-wishlist-report" role="status">
                <p>
                  {fill(text.addedReport, { added: report.added, total: report.total })}
                </p>
                {report.skipped.length > 0 ? (
                  <ul>
                    {report.skipped.map((entry) => (
                      <li key={entry.label}>
                        {entry.label} — {entry.reason}
                      </li>
                    ))}
                  </ul>
                ) : null}
                {report.added > 0 ? (
                  <p>
                    <a className="text-link" href="/cart">
                      {text.openCart}
                    </a>
                  </p>
                ) : null}
              </div>
            ) : null}
          </>
        ) : null}
      </div>
    </div>
  );
}
