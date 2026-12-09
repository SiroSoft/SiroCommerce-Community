"use client";

/**
 * Shippo Shipping admin (siro/shippo-shipping): settings with encrypted
 * API token, test quote, and shipments with refund/track actions.
 * All pricing/validation is backend-side; this page only edits settings
 * and transports actions. Copy comes from the admin locale dictionaries
 * (5 locales). Rates/labels are fake-transport estimates until a Shippo
 * token is configured and live-verified — the page says so.
 */

import { useCallback, useEffect, useState, type ReactNode } from "react";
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
  SHIPPO_LABEL_FILE_TYPES,
  shippoService,
  type ShippoRate,
  type ShippoSettings,
  type ShippoShipment,
} from "@/services/shippo.service";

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
  mode: "test" | "live";
  api_token: string;
  webhook_secret: string;
  origin_name: string;
  origin_street1: string;
  origin_city: string;
  origin_state: string;
  origin_postal_code: string;
  origin_country: string;
  origin_phone: string;
  origin_email: string;
  carriers: string[];
  label_file_type: string;
};

function formFromSettings(settings: ShippoSettings): SettingsForm {
  return {
    enabled: settings.enabled,
    mode: settings.mode,
    api_token: "",
    webhook_secret: "",
    origin_name: settings.origin_name,
    origin_street1: settings.origin_street1,
    origin_city: settings.origin_city,
    origin_state: settings.origin_state,
    origin_postal_code: settings.origin_postal_code,
    origin_country: settings.origin_country,
    origin_phone: settings.origin_phone,
    origin_email: settings.origin_email,
    carriers: settings.carriers,
    label_file_type: settings.label_file_type,
  };
}

