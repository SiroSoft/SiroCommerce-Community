"use client";

import dynamic from "next/dynamic";
import type { SlotProps } from "@/slots";

/**
 * Code-split wishlist sharing: `next/dynamic` with `ssr: false`, the
 * same pattern as the Recently Viewed strip and the compare tray — the
 * plugin JS is not in the initial bundle and never blocks hydration.
 * Both components render null until after mount, so SSR-safety holds.
 * The shared view reads `?wishlist-share=` from the URL on mount; the
 * panel fetches its state after mount (no render-blocking fetch).
 */
const WishlistSharePanel = dynamic(
  () => import("./index").then((module) => module.WishlistSharePanel),
  { ssr: false },
);

const WishlistSharedView = dynamic(
  () => import("./index").then((module) => module.WishlistSharedView),
  { ssr: false },
);

export function LazyWishlistSharePanel(props: SlotProps) {
  return <WishlistSharePanel {...props} />;
}

export function LazyWishlistSharedView(props: SlotProps) {
  return <WishlistSharedView {...props} />;
}
