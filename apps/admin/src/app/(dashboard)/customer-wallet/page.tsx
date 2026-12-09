"use client";

/**
 * Customer Wallet admin (siro/customer-wallet): per-scope settings,
 * outstanding-balance overview, wallet list with ledger drill-down
 * (including the ledger-sum reconciliation proof), and staff
 * credit/adjust with a mandatory reason. Amounts are typed in major
 * units and converted to integer minor units before sending; the
 * backend ledger stays the source of truth. All copy comes from the
 * admin locale dictionaries (en/vi/de/ja/zh parity).
 */

import { useCallback, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { RoleGate } from "@/components/capability-gate";
import { useI18n } from "@/lib/i18n";
import type { TranslationKey } from "@/providers/i18n-provider";
import { toast } from "@/hooks/use-toast";
import { formatMinor, toMinor } from "@/lib/utils";
import {
  customerWalletService,
  type WalletDetail,
  type WalletOverview,
  type WalletRow,
  type WalletSettings,
} from "@/services/customer-wallet.service";

const labelClass = "text-sm font-medium";
const selectClass = "flex h-9 w-full min-w-32 rounded-md border border-input bg-transparent px-3 text-sm";

const KIND_LABEL_KEYS: Record<string, TranslationKey> = {
  topup_admin: "customerWallet.kindTopupAdmin",
  adjustment: "customerWallet.kindAdjustment",
  order_payment: "customerWallet.kindOrderPayment",
  refund_return: "customerWallet.kindRefundReturn",
  cancel_return: "customerWallet.kindCancelReturn",
  tender_rollback: "customerWallet.kindTenderRollback",
};

/** Parse a typed major amount: accepts 500000, 500.000, 500,000, 12.50, -50. */
function parseAmount(raw: string): number {
  const cleaned = raw.trim().replace(/\s/g, "");
  if (!/^-?\d+(?:[.,]\d+)?$/.test(cleaned)) return Number.NaN;
  const lastSep = Math.max(cleaned.lastIndexOf("."), cleaned.lastIndexOf(","));
  if (lastSep === -1) return Number(cleaned);
  const fraction = cleaned.slice(lastSep + 1);
  // A 3-digit tail after a separator is a thousands group (500.000),
  // not a fraction; anything else is a decimal fraction (12.50).
  if (fraction.length === 3 && !cleaned.startsWith("-0")) {
    return Number(cleaned.replace(/[.,]/g, ""));
  }
  return Number(cleaned.slice(0, lastSep).replace(/[.,]/g, "") + "." + fraction);
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

export default function CustomerWalletPage() {
  const { t } = useI18n();
  const [settings, setSettings] = useState<WalletSettings | null>(null);
  const [overview, setOverview] = useState<WalletOverview | null>(null);
  const [wallets, setWallets] = useState<WalletRow[]>([]);
  const [walletsTotal, setWalletsTotal] = useState(0);
  // One idempotency key per form intent: a retry after a timeout
  // replays the same movement instead of crediting twice. The key
  // rotates only after success or when the form content changes.
  const moveKeyRef = useRef<string>("");
  const moveFingerprintRef = useRef<string>("");
  const [search, setSearch] = useState("");
  const [detail, setDetail] = useState<WalletDetail | null>(null);
  const [busy, setBusy] = useState(false);
  const [customerId, setCustomerId] = useState("");
  const [currency, setCurrency] = useState("VND");
  const [amount, setAmount] = useState("");
  const [reason, setReason] = useState("");

  const load = useCallback(async (term = "") => {
    const [nextSettings, nextOverview, nextWallets] = await Promise.all([
      customerWalletService.settings(),
      customerWalletService.overview(),
      customerWalletService.wallets(term),
    ]);
    setSettings(nextSettings);
    setOverview(nextOverview);
    setWallets(nextWallets.wallets);
    setWalletsTotal(nextWallets.total);
  }, []);

  useEffect(() => {
    load().catch((error: unknown) => {
      toast({ title: errorMessage(error, t("customerWallet.loadError")), variant: "destructive" });
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [load]);

  const saveSettings = async () => {
    if (!settings) return;
    setBusy(true);
    try {
      const saved = await customerWalletService.saveSettings({
        enabled: settings.enabled,
        allow_partial: settings.allow_partial,
      });
      setSettings(saved);
      toast({ title: t("customerWallet.settingsSaved") });
    } catch (error) {
      toast({ title: errorMessage(error, t("customerWallet.saveError")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const openLedger = async (wallet: WalletRow) => {
    setBusy(true);
    try {
      setDetail(await customerWalletService.wallet(wallet.id));
      setCustomerId(wallet.customer_id);
      setCurrency(wallet.currency);
    } catch (error) {
      toast({ title: errorMessage(error, t("customerWallet.loadError")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const move = async (signed: boolean) => {
    const parsed = parseAmount(amount);
    if (
      !customerId.trim() ||
      !reason.trim() ||
      !Number.isFinite(parsed) ||
      parsed === 0 ||
      (!signed && parsed < 0)
    ) {
      toast({ title: t("customerWallet.moveError"), variant: "destructive" });
      return;
    }
    if (!window.confirm(t("customerWallet.confirmMove"))) return;
    const input = {
      customer_id: customerId.trim(),
      currency,
      amount_minor: toMinor(parsed, currency),
      reason: reason.trim(),
    };
    const fingerprint = JSON.stringify({ signed, ...input });
    if (moveFingerprintRef.current !== fingerprint || !moveKeyRef.current) {
      moveFingerprintRef.current = fingerprint;
      moveKeyRef.current = crypto.randomUUID();
    }
    setBusy(true);
    try {
      if (signed) {
        await customerWalletService.adjust(input, moveKeyRef.current);
        toast({ title: t("customerWallet.adjustDone") });
      } else {
        await customerWalletService.credit(input, moveKeyRef.current);
        toast({ title: t("customerWallet.creditDone") });
      }
      moveKeyRef.current = "";
      moveFingerprintRef.current = "";
      setAmount("");
      setReason("");
      await load(search);
      if (detail && detail.wallet.customer_id === input.customer_id) {
        setDetail(await customerWalletService.wallet(detail.wallet.id));
      }
    } catch (error) {
      toast({ title: errorMessage(error, t("customerWallet.moveError")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const loadMore = async () => {
    setBusy(true);
    try {
      const next = await customerWalletService.wallets(search, 50, wallets.length);
      setWallets((current) => [...current, ...next.wallets]);
      setWalletsTotal(next.total);
    } catch (error) {
      toast({ title: errorMessage(error, t("customerWallet.loadError")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  return (
    <RoleGate roles={["owner", "admin"]}>
      <div className="space-y-6 p-4 sm:p-6">
        <PageHeader title={t("customerWallet.title")} description={t("customerWallet.description")} />

        <Card>
          <CardHeader>
            <CardTitle>{t("customerWallet.settingsTitle")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3">
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={settings?.enabled ?? false}
                onChange={(event) =>
                  setSettings((current) => (current ? { ...current, enabled: event.target.checked } : current))
                }
              />
              {t("customerWallet.enabled")}
            </label>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={settings?.allow_partial ?? true}
                onChange={(event) =>
                  setSettings((current) => (current ? { ...current, allow_partial: event.target.checked } : current))
                }
              />
              {t("customerWallet.allowPartial")}
            </label>
            <p className="text-sm text-muted-foreground">{t("customerWallet.topupNote")}</p>
            <Button onClick={saveSettings} disabled={busy || !settings}>
              {t("customerWallet.saveSettings")}
            </Button>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{t("customerWallet.overviewTitle")}</CardTitle>
          </CardHeader>
          <CardContent>
            {overview && overview.totals.length > 0 ? (
              <div className="overflow-x-auto">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>{t("customerWallet.colCurrency")}</TableHead>
                      <TableHead>{t("customerWallet.colWallets")}</TableHead>
                      <TableHead>{t("customerWallet.colLiability")}</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {overview.totals.map((total) => (
                      <TableRow key={total.currency}>
                        <TableCell>{total.currency}</TableCell>
                        <TableCell>{total.wallets}</TableCell>
                        <TableCell>{formatMinor(total.liability_minor, total.currency)}</TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            ) : (
              <p className="text-sm text-muted-foreground">{t("customerWallet.noWallets")}</p>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{t("customerWallet.moveTitle")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3">
            <p className="text-sm text-muted-foreground">{t("customerWallet.moveHelp")}</p>
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="space-y-1">
                <span className={labelClass}>{t("customerWallet.fieldCustomerId")}</span>
                <Input value={customerId} onChange={(event) => setCustomerId(event.target.value)} />
              </label>
              <label className="space-y-1">
                <span className={labelClass}>{t("customerWallet.fieldCurrency")}</span>
                <select className={selectClass} value={currency} onChange={(event) => setCurrency(event.target.value)}>
                  {["VND", "USD", "EUR", "JPY", "CNY"].map((code) => (
                    <option key={code} value={code}>
                      {code}
                    </option>
                  ))}
                </select>
              </label>
              <label className="space-y-1">
                <span className={labelClass}>{t("customerWallet.fieldAmount")}</span>
                <Input inputMode="decimal" value={amount} onChange={(event) => setAmount(event.target.value)} />
              </label>
              <label className="space-y-1">
                <span className={labelClass}>{t("customerWallet.fieldReason")}</span>
                <Input value={reason} onChange={(event) => setReason(event.target.value)} />
              </label>
            </div>
            <p className="text-sm text-muted-foreground">{t("customerWallet.adjustHelp")}</p>
            <div className="flex flex-wrap gap-2">
              <Button onClick={() => move(false)} disabled={busy}>
                {t("customerWallet.creditButton")}
              </Button>
              <Button variant="outline" onClick={() => move(true)} disabled={busy}>
                {t("customerWallet.adjustButton")}
              </Button>
            </div>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{t("customerWallet.walletsTitle")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3">
            <div className="flex flex-wrap gap-2">
              <Input
                className="max-w-sm"
                placeholder={t("customerWallet.searchPlaceholder")}
                value={search}
                onChange={(event) => setSearch(event.target.value)}
              />
              <Button
                variant="outline"
                disabled={busy}
                onClick={() =>
                  load(search).catch((error: unknown) =>
                    toast({ title: errorMessage(error, t("customerWallet.loadError")), variant: "destructive" }),
                  )
                }
              >
                {t("customerWallet.searchButton")}
              </Button>
            </div>
            {wallets.length > 0 ? (
              <div className="overflow-x-auto">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>{t("customerWallet.colCustomer")}</TableHead>
                      <TableHead>{t("customerWallet.colCurrency")}</TableHead>
                      <TableHead>{t("customerWallet.colBalance")}</TableHead>
                      <TableHead>{t("customerWallet.colUpdated")}</TableHead>
                      <TableHead>{t("customerWallet.colActions")}</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {wallets.map((wallet) => (
                      <TableRow key={wallet.id}>
                        <TableCell className="max-w-56 truncate">
                          {wallet.customer_email ?? wallet.customer_id}
                          {wallet.customer_name ? (
                            <span className="block text-xs text-muted-foreground">{wallet.customer_name}</span>
                          ) : null}
                        </TableCell>
                        <TableCell>{wallet.currency}</TableCell>
                        <TableCell>{formatMinor(wallet.balance_minor, wallet.currency)}</TableCell>
                        <TableCell>{wallet.updated_at ?? "—"}</TableCell>
                        <TableCell>
                          <Button size="sm" variant="outline" disabled={busy} onClick={() => openLedger(wallet)}>
                            {t("customerWallet.viewLedger")}
                          </Button>
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            ) : (
              <p className="text-sm text-muted-foreground">{t("customerWallet.noWallets")}</p>
            )}
            {wallets.length > 0 ? (
              <div className="flex flex-wrap items-center gap-3">
                <p className="text-sm text-muted-foreground">
                  {t("customerWallet.showingCount", {
                    shown: String(wallets.length),
                    total: String(walletsTotal),
                  })}
                </p>
                {wallets.length < walletsTotal ? (
                  <Button variant="outline" disabled={busy} onClick={loadMore}>
                    {t("customerWallet.loadMore")}
                  </Button>
                ) : null}
              </div>
            ) : null}
          </CardContent>
        </Card>

        {detail ? (
          <Card>
            <CardHeader>
              <CardTitle>
                {t("customerWallet.ledgerTitle")} — {formatMinor(detail.wallet.balance_minor, detail.wallet.currency)}
              </CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
              <Badge variant={detail.balanced ? "secondary" : "destructive"}>
                {detail.balanced ? t("customerWallet.balanced") : t("customerWallet.unbalanced")}
              </Badge>
              {detail.entries.length > 0 ? (
                <div className="overflow-x-auto">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("customerWallet.colCreated")}</TableHead>
                        <TableHead>{t("customerWallet.colKind")}</TableHead>
                        <TableHead>{t("customerWallet.colDelta")}</TableHead>
                        <TableHead>{t("customerWallet.colBalanceAfter")}</TableHead>
                        <TableHead>{t("customerWallet.colReason")}</TableHead>
                        <TableHead>{t("customerWallet.colActor")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {detail.entries.map((entry) => (
                        <TableRow key={entry.id}>
                          <TableCell>{entry.created_at ?? "—"}</TableCell>
                          <TableCell>
                            {KIND_LABEL_KEYS[entry.kind] ? t(KIND_LABEL_KEYS[entry.kind]) : entry.kind}
                          </TableCell>
                          <TableCell>{formatMinor(entry.delta_minor, entry.currency)}</TableCell>
                          <TableCell>{formatMinor(entry.balance_after_minor, entry.currency)}</TableCell>
                          <TableCell className="max-w-56 truncate">{entry.reason || "—"}</TableCell>
                          <TableCell className="max-w-40 truncate">{entry.actor_id ?? entry.actor_type}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              ) : (
                <p className="text-sm text-muted-foreground">{t("customerWallet.noEntries")}</p>
              )}
            </CardContent>
          </Card>
        ) : null}
      </div>
    </RoleGate>
  );
}
