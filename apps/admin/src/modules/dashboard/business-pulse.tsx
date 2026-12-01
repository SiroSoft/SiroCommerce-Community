"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { Activity, AlertTriangle, ArrowRight, PackageSearch, RefreshCw, RotateCcw, ShoppingCart, TrendingDown, TrendingUp } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { EmptyState } from "@/components/empty-state";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Skeleton } from "@/components/ui/skeleton";
import { useDashboardBi } from "@/hooks/use-dashboard-bi";
import { DASHBOARD_BI_COMPARES, DASHBOARD_BI_RANGES, normalizeSalesBlocks } from "@/services/dashboard-bi.service";
import { cn, formatMinor, formatNumber, formatRelativeTime } from "@/lib/utils";
import type { DashboardBi, DashboardBiCompare, DashboardBiRange, DashboardBiSalesBlock, DashboardBiSelection } from "@/types/dashboard";

const BI_SELECTION_KEY = "siro_bi_selection";

const RANGE_VALUES = new Set(DASHBOARD_BI_RANGES.map((option) => option.value));

function isRange(value: string): value is DashboardBiRange {
  return RANGE_VALUES.has(value as DashboardBiRange);
}

function isDate(value: string): boolean {
  return /^\d{4}-\d{2}-\d{2}$/.test(value);
}

/**
 * B1 period picker selection. The URL (?range=&compare=&from=&to=) wins
 * on first load so a range can be deep-linked; afterwards the selection
 * persists in localStorage. The URL is not rewritten on change: this
 * widget mounts on the dashboard home without a Suspense boundary, and
 * raw history writes remount the route (see the products page comment).
 */
function readInitialSelection(): DashboardBiSelection {
  const fallback: DashboardBiSelection = { range: "7d", compare: "previous_period" };
  try {
    const url = new URLSearchParams(window.location.search);
    const stored = JSON.parse(localStorage.getItem(BI_SELECTION_KEY) ?? "null") as DashboardBiSelection | null;
    const range = url.get("range") ?? stored?.range ?? fallback.range;
    const compare = url.get("compare") ?? stored?.compare ?? fallback.compare;
    const from = url.get("from") ?? stored?.from;
    const to = url.get("to") ?? stored?.to;
    return {
      range: isRange(range) ? range : fallback.range,
      compare: compare === "previous_year" ? "previous_year" : "previous_period",
      ...(isRange(range) && range === "custom" && from && to && isDate(from) && isDate(to) && from <= to ? { from, to } : {}),
    };
  } catch {
    return fallback;
  }
}

const FUNNEL_STAGES = [
  { key: "sessions", label: "Sessions" },
  { key: "product_views", label: "Product views" },
  { key: "add_to_cart", label: "Add to cart" },
  { key: "checkout_started", label: "Checkout started" },
  { key: "orders", label: "Orders" },
] as const;

function Change({ value }: { value: number | null | undefined }) {
  if (value === undefined || value === null || !Number.isFinite(value)) return <span className="text-xs text-muted-foreground">vs previous —</span>;
  const positive = value >= 0;
  const Icon = positive ? TrendingUp : TrendingDown;
  return <span className={cn("inline-flex items-center gap-1 text-xs font-medium", positive ? "text-emerald-600 dark:text-emerald-400" : "text-destructive")}><Icon className="h-3 w-3" aria-hidden="true" />{positive ? "+" : ""}{value.toFixed(1)}% vs previous</span>;
}

function Metric({ label, value, change }: { label: string; value: string; change?: number | null }) {
  return (
    <div className="rounded-lg border bg-muted/30 p-3">
      <p className="text-xs font-medium text-muted-foreground">{label}</p>
      <p className="mt-1 text-lg font-semibold tracking-tight">{value}</p>
      {change !== undefined && <p className="mt-1"><Change value={change} /></p>}
    </div>
  );
}

function SalesTrend({ block }: { block: DashboardBiSalesBlock }) {
  const max = Math.max(1, ...block.by_day.map((day) => day.gross_minor));
  return (
    <div aria-label={`${block.currency} sales trend`} className="flex h-24 items-end gap-0.5" role="img">
      {block.by_day.length === 0 ? (
        <p className="text-xs text-muted-foreground">No daily sales.</p>
      ) : (
        block.by_day.map((day) => (
          <div
            key={day.date}
            className="min-w-0 flex-1 rounded-t bg-primary/70"
            data-testid={`sales-bar-${block.currency}-${day.date}`}
            style={{ height: `${Math.max(day.gross_minor > 0 ? 4 : 1, Math.round((day.gross_minor / max) * 100))}%` }}
            title={`${day.date}: ${formatMinor(day.gross_minor, block.currency)} (${formatNumber(day.orders)} orders)`}
          />
        ))
      )}
    </div>
  );
}

