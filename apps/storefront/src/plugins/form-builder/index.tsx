"use client";

/**
 * Form Builder storefront surfaces (siro/form-builder):
 *
 * - `FormBuilderFooter` — footer slot embed linking every published
 *   form to its /forms/<slug> page. Renders nothing until the public
 *   contract confirms at least one published form.
 * - `FormBuilderForm` — the /forms/<slug> renderer: typed fields from
 *   the backend contract (labels already resolved for the locale),
 *   hidden honeypot, server-validated submit. Every UI label comes
 *   from locale copy (no hard-coded strings).
 */

import { useEffect, useState, type CSSProperties, type FormEvent } from "react";
import Link from "next/link";
import type { SlotProps } from "@/slots";
import { useCopy } from "@/lib/i18n-client";
import {
  fetchForm,
  fetchPublishedForms,
  FormSubmitError,
  submitForm,
  type FormField,
  type FormValue,
  type PublicForm,
  type PublicFormSummary,
} from "./api";

export const FORM_BUILDER_ID = "siro/form-builder";

const navStyle: CSSProperties = { display: "flex", gap: 16, flexWrap: "wrap", padding: "12px 0" };
const fieldStyle: CSSProperties = { display: "grid", gap: 6, marginBottom: 16 };
const labelStyle: CSSProperties = { fontWeight: 600, fontSize: 14, overflowWrap: "anywhere" };
const inputStyle: CSSProperties = {
  padding: "9px 12px",
  border: "1px solid #d1d5db",
  borderRadius: 10,
  fontSize: 16,
  background: "transparent",
  width: "100%",
  boxSizing: "border-box",
};
const helpStyle: CSSProperties = { fontSize: 13, color: "#6b7280", margin: 0, overflowWrap: "anywhere" };
const errorStyle: CSSProperties = { fontSize: 14, color: "#b91c1c" };
const successStyle: CSSProperties = { fontSize: 15, color: "#15803d" };
const honeypotStyle: CSSProperties = {
  position: "absolute",
  left: -9999,
  width: 1,
  height: 1,
  opacity: 0,
  pointerEvents: "none",
};

export function FormBuilderFooter(_props: SlotProps) {
  const copy = useCopy().formBuilder;
  const [forms, setForms] = useState<PublicFormSummary[]>([]);

  useEffect(() => {
    let cancelled = false;
    fetchPublishedForms()
      .then((result) => {
        if (!cancelled) setForms(result);
      })
      .catch(() => {
        if (!cancelled) setForms([]);
      });
    return () => {
      cancelled = true;
    };
  }, []);

  if (forms.length === 0) return null;
  return (
    <nav aria-label={copy.footerLabel} style={navStyle}>
      {forms.map((form) => (
        <Link key={form.slug} href={`/forms/${form.slug}`} style={{ overflowWrap: "anywhere" }}>
          {form.title}
        </Link>
      ))}
    </nav>
  );
}

function initialValues(form: PublicForm): Record<string, FormValue> {
  const values: Record<string, FormValue> = {};
  for (const field of form.fields) {
    if (field.type === "checkbox" && field.options.length > 0) values[field.key] = [];
    else if (field.type === "checkbox") values[field.key] = false;
    else values[field.key] = "";
  }
  return values;
}

export function FormBuilderForm({ slug }: { slug: string }) {
  const copy = useCopy().formBuilder;
  const [form, setForm] = useState<PublicForm | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "missing" | "error">("loading");
  const [values, setValues] = useState<Record<string, FormValue>>({});
  const [honeypot, setHoneypot] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState("");
  const [successMessage, setSuccessMessage] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    setState("loading");
    fetchForm(slug)
      .then((result) => {
        if (cancelled) return;
        if (result === null) {
          setState("missing");
          return;
        }
        setForm(result);
        setValues(initialValues(result));
        setState("ready");
      })
      .catch(() => {
        if (!cancelled) setState("error");
      });
    return () => {
      cancelled = true;
    };
  }, [slug]);

  if (state === "loading") return <p role="status">{copy.loading}</p>;
  if (state === "missing") return <p role="alert">{copy.notFound}</p>;
  if (state === "error" || form === null) return <p role="alert">{copy.loadError}</p>;
  if (successMessage !== null) return <p role="status" style={successStyle}>{successMessage}</p>;

  const setValue = (key: string, value: FormValue) =>
    setValues((current) => ({ ...current, [key]: value }));

  const onSubmit = (event: FormEvent) => {
    event.preventDefault();
    if (submitting) return;
    // Client-side checks the native controls cannot express: required
    // multi-choice groups and pattern rules on textarea/select/date.
    // Messages are localized; the backend stays the source of truth.
    for (const field of form.fields) {
      const value = values[field.key];
      if (field.type === "checkbox" && field.options.length > 0) {
        if (field.required && (!Array.isArray(value) || value.length === 0)) {
          setSubmitError(copy.fieldRequired.replace("{label}", field.label));
          return;
        }
        continue;
      }
      if (field.pattern !== null && typeof value === "string" && value.trim() !== "") {
        let matches = true;
        try {
          matches = new RegExp(`^(?:${field.pattern})$`, "u").test(value.trim());
        } catch {
          matches = true; // PHP-only regex syntax: let the backend judge.
        }
        if (!matches) {
          setSubmitError(copy.fieldInvalid.replace("{label}", field.label));
          return;
        }
      }
    }
    setSubmitting(true);
    setSubmitError("");
    submitForm(form.slug, values, form.honeypot_field, honeypot)
      .then((result) => {
        setSuccessMessage(result.successMessage ?? form.success_message ?? copy.success);
      })
      .catch((cause: unknown) => {
        // Backend messages are English; never surface them raw in a
        // localized storefront. 429 and 422 get their own copy.
        if (cause instanceof FormSubmitError && cause.status === 429) setSubmitError(copy.rateLimited);
        else setSubmitError(copy.submitError);
      })
      .finally(() => setSubmitting(false));
  };

  return (
    <section>
      <h1 style={{ overflowWrap: "anywhere" }}>{form.title}</h1>
      {form.description ? <p style={{ overflowWrap: "anywhere" }}>{form.description}</p> : null}
      <form onSubmit={onSubmit} noValidate={false}>
        {form.fields.map((field) => (
          <div key={field.key} style={fieldStyle}>
            <FieldControl field={field} value={values[field.key]} onChange={(value) => setValue(field.key, value)} requiredMark={copy.requiredMark} />
            {field.help_text ? <p style={helpStyle}>{field.help_text}</p> : null}
          </div>
        ))}
        {/* Honeypot: hidden from humans, bots that fill every field trip it. */}
        <div style={honeypotStyle} aria-hidden="true">
          <label>
            {copy.honeypotLabel}
            <input
              type="text"
              name={form.honeypot_field}
              value={honeypot}
              onChange={(event) => setHoneypot(event.target.value)}
              tabIndex={-1}
              autoComplete="off"
            />
          </label>
        </div>
        {submitError !== "" ? <p role="alert" style={errorStyle}>{submitError}</p> : null}
        <button type="submit" disabled={submitting}>
          {submitting ? copy.submitting : copy.submit}
        </button>
      </form>
    </section>
  );
}

