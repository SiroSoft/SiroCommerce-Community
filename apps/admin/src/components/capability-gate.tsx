"use client";

import { useAuthStore } from "@/store/auth.store";
import { canOperateMerchant, canUseRoute, type BackendCapability } from "@/modules/merchant/permissions";
import { PermissionState } from "@/modules/merchant/api-state";

export function CapabilityGate({ capability, children }: { capability: BackendCapability; children: React.ReactNode }) {
  const user = useAuthStore((state) => state.user);
  const isLoading = useAuthStore((state) => state.isLoading);
  // The access token is memory-only, so after a full reload `user` is null
  // until the refresh + me exchange completes. Rendering <PermissionState />
  // in that window flashes a false "read-only" banner to a real admin —
  // wait for auth to resolve instead of guessing. (Only the null-user
  // window waits: once a user is set, the decision is made on that user
  // immediately — a set user must never be held back by a stale loading
  // flag, which is also what the unit tests simulate.)
  if (!user && isLoading) return null;
  if (!canOperateMerchant(user, capability)) return <PermissionState />;
  return <>{children}</>;
}

export function RoleGate({ roles, children }: { roles: readonly string[]; children: React.ReactNode }) {
  const user = useAuthStore((state) => state.user);
  const isLoading = useAuthStore((state) => state.isLoading);
  // Same as CapabilityGate: never show the read-only banner while the
  // session is still being restored.
  if (!user && isLoading) return null;
  if (!canUseRoute(user, roles)) return <PermissionState />;
  return <>{children}</>;
}
