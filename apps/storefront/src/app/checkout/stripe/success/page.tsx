"use client";

import Link from "next/link";
import { Suspense, useEffect, useState } from "react";
import { useSearchParams } from "next/navigation";
import { InvoicePrint } from "@/components/purchase/InvoicePrint";
import type { FinancialDocuments } from "@/purchase/contracts";

function apiBase(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? "").replace(/\/+$/, "");
}

function ConfirmStripe() {
  const params = useSearchParams();
  const sessionId = params.get("session_id") ?? "";
  const [state, setState] = useState<"loading" | "ok" | "error">("loading");
  const [message, setStateMessage] = useState("Confirming your payment…");
  const [invoice, setInvoice] = useState<FinancialDocuments>();
  const [orderNumber, setOrderNumber] = useState("");

  useEffect(() => {
    if (!sessionId) {
      setState("error");
      setStateMessage("Stripe did not return a session id.");
      return;
    }
    let cancelled = false;
    void (async () => {
      try {
        const response = await fetch(`${apiBase()}/api/ext/siro/stripe-checkout/confirm`, {
          method: "POST",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "Idempotency-Key": `stripe-confirm-${crypto.randomUUID()}`,
            "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
            "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
            "X-Locale": process.env.NEXT_PUBLIC_STOREFRONT_LOCALE ?? "en",
            "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "USD",
          },
          body: JSON.stringify({ session_id: sessionId }),
        });
        if (!response.ok) throw new Error("confirm failed");
        const result = await response.json() as { data?: { order_id?: string; order_number?: string; guest_access_token?: string | null } };
        const confirmed = result.data ?? {};
        if (confirmed.order_number) setOrderNumber(confirmed.order_number);
        if (confirmed.order_id && confirmed.guest_access_token) {
          try {
            const docsResponse = await fetch(`${apiBase()}/api/orders/${encodeURIComponent(confirmed.order_id)}/financial-documents`, {
              headers: {
                Accept: "application/json",
                "X-Order-Token": confirmed.guest_access_token,
                "X-Store-Id": process.env.NEXT_PUBLIC_STOREFRONT_STORE_ID ?? "default",
                "X-Channel-Id": process.env.NEXT_PUBLIC_STOREFRONT_CHANNEL_ID ?? "web",
                "X-Locale": process.env.NEXT_PUBLIC_STOREFRONT_LOCALE ?? "en",
                "X-Currency": process.env.NEXT_PUBLIC_STOREFRONT_CURRENCY ?? "USD",
              },
            });
            if (docsResponse.ok) {
              const docsResult = await docsResponse.json() as { data?: FinancialDocuments };
              if (!cancelled && docsResult.data?.invoices?.length) setInvoice(docsResult.data);
            }
          } catch {
            // The payment is already confirmed; invoice access can be retried
            // from the guest order link without changing its payment state.
          }
        }
        if (!cancelled) {
          setState("ok");
          setStateMessage("Payment confirmed. Your order is now paid.");
        }
      } catch {
        if (!cancelled) {
          setState("error");
          setStateMessage("We could not confirm this payment yet. Please check your account before retrying.");
        }
      }
    })();
    return () => { cancelled = true; };
  }, [sessionId]);

  return (
    <section className="page-intro" aria-live="polite">
      <p className="eyebrow">Secure payment</p>
      <h1>{state === "loading" ? "Confirming payment" : state === "ok" ? "Payment confirmed" : "Payment not confirmed"}</h1>
      <p role="status">{message}</p>
      {orderNumber && <p>Order <strong>{orderNumber}</strong></p>}
      {invoice && <InvoicePrint documents={invoice} orderNumber={orderNumber} />}
      <p><Link className="button" href="/account">Open your account</Link></p>
      <p className="muted"><Link className="text-link" href="/">Back to the store</Link></p>
    </section>
  );
}

export default function StripeCheckoutSuccessPage() {
  return <Suspense fallback={<p className="muted">Loading payment status…</p>}><ConfirmStripe /></Suspense>;
}
