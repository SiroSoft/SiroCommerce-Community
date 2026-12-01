"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { FileText, PackageCheck, RotateCcw, Truck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { useRefundOrder, useRefundRemaining, useRefundToCredit } from "@/hooks/use-orders";
import api from "@/services/api";
import { idempotencyKey } from "@/services/merchant.service";
import { merchantService } from "@/services/merchant.service";
import type { components } from "@/types/api";
import type { OrderId } from "@/types/api-compat";

type Order = components["schemas"]["Order"];
type Tab = "invoice" | "fulfillment" | "shipment" | "refund";

type AllocLine = { variant_id: string; qty: number };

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
  // Fulfillment allocation is a composed per-line form, not raw JSON: the
  // order payload never carries variant_id (the console row drops it), so
  // the old Lines-JSON prefill was always empty and Allocate always failed
  // with "lines required". The merchant types each line's variant ID here.
  const [allocLines, setAllocLines] = useState<AllocLine[]>([]);
  const [refundMinor, setRefundMinor] = useState("");
  // Shipment creation (POST /api/v2/shipments). The backend requires a
  // non-empty destination, defaults origin to VN, and requires each package
  // to have a positive weight_g; provider keys are dhl | ghn | viettelpost.
  const [shipProvider, setShipProvider] = useState("dhl");
  const [shipName, setShipName] = useState("");
  const [shipPhone, setShipPhone] = useState("");
  const [shipAddress, setShipAddress] = useState("");
  const [shipCity, setShipCity] = useState("");
  const [shipCountry, setShipCountry] = useState("VN");
  const [shipPostal, setShipPostal] = useState("");
  const [shipWeight, setShipWeight] = useState("500");
  const [shipFulfillmentId, setShipFulfillmentId] = useState("");
  const [shipmentId, setShipmentId] = useState("");
  const refund = useRefundOrder(order.id as OrderId);
  const refundRemaining = useRefundRemaining(order.id as OrderId);
  const refundCredit = useRefundToCredit(order.id as OrderId);

  useEffect(() => { setInvoicePaymentId(paymentId); }, [paymentId]);
  useEffect(() => {
    if (!open) return;
    setNotice(""); setError("");
    setAllocLines((order.items ?? []).map((item) => ({ variant_id: "", qty: item.quantity ?? 1 })));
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
    const normalized = allocLines
      .map((line) => ({ variant_id: line.variant_id.trim(), qty: Number(line.qty) }))
      .filter((line) => line.variant_id !== "");
    if (normalized.length === 0) throw new Error("Enter a variant ID for at least one line");
    for (const line of normalized) {
      if (!Number.isInteger(line.qty) || line.qty <= 0) throw new Error("Line quantities must be positive whole numbers");
    }
    await merchantService.allocate({ order_id: String(order.id), lines: normalized }, idempotencyKey());
    setNotice("Fulfillment allocated. Continue carrier shipping from the fulfillment workspace or the Shipment tab.");
  });

  const createShipment = () => run("shipment", async () => {
    const weight = Number(shipWeight);
    if (!shipCountry.trim() || !shipAddress.trim()) throw new Error("Destination country and address are required");
    if (!Number.isInteger(weight) || weight <= 0) throw new Error("Package weight must be a positive whole number of grams");
    const destination: Record<string, string> = { country: shipCountry.trim().toUpperCase(), address: shipAddress.trim() };
    if (shipCity.trim()) destination.city = shipCity.trim();
    if (shipPostal.trim()) destination.postal_code = shipPostal.trim();
    if (shipName.trim()) destination.name = shipName.trim();
    if (shipPhone.trim()) destination.phone = shipPhone.trim();
    const shipment: Record<string, unknown> = {
      provider: shipProvider,
      order_id: String(order.id),
      origin: { country: "VN" },
      destination,
      packages: [{ weight_g: weight }],
    };
    if (shipFulfillmentId.trim()) shipment.fulfillment_id = shipFulfillmentId.trim();
    const created = await api.post<{ data: { shipment_id?: string; id?: string; tracking_number?: string | null } }>(
      "/api/v2/shipments",
      { shipment },
      { idempotencyKey: idempotencyKey() },
    );
    const createdId = created.data?.data?.shipment_id ?? created.data?.data?.id ?? "";
    setShipmentId(createdId);
    setNotice(createdId ? `Shipment ${createdId} created.${created.data?.data?.tracking_number ? ` Tracking ${created.data.data.tracking_number}.` : ""}` : "Shipment created.");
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
        <div role="tablist" aria-label="Order action" className="flex flex-wrap gap-1 border-b pb-2">
          {([
            ["invoice", "Invoice", FileText],
            ["fulfillment", "Fulfillment", PackageCheck],
            ["shipment", "Shipment", Truck],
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
          <p className="text-sm text-muted-foreground">Allocate stock per line. Variant IDs are required — the order does not carry them, so enter each line&apos;s variant ID.</p>
          {allocLines.length === 0 ? (
            <p className="text-sm text-muted-foreground">No line items on this order.</p>
          ) : (
            <div className="space-y-3">
              {(order.items ?? []).map((item, index) => (
                <div key={item.id ?? `${item.product_id}-${index}`} className="space-y-2 rounded-md border p-3">
                  <p className="text-sm font-medium">{item.product_name || `Product #${item.product_id}`}</p>
                  <div className="grid grid-cols-2 gap-2">
                    <div className="space-y-1">
                      <Label htmlFor={`drawer-variant-${index}`}>Variant ID</Label>
                      <Input
                        id={`drawer-variant-${index}`}
                        value={allocLines[index]?.variant_id ?? ""}
                        onChange={(event) => setAllocLines((lines) => lines.map((line, i) => (i === index ? { ...line, variant_id: event.target.value } : line)))}
                        placeholder="variant id"
                      />
                    </div>
                    <div className="space-y-1">
                      <Label htmlFor={`drawer-qty-${index}`}>Qty</Label>
                      <Input
                        id={`drawer-qty-${index}`}
                        type="number"
                        min="1"
                        step="1"
                        value={allocLines[index]?.qty ?? 1}
                        onChange={(event) => setAllocLines((lines) => lines.map((line, i) => (i === index ? { ...line, qty: Number(event.target.value) } : line)))}
                      />
                    </div>
                  </div>
                </div>
              ))}
            </div>
          )}
          <Button type="button" onClick={() => void allocate()} disabled={!!busy || !canOperate || allocLines.length === 0}>{busy === "fulfillment" ? "Allocating..." : "Allocate fulfillment"}</Button>
          <Button asChild type="button" variant="outline"><Link href={`/fulfillment?order_id=${encodeURIComponent(String(order.id))}`}>Open fulfillment workspace</Link></Button>
        </section>}
        {tab === "shipment" && <section className="space-y-3" aria-label="Shipment actions">
          <p className="text-sm text-muted-foreground">Create a carrier shipment for order #{order.id}. Origin defaults to Vietnam.</p>
          <div className="space-y-1">
            <Label htmlFor="drawer-provider">Carrier</Label>
            <select id="drawer-provider" aria-label="Carrier" className="h-9 w-full rounded-md border bg-background px-3 text-sm" value={shipProvider} onChange={(event) => setShipProvider(event.target.value)}>
              <option value="dhl">DHL</option>
              <option value="ghn">GHN</option>
              <option value="viettelpost">Viettel Post</option>
            </select>
          </div>
          <div className="grid grid-cols-2 gap-2">
            <div className="space-y-1">
              <Label htmlFor="drawer-ship-name">Recipient name</Label>
              <Input id="drawer-ship-name" value={shipName} onChange={(event) => setShipName(event.target.value)} placeholder="Nguyen Van A" />
            </div>
            <div className="space-y-1">
              <Label htmlFor="drawer-ship-phone">Phone</Label>
              <Input id="drawer-ship-phone" value={shipPhone} onChange={(event) => setShipPhone(event.target.value)} placeholder="090…" />
            </div>
          </div>
          <div className="space-y-1">
            <Label htmlFor="drawer-ship-address">Destination address</Label>
            <Input id="drawer-ship-address" value={shipAddress} onChange={(event) => setShipAddress(event.target.value)} placeholder="Street, ward, district" />
          </div>
          <div className="grid grid-cols-2 gap-2">
            <div className="space-y-1">
              <Label htmlFor="drawer-ship-city">City</Label>
              <Input id="drawer-ship-city" value={shipCity} onChange={(event) => setShipCity(event.target.value)} placeholder="Ho Chi Minh City" />
            </div>
            <div className="space-y-1">
              <Label htmlFor="drawer-ship-postal">Postal code</Label>
              <Input id="drawer-ship-postal" value={shipPostal} onChange={(event) => setShipPostal(event.target.value)} placeholder="700000" />
            </div>
          </div>
          <div className="grid grid-cols-2 gap-2">
            <div className="space-y-1">
              <Label htmlFor="drawer-ship-country">Country</Label>
              <Input id="drawer-ship-country" value={shipCountry} onChange={(event) => setShipCountry(event.target.value)} placeholder="VN" />
            </div>
            <div className="space-y-1">
              <Label htmlFor="drawer-ship-weight">Weight (g)</Label>
              <Input id="drawer-ship-weight" type="number" min="1" step="1" value={shipWeight} onChange={(event) => setShipWeight(event.target.value)} />
            </div>
          </div>
          <div className="space-y-1">
            <Label htmlFor="drawer-ship-fulfillment">Fulfillment ID (optional)</Label>
            <Input id="drawer-ship-fulfillment" value={shipFulfillmentId} onChange={(event) => setShipFulfillmentId(event.target.value)} placeholder="fulfillment id" />
          </div>
          <Button type="button" onClick={() => void createShipment()} disabled={!!busy || !canOperate}>{busy === "shipment" ? "Creating..." : "Create shipment"}</Button>
          {shipmentId && <p className="text-xs text-muted-foreground">Created shipment: {shipmentId}</p>}
        </section>}
        {tab === "refund" && <section className="space-y-3" aria-label="Refund actions">
          <p className="text-sm text-muted-foreground">Refund in the order currency&apos;s minor units.</p>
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
