"use client";

import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { gdprRequestsService, type GdprSettings } from "@/services/gdpr-requests.service";
import { toast } from "@/hooks/use-toast";
import { isRetryableQueryError, reconcileMutationError, retryDelay } from "@/services/api-errors";
import { scopedQueryKey } from "@/services/query-keys";

const KEY = "gdpr-requests";

export function useGdprOverview() {
  return useQuery({
    queryKey: scopedQueryKey(KEY, "overview"),
    queryFn: () => gdprRequestsService.overview(),
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useGdprRequests() {
  return useQuery({
    queryKey: scopedQueryKey(KEY, "list"),
    queryFn: () => gdprRequestsService.list(),
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useGdprRequest(id: string) {
  return useQuery({
    queryKey: scopedQueryKey(KEY, id),
    queryFn: () => gdprRequestsService.get(id),
    enabled: !!id,
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useGdprDirect() {
  return useQuery({
    queryKey: scopedQueryKey(KEY, "direct"),
    queryFn: () => gdprRequestsService.direct(),
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useGdprSettings() {
  return useQuery({
    queryKey: scopedQueryKey(KEY, "settings"),
    queryFn: () => gdprRequestsService.settings(),
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useGdprDryRun(id: string, enabled: boolean) {
  return useQuery({
    queryKey: scopedQueryKey(KEY, ["dry-run", id]),
    queryFn: () => gdprRequestsService.dryRun(id),
    enabled: !!id && enabled,
    retry: isRetryableQueryError,
    retryDelay,
  });
}

function useGdprAction(
  label: string,
  fn: (id: string, arg: string) => Promise<unknown>,
) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, arg }: { id: string; arg: string }) => fn(id, arg),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: [KEY] });
      toast({ title: label, description: `GDPR request ${label.toLowerCase()}.` });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, KEY, error);
      toast({ title: "Error", description: `Failed to ${label.toLowerCase()} the request.`, variant: "destructive" });
    },
  });
}

export function useGdprApprove() {
  return useGdprAction("Approved", (id) => gdprRequestsService.approve(id));
}

export function useGdprReject() {
  return useGdprAction("Rejected", (id, reason) => gdprRequestsService.reject(id, reason));
}

export function useGdprBlock() {
  return useGdprAction("Blocked", (id, note) => gdprRequestsService.block(id, note));
}

export function useGdprClose() {
  return useGdprAction("Closed", (id) => gdprRequestsService.close(id));
}

export function useGdprFulfil() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: ({ id, dryRunConfirmed }: { id: string; dryRunConfirmed: boolean }) =>
      gdprRequestsService.fulfil(id, dryRunConfirmed),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: [KEY] });
      toast({ title: "Fulfilled", description: "GDPR request fulfilled." });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, KEY, error);
      toast({ title: "Error", description: "Failed to fulfil the request. Erasure needs a confirmed dry-run.", variant: "destructive" });
    },
  });
}

export function useGdprUpdateSettings() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: (input: Partial<GdprSettings>) => gdprRequestsService.updateSettings(input),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: [KEY] });
      toast({ title: "Settings saved", description: "GDPR request settings have been updated." });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, KEY, error);
      toast({ title: "Error", description: "Failed to save settings.", variant: "destructive" });
    },
  });
}
