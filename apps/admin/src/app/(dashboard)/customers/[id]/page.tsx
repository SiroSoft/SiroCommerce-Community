"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import { ArrowLeft } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { PageHeader } from "@/components/page-header";
import { Skeleton } from "@/components/ui/skeleton";
import { ErrorState } from "@/components/error-state";
import { CapabilityGate } from "@/components/capability-gate";
import { useAssignCustomerGroup, useCustomer, useCustomerGroups, useImpersonateCustomer } from "@/hooks/use-customers";

/**
 * F1 customer detail (shopper, not staff user): group assignment is the
 * pricing lever — the group a shopper is in decides their prices at checkout.
 * The "Login as customer" (impersonation, F3) button lives here too.
 */
function CustomerDetail({ id }: { id: string }) {
  const { data: customer, isLoading, isError, refetch } = useCustomer(id);
  const { data: groups } = useCustomerGroups();
  const assignMutation = useAssignCustomerGroup();
  const impersonateMutation = useImpersonateCustomer();
  const [selectedGroup, setSelectedGroup] = useState<string | null>(null);

  if (isLoading) {
    return (
      <div className="space-y-4" role="status" aria-label="Loading customer">
        <Skeleton className="h-10 w-64" />
        <Skeleton className="h-64 w-full" />
      </div>
    );
  }

  if (isError || !customer) {
    return <ErrorState message="Customer not found." onRetry={() => refetch()} />;
  }

  const currentGroupId = selectedGroup ?? customer.group_id ?? "";
  const activeGroups = (groups ?? []).filter((group) => group.state === "active");

  return (
    <div className="space-y-6">
      <div>
        <Link href="/customers" className="inline-flex items-center gap-1 text-sm text-muted-foreground hover:underline">
          <ArrowLeft className="h-4 w-4" /> Back to customers
        </Link>
        <PageHeader title={customer.name || customer.email} description={customer.email} />
      </div>
      <Card>
        <CardHeader>
          <CardTitle>Details</CardTitle>
          <CardDescription>Shopper account — group membership decides pricing at checkout.</CardDescription>
        </CardHeader>
        <CardContent className="space-y-3 text-sm">
          <p><span className="font-medium">Email:</span> {customer.email}</p>
          {customer.phone ? <p><span className="font-medium">Phone:</span> {customer.phone}</p> : null}
          {customer.created_at ? <p><span className="font-medium">Registered:</span> {String(customer.created_at).slice(0, 10)}</p> : null}
          <div className="flex flex-wrap items-end gap-3 pt-2">
            <div className="space-y-1">
              <label htmlFor="customer-group" className="text-sm font-medium">Customer group</label>
              <select
                id="customer-group"
                className="h-10 rounded-md border bg-background px-3"
                value={currentGroupId}
                onChange={(event) => setSelectedGroup(event.target.value)}
              >
                <option value="">No group</option>
                {activeGroups.map((group) => (
                  <option key={group.id} value={group.id}>{group.name}</option>
                ))}
                {customer.group && customer.group.state !== "active" ? (
                  <option value={customer.group.id}>{customer.group.name} (archived)</option>
                ) : null}
              </select>
            </div>
            <Button
              disabled={assignMutation.isPending || currentGroupId === (customer.group_id ?? "")}
              onClick={() => assignMutation.mutate({ id: customer.id, groupId: currentGroupId || null })}
            >
              Save group
            </Button>
          </div>
          {customer.group?.state === "archived" ? (
            <p role="alert" className="text-sm text-amber-600">
              This customer is in an archived group. Pick a different group to move them — archived groups cannot be assigned.
            </p>
          ) : null}
        </CardContent>
      </Card>
      <Card>
        <CardHeader>
          <CardTitle>Support</CardTitle>
          <CardDescription>See the store exactly as this shopper sees it.</CardDescription>
        </CardHeader>
        <CardContent className="space-y-2 text-sm">
          <p className="text-muted-foreground">
            Opens the storefront in a new tab signed in as this customer. One-time link, expires in 15 minutes.
            While impersonating, the shopper cannot change their password.
          </p>
          <Button
            variant="outline"
            disabled={impersonateMutation.isPending}
            onClick={() => impersonateMutation.mutate(customer.id)}
          >
            Login as customer
          </Button>
        </CardContent>
      </Card>
    </div>
  );
}

export default function CustomerDetailPage() {
  const params = useParams();
  const id = Array.isArray(params.id) ? params.id[0] : (params.id as string);

  return (
    <CapabilityGate capability="users">
      <CustomerDetail id={id} />
    </CapabilityGate>
  );
}
