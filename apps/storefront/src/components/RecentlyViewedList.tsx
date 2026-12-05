"use client";

import Link from "next/link";
import { formatMinor } from "@/lib/money";
import { useCopy, useLocale } from "@/lib/i18n-client";
import type { RecentlyViewedProduct } from "@/lib/recently-viewed";
import { preferRasterRendition } from "@/lib/product-image";

export type RecentlyViewedListProps = {
  /** Products to render, most-recent first. The list records nothing. */
  items: RecentlyViewedProduct[];
  /** When provided, renders the per-shopper "Clear" control in the heading row. */
  onClear?: () => void;
};

/**
 * Presentational recents strip: renders the given products and records
 * nothing. Used by the PDP recording wrapper (`RecentlyViewed`) and by the
 * `siro/recently-viewed` footer strip (C9 lane), which reads history via
 * core's `readRecentlyViewedProducts()` and must never record a view.
 */
export function RecentlyViewedList({ items, onClear }: RecentlyViewedListProps) {
  const locale = useLocale();
  const copy = useCopy().recommendation;
  const heading = ({ vi: "Đã xem gần đây", en: "Recently viewed" } as Record<string, string>)[locale] ?? copy.recentBrowsing;
  const clearLabel = copy.clear;

  if (items.length === 0) return null;

  return <section className="sf-recent" aria-labelledby="sf-recent-title">
    <div className="section-heading sf-recent-heading">
      <div>
        <p className="eyebrow">{heading}</p>
        <h2 id="sf-recent-title">{heading}</h2>
      </div>
      {onClear ? <button type="button" className="sf-recent-clear" onClick={onClear}>{clearLabel}</button> : null}
    </div>
    <ul className="sf-recent-list">
      {items.map((item) => <li className="sf-recent-card" key={item.slug}>
        <Link className="sf-recent-link" href={`/product/${encodeURIComponent(item.slug)}`}>
          <img className="sf-recent-image" src={item.image ? preferRasterRendition(item.image) : "/placeholder-product.svg"} alt={item.imageAlt || item.name} loading="lazy" decoding="async" width="160" height="200" />
          <span className="sf-recent-name">{item.name}</span>
          <span className="sf-recent-price">{formatMinor(item.priceMinor, item.currency, locale)}</span>
        </Link>
      </li>)}
    </ul>
  </section>;
}
