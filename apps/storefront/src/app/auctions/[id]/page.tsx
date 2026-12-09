import type { Metadata } from "next";
import { AuctionDetail } from "@/plugins/product-auctions";
import { requestLocale } from "@/lib/request-locale";
import { getCopy } from "@/lib/i18n";

export async function generateMetadata(): Promise<Metadata> {
  const copy = getCopy(await requestLocale()).productAuctions;
  return { title: copy.pageTitle };
}

/** One auction with countdown, bid form and masked history. */
export default async function AuctionPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = await params;
  return (
    <section className="page-intro">
      <AuctionDetail id={decodeURIComponent(id)} />
    </section>
  );
}
