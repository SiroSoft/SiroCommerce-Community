"use client";

/**
 * Bulk Product Import admin (siro/bulk-product-import): upload a CSV or
 * XLSX sheet, map its columns, dry-run the file, then drive the batch
 * job to completion with live progress. History supports resume,
 * cancel, delete and the downloadable error report. All copy comes
 * from the admin locale dictionaries (en/vi/de/ja/zh parity).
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
import {
  IMPORT_FIELDS,
  IMPORT_MODES,
  bulkImportService,
  type ImportDryRun,
  type ImportField,
  type ImportIssue,
  type ImportJob,
  type ImportMapping,
  type ImportMode,
  type ImportPreview,
  type ImportSettings,
} from "@/services/bulk-import.service";

const selectClass = "flex h-9 w-full min-w-32 sm:min-w-40 rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";
const TERMINAL = ["completed", "completed_with_errors", "cancelled"];

const FIELD_LABEL_KEYS: Record<ImportField, TranslationKey> = {
  sku: "bulkImport.fieldSku",
  name: "bulkImport.fieldName",
  slug: "bulkImport.fieldSlug",
  price: "bulkImport.fieldPrice",
  compare_at_price: "bulkImport.fieldCompareAtPrice",
  stock: "bulkImport.fieldStock",
  description: "bulkImport.fieldDescription",
  category: "bulkImport.fieldCategory",
  brand: "bulkImport.fieldBrand",
  image_url: "bulkImport.fieldImageUrl",
  status: "bulkImport.fieldStatus",
  tags: "bulkImport.fieldTags",
  weight_g: "bulkImport.fieldWeightG",
  attributes: "bulkImport.fieldAttributes",
};

const MODE_LABEL_KEYS: Record<ImportMode, TranslationKey> = {
  upsert: "bulkImport.modeUpsert",
  create_only: "bulkImport.modeCreateOnly",
  update_only: "bulkImport.modeUpdateOnly",
};

const JOB_STATUS_KEYS: Record<string, TranslationKey> = {
  queued: "bulkImport.jobQueued",
  running: "bulkImport.jobRunning",
  completed: "bulkImport.jobCompleted",
  completed_with_errors: "bulkImport.jobCompletedWithErrors",
  failed: "bulkImport.jobFailed",
  cancelled: "bulkImport.jobCancelled",
};

function saveBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = filename;
  anchor.click();
  URL.revokeObjectURL(url);
}

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  const response = (error as { response?: { data?: { message?: string } } })?.response;
  return response?.data?.message ?? fallback;
}

function BulkImportPage() {
  const { t } = useI18n();
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<ImportPreview | null>(null);
  const [mapping, setMapping] = useState<ImportMapping>({});
  const [settings, setSettings] = useState<ImportSettings>({
    mode: "upsert",
    create_missing_categories: false,
    default_status: "draft",
  });
  const [currency, setCurrency] = useState("USD");
  const [previewing, setPreviewing] = useState(false);
  const [dryRunning, setDryRunning] = useState(false);
  const [dryRun, setDryRun] = useState<ImportDryRun | null>(null);
  const [activeJob, setActiveJob] = useState<ImportJob | null>(null);
  const [running, setRunning] = useState(false);
  const [jobs, setJobs] = useState<ImportJob[]>([]);
  const [historyLoading, setHistoryLoading] = useState(true);
  const [historyError, setHistoryError] = useState(false);
  const [selectedJob, setSelectedJob] = useState<ImportJob | null>(null);
  const runningRef = useRef(false);

  const loadHistory = useCallback(async () => {
    try {
      const page = await bulkImportService.jobs(50, 0);
      setJobs(page.jobs);
      setHistoryError(false);
    } catch {
      setHistoryError(true);
    } finally {
      setHistoryLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadHistory();
    bulkImportService
      .status()
      .then((status) => setCurrency(status.currency))
      .catch(() => undefined);
  }, [loadHistory]);

  const skuMapped = Object.values(mapping).includes("sku");

  async function onFileChosen(chosen: File | null) {
    setFile(chosen);
    setPreview(null);
    setDryRun(null);
    setActiveJob(null);
    setSelectedJob(null);
    if (!chosen) return;
    setPreviewing(true);
    try {
      const result = await bulkImportService.preview(chosen);
      setPreview(result);
      setMapping(result.suggested_mapping);
    } catch (error) {
      toast({ title: errorMessage(error, t("bulkImport.actionFailed")), variant: "destructive" });
    } finally {
      setPreviewing(false);
    }
  }

  function changeMapping(column: number, field: string) {
    // Mapping/settings/file define the run context: results from a
    // previous context must not linger as if they were current.
    setDryRun(null);
    setSelectedJob(null);
    setMapping((current) => {
      const next: ImportMapping = { ...current };
      // A field maps to at most one column: claiming it here clears
      // whichever column held it before.
      if (field !== "") {
        for (const key of Object.keys(next)) {
          if (next[key] === field) next[key] = null;
        }
      }
      next[String(column)] = field === "" ? null : (field as ImportField);
      return next;
    });
  }

  function changeSettings(patch: Partial<ImportSettings>) {
    setDryRun(null);
    setSelectedJob(null);
    setSettings((current) => ({ ...current, ...patch }));
  }

  async function runDryRun() {
    if (!file || !skuMapped) return;
    setSelectedJob(null);
    setDryRunning(true);
    try {
      setDryRun(await bulkImportService.validate(file, mapping, settings));
    } catch (error) {
      toast({ title: errorMessage(error, t("bulkImport.actionFailed")), variant: "destructive" });
    } finally {
      setDryRunning(false);
    }
  }

  const driveJob = useCallback(
    async (job: ImportJob) => {
      if (runningRef.current) return;
      runningRef.current = true;
      setRunning(true);
      let current = job;
      setDryRun(null);
      setSelectedJob(null);
      setActiveJob(current);
      try {
        while (!TERMINAL.includes(current.status)) {
          current = await bulkImportService.processJob(current.id, 200);
          setActiveJob(current);
          if (current.status === "failed") break;
        }
        if (TERMINAL.includes(current.status)) {
          toast({
            title: t("bulkImport.importDone", {
              created: current.created_count,
              updated: current.updated_count,
              skipped: current.skipped_count,
              failed: current.failed_count,
            }),
          });
        }
        if (TERMINAL.includes(current.status) || current.status === "failed") {
          // Issues shown after a run are this job's, never a previous
          // dry-run's or an older job's.
          const detail = await bulkImportService.job(current.id).catch(() => current);
          setSelectedJob(detail);
        }
      } catch (error) {
        toast({ title: errorMessage(error, t("bulkImport.actionFailed")), variant: "destructive" });
      } finally {
        runningRef.current = false;
        setRunning(false);
        void loadHistory();
      }
    },
    [loadHistory, t],
  );

  async function startImport() {
    if (!file || !skuMapped || runningRef.current) return;
    // Claim the run slot before the create call so a double click
    // cannot create two jobs for the same file.
    runningRef.current = true;
    setRunning(true);
    try {
      const job = await bulkImportService.createJob(file, mapping, settings);
      setDryRun(null);
      runningRef.current = false;
      setRunning(false);
      await driveJob(job);
    } catch (error) {
      runningRef.current = false;
      setRunning(false);
      toast({ title: errorMessage(error, t("bulkImport.actionFailed")), variant: "destructive" });
    }
  }

  async function jobAction(action: () => Promise<unknown>) {
    try {
      await action();
      await loadHistory();
    } catch (error) {
      toast({ title: errorMessage(error, t("bulkImport.actionFailed")), variant: "destructive" });
    }
  }

  async function downloadTemplate(format: "csv" | "xlsx") {
    try {
      const { blob, filename } = await bulkImportService.template(format);
      saveBlob(blob, filename);
    } catch (error) {
      toast({ title: errorMessage(error, t("bulkImport.actionFailed")), variant: "destructive" });
    }
  }

  const issues: ImportIssue[] = selectedJob?.issues ?? dryRun?.issues ?? [];

  return (
    <div className="space-y-6">
      <PageHeader title={t("bulkImport.title")} description={t("bulkImport.description")}>
        <Button variant="outline" onClick={() => void downloadTemplate("csv")}>
          {t("bulkImport.templateCsv")}
        </Button>
        <Button variant="outline" onClick={() => void downloadTemplate("xlsx")}>
          {t("bulkImport.templateXlsx")}
        </Button>
      </PageHeader>

      <Card>
        <CardHeader>
          <CardTitle>{t("bulkImport.stepUpload")}</CardTitle>
        </CardHeader>
        <CardContent className="space-y-3">
          <div className="space-y-1">
            <label className={labelClass} htmlFor="bulk-import-file">
              {t("bulkImport.chooseFile")}
            </label>
            <Input
              id="bulk-import-file"
              type="file"
              accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
              onChange={(event) => void onFileChosen(event.target.files?.[0] ?? null)}
            />
            <p className="text-sm text-muted-foreground">
              {t("bulkImport.chooseFileHelp", { currency })}
            </p>
          </div>
          {previewing ? <p className="text-sm">{t("bulkImport.previewing")}</p> : null}
          {preview ? (
            <div className="space-y-2">
              <p className="text-sm font-medium">
                {t("bulkImport.fileSummary", {
                  filename: preview.filename,
                  rows: preview.total_rows,
                  format: preview.format.toUpperCase(),
                })}
              </p>
              {preview.previous_job ? (
                <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                  {t("bulkImport.previousJobWarning", {
                    date: preview.previous_job.created_at ?? "",
                    status: t(JOB_STATUS_KEYS[preview.previous_job.status] ?? "bulkImport.jobCompleted"),
                  })}
                </p>
              ) : null}
            </div>
          ) : null}
        </CardContent>
      </Card>

      {preview ? (
        <Card>
          <CardHeader>
            <CardTitle>{t("bulkImport.stepMapping")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("bulkImport.column")}</TableHead>
                    <TableHead>{t("bulkImport.sample")}</TableHead>
                    <TableHead>{t("bulkImport.mapsTo")}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {preview.headers.map((header, column) => (
                    <TableRow key={column}>
                      <TableCell className="font-medium">{header || `#${column + 1}`}</TableCell>
                      <TableCell className="max-w-28 sm:max-w-56 truncate text-muted-foreground">
                        {preview.sample_rows
                          .map((row) => row[column] ?? "")
                          .filter((value) => value !== "")
                          .slice(0, 2)
                          .join(" · ") || "—"}
                      </TableCell>
                      <TableCell>
                        <label className="sr-only" htmlFor={`bulk-import-map-${column}`}>
                          {t("bulkImport.mapsTo")} — {header || `#${column + 1}`}
                        </label>
                        <select
                          id={`bulk-import-map-${column}`}
                          className={selectClass}
                          value={mapping[String(column)] ?? ""}
                          onChange={(event) => changeMapping(column, event.target.value)}
                        >
                          <option value="">{t("bulkImport.ignoreColumn")}</option>
                          {IMPORT_FIELDS.map((field) => (
                            <option key={field} value={field}>
                              {t(FIELD_LABEL_KEYS[field])}
                            </option>
                          ))}
                        </select>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            {!skuMapped ? (
              <p className="text-sm font-medium text-destructive">{t("bulkImport.skuNotMapped")}</p>
            ) : null}
            <p className="text-sm text-muted-foreground">{t("bulkImport.emptyCellHelp")}</p>

            <div className="grid gap-4 sm:grid-cols-3">
              <div className="space-y-1">
                <label className={labelClass} htmlFor="bulk-import-mode">
                  {t("bulkImport.mode")}
                </label>
                <select
                  id="bulk-import-mode"
                  className={selectClass}
                  value={settings.mode}
                  onChange={(event) => changeSettings({ mode: event.target.value as ImportMode })}
                >
                  {IMPORT_MODES.map((mode) => (
                    <option key={mode} value={mode}>
                      {t(MODE_LABEL_KEYS[mode])}
                    </option>
                  ))}
                </select>
              </div>
              <div className="space-y-1">
                <label className={labelClass} htmlFor="bulk-import-default-status">
                  {t("bulkImport.defaultStatus")}
                </label>
                <select
                  id="bulk-import-default-status"
                  className={selectClass}
                  value={settings.default_status}
                  onChange={(event) =>
                    changeSettings({ default_status: event.target.value as ImportSettings["default_status"] })
                  }
                >
                  <option value="draft">{t("bulkImport.statusDraft")}</option>
                  <option value="active">{t("bulkImport.statusActive")}</option>
                </select>
              </div>
              <label className="flex items-end gap-2 pb-2 text-sm" htmlFor="bulk-import-create-missing">
                <input
                  id="bulk-import-create-missing"
                  type="checkbox"
                  checked={settings.create_missing_categories}
                  onChange={(event) => changeSettings({ create_missing_categories: event.target.checked })}
                />
                {t("bulkImport.createMissing")}
              </label>
            </div>
          </CardContent>
        </Card>
      ) : null}

      {preview ? (
        <Card>
          <CardHeader>
            <CardTitle>{t("bulkImport.stepRun")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="flex flex-wrap gap-2">
              <Button variant="outline" disabled={!skuMapped || dryRunning || running} onClick={() => void runDryRun()}>
                {dryRunning ? t("bulkImport.dryRunning") : t("bulkImport.dryRun")}
              </Button>
              <Button disabled={!skuMapped || running} onClick={() => void startImport()}>
                {running ? t("bulkImport.importing") : t("bulkImport.startImport")}
              </Button>
              {activeJob && !TERMINAL.includes(activeJob.status) ? (
                <Button
                  variant="outline"
                  onClick={() =>
                    void jobAction(async () => {
                      const cancelled = await bulkImportService.cancelJob(activeJob.id);
                      setActiveJob(cancelled);
                    })
                  }
                >
                  {t("bulkImport.cancel")}
                </Button>
              ) : null}
            </div>
            {dryRun ? (
              <p className="text-sm font-medium">
                {t("bulkImport.dryRunResult", {
                  created: dryRun.created,
                  updated: dryRun.updated,
                  skipped: dryRun.skipped,
                  failed: dryRun.failed,
                })}
              </p>
            ) : null}
            {activeJob ? (
              <div className="space-y-2">
                <div
                  className="h-3 w-full overflow-hidden rounded-full bg-muted"
                  role="progressbar"
                  aria-valuenow={activeJob.progress_percent}
                  aria-valuemin={0}
                  aria-valuemax={100}
                  aria-label={t("bulkImport.colProgress")}
                >
                  <div
                    className="h-full bg-primary transition-all"
                    style={{ width: `${activeJob.progress_percent}%` }}
                  />
                </div>
                <p className="text-sm">
                  {t("bulkImport.progress", {
                    processed: activeJob.processed_rows,
                    total: activeJob.total_rows,
                    percent: activeJob.progress_percent,
                  })}{" "}
                  · {t(JOB_STATUS_KEYS[activeJob.status] ?? "bulkImport.jobRunning")} ·{" "}
                  {t("bulkImport.colCreated")} {activeJob.created_count} · {t("bulkImport.colUpdated")}{" "}
                  {activeJob.updated_count} · {t("bulkImport.colSkipped")} {activeJob.skipped_count} ·{" "}
                  {t("bulkImport.colFailed")} {activeJob.failed_count}
                </p>
                {activeJob.failure_message ? (
                  <p className="text-sm text-destructive">{activeJob.failure_message}</p>
                ) : null}
              </div>
            ) : null}
            {issues.length > 0 ? (
              <div className="space-y-2">
                <h3 className="text-sm font-semibold">{t("bulkImport.issuesTitle")}</h3>
                <ul className="max-h-64 space-y-1 overflow-y-auto text-sm">
                  {issues.map((issue, index) => (
                    <li key={index} className="flex flex-wrap items-baseline gap-2">
                      <Badge variant={issue.level === "error" ? "destructive" : "secondary"}>
                        {t(issue.level === "error" ? "bulkImport.levelError" : "bulkImport.levelWarning")}
                      </Badge>
                      <span className="font-medium">{t("bulkImport.issueRow", { row: issue.row })}</span>
                      {issue.sku ? <span>{issue.sku}</span> : null}
                      {issue.field ? <span className="text-muted-foreground">{issue.field}</span> : null}
                      <span>{issue.message}</span>
                    </li>
                  ))}
                </ul>
              </div>
            ) : dryRun ? (
              <p className="text-sm text-muted-foreground">{t("bulkImport.noIssues")}</p>
            ) : null}
          </CardContent>
        </Card>
      ) : null}

      <Card>
        <CardHeader>
          <CardTitle>{t("bulkImport.history")}</CardTitle>
        </CardHeader>
        <CardContent>
          {historyLoading ? (
            <p className="text-sm">{t("bulkImport.loading")}</p>
          ) : historyError ? (
            <p className="text-sm text-destructive">{t("bulkImport.loadError")}</p>
          ) : jobs.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("bulkImport.noJobs")}</p>
          ) : (
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{t("bulkImport.colFile")}</TableHead>
                    <TableHead>{t("bulkImport.colStatus")}</TableHead>
                    <TableHead>{t("bulkImport.colProgress")}</TableHead>
                    <TableHead>{t("bulkImport.colCreated")}</TableHead>
                    <TableHead>{t("bulkImport.colUpdated")}</TableHead>
                    <TableHead>{t("bulkImport.colSkipped")}</TableHead>
                    <TableHead>{t("bulkImport.colFailed")}</TableHead>
                    <TableHead>{t("bulkImport.colStarted")}</TableHead>
                    <TableHead>{t("bulkImport.colActions")}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {jobs.map((job) => (
                    <TableRow key={job.id}>
                      <TableCell className="max-w-48 truncate font-medium">{job.filename}</TableCell>
                      <TableCell>
                        <Badge variant={job.failed_count > 0 ? "destructive" : "secondary"}>
                          {t(JOB_STATUS_KEYS[job.status] ?? "bulkImport.jobRunning")}
                        </Badge>
                      </TableCell>
                      <TableCell>
                        {job.processed_rows}/{job.total_rows}
                      </TableCell>
                      <TableCell>{job.created_count}</TableCell>
                      <TableCell>{job.updated_count}</TableCell>
                      <TableCell>{job.skipped_count}</TableCell>
                      <TableCell>{job.failed_count}</TableCell>
                      <TableCell className="whitespace-nowrap">{job.created_at ?? "—"}</TableCell>
                      <TableCell>
                        <div className="flex flex-wrap gap-1">
                          {!TERMINAL.includes(job.status) ? (
                            <Button size="sm" variant="outline" disabled={running} onClick={() => void driveJob(job)}>
                              {t("bulkImport.resume")}
                            </Button>
                          ) : null}
                          {job.error_count > 0 ? (
                            <Button
                              size="sm"
                              variant="outline"
                              onClick={() =>
                                void jobAction(async () => {
                                  const { blob, filename } = await bulkImportService.errorReport(job.id);
                                  saveBlob(blob, filename);
                                })
                              }
                            >
                              {t("bulkImport.errorReport")}
                            </Button>
                          ) : null}
                          {TERMINAL.includes(job.status) || job.status === "failed" ? (
                            <Button
                              size="sm"
                              variant="outline"
                              onClick={() => {
                                if (window.confirm(t("bulkImport.deleteConfirm"))) {
                                  void jobAction(async () => {
                                    await bulkImportService.deleteJob(job.id);
                                    if (selectedJob?.id === job.id) setSelectedJob(null);
                                    if (activeJob?.id === job.id) setActiveJob(null);
                                  });
                                }
                              }}
                            >
                              {t("bulkImport.deleteJob")}
                            </Button>
                          ) : null}
                        </div>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  );
}

export default function BulkImportAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <BulkImportPage />
    </RoleGate>
  );
}
