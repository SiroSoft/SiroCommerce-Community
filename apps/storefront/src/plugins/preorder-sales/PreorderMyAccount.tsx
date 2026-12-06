"use client";

import { useEffect, useState } from "react";
import { fill } from "@/lib/i18n";
import { useCopy } from "@/lib/i18n-client";
import { hasStoredSession } from "@/lib/session-hint";
import { getCustomerAccessToken } from "@/services/customer";
import { expectedDateLabel, extensionBase, readQueueRows, scopeHeaders, type PreorderQueueRow } from "./api";

/**
 * Bumps whenever the customer session changes (sign-in / sign-out).
 * Loyalty-points pattern (SPEC-pre-order §2.1, B-03): the token lives in
 * module memory and changes on sign-in/out without a reload, and a reload
 * restores the session asynchronously WITHOUT dispatching the event
 * (usePurchaseFlow's mount restore calls loadSession directly) — so a
 * stored session gets a fallback re-check after the restore window. Without
 * this, the panel reads the token once on mount, before the restore
 * completes, and renders nothing forever.
 */
export function useSessionVersion(): number {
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

/** Shared queue-row rendering for the my-account and order-status slots. */
export function PreorderQueueList({ rows }: { rows: PreorderQueueRow[] }) {
  const copy = useCopy().preorder;
  return (
    <ul className="preorder-list">
      {rows.map((row) => (
        <li key={row.id} className="preorder-list__item" data-testid="preorder-list-item">
          <span>
            {fill(copy.queueLine, {
              product: row.product !== "" ? row.product : row.variant_id,
              order: row.order_number !== "" ? row.order_number : row.order_id,
            })}
          </span>
          <span className="muted">
            {fill(copy.queueMeta, {
              state: row.state,
              date: expectedDateLabel(row.expected_date_current === "" ? null : row.expected_date_current, copy.toBeConfirmed),
            })}
            {row.queue_position !== "" ? fill(copy.queuePosition, { position: row.queue_position }) : ""}
          </span>
        </li>
      ))}
    </ul>
  );
}

/**
 * "My pre-orders" for the `my-account` slot (SPEC-pre-order §2.1).
 *
 * Signed-in customers only: the customer access token lives in memory
 * (`@/services/customer`); without it the slot renders nothing. The list
 * shows the live expected date (never the snapshot) and the FIFO queue
 * position per preorder.
 */
export function PreorderMyAccount({ locale }: { locale?: string }) {
  const copy = useCopy().preorder;
  const [rows, setRows] = useState<PreorderQueueRow[] | null>(null);
  // Re-read the token whenever the session changes (B-03): a mount-time
  // read alone misses the async session restore and the in-page sign-in.
  const sessionVersion = useSessionVersion();

  useEffect(() => {
    const token = getCustomerAccessToken();
    if (token === "") return;
    const controller = new AbortController();
    void (async () => {
      try {
        const response = await fetch(`${extensionBase()}/my-preorders`, {
          cache: "no-store",
          headers: { ...scopeHeaders(locale), Authorization: `Bearer ${token}` },
          signal: controller.signal,
        });
        if (!response.ok) throw new Error(`My pre-orders request failed: ${response.status}`);
        setRows(readQueueRows(await response.json()));
      } catch {
        if (!controller.signal.aborted) setRows([]);
      }
    })();
    return () => controller.abort();
  }, [locale, sessionVersion]);

  if (rows === null) return null;

  return (
    <section className="preorder-account" aria-label={copy.myAria} data-testid="preorder-my-account">
      <h2>{copy.myTitle}</h2>
      {rows.length === 0 ? (
        <p className="muted">{copy.empty}</p>
      ) : (
        <PreorderQueueList rows={rows} />
      )}
    </section>
  );
}
