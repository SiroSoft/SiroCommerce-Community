"use client";

import dynamic from "next/dynamic";
import { useCopy } from "@/lib/i18n-client";

function Skeleton() {
  const label = useCopy().product.boughtTogether;
  return <section className="section" aria-busy="true" aria-label={label}>
    <div className="section-heading" aria-hidden="true"><div><div className="skeleton skeleton-title" /><div className="skeleton skeleton-copy" /></div></div>
    <div className="product-grid" aria-hidden="true"><div className="skeleton" /><div className="skeleton" /><div className="skeleton" /><div className="skeleton" /></div>
    <p className="sr-only" role="status">{label}</p>
  </section>;
}

export function ProductFbtSkeleton() {
  return <Skeleton />;
}

const ProductFbt = dynamic(
  () => import("../ProductFbt").then((module) => module.ProductFbt),
  // No loading skeleton: the block is below the fold and only fetches when
  // scrolled near (IntersectionObserver in ProductFbt). A load-time skeleton
  // would collapse to nothing on mount and shift the layout (CLS).
  { ssr: false, loading: () => null },
);

export function LazyProductFbt({ variantIds }: { variantIds: string[] }) {
  return <ProductFbt variantIds={variantIds} />;
}
