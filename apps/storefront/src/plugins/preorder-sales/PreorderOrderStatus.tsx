"use client";

import { useEffect, useState } from "react";
import { useCopy } from "@/lib/i18n-client";
import { getCustomerAccessToken } from "@/services/customer";
import { extensionBase, readQueueRows, scopeHeaders, type PreorderQueueRow } from "./api";
import { PreorderQueueList, useSessionVersion } from "./PreorderMyAccount";

/**
 * Pre-order panel for the `order-status` slot (SPEC-pre-order §2.1).
 *
 * Reads `order` + `guest_token` from the URL (the storefront guest
 * order-link format) and calls the token-gated order-status endpoint.
 * Signed-in customers right after placing have no guest token in the URL —
 * the customer token is sent instead. Renders nothing when there is no
 * order id, no usable credential, or no preorder on the order (the core
 * order-result step already shows the order itself).
 */
export function PreorderOrderStatus({ locale }: { locale?: string }) {
  const copy = useCopy().preorder;
  const [rows, setRows] = useState<PreorderQueueRow[] | null>(null);
  // Same B-03 race as PreorderMyAccount: re-read the customer token when
  // the session changes, so signed-in customers landing on order-status
  // after a fresh load see their preorders.
  const sessionVersion = useSessionVersion();

  useEffect(() => {
    if (typeof window === "undefined") return;
    const params = new URLSearchParams(window.location.search);
    const orderId = (params.get("order") ?? params.get("order_id") ?? "").trim();
    const guestToken = (params.get("guest_token") ?? "").trim();
    const customerToken = getCustomerAccessToken();
    if (orderId === "" || (guestToken === "" && customerToken === "")) return;
    const controller = new AbortController();
    void (async () => {
      try {
        const query = new URLSearchParams({ order_id: orderId });
        if (guestToken !== "") query.set("guest_token", guestToken);
        const headers = scopeHeaders(locale);
        if (guestToken === "" && customerToken !== "") headers.Authorization = `Bearer ${customerToken}`;
        const response = await fetch(`${extensionBase()}/order-status?${query.toString()}`, {
          cache: "no-store",
          headers,
          signal: controller.signal,
        });
        if (!response.ok) throw new Error(`Order pre-orders request failed: ${response.status}`);
        setRows(readQueueRows(await response.json()));
      } catch {
        if (!controller.signal.aborted) setRows([]);
      }
    })();
    return () => controller.abort();
  }, [locale, sessionVersion]);

  if (rows === null || rows.length === 0) return null;

  return (
    <section className="preorder-order-status" aria-label={copy.orderTitle} data-testid="preorder-order-status">
      <h2>{copy.orderTitle}</h2>
      <PreorderQueueList rows={rows} />
    </section>
  );
}
