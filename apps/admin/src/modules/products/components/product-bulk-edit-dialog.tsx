"use client";

import { useState } from "react";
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
import { toMinor } from "@/lib/utils";
import { useVendors } from "@/hooks/use-vendors";
import type { BulkProductPatch } from "@/services/products.service";

/**
 * C3 bulk edit dialog (Woo-style Bulk Edit): one patch for every selected
 * product. Every field is optional — blank means "no change" for that
 * field. Prices are typed in major units and converted to minor units with
 * the scope currency, the same way the backend converts a single-product
 * price; stock and status apply to the product's first variant / product
 * row exactly like the single-product update.
 */
interface ProductBulkEditDialogProps {
  open: boolean;
  selectedCount: number;
  onOpenChange: (open: boolean) => void;
  onSubmit: (patch: BulkProductPatch) => void;
  isPending: boolean;
}

export function ProductBulkEditDialog({ open, selectedCount, onOpenChange, onSubmit, isPending }: ProductBulkEditDialogProps) {
  const { vendors } = useVendors({ per_page: 100 });
  const [status, setStatus] = useState("");
  const [vendorId, setVendorId] = useState("");
  const [price, setPrice] = useState("");
  const [comparePrice, setComparePrice] = useState("");
  const [stock, setStock] = useState("");
  const [minTier, setMinTier] = useState("");
  const [isPreorder, setIsPreorder] = useState("");

  const currency = typeof window !== "undefined" ? localStorage.getItem("siro_currency") || "USD" : "USD";
  const priceMinor = price.trim() === "" ? undefined : toMinor(Number(price), currency);
  const compareMinor = comparePrice.trim() === "" ? undefined : toMinor(Number(comparePrice), currency);
  const hasChange =
    status !== "" ||
    vendorId !== "" ||
    priceMinor !== undefined ||
    compareMinor !== undefined ||
    stock.trim() !== "" ||
    minTier !== "" ||
    isPreorder !== "";
  const priceError =
    priceMinor !== undefined && compareMinor !== undefined && compareMinor < priceMinor
      ? "Compare-at price must be greater than or equal to price."
      : undefined;

  const apply = () => {
    if (!hasChange || priceError || isPending) return;
    const patch: BulkProductPatch = {};
    if (status !== "") patch.status = status;
    if (vendorId !== "") patch.vendor_id = vendorId;
    if (minTier !== "") patch.min_tier = minTier;
    if (isPreorder !== "") patch.is_preorder = isPreorder === "yes";
    if (priceMinor !== undefined) patch.price_minor = priceMinor;
    if (compareMinor !== undefined) patch.compare_price_minor = compareMinor;
    if (stock.trim() !== "") patch.stock = Number(stock);
    onSubmit(patch);
  };

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-w-[calc(100%-2rem)] sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Bulk edit {selectedCount} product{selectedCount === 1 ? "" : "s"}</DialogTitle>
          <DialogDescription>
            Leave a field blank to leave it unchanged on every selected product. Price and stock apply to each
            product&apos;s first variant.
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4 sm:grid-cols-2">
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-status">Status</Label>
            <select id="bulk-status" className="h-10 rounded-md border bg-background px-3" value={status} onChange={(event) => setStatus(event.target.value)}>
              <option value="">No change</option>
              <option value="active">Active</option>
              <option value="draft">Draft</option>
              <option value="archived">Archived</option>
            </select>
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-vendor">Vendor</Label>
            <select id="bulk-vendor" className="h-10 rounded-md border bg-background px-3" value={vendorId} onChange={(event) => setVendorId(event.target.value)}>
              <option value="">No change</option>
              {vendors.map((vendor) => (
                <option key={String(vendor.id)} value={String(vendor.id)}>
                  {vendor.name}
                </option>
              ))}
            </select>
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-price">Price ({currency})</Label>
            <Input id="bulk-price" type="number" min="0" step="0.01" value={price} onChange={(event) => setPrice(event.target.value)} placeholder="No change" />
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-compare-price">Compare-at price ({currency})</Label>
            <Input id="bulk-compare-price" type="number" min="0" step="0.01" value={comparePrice} onChange={(event) => setComparePrice(event.target.value)} placeholder="No change" />
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-stock">Stock</Label>
            <Input id="bulk-stock" type="number" min="0" step="1" value={stock} onChange={(event) => setStock(event.target.value)} placeholder="No change" />
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-min-tier">Minimum tier</Label>
            <select id="bulk-min-tier" className="h-10 rounded-md border bg-background px-3" value={minTier} onChange={(event) => setMinTier(event.target.value)}>
              <option value="">No change</option>
              <option value="bronze">Bronze</option>
              <option value="silver">Silver</option>
              <option value="gold">Gold</option>
              <option value="platinum">Platinum</option>
            </select>
          </div>
          <div className="grid gap-1.5">
            <Label htmlFor="bulk-preorder">Pre-order</Label>
            <select id="bulk-preorder" className="h-10 rounded-md border bg-background px-3" value={isPreorder} onChange={(event) => setIsPreorder(event.target.value)}>
              <option value="">No change</option>
              <option value="yes">Yes</option>
              <option value="no">No</option>
            </select>
          </div>
        </div>
        {priceError && (
          <p role="alert" className="text-sm text-destructive">
            {priceError}
          </p>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={isPending}>
            Cancel
          </Button>
          <Button onClick={apply} disabled={!hasChange || !!priceError || isPending}>
            {isPending ? "Applying..." : `Apply to ${selectedCount} product${selectedCount === 1 ? "" : "s"}`}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
