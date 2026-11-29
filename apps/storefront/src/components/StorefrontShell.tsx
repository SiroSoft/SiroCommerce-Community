"use client";

import type { ReactNode } from "react";
import { CartDrawer } from "@/components/CartDrawer";
import { CompareTray } from "@/components/CompareTray";

export function StorefrontShell({ children }: { children: ReactNode }) {
  return <>{children}<CartDrawer /><CompareTray /></>;
}
