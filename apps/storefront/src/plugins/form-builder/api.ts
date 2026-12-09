"use client";
import { storefrontChannelId, storefrontCurrencyId, storefrontLocaleId, storefrontStoreId } from "@/lib/scope-env";

/**
 * Form Builder storefront client (siro/form-builder).
 *
 * Reads published forms from the backend public contract and posts
 * submissions with the honeypot field + an Idempotency-Key. Field
 * definitions, validation and label resolution are backend decisions;
 * the storefront only renders what the contract returns.
 */

export interface FormFieldOption {
  value: string;
  label: string;
}

export interface FormField {
  key: string;
  type: string;
  required: boolean;
  label: string;
  placeholder: string | null;
  help_text: string | null;
  options: FormFieldOption[];
  min_length: number | null;
  max_length: number | null;
  pattern: string | null;
}

export interface PublicForm {
  slug: string;
  title: string;
  description: string | null;
  fields: FormField[];
  success_message: string | null;
  honeypot_field: string;
}

export interface PublicFormSummary {
  slug: string;
  title: string;
}

export type FormValue = string | string[] | boolean;

export function apiBaseUrl(): string {
  return (process.env.NEXT_PUBLIC_STOREFRONT_API_BASE_URL ?? process.env.NEXT_PUBLIC_API_URL ?? "").replace(/\/+$/, "");
}

function scopeHeaders(): Record<string, string> {
  return {
    Accept: "application/json",
    "Content-Type": "application/json",
    "X-Store-Id": storefrontStoreId(),
    "X-Channel-Id": storefrontChannelId(),
    "X-Locale": storefrontLocaleId(),
    "X-Currency": storefrontCurrencyId(),
  };
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

function readString(value: unknown): string {
  return typeof value === "string" ? value : "";
}

function readNullableString(value: unknown): string | null {
  return typeof value === "string" && value !== "" ? value : null;
}

function readNullableNumber(value: unknown): number | null {
  return typeof value === "number" && Number.isFinite(value) ? value : null;
}

function readField(value: unknown): FormField | null {
  if (!isRecord(value)) return null;
  const key = readString(value.key);
  if (key === "") return null;
  const options = Array.isArray(value.options)
    ? value.options
        .map((option): FormFieldOption | null => {
          if (!isRecord(option)) return null;
          const optionValue = readString(option.value);
          if (optionValue === "") return null;
          return { value: optionValue, label: readString(option.label) || optionValue };
        })
        .filter((option): option is FormFieldOption => option !== null)
    : [];
  return {
    key,
    type: readString(value.type) || "text",
    required: value.required === true,
    label: readString(value.label) || key,
    placeholder: readNullableString(value.placeholder),
    help_text: readNullableString(value.help_text),
    options,
    min_length: readNullableNumber(value.min_length),
    max_length: readNullableNumber(value.max_length),
    pattern: readNullableString(value.pattern),
  };
}

/** Published forms for the footer embed; empty when none/disabled. */
export async function fetchPublishedForms(): Promise<PublicFormSummary[]> {
  const response = await fetch(`${apiBaseUrl()}/api/ext/siro/form-builder/public/forms`, {
    method: "GET",
    cache: "no-store",
    headers: scopeHeaders(),
  });
  if (!response.ok) {
    throw new Error(`Form builder forms failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  const list = data !== null && Array.isArray(data.forms) ? data.forms : [];
  return list
    .map((entry): PublicFormSummary | null => {
      if (!isRecord(entry)) return null;
      const slug = readString(entry.slug);
      if (slug === "") return null;
      return { slug, title: readString(entry.title) || slug };
    })
    .filter((entry): entry is PublicFormSummary => entry !== null);
}

/** One published form, or null when draft/unknown (backend 404). */
export async function fetchForm(slug: string): Promise<PublicForm | null> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/form-builder/public/forms/${encodeURIComponent(slug)}`,
    { method: "GET", cache: "no-store", headers: scopeHeaders() },
  );
  if (response.status === 404) return null;
  if (!response.ok) {
    throw new Error(`Form builder form failed: ${response.status}`);
  }
  const payload: unknown = await response.json();
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  if (data === null) return null;
  const fields = Array.isArray(data.fields)
    ? data.fields.map(readField).filter((field): field is FormField => field !== null)
    : [];
  return {
    slug: readString(data.slug) || slug,
    title: readString(data.title) || slug,
    description: readNullableString(data.description),
    fields,
    success_message: readNullableString(data.success_message),
    honeypot_field: readString(data.honeypot_field) || "_hp",
  };
}

export class FormSubmitError extends Error {
  readonly status: number;
  constructor(status: number, message: string) {
    super(message);
    this.status = status;
  }
}

export interface SubmitResult {
  accepted: boolean;
  successMessage: string | null;
}

function idempotencyKey(): string {
  const random =
    typeof crypto !== "undefined" && typeof crypto.randomUUID === "function"
      ? crypto.randomUUID()
      : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  return `form-builder-${random}`;
}

/** Post one submission; throws with the backend message on rejection. */
export async function submitForm(
  slug: string,
  values: Record<string, FormValue>,
  honeypotField: string,
  honeypotValue: string,
): Promise<SubmitResult> {
  const response = await fetch(
    `${apiBaseUrl()}/api/ext/siro/form-builder/public/forms/${encodeURIComponent(slug)}/submit`,
    {
      method: "POST",
      cache: "no-store",
      headers: { ...scopeHeaders(), "Idempotency-Key": idempotencyKey() },
      body: JSON.stringify({ values, [honeypotField]: honeypotValue }),
    },
  );
  const payload: unknown = await response.json().catch(() => null);
  const data = isRecord(payload) && isRecord(payload.data) ? payload.data : null;
  if (!response.ok) {
    const message = isRecord(payload) ? readString(payload.message) : "";
    throw new FormSubmitError(response.status, message || `Form submission failed: ${response.status}`);
  }
  return {
    accepted: data !== null && data.accepted === true,
    successMessage: data !== null ? readNullableString(data.success_message) : null,
  };
}
