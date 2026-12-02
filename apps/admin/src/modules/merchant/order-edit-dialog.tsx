"use client";

import { useEffect, useMemo, useState } from "react";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { formatMinor, fromMinor, toMinor } from "@/lib/utils";
import { useAdminOrder, useUpdateOrder } from "@/hooks/use-orders";
import type { OrderEditPatch } from "@/services/orders.service";
import type { OrderId } from "@/types/api-compat";

/**
 * D2 order edit dialog (pending orders only): line quantities (0 removes
 * the line), shipping / discount in major units, admin note, reason.
 * Totals are recomputed by the backend; the dialog shows the projected
 * subtotal from the edited quantities so the admin sees the effect before
 * saving. Tax is NOT recomputed — the dialog says so.
 */
interface OrderEditDialogProps {
  orderId: OrderId;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onSaved: () => void;
}

export function OrderEditDialog({ orderId, open, onOpenChange, onSaved }: OrderEditDialogProps) {
  const detail = useAdminOrder(open ? orderId : 0);
  const update = useUpdateOrder(orderId);
  const [quantities, setQuantities] = useState<Record<string, number>>({});
  const [shipping, setShipping] = useState("");
  const [discount, setDiscount] = useState("");
  const [note, setNote] = useState("");
  const [reason, setReason] = useState("");
  const [initialized, setInitialized] = useState(false);

  const data = detail.data;
  useEffect(() => {
    if (data && !initialized) {
      const next: Record<string, number> = {};
      for (const line of data.lines ?? []) next[line.id] = line.qty;
      setQuantities(next);
      setShipping(data.shipping_minor !== undefined ? String(fromMinor(data.shipping_minor, currency)) : "");
      setDiscount(data.discount_minor !== undefined ? String(fromMinor(data.discount_minor, currency)) : "");
      setNote(data.admin_note ?? "");
      setInitialized(true);
    }
  }, [data, initialized]);
  useEffect(() => {
    if (!open) setInitialized(false);
  }, [open ]);

  const currency = typeof window !== "undefined" ? localStorage.getItem("siro_currency") || "USD" : "USD";
  const lines = data?.lines ?? [];
  const projectedSubtotal = useMemo(
    () => lines.reduce((sum, line) => sum + (quantities[line.id] ?? line.qty) * line.unit_price_minor, 0),
    [lines, quantities],
  );
  const shippingMinor = shipping.trim() === "" ? undefined : toMinor(Number(shipping), currency);
  const discountMinor = discount.trim() === "" ? undefined : toMinor(Number(discount), currency);
  const discountError =
    discountMinor !== undefined && discountMinor > projectedSubtotal
      ? "Discount cannot exceed the order subtotal."
      : undefined;
  const hasChange = useMemo(() => {
    if (!data) return false;
    if (lines.some((line) => (quantities[line.id] ?? line.qty) !== line.qty)) return true;
    if (shippingMinor !== undefined && shippingMinor !== (data.shipping_minor ?? 0)) return true;
    if (discountMinor !== undefined && discountMinor !== (data.discount_minor ?? 0)) return true;
    if (note !== (data.admin_note ?? "")) return true;
    return false;
  }, [data, lines, quantities, shippingMinor, discountMinor, note]);

  const apply = () => {
    if (!data || !hasChange || discountError || update.isPending) return;
    const patch: OrderEditPatch = {};
    const changedLines = lines
      .filter((line) => (quantities[line.id] ?? line.qty) !== line.qty)
      .map((line) => ({ id: line.id, qty: quantities[line.id] ?? line.qty }));
    if (changedLines.length > 0) patch.lines = changedLines;
    if (shippingMinor !== undefined && shippingMinor !== (data.shipping_minor ?? 0)) patch.shipping_minor = shippingMinor;
    if (discountMinor !== undefined && discountMinor !== (data.discount_minor ?? 0)) patch.discount_minor = discountMinor;
    if (note !== (data.admin_note ?? "")) patch.admin_note = note;
    if (reason.trim() !== "") patch.reason = reason.trim();
    update.mutate(patch, { onSuccess: () => { onOpenChange(false); onSaved(); } });
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-[calc(100%-2rem)] sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>Edit order #{String(orderId)}</DialogTitle>
          <DialogDescription>
            Pending orders only. Line quantities, shipping and discount are edited here; totals are recomputed by the
            server. Tax is not recomputed.
          </DialogDescription>
        </DialogHeader>
        {detail.isLoading && <p className="text-sm text-muted-foreground">Loading order…</p>}
        {detail.isError && <p role="alert" className="text-sm text-destructive">Could not load the order for editing.</p>}
        {data && (
          <div className="space-y-4">
            <div className="divide-y rounded-md border">
              {lines.map((line) => {
                const qty = quantities[line.id] ?? line.qty;
                return (
                  <div key={line.id} className="flex items-center justify-between gap-3 px-3 py-2">
                    <div className="min-w-0">
                      <p className="truncate font-medium">{line.name || line.sku || line.id}</p>
                      <p className="text-sm text-muted-foreground">{formatMinor(line.unit_price_minor, currency)} each</p>
                    </div>
                    <div className="flex shrink-0 items-center gap-1">
                      <Button size="sm" variant="outline" aria-label={`Decrease quantity of ${line.name ?? line.sku ?? ""}`} disabled={qty <= 0 || update.isPending} onClick={() => setQuantities((prev) => ({ ...prev, [line.id]: Math.max(0, qty - 1) }))}>−</Button>
                      <span className="w-8 text-center text-sm" aria-label={`Quantity of ${line.name ?? line.sku ?? ""}`}>{qty}</span>
                      <Button size="sm" variant="outline" aria-label={`Increase quantity of ${line.name ?? line.sku ?? ""}`} disabled={update.isPending} onClick={() => setQuantities((prev) => ({ ...prev, [line.id]: qty + 1 }))}>+</Button>
                      <Button size="sm" variant="ghost" disabled={qty === 0 || update.isPending} onClick={() => setQuantities((prev) => ({ ...prev, [line.id]: 0 }))}>Remove</Button>
                    </div>
                  </div>
                );
              })}
            </div>
            <p className="text-sm">Projected subtotal: <strong>{formatMinor(projectedSubtotal, currency)}</strong> (tax {formatMinor(data.tax_minor ?? 0, currency)} is recomputed server-side from the order's tax evidence)</p>
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="grid gap-1.5">
                <Label htmlFor="order-edit-shipping">Shipping ({currency})</Label>
                <Input id="order-edit-shipping" type="number" min="0" step="0.01" value={shipping} onChange={(event) => setShipping(event.target.value)} />
              </div>
              <div className="grid gap-1.5">
                <Label htmlFor="order-edit-discount">Discount ({currency})</Label>
                <Input id="order-edit-discount" type="number" min="0" step="0.01" value={discount} onChange={(event) => setDiscount(event.target.value)} />
              </div>
            </div>
            {discountError && (
              <p role="alert" className="text-sm text-destructive">{discountError}</p>
            )}
            <div className="grid gap-1.5">
              <Label htmlFor="order-edit-note">Admin note</Label>
              <Input id="order-edit-note" value={note} maxLength={2000} onChange={(event) => setNote(event.target.value)} placeholder="Internal note — not shown to the customer" />
            </div>
            <div className="grid gap-1.5">
              <Label htmlFor="order-edit-reason">Reason for the edit</Label>
              <Input id="order-edit-reason" value={reason} onChange={(event) => setReason(event.target.value)} placeholder="Shown on the order timeline" />
            </div>
            {update.isError && (
              <p role="alert" className="text-sm text-destructive">The order was not updated. Check the values and try again.</p>
            )}
          </div>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={update.isPending}>Cancel</Button>
          <Button onClick={apply} disabled={!hasChange || !!discountError || update.isPending || detail.isLoading}>
            {update.isPending ? "Saving…" : "Save changes"}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
