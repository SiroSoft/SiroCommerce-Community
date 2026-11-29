"use client";

import { useEffect, useState } from "react";
import { RecentlyViewedList } from "@/components/RecentlyViewedList";
import { rememberRecentlyViewedProduct, type RecentlyViewedProduct } from "@/lib/recently-viewed";

/**
 * PDP recording wrapper: records the viewed product on mount (same storage
 * key, same behavior as before the RV-17 split) and renders the
 * presentational `RecentlyViewedList`, excluding the current product.
 * Import this only where a view must be recorded (the PDP). Everywhere else
 * (e.g. the `siro/recently-viewed` footer strip) import `RecentlyViewedList`
 * directly so no bogus view is recorded.
 */
export function RecentlyViewed({ product }: { product: RecentlyViewedProduct }) {
  const [items, setItems] = useState<RecentlyViewedProduct[] | null>(null);

  useEffect(() => {
    const stored = rememberRecentlyViewedProduct(product);
    setItems(stored.filter((item) => item.slug !== product.slug));
  }, [product.slug, product.name, product.image, product.imageAlt, product.priceMinor, product.currency]);

  if (items === null) return null;

  return <RecentlyViewedList items={items} />;
}
