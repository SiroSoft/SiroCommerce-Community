"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { FileText, PackageCheck, RotateCcw } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { useRefundOrder, useRefundRemaining, useRefundToCredit } from "@/hooks/use-orders";
import api from "@/services/api";
import { idempotencyKey } from "@/services/merchant.service";
import { merchantService } from "@/services/merchant.service";
import type { components } from "@/types/api";
import type { OrderId } from "@/types/api-compat";

type Order = components["schemas"]["Order"];
type Tab = "invoice" | "fulfillment" | "refund";

export function OrderActionDrawer({
  order,
  paymentId,
  open,
  onOpenChange,
  canOperate,
  canRefund,
  onChanged,
}: {
  order: Order;
  paymentId: string;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  canOperate: boolean;
  canRefund: boolean;
  onChanged: () => void;
}) {
  const [tab, setTab] = useState<Tab>("invoice");
  const [busy, setBusy] = useState("");
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const [invoicePaymentId, setInvoicePaymentId] = useState(paymentId);
  const [invoiceId, setInvoiceId] = useState("");
  const [lines, setLines] = useState("");
  const [refundMinor, setRefundMinor] = useState("");
  const refund = useRefundOrder(order.id as OrderId);
  const refundRemaining = useRefundRemaining(order.id as OrderId);
  const refundCredit = useRefundToCredit(order.id as OrderId);

  useEffect(() => { setInvoicePaymentId(paymentId); }, [paymentId]);
  useEffect(() => {
    if (!open) return;
    setNotice(""); setError("");
    setLines(JSON.stringify((order.items ?? []).map((item) => ({
      variant_id: (item as { variant_id?: string }).variant_id ?? "",
      qty: item.quantity ?? 1,
    })).filter((line) => line.variant_id), null, 2));
  }, [open, order.items]);

  const run = async (label: string, action: () => Promise<void>) => {
    if (busy) return;
    setBusy(label); setError(""); setNotice("");
    try {
      await action();
      onChanged();
    } catch {
      setError("The action could not be completed. Check the order and try again.");
    } finally {
      setBusy("");
    }
  };

  const createInvoice = () => run("invoice", async () => {
    const payment = invoicePaymentId.trim();
    if (!payment) throw new Error("payment id is required");
    const created = await api.post<{ data: { id: string } }>("/api/admin/invoices", { order_id: String(order.id), payment_id: payment }, { idempotencyKey: idempotencyKey() });
    const id = created.data?.data?.id;
    if (!id) throw new Error("invoice id is missing");
    await api.post(`/api/admin/invoices/${encodeURIComponent(id)}/issue`, undefined, { idempotencyKey: idempotencyKey() });
    setInvoiceId(id);
    setNotice(`Invoice ${id} created and issued.`);
  });

  const allocate = () => run("fulfillment", async () => {
    const parsed = JSON.parse(lines) as unknown;
    if (!Array.isArray(parsed) || parsed.length === 0) throw new Error("lines required");
    const normalized = parsed.map((line) => {
      const row = line && typeof line === "object" ? line as Record<string, unknown> : {};
      if (typeof row.variant_id !== "string" || !row.variant_id.trim() || !Number.isInteger(row.qty) || Number(row.qty) <= 0) throw new Error("invalid line");
      return { variant_id: row.variant_id.trim(), qty: Number(row.qty) };
    });
    await merchantService.allocate({ order_id: String(order.id), lines: normalized }, idempotencyKey());
    setNotice("Fulfillment allocated. Continue carrier shipping from the fulfillment workspace.");
  });

  const runRefund = (action: "refund" | "remaining" | "credit") => run(action, async () => {
    if (action === "refund") {
      const amount = Number(refundMinor);
      if (!Number.isInteger(amount) || amount <= 0) throw new Error("invalid amount");
      await refund.mutateAsync({ amount_minor: amount });
      setNotice(`Refunded ${amount} minor units.`);
    } else if (action === "remaining") {
      await refundRemaining.mutateAsync(undefined);
      setNotice("Remaining balance refunded.");
    } else {
      await refundCredit.mutateAsync(undefined);
      setNotice("Remaining balance refunded to store credit.");
    }
  });

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="left-auto right-0 top-0 h-full w-full max-w-md translate-x-0 translate-y-0 overflow-y-auto rounded-none border-l p-6 sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Order actions</DialogTitle>
          <DialogDescription>Complete invoice, fulfillment and refund work without leaving order #{order.id}.</DialogDescription>
        </DialogHeader>
        <div role="tablist" aria-label="Order action" className="flex gap-1 border-b pb-2">
          {([
            ["invoice", "Invoice", FileText],
            ["fulfillment", "Fulfillment", PackageCheck],
            ["refund", "Refund", RotateCcw],
          ] as const).map(([id, label, Icon]) => <Button key={id} type="button" size="sm" variant={tab === id ? "default" : "ghost"} role="tab" aria-selected={tab === id} onClick={() => setTab(id)}><Icon className="mr-1 h-3.5 w-3.5" />{label}</Button>)}
        </div>
        {notice && <p role="status" className="rounded-md border p-3 text-sm">{notice}</p>}
        {error && <p role="alert" className="rounded-md border border-destructive/40 p-3 text-sm text-destructive">{error}</p>}
        {tab === "invoice" && <section className="space-y-3" aria-label="Invoice actions">
          <p className="text-sm text-muted-foreground">Create a financial invoice from this order and payment, or print the packing document.</p>
          <Label htmlFor="drawer-payment">Payment ID</Label>
          <Input id="drawer-payment" value={invoicePaymentId} onChange={(event) => setInvoicePaymentId(event.target.value)} placeholder="payment id" />
          <Button type="button" onClick={() => void createInvoice()} disabled={!!busy || !canOperate || !invoicePaymentId.trim()}>{busy === "invoice" ? "Creating..." : "Create & issue invoice"}</Button>
          {invoiceId && <p className="text-xs text-muted-foreground">Created invoice: {invoiceId}</p>}
          <Button asChild type="button" variant="outline"><Link href={`/orders/print?type=invoice&ids=${encodeURIComponent(String(order.id))}`}>Print order invoice</Link></Button>
        </section>}
        {tab === "fulfillment" && <section className="space-y-3" aria-label="Fulfillment actions">
          <p className="text-sm text-muted-foreground">Allocate stock now; carrier shipment remains in the fulfillment workspace.</p>
          <Label htmlFor="drawer-lines">Lines JSON</Label>
          <Textarea id="drawer-lines" value={lines} onChange={(event) => setLines(event.target.value)} rows={8} className="font-mono text-xs" />
          <Button type="button" onClick={() => void allocate()} disabled={!!busy || !canOperate}>{busy === "fulfillment" ? "Allocating..." : "Allocate fulfillment"}</Button>
          <Button asChild type="button" variant="outline"><Link href={`/fulfillment?order_id=${encodeURIComponent(String(order.id))}`}>Open fulfillment workspace</Link></Button>
        </section>}
        {tab === "refund" && <section className="space-y-3" aria-label="Refund actions">
          <p className="text-sm text-muted-foreground">Refund in the order currency's minor units.</p>
          <Label htmlFor="drawer-refund">Refund amount (minor units)</Label>
          <Input id="drawer-refund" type="number" min="1" step="1" value={refundMinor} onChange={(event) => setRefundMinor(event.target.value)} />
          <Button type="button" onClick={() => void runRefund("refund")} disabled={!!busy || !canRefund || !/^[1-9]\d*$/.test(refundMinor)}>Refund amount</Button>
          <Button type="button" variant="outline" onClick={() => void runRefund("remaining")} disabled={!!busy || !canRefund}>Refund remaining</Button>
          <Button type="button" variant="outline" onClick={() => void runRefund("credit")} disabled={!!busy || !canRefund}>Refund to store credit</Button>
          {!canRefund && <p className="text-xs text-muted-foreground">Owner, admin or finance permission is required.</p>}
        </section>}
      </DialogContent>
    </Dialog>
  );
}
