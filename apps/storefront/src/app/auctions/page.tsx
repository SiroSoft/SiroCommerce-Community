import type { Metadata } from "next";
import { AuctionList } from "@/plugins/product-auctions";
import { requestLocale } from "@/lib/request-locale";
import { getCopy } from "@/lib/i18n";

export async function generateMetadata(): Promise<Metadata> {
  const copy = getCopy(await requestLocale()).productAuctions;
  return { title: copy.pageTitle };
}

/** Open product auctions (siro/product-auctions). */
export default async function AuctionsPage() {
  const copy = getCopy(await requestLocale()).productAuctions;
  return (
    <section className="page-intro">
      <h1>{copy.title}</h1>
      <AuctionList />
    </section>
  );
}
