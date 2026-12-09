"use client";

/**
 * Table Rate Shipping admin (siro/table-rate-shipping): zones and
 * condition-tier rates CRUD, quote preview, CSV import/export.
 * All pricing/validation is backend-side; this page only edits the
 * table. Copy comes from the admin locale dictionaries (5 locales).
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
  CONDITION_TYPES,
  tableRateService,
  type ConditionType,
  type ImportResult,
  type PreviewRate,
  type RateInput,
  type ShippingRate,
  type ShippingZone,
  type TableRateStatus,
  type ZoneInput,
} from "@/services/table-rate.service";

const selectClass = "flex h-9 w-full min-w-32 rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";
const helpClass = "text-xs text-muted-foreground";

const CONDITION_KEYS: Record<ConditionType, TranslationKey> = {
  weight: "tableRate.conditionWeight",
  subtotal: "tableRate.conditionSubtotal",
  item_count: "tableRate.conditionItemCount",
};

const CURRENCIES = ["VND", "USD", "EUR", "JPY", "CNY"] as const;

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  const response = (error as { response?: { data?: { message?: string } } })?.response;
  return response?.data?.message ?? fallback;
}

function saveBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(url);
}

const emptyZone: ZoneInput = { name: "", countries: "*", regions: "", priority: 100, enabled: true };

function emptyRate(zoneId: string, currency: string): RateInput {
  return {
    zone_id: zoneId,
    label: "",
    condition_type: "weight",
    min_value: 0,
    max_value: null,
    price_minor: 0,
    per_unit_minor: 0,
    per_unit_step: 0,
    free_over_minor: 0,
    currency,
    priority: 100,
    enabled: true,
  };
}

function TableRatePage() {
  const { t } = useI18n();
  const [status, setStatus] = useState<TableRateStatus | null>(null);
  const [zones, setZones] = useState<ShippingZone[]>([]);
  const [rates, setRates] = useState<ShippingRate[]>([]);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [busy, setBusy] = useState(false);
  const [zoneForm, setZoneForm] = useState<ZoneInput | null>(null);
  const [rateForm, setRateForm] = useState<RateInput | null>(null);
  const [previewInput, setPreviewInput] = useState({
    country: "VN",
    region: "",
    subtotal_minor: 100000,
    weight_g: 800,
    item_count: 1,
  });
  const [previewRates, setPreviewRates] = useState<PreviewRate[] | null>(null);
  const [importResult, setImportResult] = useState<ImportResult | null>(null);

  const reload = useCallback(async () => {
    const [nextStatus, nextZones, nextRates] = await Promise.all([
      tableRateService.status(),
      tableRateService.zones(),
      tableRateService.rates(),
    ]);
    setStatus(nextStatus);
    setZones(nextZones);
    setRates(nextRates);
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
      toast({ title: errorMessage(error, t("tableRate.actionFailed")), variant: "destructive" });
    } finally {
      setBusy(false);
    }
  };

  const zoneName = (zoneId: string) => zones.find((zone) => zone.id === zoneId)?.name ?? zoneId;
  const currency = status?.currency ?? "VND";

  const enabledBadge = (enabled: boolean) => (
    <Badge variant={enabled ? "secondary" : "outline"}>
      {enabled ? t("tableRate.enabled") : t("tableRate.disabled")}
    </Badge>
  );

  const zoneActions = (zone: ShippingZone) => (
    <div className="flex flex-wrap gap-1">
      <Button
        size="sm"
        variant="outline"
        disabled={busy}
        onClick={() =>
          setZoneForm({
            id: zone.id,
            name: zone.name,
            countries: zone.countries,
            regions: zone.regions,
            priority: zone.priority,
            enabled: zone.enabled,
          })
        }
      >
        {t("tableRate.edit")}
      </Button>
      <Button
        size="sm"
        variant="outline"
        disabled={busy}
        onClick={() => {
          if (window.confirm(t("tableRate.deleteZoneConfirm"))) {
            void act(async () => {
              await tableRateService.deleteZone(zone.id);
            }, "tableRate.deleted");
          }
        }}
      >
        {t("tableRate.delete")}
      </Button>
    </div>
  );

  const rateActions = (rate: ShippingRate) => (
    <div className="flex flex-wrap gap-1">
      <Button
        size="sm"
        variant="outline"
        disabled={busy}
        onClick={() =>
          setRateForm({
            id: rate.id,
            zone_id: rate.zone_id,
            label: rate.label,
            condition_type: rate.condition_type,
            min_value: rate.min_value,
            max_value: rate.max_value,
            price_minor: rate.price_minor,
            per_unit_minor: rate.per_unit_minor,
            per_unit_step: rate.per_unit_step,
            free_over_minor: rate.free_over_minor,
            currency: rate.currency,
            priority: rate.priority,
            enabled: rate.enabled,
          })
        }
      >
        {t("tableRate.edit")}
      </Button>
      <Button
        size="sm"
        variant="outline"
        disabled={busy}
        onClick={() => {
          if (window.confirm(t("tableRate.deleteRateConfirm"))) {
            void act(async () => {
              await tableRateService.deleteRate(rate.id);
            }, "tableRate.deleted");
          }
        }}
      >
        {t("tableRate.delete")}
      </Button>
    </div>
  );

  const rateTier = (rate: ShippingRate) =>
    `${t(CONDITION_KEYS[rate.condition_type])} ${
      rate.max_value === null
        ? t("tableRate.tierOpen", { min: rate.min_value })
        : t("tableRate.tier", { min: rate.min_value, max: rate.max_value })
    }`;

  // Mobile (<640px) card rows: the wide tables cut Priority/Enabled/
  // Edit/Delete off-screen at 390px, so below `sm` each zone/rate is a
  // stacked card with every field and both actions inside the viewport.
  const detailRow = (label: string, value: ReactNode) => (
    <div className="flex items-baseline justify-between gap-3">
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className="min-w-0 break-words text-right text-sm">{value}</dd>
    </div>
  );

  const numberField = (
    label: string,
    value: number,
    onChange: (value: number) => void,
    help?: string,
  ) => (
    <label className="grid gap-1">
      <span className={labelClass}>{label}</span>
      <Input
        type="number"
        min={0}
        value={Number.isFinite(value) ? value : 0}
        onChange={(event) => onChange(Number(event.target.value))}
      />
      {help ? <span className={helpClass}>{help}</span> : null}
    </label>
  );

  return (
    <div className="grid gap-6">
      <PageHeader title={t("tableRate.title")} description={t("tableRate.description")} />

      {loadError ? (
        <p role="alert" className="text-sm text-destructive">
          {t("tableRate.loadError")}
        </p>
      ) : null}
      {loading ? <p className="text-sm text-muted-foreground">{t("tableRate.loading")}</p> : null}

      {status ? (
        <p
          data-testid="table-rate-provider-status"
          className={
            status.provider_active
              ? "rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm text-emerald-900"
              : "rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
          }
        >
          {status.provider_active
            ? t("tableRate.providerActive")
            : t("tableRate.providerInactive", { provider: status.shipping_provider })}
        </p>
      ) : null}

      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <CardTitle>{t("tableRate.zones")}</CardTitle>
          <Button
            size="sm"
            disabled={busy}
            onClick={() => setZoneForm({ ...emptyZone })}
          >
            {t("tableRate.addZone")}
          </Button>
        </CardHeader>
        <CardContent className="grid gap-4">
          {zones.length === 0 && !loading ? (
            <p className="text-sm text-muted-foreground">{t("tableRate.noZones")}</p>
          ) : (
            <>
            <ul className="grid gap-3 sm:hidden" data-testid="table-rate-zones-mobile">
              {zones.map((zone) => (
                <li key={zone.id} className="grid gap-2 rounded-md border p-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="min-w-0 break-words font-medium">{zone.name}</span>
                    {enabledBadge(zone.enabled)}
                  </div>
                  <dl className="grid gap-1">
                    {detailRow(t("tableRate.countries"), zone.countries)}
                    {detailRow(t("tableRate.regions"), zone.regions || "—")}
                    {detailRow(t("tableRate.priority"), zone.priority)}
                  </dl>
                  {zoneActions(zone)}
                </li>
              ))}
            </ul>
            <div className="hidden overflow-x-auto sm:block">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("tableRate.zoneName")}</TableHead>
                    <TableHead>{t("tableRate.countries")}</TableHead>
                    <TableHead>{t("tableRate.regions")}</TableHead>
                    <TableHead>{t("tableRate.priority")}</TableHead>
                    <TableHead>{t("tableRate.enabled")}</TableHead>
                    <TableHead />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {zones.map((zone) => (
                    <TableRow key={zone.id}>
                      <TableCell className="font-medium">{zone.name}</TableCell>
                      <TableCell>{zone.countries}</TableCell>
                      <TableCell>{zone.regions || "—"}</TableCell>
                      <TableCell>{zone.priority}</TableCell>
                      <TableCell>{enabledBadge(zone.enabled)}</TableCell>
                      <TableCell>{zoneActions(zone)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            </>
          )}

          {zoneForm ? (
            <form
              className="grid gap-3 rounded-md border p-4 sm:grid-cols-2"
              onSubmit={(event) => {
                event.preventDefault();
                void act(async () => {
                  await tableRateService.saveZone(zoneForm);
                  setZoneForm(null);
                }, "tableRate.saved");
              }}
            >
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.zoneName")}</span>
                <Input
                  required
                  value={zoneForm.name}
                  onChange={(event) => setZoneForm({ ...zoneForm, name: event.target.value })}
                />
              </label>
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.countries")}</span>
                <Input
                  required
                  value={zoneForm.countries}
                  onChange={(event) => setZoneForm({ ...zoneForm, countries: event.target.value })}
                />
                <span className={helpClass}>{t("tableRate.countriesHelp")}</span>
              </label>
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.regions")}</span>
                <Input
                  value={zoneForm.regions}
                  onChange={(event) => setZoneForm({ ...zoneForm, regions: event.target.value })}
                />
                <span className={helpClass}>{t("tableRate.regionsHelp")}</span>
              </label>
              {numberField(t("tableRate.priority"), zoneForm.priority, (value) =>
                setZoneForm({ ...zoneForm, priority: value }),
              )}
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={zoneForm.enabled}
                  onChange={(event) => setZoneForm({ ...zoneForm, enabled: event.target.checked })}
                />
                {t("tableRate.enabled")}
              </label>
              <div className="flex gap-2">
                <Button type="submit" size="sm" disabled={busy}>
                  {t("tableRate.saveZone")}
                </Button>
                <Button type="button" size="sm" variant="outline" onClick={() => setZoneForm(null)}>
                  {t("tableRate.cancel")}
                </Button>
              </div>
            </form>
          ) : null}
        </CardContent>
      </Card>

      <Card>
        <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
          <CardTitle>{t("tableRate.rates")}</CardTitle>
          <Button
            size="sm"
            disabled={busy || zones.length === 0}
            onClick={() => setRateForm(emptyRate(zones[0]?.id ?? "", currency))}
          >
            {t("tableRate.addRate")}
          </Button>
        </CardHeader>
        <CardContent className="grid gap-4">
          {rates.length === 0 && !loading ? (
            <p className="text-sm text-muted-foreground">{t("tableRate.noRates")}</p>
          ) : (
            <>
            <ul className="grid gap-3 sm:hidden" data-testid="table-rate-rates-mobile">
              {rates.map((rate) => (
                <li key={rate.id} className="grid gap-2 rounded-md border p-3">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="min-w-0 break-words font-medium">{rate.label}</span>
                    {enabledBadge(rate.enabled)}
                  </div>
                  <dl className="grid gap-1">
                    {detailRow(t("tableRate.zone"), zoneName(rate.zone_id))}
                    {detailRow(t("tableRate.condition"), rateTier(rate))}
                    {detailRow(t("tableRate.price"), formatMinor(rate.price_minor, rate.currency))}
                    {detailRow(t("tableRate.priority"), rate.priority)}
                  </dl>
                  {rateActions(rate)}
                </li>
              ))}
            </ul>
            <div className="hidden overflow-x-auto sm:block">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("tableRate.rateLabel")}</TableHead>
                    <TableHead>{t("tableRate.zone")}</TableHead>
                    <TableHead>{t("tableRate.condition")}</TableHead>
                    <TableHead>{t("tableRate.price")}</TableHead>
                    <TableHead>{t("tableRate.currency")}</TableHead>
                    <TableHead>{t("tableRate.priority")}</TableHead>
                    <TableHead>{t("tableRate.enabled")}</TableHead>
                    <TableHead />
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {rates.map((rate) => (
                    <TableRow key={rate.id}>
                      <TableCell className="font-medium">{rate.label}</TableCell>
                      <TableCell>{zoneName(rate.zone_id)}</TableCell>
                      <TableCell>{rateTier(rate)}</TableCell>
                      <TableCell>{formatMinor(rate.price_minor, rate.currency)}</TableCell>
                      <TableCell>{rate.currency}</TableCell>
                      <TableCell>{rate.priority}</TableCell>
                      <TableCell>{enabledBadge(rate.enabled)}</TableCell>
                      <TableCell>{rateActions(rate)}</TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            </>
          )}

          {rateForm ? (
            <form
              className="grid gap-3 rounded-md border p-4 sm:grid-cols-2 lg:grid-cols-3"
              onSubmit={(event) => {
                event.preventDefault();
                void act(async () => {
                  await tableRateService.saveRate(rateForm);
                  setRateForm(null);
                }, "tableRate.saved");
              }}
            >
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.rateLabel")}</span>
                <Input
                  required
                  value={rateForm.label}
                  onChange={(event) => setRateForm({ ...rateForm, label: event.target.value })}
                />
              </label>
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.zone")}</span>
                <select
                  className={selectClass}
                  value={rateForm.zone_id}
                  onChange={(event) => setRateForm({ ...rateForm, zone_id: event.target.value })}
                >
                  {zones.map((zone) => (
                    <option key={zone.id} value={zone.id}>
                      {zone.name}
                    </option>
                  ))}
                </select>
              </label>
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.condition")}</span>
                <select
                  className={selectClass}
                  value={rateForm.condition_type}
                  onChange={(event) =>
                    setRateForm({ ...rateForm, condition_type: event.target.value as ConditionType })
                  }
                >
                  {CONDITION_TYPES.map((condition) => (
                    <option key={condition} value={condition}>
                      {t(CONDITION_KEYS[condition])}
                    </option>
                  ))}
                </select>
              </label>
              {numberField(t("tableRate.minValue"), rateForm.min_value, (value) =>
                setRateForm({ ...rateForm, min_value: value }),
              )}
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.maxValue")}</span>
                <Input
                  type="number"
                  min={0}
                  value={rateForm.max_value ?? ""}
                  onChange={(event) =>
                    setRateForm({
                      ...rateForm,
                      max_value: event.target.value === "" ? null : Number(event.target.value),
                    })
                  }
                />
              </label>
              {numberField(t("tableRate.priceMinor"), rateForm.price_minor, (value) =>
                setRateForm({ ...rateForm, price_minor: value }),
              )}
              {numberField(t("tableRate.perUnitMinor"), rateForm.per_unit_minor, (value) =>
                setRateForm({ ...rateForm, per_unit_minor: value }),
              )}
              {numberField(t("tableRate.perUnitStep"), rateForm.per_unit_step, (value) =>
                setRateForm({ ...rateForm, per_unit_step: value }),
              )}
              {numberField(t("tableRate.freeOverMinor"), rateForm.free_over_minor, (value) =>
                setRateForm({ ...rateForm, free_over_minor: value }),
              )}
              <label className="grid gap-1">
                <span className={labelClass}>{t("tableRate.currency")}</span>
                <select
                  className={selectClass}
                  value={rateForm.currency}
                  onChange={(event) => setRateForm({ ...rateForm, currency: event.target.value })}
                >
                  {CURRENCIES.map((code) => (
                    <option key={code} value={code}>
                      {code}
                    </option>
                  ))}
                </select>
              </label>
              {numberField(t("tableRate.priority"), rateForm.priority, (value) =>
                setRateForm({ ...rateForm, priority: value }),
                t("tableRate.priorityHelp"),
              )}
              <label className="flex items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  checked={rateForm.enabled}
                  onChange={(event) => setRateForm({ ...rateForm, enabled: event.target.checked })}
                />
                {t("tableRate.enabled")}
              </label>
              <div className="flex gap-2">
                <Button type="submit" size="sm" disabled={busy}>
                  {t("tableRate.saveRate")}
                </Button>
                <Button type="button" size="sm" variant="outline" onClick={() => setRateForm(null)}>
                  {t("tableRate.cancel")}
                </Button>
              </div>
            </form>
          ) : null}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t("tableRate.preview")}</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-4">
          <p className="text-sm text-muted-foreground">{t("tableRate.previewHelp")}</p>
          <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <label className="grid gap-1">
              <span className={labelClass}>{t("tableRate.country")}</span>
              <Input
                maxLength={2}
                value={previewInput.country}
                onChange={(event) =>
                  setPreviewInput({ ...previewInput, country: event.target.value.toUpperCase() })
                }
              />
            </label>
            <label className="grid gap-1">
              <span className={labelClass}>{t("tableRate.region")}</span>
              <Input
                value={previewInput.region}
                onChange={(event) => setPreviewInput({ ...previewInput, region: event.target.value })}
              />
            </label>
            {numberField(t("tableRate.subtotalMinor"), previewInput.subtotal_minor, (value) =>
              setPreviewInput({ ...previewInput, subtotal_minor: value }),
            )}
            {numberField(t("tableRate.weightG"), previewInput.weight_g, (value) =>
              setPreviewInput({ ...previewInput, weight_g: value }),
            )}
            {numberField(t("tableRate.itemCount"), previewInput.item_count, (value) =>
              setPreviewInput({ ...previewInput, item_count: value }),
            )}
          </div>
          <div>
            <Button
              size="sm"
              disabled={busy}
              onClick={() => {
                setBusy(true);
                tableRateService
                  .preview({ ...previewInput, currency })
                  .then(setPreviewRates)
                  .catch((error: unknown) =>
                    toast({
                      title: errorMessage(error, t("tableRate.actionFailed")),
                      variant: "destructive",
                    }),
                  )
                  .finally(() => setBusy(false));
              }}
            >
              {t("tableRate.runPreview")}
            </Button>
          </div>
          {previewRates !== null ? (
            previewRates.length === 0 ? (
              <p role="alert" className="text-sm text-destructive">
                {t("tableRate.previewEmpty")}
              </p>
            ) : (
              <ul className="grid gap-1 text-sm" data-testid="table-rate-preview-results">
                {previewRates.map((rate) => (
                  <li key={rate.id} className="flex flex-wrap justify-between gap-2 rounded-md border px-3 py-2">
                    <span className="font-medium">
                      {rate.label} · {rate.zone_name}
                    </span>
                    <span>{rate.free ? t("tableRate.free") : formatMinor(rate.amount_minor, rate.currency)}</span>
                  </li>
                ))}
              </ul>
            )
          ) : null}
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>{t("tableRate.csv")}</CardTitle>
        </CardHeader>
        <CardContent className="grid gap-4">
          <p className="text-sm text-muted-foreground">{t("tableRate.csvHelp")}</p>
          <div className="flex flex-wrap items-center gap-3">
            <Button
              size="sm"
              variant="outline"
              disabled={busy}
              onClick={() => {
                void act(async () => {
                  const { blob, filename } = await tableRateService.exportCsv();
                  saveBlob(blob, filename);
                }, "tableRate.saved");
              }}
            >
              {t("tableRate.exportCsv")}
            </Button>
            <label className="grid gap-1">
              <span className={labelClass}>{t("tableRate.importCsv")}</span>
              <Input
                type="file"
                accept=".csv,text/csv"
                disabled={busy}
                onChange={(event) => {
                  const file = event.target.files?.[0];
                  if (!file) return;
                  void act(async () => {
                    const csv = await file.text();
                    setImportResult(await tableRateService.importCsv(csv));
                  }, "tableRate.saved");
                  event.target.value = "";
                }}
              />
            </label>
          </div>
          {importResult ? (
            <div className="grid gap-1 text-sm" data-testid="table-rate-import-result">
              <p>
                {t("tableRate.importDone", {
                  created: importResult.created,
                  updated: importResult.updated,
                  failed: importResult.failed,
                })}
              </p>
              {importResult.errors.map((error) => (
                <p key={error.line} className="text-destructive">
                  {t("tableRate.importLineError", { line: error.line, message: error.message })}
                </p>
              ))}
            </div>
          ) : null}
        </CardContent>
      </Card>
    </div>
  );
}

export default function TableRateAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <TableRatePage />
    </RoleGate>
  );
}
