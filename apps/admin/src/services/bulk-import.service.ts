import api, { fetchWithAuth } from "./api";
import { idempotencyKey } from "./merchant.service";

const BASE = "/api/ext/siro/bulk-product-import";

export const IMPORT_FIELDS = [
  "sku",
  "name",
  "slug",
  "price",
  "compare_at_price",
  "stock",
  "description",
  "category",
  "brand",
  "image_url",
  "status",
  "tags",
  "weight_g",
  "attributes",
] as const;
export type ImportField = (typeof IMPORT_FIELDS)[number];

export const IMPORT_MODES = ["upsert", "create_only", "update_only"] as const;
export type ImportMode = (typeof IMPORT_MODES)[number];

export type ImportSettings = {
  mode: ImportMode;
  create_missing_categories: boolean;
  default_status: "draft" | "active";
};

/** Column index (as string) -> target field or null (ignore column). */
export type ImportMapping = Record<string, ImportField | null>;

export type ImportIssue = {
  row: number;
  sku: string;
  level: "error" | "warning";
  field: string;
  message: string;
};

export type ImportJob = {
  id: string;
  filename: string;
  format: string;
  fingerprint: string;
  status: string;
  mode: string;
  locale: string;
  currency: string;
  total_rows: number;
  processed_rows: number;
  progress_percent: number;
  created_count: number;
  updated_count: number;
  skipped_count: number;
  failed_count: number;
  error_count: number;
  actor: string;
  failure_message: string | null;
  created_at: string | null;
  updated_at: string | null;
  completed_at: string | null;
  issues?: ImportIssue[];
  issues_total?: number;
};

export type ImportPreview = {
  format: string;
  filename: string;
  headers: string[];
  sample_rows: string[][];
  total_rows: number;
  suggested_mapping: ImportMapping;
  fields: string[];
  fingerprint: string;
  previous_job: ImportJob | null;
  limits: { max_file_bytes: number; max_rows: number; max_columns: number; batch_size: number; formats: string[] };
};

export type ImportDryRun = {
  created: number;
  updated: number;
  skipped: number;
  failed: number;
  issues: ImportIssue[];
  issues_truncated: boolean;
  format: string;
  total_rows: number;
  fingerprint: string;
  dry_run: boolean;
};

export type ImportStatus = {
  jobs_total: number;
  jobs_by_status: Record<string, number>;
  latest_job: ImportJob | null;
  fields: string[];
  modes: string[];
  limits: ImportPreview["limits"];
  currency: string;
  locale: string;
};

const data = <T>(response: { data: { data: T } }) => response.data.data;
const withKey = () => ({ headers: { "Idempotency-Key": idempotencyKey() } });

function uploadForm(file: File, mapping?: ImportMapping, settings?: ImportSettings): FormData {
  const form = new FormData();
  form.append("file", file);
  if (mapping) form.append("mapping", JSON.stringify(mapping));
  if (settings) form.append("settings", JSON.stringify(settings));
  return form;
}

async function download(path: string, fallbackName: string): Promise<{ blob: Blob; filename: string }> {
  const response = await fetchWithAuth(path, { method: "GET" });
  if (!response.ok) {
    const body = (await response.json().catch(() => null)) as { message?: string } | null;
    throw new Error(body?.message ?? `Download failed (${response.status})`);
  }
  const disposition = response.headers.get("Content-Disposition") ?? "";
  const match = /filename="?([^";]+)"?/i.exec(disposition);
  return { blob: await response.blob(), filename: match?.[1] ?? fallbackName };
}

/**
 * Admin client for the siro/bulk-product-import extension. Mutations
 * REQUIRE an Idempotency-Key (ExtensionIdempotencyMiddleware) — every
 * mutating call sends one. The backend parses/validates the sheet; this
 * service only transports it. Import progress is driven by repeated
 * process calls until the job leaves queued/running.
 */
export const bulkImportService = {
  async status(): Promise<ImportStatus> {
    return data(await api.get<{ data: ImportStatus }>(`${BASE}/admin/status`));
  },

  async preview(file: File): Promise<ImportPreview> {
    return data(
      await api.post<{ data: ImportPreview }>(`${BASE}/admin/preview`, uploadForm(file), withKey()),
    );
  },

  async validate(file: File, mapping: ImportMapping, settings: ImportSettings): Promise<ImportDryRun> {
    return data(
      await api.post<{ data: ImportDryRun }>(
        `${BASE}/admin/validate`,
        uploadForm(file, mapping, settings),
        withKey(),
      ),
    );
  },

  async createJob(file: File, mapping: ImportMapping, settings: ImportSettings): Promise<ImportJob> {
    return data(
      await api.post<{ data: ImportJob }>(`${BASE}/admin/jobs`, uploadForm(file, mapping, settings), withKey()),
    );
  },

  async jobs(limit = 50, offset = 0): Promise<{ jobs: ImportJob[]; total: number; limit: number; offset: number }> {
    return data(
      await api.get<{ data: { jobs: ImportJob[]; total: number; limit: number; offset: number } }>(
        `${BASE}/admin/jobs`,
        { params: { limit: String(limit), offset: String(offset) } },
      ),
    );
  },

  async job(id: string): Promise<ImportJob> {
    return data(await api.get<{ data: ImportJob }>(`${BASE}/admin/jobs/${encodeURIComponent(id)}`));
  },

  async processJob(id: string, batchSize = 200): Promise<ImportJob> {
    return data(
      await api.post<{ data: ImportJob }>(
        `${BASE}/admin/jobs/${encodeURIComponent(id)}/process`,
        { batch_size: batchSize },
        withKey(),
      ),
    );
  },

  async cancelJob(id: string): Promise<ImportJob> {
    return data(
      await api.post<{ data: ImportJob }>(`${BASE}/admin/jobs/${encodeURIComponent(id)}/cancel`, {}, withKey()),
    );
  },

  async deleteJob(id: string): Promise<{ id: string; deleted: boolean }> {
    return data(
      await api.post<{ data: { id: string; deleted: boolean } }>(
        `${BASE}/admin/jobs/${encodeURIComponent(id)}/delete`,
        {},
        withKey(),
      ),
    );
  },

  async template(format: "csv" | "xlsx"): Promise<{ blob: Blob; filename: string }> {
    return download(`${BASE}/admin/template?format=${format}`, `bulk-product-import-template.${format}`);
  },

  async errorReport(id: string): Promise<{ blob: Blob; filename: string }> {
    return download(`${BASE}/admin/jobs/${encodeURIComponent(id)}/errors`, "bulk-import-errors.csv");
  },
};
