"use client";

/**
 * Square Payments admin (siro/square-payments): per-scope settings with
 * masked/encrypted credentials, and the payments list with
 * capture/refund/void actions. Credential inputs start from the masked
 * values the API returns — saving them unchanged keeps the stored
 * secret, clearing a field removes it. All copy comes from the admin
 * locale dictionaries (en/vi/de/ja/zh parity).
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
import type { TranslationKey } from "@/providers/i18n-provider";
import { toast } from "@/hooks/use-toast";
import { formatMinor } from "@/lib/utils";
import {
  squarePaymentsService,
  type SquarePayment,
  type SquareSettings,
} from "@/services/square-payments.service";

const labelClass = "text-sm font-medium";
const selectClass = "flex h-9 w-full min-w-32 rounded-md border border-input bg-transparent px-3 text-sm";

const STATE_LABEL_KEYS: Record<string, TranslationKey> = {
  pending: "squarePayments.statePending",
  authorized: "squarePayments.stateAuthorized",
  captured: "squarePayments.stateCaptured",
  cancelled: "squarePayments.stateCancelled",
  failed: "squarePayments.stateFailed",
  refunded: "squarePayments.stateRefunded",
  partially_refunded: "squarePayments.statePartiallyRefunded",
};

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

function splitCodes(raw: string): string[] {
  return raw
    .split(",")
    .map((code) => code.trim().toUpperCase())
    .filter((code) => code !== "");
}

export default function SquarePaymentsPage() {
  const { t } = useI18n();
  const [settings, setSettings] = useState<SquareSettings | null>(null);
  const [payments, setPayments] = useState<SquarePayment[]>([]);
  const [busy, setBusy] = useState(false);
  const [countries, setCountries] = useState("");
  const [currencies, setCurrencies] = useState("");
  const [refundAmounts, setRefundAmounts] = useState<Record<string, string>>({});

  const load = useCallback(async () => {
    const [nextSettings, nextPayments] = await Promise.all([
      squarePaymentsService.settings(),
      squarePaymentsService.payments(),
    ]);
    setSettings(nextSettings);
    setPayments(nextPayments);
    setCountries(nextSettings.countries.join(", "));
    setCurrencies(nextSettings.currencies.join(", "));
  }, []);

  useEffect(() => {
    load().catch((error: unknown) => {
      toast({ title: errorMessage(error, t("squarePayments.loadError")), variant: "destructive" });
    });
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [load]);

  const patch = (partial: Partial<SquareSettings>) => {
    setSettings((current) => (current ? { ...current, ...partial } : current));
  };

  const saveSettings = async () => {
    if (!settings) return;
    setBusy(true);
    try {
      const saved = await squarePaymentsService.saveSettings({
        enabled: settings.enabled,
        mode: settings.mode,
        capture_mode: settings.capture_mode,
        access_token: settings.access_token,
        application_id: settings.application_id,
        location_id: settings.location_id,
        webhook_signature_key: settings.webhook_signature_key,
        webhook_notification_url: settings.webhook_notification_url,
        min_amount_minor: settings.min_amount_minor,
        max_amount_minor: settings.max_amount_minor,
        countries: splitCodes(countries),
        currencies: splitCodes(currencies),
        show_on_checkout: settings.show_on_checkout,
      });
      setSettings(saved);
      setCountries(saved.countries.join(", "));
      setCurrencies(saved.currencies.join(", "));
      toast({ title: t("squarePayments.settingsSaved") });
    } catch (error) {
      toast({ title: errorMessage(error, t("squarePayments.saveError")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const runAction = async (payment: SquarePayment, action: "capture" | "refund" | "void") => {
    setBusy(true);
    try {
      if (action === "capture") await squarePaymentsService.capture(payment.id);
      else if (action === "void") await squarePaymentsService.void(payment.id);
      else {
        const raw = (refundAmounts[payment.id] ?? "").trim();
        const amount = raw === "" ? undefined : Number.parseInt(raw, 10);
        await squarePaymentsService.refund(payment.id, amount);
      }
      toast({ title: t("squarePayments.actionDone") });
      await load();
    } catch (error) {
      toast({ title: errorMessage(error, t("squarePayments.actionError")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const stateBadge = (state: string) => {
    const key = STATE_LABEL_KEYS[state];
    return <Badge variant={state === "failed" ? "destructive" : "secondary"}>{key ? t(key) : state}</Badge>;
  };

  const actionButtons = (payment: SquarePayment) => (
    <div className="flex flex-wrap items-center gap-2">
      {payment.state === "authorized" ? (
        <>
          <Button size="sm" disabled={busy} onClick={() => void runAction(payment, "capture")}>
            {t("squarePayments.capture")}
          </Button>
          <Button size="sm" variant="outline" disabled={busy} onClick={() => void runAction(payment, "void")}>
            {t("squarePayments.void")}
          </Button>
        </>
      ) : null}
      {payment.state === "captured" || payment.state === "partially_refunded" ? (
        <>
          <Input
            className="w-36"
            inputMode="numeric"
            placeholder={t("squarePayments.refundAmountPlaceholder")}
            aria-label={t("squarePayments.refundAmountPlaceholder")}
            value={refundAmounts[payment.id] ?? ""}
            onChange={(event) =>
              setRefundAmounts((current) => ({ ...current, [payment.id]: event.target.value }))
            }
          />
          <Button size="sm" variant="outline" disabled={busy} onClick={() => void runAction(payment, "refund")}>
            {t("squarePayments.refund")}
          </Button>
        </>
      ) : null}
    </div>
  );

  return (
    <RoleGate roles={["owner", "admin"]}>
      <div className="space-y-6 p-4 sm:p-6">
        <PageHeader title={t("squarePayments.title")} description={t("squarePayments.description")} />

        <Card>
          <CardHeader>
            <CardTitle>{t("squarePayments.settingsTitle")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            {settings === null ? (
              <p className="text-sm text-muted-foreground">{t("squarePayments.loading")}</p>
            ) : (
              <>
                <div className="flex flex-wrap items-center gap-3">
                  <Badge variant={settings.configured ? "default" : "destructive"}>
                    {settings.configured ? t("squarePayments.configured") : t("squarePayments.notConfigured")}
                  </Badge>
                  <span className="text-sm text-muted-foreground">
                    {settings.store_id} / {settings.channel_id}
                  </span>
                </div>
                <label className="flex items-center gap-2 text-sm font-medium">
                  <input
                    type="checkbox"
                    checked={settings.enabled}
                    onChange={(event) => patch({ enabled: event.target.checked })}
                  />
                  {t("squarePayments.enabled")}
                </label>
                <label className="flex items-center gap-2 text-sm font-medium">
                  <input
                    type="checkbox"
                    checked={settings.show_on_checkout}
                    onChange={(event) => patch({ show_on_checkout: event.target.checked })}
                  />
                  {t("squarePayments.showOnCheckout")}
                </label>
                <div className="grid gap-4 sm:grid-cols-2">
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.mode")}</span>
                    <select
                      className={selectClass}
                      value={settings.mode}
                      onChange={(event) => patch({ mode: event.target.value })}
                    >
                      <option value="sandbox">{t("squarePayments.modeSandbox")}</option>
                      <option value="production">{t("squarePayments.modeProduction")}</option>
                    </select>
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.captureMode")}</span>
                    <select
                      className={selectClass}
                      value={settings.capture_mode}
                      onChange={(event) => patch({ capture_mode: event.target.value })}
                    >
                      <option value="automatic">{t("squarePayments.captureAutomatic")}</option>
                      <option value="manual">{t("squarePayments.captureManual")}</option>
                    </select>
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.accessToken")}</span>
                    <Input
                      type="password"
                      autoComplete="off"
                      value={settings.access_token}
                      onChange={(event) => patch({ access_token: event.target.value })}
                    />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.applicationId")}</span>
                    <Input
                      autoComplete="off"
                      value={settings.application_id}
                      onChange={(event) => patch({ application_id: event.target.value })}
                    />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.locationId")}</span>
                    <Input
                      autoComplete="off"
                      value={settings.location_id}
                      onChange={(event) => patch({ location_id: event.target.value })}
                    />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.webhookSignatureKey")}</span>
                    <Input
                      type="password"
                      autoComplete="off"
                      value={settings.webhook_signature_key}
                      onChange={(event) => patch({ webhook_signature_key: event.target.value })}
                    />
                  </label>
                  <label className="space-y-1 sm:col-span-2">
                    <span className={labelClass}>{t("squarePayments.webhookNotificationUrl")}</span>
                    <Input
                      autoComplete="off"
                      placeholder="https://shop.example.com/api/ext/siro/square-payments/webhook"
                      value={settings.webhook_notification_url}
                      onChange={(event) => patch({ webhook_notification_url: event.target.value })}
                    />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.minAmount")}</span>
                    <Input
                      inputMode="numeric"
                      value={String(settings.min_amount_minor)}
                      onChange={(event) =>
                        patch({ min_amount_minor: Number.parseInt(event.target.value, 10) || 0 })
                      }
                    />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.maxAmount")}</span>
                    <Input
                      inputMode="numeric"
                      value={String(settings.max_amount_minor)}
                      onChange={(event) =>
                        patch({ max_amount_minor: Number.parseInt(event.target.value, 10) || 0 })
                      }
                    />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.countries")}</span>
                    <Input value={countries} onChange={(event) => setCountries(event.target.value)} />
                  </label>
                  <label className="space-y-1">
                    <span className={labelClass}>{t("squarePayments.currencies")}</span>
                    <Input value={currencies} onChange={(event) => setCurrencies(event.target.value)} />
                  </label>
                </div>
                <p className="text-sm text-muted-foreground">{t("squarePayments.credentialHelp")}</p>
                <Button disabled={busy} onClick={() => void saveSettings()}>
                  {t("squarePayments.saveSettings")}
                </Button>
              </>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>{t("squarePayments.paymentsTitle")}</CardTitle>
          </CardHeader>
          <CardContent>
            {payments.length === 0 ? (
              <p className="text-sm text-muted-foreground">{t("squarePayments.noPayments")}</p>
            ) : (
              <>
                <div className="hidden overflow-x-auto md:block">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("squarePayments.colOrder")}</TableHead>
                        <TableHead>{t("squarePayments.colState")}</TableHead>
                        <TableHead>{t("squarePayments.colAmount")}</TableHead>
                        <TableHead>{t("squarePayments.colCaptured")}</TableHead>
                        <TableHead>{t("squarePayments.colRefunded")}</TableHead>
                        <TableHead>{t("squarePayments.colMode")}</TableHead>
                        <TableHead>{t("squarePayments.colRef")}</TableHead>
                        <TableHead>{t("squarePayments.colCreated")}</TableHead>
                        <TableHead>{t("squarePayments.colActions")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {payments.map((payment) => (
                        <TableRow key={payment.id}>
                          <TableCell className="font-mono text-xs">{payment.order_id}</TableCell>
                          <TableCell>{stateBadge(payment.state)}</TableCell>
                          <TableCell>{formatMinor(payment.amount_minor, payment.currency)}</TableCell>
                          <TableCell>{formatMinor(payment.captured_amount_minor, payment.currency)}</TableCell>
                          <TableCell>{formatMinor(payment.refunded_amount_minor, payment.currency)}</TableCell>
                          <TableCell>{payment.mode}</TableCell>
                          <TableCell className="font-mono text-xs">{payment.provider_ref || "—"}</TableCell>
                          <TableCell>{payment.created_at ?? "—"}</TableCell>
                          <TableCell>{actionButtons(payment)}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
                <div className="space-y-3 md:hidden">
                  {payments.map((payment) => (
                    <div key={payment.id} className="space-y-2 rounded-lg border p-3">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-mono text-xs">{payment.order_id}</span>
                        {stateBadge(payment.state)}
                      </div>
                      <p className="text-sm">
                        {formatMinor(payment.amount_minor, payment.currency)} · {payment.mode}
                      </p>
                      <p className="break-all font-mono text-xs text-muted-foreground">
                        {payment.provider_ref || "—"}
                      </p>
                      {actionButtons(payment)}
                    </div>
                  ))}
                </div>
              </>
            )}
          </CardContent>
        </Card>
      </div>
    </RoleGate>
  );
}
