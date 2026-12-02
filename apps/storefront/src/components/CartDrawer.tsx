"use client";

import Link from "next/link";
import { useEffect, useId, useRef, useState } from "react";
import type { CartLineSnapshot } from "@/lib/cart-session";
import { formatMinor } from "@/lib/money";
import { useCopy, useLocale } from "@/lib/i18n-client";

export type CartDrawerLine = { lineId?: string; productId?: string; name: string; quantity: number; unitPriceMinor: number; lineTotalMinor?: number; currency?: string; slug?: string };

type CartOpenDetail = { line?: CartDrawerLine };
/** Display-cart shape returned by the same-origin /cart/snapshot + /cart/lines routes. */
type DisplayLine = { line_id?: string; product_id: string; slug: string; name: string; unit_price: { amount_minor: number; currency: string }; quantity: number; line_total: { amount_minor: number; currency: string } };
type DisplayCart = { lines: DisplayLine[]; subtotal: { amount_minor: number; currency: string } };
type CartPayload = { success?: boolean; data?: DisplayCart };

const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';

/**
 * The cart id/token live in httpOnly cookies, so the browser cannot call the
 * commerce API directly. Bag reads/writes go through the same-origin
 * /cart/snapshot + /cart/lines routes, which read the cookies server-side.
 */
async function snapshotRequest(path: string, init: RequestInit = {}): Promise<DisplayCart> {
  const response = await fetch(path, {
    ...init,
    headers: { Accept: "application/json", "Content-Type": "application/json", ...(init.headers ?? {}) },
    cache: "no-store",
  });
  const payload = (await response.json().catch(() => undefined)) as CartPayload | undefined;
  if (!response.ok || payload?.success !== true || !payload.data) throw new Error(`cart_request_failed_${response.status}`);
  return payload.data;
}

function lineIdentity(line: CartDrawerLine): string {
  return line.lineId ?? line.slug ?? line.name;
}

function sameLine(entry: CartDrawerLine, line: CartDrawerLine): boolean {
  if (entry.lineId && line.lineId) return entry.lineId === line.lineId;
  if (entry.slug && line.slug) return entry.slug === line.slug;
  return entry.name === line.name;
}

function mergeLine(lines: CartDrawerLine[], line: CartDrawerLine): CartDrawerLine[] {
  const index = lines.findIndex((entry) => sameLine(entry, line));
  if (index === -1) return [...lines, line];
  return lines.map((entry, position) => {
    if (position !== index) return entry;
    const quantity = entry.quantity + line.quantity;
    const unitPriceMinor = line.unitPriceMinor || entry.unitPriceMinor;
    // Optimistic quick-add lines carry no server total, so the merged total
    // is unit x quantity; a later refresh replaces it with the server total.
    return { ...entry, ...(line.lineId ? { lineId: line.lineId } : {}), ...(line.slug ? { slug: line.slug } : {}), quantity, unitPriceMinor, lineTotalMinor: quantity * unitPriceMinor, currency: line.currency ?? entry.currency };
  });
}

function snapshotLine(line: CartLineSnapshot, currency: string): CartDrawerLine {
  return { ...(line.lineId ? { lineId: line.lineId } : {}), productId: line.productId, name: line.name, quantity: line.quantity, unitPriceMinor: line.unitPriceMinor, lineTotalMinor: line.lineTotalMinor, currency, ...(line.slug ? { slug: line.slug } : {}) };
}

function displayLine(line: DisplayLine): CartDrawerLine {
  return {
    ...(line.line_id ? { lineId: line.line_id } : {}),
    productId: line.product_id,
    name: line.name,
    quantity: line.quantity,
    unitPriceMinor: line.unit_price.amount_minor,
    lineTotalMinor: line.line_total.amount_minor,
    currency: line.line_total.currency,
    ...(line.slug ? { slug: line.slug } : {}),
  };
}