function SalesBlocks({ blocks }: { blocks: DashboardBiSalesBlock[] }) {
  const empty = blocks.length === 0 || blocks.every((block) => block.gross_minor === 0 && block.orders === 0 && block.refunds_minor === 0);
  if (empty) {
    return <EmptyState title="No sales in this range" description="Orders and refunds in the selected window will appear here." />;
  }
  return (
    <div className="space-y-4">
      {blocks.map((block) => (
        <div key={block.currency} className="space-y-3 rounded-lg border p-4">
          <div className="flex items-center justify-between">
            <p className="text-sm font-semibold">{block.currency}</p>
            <span className="text-xs text-muted-foreground">{formatNumber(block.orders)} orders</span>
          </div>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <Metric label="Gross sales" value={formatMinor(block.gross_minor, block.currency)} change={block.gross_change_pct} />
            <Metric label="Orders" value={formatNumber(block.orders)} change={block.orders_change_pct} />
            <Metric label="Average order value" value={formatMinor(block.aov_minor, block.currency)} change={block.aov_change_pct} />
            <Metric label="Refunds" value={formatMinor(block.refunds_minor, block.currency)} />
          </div>
          <SalesTrend block={block} />
        </div>
      ))}
    </div>
  );
}

function Funnel({ funnel }: { funnel: DashboardBi["funnel"] }) {
  const max = Math.max(1, ...FUNNEL_STAGES.map((stage) => funnel[stage.key]));
  return (
    <div className="space-y-3">
      {FUNNEL_STAGES.map((stage, index) => {
        const count = funnel[stage.key];
        const previous = index === 0 ? null : funnel[FUNNEL_STAGES[index - 1].key];
        const conversion = previous === null || previous <= 0 ? null : Math.round((count / previous) * 100);
        const highlight = stage.key === "orders";
        return (
          <div key={stage.key} className="space-y-1">
            <div className="flex items-center justify-between text-sm">
              <span className={cn("font-medium", highlight && "text-primary")}>{stage.label}</span>
              <span className="text-muted-foreground">
                {formatNumber(count)}
                {conversion !== null && <span className={cn("ml-2 font-medium", highlight ? "text-primary" : "text-foreground")}>{conversion}%</span>}
              </span>
            </div>
            <div className="h-2 overflow-hidden rounded-full bg-muted">
              <div
                className={cn("h-full rounded-full", highlight ? "bg-primary" : "bg-primary/45")}
                style={{ width: `${count > 0 ? Math.max(2, Math.round((count / max) * 100)) : 0}%` }}
              />
            </div>
          </div>
        );
      })}
      <p className="text-xs text-muted-foreground">Checkout to order is highlighted. Funnel counts are best-effort analytics events.</p>
    </div>
  );
}

