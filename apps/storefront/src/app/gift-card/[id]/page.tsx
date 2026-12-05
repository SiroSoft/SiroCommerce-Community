import type { Metadata } from "next";
import { Suspense } from "react";
import { GiftCardPrintablePage } from "@/plugins/gift-cards-pro/GiftCardPrintablePage";

export const metadata: Metadata = {
  title: "Gift card",
  description: "View and print a gift card.",
  robots: { index: false, follow: false },
};

/**
 * Printable gift card (SPEC §3.2.3, Pro). Public token link from the
 * delivery email / my-account: `/gift-card/<gift_order_id>?token=<sha256>`.
 * The token is verified server-side by the Pro endpoint; a wrong or
 * revoked token renders a not-found state with no code. Printable via
 * browser print (print stylesheet hides the chrome, no PDF in v1).
 */
export default function GiftCardPage() {
  return (
    <Suspense fallback={<section className="page-intro loading-state" aria-busy="true"><p className="muted">Loading gift card…</p><div className="skeleton skeleton-title" aria-hidden="true" /><div className="skeleton skeleton-copy" aria-hidden="true" /></section>}>
      <GiftCardPrintablePage />
    </Suspense>
  );
}
