import api, { fetchWithAuth } from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/form-builder";

export const FORM_FIELD_TYPES = [
  "text",
  "email",
  "phone",
  "textarea",
  "select",
  "radio",
  "checkbox",
  "date",
] as const;
export type FormFieldType = (typeof FORM_FIELD_TYPES)[number];

export const FORM_LOCALES = ["en", "vi", "de", "ja", "zh"] as const;
export type FormLocale = (typeof FORM_LOCALES)[number];

export type FormFieldOption = {
  value: string;
  label: string;
  labels: Partial<Record<FormLocale, string>>;
};

export type FormField = {
  key: string;
  type: FormFieldType;
  required: boolean;
  label: string;
  labels: Partial<Record<FormLocale, string>>;
  placeholder: string | null;
  help_text: string | null;
  options: FormFieldOption[];
  min_length: number | null;
  max_length: number | null;
  pattern: string | null;
};

export type BuilderForm = {
  id: string;
  slug: string;
  title: string;
  description: string | null;
  fields: FormField[];
  published: boolean;
  create_only?: boolean;
  notify_email: string | null;
  success_message: string | null;
  rate_limit_per_hour: number;
  honeypot_field: string;
  created_at: string | null;
  updated_at: string | null;
};

export type FormSubmissionStatus = "new" | "read" | "archived";

export type FormSubmission = {
  id: string;
  form_id: string;
  form_slug: string;
  values: Record<string, unknown>;
  status: FormSubmissionStatus;
  locale: string;
  notification_status: string;
  created_at: string | null;
  updated_at: string | null;
};

export type FormBuilderStatus = {
  forms: number;
  published_forms: number;
  submissions_new: number;
  submissions_read: number;
  submissions_archived: number;
  mail_configured: boolean;
};

export type SaveFormInput = {
  slug: string;
  title: string;
  description: string | null;
  fields: Array<{
    key: string;
    type: FormFieldType;
    required: boolean;
    labels: Partial<Record<FormLocale, string>>;
    placeholder: string | null;
    help_text: string | null;
    options: Array<{ value: string; labels: Partial<Record<FormLocale, string>> }>;
    min_length: number | null;
    max_length: number | null;
    pattern: string | null;
  }>;
  published: boolean;
  create_only?: boolean;
  notify_email: string | null;
  success_message: string | null;
  rate_limit_per_hour: number;
};

export type SubmissionFilter = {
  formSlug?: string;
  status?: string;
  query?: string;
  limit?: number;
  offset?: number;
};

export type SubmissionPage = {
  submissions: FormSubmission[];
  total: number;
  limit: number;
  offset: number;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

function filterParams(filter: SubmissionFilter): Record<string, string> {
  const params: Record<string, string> = {};
  if (filter.formSlug) params.form_slug = filter.formSlug;
  if (filter.status) params.status = filter.status;
  if (filter.query) params.q = filter.query;
  if (filter.limit !== undefined) params.limit = String(filter.limit);
  if (filter.offset !== undefined) params.offset = String(filter.offset);
  return params;
}

/**
 * Admin client for the siro/form-builder extension. Mutations REQUIRE an
 * Idempotency-Key (ExtensionIdempotencyMiddleware, RULE-E4) — every
 * mutating call sends one. The backend validates field definitions and
 * submission values; this service only transports them.
 */
export const formBuilderService = {
  async forms(): Promise<BuilderForm[]> {
    const result = data(await api.get<{ data: { forms: BuilderForm[] } }>(`${BASE}/admin/forms`));
    return result.forms;
  },

  async saveForm(input: SaveFormInput): Promise<BuilderForm> {
    return data(await api.post<{ data: BuilderForm }>(`${BASE}/admin/forms`, input, withKey()));
  },

  async setPublished(slug: string, published: boolean): Promise<BuilderForm> {
    return data(
      await api.post<{ data: BuilderForm }>(`${BASE}/admin/forms/publish`, { slug, published }, withKey()),
    );
  },

  async deleteForm(slug: string): Promise<{ slug: string; deleted: boolean; submissions_deleted: number }> {
    return data(
      await api.post<{ data: { slug: string; deleted: boolean; submissions_deleted: number } }>(
        `${BASE}/admin/forms/delete`,
        { slug },
        withKey(),
      ),
    );
  },

  async submissions(filter: SubmissionFilter = {}): Promise<SubmissionPage> {
    const result = data(
      await api.get<{ data: Partial<SubmissionPage> & { submissions: FormSubmission[] } }>(
        `${BASE}/admin/submissions`,
        { params: filterParams(filter) },
      ),
    );
    return {
      submissions: result.submissions,
      total: result.total ?? result.submissions.length,
      limit: result.limit ?? result.submissions.length,
      offset: result.offset ?? 0,
    };
  },

  async setSubmissionStatus(id: string, status: FormSubmissionStatus): Promise<FormSubmission> {
    return data(
      await api.post<{ data: FormSubmission }>(`${BASE}/admin/submissions/status`, { id, status }, withKey()),
    );
  },

  async status(): Promise<FormBuilderStatus> {
    return data(await api.get<{ data: FormBuilderStatus }>(`${BASE}/admin/status`));
  },

  /** Download the filtered submissions as CSV (backend-generated). */
  async exportCsv(
    filter: SubmissionFilter = {},
  ): Promise<{ blob: Blob; filename: string; truncated: boolean }> {
    const params = new URLSearchParams(filterParams(filter));
    const suffix = params.toString();
    const response = await fetchWithAuth(
      `${BASE}/admin/submissions/export${suffix ? `?${suffix}` : ""}`,
      { method: "GET", headers: { Accept: "text/csv" } },
    );
    if (!response.ok) {
      const body = (await response.json().catch(() => null)) as { message?: string } | null;
      throw new Error(body?.message ?? `Submission export failed (${response.status})`);
    }
    const disposition = response.headers.get("Content-Disposition") ?? "";
    const match = /filename="?([^";]+)"?/i.exec(disposition);
    return {
      blob: await response.blob(),
      filename: match?.[1] ?? "form-submissions.csv",
      truncated: response.headers.get("X-Form-Builder-Export-Truncated") === "1",
    };
  },
};
