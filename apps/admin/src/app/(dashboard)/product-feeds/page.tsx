"use client";

/**
 * Product Feeds admin (siro/google-merchant-feed + siro/meta-catalog-feed):
 * per-channel settings, scheduled feed URLs, pre-submission diagnostics
 * (labelled honestly — not live disapproval reports; channel APIs are
 * v2), and category/identifier mappings. All copy comes from the admin
 * locale dictionaries (en/vi/de/ja/zh parity).
 */

import { useCallback, useEffect, useState } from "react";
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
  FEED_CHANNELS,
  formatTargets,
  parseTargets,
  productFeedsService,
  type FeedChannel,
  type FeedDiagnostics,
  type FeedMappings,
  type FeedSettings,
} from "@/services/product-feeds.service";

const selectClass =
  "flex h-9 w-full min-w-32 sm:min-w-40 rounded-md border border-input bg-transparent px-3 text-sm";
const labelClass = "text-sm font-medium";
const helpClass = "text-xs text-muted-foreground";

const CHANNEL_LABEL_KEYS: Record<FeedChannel, TranslationKey> = {
  google: "productFeeds.google",
  meta: "productFeeds.meta",
};

const SEVERITY_LABEL_KEYS: Record<string, TranslationKey> = {
  error: "productFeeds.severityError",
  warning: "productFeeds.severityWarning",
  info: "productFeeds.severityInfo",
};

function errorMessage(error: unknown, fallback: string): string {
  if (error instanceof Error && error.message) return error.message;
  const response = (error as { response?: { data?: { message?: string } } })?.response;
  return response?.data?.message ?? fallback;
}

