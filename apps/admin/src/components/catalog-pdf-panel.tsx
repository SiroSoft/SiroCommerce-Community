"use client";

import { useCallback, useEffect, useRef, useState, type FormEvent } from "react";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { useI18n } from "@/providers/i18n-provider";
import {
  extensionsService,
  type CatalogPdfOptions,
  type CatalogPdfResult,
  type ExtensionPanel,
} from "@/services/extensions.service";

const LOCALES = ["en", "vi", "de", "ja", "zh"] as const;
const CURRENCIES = ["VND", "USD", "EUR", "JPY", "CNY"] as const;

function storedScopeValue<T extends string>(key: string, allowed: readonly T[], fallback: T): T {
  if (typeof window === "undefined") return fallback;
  const stored = localStorage.getItem(key);
  // A stale/foreign stored scope (e.g. locale "fr", currency "GBP") must
  // not wedge the panel in its error state with no way to change scope.
  return stored !== null && (allowed as readonly string[]).includes(stored) ? (stored as T) : fallback;
}

/**
 * Generate form for siro/catalog-pdf: category / locale / currency
 * selects fed by live product counts, include toggles seeded from the
 * saved defaults, then generate + browser download with the summary
 * the backend reports in X-Catalog-* headers.
 */
export function CatalogPdfPanel({ panel }: { extensionId: string; panel: ExtensionPanel }) {
  const { t } = useI18n();
  const [locale, setLocale] = useState<string>(() => storedScopeValue("siro_locale", LOCALES, "en"));
  const [currency, setCurrency] = useState<string>(() => storedScopeValue("siro_currency", CURRENCIES, "USD"));
  const [categoryId, setCategoryId] = useState("");
  const [title, setTitle] = useState("");
  const [enabled, setEnabled] = useState(true);
  const [includePrice, setIncludePrice] = useState(true);
  const [includeSku, setIncludeSku] = useState(true);
  const [includeDescription, setIncludeDescription] = useState(true);
  const [includeImage, setIncludeImage] = useState(true);
  const [options, setOptions] = useState<CatalogPdfOptions | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [result, setResult] = useState<CatalogPdfResult | null>(null);
  const loadSeq = useRef(0);

  const load = useCallback(async (nextLocale: string, nextCurrency: string) => {
    const seq = ++loadSeq.current;
    setState("loading");
    try {
      const data = await extensionsService.catalogPdfOptions(nextLocale, nextCurrency);
      if (seq !== loadSeq.current) return null; // a newer scope change won
      setOptions(data);
      setState("ready");
      return data;
    } catch {
      if (seq !== loadSeq.current) return null;
      setState("error");
      return null;
    }
  }, []);

  useEffect(() => {
    void load(locale, currency).then((data) => {
      if (!data) return;
      setTitle(data.settings.title);
      setEnabled(data.settings.enabled);
      setIncludePrice(data.settings.include_price);
      setIncludeSku(data.settings.include_sku);
      setIncludeDescription(data.settings.include_description);
      setIncludeImage(data.settings.include_image);
    });
    // Initial load only; locale/currency changes reload explicitly below.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const changeLocale = (next: string) => {
    setLocale(next);
    setCategoryId("");
    void load(next, currency);
  };

  const changeCurrency = (next: string) => {
    setCurrency(next);
    setCategoryId("");
    void load(locale, next);
  };

  const selectedCount = options
    ? categoryId
      ? options.categories.find((category) => category.id === categoryId)?.product_count ?? 0
      : options.total_products
    : 0;

  const submit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (busy || state !== "ready" || !options) return;
    setBusy(true);
    setError(null);
    setNotice(null);
    setResult(null);
    try {
      const generated = await extensionsService.catalogPdfGenerate({
        ...(categoryId ? { category_id: categoryId } : {}),
        locale,
        currency,
        ...(title.trim() ? { title: title.trim() } : {}),
        include_price: includePrice,
        include_sku: includeSku,
        include_description: includeDescription,
        include_image: includeImage,
      });
      const url = URL.createObjectURL(generated.blob);
      const anchor = document.createElement("a");
      anchor.href = url;
      anchor.download = generated.filename;
      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();
      URL.revokeObjectURL(url);
      setResult(generated);
    } catch {
      // Backend messages are English; the panel speaks the admin locale.
      setError(t("catalogPdf.generateError"));
    } finally {
      setBusy(false);
    }
  };

  const saveDefaults = async () => {
    if (busy) return;
    setBusy(true);
    setError(null);
    setNotice(null);
    try {
      const settings = await extensionsService.catalogPdfSaveSettings({
        enabled,
        title: title.trim(),
        include_price: includePrice,
        include_sku: includeSku,
        include_description: includeDescription,
        include_image: includeImage,
      });
      setOptions((current) => (current ? { ...current, settings } : current));
      setNotice(t("catalogPdf.saved"));
    } catch {
      setError(t("catalogPdf.saveError"));
    } finally {
      setBusy(false);
    }
  };

  const selectClass = "mt-1 w-full min-w-0 rounded-md border bg-background px-2 py-1.5 text-sm";
  const toggles = [
    { label: t("catalogPdf.enabled"), value: enabled, set: setEnabled },
    { label: t("catalogPdf.includePrice"), value: includePrice, set: setIncludePrice },
    { label: t("catalogPdf.includeSku"), value: includeSku, set: setIncludeSku },
    { label: t("catalogPdf.includeDescription"), value: includeDescription, set: setIncludeDescription },
    { label: t("catalogPdf.includeImage"), value: includeImage, set: setIncludeImage },
  ];

  return (
    <Card data-tour="catalog-pdf-panel" data-panel-key={panel.key}>
      <CardHeader><CardTitle>{t("catalogPdf.panelGenerate")}</CardTitle></CardHeader>
      <CardContent className="space-y-3">
        <p className="text-sm text-muted-foreground">{t("catalogPdf.description")}</p>
        <form className="space-y-3" onSubmit={submit}>
          {/* Scope selects stay mounted in every state so an error or an
              empty locale/currency can always be changed away from. */}
          <div className="grid gap-2 sm:grid-cols-3">
            <label className="block min-w-0 text-xs font-medium">{t("catalogPdf.category")}
              <select
                aria-label={t("catalogPdf.category")}
                className={selectClass}
                value={categoryId}
                disabled={state !== "ready" || !options}
                onChange={(event) => setCategoryId(event.target.value)}
              >
                <option value="">{t("catalogPdf.allCategories")}{options ? ` (${options.total_products})` : ""}</option>
                {(options?.categories ?? []).map((category) => (
                  <option key={category.id} value={category.id}>
                    {category.parent_id ? "— " : ""}{category.name} ({category.product_count})
                  </option>
                ))}
              </select>
            </label>
            <label className="block min-w-0 text-xs font-medium">{t("catalogPdf.locale")}
              <select aria-label={t("catalogPdf.locale")} className={selectClass} value={locale} onChange={(event) => changeLocale(event.target.value)}>
                {LOCALES.map((value) => <option key={value} value={value}>{value.toUpperCase()}</option>)}
              </select>
            </label>
            <label className="block min-w-0 text-xs font-medium">{t("catalogPdf.currency")}
              <select aria-label={t("catalogPdf.currency")} className={selectClass} value={currency} onChange={(event) => changeCurrency(event.target.value)}>
                {CURRENCIES.map((value) => <option key={value} value={value}>{value}</option>)}
              </select>
            </label>
          </div>
          {state === "loading" && <p role="status" className="text-sm text-muted-foreground">{t("catalogPdf.loading")}</p>}
          {state === "error" && (
            <p role="alert" className="text-sm text-destructive">
              {t("catalogPdf.loadError")}{" "}
              <button type="button" className="underline" onClick={() => void load(locale, currency)}>{t("common.tryAgain")}</button>
            </p>
          )}
          {state === "ready" && options && (
            <>
              <label className="block text-xs font-medium">{t("catalogPdf.catalogTitle")}
                <input
                  aria-label={t("catalogPdf.catalogTitle")}
                  className="mt-1 w-full min-w-0 rounded-md border bg-background px-2 py-1.5 text-sm"
                  maxLength={160}
                  value={title}
                  onChange={(event) => setTitle(event.target.value)}
                />
              </label>
              <div className="flex flex-wrap gap-x-4 gap-y-2">
                {toggles.map((toggle) => (
                  <label key={toggle.label} className="flex min-w-0 items-center gap-1.5 text-xs font-medium">
                    <input
                      type="checkbox"
                      aria-label={toggle.label}
                      checked={toggle.value}
                      onChange={(event) => toggle.set(event.target.checked)}
                    />
                    <span className="break-words">{toggle.label}</span>
                  </label>
                ))}
              </div>
              <p className="text-xs text-muted-foreground">
                {selectedCount > 0
                  ? t("catalogPdf.productsAvailable", { count: selectedCount })
                  : t("catalogPdf.noProducts")}
              </p>
              {selectedCount > options.settings.max_products && (
                <p className="text-xs text-muted-foreground">{t("catalogPdf.summaryTruncated")}</p>
              )}
              {!options.settings.enabled && (
                <p role="alert" className="text-xs text-destructive">{t("catalogPdf.disabled")}</p>
              )}
              <div className="flex flex-wrap gap-2">
                <button
                  type="submit"
                  className="max-w-full break-words rounded-md bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground disabled:opacity-50"
                  disabled={busy || !options.settings.enabled || selectedCount === 0}
                >
                  {busy ? t("catalogPdf.generating") : t("catalogPdf.generate")}
                </button>
                <button
                  type="button"
                  className="max-w-full break-words rounded-md border px-3 py-1.5 text-xs font-medium disabled:opacity-50"
                  disabled={busy}
                  onClick={() => void saveDefaults()}
                >
                  {t("catalogPdf.saveDefaults")}
                </button>
              </div>
            </>
          )}
        </form>
        {notice && <p role="status" className="text-xs text-muted-foreground">{notice}</p>}
        {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
        {result && (
          <div role="status" className="space-y-1 text-xs text-muted-foreground">
            <p className="break-words">{t("catalogPdf.summary", { filename: result.filename, products: result.products, pages: result.pages })}</p>
            <p>{t("catalogPdf.summaryImages", { embedded: result.imagesEmbedded, failed: result.imagesFailed })}</p>
            {(result.pricesUnavailable > 0 || result.missingGlyphs > 0) && (
              <p>{t("catalogPdf.summaryWarnings", { prices: result.pricesUnavailable, glyphs: result.missingGlyphs })}</p>
            )}
            {result.truncated && <p>{t("catalogPdf.summaryTruncated")}</p>}
          </div>
        )}
      </CardContent>
    </Card>
  );
}
