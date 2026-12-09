"use client";

/**
 * Product Auctions admin (siro/product-auctions): auction list with
 * lifecycle actions (publish / cancel / close now / delete draft),
 * draft editor with product picker, bid history, and settings
 * (payment window, unpaid-win action, notifications). All copy comes
 * from the admin locale dictionaries (en/vi/de/ja/zh parity); amounts
 * are entered in major units and sent as integer minor units.
 */

import { useCallback, useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { RoleGate } from "@/components/capability-gate";
import { useI18n } from "@/lib/i18n";
import { formatMinor, fromMinor, toMinor } from "@/lib/utils";
import { toast } from "@/hooks/use-toast";
import {
  productAuctionsService,
  type AdminAuction,
  type AuctionBid,
  type AuctionProduct,
  type AuctionSettings,
  type ExpiryAction,
} from "@/services/product-auctions.service";

const selectClass = "flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";

type Draft = {
  id: string;
  productId: string;
  variantId: string;
  productLabel: string;
  title: string;
  startPrice: string;
  reservePrice: string;
  bidIncrement: string;
  startsAt: string;
  endsAt: string;
  antiSniping: string;
  extension: string;
};

function scopeCurrency(): string {
  if (typeof window === "undefined") return "USD";
  return localStorage.getItem("siro_currency") || "USD";
}

/** "2026-12-07 10:00:00" -> datetime-local value. */
function toLocalInput(value: string): string {
  return value.replace(" ", "T").slice(0, 16);
}

function emptyDraft(settings: AuctionSettings | null): Draft {
  const now = new Date();
  const end = new Date(now.getTime() + 3 * 24 * 3600 * 1000);
  const fmt = (d: Date) => {
    const pad = (n: number) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
  };
  return {
    id: "",
    productId: "",
    variantId: "",
    productLabel: "",
    title: "",
    startPrice: "",
    reservePrice: "",
    bidIncrement: "",
    startsAt: fmt(now),
    endsAt: fmt(end),
    antiSniping: String(settings?.default_anti_sniping_minutes ?? 5),
    extension: String(settings?.default_extension_minutes ?? 5),
  };
}

function ProductAuctionsPage() {
  const { t } = useI18n();
  const currency = scopeCurrency();
  const [auctions, setAuctions] = useState<AdminAuction[]>([]);
  const [settings, setSettings] = useState<AuctionSettings | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [statusFilter, setStatusFilter] = useState("");
  const [draft, setDraft] = useState<Draft | null>(null);
  const [saving, setSaving] = useState(false);
  const [productQuery, setProductQuery] = useState("");
  const [products, setProducts] = useState<AuctionProduct[]>([]);
  const [bidsFor, setBidsFor] = useState<string>("");
  const [bids, setBids] = useState<AuctionBid[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loadingMore, setLoadingMore] = useState(false);

  const reload = useCallback(async () => {
    setLoading(true);
    try {
      const [page, currentSettings] = await Promise.all([
        productAuctionsService.auctions(statusFilter || undefined),
        productAuctionsService.settings(),
      ]);
      setAuctions(page.auctions);
      setNextCursor(page.nextCursor);
      setSettings(currentSettings);
      setLoadError(false);
    } catch {
      setLoadError(true);
    } finally {
      setLoading(false);
    }
  }, [statusFilter]);

  useEffect(() => {
    void reload();
  }, [reload]);

  const settlementLabel = (value: string): string => {
    switch (value) {
      case "awaiting_payment": return t("productAuctions.settlementAwaitingPayment");
      case "awaiting_verification": return t("productAuctions.settlementAwaitingVerification");
      case "offered_next": return t("productAuctions.settlementOfferedNext");
      case "paid": return t("productAuctions.settlementPaid");
      case "expired": return t("productAuctions.settlementExpired");
      case "relisted": return t("productAuctions.settlementRelisted");
      case "no_sale": return t("productAuctions.settlementNoSale");
      case "failed": return t("productAuctions.settlementFailed");
      default: return t("productAuctions.settlementNone");
    }
  };

  const bidStatusLabel = (value: string): string => {
    switch (value) {
      case "active": return t("productAuctions.bidStatusActive");
      case "outbid": return t("productAuctions.bidStatusOutbid");
      case "won": return t("productAuctions.bidStatusWon");
      case "lost": return t("productAuctions.bidStatusLost");
      case "void": return t("productAuctions.bidStatusVoid");
      default: return value;
    }
  };

  /** Server message first; generic copy only when there is none. */
  const failToast = (cause: unknown) => {
    toast({
      title: t("productAuctions.actionFailed"),
      description: cause instanceof Error && cause.message ? cause.message : undefined,
      variant: "destructive",
    });
  };

  const statusLabel = (auction: AdminAuction): string => {
    if (auction.phase === "scheduled") return t("productAuctions.phaseScheduled");
    switch (auction.status) {
      case "draft": return t("productAuctions.statusDraft");
      case "live": return t("productAuctions.statusLive");
      case "ended": return t("productAuctions.statusEnded");
      default: return t("productAuctions.statusCancelled");
    }
  };

  const searchProducts = async () => {
    try {
      const result = await productAuctionsService.products(productQuery);
      setProducts(result.items);
    } catch (cause) {
      failToast(cause);
    }
  };

  const saveDraft = async () => {
    if (!draft) return;
    if (!draft.productId || !draft.variantId) {
      toast({ title: t("productAuctions.selectProduct"), variant: "destructive" });
      return;
    }
    setSaving(true);
    try {
      await productAuctionsService.saveAuction({
        ...(draft.id ? { id: draft.id } : {}),
        product_id: draft.productId,
        variant_id: draft.variantId,
        title: draft.title,
        start_price_minor: toMinor(Number(draft.startPrice), currency),
        reserve_price_minor: draft.reservePrice.trim() === "" ? null : toMinor(Number(draft.reservePrice), currency),
        bid_increment_minor: toMinor(Number(draft.bidIncrement), currency),
        starts_at: draft.startsAt.replace("T", " ") + ":00",
        ends_at: draft.endsAt.replace("T", " ") + ":00",
        anti_sniping_minutes: Number(draft.antiSniping),
        extension_minutes: Number(draft.extension),
      });
      toast({ title: t("productAuctions.saved") });
      setDraft(null);
      setProducts([]);
      await reload();
    } catch (cause) {
      failToast(cause);
    } finally {
      setSaving(false);
    }
  };

  const act = async (action: "publish" | "cancel" | "close" | "delete" | "rejectProof", auction: AdminAuction) => {
    const confirmText =
      action === "delete" ? t("productAuctions.deleteConfirm") : action === "cancel" ? t("productAuctions.cancelConfirm") : action === "close" ? t("productAuctions.closeConfirm") : action === "rejectProof" ? t("productAuctions.rejectProofConfirm") : "";
    if (confirmText && !window.confirm(confirmText)) return;
    try {
      if (action === "publish") await productAuctionsService.publish(auction.id);
      if (action === "cancel") await productAuctionsService.cancel(auction.id, "");
      if (action === "close") await productAuctionsService.close(auction.id);
      if (action === "delete") await productAuctionsService.remove(auction.id);
      if (action === "rejectProof") await productAuctionsService.rejectProof(auction.id);
      toast({
        title:
          action === "publish" ? t("productAuctions.published")
          : action === "cancel" ? t("productAuctions.cancelled")
          : action === "close" ? t("productAuctions.closed")
          : action === "rejectProof" ? t("productAuctions.proofRejected")
          : t("productAuctions.deleted"),
      });
      await reload();
    } catch (cause) {
      failToast(cause);
    }
  };

  const toggleBids = async (auction: AdminAuction) => {
    if (bidsFor === auction.id) {
      setBidsFor("");
      setBids([]);
      return;
    }
    try {
      setBids(await productAuctionsService.bids(auction.id));
      setBidsFor(auction.id);
    } catch (cause) {
      failToast(cause);
    }
  };

  const editDraft = (auction: AdminAuction) => {
    setDraft({
      id: auction.id,
      productId: auction.product_id,
      variantId: auction.variant_id ?? "",
      productLabel: `${auction.product_name} (${auction.sku})`,
      title: auction.title,
      startPrice: String(fromMinor(auction.start_price_minor, auction.currency)),
      reservePrice: auction.reserve_price_minor === null ? "" : String(fromMinor(auction.reserve_price_minor, auction.currency)),
      bidIncrement: String(fromMinor(auction.bid_increment_minor, auction.currency)),
      startsAt: toLocalInput(auction.starts_at),
      endsAt: toLocalInput(auction.ends_at),
      antiSniping: String(auction.anti_sniping_minutes),
      extension: String(auction.extension_minutes),
    });
    setProducts([]);
  };

  const saveSettings = async () => {
    if (!settings) return;
    try {
      const { mail_configured: _ignored, ...input } = settings;
      setSettings(await productAuctionsService.saveSettings(input));
      toast({ title: t("productAuctions.settingsSaved") });
    } catch (cause) {
      failToast(cause);
    }
  };

  const loadMore = async () => {
    if (!nextCursor || loadingMore) return;
    setLoadingMore(true);
    try {
      const page = await productAuctionsService.auctions(statusFilter || undefined, nextCursor);
      setAuctions((prev) => [...prev, ...page.auctions]);
      setNextCursor(page.nextCursor);
    } catch (cause) {
      failToast(cause);
    } finally {
      setLoadingMore(false);
    }
  };

  const renderActions = (auction: AdminAuction) => (
    <div className="flex flex-wrap gap-1 sm:justify-end">
      <Button size="sm" variant="outline" onClick={() => void toggleBids(auction)}>
        {t("productAuctions.bids")}
      </Button>
      {auction.status === "draft" ? (
        <>
          <Button size="sm" variant="outline" onClick={() => editDraft(auction)}>
            {t("productAuctions.editAuction")}
          </Button>
          <Button size="sm" onClick={() => void act("publish", auction)}>
            {t("productAuctions.publish")}
          </Button>
          <Button size="sm" variant="destructive" onClick={() => void act("delete", auction)}>
            {t("productAuctions.deleteAuction")}
          </Button>
        </>
      ) : null}
      {auction.settlement_status === "awaiting_verification" ? (
        <Button size="sm" variant="destructive" onClick={() => void act("rejectProof", auction)}>
          {t("productAuctions.rejectProof")}
        </Button>
      ) : null}
      {auction.status === "live" ? (
        <>
          <Button size="sm" variant="outline" onClick={() => void act("close", auction)}>
            {t("productAuctions.closeNow")}
          </Button>
          <Button size="sm" variant="destructive" onClick={() => void act("cancel", auction)}>
            {t("productAuctions.cancelAuction")}
          </Button>
        </>
      ) : null}
    </div>
  );

  return (
    <div className="space-y-6 p-4 sm:p-6">
      <PageHeader title={t("productAuctions.title")} description={t("productAuctions.description")} />
      {loadError ? (
        <Card>
          <CardContent className="py-6 text-sm text-destructive">{t("productAuctions.loadError")}</CardContent>
        </Card>
      ) : null}

      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3">
          <CardTitle>{t("productAuctions.auctions")}</CardTitle>
          <div className="flex flex-wrap items-center gap-2">
            <select
              aria-label={t("productAuctions.allStatuses")}
              className={selectClass + " w-auto"}
              value={statusFilter}
              onChange={(event) => setStatusFilter(event.target.value)}
            >
              <option value="">{t("productAuctions.allStatuses")}</option>
              <option value="draft">{t("productAuctions.statusDraft")}</option>
              <option value="live">{t("productAuctions.statusLive")}</option>
              <option value="ended">{t("productAuctions.statusEnded")}</option>
              <option value="cancelled">{t("productAuctions.statusCancelled")}</option>
            </select>
            <Button onClick={() => setDraft(emptyDraft(settings))}>{t("productAuctions.newAuction")}</Button>
          </div>
        </CardHeader>
        <CardContent>
          {loading ? (
            <p className="text-sm text-muted-foreground">{t("productAuctions.loading")}</p>
          ) : auctions.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("productAuctions.noAuctions")}</p>
          ) : (
            <>
            <div className="grid gap-3 sm:hidden">
              {auctions.map((auction) => (
                <div key={auction.id} className="rounded-md border p-3">
                  <div className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                      <div className="truncate font-medium">{auction.title}</div>
                      <div className="truncate text-xs text-muted-foreground">
                        {auction.product_name} · {auction.sku}
                      </div>
                    </div>
                    <Badge variant={auction.status === "live" ? "default" : "secondary"}>{statusLabel(auction)}</Badge>
                  </div>
                  <div className="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-sm">
                    <span className="text-muted-foreground">{t("productAuctions.currentBid")}</span>
                    <span>{auction.current_bid_minor === null ? "—" : formatMinor(auction.current_bid_minor, auction.currency)}</span>
                    <span className="text-muted-foreground">{t("productAuctions.bidCount")}</span>
                    <span>{auction.bid_count}</span>
                    <span className="text-muted-foreground">{t("productAuctions.endsAtLabel")}</span>
                    <span>{auction.ends_at}</span>
                    <span className="text-muted-foreground">{t("productAuctions.settlement")}</span>
                    <span>{settlementLabel(auction.settlement_status)}</span>
                  </div>
                  {auction.order_number ? (
                    <div className="mt-1 text-xs text-muted-foreground">
                      {t("productAuctions.order")}: {auction.order_number}
                      {auction.payment_deadline_at ? ` · ${t("productAuctions.paymentDeadline")}: ${auction.payment_deadline_at}` : ""}
                    </div>
                  ) : null}
                  <div className="mt-3">{renderActions(auction)}</div>
                </div>
              ))}
            </div>
            <div className="hidden overflow-x-auto sm:block">
              <Table className="min-w-[720px]">
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("productAuctions.auctionTitle")}</TableHead>
                    <TableHead>{t("productAuctions.status")}</TableHead>
                    <TableHead>{t("productAuctions.currentBid")}</TableHead>
                    <TableHead>{t("productAuctions.bidCount")}</TableHead>
                    <TableHead>{t("productAuctions.endsAtLabel")}</TableHead>
                    <TableHead>{t("productAuctions.settlement")}</TableHead>
                    <TableHead />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {auctions.map((auction) => (
                    <TableRow key={auction.id}>
                      <TableCell className="max-w-[220px]">
                        <div className="truncate font-medium">{auction.title}</div>
                        <div className="truncate text-xs text-muted-foreground">
                          {auction.product_name} · {auction.sku}
                        </div>
                        {auction.order_number ? (
                          <div className="text-xs text-muted-foreground">
                            {t("productAuctions.order")}: {auction.order_number}
                            {auction.payment_deadline_at ? ` · ${t("productAuctions.paymentDeadline")}: ${auction.payment_deadline_at}` : ""}
                          </div>
                        ) : null}
                        {auction.offered_user_id ? (
                          <div className="text-xs text-muted-foreground">
                            {t("productAuctions.offeredTo")} #{auction.offered_user_id}
                          </div>
                        ) : null}
                      </TableCell>
                      <TableCell>
                        <Badge variant={auction.status === "live" ? "default" : "secondary"}>{statusLabel(auction)}</Badge>
                      </TableCell>
                      <TableCell>
                        {auction.current_bid_minor === null
                          ? "—"
                          : formatMinor(auction.current_bid_minor, auction.currency)}
                      </TableCell>
                      <TableCell>{auction.bid_count}</TableCell>
                      <TableCell className="whitespace-nowrap">{auction.ends_at}</TableCell>
                      <TableCell>{settlementLabel(auction.settlement_status)}</TableCell>
                      <TableCell>{renderActions(auction)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            </>
          )}
          {nextCursor ? (
            <div className="mt-4">
              <Button variant="outline" disabled={loadingMore} onClick={() => void loadMore()}>
                {t("productAuctions.loadMore")}
              </Button>
            </div>
          ) : null}
          {bidsFor ? (
            <div className="mt-4 overflow-x-auto">
              {bids.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("productAuctions.noBids")}</p>
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>{t("productAuctions.bidder")}</TableHead>
                      <TableHead>{t("productAuctions.amount")}</TableHead>
                      <TableHead>{t("productAuctions.bidStatus")}</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {bids.map((bid) => (
                      <TableRow key={bid.id}>
                        <TableCell className="max-w-[260px] truncate">
                          {bid.bidder_name} · {bid.bidder_email}
                        </TableCell>
                        <TableCell>{formatMinor(bid.amount_minor, currency)}</TableCell>
                        <TableCell>{bidStatusLabel(bid.status)}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
            </div>
          ) : null}
        </CardContent>
      </Card>

      {draft ? (
        <Card>
          <CardHeader>
            <CardTitle>{draft.id ? t("productAuctions.editAuction") : t("productAuctions.newAuction")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="space-y-2">
              <label className={labelClass} htmlFor="auction-product-search">{t("productAuctions.product")}</label>
              <div className="flex flex-col gap-2 sm:flex-row">
                <Input
                  id="auction-product-search"
                  placeholder={t("productAuctions.searchProduct")}
                  value={productQuery}
                  onChange={(event) => setProductQuery(event.target.value)}
                />
                <Button type="button" variant="outline" onClick={() => void searchProducts()}>
                  {t("productAuctions.searchProduct")}
                </Button>
              </div>
              {draft.productLabel ? (
                <p className="text-sm text-muted-foreground">{draft.productLabel}</p>
              ) : null}
              {products.length > 0 ? (
                <ul className="divide-y rounded-md border">
                  {products.map((product) => (
                    <li key={product.variant_id}>
                      <button
                        type="button"
                        className="flex w-full flex-wrap items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-muted"
                        onClick={() => {
                          setDraft({
                            ...draft,
                            productId: product.product_id,
                            variantId: product.variant_id,
                            productLabel: `${product.name} (${product.sku})`,
                            title: draft.title || product.name,
                          });
                          setProducts([]);
                        }}
                      >
                        <span className="min-w-0 truncate">
                          {product.name} · {product.sku}
                        </span>
                        <span className="text-muted-foreground">
                          {formatMinor(product.price_minor, product.currency)} · {product.available} {t("productAuctions.available")}
                        </span>
                      </button>
                    </li>
                  ))}
                </ul>
              ) : null}
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
              <div className="space-y-2 sm:col-span-2">
                <label className={labelClass} htmlFor="auction-title">{t("productAuctions.auctionTitle")}</label>
                <Input id="auction-title" value={draft.title} onChange={(e) => setDraft({ ...draft, title: e.target.value })} />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-start">{t("productAuctions.startPrice")}</label>
                <Input id="auction-start" inputMode="decimal" value={draft.startPrice} onChange={(e) => setDraft({ ...draft, startPrice: e.target.value })} />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-reserve">{t("productAuctions.reservePrice")}</label>
                <Input id="auction-reserve" inputMode="decimal" value={draft.reservePrice} onChange={(e) => setDraft({ ...draft, reservePrice: e.target.value })} />
                <p className="text-xs text-muted-foreground">{t("productAuctions.reserveHelp")}</p>
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-increment">{t("productAuctions.bidIncrement")}</label>
                <Input id="auction-increment" inputMode="decimal" value={draft.bidIncrement} onChange={(e) => setDraft({ ...draft, bidIncrement: e.target.value })} />
              </div>
              <div className="space-y-2">
                <label className={labelClass}>{t("productAuctions.currency")}</label>
                <p className="flex h-9 items-center text-sm">{currency}</p>
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-starts">{t("productAuctions.startsAt")}</label>
                <Input id="auction-starts" type="datetime-local" value={draft.startsAt} onChange={(e) => setDraft({ ...draft, startsAt: e.target.value })} />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-ends">{t("productAuctions.endsAt")}</label>
                <Input id="auction-ends" type="datetime-local" value={draft.endsAt} onChange={(e) => setDraft({ ...draft, endsAt: e.target.value })} />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-anti">{t("productAuctions.antiSniping")}</label>
                <Input id="auction-anti" inputMode="numeric" value={draft.antiSniping} onChange={(e) => setDraft({ ...draft, antiSniping: e.target.value })} />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-ext">{t("productAuctions.extension")}</label>
                <Input id="auction-ext" inputMode="numeric" value={draft.extension} onChange={(e) => setDraft({ ...draft, extension: e.target.value })} />
              </div>
            </div>
            <p className="text-xs text-muted-foreground">{t("productAuctions.moneyHelp").replace("{currency}", currency)}</p>
            <div className="flex flex-wrap gap-2">
              <Button disabled={saving} onClick={() => void saveDraft()}>
                {saving ? t("productAuctions.saving") : t("productAuctions.save")}
              </Button>
              <Button variant="outline" onClick={() => setDraft(null)}>
                {t("productAuctions.cancelEdit")}
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}

      {settings ? (
        <Card>
          <CardHeader>
            <CardTitle>{t("productAuctions.settings")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <p className="text-sm text-muted-foreground">
              {settings.mail_configured ? t("productAuctions.mailConfigured") : t("productAuctions.mailNotConfigured")}
            </p>
            <div className="grid gap-4 sm:grid-cols-2">
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={settings.enabled}
                  onChange={(e) => setSettings({ ...settings, enabled: e.target.checked })}
                />
                {t("productAuctions.enabled")}
              </label>
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={settings.notify_winner}
                  onChange={(e) => setSettings({ ...settings, notify_winner: e.target.checked })}
                />
                {t("productAuctions.notifyWinner")}
              </label>
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={settings.notify_outbid}
                  onChange={(e) => setSettings({ ...settings, notify_outbid: e.target.checked })}
                />
                {t("productAuctions.notifyOutbid")}
              </label>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-pay-window">{t("productAuctions.paymentWindow")}</label>
                <Input
                  id="auction-pay-window"
                  inputMode="numeric"
                  value={String(settings.payment_window_hours)}
                  onChange={(e) => setSettings({ ...settings, payment_window_hours: Number(e.target.value) })}
                />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-expiry">{t("productAuctions.expiryAction")}</label>
                <select
                  id="auction-expiry"
                  className={selectClass}
                  value={settings.expiry_action}
                  onChange={(e) => setSettings({ ...settings, expiry_action: e.target.value as ExpiryAction })}
                >
                  <option value="offer_next">{t("productAuctions.expiryOfferNext")}</option>
                  <option value="relist">{t("productAuctions.expiryRelist")}</option>
                  <option value="none">{t("productAuctions.expiryNone")}</option>
                </select>
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-relist">{t("productAuctions.relistDuration")}</label>
                <Input
                  id="auction-relist"
                  inputMode="numeric"
                  value={String(settings.relist_duration_hours)}
                  onChange={(e) => setSettings({ ...settings, relist_duration_hours: Number(e.target.value) })}
                />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-def-anti">{t("productAuctions.defaultAntiSniping")}</label>
                <Input
                  id="auction-def-anti"
                  inputMode="numeric"
                  value={String(settings.default_anti_sniping_minutes)}
                  onChange={(e) => setSettings({ ...settings, default_anti_sniping_minutes: Number(e.target.value) })}
                />
              </div>
              <div className="space-y-2">
                <label className={labelClass} htmlFor="auction-def-ext">{t("productAuctions.defaultExtension")}</label>
                <Input
                  id="auction-def-ext"
                  inputMode="numeric"
                  value={String(settings.default_extension_minutes)}
                  onChange={(e) => setSettings({ ...settings, default_extension_minutes: Number(e.target.value) })}
                />
              </div>
            </div>
            <Button onClick={() => void saveSettings()}>{t("productAuctions.saveSettings")}</Button>
          </CardContent>
        </Card>
      ) : null}
    </div>
  );
}

export default function ProductAuctionsAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <ProductAuctionsPage />
    </RoleGate>
  );
}
