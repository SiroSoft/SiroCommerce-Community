import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import BulkImportAdminPage from "@/app/(dashboard)/bulk-import/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  status: vi.fn(),
  preview: vi.fn(),
  validate: vi.fn(),
  createJob: vi.fn(),
  jobs: vi.fn(),
  job: vi.fn(),
  processJob: vi.fn(),
  cancelJob: vi.fn(),
  deleteJob: vi.fn(),
  template: vi.fn(),
  errorReport: vi.fn(),
}));
vi.mock("@/services/bulk-import.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/bulk-import.service")>();
  return { ...original, bulkImportService: serviceMock };
});

const preview = {
  format: "csv",
  filename: "products.csv",
  headers: ["Mã sản phẩm", "Tên sản phẩm", "Giá bán", "Ghi chú"],
  sample_rows: [["AO-001", "Áo thun", "199.000", "x"]],
  total_rows: 2,
  suggested_mapping: { "0": "sku", "1": "name", "2": "price", "3": null },
  fields: ["sku", "name", "price"],
  fingerprint: "abc",
  previous_job: null,
  limits: { max_file_bytes: 2097152, max_rows: 5000, max_columns: 50, batch_size: 200, formats: ["csv", "xlsx"] },
};

const jobBase = {
  id: "job-1",
  filename: "products.csv",
  format: "csv",
  fingerprint: "abc",
  mode: "upsert",
  locale: "vi",
  currency: "VND",
  total_rows: 2,
  actor: "admin@test.local",
  failure_message: null,
  created_at: "2026-12-07 10:00:00",
  updated_at: "2026-12-07 10:01:00",
  completed_at: null,
};

function renderPage() {
  return render(
    <I18nProvider>
      <BulkImportAdminPage />
    </I18nProvider>,
  );
}

async function chooseFile() {
  const input = screen.getByLabelText(/CSV or XLSX file/);
  const file = new File(["sku,name,price\nAO-001,Áo thun,199000\n"], "products.csv", { type: "text/csv" });
  fireEvent.change(input, { target: { files: [file] } });
  expect(await screen.findByText(/2 data rows/)).toBeInTheDocument();
  return file;
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.status.mockResolvedValue({
    jobs_total: 0,
    jobs_by_status: {},
    latest_job: null,
    fields: [],
    modes: [],
    limits: preview.limits,
    currency: "VND",
    locale: "vi",
  });
  serviceMock.jobs.mockResolvedValue({ jobs: [], total: 0, limit: 50, offset: 0 });
  serviceMock.preview.mockResolvedValue(preview);
  serviceMock.validate.mockResolvedValue({
    created: 2,
    updated: 0,
    skipped: 0,
    failed: 0,
    issues: [],
    issues_truncated: false,
    format: "csv",
    total_rows: 2,
    fingerprint: "abc",
    dry_run: true,
  });
  serviceMock.createJob.mockResolvedValue({
    ...jobBase,
    status: "queued",
    processed_rows: 0,
    progress_percent: 0,
    created_count: 0,
    updated_count: 0,
    skipped_count: 0,
    failed_count: 0,
    error_count: 0,
  });
  serviceMock.processJob.mockReset();
  serviceMock.processJob
    .mockResolvedValueOnce({
      ...jobBase,
      status: "running",
      processed_rows: 1,
      progress_percent: 50,
      created_count: 1,
      updated_count: 0,
      skipped_count: 0,
      failed_count: 0,
      error_count: 0,
    })
    .mockResolvedValue({
      ...jobBase,
      status: "completed_with_errors",
      processed_rows: 2,
      progress_percent: 100,
      created_count: 1,
      updated_count: 0,
      skipped_count: 0,
      failed_count: 1,
      error_count: 1,
      completed_at: "2026-12-07 10:02:00",
    });
  serviceMock.job.mockResolvedValue({
    ...jobBase,
    status: "completed_with_errors",
    processed_rows: 2,
    progress_percent: 100,
    created_count: 1,
    updated_count: 0,
    skipped_count: 0,
    failed_count: 1,
    error_count: 1,
    issues: [{ row: 3, sku: "BAD-1", level: "error", field: "price", message: "price must be a non-negative amount" }],
    issues_total: 1,
  });
});

afterEach(() => {
  cleanup();
});

