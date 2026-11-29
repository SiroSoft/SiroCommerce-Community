"use client";

import dynamic from "next/dynamic";
import type { SlotProps } from "@/slots";

/**
 * Code-split footer strip: `next/dynamic` with `ssr: false`, the same
 * pattern as core's `LazyRecentlyViewed` — the strip's JS is not in the
 * initial bundle and never blocks hydration of the hero. The inner
 * component renders null until after mount, so SSR-safety holds.
 */
const RecentlyViewedStrip = dynamic(
  () => import("./index").then((module) => module.RecentlyViewedStrip),
  { ssr: false },
);

export function LazyRecentlyViewedStrip(props: SlotProps) {
  return <RecentlyViewedStrip {...props} />;
}
