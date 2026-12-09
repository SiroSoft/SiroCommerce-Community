import type { Metadata } from "next";
import { MyAuctions } from "@/plugins/product-auctions";
import { requestLocale } from "@/lib/request-locale";
import { getCopy } from "@/lib/i18n";

export async function generateMetadata(): Promise<Metadata> {
  const copy = getCopy(await requestLocale()).productAuctions;
  return { title: copy.myAuctions };
}

/** Signed-in shopper's auctions, offers and notifications. */
export default function MyAuctionsPage() {
  return (
    <section className="page-intro">
      <MyAuctions />
    </section>
  );
}
