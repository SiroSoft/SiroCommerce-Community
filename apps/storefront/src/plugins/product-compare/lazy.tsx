"use client";

import dynamic from "next/dynamic";
import type { SlotProps } from "@/slots";

/**
 * Code-split compare tray: `next/dynamic` with `ssr: false`, the same
 * pattern as the Recently Viewed strip — the tray's JS is not in the
 * initial bundle and never blocks hydration of the hero. The inner
 * component renders null until after mount, so SSR-safety holds. The
 * modal itself is a second dynamic `import()` inside the tray, loaded
 * only on first open.
 */
const CompareTray = dynamic(
  () => import("./index").then((module) => module.CompareTray),
  { ssr: false },
);

export function LazyCompareTray(props: SlotProps) {
  return <CompareTray {...props} />;
}
