import "@testing-library/jest-dom/vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { I18nProvider } from "@/providers/i18n-provider";
import { useAuthStore } from "@/store/auth.store";
import FormBuilderAdminPage from "@/app/(dashboard)/form-builder/page";
import en from "@/locales/en";
import viLocale from "@/locales/vi";
import de from "@/locales/de";
import ja from "@/locales/ja";
import zh from "@/locales/zh";

const serviceMock = vi.hoisted(() => ({
  forms: vi.fn(),
  saveForm: vi.fn(),
  setPublished: vi.fn(),
  deleteForm: vi.fn(),
  submissions: vi.fn(),
  setSubmissionStatus: vi.fn(),
  status: vi.fn(),
  exportCsv: vi.fn(),
}));
vi.mock("@/services/form-builder.service", async (importOriginal) => {
  const original = await importOriginal<typeof import("@/services/form-builder.service")>();
  return { ...original, formBuilderService: serviceMock };
});

const contactForm = {
  id: "form-1",
  slug: "contact",
  title: "Contact us",
  description: null,
  published: true,
  notify_email: "owner@example.com",
  success_message: null,
  rate_limit_per_hour: 10,
  honeypot_field: "_hp",
  created_at: "2026-12-06 10:00:00",
  updated_at: "2026-12-06 10:00:00",
  fields: [
    {
      key: "name", type: "text" as const, required: true, label: "Your name",
      labels: { en: "Your name", vi: "Họ tên" }, placeholder: null, help_text: null,
      options: [], min_length: 2, max_length: 80, pattern: null,
    },
    {
      key: "topic", type: "select" as const, required: true, label: "Topic",
      labels: { en: "Topic" }, placeholder: null, help_text: null,
      options: [{ value: "sales", label: "Sales", labels: { en: "Sales", vi: "Bán hàng", de: "Vertrieb" } }],
      min_length: null, max_length: null, pattern: null,
    },
  ],
};

const submission = {
  id: "sub-1",
  form_id: "form-1",
  form_slug: "contact",
  values: { name: "An Nguyen", topic: "sales" },
  status: "new" as const,
  locale: "en",
  notification_status: "not_configured",
  created_at: "2026-12-06 11:00:00",
  updated_at: "2026-12-06 11:00:00",
};

function renderPage() {
  return render(
    <I18nProvider>
      <FormBuilderAdminPage />
    </I18nProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  useAuthStore.setState({ user: { role: "admin" } as never, isAuthenticated: true, isLoading: false });
  serviceMock.forms.mockResolvedValue([contactForm]);
  serviceMock.status.mockResolvedValue({
    forms: 1,
    published_forms: 1,
    submissions_new: 1,
    submissions_read: 0,
    submissions_archived: 0,
    mail_configured: false,
  });
  serviceMock.submissions.mockResolvedValue({ submissions: [submission], total: 1, limit: 50, offset: 0 });
  serviceMock.saveForm.mockResolvedValue(contactForm);
  serviceMock.setPublished.mockResolvedValue({ ...contactForm, published: false });
  serviceMock.deleteForm.mockResolvedValue({ slug: "contact", deleted: true, submissions_deleted: 1 });
  serviceMock.setSubmissionStatus.mockResolvedValue({ ...submission, status: "read" });
  serviceMock.exportCsv.mockResolvedValue({ blob: new Blob(["a,b"], { type: "text/csv" }), filename: "form-submissions.csv" });
});

afterEach(() => {
  cleanup();
});