function ProductFeedsPage() {
  const { t } = useI18n();
  const [channel, setChannel] = useState<FeedChannel>("google");
  const [settings, setSettings] = useState<FeedSettings | null>(null);
  const [targetsText, setTargetsText] = useState("");
  const [diagnostics, setDiagnostics] = useState<FeedDiagnostics | null>(null);
  const [mappings, setMappings] = useState<FeedMappings | null>(null);
  const [loadError, setLoadError] = useState(false);
  const [saving, setSaving] = useState(false);
  const [savingMappings, setSavingMappings] = useState(false);

  const load = useCallback(async (nextChannel: FeedChannel) => {
    try {
      const [loadedSettings, loadedDiagnostics, loadedMappings] = await Promise.all([
        productFeedsService.settings(nextChannel),
        productFeedsService.diagnostics(nextChannel),
        productFeedsService.mappings(nextChannel),
      ]);
      setSettings(loadedSettings);
      setTargetsText(formatTargets(loadedSettings.additional_targets));
      setDiagnostics(loadedDiagnostics);
      setMappings(loadedMappings);
      setLoadError(false);
    } catch {
      setLoadError(true);
    }
  }, []);

  useEffect(() => {
    void load(channel);
  }, [channel, load]);

  function patch(update: Partial<FeedSettings>) {
    setSettings((current) => (current ? { ...current, ...update } : current));
  }

  async function save() {
    if (!settings) return;
    setSaving(true);
    try {
      const saved = await productFeedsService.saveSettings(channel, {
        enabled: settings.enabled,
        storefront_base_url: settings.storefront_base_url,
        external_account_id: settings.external_account_id,
        target_country: settings.target_country,
        additional_targets: parseTargets(targetsText),
        default_brand: settings.default_brand,
        default_channel_category: settings.default_channel_category,
        condition: settings.condition,
        include_out_of_stock: settings.include_out_of_stock,
        include_variants: settings.include_variants,
        max_items: settings.max_items,
        shipping_price_minor: settings.shipping_price_minor,
        shipping_country: settings.shipping_country,
      });
      setSettings(saved);
      setTargetsText(formatTargets(saved.additional_targets));
      setDiagnostics(await productFeedsService.diagnostics(channel));
      toast({ title: t("productFeeds.saved") });
    } catch (error) {
      toast({ title: errorMessage(error, t("productFeeds.saveError")), variant: "destructive" });
    } finally {
      setSaving(false);
    }
  }

  async function saveMappings() {
    if (!mappings) return;
    setSavingMappings(true);
    try {
      const saved = await productFeedsService.saveMappings(
        channel,
        mappings.categories.map((row) => ({
          category_id: row.category_id,
          channel_category: row.channel_category,
        })),
        mappings.identifiers.map((row) => ({
          variant_id: row.variant_id,
          gtin: row.gtin,
          mpn: row.mpn,
          condition: row.condition,
        })),
      );
      setMappings({ categories: saved.categories, identifiers: saved.identifiers });
      setDiagnostics(await productFeedsService.diagnostics(channel));
      toast({ title: t("productFeeds.mappingsSaved") });
    } catch (error) {
      toast({ title: errorMessage(error, t("productFeeds.mappingsError")), variant: "destructive" });
    } finally {
      setSavingMappings(false);
    }
  }

  async function copyFeedUrl(path: string) {
    const url = `${window.location.origin}${path}`;
    try {
      await navigator.clipboard.writeText(url);
      toast({ title: t("productFeeds.copied") });
    } catch {
      toast({ title: url });
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader title={t("productFeeds.title")} description={t("productFeeds.description")} />
      <div className="flex flex-wrap gap-2" role="tablist" aria-label={t("productFeeds.title")}>
        {FEED_CHANNELS.map((item) => (
          <Button
            key={item}
            type="button"
            role="tab"
            aria-selected={channel === item}
            variant={channel === item ? "default" : "outline"}
            onClick={() => setChannel(item)}
          >
            {t(CHANNEL_LABEL_KEYS[item])}
          </Button>
        ))}
        <Button type="button" variant="ghost" onClick={() => void load(channel)}>
          {t("productFeeds.refresh")}
        </Button>
      </div>

      {loadError && (
        <Card>
          <CardContent className="pt-6 text-sm text-destructive">{t("productFeeds.loadError")}</CardContent>
        </Card>
      )}

      {settings && (
        <Card>
          <CardHeader>
            <CardTitle>{t(CHANNEL_LABEL_KEYS[channel])}</CardTitle>
          </CardHeader>
          <CardContent className="grid gap-4 sm:grid-cols-2">
            <label className="flex items-center gap-2 text-sm font-medium">
              <input
                type="checkbox"
                checked={settings.enabled}
                onChange={(event) => patch({ enabled: event.target.checked })}
              />
              {t("productFeeds.enabled")}
            </label>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-base-url">{t("productFeeds.baseUrl")}</label>
              <Input
                id="feed-base-url"
                value={settings.storefront_base_url}
                placeholder="https://shop.example.com"
                onChange={(event) => patch({ storefront_base_url: event.target.value })}
              />
              <p className={helpClass}>{t("productFeeds.baseUrlHelp")}</p>
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-account">
                {t(channel === "google" ? "productFeeds.accountGoogle" : "productFeeds.accountMeta")}
              </label>
              <Input
                id="feed-account"
                value={settings.external_account_id}
                onChange={(event) => patch({ external_account_id: event.target.value })}
              />
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-country">{t("productFeeds.targetCountry")}</label>
              <Input
                id="feed-country"
                value={settings.target_country}
                maxLength={2}
                onChange={(event) => patch({ target_country: event.target.value.toUpperCase() })}
              />
            </div>
            <div className="space-y-1 sm:col-span-2">
              <label className={labelClass} htmlFor="feed-targets">{t("productFeeds.additionalTargets")}</label>
              <Input
                id="feed-targets"
                value={targetsText}
                placeholder="VN:vi:VND, DE:de:EUR"
                onChange={(event) => setTargetsText(event.target.value)}
              />
              <p className={helpClass}>{t("productFeeds.additionalTargetsHelp")}</p>
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-brand">{t("productFeeds.defaultBrand")}</label>
              <Input
                id="feed-brand"
                value={settings.default_brand}
                onChange={(event) => patch({ default_brand: event.target.value })}
              />
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-category">{t("productFeeds.defaultCategory")}</label>
              <Input
                id="feed-category"
                value={settings.default_channel_category}
                onChange={(event) => patch({ default_channel_category: event.target.value })}
              />
              <p className={helpClass}>{t("productFeeds.defaultCategoryHelp")}</p>
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-condition">{t("productFeeds.condition")}</label>
              <select
                id="feed-condition"
                className={selectClass}
                value={settings.condition}
                onChange={(event) => patch({ condition: event.target.value as FeedSettings["condition"] })}
              >
                <option value="new">{t("productFeeds.conditionNew")}</option>
                <option value="used">{t("productFeeds.conditionUsed")}</option>
                <option value="refurbished">{t("productFeeds.conditionRefurbished")}</option>
              </select>
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-max-items">{t("productFeeds.maxItems")}</label>
              <Input
                id="feed-max-items"
                type="number"
                min={1}
                max={50000}
                value={settings.max_items}
                onChange={(event) => patch({ max_items: Number(event.target.value) || 1 })}
              />
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-shipping-price">{t("productFeeds.shippingPrice")}</label>
              <Input
                id="feed-shipping-price"
                type="number"
                min={0}
                value={settings.shipping_price_minor ?? ""}
                onChange={(event) =>
                  patch({ shipping_price_minor: event.target.value === "" ? null : Number(event.target.value) })
                }
              />
            </div>
            <div className="space-y-1">
              <label className={labelClass} htmlFor="feed-shipping-country">{t("productFeeds.shippingCountry")}</label>
              <Input
                id="feed-shipping-country"
                value={settings.shipping_country}
                maxLength={2}
                onChange={(event) => patch({ shipping_country: event.target.value.toUpperCase() })}
              />
            </div>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={settings.include_out_of_stock}
                onChange={(event) => patch({ include_out_of_stock: event.target.checked })}
              />
              {t("productFeeds.includeOutOfStock")}
            </label>
            <label className="flex items-center gap-2 text-sm">
              <input
                type="checkbox"
                checked={settings.include_variants}
                onChange={(event) => patch({ include_variants: event.target.checked })}
              />
              {t("productFeeds.includeVariants")}
            </label>
            <div className="sm:col-span-2">
              <Button type="button" onClick={() => void save()} disabled={saving}>
                {saving ? t("productFeeds.saving") : t("productFeeds.save")}
              </Button>
            </div>
          </CardContent>
        </Card>
      )}

      {settings && (
        <Card>
          <CardHeader>
            <CardTitle>{t("productFeeds.feedUrls")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-3">
            <p className={helpClass}>{t("productFeeds.feedUrlsHelp")}</p>
            {settings.feed_urls.map((feedUrl) => (
              <div key={feedUrl.path} className="flex flex-wrap items-center gap-2">
                <Badge variant="outline">
                  {feedUrl.country || "—"} · {feedUrl.locale} · {feedUrl.currency}
                </Badge>
                <code className="min-w-0 flex-1 break-all text-xs">{feedUrl.path}</code>
                <Button type="button" size="sm" variant="outline" onClick={() => void copyFeedUrl(feedUrl.path)}>
                  {t("productFeeds.copy")}
                </Button>
              </div>
            ))}
          </CardContent>
        </Card>
      )}

      {diagnostics && (
        <Card>
          <CardHeader>
            <CardTitle>{t("productFeeds.diagnostics")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-4">
            <div className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
              <div><p className={helpClass}>{t("productFeeds.products")}</p><p className="text-lg font-semibold">{diagnostics.stats.products ?? 0}</p></div>
              <div><p className={helpClass}>{t("productFeeds.items")}</p><p className="text-lg font-semibold">{diagnostics.stats.items ?? 0}</p></div>
              <div><p className={helpClass}>{t("productFeeds.errors")}</p><p className="text-lg font-semibold">{diagnostics.issue_counts.error}</p></div>
              <div><p className={helpClass}>{t("productFeeds.warnings")}</p><p className="text-lg font-semibold">{diagnostics.issue_counts.warning}</p></div>
              <div><p className={helpClass}>{t("productFeeds.lastFetched")}</p><p className="text-sm font-semibold">{diagnostics.runs.last_fetched_at ?? t("productFeeds.never")}</p></div>
              <div><p className={helpClass}>{t("productFeeds.fetches7d")}</p><p className="text-lg font-semibold">{diagnostics.runs.fetches_7d}</p></div>
            </div>
            <div>
              <h3 className="mb-2 text-sm font-medium">{t("productFeeds.issues")}</h3>
              {diagnostics.issues.length === 0 ? (
                <p className="text-sm text-muted-foreground">{t("productFeeds.noIssues")}</p>
              ) : (
                <div className="overflow-x-auto">
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>{t("productFeeds.colSeverity")}</TableHead>
                        <TableHead>{t("productFeeds.colItem")}</TableHead>
                        <TableHead>{t("productFeeds.colIssue")}</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {diagnostics.issues.slice(0, 50).map((issue, index) => (
                        <TableRow key={`${issue.item_id}-${issue.code}-${index}`}>
                          <TableCell>
                            <Badge variant={issue.severity === "error" ? "destructive" : "outline"}>
                              {t(SEVERITY_LABEL_KEYS[issue.severity] ?? "productFeeds.severityInfo")}
                            </Badge>
                          </TableCell>
                          <TableCell className="break-all">{issue.sku || issue.item_id}</TableCell>
                          <TableCell>{issue.message} <span className="text-xs text-muted-foreground">({issue.code})</span></TableCell>
                        </TableRow>
                      ))}
                    </TableBody>
                  </Table>
                </div>
              )}
            </div>
            {diagnostics.excluded.length > 0 && (
              <div>
                <h3 className="mb-2 text-sm font-medium">{t("productFeeds.excluded")}</h3>
                <ul className="space-y-1 text-sm text-muted-foreground">
                  {diagnostics.excluded.slice(0, 20).map((row, index) => (
                    <li key={`${row.sku}-${index}`}>{row.sku || "—"}: {row.reason}</li>
                  ))}
                </ul>
              </div>
            )}
          </CardContent>
        </Card>
      )}

      {mappings && (
        <Card>
          <CardHeader>
            <CardTitle>{t("productFeeds.mappings")}</CardTitle>
          </CardHeader>
          <CardContent className="space-y-6">
            <p className={helpClass}>{t("productFeeds.mappingsHelp")}</p>
            <div>
              <h3 className="mb-2 text-sm font-medium">{t("productFeeds.categoryMappings")}</h3>
              <div className="space-y-2">
                {mappings.categories.map((row, index) => (
                  <div key={row.category_id} className="grid items-center gap-2 sm:grid-cols-[1fr_2fr]">
                    <span className="text-sm">{row.name}</span>
                    <Input
                      aria-label={`${t("productFeeds.colChannelCategory")}: ${row.name}`}
                      value={row.channel_category}
                      onChange={(event) =>
                        setMappings((current) =>
                          current
                            ? {
                                ...current,
                                categories: current.categories.map((item, itemIndex) =>
                                  itemIndex === index ? { ...item, channel_category: event.target.value } : item,
                                ),
                              }
                            : current,
                        )
                      }
                    />
                  </div>
                ))}
              </div>
            </div>
            <div>
              <h3 className="mb-2 text-sm font-medium">{t("productFeeds.identifiers")}</h3>
              <div className="overflow-x-auto">
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>{t("productFeeds.colSku")}</TableHead>
                      <TableHead>{t("productFeeds.colProduct")}</TableHead>
                      <TableHead>{t("productFeeds.colGtin")}</TableHead>
                      <TableHead>{t("productFeeds.colMpn")}</TableHead>
                      <TableHead>{t("productFeeds.colCondition")}</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {mappings.identifiers.map((row, index) => (
                      <TableRow key={row.variant_id}>
                        <TableCell className="break-all">{row.sku}</TableCell>
                        <TableCell>{row.product_name}</TableCell>
                        {(["gtin", "mpn"] as const).map((field) => (
                          <TableCell key={field}>
                            <Input
                              aria-label={`${field.toUpperCase()}: ${row.sku}`}
                              value={row[field]}
                              onChange={(event) =>
                                setMappings((current) =>
                                  current
                                    ? {
                                        ...current,
                                        identifiers: current.identifiers.map((item, itemIndex) =>
                                          itemIndex === index ? { ...item, [field]: event.target.value } : item,
                                        ),
                                      }
                                    : current,
                                )
                              }
                            />
                          </TableCell>
                        ))}
                        <TableCell>
                          <select
                            aria-label={`${t("productFeeds.colCondition")}: ${row.sku}`}
                            className={selectClass}
                            value={row.condition}
                            onChange={(event) =>
                              setMappings((current) =>
                                current
                                  ? {
                                      ...current,
                                      identifiers: current.identifiers.map((item, itemIndex) =>
                                        itemIndex === index ? { ...item, condition: event.target.value } : item,
                                      ),
                                    }
                                  : current,
                              )
                            }
                          >
                            <option value="">—</option>
                            <option value="new">{t("productFeeds.conditionNew")}</option>
                            <option value="used">{t("productFeeds.conditionUsed")}</option>
                            <option value="refurbished">{t("productFeeds.conditionRefurbished")}</option>
                          </select>
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              </div>
            </div>
            <Button type="button" onClick={() => void saveMappings()} disabled={savingMappings}>
              {savingMappings ? t("productFeeds.saving") : t("productFeeds.saveMappings")}
            </Button>
          </CardContent>
        </Card>
      )}
    </div>
  );
}

export default function ProductFeedsAdminPage() {
  return (
    <RoleGate roles={["owner", "admin"]}>
      <ProductFeedsPage />
    </RoleGate>
  );
}
