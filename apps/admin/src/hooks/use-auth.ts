"use client";

import { useRef } from "react";
import { useRouter } from "next/navigation";
import { useMutation, useQuery } from "@tanstack/react-query";
import { authService } from "@/services/auth.service";
import { useAuthStore } from "@/store/auth.store";
import type { components } from "@/types/api";
import { scopedQueryKey } from "@/services/query-keys";

export function useAuth() {
  const router = useRouter();
  const { user, isAuthenticated, isLoading, login: storeLogin, logout: storeLogout, setLoading } =
    useAuthStore();
  const authGeneration = useRef(0);

  const loginMutation = useMutation({
    mutationFn: ({ data }: { data: components["schemas"]["LoginRequest"] & { code?: string }; generation: number }) => authService.login(data),
    onSuccess: (res, variables) => {
       if (variables.generation !== authGeneration.current) return;
      const payload = res.data;
      if (!payload?.user || !payload?.token || !payload?.refresh_token) {
        const toastEvent = new CustomEvent("app:toast", {
          detail: { title: "Login Error", description: "Invalid server response. Please try again.", variant: "destructive" },
        });
        if (typeof window !== "undefined") window.dispatchEvent(toastEvent);
        return;
      }
       if (storeLogin(payload.user, payload.token, payload.refresh_token)) router.push("/");
    },
  });

  const sessionQuery = useQuery({
    queryKey: scopedQueryKey("auth", "session"),
    queryFn: async () => {
      setLoading(true);
      try {
        const userData = await authService.me();
        // A logout during the in-flight session check must not be undone
        // when the stale response lands.
        if (useAuthStore.getState().isAuthenticated) useAuthStore.getState().setUser(userData ?? null);
        return userData;
      } catch (error) {
        // Only an authentication failure means the session is dead. Rate
        // limits, outages, or validation errors must not wipe a valid login.
        const status = (error as { status?: unknown })?.status;
        if (status === 401) useAuthStore.getState().logout();
        return null;
      } finally {
        setLoading(false);
      }
    },
    enabled: isAuthenticated,
    retry: false,
    staleTime: 0,
    refetchOnMount: true,
  });

  return {
    user,
    isAuthenticated,
    isLoading: isLoading || sessionQuery.isLoading,
    login: (data: components["schemas"]["LoginRequest"] & { code?: string }) => {
      const generation = ++authGeneration.current;
      loginMutation.mutate({ data, generation });
    },
    loginError: loginMutation.error,
    isLoginPending: loginMutation.isPending,
    // Local sign-out must not wait on the server round-trip: on a slow API
    // the operator clicked Logout and stayed signed in for tens of seconds.
    // Clear locally and navigate immediately; revoke server-side in the
    // background (access token is captured before storage is cleared).
    logout: () => {
      const generation = ++authGeneration.current;
      void authService.logout().catch(() => undefined);
      if (generation === authGeneration.current) {
        storeLogout();
        router.push("/login");
      }
    },
    refetchSession: sessionQuery.refetch,
  };
}
