"use client";

import Link from "next/link";
import { ArrowRight } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Skeleton } from "@/components/ui/skeleton";
import { StatusBadge } from "@/components/status-badge";
import { useOrder, useOrderTransition } from "@/hooks/use-orders";
import { useAuth } from "@/hooks/use-auth";
import { toast } from "@/hooks/use-toast";
import { formatCurrency, formatDate, orderCurrency } from "@/lib/utils";
import { orderTransitions, transitionLabels } from "@/modules/merchant/contracts";
import { ApiState } from "@/modules/merchant/api-state";
import { canOperateMerchant } from "@/modules/merchant/permissions";
import type { OrderId } from "@/types/api-compat";

/**
 * Order quick preview (Woo-style eye icon on the list): the order's status,
 * customer, line items and totals without leaving the list. The next-step
 * status action inside reuses the same transition as the row quick action;
 * full editing stays on the order detail page.
 */
export function OrderQuickView({ orderId, open, onOpenChange, canOperate }: {
  orderId: OrderId | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  canOperate: boolean;
}) {
  const query = useOrder(orderId ?? ("" as OrderId));
  const order = query.data;
  const next = (order ? (orderTransitions[order.status ?? "pending"] ?? []).filter((status) => status !== "cancelled")[0] : undefined) as
    | import("@/types/api").components["schemas"]["Order"]["status"]
    | undefined;
  const transition = useOrderTransition(orderId ?? ("" as OrderId));
  const { user } = useAuth();
  const canTransition = canOperate && canOperateMerchant(user, "orders");

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-lg">
        <DialogHeader>
          <DialogTitle>{order ? `Order ${(order as { order_number?: string }).order_number || `#${order.id}`}` : "Order preview"}</DialogTitle>
          <DialogDescription>
            {order ? `${order.customer_email || order.user_name || "Customer unavailable"} • ${formatDate(order.created_at)}` : "Loading order…"}
          </DialogDescription>
        </DialogHeader>
        {query.isLoading ? (
          <div className="space-y-3" role="status">
            <span className="sr-only">Loading order</span>
            <Skeleton className="h-6 w-32" />
            <Skeleton className="h-24 w-full" />
            <Skeleton className="h-6 w-40" />
          </div>
        ) : query.isError || !order ? (
          <ApiState error={query.error} onRetry={() => query.refetch()} />
        ) : (
          <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-2">
              <StatusBadge status={order.status} />
              <span className="text-sm font-semibold">{formatCurrency(order.total ?? 0, orderCurrency(order as { currency?: string }))}</span>
            </div>
            {order.items?.length ? (
              <div className="divide-y rounded-md border">
                {order.items.map((item) => (
                  <div className="flex justify-between gap-4 px-3 py-2 text-sm" key={item.id ?? `${item.product_id}-${item.product_name}`}>
                    <span className="min-w-0">
                      <span className="block truncate font-medium">{item.product_name || `Product #${item.product_id}`}</span>
                      <span className="text-xs text-muted-foreground">Qty {item.quantity ?? 0}</span>
                    </span>
                    <span className="shrink-0">{formatCurrency(item.subtotal ?? item.unit_price ?? 0, orderCurrency(order as { currency?: string }))}</span>
                  </div>
                ))}
              </div>
            ) : (
              <p className="text-sm text-muted-foreground">No line items on this order.</p>
            )}
            <div className="flex flex-wrap items-center gap-2">
              {next && (
                <Button
                  size="sm"
                  disabled={!canTransition || transition.isPending}
                  onClick={() => transition.mutate(next, {
                    onSuccess: () => query.refetch(),
                    onError: () => toast({ title: "Order was not updated", description: `Could not move order ${(order as { order_number?: string }).order_number || `#${order.id}`} to ${next}.`, variant: "destructive" }),
                  })}
                >
                  {transition.isPending ? "Updating..." : transitionLabels[next] ?? next}
                </Button>
              )}
              <Button asChild size="sm" variant="outline">
                <Link href={`/orders/${(order as { order_id?: string }).order_id ?? order.id}`}>Open full order <ArrowRight className="ml-1 h-4 w-4" /></Link>
              </Button>
            </div>
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
