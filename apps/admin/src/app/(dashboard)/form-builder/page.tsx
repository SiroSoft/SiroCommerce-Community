"use client";

/**
 * Form Builder admin (siro/form-builder): form editor with typed fields
 * and multilingual labels, publish/unpublish, and the submission inbox
 * (filter/search/status/CSV export). All copy comes from the admin
 * locale dictionaries (en/vi/de/ja/zh parity).
 */

import { useCallback, useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { PageHeader } from "@/components/page-header";
import { Badge } from "@/components/ui/badge";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { RoleGate } from "@/components/capability-gate";
import { useI18n } from "@/lib/i18n";
import { toast } from "@/hooks/use-toast";
import {
  FORM_FIELD_TYPES,
  formBuilderService,
  type BuilderForm,
  type FormBuilderStatus,
  type FormFieldType,
  type FormLocale,
  type FormSubmission,
  type FormSubmissionStatus,
  type SaveFormInput,
} from "@/services/form-builder.service";

type DraftField = {
  key: string;
  type: FormFieldType;
  required: boolean;
  labels: Record<FormLocale, string>;
  placeholder: string;
  helpText: string;
  optionsText: string;
  optionLabels: Record<string, Partial<Record<FormLocale, string>>>;
  minLength: string;
  maxLength: string;
  pattern: string;
};

type DraftForm = {
  slug: string;
  title: string;
  description: string;
  published: boolean;
  notifyEmail: string;
  successMessage: string;
  rateLimit: string;
  fields: DraftField[];
};

const PAGE_SIZE = 50;
const selectClass = "flex h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";

function emptyField(): DraftField {
  return {
    key: "",
    type: "text",
    required: false,
    labels: { en: "", vi: "", de: "", ja: "", zh: "" },
    placeholder: "",
    helpText: "",
    optionsText: "",
    optionLabels: {},
    minLength: "",
    maxLength: "",
    pattern: "",
  };
}

function emptyDraft(): DraftForm {
  return {
    slug: "",
    title: "",
    description: "",
    published: false,
    notifyEmail: "",
    successMessage: "",
    rateLimit: "10",
    fields: [emptyField()],
  };
}

function draftFromForm(form: BuilderForm): DraftForm {
  return {
    slug: form.slug,
    title: form.title,
    description: form.description ?? "",
    published: form.published,
    notifyEmail: form.notify_email ?? "",
    successMessage: form.success_message ?? "",
    rateLimit: String(form.rate_limit_per_hour),
    fields: form.fields.map((field) => ({
      key: field.key,
      type: field.type,
      required: field.required,
      labels: {
        en: field.labels.en ?? "",
        vi: field.labels.vi ?? "",
        de: field.labels.de ?? "",
        ja: field.labels.ja ?? "",
        zh: field.labels.zh ?? "",
      },
      placeholder: field.placeholder ?? "",
      helpText: field.help_text ?? "",
      // The one-line editor edits the English label only; every other
      // locale's option labels ride along in optionLabels so re-saving
      // in the admin never collapses them (or overwrites en with the
      // label resolved for the admin's own locale).
      optionsText: field.options
        .map((option) => {
          const en = option.labels.en ?? "";
          return en !== "" && en !== option.value ? `${option.value}|${en}` : option.value;
        })
        .join("\n"),
      optionLabels: Object.fromEntries(field.options.map((option) => [option.value, { ...option.labels }])),
      minLength: field.min_length === null ? "" : String(field.min_length),
      maxLength: field.max_length === null ? "" : String(field.max_length),
      pattern: field.pattern ?? "",
    })),
  };
}

function parseOptions(
  text: string,
  preserved: Record<string, Partial<Record<FormLocale, string>>> = {},
): Array<{ value: string; labels: Partial<Record<FormLocale, string>> }> {
  return text
    .split("\n")
    .map((line) => line.trim())
    .filter((line) => line !== "")
    .map((line) => {
      const [value, ...rest] = line.split("|");
      const label = rest.join("|").trim();
      const optionValue = (value ?? "").trim();
      const labels: Partial<Record<FormLocale, string>> = { ...(preserved[optionValue] ?? {}) };
      if (label !== "") labels.en = label;
      else delete labels.en;
      return { value: optionValue, labels };
    })
    .filter((option) => option.value !== "");
}

function optionalInt(text: string): number | null {
  const trimmed = text.trim();
  if (trimmed === "") return null;
  const parsed = Number.parseInt(trimmed, 10);
  return Number.isNaN(parsed) ? null : parsed;
}

function toSaveInput(draft: DraftForm, createOnly: boolean): SaveFormInput {
  return {
    slug: draft.slug.trim(),
    create_only: createOnly,
    title: draft.title.trim(),
    description: draft.description.trim() === "" ? null : draft.description.trim(),
    published: draft.published,
    notify_email: draft.notifyEmail.trim() === "" ? null : draft.notifyEmail.trim(),
    success_message: draft.successMessage.trim() === "" ? null : draft.successMessage.trim(),
    rate_limit_per_hour: optionalInt(draft.rateLimit) ?? 10,
    fields: draft.fields.map((field) => {
      const labels: Partial<Record<FormLocale, string>> = {};
      (Object.keys(field.labels) as FormLocale[]).forEach((locale) => {
        const value = field.labels[locale].trim();
        if (value !== "") labels[locale] = value;
      });
      return {
        key: field.key.trim(),
        type: field.type,
        required: field.required,
        labels,
        placeholder: field.placeholder.trim() === "" ? null : field.placeholder.trim(),
        help_text: field.helpText.trim() === "" ? null : field.helpText.trim(),
        options: parseOptions(field.optionsText, field.optionLabels),
        min_length: optionalInt(field.minLength),
        max_length: optionalInt(field.maxLength),
        pattern: field.pattern.trim() === "" ? null : field.pattern.trim(),
      };
    }),
  };
}

function valueText(value: unknown, yes: string, no: string): string {
  if (value === null || value === undefined) return "—";
  if (typeof value === "boolean") return value ? yes : no;
  if (Array.isArray(value)) return value.map((entry) => String(entry)).join("; ");
  return String(value);
}

function FormBuilderPage() {
  const { t } = useI18n();
  const [forms, setForms] = useState<BuilderForm[]>([]);
  const [status, setStatus] = useState<FormBuilderStatus | null>(null);
  const [loadError, setLoadError] = useState(false);
  const [draft, setDraft] = useState<DraftForm | null>(null);
  const [editingSlug, setEditingSlug] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [tab, setTab] = useState<"forms" | "submissions">("forms");
  const [submissions, setSubmissions] = useState<FormSubmission[]>([]);
  const [filterForm, setFilterForm] = useState("");
  const [filterStatus, setFilterStatus] = useState("");
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<FormSubmission | null>(null);
  const [formsLoading, setFormsLoading] = useState(true);
  const [submissionsLoading, setSubmissionsLoading] = useState(false);
  const [page, setPage] = useState(0);
  const [totalSubmissions, setTotalSubmissions] = useState(0);

  const typeLabel = (type: FormFieldType): string => {
    const labels: Record<FormFieldType, string> = {
      text: t("formBuilder.typeText"),
      email: t("formBuilder.typeEmail"),
      phone: t("formBuilder.typePhone"),
      textarea: t("formBuilder.typeTextarea"),
      select: t("formBuilder.typeSelect"),
      radio: t("formBuilder.typeRadio"),
      checkbox: t("formBuilder.typeCheckbox"),
      date: t("formBuilder.typeDate"),
    };
    return labels[type];
  };

  const notificationLabel = (value: string): string =>
    value === "sent"
      ? t("formBuilder.notificationSent")
      : value === "failed"
        ? t("formBuilder.notificationFailed")
        : value === "not_configured"
          ? t("formBuilder.notificationNotConfigured")
          : t("formBuilder.notificationNotRequested");

  const statusLabel = (value: string): string =>
    value === "read"
      ? t("formBuilder.statusRead")
      : value === "archived"
        ? t("formBuilder.statusArchived")
        : t("formBuilder.statusNew");

  const loadForms = useCallback(async () => {
    setFormsLoading(true);
    try {
      const [formList, statusResult] = await Promise.all([
        formBuilderService.forms(),
        formBuilderService.status(),
      ]);
      setForms(formList);
      setStatus(statusResult);
      setLoadError(false);
    } catch {
      setLoadError(true);
    } finally {
      setFormsLoading(false);
    }
  }, []);

  const submissionsSeq = useRef(0);
  const loadSubmissions = useCallback(async () => {
    const seq = ++submissionsSeq.current;
    setSubmissionsLoading(true);
    try {
      const result = await formBuilderService.submissions({
        formSlug: filterForm || undefined,
        status: filterStatus || undefined,
        query: search.trim() || undefined,
        limit: PAGE_SIZE,
        offset: page * PAGE_SIZE,
      });
      if (seq !== submissionsSeq.current) return;
      setSubmissions(result.submissions);
      setTotalSubmissions(result.total);
    } catch {
      if (seq === submissionsSeq.current) {
        toast({ title: t("formBuilder.actionFailed"), variant: "destructive" });
      }
    } finally {
      if (seq === submissionsSeq.current) setSubmissionsLoading(false);
    }
    // t is stable enough for this page; filters drive reloads.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [filterForm, filterStatus, search, page]);

  useEffect(() => {
    void loadForms();
  }, [loadForms]);

  useEffect(() => {
    if (tab !== "submissions") return;
    const timer = setTimeout(() => void loadSubmissions(), 300);
    return () => clearTimeout(timer);
  }, [tab, loadSubmissions]);

  const fail = (cause: unknown) => {
    toast({
      title: t("formBuilder.actionFailed"),
      description: cause instanceof Error ? cause.message : undefined,
      variant: "destructive",
    });
  };

  const save = async () => {
    if (draft === null) return;
    if (editingSlug === null && forms.some((form) => form.slug === draft.slug.trim().toLowerCase())) {
      toast({ title: t("formBuilder.slugExists"), variant: "destructive" });
      return;
    }
    setSaving(true);
    try {
      await formBuilderService.saveForm(toSaveInput(draft, editingSlug === null));
      toast({ title: t("formBuilder.saved") });
      setDraft(null);
      await loadForms();
    } catch (cause) {
      fail(cause);
    } finally {
      setSaving(false);
    }
  };

  const togglePublished = async (form: BuilderForm) => {
    try {
      await formBuilderService.setPublished(form.slug, !form.published);
      toast({ title: form.published ? t("formBuilder.unpublishedToast") : t("formBuilder.publishedToast") });
      await loadForms();
    } catch (cause) {
      fail(cause);
    }
  };

  const remove = async (form: BuilderForm) => {
    if (!window.confirm(t("formBuilder.deleteConfirm", { title: form.title }))) return;
    try {
      await formBuilderService.deleteForm(form.slug);
      toast({ title: t("formBuilder.deleted") });
      if (draft?.slug === form.slug) setDraft(null);
      await loadForms();
    } catch (cause) {
      fail(cause);
    }
  };

  const updateSubmissionStatus = async (submission: FormSubmission, next: FormSubmissionStatus) => {
    try {
      const updated = await formBuilderService.setSubmissionStatus(submission.id, next);
      setSubmissions((current) => current.map((entry) => (entry.id === updated.id ? updated : entry)));
      if (selected?.id === updated.id) setSelected(updated);
    } catch (cause) {
      fail(cause);
    }
  };

  const exportCsv = async () => {
    try {
      const { blob, filename, truncated } = await formBuilderService.exportCsv({
        formSlug: filterForm || undefined,
        status: filterStatus || undefined,
        query: search.trim() || undefined,
      });
      const url = URL.createObjectURL(blob);
      const anchor = document.createElement("a");
      anchor.href = url;
      anchor.download = filename;
      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();
      URL.revokeObjectURL(url);
      if (truncated) toast({ title: t("formBuilder.exportTruncated"), variant: "destructive" });
    } catch (cause) {
      fail(cause);
    }
  };

  const updateField = (index: number, patch: Partial<DraftField>) => {
    setDraft((current) =>
      current === null
        ? current
        : { ...current, fields: current.fields.map((field, i) => (i === index ? { ...field, ...patch } : field)) },
    );
  };

  return (
    <div className="space-y-6">
      <PageHeader title={t("formBuilder.title")} description={t("formBuilder.description")}>
        <Button onClick={() => { setEditingSlug(null); setDraft(emptyDraft()); }}>{t("formBuilder.newForm")}</Button>
      </PageHeader>

      {loadError ? (
        <p role="alert" className="text-sm text-destructive">{t("formBuilder.loadError")}</p>
      ) : null}
      {status !== null ? (
        <p className="text-sm text-muted-foreground">
          {status.mail_configured ? t("formBuilder.mailConfigured") : t("formBuilder.mailNotConfigured")}
        </p>
      ) : null}

      <div className="flex gap-2">
        <Button variant={tab === "forms" ? "default" : "outline"} onClick={() => setTab("forms")}>
          {t("formBuilder.forms")}
        </Button>
        <Button variant={tab === "submissions" ? "default" : "outline"} onClick={() => setTab("submissions")}>
          {t("formBuilder.submissions")}
          {status !== null && status.submissions_new > 0 ? ` (${status.submissions_new})` : ""}
        </Button>
      </div>

      {tab === "forms" ? (
        <>
          {formsLoading ? (
            <p role="status" className="text-sm text-muted-foreground">{t("formBuilder.loading")}</p>
          ) : forms.length === 0 ? (
            loadError ? null : <p className="text-sm text-muted-foreground">{t("formBuilder.noForms")}</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{t("formBuilder.formTitle")}</TableHead>
                  <TableHead>{t("formBuilder.slug")}</TableHead>
                  <TableHead>{t("formBuilder.fields")}</TableHead>
                  <TableHead>{t("formBuilder.status")}</TableHead>
                  <TableHead>{t("formBuilder.notifyEmail")}</TableHead>
                  <TableHead />
                </TableRow>
              </TableHeader>
              <TableBody>
                {forms.map((form) => (
                  <TableRow key={form.id}>
                    <TableCell className="font-medium break-words">{form.title}</TableCell>
                    <TableCell>/forms/{form.slug}</TableCell>
                    <TableCell>{form.fields.length}</TableCell>
                    <TableCell>
                      <Badge variant={form.published ? "default" : "secondary"}>
                        {form.published ? t("formBuilder.published") : t("formBuilder.draft")}
                      </Badge>
                    </TableCell>
                    <TableCell>{form.notify_email ?? "—"}</TableCell>
                    <TableCell>
                      <div className="flex flex-wrap gap-2">
                        <Button size="sm" variant="outline" onClick={() => { setEditingSlug(form.slug); setDraft(draftFromForm(form)); }}>
                          {t("formBuilder.editForm")}
                        </Button>
                        <Button size="sm" variant="outline" onClick={() => void togglePublished(form)}>
                          {form.published ? t("formBuilder.unpublish") : t("formBuilder.publish")}
                        </Button>
                        <Button size="sm" variant="destructive" onClick={() => void remove(form)}>
                          {t("formBuilder.deleteForm")}
                        </Button>
                      </div>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}
        </>
      ) : (
        <div className="space-y-4">
          <div className="flex flex-wrap items-end gap-3">
            <div className="space-y-1">
              <label className={labelClass} htmlFor="fb-filter-form">{t("formBuilder.filterForm")}</label>
              <select id="fb-filter-form" className={selectClass} value={filterForm} onChange={(event) => { setFilterForm(event.target.value); setPage(0); }}>
                <option value="">{t("formBuilder.allForms")}</option>
                {forms.map((form) => (
                  <option key={form.id} value={form.slug}>{form.title}</option>
                ))}
              </select>
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="fb-filter-status">{t("formBuilder.filterStatus")}</label>
              <select id="fb-filter-status" className={selectClass} value={filterStatus} onChange={(event) => { setFilterStatus(event.target.value); setPage(0); }}>
                <option value="">{t("formBuilder.allStatuses")}</option>
                <option value="new">{t("formBuilder.statusNew")}</option>
                <option value="read">{t("formBuilder.statusRead")}</option>
                <option value="archived">{t("formBuilder.statusArchived")}</option>
              </select>
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="fb-search">{t("formBuilder.search")}</label>
              <Input id="fb-search" value={search} onChange={(event) => { setSearch(event.target.value); setPage(0); }} />
            </div>
            <Button variant="outline" onClick={() => void exportCsv()}>{t("formBuilder.exportCsv")}</Button>
          </div>

          {submissionsLoading && submissions.length === 0 ? (
            <p role="status" className="text-sm text-muted-foreground">{t("formBuilder.loading")}</p>
          ) : submissions.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("formBuilder.noSubmissions")}</p>
          ) : (
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{t("formBuilder.filterForm")}</TableHead>
                  <TableHead>{t("formBuilder.status")}</TableHead>
                  <TableHead>{t("formBuilder.values")}</TableHead>
                  <TableHead>{t("formBuilder.notification")}</TableHead>
                  <TableHead>{t("formBuilder.submittedAt")}</TableHead>
                  <TableHead />
                </TableRow>
              </TableHeader>
              <TableBody>
                {submissions.map((submission) => (
                  <TableRow key={submission.id}>
                    <TableCell>{submission.form_slug}</TableCell>
                    <TableCell>
                      <Badge variant={submission.status === "new" ? "default" : "secondary"}>
                        {statusLabel(submission.status)}
                      </Badge>
                    </TableCell>
                    <TableCell className="max-w-xs truncate">
                      {Object.entries(submission.values).map(([key, value]) => `${key}: ${valueText(value, t("formBuilder.yes"), t("formBuilder.no"))}`).join(" · ")}
                    </TableCell>
                    <TableCell>{notificationLabel(submission.notification_status)}</TableCell>
                    <TableCell>{submission.created_at?.slice(0, 16).replace("T", " ") ?? "—"}</TableCell>
                    <TableCell>
                      <div className="flex flex-wrap gap-2">
                        <Button size="sm" variant="outline" onClick={() => setSelected(submission)}>
                          {t("formBuilder.view")}
                        </Button>
                        {submission.status === "new" ? (
                          <Button size="sm" variant="outline" onClick={() => void updateSubmissionStatus(submission, "read")}>
                            {t("formBuilder.markRead")}
                          </Button>
                        ) : null}
                        {submission.status !== "archived" ? (
                          <Button size="sm" variant="outline" onClick={() => void updateSubmissionStatus(submission, "archived")}>
                            {t("formBuilder.archive")}
                          </Button>
                        ) : (
                          <Button size="sm" variant="outline" onClick={() => void updateSubmissionStatus(submission, "new")}>
                            {t("formBuilder.reopen")}
                          </Button>
                        )}
                      </div>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          )}

          {totalSubmissions > PAGE_SIZE ? (
            <div className="flex flex-wrap items-center gap-3">
              <Button size="sm" variant="outline" disabled={page === 0 || submissionsLoading} onClick={() => setPage(page - 1)}>
                {t("formBuilder.previousPage")}
              </Button>
              <span className="text-sm text-muted-foreground">
                {t("formBuilder.pageInfo", {
                  page: page + 1,
                  pages: Math.max(1, Math.ceil(totalSubmissions / PAGE_SIZE)),
                  total: totalSubmissions,
                })}
              </span>
              <Button
                size="sm"
                variant="outline"
                disabled={(page + 1) * PAGE_SIZE >= totalSubmissions || submissionsLoading}
                onClick={() => setPage(page + 1)}
              >
                {t("formBuilder.nextPage")}
              </Button>
            </div>
          ) : null}

          {selected !== null ? (
            <Card>
              <CardHeader>
                <CardTitle>
                  {selected.form_slug} · {statusLabel(selected.status)}
                </CardTitle>
              </CardHeader>
              <CardContent className="space-y-2">
                {Object.entries(selected.values).map(([key, value]) => (
                  <p key={key} className="text-sm break-words">
                    <span className="font-medium">{key}:</span> {valueText(value, t("formBuilder.yes"), t("formBuilder.no"))}
                  </p>
                ))}
                <p className="text-sm text-muted-foreground">
                  {t("formBuilder.notification")}: {notificationLabel(selected.notification_status)}
                </p>
                <Button size="sm" variant="outline" onClick={() => setSelected(null)}>
                  {t("formBuilder.close")}
                </Button>
              </CardContent>
            </Card>
          ) : null}
        </div>
      )}

      {draft !== null ? (
        <Card>
          <CardHeader>
            <CardTitle>{editingSlug !== null ? t("formBuilder.editForm") : t("formBuilder.newForm")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-5">
            <div className="grid gap-4 md:grid-cols-2">
              <div className="space-y-1">
                <label className={labelClass} htmlFor="fb-slug">{t("formBuilder.slug")}</label>
                <Input id="fb-slug" value={draft.slug} disabled={editingSlug !== null} onChange={(event) => setDraft({ ...draft, slug: event.target.value })} />
                <p className="text-xs text-muted-foreground">{t("formBuilder.slugHelp")}</p>
              </div>
              <div className="space-y-1">
                <label className={labelClass} htmlFor="fb-title">{t("formBuilder.formTitle")}</label>
                <Input id="fb-title" value={draft.title} onChange={(event) => setDraft({ ...draft, title: event.target.value })} />
              </div>
              <div className="space-y-1 md:col-span-2">
                <label className={labelClass} htmlFor="fb-description">{t("formBuilder.descriptionLabel")}</label>
                <Textarea id="fb-description" value={draft.description} onChange={(event) => setDraft({ ...draft, description: event.target.value })} />
              </div>
              <div className="space-y-1">
                <label className={labelClass} htmlFor="fb-notify">{t("formBuilder.notifyEmail")}</label>
                <Input id="fb-notify" type="email" value={draft.notifyEmail} onChange={(event) => setDraft({ ...draft, notifyEmail: event.target.value })} />
                <p className="text-xs text-muted-foreground">{t("formBuilder.notifyEmailHelp")}</p>
              </div>
              <div className="space-y-1">
                <label className={labelClass} htmlFor="fb-success">{t("formBuilder.successMessage")}</label>
                <Input id="fb-success" value={draft.successMessage} onChange={(event) => setDraft({ ...draft, successMessage: event.target.value })} />
              </div>
              <div className="space-y-1">
                <label className={labelClass} htmlFor="fb-rate">{t("formBuilder.rateLimit")}</label>
                <Input id="fb-rate" type="number" min={0} max={1000} value={draft.rateLimit} onChange={(event) => setDraft({ ...draft, rateLimit: event.target.value })} />
                <p className="text-xs text-muted-foreground">{t("formBuilder.rateLimitHelp")}</p>
              </div>
              <label className="flex items-center gap-2 self-end pb-2 text-sm font-medium">
                <input
                  type="checkbox"
                  checked={draft.published}
                  onChange={(event) => setDraft({ ...draft, published: event.target.checked })}
                />
                {t("formBuilder.published")}
              </label>
            </div>

            <div className="space-y-4">
              <div className="flex items-center justify-between">
                <h2 className="text-base font-semibold">{t("formBuilder.fields")}</h2>
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => setDraft({ ...draft, fields: [...draft.fields, emptyField()] })}
                >
                  {t("formBuilder.addField")}
                </Button>
              </div>
              {draft.fields.map((field, index) => (
                <div key={index} className="space-y-3 rounded-md border p-4">
                  <div className="grid gap-3 md:grid-cols-4">
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-key-${index}`}>{t("formBuilder.fieldKey")}</label>
                      <Input
                        id={`fb-field-key-${index}`}
                        value={field.key}
                        onChange={(event) => updateField(index, { key: event.target.value })}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-type-${index}`}>{t("formBuilder.fieldType")}</label>
                      <select
                        id={`fb-field-type-${index}`}
                        className={selectClass}
                        value={field.type}
                        onChange={(event) => updateField(index, { type: event.target.value as FormFieldType })}
                      >
                        {FORM_FIELD_TYPES.map((type) => (
                          <option key={type} value={type}>{typeLabel(type)}</option>
                        ))}
                      </select>
                    </div>
                    <label className="flex items-center gap-2 self-end pb-2 text-sm font-medium">
                      <input
                        type="checkbox"
                        checked={field.required}
                        onChange={(event) => updateField(index, { required: event.target.checked })}
                      />
                      {t("formBuilder.required")}
                    </label>
                    <div className="self-end pb-1">
                      <Button
                        size="sm"
                        variant="destructive"
                        disabled={draft.fields.length <= 1}
                        onClick={() => setDraft({ ...draft, fields: draft.fields.filter((_, i) => i !== index) })}
                      >
                        {t("formBuilder.removeField")}
                      </Button>
                    </div>
                  </div>
                  <div className="grid gap-3 md:grid-cols-3">
                    {(
                      [
                        ["en", t("formBuilder.labelEn")],
                        ["vi", t("formBuilder.labelVi")],
                        ["de", t("formBuilder.labelDe")],
                        ["ja", t("formBuilder.labelJa")],
                        ["zh", t("formBuilder.labelZh")],
                      ] as Array<[FormLocale, string]>
                    ).map(([locale, label]) => (
                      <div key={locale} className="space-y-1">
                        <label className={labelClass} htmlFor={`fb-field-label-${locale}-${index}`}>{label}</label>
                        <Input
                          id={`fb-field-label-${locale}-${index}`}
                          value={field.labels[locale]}
                          onChange={(event) =>
                            updateField(index, { labels: { ...field.labels, [locale]: event.target.value } })
                          }
                        />
                      </div>
                    ))}
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-placeholder-${index}`}>{t("formBuilder.placeholder")}</label>
                      <Input
                        id={`fb-field-placeholder-${index}`}
                        value={field.placeholder}
                        onChange={(event) => updateField(index, { placeholder: event.target.value })}
                      />
                    </div>
                  </div>
                  {field.type === "select" || field.type === "radio" || field.type === "checkbox" ? (
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-options-${index}`}>{t("formBuilder.options")}</label>
                      <Textarea
                        id={`fb-field-options-${index}`}
                        value={field.optionsText}
                        onChange={(event) => updateField(index, { optionsText: event.target.value })}
                      />
                      <p className="text-xs text-muted-foreground">{t("formBuilder.optionsHelp")}</p>
                    </div>
                  ) : null}
                  <div className="grid gap-3 md:grid-cols-4">
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-help-${index}`}>{t("formBuilder.helpText")}</label>
                      <Input
                        id={`fb-field-help-${index}`}
                        value={field.helpText}
                        onChange={(event) => updateField(index, { helpText: event.target.value })}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-min-${index}`}>{t("formBuilder.minLength")}</label>
                      <Input
                        id={`fb-field-min-${index}`}
                        type="number"
                        min={0}
                        value={field.minLength}
                        onChange={(event) => updateField(index, { minLength: event.target.value })}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-max-${index}`}>{t("formBuilder.maxLength")}</label>
                      <Input
                        id={`fb-field-max-${index}`}
                        type="number"
                        min={0}
                        value={field.maxLength}
                        onChange={(event) => updateField(index, { maxLength: event.target.value })}
                      />
                    </div>
                    <div className="space-y-1">
                      <label className={labelClass} htmlFor={`fb-field-pattern-${index}`}>{t("formBuilder.pattern")}</label>
                      <Input
                        id={`fb-field-pattern-${index}`}
                        value={field.pattern}
                        onChange={(event) => updateField(index, { pattern: event.target.value })}
                      />
                    </div>
                  </div>
                </div>
              ))}
            </div>

            <div className="flex gap-2">
              <Button disabled={saving} onClick={() => void save()}>
                {saving ? t("formBuilder.saving") : t("formBuilder.saveForm")}
              </Button>
              <Button variant="outline" onClick={() => setDraft(null)}>
                {t("formBuilder.cancel")}
              </Button>
            </div>
          </CardContent>
        </Card>
      ) : null}
    </div>
  );
}

export default function FormBuilderAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <FormBuilderPage />
    </RoleGate>
  );
}