export function CartDrawer({ initialLines = [], currency = "USD" }: { initialLines?: CartLineSnapshot[]; currency?: string }) {
  const copy = useCopy();
  const locale = useLocale();
  const [open, setOpen] = useState(false);
  const [lines, setLines] = useState<CartDrawerLine[]>(() => initialLines.map((line) => snapshotLine(line, currency)));
  const [subtotalMinor, setSubtotalMinor] = useState<number | undefined>(() =>
    initialLines.length > 0 ? initialLines.reduce((sum, line) => sum + line.lineTotalMinor, 0) : undefined,
  );
  const [busy, setBusy] = useState<string | undefined>();
  const [notice, setNotice] = useState("");
  const panelRef = useRef<HTMLElement | null>(null);
  const refreshControllerRef = useRef<AbortController | null>(null);
  const titleId = useId();

  function applyDisplayCart(data: DisplayCart): void {
    setLines(data.lines.map(displayLine));
    setSubtotalMinor(data.subtotal.amount_minor);
  }

  async function refreshCart() {
    // A newer refresh (or a mutation, see below) supersedes this one: abort
    // so a stale snapshot can never land after a fresher state and clobber
    // it. An aborted fetch rejects and is swallowed like any refresh miss.
    refreshControllerRef.current?.abort();
    const controller = new AbortController();
    refreshControllerRef.current = controller;
    try {
      applyDisplayCart(await snapshotRequest("/cart/snapshot", { method: "GET", signal: controller.signal }));
    } catch {
      return;
    }
  }

  /**
   * Resolve the server line id for a line that arrived optimistically (quick
   * add dispatches cart:open without a line id). Quantity is always computed
   * from the server quantity, never from the optimistic one, so a merged
   * optimistic qty can never overshoot the server qty.
   */
  async function resolveServerLine(line: CartDrawerLine): Promise<DisplayLine | undefined> {
    const snapshot = await snapshotRequest("/cart/snapshot", { method: "GET" });
    // The cart API currently returns an empty slug for lines, so the name is
    // the reliable key; a non-empty slug match wins when it is present.
    return snapshot.lines.find((entry) => (line.slug !== undefined && entry.slug !== "" && entry.slug === line.slug) || entry.name === line.name);
  }

  useEffect(() => {
    const onOpen = (event: Event) => {
      const detail = (event as CustomEvent<CartOpenDetail>).detail;
      if (detail?.line) {
        setLines((current) => mergeLine(current, detail.line as CartDrawerLine));
        // The merged line is optimistic (no server total yet), so the stored
        // server subtotal no longer matches the lines; recompute from lines
        // until the refresh below returns the fresh server snapshot.
        setSubtotalMinor(undefined);
      }
      setOpen(true);
      void refreshCart();
    };
    window.addEventListener("cart:open", onOpen);
    return () => window.removeEventListener("cart:open", onOpen);
  }, [currency]);

  useEffect(() => {
    if (!open) return;
    const previouslyFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const panel = panelRef.current;
    const focusables = () => Array.from(panel?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? []);
    const closeButton = panel?.querySelector<HTMLElement>("[data-drawer-close]");
    (closeButton ?? focusables()[0])?.focus();
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        setOpen(false);
        return;
      }
      if (event.key !== "Tab") return;
      const items = focusables();
      if (items.length === 0) return;
      const first = items[0]!;
      const last = items[items.length - 1]!;
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      } else if (!panel?.contains(document.activeElement)) {
        event.preventDefault();
        first.focus();
      }
    };
    document.addEventListener("keydown", onKeyDown);
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = previousOverflow;
      previouslyFocused?.focus();
    };
  }, [open]);

  async function changeQuantity(line: CartDrawerLine, delta: number) {
    const key = lineIdentity(line);
    if (busy === key) return;
    // A refresh started by cart:open may still be in flight; abort it so its
    // (pre-mutation) snapshot cannot land after the mutation below and wipe
    // the new quantity back to the old one.
    refreshControllerRef.current?.abort();
    setNotice("");
    setBusy(key);
    try {
      // Lines without a server id are optimistic only: never apply a local
      // increment and call it updated — the server never saw it, so the next
      // refresh would silently undo it (the Gift Wrapping ×1 report). Resolve
      // the server line first and PATCH that, computing the next quantity
      // from the server quantity.
      let lineId = line.lineId;
      let nextQuantity = line.quantity + delta;
      if (!lineId) {
        const serverLine = await resolveServerLine(line);
        if (!serverLine?.line_id) throw new Error("line_not_found");
        lineId = serverLine.line_id;
        nextQuantity = serverLine.quantity + delta;
      }
      if (nextQuantity < 1 || nextQuantity > 99) return;
      applyDisplayCart(await snapshotRequest(`/cart/lines/${encodeURIComponent(lineId)}`, { method: "PATCH", body: JSON.stringify({ qty: nextQuantity }) }));
      setNotice(copy.purchase.updatedBag);
    } catch {
      setNotice(copy.purchase.updateFailed);
    } finally {
      setBusy(undefined);
    }
  }

  async function removeLine(line: CartDrawerLine) {
    const key = lineIdentity(line);
    if (busy === key) return;
    refreshControllerRef.current?.abort();
    setNotice("");
    setBusy(key);
    try {
      // Same rule as changeQuantity: an optimistic line must be resolved to
      // its server id and deleted server-side, never just hidden locally.
      let lineId = line.lineId;
      if (!lineId) {
        const serverLine = await resolveServerLine(line);
        if (!serverLine?.line_id) throw new Error("line_not_found");
        lineId = serverLine.line_id;
      }
      applyDisplayCart(await snapshotRequest(`/cart/lines/${encodeURIComponent(lineId)}`, { method: "DELETE" }));
      setNotice(copy.purchase.removedFromBag);
    } catch {
      setNotice(copy.purchase.removeFailed);
    } finally {
      setBusy(undefined);
    }
  }

  if (!open) return null;

  const close = () => setOpen(false);
  const activeCurrency = lines[0]?.currency ?? currency;
  // Render the server subtotal/line totals; unit x qty is only the fallback
  // for optimistic quick-add lines that have no server total yet.
  const total = subtotalMinor ?? lines.reduce((sum, line) => sum + (line.lineTotalMinor ?? line.unitPriceMinor * line.quantity), 0);

  return <>
    <div className="sf-cart-drawer-overlay" onClick={close} aria-hidden="true" />
    <aside className="sf-cart-drawer" role="dialog" aria-modal="true" aria-labelledby={titleId} ref={panelRef}>
      <header className="sf-cart-drawer-head">
        <h2 id={titleId}>{copy.purchase.cartItems}</h2>
        <button className="sf-cart-drawer-close" type="button" onClick={close} aria-label={copy.purchase.closeCart} data-drawer-close>×</button>
      </header>
      {lines.length === 0 ? <div className="sf-cart-drawer-empty sf-shell-cart-empty">
        <p>{copy.purchase.cartEmpty}</p>
        <Link className="button" href="/search" onClick={close}>{copy.purchase.continueShopping}</Link>
      </div> : <ul className="sf-cart-lines">
        {lines.map((line) => {
          const key = lineIdentity(line);
          const lineTotal = line.lineTotalMinor ?? line.unitPriceMinor * line.quantity;
          const working = busy === key;
          return <li className="sf-cart-line" key={key}>
            <span className="sf-cart-line-name">{line.name}</span>
            <span className="sf-cart-line-qty">× {line.quantity}</span>
            <strong className="sf-cart-line-price">{formatMinor(lineTotal, line.currency ?? activeCurrency, locale)}</strong>
            <div className="sf-shell-cart-controls">
              <button className="sf-shell-cart-qty-button" type="button" aria-label={`${copy.purchase.decreaseLine}: ${line.name}`} onClick={() => void changeQuantity(line, -1)} disabled={working || line.quantity <= 1}>−</button>
              <button className="sf-shell-cart-qty-button" type="button" aria-label={`${copy.purchase.increaseLine}: ${line.name}`} onClick={() => void changeQuantity(line, 1)} disabled={working || line.quantity >= 99}>+</button>
              <button className="sf-shell-cart-remove" type="button" aria-label={`${copy.purchase.removeLine}: ${line.name}`} onClick={() => void removeLine(line)} disabled={working}>{working ? copy.purchase.updatingLine : copy.purchase.removeLine}</button>
            </div>
          </li>;
        })}
      </ul>}
      <p className="sf-cart-total"><span>{copy.purchase.subtotal}</span> <strong>{formatMinor(total, activeCurrency, locale)}</strong></p>
      {notice && <p className="sf-shell-cart-notice" role="status">{notice}</p>}
      <div className="sf-cart-drawer-actions"><Link className="button" href="/cart" onClick={close}>{copy.purchase.viewCart}</Link></div>
    </aside>
  </>;
}
