"use client";

import { useEffect, useState, type ReactNode } from "react";
import { hasStoredSession } from "@/lib/session-hint";

/**
 * Audit P1-6: the account page stacked every account section (orders,
 * subscriptions, messages, engagement, privacy, plugin slots) for signed-out
 * shoppers, under the sign-in form. Account-only sections render only when
 * this browser holds a session; login/logout dispatch siro:session-updated
 * (and storage events cover other tabs), so the gate follows auth changes
 * without a reload. Until the first client check, render the fallback so
 * SSR never flashes account sections at a guest.
 */
export function AccountGate({ children, fallback = null }: { children: ReactNode; fallback?: ReactNode }) {
  const [authenticated, setAuthenticated] = useState<boolean | null>(null);
  useEffect(() => {
    const sync = () => setAuthenticated(hasStoredSession());
    sync();
    window.addEventListener("siro:session-updated", sync);
    window.addEventListener("storage", sync);
    return () => {
      window.removeEventListener("siro:session-updated", sync);
      window.removeEventListener("storage", sync);
    };
  }, []);
  return <>{authenticated ? children : fallback}</>;
}