describe("form builder admin (siro/form-builder)", () => {
  it("lists forms with publish state and honest mail status", async () => {
    renderPage();
    expect(await screen.findByText("Contact us")).toBeInTheDocument();
    expect(screen.getByText("/forms/contact")).toBeInTheDocument();
    expect(screen.getByText("Published")).toBeInTheDocument();
    expect(
      screen.getByText(/Core mail is not configured; notifications will not be sent/),
    ).toBeInTheDocument();
  }, 30_000);

  it("edits a form with multilingual labels and saves the payload", async () => {
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Edit form" }));
    expect(screen.getAllByLabelText("Label (Vietnamese)")[0]).toHaveValue("Họ tên");
    expect(screen.getByLabelText("Options")).toHaveValue("sales|Sales");
    fireEvent.change(screen.getByLabelText("Title"), { target: { value: "Contact the team" } });
    fireEvent.click(screen.getByRole("button", { name: "Save form" }));
    await waitFor(() => expect(serviceMock.saveForm).toHaveBeenCalledTimes(1));
    const payload = serviceMock.saveForm.mock.calls[0]?.[0] as {
      slug: string;
      title: string;
      fields: Array<{ key: string; labels: Record<string, string>; options: unknown[] }>;
    };
    expect(payload.slug).toBe("contact");
    expect(payload.title).toBe("Contact the team");
    expect(payload.fields[0]?.labels).toEqual({ en: "Your name", vi: "Họ tên" });
    expect(payload.fields[1]?.options).toEqual([{ value: "sales", labels: { en: "Sales", vi: "Bán hàng", de: "Vertrieb" } }]);
  }, 30_000);

  it("creates a new form from the editor", async () => {
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "New form" }));
    fireEvent.change(screen.getByLabelText("Slug"), { target: { value: "quote" } });
    fireEvent.change(screen.getByLabelText("Title"), { target: { value: "Request a quote" } });
    fireEvent.change(screen.getByLabelText("Key"), { target: { value: "email" } });
    fireEvent.change(screen.getByLabelText("Label (English)"), { target: { value: "Email" } });
    fireEvent.click(screen.getByRole("button", { name: "Save form" }));
    await waitFor(() => expect(serviceMock.saveForm).toHaveBeenCalledTimes(1));
    const payload = serviceMock.saveForm.mock.calls[0]?.[0] as { slug: string; published: boolean };
    expect(payload.slug).toBe("quote");
    expect(payload.published).toBe(false);
  }, 30_000);

  it("unpublishes and deletes from the list", async () => {
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: "Unpublish" }));
    await waitFor(() => expect(serviceMock.setPublished).toHaveBeenCalledWith("contact", false));
    const confirm = vi.spyOn(window, "confirm").mockReturnValue(true);
    fireEvent.click(screen.getByRole("button", { name: "Delete" }));
    expect(confirm).toHaveBeenCalled();
    await waitFor(() => expect(serviceMock.deleteForm).toHaveBeenCalledWith("contact"));
  }, 30_000);

  it("shows the inbox, marks read and exports CSV", async () => {
    const createObjectURL = vi.fn(() => "blob:csv");
    const revokeObjectURL = vi.fn();
    Object.assign(URL, { createObjectURL, revokeObjectURL });
    renderPage();
    fireEvent.click(await screen.findByRole("button", { name: /Submissions/ }));
    expect(await screen.findByText(/name: An Nguyen/)).toBeInTheDocument();
    expect(screen.getByText("Mail not configured")).toBeInTheDocument();

    fireEvent.click(screen.getByRole("button", { name: "Mark read" }));
    await waitFor(() => expect(serviceMock.setSubmissionStatus).toHaveBeenCalledWith("sub-1", "read"));

    fireEvent.click(screen.getByRole("button", { name: "Export CSV" }));
    await waitFor(() => expect(serviceMock.exportCsv).toHaveBeenCalledTimes(1));
    expect(createObjectURL).toHaveBeenCalled();
  }, 30_000);

  it("keeps formBuilder copy in parity across all five locales", () => {
    const enKeys = Object.keys(en.formBuilder).sort();
    for (const dictionary of [viLocale, de, ja, zh]) {
      expect(Object.keys(dictionary.formBuilder).sort()).toEqual(enKeys);
      for (const value of Object.values(dictionary.formBuilder)) {
        expect(value.trim()).not.toBe("");
      }
    }
  }, 30_000);
});