function FieldControl({
  field,
  value,
  onChange,
  requiredMark,
}: {
  field: FormField;
  value: FormValue | undefined;
  onChange: (value: FormValue) => void;
  requiredMark: string;
}) {
  const id = `form-field-${field.key}`;
  const label = (
    <label htmlFor={id} style={labelStyle}>
      {field.label}
      {field.required ? ` ${requiredMark}` : ""}
    </label>
  );

  if (field.type === "textarea") {
    return (
      <>
        {label}
        <textarea
          id={id}
          name={field.key}
          required={field.required}
          placeholder={field.placeholder ?? undefined}
          minLength={field.min_length ?? undefined}
          maxLength={field.max_length ?? undefined}
          value={typeof value === "string" ? value : ""}
          onChange={(event) => onChange(event.target.value)}
          style={inputStyle}
          rows={5}
        />
      </>
    );
  }
  if (field.type === "select") {
    return (
      <>
        {label}
        <select
          id={id}
          name={field.key}
          required={field.required}
          value={typeof value === "string" ? value : ""}
          onChange={(event) => onChange(event.target.value)}
          style={inputStyle}
        >
          <option value="" />
          {field.options.map((option) => (
            <option key={option.value} value={option.value}>
              {option.label}
            </option>
          ))}
        </select>
      </>
    );
  }
  if (field.type === "radio") {
    return (
      <fieldset style={{ border: 0, padding: 0, margin: 0 }}>
        <legend style={labelStyle}>
          {field.label}
          {field.required ? ` ${requiredMark}` : ""}
        </legend>
        {field.options.map((option) => (
          <label key={option.value} style={{ display: "flex", gap: 8, alignItems: "center", overflowWrap: "anywhere" }}>
            <input
              type="radio"
              name={field.key}
              value={option.value}
              required={field.required}
              checked={value === option.value}
              onChange={() => onChange(option.value)}
            />
            {option.label}
          </label>
        ))}
      </fieldset>
    );
  }
  if (field.type === "checkbox" && field.options.length > 0) {
    const selected = Array.isArray(value) ? value : [];
    return (
      <fieldset style={{ border: 0, padding: 0, margin: 0 }}>
        <legend style={labelStyle}>
          {field.label}
          {field.required ? ` ${requiredMark}` : ""}
        </legend>
        {field.options.map((option) => (
          <label key={option.value} style={{ display: "flex", gap: 8, alignItems: "center", overflowWrap: "anywhere" }}>
            <input
              type="checkbox"
              name={field.key}
              value={option.value}
              checked={selected.includes(option.value)}
              onChange={(event) =>
                onChange(
                  event.target.checked
                    ? [...selected, option.value]
                    : selected.filter((entry) => entry !== option.value),
                )
              }
            />
            {option.label}
          </label>
        ))}
      </fieldset>
    );
  }
  if (field.type === "checkbox") {
    return (
      <label style={{ display: "flex", gap: 8, alignItems: "center", overflowWrap: "anywhere" }}>
        <input
          id={id}
          type="checkbox"
          name={field.key}
          required={field.required}
          checked={value === true}
          onChange={(event) => onChange(event.target.checked)}
        />
        <span style={labelStyle}>
          {field.label}
          {field.required ? ` ${requiredMark}` : ""}
        </span>
      </label>
    );
  }
  const inputType =
    field.type === "email" ? "email" : field.type === "phone" ? "tel" : field.type === "date" ? "date" : "text";
  return (
    <>
      {label}
      <input
        id={id}
        type={inputType}
        name={field.key}
        required={field.required}
        placeholder={field.placeholder ?? undefined}
        minLength={field.min_length ?? undefined}
        maxLength={field.max_length ?? undefined}
        pattern={field.pattern ?? undefined}
        value={typeof value === "string" ? value : ""}
        onChange={(event) => onChange(event.target.value)}
        style={inputStyle}
      />
    </>
  );
}