function ShippoPage() {
  const { t } = useI18n();
  const [settings, setSettings] = useState<ShippoSettings | null>(null);
  const [form, setForm] = useState<SettingsForm | null>(null);
  const [shipments, setShipments] = useState<ShippoShipment[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [busy, setBusy] = useState(false);
  const [quoteInput, setQuoteInput] = useState({ destination_country: "US", weight_g: 1000 });
  const [quoteRates, setQuoteRates] = useState<ShippoRate[] | null>(null);
  const [tracking, setTracking] = useState<Record<string, string>>({});

  const reload = useCallback(async () => {
    const [nextSettings, nextShipments] = await Promise.all([shippoService.settings(), shippoService.shipments()]);
    setSettings(nextSettings);
    setForm(formFromSettings(nextSettings));
    setShipments(nextShipments);
  }, []);

  useEffect(() => {
    reload()
      .then(() => setLoadError(false))
      .catch(() => setLoadError(true))
      .finally(() => setLoading(false));
  }, [reload]);

  const act = async (run: () => Promise<void>, doneKey: TranslationKey) => {
    setBusy(true);
    try {
      await run();
      await reload();
      toast({ title: t(doneKey) });
    } catch (error) {
      toast({ title: errorMessage(error, t("shippo.actionFailed")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const textField = (
    labelKey: TranslationKey,
    value: string,
    onChange: (value: string) => void,
    options: { type?: string; help?: string; testId?: string; autoComplete?: string } = {},
  ) => (
    <label className="grid gap-1">
      <span className={labelClass}>{t(labelKey)}</span>
      <Input
        type={options.type ?? "text"}
        value={value}
        autoComplete={options.autoComplete}
        data-testid={options.testId}
        onChange={(event) => onChange(event.target.value)}
      />
      {options.help ? <span className={helpClass}>{options.help}</span> : null}
    </label>
  );

  const detailRow = (label: string, value: ReactNode) => (
    <div className="flex items-baseline justify-between gap-3">
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className="min-w-0 break-words text-right text-sm">{value}</dd>
    </div>
  );

  const shipmentActions = (shipment: ShippoShipment) => (
    <div className="flex flex-wrap gap-1">
      <Button
        size="sm"
        variant="outline"
        disabled={busy || shipment.tracking_number === ""}
        data-testid={`shippo-track-${shipment.id}`}
        onClick={() => {
          setBusy(true);
          shippoService
            .track(shipment.carrier, shipment.tracking_number)
            .then((result) => setTracking((current) => ({ ...current, [shipment.id]: result.status })))
            .catch((error: unknown) =>
              toast({ title: errorMessage(error, t("shippo.actionFailed")), variant: "destructive" }),
            )
            .finally(() => setBusy(false));
        }}
      >
        {t("shippo.track")}
      </Button>
      <Button
        size="sm"
        variant="outline"
        disabled={busy || ["refunded", "refund_requested", "cancelled"].includes(shipment.status)}
        data-testid={`shippo-refund-${shipment.id}`}
        onClick={() => {
          if (window.confirm(t("shippo.refundConfirm"))) {
            void act(async () => {
              await shippoService.refundLabel(shipment.id);
            }, "shippo.saved");
          }
        }}
      >
        {t("shippo.refund")}
      </Button>
      {shipment.label_url.startsWith("http") ? (
        <Button size="sm" variant="outline" asChild>
          <a href={shipment.label_url} target="_blank" rel="noreferrer">
            {t("shippo.label")}
          </a>
        </Button>
      ) : null}
    </div>
  );

  if (loading) {
    return (
      <div className="grid gap-6">
        <PageHeader title={t("shippo.title")} description={t("shippo.description")} />
        <p className="text-sm text-muted-foreground">{t("shippo.loading")}</p>
      </div>
    );
  }

  return (
    <div className="grid gap-6">
      <PageHeader title={t("shippo.title")} description={t("shippo.description")} />

      {loadError || settings === null || form === null ? (
        <p role="alert" className="text-sm text-destructive">
          {t("shippo.loadError")}
        </p>
      ) : (
        <>
          <p className="text-sm text-muted-foreground" data-testid="shippo-fake-note">
            {t("shippo.fakeNote")}
          </p>

          <Card>
            <CardHeader>
              <CardTitle className="flex flex-wrap items-center gap-2">
                {t("shippo.settings")}
                <Badge variant={settings.enabled ? "secondary" : "outline"}>
                  {settings.enabled ? t("shippo.enabled") : t("shippo.disabled")}
                </Badge>
                <Badge variant="outline">{settings.mode}</Badge>
                <Badge variant="outline">{settings.transport}</Badge>
              </CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <label className="grid gap-1">
                  <span className={labelClass}>{t("shippo.enabled")}</span>
                  <select
                    className={selectClass}
                    value={form.enabled ? "1" : "0"}
                    data-testid="shippo-enabled"
                    onChange={(event) => setForm({ ...form, enabled: event.target.value === "1" })}
                  >
                    <option value="1">{t("shippo.enabled")}</option>
                    <option value="0">{t("shippo.disabled")}</option>
                  </select>
                </label>
                <label className="grid gap-1">
                  <span className={labelClass}>{t("shippo.mode")}</span>
                  <select
                    className={selectClass}
                    value={form.mode}
                    data-testid="shippo-mode"
                    onChange={(event) => setForm({ ...form, mode: event.target.value === "live" ? "live" : "test" })}
                  >
                    <option value="test">{t("shippo.modeTest")}</option>
                    <option value="live">{t("shippo.modeLive")}</option>
                  </select>
                </label>
                <label className="grid gap-1">
                  <span className={labelClass}>{t("shippo.labelFileType")}</span>
                  <select
                    className={selectClass}
                    value={form.label_file_type}
                    onChange={(event) => setForm({ ...form, label_file_type: event.target.value })}
                  >
                    {SHIPPO_LABEL_FILE_TYPES.map((type) => (
                      <option key={type} value={type}>
                        {type}
                      </option>
                    ))}
                  </select>
                </label>
                {textField("shippo.apiToken", form.api_token, (value) => setForm({ ...form, api_token: value }), {
                  type: "password",
                  autoComplete: "off",
                  testId: "shippo-api-token",
                  help:
                    (settings.api_token_set
                      ? `${t("shippo.apiTokenSet", { masked: settings.api_token_masked })} `
                      : "") + t("shippo.apiTokenHelp"),
                })}
                {textField(
                  "shippo.webhookSecret",
                  form.webhook_secret,
                  (value) => setForm({ ...form, webhook_secret: value }),
                  { type: "password", autoComplete: "off", help: t("shippo.webhookSecretHelp") },
                )}
                {textField("shippo.originCountry", form.origin_country, (value) =>
                  setForm({ ...form, origin_country: value.toUpperCase().slice(0, 2) }),
                )}
                {textField("shippo.originName", form.origin_name, (value) => setForm({ ...form, origin_name: value }))}
                {textField("shippo.originStreet1", form.origin_street1, (value) =>
                  setForm({ ...form, origin_street1: value }),
                )}
                {textField("shippo.originCity", form.origin_city, (value) => setForm({ ...form, origin_city: value }))}
                {textField("shippo.originState", form.origin_state, (value) => setForm({ ...form, origin_state: value }))}
                {textField("shippo.originPostalCode", form.origin_postal_code, (value) =>
                  setForm({ ...form, origin_postal_code: value }),
                )}
                {textField("shippo.originPhone", form.origin_phone, (value) => setForm({ ...form, origin_phone: value }))}
                {textField("shippo.originEmail", form.origin_email, (value) => setForm({ ...form, origin_email: value }))}
              </div>

              <fieldset className="grid gap-2">
                <legend className={labelClass}>{t("shippo.carriers")}</legend>
                <div className="flex flex-wrap gap-4">
                  {settings.available_carriers.map((carrier) => (
                    <label key={carrier.code} className="flex items-center gap-2 text-sm">
                      <input
                        type="checkbox"
                        checked={form.carriers.includes(carrier.code)}
                        onChange={(event) =>
                          setForm({
                            ...form,
                            carriers: event.target.checked
                              ? [...form.carriers, carrier.code]
                              : form.carriers.filter((code) => code !== carrier.code),
                          })
                        }
                      />
                      {carrier.label}
                    </label>
                  ))}
                </div>
                <p className={helpClass}>{t("shippo.carriersHelp")}</p>
              </fieldset>

              <p className={helpClass}>{t("shippo.webhookPath", { path: settings.webhook_path })}</p>

              <div className="flex flex-wrap gap-2">
                <Button
                  disabled={busy}
                  data-testid="shippo-save"
                  onClick={() =>
                    void act(async () => {
                      await shippoService.saveSettings({
                        ...form,
                        api_token: form.api_token === "" ? undefined : form.api_token,
                        webhook_secret: form.webhook_secret === "" ? undefined : form.webhook_secret,
                      });
                    }, "shippo.saved")
                  }
                >
                  {t("shippo.save")}
                </Button>
                <Button
                  variant="outline"
                  disabled={busy || (!settings.api_token_set && !settings.webhook_secret_set)}
                  onClick={() => {
                    if (window.confirm(t("shippo.clearConfirm"))) {
                      void act(async () => {
                        await shippoService.saveSettings({ ...form, clear_credentials: true });
                      }, "shippo.saved");
                    }
                  }}
                >
                  {t("shippo.clearCredentials")}
                </Button>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("shippo.testQuote")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
              <p className={helpClass}>{t("shippo.testQuoteHelp")}</p>
              <div className="grid gap-4 sm:grid-cols-3">
                {textField(
                  "shippo.destinationCountry",
                  quoteInput.destination_country,
                  (value) => setQuoteInput({ ...quoteInput, destination_country: value.toUpperCase().slice(0, 2) }),
                  { testId: "shippo-quote-destination" },
                )}
                <label className="grid gap-1">
                  <span className={labelClass}>{t("shippo.weightG")}</span>
                  <Input
                    type="number"
                    min={1}
                    value={quoteInput.weight_g}
                    data-testid="shippo-quote-weight"
                    onChange={(event) => setQuoteInput({ ...quoteInput, weight_g: Number(event.target.value) })}
                  />
                </label>
                <div className="flex items-end">
                  <Button
                    disabled={busy}
                    data-testid="shippo-run-quote"
                    onClick={() => {
                      setBusy(true);
                      shippoService
                        .testQuote(quoteInput.destination_country, quoteInput.weight_g)
                        .then((quote) => setQuoteRates(quote.rates))
                        .catch((error: unknown) =>
                          toast({ title: errorMessage(error, t("shippo.actionFailed")), variant: "destructive" }),
                        )
                        .finally(() => setBusy(false));
                    }}
                  >
                    {t("shippo.runTestQuote")}
                  </Button>
                </div>
              </div>
              {quoteRates !== null && quoteRates.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shippo.quoteEmpty")}</p>
              ) : null}
              {quoteRates !== null && quoteRates.length > 0 ? (
                <ul className="grid gap-2" data-testid="shippo-quote-results">
                  {quoteRates.map((rate) => (
                    <li
                      key={`${rate.carrier}:${rate.service}`}
                      className="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm"
                    >
                      <span>
                        <strong>{rate.service_label}</strong>{" "}
                        <span className="text-muted-foreground">
                          {t("shippo.etaDays", { min: rate.eta_days_min, max: rate.eta_days_max })} · {rate.source}
                        </span>
                      </span>
                      <strong>{formatMinor(rate.amount_minor, rate.currency)}</strong>
                    </li>
                  ))}
                </ul>
              ) : null}
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t("shippo.shipments")}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
              {shipments.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("shippo.noShipments")}</p>
              ) : (
                <>
                  <div className="hidden overflow-x-auto sm:block">
                    <Table>
                      <TableHeader>
                        <TableRow>
                          <TableHead>{t("shippo.tracking")}</TableHead>
                          <TableHead>{t("shippo.carrier")}</TableHead>
                          <TableHead>{t("shippo.service")}</TableHead>
                          <TableHead>{t("shippo.destination")}</TableHead>
                          <TableHead>{t("shippo.status")}</TableHead>
                          <TableHead>{t("shippo.trackingStatus")}</TableHead>
                          <TableHead>{t("shippo.amount")}</TableHead>
                          <TableHead>{t("shippo.orderRef")}</TableHead>
                          <TableHead>{t("shippo.actions")}</TableHead>
                        </TableRow>
                      </TableHeader>
                      <TableBody>
                        {shipments.map((shipment) => (
                          <TableRow key={shipment.id}>
                            <TableCell className="break-all">{shipment.tracking_number || "—"}</TableCell>
                            <TableCell>{shipment.carrier_label}</TableCell>
                            <TableCell>{shipment.service_label || shipment.service}</TableCell>
                            <TableCell>{shipment.destination_country}</TableCell>
                            <TableCell>{shipment.status}</TableCell>
                            <TableCell>{tracking[shipment.id] ?? shipment.tracking_status}</TableCell>
                            <TableCell>{formatMinor(shipment.amount_minor, shipment.currency)}</TableCell>
                            <TableCell>{shipment.order_ref || "—"}</TableCell>
                            <TableCell>{shipmentActions(shipment)}</TableCell>
                          </TableRow>
                        ))}
                      </TableBody>
                    </Table>
                  </div>
                  <div className="grid gap-3 sm:hidden">
                    {shipments.map((shipment) => (
                      <div key={shipment.id} className="grid gap-2 rounded-md border p-3">
                        <dl className="grid gap-1">
                          {detailRow(t("shippo.tracking"), shipment.tracking_number || "—")}
                          {detailRow(t("shippo.carrier"), shipment.carrier_label)}
                          {detailRow(t("shippo.service"), shipment.service_label || shipment.service)}
                          {detailRow(t("shippo.destination"), shipment.destination_country)}
                          {detailRow(t("shippo.status"), shipment.status)}
                          {detailRow(t("shippo.trackingStatus"), tracking[shipment.id] ?? shipment.tracking_status)}
                          {detailRow(t("shippo.amount"), formatMinor(shipment.amount_minor, shipment.currency))}
                          {detailRow(t("shippo.orderRef"), shipment.order_ref || "—")}
                        </dl>
                        {shipmentActions(shipment)}
                      </div>
                    ))}
                  </div>
                </>
              )}
            </CardContent>
          </Card>
        </>
      )}
    </div>
  );
}

export default function ShippoAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <ShippoPage />
    </RoleGate>
  );
}
