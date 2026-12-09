"use client";

import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { PageHeader } from "@/components/page-header";
import { RoleGate } from "@/components/capability-gate";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Badge } from "@/components/ui/badge";
import { ApiState } from "@/modules/merchant/api-state";
import { useI18n } from "@/providers/i18n-provider";
import { formatMinor, toMinor, fromMinor } from "@/lib/utils";
import {
  posService,
  type PosCustomer,
  type PosProduct,
  type PosReceipt,
  type PosSettings,
  type PosSummary,
  type PosTransaction,
} from "@/services/pos.service";
import { addToCart, cartTotals, cashChange, overStockLines, setLineQty, type PosCartLine } from "@/modules/pos/cart";
import { idempotencyKey } from "@/services/merchant.service";

/** Server message for a failed mutation (till operator needs the reason). */
function mutationErrorText(error: unknown, fallback: string): string {
  const candidate = error as { message?: unknown; data?: { message?: unknown }; response?: { data?: { message?: unknown } } };
  for (const value of [candidate?.data?.message, candidate?.response?.data?.message, candidate?.message]) {
    if (typeof value === "string" && value.trim() !== "") return value;
  }
  return fallback;
}

export default function PosPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <PosContent />
    </RoleGate>
  );
}

function PosContent() {
  const { t } = useI18n();
  const [settings, setSettings] = useState<PosSettings | null>(null);
  const [error, setError] = useState<unknown>();
  const [mutationError, setMutationError] = useState("");
  const [notice, setNotice] = useState("");
  const [query, setQuery] = useState("");
  const [products, setProducts] = useState<PosProduct[]>([]);
  const [searching, setSearching] = useState(false);
  const [cart, setCart] = useState<PosCartLine[]>([]);
  const [discountPercent, setDiscountPercent] = useState(0);
  const [customerQuery, setCustomerQuery] = useState("");
  const [customers, setCustomers] = useState<PosCustomer[]>([]);
  const [customer, setCustomer] = useState<PosCustomer | null>(null);
  const [paymentMethod, setPaymentMethod] = useState<"cash" | "card">("cash");
  const [tendered, setTendered] = useState("");
  const [busy, setBusy] = useState(false);
  const [receipt, setReceipt] = useState<PosReceipt | null>(null);
  const [history, setHistory] = useState<PosTransaction[]>([]);
  const [summary, setSummary] = useState<PosSummary | null>(null);
  const [sideState, setSideState] = useState<"loading" | "ready" | "error">("loading");
  const [barcodeTarget, setBarcodeTarget] = useState<PosProduct | null>(null);
  const [barcode, setBarcode] = useState("");
  const searchRef = useRef<HTMLInputElement>(null);
  // Latest-wins guards: a slow earlier search must not overwrite the
  // results of the query the operator is actually looking at.
  const searchSeq = useRef(0);
  const customerSeq = useRef(0);
  // One idempotency key per sale body: retrying the same sale replays
  // server-side; changing the cart/tender starts a genuinely new sale.
  const saleKeyRef = useRef<{ signature: string; key: string } | null>(null);

  const currency = settings?.currency ?? "VND";
  const totals = useMemo(() => cartTotals(cart, discountPercent), [cart, discountPercent]);
  const tenderedMinor = tendered.trim() === "" ? null : toMinor(Number(tendered) || 0, currency);
  const change = paymentMethod === "cash" ? cashChange(totals.grandTotalMinor, tenderedMinor) : null;
  const overStock = overStockLines(cart);
  const maxDiscount = settings?.max_discount_percent ?? 100;

  const refreshSide = useCallback(() => {
    setSideState((state) => (state === "ready" ? state : "loading"));
    Promise.all([posService.transactions(), posService.summary()])
      .then(([transactions, summaryResult]) => {
        setHistory(transactions.items);
        setSummary(summaryResult);
        setSideState("ready");
      })
      .catch(() => setSideState("error"));
  }, []);

  const loadSettings = useCallback(() => {
    setError(undefined);
    posService.settings().then(setSettings).catch(setError);
  }, []);

  useEffect(loadSettings, [loadSettings]);
  useEffect(refreshSide, [refreshSide]);

  const search = useCallback((q: string) => {
    const seq = ++searchSeq.current;
    setSearching(true);
    posService.products(q)
      .then((r) => {
        if (searchSeq.current === seq) setProducts(r.items);
      })
      .catch((e) => {
        if (searchSeq.current === seq) setError(e);
      })
      .finally(() => {
        if (searchSeq.current === seq) setSearching(false);
      });
  }, []);

  useEffect(() => {
    const timer = window.setTimeout(() => search(query), 250);
    return () => window.clearTimeout(timer);
  }, [query, search]);

  useEffect(() => {
    if (customerQuery.trim() === "") {
      setCustomers([]);
      return;
    }
    const seq = ++customerSeq.current;
    const timer = window.setTimeout(() => {
      posService.customers(customerQuery)
        .then((r) => {
          if (customerSeq.current === seq) setCustomers(r.items);
        })
        .catch(() => undefined);
    }, 250);
    return () => window.clearTimeout(timer);
  }, [customerQuery]);

  const completeSale = async () => {
    if (cart.length === 0 || busy || !settings) return;
    setBusy(true);
    setMutationError("");
    setNotice("");
    const input = {
      items: cart.map((line) => ({ variant_id: line.variantId, qty: line.qty })),
      discount_percent: totals.discountPercent,
      customer_id: customer?.id ?? null,
      payment_method: paymentMethod,
      tendered_minor: paymentMethod === "cash" ? tenderedMinor : null,
    };
    const signature = JSON.stringify(input);
    if (saleKeyRef.current?.signature !== signature) {
      saleKeyRef.current = { signature, key: idempotencyKey() };
    }
    try {
      const done = await posService.createSale(input, saleKeyRef.current.key);
      saleKeyRef.current = null;
      setReceipt(done);
      setCart([]);
      setDiscountPercent(0);
      setCustomer(null);
      setCustomerQuery("");
      setTendered("");
      setNotice(`${t("pos.saleDone")} · ${done.order_number}`);
      refreshSide();
      search(query);
    } catch (e) {
      // Keep saleKeyRef: if the sale actually committed but the
      // response was lost, retrying replays instead of double-selling.
      setMutationError(mutationErrorText(e, t("errors.unknown")));
    } finally {
      setBusy(false);
    }
  };

  const saveBarcode = async () => {
    if (!barcodeTarget || barcode.trim() === "") return;
    setBusy(true);
    setMutationError("");
    try {
      await posService.saveBarcode(barcodeTarget.variant_id, barcode.trim());
      setNotice(`${t("pos.barcodeSaved")} · ${barcode.trim()} → ${barcodeTarget.sku}`);
      setBarcode("");
      search(query);
    } catch (e) {
      setMutationError(mutationErrorText(e, t("errors.unknown")));
    } finally {
      setBusy(false);
    }
  };

  const showReceipt = async (id: string) => {
    try {
      setMutationError("");
      setReceipt(await posService.receipt(id));
    } catch (e) {
      setMutationError(mutationErrorText(e, t("errors.unknown")));
    }
  };

  const money = (minor: number, cur = currency) => formatMinor(minor, cur);
  // The server stores an English walk-in label; localize it on screen
  // and on the printed receipt instead of leaking it into every locale.
  const customerLabel = (item: { customer_id: string | null; customer_label: string }) =>
    item.customer_id === null ? t("pos.walkIn") : item.customer_label;

  return (
    <div className="space-y-5">
      <div className="no-print">
        <PageHeader title={t("pos.title")} description={t("pos.description")} />
      </div>
      {notice && <p role="status" className="no-print rounded-md border bg-muted px-3 py-2 text-sm">{notice}</p>}
      {mutationError && (
        <p role="alert" className="no-print rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm">
          {mutationError}
        </p>
      )}
      {error ? <div className="no-print"><ApiState error={error} onRetry={loadSettings} /></div> : null}
      {settings && !settings.enabled && (
        <p role="alert" className="no-print rounded-md border px-3 py-2 text-sm">{t("pos.disabled")}</p>
      )}

      <div className="no-print grid min-w-0 gap-4 xl:grid-cols-3">
        <Card className="min-w-0 xl:col-span-1">
          <CardHeader><CardTitle>{t("pos.searchLabel")}</CardTitle></CardHeader>
          <CardContent className="space-y-3">
            <Input
              ref={searchRef}
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder={t("pos.searchPlaceholder")}
              aria-label={t("pos.searchLabel")}
              autoFocus
              onKeyDown={(e) => {
                // Scanner flow: Enter adds the single exact match.
                if (e.key === "Enter" && products.length === 1) {
                  setCart((lines) => addToCart(lines, products[0]));
                  setQuery("");
                }
              }}
            />
            {searching && <p className="text-sm text-muted-foreground">…</p>}
            {!searching && products.length === 0 && (
              <p className="text-sm text-muted-foreground">{t("pos.noProducts")}</p>
            )}
            <ul className="divide-y">
              {products.map((product) => (
                <li key={product.variant_id} className="flex flex-wrap items-center gap-2 py-2">
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{product.name}</p>
                    <p className="truncate text-xs text-muted-foreground">
                      {product.sku}
                      {product.barcode ? ` · ${product.barcode}` : ""} · {product.available} {t("pos.inStock")}
                    </p>
                  </div>
                  <span className="text-sm">{money(product.price_minor, product.currency)}</span>
                  <Button size="sm" variant="outline" onClick={() => setBarcodeTarget(product)}>
                    {t("pos.barcodeLabel")}
                  </Button>
                  <Button size="sm" onClick={() => setCart((lines) => addToCart(lines, product))}>
                    {t("pos.add")}
                  </Button>
                </li>
              ))}
            </ul>
            <div className="space-y-2 border-t pt-3">
              <p className="text-sm font-medium">{t("pos.barcodeTitle")}</p>
              <p className="text-xs text-muted-foreground">{t("pos.barcodeHint")}</p>
              <p className="text-sm">
                {barcodeTarget ? `${barcodeTarget.name} (${barcodeTarget.sku})` : "—"}
              </p>
              <div className="flex gap-2">
                <Input
                  value={barcode}
                  onChange={(e) => setBarcode(e.target.value)}
                  placeholder={t("pos.barcodeLabel")}
                  aria-label={t("pos.barcodeLabel")}
                />
                <Button size="sm" onClick={saveBarcode} disabled={!barcodeTarget || barcode.trim() === "" || busy}>
                  {t("pos.saveBarcode")}
                </Button>
              </div>
            </div>
          </CardContent>
        </Card>

        <Card className="min-w-0 xl:col-span-1">
          <CardHeader><CardTitle>{t("pos.cartTitle")}</CardTitle></CardHeader>
          <CardContent className="space-y-3">
            {cart.length === 0 && <p className="text-sm text-muted-foreground">{t("pos.cartEmpty")}</p>}
            <ul className="divide-y">
              {cart.map((line) => (
                <li key={line.variantId} className="flex flex-wrap items-center gap-2 py-2">
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{line.name}</p>
                    <p className="truncate text-xs text-muted-foreground">
                      {line.sku} · {money(line.priceMinor)}
                    </p>
                  </div>
                  <Label className="sr-only" htmlFor={`qty-${line.variantId}`}>{t("pos.qty")}</Label>
                  <QtyInput
                    id={`qty-${line.variantId}`}
                    qty={line.qty}
                    onCommit={(qty) => setCart((lines) => setLineQty(lines, line.variantId, qty))}
                  />
                  <span className="w-24 text-right text-sm">{money(line.priceMinor * line.qty)}</span>
                  <Button size="sm" variant="ghost" onClick={() => setCart((lines) => setLineQty(lines, line.variantId, 0))}>
                    {t("pos.remove")}
                  </Button>
                </li>
              ))}
            </ul>
            {overStock.length > 0 && (
              <p role="alert" className="text-sm text-muted-foreground">{t("pos.overStock")}</p>
            )}
            <div className="flex items-center gap-2">
              <Label htmlFor="pos-discount">{t("pos.discountLabel")} (≤ {maxDiscount}%)</Label>
              <Input
                id="pos-discount"
                type="number"
                min={0}
                max={maxDiscount}
                className="w-24"
                value={discountPercent}
                onChange={(e) => setDiscountPercent(Math.max(0, Math.min(maxDiscount, Number(e.target.value) || 0)))}
              />
            </div>
            <dl className="space-y-1 border-t pt-3 text-sm">
              <div className="flex justify-between"><dt>{t("pos.subtotal")}</dt><dd>{money(totals.subtotalMinor)}</dd></div>
              <div className="flex justify-between">
                <dt>{t("pos.discount")} ({totals.discountPercent}%)</dt><dd>−{money(totals.discountMinor)}</dd>
              </div>
              <div className="flex justify-between text-base font-semibold">
                <dt>{t("pos.grandTotal")}</dt><dd>{money(totals.grandTotalMinor)}</dd>
              </div>
            </dl>
          </CardContent>
        </Card>

        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader><CardTitle>{t("pos.customerTitle")}</CardTitle></CardHeader>
            <CardContent className="space-y-3">
              {customer ? (
                <div className="flex items-center gap-2">
                  <Badge>{customer.name || customer.email}</Badge>
                  <span className="text-sm text-muted-foreground">{customer.email}</span>
                  <Button size="sm" variant="ghost" onClick={() => setCustomer(null)}>{t("pos.walkIn")}</Button>
                </div>
              ) : (
                <>
                  <p className="text-sm">{t("pos.walkIn")}</p>
                  <Input
                    value={customerQuery}
                    onChange={(e) => setCustomerQuery(e.target.value)}
                    placeholder={t("pos.customerSearchPlaceholder")}
                    aria-label={t("pos.customerTitle")}
                  />
                  <ul className="divide-y">
                    {customers.map((item) => (
                      <li key={item.id} className="py-1">
                        <button
                          type="button"
                          className="w-full text-left text-sm hover:underline"
                          onClick={() => { setCustomer(item); setCustomers([]); setCustomerQuery(""); }}
                        >
                          {item.name || item.email} <span className="text-muted-foreground">{item.email}</span>
                        </button>
                      </li>
                    ))}
                  </ul>
                </>
              )}
            </CardContent>
          </Card>

          <Card>
            <CardHeader><CardTitle>{t("pos.paymentTitle")}</CardTitle></CardHeader>
            <CardContent className="space-y-3">
              <div className="flex gap-2" role="group" aria-label={t("pos.paymentTitle")}>
                <Button
                  variant={paymentMethod === "cash" ? "default" : "outline"}
                  onClick={() => setPaymentMethod("cash")}
                >
                  {t("pos.cash")}
                </Button>
                <Button
                  variant={paymentMethod === "card" ? "default" : "outline"}
                  onClick={() => setPaymentMethod("card")}
                >
                  {t("pos.card")}
                </Button>
              </div>
              {paymentMethod === "card" && (
                <p className="text-sm text-muted-foreground">{t("pos.cardNote")}</p>
              )}
              {paymentMethod === "cash" && (
                <div className="space-y-2">
                  <Label htmlFor="pos-tendered">{t("pos.tenderedLabel")} ({currency})</Label>
                  <Input
                    id="pos-tendered"
                    type="number"
                    min={0}
                    value={tendered}
                    placeholder={String(fromMinor(totals.grandTotalMinor, currency))}
                    onChange={(e) => setTendered(e.target.value)}
                  />
                  {tenderedMinor !== null && change === null && cart.length > 0 && (
                    <p role="alert" className="text-sm">{t("pos.tenderedShort")}</p>
                  )}
                  {change !== null && (
                    <p className="text-sm font-medium">{t("pos.change")}: {money(change)}</p>
                  )}
                </div>
              )}
              <Button
                className="w-full"
                size="lg"
                disabled={
                  // No sale until settings load: the scope currency (and
                  // therefore tendered conversion) is unknown before then.
                  busy || cart.length === 0 || settings === null || !settings.enabled ||
                  (paymentMethod === "cash" && tenderedMinor !== null && change === null)
                }
                onClick={completeSale}
              >
                {busy ? t("pos.selling") : `${t("pos.completeSale")} · ${money(totals.grandTotalMinor)}`}
              </Button>
            </CardContent>
          </Card>
        </div>
      </div>

      {receipt && (
        <Card className="print-area">
          <CardHeader className="no-print flex flex-row items-center justify-between">
            <CardTitle>{t("pos.receiptTitle")} · {receipt.order_number}</CardTitle>
            <div className="flex gap-2">
              <Button size="sm" variant="outline" onClick={() => window.print()}>{t("pos.printReceipt")}</Button>
              <Button size="sm" onClick={() => { setReceipt(null); searchRef.current?.focus(); }}>
                {t("pos.newSale")}
              </Button>
            </div>
          </CardHeader>
          <CardContent>
            <div className="print-doc mx-auto max-w-md space-y-2 text-sm">
              {receipt.receipt_header && <p className="text-center font-semibold">{receipt.receipt_header}</p>}
              <p className="text-center font-semibold">{t("pos.receiptTitle")}</p>
              <p>{t("pos.order")}: {receipt.order_number} · {receipt.created_at}</p>
              <p>{t("pos.customer")}: {customerLabel(receipt)}</p>
              <p>{t("pos.operator")}: {receipt.operator_label || receipt.operator_id}</p>
              <table className="print-table w-full">
                <thead>
                  <tr>
                    <th scope="col" className="text-left">{t("pos.cartTitle")}</th>
                    <th scope="col" className="text-right">{t("pos.qty")}</th>
                    <th scope="col" className="text-right">{t("pos.grandTotal")}</th>
                  </tr>
                </thead>
                <tbody>
                  {receipt.lines.map((line) => (
                    <tr key={line.variant_id}>
                      <td>{line.name} ({line.sku})</td>
                      <td className="text-right">{line.qty} × {money(line.unit_price_minor, receipt.currency)}</td>
                      <td className="text-right">{money(line.line_total_minor, receipt.currency)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <dl className="space-y-1">
                <div className="flex justify-between"><dt>{t("pos.subtotal")}</dt><dd>{money(receipt.subtotal_minor, receipt.currency)}</dd></div>
                {receipt.discount_minor > 0 && (
                  <div className="flex justify-between">
                    <dt>{t("pos.discount")} ({receipt.discount_percent}%)</dt>
                    <dd>−{money(receipt.discount_minor, receipt.currency)}</dd>
                  </div>
                )}
                <div className="flex justify-between font-semibold">
                  <dt>{t("pos.grandTotal")}</dt><dd>{money(receipt.grand_total_minor, receipt.currency)}</dd>
                </div>
                <div className="flex justify-between">
                  <dt>{t("pos.paymentTitle")}</dt>
                  <dd>{receipt.payment_method === "cash" ? t("pos.cash") : t("pos.card")}</dd>
                </div>
                {receipt.tendered_minor !== null && (
                  <>
                    <div className="flex justify-between"><dt>{t("pos.tenderedLabel")}</dt><dd>{money(receipt.tendered_minor, receipt.currency)}</dd></div>
                    <div className="flex justify-between"><dt>{t("pos.change")}</dt><dd>{money(receipt.change_minor, receipt.currency)}</dd></div>
                  </>
                )}
              </dl>
              {receipt.receipt_footer && <p className="text-center">{receipt.receipt_footer}</p>}
            </div>
          </CardContent>
        </Card>
      )}

      <div className="no-print grid min-w-0 gap-4 lg:grid-cols-2">
        <Card className="min-w-0">
          <CardHeader><CardTitle>{t("pos.historyTitle")}</CardTitle></CardHeader>
          <CardContent>
            {sideState === "loading" && <p className="text-sm text-muted-foreground">{t("common.loading")}</p>}
            {sideState === "error" && (
              <div className="space-y-2">
                <p role="alert" className="text-sm">{t("pos.sideLoadError")}</p>
                <Button size="sm" variant="outline" onClick={refreshSide}>{t("common.tryAgain")}</Button>
              </div>
            )}
            {sideState === "ready" && history.length === 0 && (
              <p className="text-sm text-muted-foreground">{t("pos.historyEmpty")}</p>
            )}
            <ul className="divide-y">
              {history.map((item) => (
                <li key={item.id} className="flex flex-wrap items-center gap-2 py-2 text-sm">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{item.order_number} · {customerLabel(item)}</p>
                    <p className="truncate text-xs text-muted-foreground">
                      {item.created_at} · {item.operator_label || item.operator_id} ·{" "}
                      {item.payment_method === "cash" ? t("pos.cash") : t("pos.card")}
                    </p>
                  </div>
                  <span>{money(item.grand_total_minor, item.currency)}</span>
                  <Button size="sm" variant="outline" onClick={() => showReceipt(item.id)}>
                    {t("pos.reprint")}
                  </Button>
                </li>
              ))}
            </ul>
          </CardContent>
        </Card>

        <Card className="min-w-0">
          <CardHeader><CardTitle>{t("pos.summaryTitle")}</CardTitle></CardHeader>
          <CardContent className="space-y-3 text-sm">
            {sideState === "loading" && <p className="text-muted-foreground">{t("common.loading")}</p>}
            {sideState === "error" && (
              <div className="space-y-2">
                <p role="alert">{t("pos.sideLoadError")}</p>
                <Button size="sm" variant="outline" onClick={refreshSide}>{t("common.tryAgain")}</Button>
              </div>
            )}
            {sideState === "ready" && summary && (
              <>
                <dl className="space-y-1">
                  <div className="flex justify-between"><dt>{t("pos.salesCount")}</dt><dd>{summary.count}</dd></div>
                  <div className="flex justify-between"><dt>{t("pos.cashTotal")}</dt><dd>{money(summary.by_payment_method.cash.grand_total_minor, summary.currency)}</dd></div>
                  <div className="flex justify-between"><dt>{t("pos.cardTotal")}</dt><dd>{money(summary.by_payment_method.card.grand_total_minor, summary.currency)}</dd></div>
                  <div className="flex justify-between font-semibold"><dt>{t("pos.grandTotal")}</dt><dd>{money(summary.grand_total_minor, summary.currency)}</dd></div>
                </dl>
                <p className="font-medium">{t("pos.byOperator")}</p>
                <ul className="divide-y">
                  {summary.by_operator.map((operator) => (
                    <li key={operator.operator_id} className="flex justify-between py-1">
                      <span>{operator.operator_label || operator.operator_id} · {operator.count}</span>
                      <span>
                        {t("pos.cash")} {money(operator.cash_total_minor, summary.currency)} ·{" "}
                        {t("pos.card")} {money(operator.card_total_minor, summary.currency)}
                      </span>
                    </li>
                  ))}
                </ul>
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </div>
  );
}

/**
 * Quantity field with a local draft: clearing the field to retype must
 * not delete the cart line (the controlled value only commits a valid
 * quantity; blur restores the committed value).
 */
function QtyInput({ id, qty, onCommit }: { id: string; qty: number; onCommit: (qty: number) => void }) {
  const [draft, setDraft] = useState<string | null>(null);
  return (
    <Input
      id={id}
      type="number"
      min={0}
      max={999}
      className="w-20"
      value={draft ?? qty}
      onChange={(e) => {
        setDraft(e.target.value);
        const value = Number(e.target.value);
        if (e.target.value.trim() !== "" && Number.isFinite(value) && value >= 1) {
          onCommit(value);
        }
      }}
      onBlur={() => setDraft(null)}
    />
  );
}
