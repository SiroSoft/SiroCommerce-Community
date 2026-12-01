"use client";

import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { customersService } from "@/services/customers.service";
import { toast } from "@/hooks/use-toast";
import { isRetryableQueryError, reconcileMutationError, retryDelay } from "@/services/api-errors";
import { scopedQueryKey } from "@/services/query-keys";

export function useCustomers(params?: Record<string, unknown>) {
  const query = useQuery({
    queryKey: scopedQueryKey("customers", params),
    queryFn: () => customersService.list(params),
    retry: isRetryableQueryError,
    retryDelay,
  });

  return {
    customers: Array.isArray(query.data?.data) ? query.data.data : [],
    meta: query.data?.meta,
    isLoading: query.isLoading,
    isError: query.isError,
    error: query.error,
    refetch: query.refetch,
  };
}

export function useCustomer(id: string) {
  return useQuery({
    queryKey: scopedQueryKey("customers", id),
    queryFn: () => customersService.get(id),
    enabled: !!id,
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useCustomerGroups(state?: string) {
  return useQuery({
    queryKey: scopedQueryKey("customer-groups", state ?? "all"),
    queryFn: () => customersService.listGroups(state),
    retry: isRetryableQueryError,
    retryDelay,
  });
}

export function useCreateCustomerGroup() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (input: { code: string; name: string }) => customersService.createGroup(input),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["customer-groups"] });
      toast({ title: "Group created", description: "Customer group has been created." });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, "customer-groups", error);
      toast({ title: "Error", description: "Failed to create group. The code may already exist.", variant: "destructive" });
    },
  });
}

export function useUpdateCustomerGroup() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ id, input }: { id: string; input: { name?: string; state?: string } }) =>
      customersService.updateGroup(id, input),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["customer-groups"] });
      toast({ title: "Group updated", description: "Customer group has been updated." });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, "customer-groups", error);
      toast({ title: "Error", description: "Failed to update group.", variant: "destructive" });
    },
  });
}

export function useArchiveCustomerGroup() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (id: string) => customersService.archiveGroup(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["customer-groups"] });
      toast({ title: "Group archived", description: "Archived groups can no longer be assigned to customers." });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, "customer-groups", error);
      toast({ title: "Error", description: "Failed to archive group.", variant: "destructive" });
    },
  });
}

export function useAssignCustomerGroup() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: ({ id, groupId }: { id: string; groupId: string | null }) =>
      customersService.assignGroup(id, groupId),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["customers"] });
      toast({ title: "Group assigned", description: "Customer group has been updated." });
    },
    onError: (error) => {
      reconcileMutationError(queryClient, "customers", error);
      toast({ title: "Error", description: "Failed to assign group. Archived groups cannot be assigned.", variant: "destructive" });
    },
  });
}

// Same storefront base URL as the header and CMS pages list.
const STOREFRONT_URL = (process.env.NEXT_PUBLIC_STOREFRONT_URL || "https://ecommerce.sirophp.com").replace(/\/+$/, "");

/**
 * F3 "Login as customer": issues a one-time impersonation token and opens
 * the storefront signed in as that shopper (new tab — the admin session in
 * this tab is untouched). The token is single-use and expires in 15 minutes.
 */
export function useImpersonateCustomer() {
  return useMutation({
    mutationFn: (id: string) => customersService.impersonate(id),
    onSuccess: (issued) => {
      const url = `${STOREFRONT_URL}/account?impersonate=${encodeURIComponent(issued.token)}`;
      window.open(url, "_blank", "noopener,noreferrer");
      toast({ title: "Opening storefront as customer", description: "The one-time sign-in link expires in 15 minutes." });
    },
    onError: () => {
      toast({ title: "Error", description: "Failed to start impersonation.", variant: "destructive" });
    },
  });
}