function TopProducts({ products, currency }: { products: DashboardBi["top_products"]; currency: string }) {
  if (products.length === 0) return <p className="text-sm text-muted-foreground">No product sales in this range.</p>;
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b text-left text-xs uppercase tracking-wide text-muted-foreground">
            <th className="py-2 pr-2 font-medium">Product</th>
            <th className="py-2 pr-2 text-right font-medium">Qty</th>
            <th className="py-2 text-right font-medium">Revenue</th>
          </tr>
        </thead>
        <tbody>
          {products.map((product) => (
            <tr key={product.product_id || product.slug || product.name} className="border-b last:border-0">
              <td className="py-2 pr-2">
                {product.product_id ? (
                  <Link className="font-medium hover:underline" href={`/products/${encodeURIComponent(product.product_id)}`}>
                    {product.name || product.slug || product.product_id}
                  </Link>
                ) : (
                  <span className="font-medium">{product.name}</span>
                )}
              </td>
              <td className="py-2 pr-2 text-right">{formatNumber(product.qty)}</td>
              <td className="py-2 text-right">{formatMinor(product.revenue_minor, currency)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function LowStock({ items }: { items: DashboardBi["low_stock"] }) {
  if (items.length === 0) return <p className="text-sm text-muted-foreground">No variants at or below their threshold.</p>;
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm">
        <thead>
          <tr className="border-b text-left text-xs uppercase tracking-wide text-muted-foreground">
            <th className="py-2 pr-2 font-medium">Variant</th>
            <th className="py-2 pr-2 font-medium">SKU</th>
            <th className="py-2 pr-2 text-right font-medium">Available</th>
            <th className="py-2 text-right font-medium">Threshold</th>
          </tr>
        </thead>
        <tbody>
          {items.map((item) => (
            <tr key={item.variant_id} className="border-b last:border-0">
              <td className="py-2 pr-2">
                <Link className="font-medium hover:underline" href={`/inventory?variant=${encodeURIComponent(item.variant_id)}`}>
                  {item.name || item.variant_id}
                </Link>
              </td>
              <td className="py-2 pr-2 text-muted-foreground">{item.sku || "—"}</td>
              <td className="py-2 pr-2 text-right font-medium">{formatNumber(item.available)}</td>
              <td className="py-2 text-right text-muted-foreground">{formatNumber(item.threshold ?? 5)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function TodayOrders({ orders }: { orders: NonNullable<DashboardBi["today_orders"]> }) {
  if (orders.length === 0) return <p className="text-sm text-muted-foreground">No orders placed today.</p>;
  return (
    <div className="space-y-2">
      {orders.map((order) => (
        <Link key={order.id} href={`/orders/${encodeURIComponent(order.id)}`} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3 text-sm transition-colors hover:border-primary/60 hover:bg-primary/5">
          <div><p className="font-medium">#{order.number || order.id}</p><p className="text-xs text-muted-foreground">{order.state} · {formatRelativeTime(order.created_at)}</p></div>
          <strong>{formatMinor(order.total_minor, order.currency)}</strong>
        </Link>
      ))}
    </div>
  );
}

function TopCustomers({ customers, currency }: { customers: NonNullable<DashboardBi["top_customers"]>; currency: string }) {
  if (customers.length === 0) return <p className="text-sm text-muted-foreground">No customer orders in this range.</p>;
  return (
    <div className="space-y-2">
      {customers.map((customer) => (
        <div key={customer.customer_ref} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border p-3 text-sm">
          <div>
            <p className="font-medium">{customer.customer_id ? <Link className="hover:underline" href={`/users/${encodeURIComponent(customer.customer_id)}`}>{customer.name}</Link> : customer.name}</p>
            <p className="text-xs text-muted-foreground">Ref {customer.customer_ref} · {formatNumber(customer.orders)} orders</p>
          </div>
          <strong>{formatMinor(customer.revenue_minor, currency)}</strong>
        </div>
      ))}
    </div>
  );
}

function OpsRow({ ops }: { ops: DashboardBi["ops"] }) {
  const items = [
    { key: "failed_payments", label: "Failed payments", value: ops.failed_payments, icon: AlertTriangle },
    { key: "pending_refunds", label: "Pending refunds", value: ops.pending_refunds, icon: RotateCcw },
    { key: "queue_dead_letters", label: "Dead letters", value: ops.queue_dead_letters, icon: PackageSearch },
    { key: "open_ops_alerts", label: "Open ops alerts", value: ops.open_ops_alerts, icon: Activity },
  ];
  return (
    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      {items.map((item) => (
        <Link key={item.key} href="/operations" className="group rounded-lg border p-3 transition-colors hover:border-primary/60 hover:bg-primary/5">
          <div className="flex items-center justify-between">
            <item.icon className="h-4 w-4 text-muted-foreground" />
            <ArrowRight className="h-4 w-4 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100" />
          </div>
          <p className="mt-2 text-2xl font-semibold">{formatNumber(item.value)}</p>
          <p className="text-xs text-muted-foreground">{item.label}</p>
        </Link>
      ))}
    </div>
  );
}

export function BusinessPulse() {
  const [selection, setSelection] = useState<DashboardBiSelection>(() => readInitialSelection());
  const [customFrom, setCustomFrom] = useState(selection.from ?? "");
  const [customTo, setCustomTo] = useState(selection.to ?? "");
  useEffect(() => {
    try {
      localStorage.setItem(BI_SELECTION_KEY, JSON.stringify(selection));
    } catch {
      // storage unavailable (private mode) — the picker still works in-memory
    }
  }, [selection]);
  const { data, isLoading, isError, refetch, isRefetching } = useDashboardBi(selection);
  const range = selection.range;
  const customError =
    range === "custom" && customFrom !== "" && customTo !== "" && customFrom > customTo
      ? "Start date must be on or before the end date."
      : undefined;
  const applyCustom = () => {
    if (!isDate(customFrom) || !isDate(customTo) || customFrom > customTo) return;
    setSelection((prev) => ({ ...prev, range: "custom", from: customFrom, to: customTo }));
  };
  const windowLabel = data?.window?.from && data?.window?.to
    ? `${String(data.window.from).slice(0, 10)} – ${String(data.window.to).slice(0, 10)}`
    : undefined;
  const blocks = normalizeSalesBlocks(data?.sales);
  const currency = blocks[0]?.currency ?? "VND";

  return (
    <Card data-testid="business-pulse">
      <CardHeader className="gap-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            <ShoppingCart className="h-4 w-4 text-primary" />
            <CardTitle className="text-sm font-medium">Business pulse</CardTitle>
          </div>
          <div className="flex flex-wrap items-center gap-1">
            <div className="flex flex-wrap rounded-md border p-0.5" role="group" aria-label="Business pulse range">
              {DASHBOARD_BI_RANGES.filter((option) => option.value !== "custom").map((option) => (
                <Button
                  key={option.value}
                  type="button"
                  size="sm"
                  variant={range === option.value ? "default" : "ghost"}
                  className="h-7 px-2 text-xs"
                  aria-label={option.label}
                  aria-pressed={range === option.value}
                  onClick={() => setSelection((prev) => ({ ...prev, range: option.value }))}
                >
                  {option.value === "7d" || option.value === "30d" || option.value === "90d" ? option.value : option.label}
                </Button>
              ))}
              <Button
                type="button"
                size="sm"
                variant={range === "custom" ? "default" : "ghost"}
                className="h-7 px-2 text-xs"
                aria-label="Custom"
                aria-pressed={range === "custom"}
                onClick={() => setSelection((prev) => ({ ...prev, range: "custom" }))}
              >
                Custom
              </Button>
            </div>
            <select
              aria-label="Compare against"
              className="h-7 rounded-md border bg-background px-2 text-xs"
              value={selection.compare}
              onChange={(event) => setSelection((prev) => ({ ...prev, compare: event.target.value as DashboardBiCompare }))}
            >
              {DASHBOARD_BI_COMPARES.map((option) => (
                <option key={option.value} value={option.value}>{option.label}</option>
              ))}
            </select>
            <Button variant="outline" size="sm" className="h-7 px-2 text-xs" onClick={() => refetch()} disabled={isRefetching}>
              <RefreshCw className={`mr-1 h-3.5 w-3.5 ${isRefetching ? "animate-spin" : ""}`} />
              Refresh
            </Button>
          </div>
        </div>
        {range === "custom" && (
          <div className="flex flex-wrap items-end gap-2">
            <div className="grid gap-1">
              <Label htmlFor="bi-custom-from">From</Label>
              <Input id="bi-custom-from" type="date" className="h-8 w-40" value={customFrom} onChange={(event) => setCustomFrom(event.target.value)} />
            </div>
            <div className="grid gap-1">
              <Label htmlFor="bi-custom-to">To</Label>
              <Input id="bi-custom-to" type="date" className="h-8 w-40" value={customTo} onChange={(event) => setCustomTo(event.target.value)} />
            </div>
            <Button size="sm" onClick={applyCustom} disabled={!isDate(customFrom) || !isDate(customTo) || !!customError}>
              Apply range
            </Button>
            {customError && <p role="alert" className="text-xs text-destructive">{customError}</p>}
          </div>
        )}
        {windowLabel && <p className="text-xs text-muted-foreground">{windowLabel} · {selection.compare === "previous_year" ? "vs last year" : "vs previous period"}</p>}
      </CardHeader>
      <CardContent>
        {isLoading ? (
          <div className="grid gap-4 lg:grid-cols-2">
            <Skeleton className="h-40 w-full" />
            <Skeleton className="h-40 w-full" />
            <Skeleton className="h-40 w-full" />
            <Skeleton className="h-40 w-full" />
          </div>
        ) : isError ? (
          <EmptyState
            title="Business pulse unavailable"
            description="Operational analytics could not be loaded. Retry to try again."
            action={<Button variant="outline" size="sm" onClick={() => refetch()}>Retry</Button>}
          />
        ) : data ? (
          <div className="space-y-6">
            <section aria-label="Sales">
              <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Sales</h3>
              <SalesBlocks blocks={blocks} />
            </section>

            <div className="grid gap-4 lg:grid-cols-2">
              <section aria-label="Conversion funnel" className="rounded-lg border p-4">
                <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Conversion funnel</h3>
                <Funnel funnel={data.funnel} />
              </section>
              <section aria-label="Operations" className="rounded-lg border p-4">
                <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Operations</h3>
                <OpsRow ops={data.ops} />
              </section>
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
              <section aria-label="Top products" className="rounded-lg border p-4">
                <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Top products</h3>
                <TopProducts products={data.top_products} currency={currency} />
              </section>
              <section aria-label="Low stock" className="rounded-lg border p-4">
                <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Low stock</h3>
                <LowStock items={data.low_stock} />
              </section>
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
              <section aria-label="Today orders" className="rounded-lg border p-4">
                <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Today&apos;s orders</h3>
                <TodayOrders orders={data.today_orders ?? []} />
              </section>
              <section aria-label="Top customers" className="rounded-lg border p-4">
                <h3 className="mb-3 text-xs font-semibold uppercase tracking-wide text-muted-foreground">Top customers</h3>
                <TopCustomers customers={data.top_customers ?? []} currency={currency} />
              </section>
            </div>
          </div>
        ) : null}
      </CardContent>
    </Card>
  );
}
