"use client";

/**
 * Adyen Payments admin (siro/adyen-payments): settings with encrypted
 * credentials and recent hosted-checkout sessions. All pricing and
 * validation is backend-side; this page only edits settings. Copy comes
 * from the admin locale dictionaries (5 locales). Sandbox mode is a fake
 * transport and live mode is not live-verified — the page says so.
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
import { toast } from "@/hooks/use-toast";
import { formatMinor } from "@/lib/utils";
import { adyenService, type AdyenSession, type AdyenSettings } from "@/services/adyen-payments.service";

const selectClass = "flex h-9 w-full min-w-32 rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";
const helpClass = "text-xs text-muted-foreground";

function errorMessage(error: unknown, fallback: string): string {
  const response = (error as { response?: { data?: { message?: string } } })?.response;
  if (response?.data?.message) return response.data.message;
  if (error instanceof Error && error.message) return error.message;
  return fallback;
}

type SettingsForm = {
  enabled: boolean;
  mode: "sandbox" | "live";
  api_key: string;
  merchant_account: string;
  hmac_key: string;
  client_key: string;
  live_prefix: string;
  return_url: string;
  currencies: string;
  countries: string;
  min_amount_minor: number;
  max_amount_minor: number;
  auto_capture: boolean;
  show_on_checkout: boolean;
};

function formFromSettings(settings: AdyenSettings): SettingsForm {
  return {
    enabled: settings.enabled,
    mode: settings.mode,
    api_key: "",
    merchant_account: "",
    hmac_key: "",
    client_key: "",
    live_prefix: settings.live_prefix,
    return_url: settings.return_url,
    currencies: settings.currencies.join(", "),
    countries: settings.countries.join(", "),
    min_amount_minor: settings.min_amount_minor,
    max_amount_minor: settings.max_amount_minor,
    auto_capture: settings.auto_capture,
    show_on_checkout: settings.show_on_checkout,
  };
}

function splitCodes(value: string): string[] {
  return value
    .split(",")
    .map((code) => code.trim().toUpperCase())
    .filter((code) => code !== "");
}

function AdyenPage() {
  const { t } = useI18n();
  const [settings, setSettings] = useState<AdyenSettings | null>(null);
  const [form, setForm] = useState<SettingsForm | null>(null);
  const [sessions, setSessions] = useState<AdyenSession[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [busy, setBusy] = useState(false);

  const reload = useCallback(async () => {
    const [nextSettings, nextSessions] = await Promise.all([adyenService.settings(), adyenService.sessions()]);
    setSettings(nextSettings);
    setForm(formFromSettings(nextSettings));
    setSessions(nextSessions);
  }, []);

  useEffect(() => {
    reload()
      .then(() => setLoadError(false))
      .catch(() => setLoadError(true))
      .finally(() => setLoading(false));
  }, [reload]);

  const save = async () => {
    if (form === null) return;
    setBusy(true);
    try {
      const input = {
        enabled: form.enabled,
        mode: form.mode,
        live_prefix: form.live_prefix,
        return_url: form.return_url,
        currencies: splitCodes(form.currencies),
        countries: splitCodes(form.countries),
        min_amount_minor: form.min_amount_minor,
        max_amount_minor: form.max_amount_minor,
        auto_capture: form.auto_capture,
        show_on_checkout: form.show_on_checkout,
        ...(form.api_key !== "" ? { api_key: form.api_key } : {}),
        ...(form.merchant_account !== "" ? { merchant_account: form.merchant_account } : {}),
        ...(form.hmac_key !== "" ? { hmac_key: form.hmac_key } : {}),
        ...(form.client_key !== "" ? { client_key: form.client_key } : {}),
      };
      const saved = await adyenService.saveSettings(input);
      setSettings(saved);
      setForm(formFromSettings(saved));
      toast({ title: t("adyen.saved") });
    } catch (error) {
      toast({ title: errorMessage(error, t("adyen.actionFailed")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  if (loading) {
    return (
      <div className="grid gap-4">
        <PageHeader title={t("adyen.title")} description={t("adyen.description")} />
        <p className="text-sm text-muted-foreground">{t("adyen.loading")}</p>
      </div>
    );
  }

  const textField = (
    label: string,
    value: string,
    onChange: (value: string) => void,
    options: { help?: string; testId?: string; type?: string; placeholder?: string } = {},
  ) => (
    <label className="grid gap-1">
      <span className={labelClass}>{label}</span>
      <Input
        type={options.type ?? "text"}
        value={value}
        placeholder={options.placeholder}
        autoComplete="off"
        data-testid={options.testId}
        onChange={(event) => onChange(event.target.value)}
      />
      {options.help ? <span className={helpClass}>{options.help}</span> : null}
    </label>
  );

  const checkField = (label: string, value: boolean, onChange: (value: boolean) => void, testId: string) => (
    <label className="flex items-center gap-2 text-sm font-medium">
      <input
        type="checkbox"
        checked={value}
        data-testid={testId}
        onChange={(event) => onChange(event.target.checked)}
      />
      {label}
    </label>
  );

  return (
    <div className="grid gap-4">
      <PageHeader title={t("adyen.title")} description={t("adyen.description")} />
      <p className="text-sm text-muted-foreground" data-testid="adyen-fake-note">
        {t("adyen.fakeNote")}
      </p>

      {loadError || settings === null || form === null ? (
        <p role="alert" className="text-sm text-destructive">
          {t("adyen.loadError")}
        </p>
      ) : (
        <>
          <Card>
            <CardHeader>
              <CardTitle className="flex flex-wrap items-center gap-2">
                {t("adyen.settings")}
                <Badge variant={settings.enabled ? "default" : "secondary"}>
                  {settings.enabled ? t("adyen.enabled") : t("adyen.disabled")}
                </Badge>
                <Badge variant="outline">{settings.mode === "live" ? t("adyen.modeLive") : t("adyen.modeSandbox")}</Badge>
                <Badge variant={settings.configured ? "default" : "destructive"}>
                  {settings.configured ? t("adyen.configured") : t("adyen.notConfigured")}
                </Badge>
                <Badge variant={settings.webhook_configured ? "default" : "destructive"}>
                  {settings.webhook_configured ? t("adyen.webhookConfigured") : t("adyen.webhookMissing")}
                </Badge>
              </CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="grid gap-1">
                  <span className={labelClass}>{t("adyen.mode")}</span>
                  <select
                    className={selectClass}
                    value={form.mode}
                    data-testid="adyen-mode"
                    onChange={(event) =>
                      setForm({ ...form, mode: event.target.value === "live" ? "live" : "sandbox" })
                    }
                  >
                    <option value="sandbox">{t("adyen.modeSandbox")}</option>
                    <option value="live">{t("adyen.modeLive")}</option>
                  </select>
                </label>
                {textField(t("adyen.livePrefix"), form.live_prefix, (value) => setForm({ ...form, live_prefix: value }), {
                  help: t("adyen.livePrefixHelp"),
                  testId: "adyen-live-prefix",
                })}
                {textField(t("adyen.apiKey"), form.api_key, (value) => setForm({ ...form, api_key: value }), {
                  help: t("adyen.credentialHelp"),
                  testId: "adyen-api-key",
                  type: "password",
                  placeholder: settings.api_key,
                })}
                {textField(
                  t("adyen.merchantAccount"),
                  form.merchant_account,
                  (value) => setForm({ ...form, merchant_account: value }),
                  { help: t("adyen.credentialHelp"), testId: "adyen-merchant-account", placeholder: settings.merchant_account },
                )}
                {textField(t("adyen.hmacKey"), form.hmac_key, (value) => setForm({ ...form, hmac_key: value }), {
                  help: t("adyen.credentialHelp"),
                  testId: "adyen-hmac-key",
                  type: "password",
                  placeholder: settings.hmac_key,
                })}
                {textField(t("adyen.clientKey"), form.client_key, (value) => setForm({ ...form, client_key: value }), {
                  help: t("adyen.credentialHelp"),
                  testId: "adyen-client-key",
                  placeholder: settings.client_key,
                })}
                {textField(t("adyen.returnUrl"), form.return_url, (value) => setForm({ ...form, return_url: value }), {
                  help: t("adyen.returnUrlHelp"),
                  testId: "adyen-return-url",
                })}
                {textField(t("adyen.currencies"), form.currencies, (value) => setForm({ ...form, currencies: value }), {
                  testId: "adyen-currencies",
                })}
                {textField(t("adyen.countries"), form.countries, (value) => setForm({ ...form, countries: value }), {
                  testId: "adyen-countries",
                })}
                {textField(
                  t("adyen.minAmount"),
                  String(form.min_amount_minor),
                  (value) => setForm({ ...form, min_amount_minor: Number(value) || 0 }),
                  { testId: "adyen-min-amount", type: "number" },
                )}
                {textField(
                  t("adyen.maxAmount"),
                  String(form.max_amount_minor),
                  (value) => setForm({ ...form, max_amount_minor: Number(value) || 0 }),
                  { testId: "adyen-max-amount", type: "number" },
                )}
              </div>
              <div className="flex flex-wrap gap-4">
                {checkField(t("adyen.enabled"), form.enabled, (value) => setForm({ ...form, enabled: value }), "adyen-enabled")}
                {checkField(t("adyen.autoCapture"), form.auto_capture, (value) => setForm({ ...form, auto_capture: value }), "adyen-auto-capture")}
                {checkField(
                  t("adyen.showOnCheckout"),
                  form.show_on_checkout,
                  (value) => setForm({ ...form, show_on_checkout: value }),
                  "adyen-show-on-checkout",
                )}
              </div>
              <div>
                <Button onClick={save} disabled={busy} data-testid="adyen-save">
                  {t("adyen.save")}
                </Button>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("adyen.sessions")}</CardTitle>
            </CardHeader>
            <CardContent>
              {sessions.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("adyen.noSessions")}</p>
              ) : (
                <div className="overflow-x-auto">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("adyen.reference")}</TableHead>
                        <TableHead>{t("adyen.session")}</TableHead>
                        <TableHead>{t("adyen.pspReference")}</TableHead>
                        <TableHead>{t("adyen.state")}</TableHead>
                        <TableHead>{t("adyen.amount")}</TableHead>
                        <TableHead>{t("adyen.mode")}</TableHead>
                        <TableHead>{t("adyen.created")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {sessions.map((session) => (
                        <TableRow key={session.id}>
                          <TableCell>{session.reference}</TableCell>
                          <TableCell className="max-w-40 truncate">{session.session_id}</TableCell>
                          <TableCell className="max-w-40 truncate">{session.psp_reference || "—"}</TableCell>
                          <TableCell>
                            <Badge variant="outline">{session.state}</Badge>
                          </TableCell>
                          <TableCell>{formatMinor(session.amount_minor, session.currency)}</TableCell>
                          <TableCell>{session.mode}</TableCell>
                          <TableCell>{session.created_at ?? "—"}</TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </CardContent>
          </Card>
        </>
      )}
    </div>
  );
}

export default function AdyenPaymentsPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <AdyenPage />
    </RoleGate>
  );
}