describe("bulk product import admin (siro/bulk-product-import)", () => {
  it("previews a file with suggested mapping and dry-runs without importing", async () => {
    renderPage();
    expect(await screen.findByText("No import jobs yet.")).toBeInTheDocument();
    await chooseFile();
    expect(screen.getByLabelText(/Maps to — Mã sản phẩm/)).toHaveValue("sku");
    expect(screen.getByLabelText(/Maps to — Giá bán/)).toHaveValue("price");
    expect(screen.getByLabelText(/Maps to — Ghi chú/)).toHaveValue("");

    fireEvent.click(screen.getByRole("button", { name: "Dry-run (validate only)" }));
    expect(await screen.findByText(/Dry-run: 2 to create/)).toBeInTheDocument();
    expect(serviceMock.validate).toHaveBeenCalledTimes(1);
    expect(serviceMock.createJob).not.toHaveBeenCalled();
  }, 30_000);

  it("runs the job in batches with progress and shows row issues", async () => {
    renderPage();
    await chooseFile();
    fireEvent.click(screen.getByRole("button", { name: "Start import" }));
    await waitFor(() => expect(serviceMock.processJob).toHaveBeenCalledTimes(2));
    expect(await screen.findByText(/2 \/ 2 rows \(100%\)/)).toBeInTheDocument();
    expect(screen.getByRole("progressbar")).toHaveAttribute("aria-valuenow", "100");
    expect(await screen.findByText("price must be a non-negative amount")).toBeInTheDocument();
    expect(screen.getByText("BAD-1")).toBeInTheDocument();
  }, 30_000);

  it("clears the dry-run result when settings change", async () => {
    renderPage();
    await chooseFile();
    fireEvent.click(screen.getByRole("button", { name: "Dry-run (validate only)" }));
    expect(await screen.findByText(/Dry-run: 2 to create/)).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText(/^Mode$/), { target: { value: "create_only" } });
    await waitFor(() => expect(screen.queryByText(/Dry-run: 2 to create/)).not.toBeInTheDocument());
  }, 30_000);

  it("does not keep a finished job's issues when a new file is chosen", async () => {
    renderPage();
    await chooseFile();
    fireEvent.click(screen.getByRole("button", { name: "Start import" }));
    expect(await screen.findByText("price must be a non-negative amount")).toBeInTheDocument();

    const next = new File(["sku,name,price\nNEW-1,New,1000\n"], "next.csv", { type: "text/csv" });
    fireEvent.change(screen.getByLabelText(/CSV or XLSX file/), { target: { files: [next] } });
    await waitFor(() =>
      expect(screen.queryByText("price must be a non-negative amount")).not.toBeInTheDocument(),
    );
  }, 30_000);

  it("blocks the run when no column maps to SKU", async () => {
    serviceMock.preview.mockResolvedValue({
      ...preview,
      suggested_mapping: { "0": null, "1": "name", "2": "price", "3": null },
    });
    renderPage();
    await chooseFile();
    expect(screen.getByText("Map a column to SKU before continuing.")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Start import" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Dry-run (validate only)" })).toBeDisabled();
  }, 30_000);

  it("shows history with resume and error report actions", async () => {
    serviceMock.jobs.mockResolvedValue({
      jobs: [
        {
          ...jobBase,
          id: "job-old",
          status: "running",
          processed_rows: 1,
          progress_percent: 50,
          created_count: 1,
          updated_count: 0,
          skipped_count: 0,
          failed_count: 1,
          error_count: 1,
        },
      ],
      total: 1,
      limit: 50,
      offset: 0,
    });
    renderPage();
    expect(await screen.findByRole("button", { name: "Resume" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Error report (CSV)" })).toBeInTheDocument();
    expect(screen.getByText("Running")).toBeInTheDocument();
  }, 30_000);

  it("keeps bulkImport locale keys in parity across en/vi/de/ja/zh", () => {
    const keys = (locale: typeof en) => Object.keys(locale.bulkImport).sort();
    const expected = keys(en);
    expect(expected.length).toBeGreaterThan(50);
    expect(keys(viLocale as typeof en)).toEqual(expected);
    expect(keys(de as typeof en)).toEqual(expected);
    expect(keys(ja as typeof en)).toEqual(expected);
    expect(keys(zh as typeof en)).toEqual(expected);
  });
});
